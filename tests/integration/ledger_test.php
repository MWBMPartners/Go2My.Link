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
 * Integration tests — the upgrade ledger and the run lock on a real database
 * (piece W3, #383; web/_functions/setup/ledger.php)
 * ============================================================================
 *
 * Makes throwaway databases with made-up names on the test server (never the
 * test database itself) and checks:
 *
 *   - the step states: started, progress, done, failed, a retry, a done step
 *     that cannot be finished twice, baseline and adopted (an existing record
 *     is never overwritten), and that no statement text or value is stored;
 *   - interrupted-step detection: a step whose run is alive is not
 *     interrupted; one whose run went quiet, ended, or never existed is; and
 *     marking it interrupted works once;
 *   - the run lock with TWO connections: the second is refused while the first
 *     is alive, wrong secrets cannot renew or release, a stale lock is
 *     reported and only taken over when asked, the old holder then cannot
 *     renew, and the lock can be taken again after release;
 *   - the heartbeat: every renewal changes the row, even twice in one second;
 *   - four separate PHP processes racing to take over one stale lock: exactly
 *     one wins;
 *   - migration 060 twice changes nothing, undo 060 removes only the two
 *     tables it made and refuses while they hold rows, and schema 060, the
 *     migration and the library's own table creation end in the same shape.
 *
 * Helper names start g2ml_w3_ so they cannot clash with other test files.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (W3)
 * ============================================================================
 */

declare(strict_types=1);

// $db and the connection settings ($socket, $host, $port, $database, $user,
// $password) come from tests/run_integration.php.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

require_once dirname(__DIR__, 2) . '/web/_functions/setup/sql_runner.php';
require_once dirname(__DIR__, 2) . '/web/_functions/setup/ledger.php';

$g2mlW3Suffix = bin2hex(random_bytes(5));
$g2mlW3       = array(
    'a'      => 'g2ml_w3_a_' . $g2mlW3Suffix,   // The ledger and lock tests.
    'schema' => 'g2ml_w3_s_' . $g2mlW3Suffix,   // Made from the schema file.
    'mig'    => 'g2ml_w3_m_' . $g2mlW3Suffix,   // Made from the migration file.
    'lib'    => 'g2ml_w3_l_' . $g2mlW3Suffix,   // Made by the library itself.
    'sql'    => dirname(__DIR__, 2) . '/web/_sql',
    'admin'  => g2ml_test_connect($socket, $host, $port, '', $user, $password),
);

/**
 * Open a connection to one throwaway database. Each call is a NEW connection.
 *
 * @param  string $name The database name.
 * @return mysqli
 */
function g2ml_w3_connect(string $name): mysqli
{
    global $socket, $host, $port, $user, $password;

    // Connect to the throwaway database.
    $connection = g2ml_test_connect($socket, $host, $port, $name, $user, $password);

    // Stop with an error when it cannot be reached.
    if ($connection === null)
    {
        throw new RuntimeException('Could not connect to the throwaway database ' . $name);
    }

    // Use the four-byte Unicode character set.
    mysqli_set_charset($connection, 'utf8mb4');

    return $connection;
}

/**
 * Create an empty throwaway database with the project's collation.
 *
 * @param  string $name The database name.
 * @return void
 */
function g2ml_w3_create(string $name): void
{
    global $g2mlW3;

    // Drop the database if it exists.
    mysqli_query($g2mlW3['admin'], 'DROP DATABASE IF EXISTS `' . $name . '`');

    // Make it again empty, with the standard collation, stopping with an error when that fails.
    if (mysqli_query($g2mlW3['admin'], 'CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci') === false)
    {
        throw new RuntimeException('Could not create the throwaway database ' . $name);
    }
}

// Whatever happens, the throwaway databases go when the run ends.
register_shutdown_function(function () use (&$g2mlW3)
{
    foreach (array('a', 'schema', 'mig', 'lib') as $key)
    {
        if (strncmp($g2mlW3[$key], 'g2ml_w3_', 8) === 0)
        {
            mysqli_query($g2mlW3['admin'], 'DROP DATABASE IF EXISTS `' . $g2mlW3[$key] . '`');
        }
    }
});

/**
 * Run an SQL file's statements on a connection (USE is skipped by the runner).
 *
 * @param  mysqli $connection The connection.
 * @param  string $relative   The path under web/_sql.
 * @return void
 */
function g2ml_w3_file(mysqli $connection, string $relative): void
{
    global $g2mlW3;

    // Read the SQL file, run its statements and check they all finished.
    $read = g2ml_sqlReadFile($g2mlW3['sql'] . '/' . $relative);
    assert_true($read['ok'], $relative);
    $ran = g2ml_sqlRunStatements($connection, $read['statements']);
    assert_true($ran['finished'], $relative . ' did not finish');
}

/**
 * One value from one query.
 *
 * @param  mysqli $connection The connection.
 * @param  string $sql        The query (no user values).
 * @return string
 */
function g2ml_w3_value(mysqli $connection, string $sql): string
{
    $result = mysqli_query($connection, $sql);
    $row    = mysqli_fetch_row($result);
    mysqli_free_result($result);

    return (string) $row[0];
}

/**
 * The shape of the two tables in the selected database: columns, indexes and
 * table comments, as text, so two databases can be compared.
 *
 * @param  mysqli $connection The connection.
 * @return array<string, array<int, array<int, string|null>>>
 */
function g2ml_w3_shape(mysqli $connection): array
{
    $queries = array(
        'tables'  => 'SELECT `TABLE_NAME`, `ENGINE`, `TABLE_COLLATION`, `TABLE_COMMENT` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() ORDER BY 1',
        'columns' => 'SELECT `TABLE_NAME`, `COLUMN_NAME`, `ORDINAL_POSITION`, `COLUMN_TYPE`, `IS_NULLABLE`, `COLUMN_DEFAULT`, `EXTRA`, `COLLATION_NAME`, `COLUMN_COMMENT` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() ORDER BY 1, 3',
        'indexes' => 'SELECT `TABLE_NAME`, `INDEX_NAME`, `SEQ_IN_INDEX`, `COLUMN_NAME`, `NON_UNIQUE` FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() ORDER BY 1, 2, 3',
    );
    $shape = array();

    // Run each query and keep its rows.
    foreach ($queries as $part => $sql)
    {
        $result        = mysqli_query($connection, $sql);
        $shape[$part]  = mysqli_fetch_all($result, MYSQLI_NUM);
        mysqli_free_result($result);
    }

    return $shape;
}

/**
 * Put the heartbeat of a run far in the past, as if its holder had stopped.
 *
 * @param  mysqli $connection The connection.
 * @param  int    $runID      The run.
 * @param  int    $minutes    How many minutes ago.
 * @return void
 */
function g2ml_w3_age(mysqli $connection, int $runID, int $minutes): void
{
    mysqli_query($connection, 'UPDATE `tblUpgradeRuns` SET `heartbeatAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . $minutes . ' MINUTE) WHERE `runID` = ' . $runID);
}

// Test: ledger (W3) set-up: the library makes its own tables, and making them again changes nothing
test('ledger (W3) set-up: the library makes its own tables, and making them again changes nothing', function () use (&$g2mlW3): void
{
    g2ml_w3_create($g2mlW3['a']);
    $one = g2ml_w3_connect($g2mlW3['a']);

    // The tables must not exist, then must exist after they are made.
    assert_false(g2ml_ledgerTablesExist($one));
    assert_true(g2ml_ledgerEnsureTables($one));
    assert_true(g2ml_ledgerTablesExist($one));

    // Making the tables again must change nothing and leave the ledger empty.
    $before = g2ml_w3_shape($one);
    assert_true(g2ml_ledgerEnsureTables($one));
    assert_same($before, g2ml_w3_shape($one));
    assert_same('0', g2ml_w3_value($one, 'SELECT COUNT(*) FROM `tblUpgradeLedger`'));
    assert_same('0', g2ml_w3_value($one, 'SELECT COUNT(*) FROM `tblUpgradeRuns`'));
});

// Test: ledger (W3): a step goes started, progress, done, and the row says who, when and the checksum
test('ledger (W3): a step goes started, progress, done, and the row says who, when and the checksum', function () use (&$g2mlW3): void
{
    $one = g2ml_w3_connect($g2mlW3['a']);
    $sum = g2ml_ledgerChecksumText('invented file text');
    $id  = g2ml_ledgerStepID('migration', '901_invented.sql');

    // A step the ledger has never seen has no row; then record it as started.
    assert_same(null, g2ml_ledgerGet($one, $id));
    assert_true(g2ml_ledgerRecordStart($one, $id, 'migration', '901_invented.sql', $sum, array('userUID' => 7, 'via' => 'wizard', 'copyName' => 'alpha', 'codeVersion' => '1.2.3', 'codeCommit' => 'abc1234')));

    // The row must say started, with its kind and file name.
    $row = g2ml_ledgerGet($one, $id);
    assert_same('started', $row['stepStatus']);
    assert_same('migration', $row['stepKind']);
    assert_same('901_invented.sql', $row['fileName']);
    assert_same($sum, $row['fileChecksum']);
    assert_same('7', (string) $row['appliedByUserUID']);
    assert_same('wizard', $row['appliedVia']);
    assert_same('alpha', $row['copyName']);
    assert_same('1.2.3', $row['codeVersion']);
    assert_same('abc1234', $row['codeCommit']);
    assert_same('0', (string) $row['statementsDone']);
    assert_true($row['startedAt'] !== null);
    assert_same(null, $row['finishedAt']);

    // Record progress; the count must be stored.
    assert_true(g2ml_ledgerRecordProgress($one, $id, 3));
    assert_same('3', (string) g2ml_ledgerGet($one, $id)['statementsDone']);

    // Finish the step as done; the row must say done with its count.
    assert_true(g2ml_ledgerRecordFinish($one, $id, 'done', 5, 'Ran 5 statements.'));
    $row = g2ml_ledgerGet($one, $id);
    assert_same('done', $row['stepStatus']);
    assert_same('5', (string) $row['statementsDone']);
    assert_true($row['finishedAt'] !== null);
    assert_true($row['durationMs'] !== null);
    assert_same('Ran 5 statements.', $row['outcomeMessage']);

    // A done step cannot be finished again, and progress no longer changes it.
    assert_false(g2ml_ledgerRecordFinish($one, $id, 'failed', 1, 'Late.'));
    assert_false(g2ml_ledgerRecordProgress($one, $id, 9));
    assert_same('done', g2ml_ledgerGet($one, $id)['stepStatus']);
    assert_same('5', (string) g2ml_ledgerGet($one, $id)['statementsDone']);
});

// Test: ledger (W3): a failed step keeps a cleaned sentence, and a retry starts it again
test('ledger (W3): a failed step keeps a cleaned sentence, and a retry starts it again', function () use (&$g2mlW3): void
{
    $one = g2ml_w3_connect($g2mlW3['a']);
    $id  = g2ml_ledgerStepID('seed', '902_invented.sql');

    // Record a step as started, then failed with a message holding an address and a statement.
    assert_true(g2ml_ledgerRecordStart($one, $id, 'seed', '902_invented.sql', str_repeat('c', 64)));
    assert_true(g2ml_ledgerRecordFinish($one, $id, 'failed', 2, "Duplicate entry 'jo@example.com' on 10.0.0.9 in INSERT INTO `tblUsers` VALUES ('secret-value')"));

    $row = g2ml_ledgerGet($one, $id);
    assert_same('failed', $row['stepStatus']);
    assert_same('2', (string) $row['statementsDone']);
    // No value, no name, no address from the sentence reached the table.
    assert_false(str_contains((string) $row['outcomeMessage'], 'jo@example.com'));
    assert_false(str_contains((string) $row['outcomeMessage'], 'secret-value'));
    assert_false(str_contains((string) $row['outcomeMessage'], 'tblUsers'));
    assert_false(str_contains((string) $row['outcomeMessage'], '10.0.0.9'));

    // The retry resets it.
    assert_true(g2ml_ledgerRecordStart($one, $id, 'seed', '902_invented.sql', str_repeat('d', 64)));
    $row = g2ml_ledgerGet($one, $id);
    assert_same('started', $row['stepStatus']);
    assert_same('0', (string) $row['statementsDone']);
    assert_same(null, $row['outcomeMessage']);
    assert_same(str_repeat('d', 64), $row['fileChecksum']);
    assert_true(g2ml_ledgerRecordFinish($one, $id, 'done', 4));
    assert_same('done', g2ml_ledgerGet($one, $id)['stepStatus']);
    assert_same(null, g2ml_ledgerGet($one, $id)['outcomeMessage']);
});

// Test: ledger (W3): no column of either table holds statement text or a data value
test('ledger (W3): no column of either table holds statement text or a data value', function () use (&$g2mlW3): void
{
    $one    = g2ml_w3_connect($g2mlW3['a']);
    $result = mysqli_query($one, "SELECT `COLUMN_NAME`, `DATA_TYPE`, `CHARACTER_MAXIMUM_LENGTH` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `DATA_TYPE` IN ('text', 'mediumtext', 'longtext', 'blob', 'json')");

    assert_same(0, mysqli_num_rows($result), 'a column that could hold a whole statement');
    mysqli_free_result($result);
    // The only free text is capped at 500 characters.
    assert_same('500', g2ml_w3_value($one, "SELECT MAX(`CHARACTER_MAXIMUM_LENGTH`) FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `COLUMN_NAME` = 'outcomeMessage'"));
});

// Test: ledger (W3): adopting an existing database records baseline once and never overwrites a real record
test('ledger (W3): adopting an existing database records baseline once and never overwrites a real record', function () use (&$g2mlW3): void
{
    $one = g2ml_w3_connect($g2mlW3['a']);
    $sum = str_repeat('e', 64);

    // 901 is already done (a test above): it must not become baseline.
    $steps = array(
        array('stepID' => 'migration:901_invented', 'kind' => 'migration', 'fileName' => '901_invented.sql', 'checksum' => $sum),
        array('stepID' => 'migration:903_invented', 'kind' => 'migration', 'fileName' => '903_invented.sql', 'checksum' => $sum),
        array('stepID' => 'migration:904_invented', 'kind' => 'migration', 'fileName' => '904_invented.sql', 'checksum' => ''),
        array('kind' => 'migration', 'fileName' => 'no_id.sql'), // Not a step: ignored.
    );

    // Adopting must record two steps once, and a second adoption must write nothing.
    assert_same(2, g2ml_ledgerAdopt($one, $steps, array('via' => 'installer')));
    assert_same(0, g2ml_ledgerAdopt($one, $steps, array('via' => 'installer')), 'a second adoption writes nothing');

    // The recorded step stays done, and the adopted one is a baseline with its checksum.
    assert_same('done', g2ml_ledgerGet($one, 'migration:901_invented')['stepStatus']);
    $row = g2ml_ledgerGet($one, 'migration:903_invented');
    assert_same('baseline', $row['stepStatus']);
    assert_same($sum, $row['fileChecksum']);
    assert_same('installer', $row['appliedVia']);
    assert_same(null, $row['startedAt']);

    // 'adopted' (found in place by a probe) and 'skipped' are recorded the same way.
    assert_true(g2ml_ledgerRecordMarked($one, 'seed:905_invented', 'seed', '905_invented.sql', $sum, 'adopted', array(), 'Found by its check.'));
    assert_same('adopted', g2ml_ledgerGet($one, 'seed:905_invented')['stepStatus']);
    assert_true(g2ml_ledgerRecordMarked($one, 'action:906_invented', 'action', '906_invented.sql', $sum, 'skipped'));
    assert_same('skipped', g2ml_ledgerGet($one, 'action:906_invented')['stepStatus']);
    assert_false(g2ml_ledgerRecordMarked($one, 'action:906_invented', 'action', '906_invented.sql', $sum, 'baseline'), 'an existing row is not replaced');
    assert_same('skipped', g2ml_ledgerGet($one, 'action:906_invented')['stepStatus']);

    // The decision table reads these rows.
    $all = g2ml_ledgerAll($one);
    assert_same('applied', g2ml_ledgerClassify($all['migration:903_invented'], $sum, false));
    assert_same('changed', g2ml_ledgerClassify($all['migration:903_invented'], str_repeat('f', 64), false));
    assert_same('applied', g2ml_ledgerClassify($all['migration:904_invented'], str_repeat('f', 64), false), 'no stored checksum: nothing to compare');
});

// Test: ledger (W3): a step is interrupted only when nobody is working on it
test('ledger (W3): a step is interrupted only when nobody is working on it', function () use (&$g2mlW3): void
{
    $one = g2ml_w3_connect($g2mlW3['a']);

    // Take the run lock.
    $lock = g2ml_runLockAcquire($one, array('userUID' => 3, 'via' => 'wizard'));
    assert_true($lock['acquired']);

    // A step started inside a live run.
    $alive = g2ml_ledgerStepID('migration', '910_alive.sql');
    assert_true(g2ml_ledgerRecordStart($one, $alive, 'migration', '910_alive.sql', str_repeat('1', 64), array('runID' => $lock['runID'])));
    // A step started outside any run.
    $orphan = g2ml_ledgerStepID('migration', '911_orphan.sql');
    assert_true(g2ml_ledgerRecordStart($one, $orphan, 'migration', '911_orphan.sql', str_repeat('2', 64)));

    // Only the step that belongs to no run must be found interrupted.
    $found = array_column(g2ml_ledgerFindInterrupted($one), 'stepID');
    assert_same(array($orphan), $found, 'only the step with no run');

    // The run goes quiet.
    g2ml_w3_age($one, $lock['runID'], 20);
    $found = array_column(g2ml_ledgerFindInterrupted($one), 'stepID');
    sort($found);
    assert_same(array($alive, $orphan), $found, 'both once the run is stale');

    // Marking works once; the second caller sees it already changed.
    assert_true(g2ml_ledgerMarkInterrupted($one, $alive, 'The run stopped answering.'));
    assert_false(g2ml_ledgerMarkInterrupted($one, $alive));
    assert_same('interrupted', g2ml_ledgerGet($one, $alive)['stepStatus']);
    assert_same('The run stopped answering.', g2ml_ledgerGet($one, $alive)['outcomeMessage']);
    assert_same('interrupted', g2ml_ledgerClassify(g2ml_ledgerGet($one, $alive), str_repeat('1', 64), false));

    // A step that is already done is never marked.
    $doneID = 'migration:901_invented';
    assert_false(g2ml_ledgerMarkInterrupted($one, $doneID));

    // An interrupted step can be finished (the plan engine decides by probe), or started again.
    assert_true(g2ml_ledgerRecordFinish($one, $alive, 'done', 2, 'Probe found it complete.'));
    assert_same('done', g2ml_ledgerGet($one, $alive)['stepStatus']);

    // Ending the run (released) makes its remaining started step interrupted too.
    $second = g2ml_ledgerStepID('migration', '912_second.sql');
    g2ml_w3_age($one, $lock['runID'], 0);
    assert_true(g2ml_runLockRenew($one, $lock['runID'], $lock['token']));
    assert_true(g2ml_ledgerRecordStart($one, $second, 'migration', '912_second.sql', str_repeat('3', 64), array('runID' => $lock['runID'])));
    assert_false(in_array($second, array_column(g2ml_ledgerFindInterrupted($one), 'stepID'), true), 'alive again');
    assert_true(g2ml_runLockRelease($one, $lock['runID'], $lock['token'], 'stopped', 'Stopped by the test.'));
    assert_true(in_array($second, array_column(g2ml_ledgerFindInterrupted($one), 'stepID'), true), 'run ended');

    // Tidy up so later tests start clean.
    mysqli_query($one, "DELETE FROM `tblUpgradeLedger` WHERE `stepID` LIKE 'migration:91%'");
    mysqli_query($one, 'DELETE FROM `tblUpgradeRuns`');
});

// Test: lock (W3): two connections cannot both hold it; wrong secrets change nothing
test('lock (W3): two connections cannot both hold it; wrong secrets change nothing', function () use (&$g2mlW3): void
{
    $first  = g2ml_w3_connect($g2mlW3['a']);
    $second = g2ml_w3_connect($g2mlW3['a']);
    assert_true($first->thread_id !== $second->thread_id, 'two real connections');

    // The first connection must get the lock, with a 64-character secret.
    $one = g2ml_runLockAcquire($first, array('userUID' => 1, 'via' => 'wizard', 'copyName' => 'alpha'), false, 600, '1.0.0', '1.1.0');
    assert_true($one['acquired']);
    assert_same('acquired', $one['reason']);
    assert_same(64, strlen($one['token']));
    assert_true($one['runID'] > 0);

    // Only the hash of the secret is stored.
    assert_same(hash('sha256', $one['token']), g2ml_w3_value($first, 'SELECT `lockTokenHash` FROM `tblUpgradeRuns` WHERE `runID` = ' . $one['runID']));
    assert_same('0', g2ml_w3_value($first, "SELECT COUNT(*) FROM `tblUpgradeRuns` WHERE `lockTokenHash` = '" . $one['token'] . "'"));
    assert_same('1.0.0', g2ml_w3_value($first, 'SELECT `fromVersion` FROM `tblUpgradeRuns` WHERE `runID` = ' . $one['runID']));

    // The second is refused, and told who holds it, without the secret.
    $other = g2ml_runLockAcquire($second, array('userUID' => 2, 'via' => 'token'));
    assert_false($other['acquired']);
    assert_same('held', $other['reason']);
    assert_same($one['runID'], $other['holder']['runID']);
    assert_same('alpha', $other['holder']['copyName']);
    assert_false($other['holder']['stale']);
    assert_false(array_key_exists('lockTokenHash', $other['holder']));
    // Asking to take over does not help while the holder is alive.
    $pushy = g2ml_runLockAcquire($second, array(), true);
    assert_false($pushy['acquired']);
    assert_same('held', $pushy['reason']);
    assert_same('1', g2ml_w3_value($first, 'SELECT COUNT(*) FROM `tblUpgradeRuns`'), 'no second row was made');

    // A stranger cannot renew or release; the holder still can.
    assert_false(g2ml_runLockRenew($second, $one['runID'], 'not-the-secret'));
    assert_false(g2ml_runLockRelease($second, $one['runID'], 'not-the-secret'));
    assert_same($one['runID'], g2ml_runLockHolder($second)['runID']);
    assert_true(g2ml_runLockRenew($first, $one['runID'], $one['token']));

    // Released, it can be taken by the other connection.
    assert_true(g2ml_runLockRelease($first, $one['runID'], $one['token'], 'finished', 'All done.'));
    assert_false(g2ml_runLockRelease($first, $one['runID'], $one['token']), 'releasing twice');
    assert_same(null, g2ml_runLockHolder($second));
    assert_same('finished', g2ml_w3_value($first, 'SELECT `runStatus` FROM `tblUpgradeRuns` WHERE `runID` = ' . $one['runID']));
    assert_same('1', g2ml_w3_value($first, 'SELECT COUNT(*) FROM `tblUpgradeRuns` WHERE `lockSlot` IS NULL'));

    $two = g2ml_runLockAcquire($second, array('via' => 'token'));
    assert_true($two['acquired']);
    assert_true($two['runID'] !== $one['runID']);
    // The old holder's secret means nothing now.
    assert_false(g2ml_runLockRenew($first, $one['runID'], $one['token']));
    assert_true(g2ml_runLockRelease($second, $two['runID'], $two['token'], 'bogus-status'));
    assert_same('finished', g2ml_w3_value($first, 'SELECT `runStatus` FROM `tblUpgradeRuns` WHERE `runID` = ' . $two['runID']));
});

// Test: lock (W3): the heartbeat changes the row on every renewal, even twice in one second
test('lock (W3): the heartbeat changes the row on every renewal, even twice in one second', function () use (&$g2mlW3): void
{
    $first = g2ml_w3_connect($g2mlW3['a']);
    $lock  = g2ml_runLockAcquire($first);
    assert_true($lock['acquired']);

    // The heartbeat count must start at zero.
    assert_same('0', g2ml_w3_value($first, 'SELECT `heartbeatCount` FROM `tblUpgradeRuns` WHERE `runID` = ' . $lock['runID']));

    // Each renewal must succeed and raise the count by one.
    for ($renewal = 1; $renewal <= 3; $renewal = $renewal + 1)
    {
        assert_true(g2ml_runLockRenew($first, $lock['runID'], $lock['token']), 'renewal ' . $renewal);
        assert_same((string) $renewal, g2ml_w3_value($first, 'SELECT `heartbeatCount` FROM `tblUpgradeRuns` WHERE `runID` = ' . $lock['runID']));
    }

    // Renewal brings a quiet holder back to fresh.
    g2ml_w3_age($first, $lock['runID'], 15);
    assert_true(g2ml_runLockHolder($first)['stale']);
    assert_true(g2ml_runLockRenew($first, $lock['runID'], $lock['token']));
    assert_false(g2ml_runLockHolder($first)['stale']);
    assert_true(g2ml_runLockHolder($first)['secondsSinceHeartbeat'] < 5);

    // Release the lock.
    assert_true(g2ml_runLockRelease($first, $lock['runID'], $lock['token']));
});

// Test: lock (W3): a stale lock is reported, taken over only when asked, and the old holder is shut out
test('lock (W3): a stale lock is reported, taken over only when asked, and the old holder is shut out', function () use (&$g2mlW3): void
{
    $first  = g2ml_w3_connect($g2mlW3['a']);
    $second = g2ml_w3_connect($g2mlW3['a']);

    // The first connection takes the lock.
    $old = g2ml_runLockAcquire($first, array('userUID' => 1));
    assert_true($old['acquired']);

    // Nine minutes quiet is not stale; eleven is.
    g2ml_w3_age($first, $old['runID'], 9);
    assert_same('held', g2ml_runLockAcquire($second, array(), true)['reason']);
    g2ml_w3_age($first, $old['runID'], 11);

    // After it goes stale, a second connection must be told it is stale, without the lock.
    $asked = g2ml_runLockAcquire($second, array('userUID' => 2));
    assert_false($asked['acquired']);
    assert_same('stale', $asked['reason']);
    assert_true($asked['holder']['stale']);
    assert_same($old['runID'], $asked['holder']['runID']);
    assert_same($old['runID'], g2ml_runLockHolder($first)['runID'], 'nothing changed without the ask');

    // The stated time can be changed by the caller.
    assert_same('held', g2ml_runLockAcquire($second, array(), true, 3600)['reason']);

    // When asked to take over, the second connection must get it and name the run it took from.
    $new = g2ml_runLockAcquire($second, array('userUID' => 2, 'via' => 'token'), true);
    assert_true($new['acquired']);
    assert_same('taken-over', $new['reason']);
    assert_same($old['runID'], $new['takenOverRunID']);
    assert_same('taken_over', g2ml_w3_value($first, 'SELECT `runStatus` FROM `tblUpgradeRuns` WHERE `runID` = ' . $old['runID']));
    assert_same($new['runID'], g2ml_runLockHolder($first)['runID']);

    // The old holder wakes up: it cannot renew or release, so it knows to stop.
    assert_false(g2ml_runLockRenew($first, $old['runID'], $old['token']));
    assert_false(g2ml_runLockRelease($first, $old['runID'], $old['token']));
    assert_same($new['runID'], g2ml_runLockHolder($first)['runID']);

    // Release the lock and clear the runs.
    assert_true(g2ml_runLockRelease($second, $new['runID'], $new['token']));
    mysqli_query($first, 'DELETE FROM `tblUpgradeRuns`');
});

// Test: lock (W3): four separate PHP processes racing for one stale lock give exactly one winner
test('lock (W3): four separate PHP processes racing for one stale lock give exactly one winner', function () use (&$g2mlW3, $socket, $host, $port, $user, $password): void
{
    $first = g2ml_w3_connect($g2mlW3['a']);
    $old   = g2ml_runLockAcquire($first);
    assert_true($old['acquired']);
    g2ml_w3_age($first, $old['runID'], 30);

    $startAt = microtime(true) + 1.5; // Every child waits for this moment.
    $env     = array_merge($_ENV, array('G2ML_W3_CONNECTION' => json_encode(array(
        'socket' => $socket, 'host' => $host, 'port' => $port, 'database' => $g2mlW3['a'], 'user' => $user, 'password' => $password, 'startAt' => $startAt,
    ))));
    $env['PATH'] = (string) getenv('PATH');
    $child = dirname(__DIR__) . '/fixtures/ledger_race_child.php';
    $procs = array();
    $pipes = array();

    // Start four separate PHP processes.
    for ($n = 0; $n < 4; $n = $n + 1)
    {
        $procs[$n] = proc_open(array(PHP_BINARY, $child), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes[$n], null, $env);
        assert_true(is_resource($procs[$n]), 'child ' . $n . ' started');
    }

    // Start with no answers.
    $answers = array();

    // Collect what each process printed and close its pipes.
    for ($n = 0; $n < 4; $n = $n + 1)
    {
        $answers[] = trim((string) stream_get_contents($pipes[$n][1])) . trim((string) stream_get_contents($pipes[$n][2]));
        fclose($pipes[$n][1]);
        fclose($pipes[$n][2]);
        proc_close($procs[$n]);
    }

    // Exactly one process must have won.
    $winners = array_keys($answers, 'WON', true);
    assert_same(1, count($winners), 'answers: ' . implode(' | ', $answers));

    // Every other process must have lost because the lock was held.
    foreach ($answers as $answer)
    {
        assert_true($answer === 'WON' || $answer === 'LOST:held', 'unexpected answer ' . $answer);
    }

    // One row holds the lock, the old one is marked taken over, and nothing else was made.
    assert_same('1', g2ml_w3_value($first, 'SELECT COUNT(*) FROM `tblUpgradeRuns` WHERE `lockSlot` = 1'));
    assert_same('taken_over', g2ml_w3_value($first, 'SELECT `runStatus` FROM `tblUpgradeRuns` WHERE `runID` = ' . $old['runID']));
    assert_same('2', g2ml_w3_value($first, 'SELECT COUNT(*) FROM `tblUpgradeRuns`'));
    mysqli_query($first, 'DELETE FROM `tblUpgradeRuns`');
});

// Test: lock (W3): a missing table is an error, not a crash
test('lock (W3): a missing table is an error, not a crash', function () use (&$g2mlW3): void
{
    g2ml_w3_create($g2mlW3['lib']);
    $empty = g2ml_w3_connect($g2mlW3['lib']);

    // With no tables, asking for the lock must give an error and no holder.
    $answer = g2ml_runLockAcquire($empty);
    assert_false($answer['acquired']);
    assert_same('error', $answer['reason']);
    assert_same(null, g2ml_runLockHolder($empty));
    assert_same(null, g2ml_ledgerGet($empty, 'migration:x'));
    assert_same(array(), g2ml_ledgerAll($empty));
    assert_same(array(), g2ml_ledgerFindInterrupted($empty));
    assert_false(g2ml_ledgerRecordStart($empty, 'migration:x', 'migration', 'x.sql', ''));

    // The library makes the tables, and the lock then works.
    assert_true(g2ml_ledgerEnsureTables($empty));
    assert_true(g2ml_runLockAcquire($empty)['acquired']);
});

// Test: ledger (W3): a run that lost the lock cannot write the ledger (start, progress, finish, interrupted)
test('ledger (W3): a run that lost the lock cannot write the ledger (start, progress, finish, interrupted)', function () use (&$g2mlW3): void
{
    $conA = g2ml_w3_connect($g2mlW3['a']);
    $conB = g2ml_w3_connect($g2mlW3['a']);
    mysqli_query($conA, 'DELETE FROM `tblUpgradeLedger`');
    mysqli_query($conA, 'DELETE FROM `tblUpgradeRuns`');
    $sum = str_repeat('7', 64);
    $id  = g2ml_ledgerStepID('migration', '920_lockloss.sql');

    // Run A takes the lock and starts the step.
    $runA = g2ml_runLockAcquire($conA, array('via' => 'wizard'));
    assert_true($runA['acquired']);
    assert_true(g2ml_ledgerRecordStart($conA, $id, 'migration', '920_lockloss.sql', $sum, array(), $runA['runID'], $runA['token']));
    assert_same((string) $runA['runID'], (string) g2ml_ledgerGet($conA, $id)['runID']);
    assert_true(g2ml_ledgerRecordProgress($conA, $id, 2, $runA['runID'], $runA['token']));

    // Run A pauses; run B takes the lock over and starts the same step again.
    g2ml_w3_age($conA, $runA['runID'], 20);
    $runB = g2ml_runLockAcquire($conB, array('via' => 'wizard'), true);
    assert_same('taken-over', $runB['reason']);
    assert_true(g2ml_ledgerRecordStart($conB, $id, 'migration', '920_lockloss.sql', $sum, array(), $runB['runID'], $runB['token']));
    assert_true(g2ml_ledgerRecordProgress($conB, $id, 5, $runB['runID'], $runB['token']));

    // Run A wakes up: every write it tries is refused and B's row is untouched.
    assert_false(g2ml_ledgerRecordProgress($conA, $id, 99, $runA['runID'], $runA['token']), 'progress');
    assert_false(g2ml_ledgerRecordFinish($conA, $id, 'done', 99, 'Late.', $runA['runID'], $runA['token']), 'finish');
    assert_false(g2ml_ledgerMarkInterrupted($conA, $id, 'Late.', $runA['runID'], $runA['token']), 'interrupted');
    assert_false(g2ml_ledgerRecordStart($conA, $id, 'migration', '920_lockloss.sql', str_repeat('8', 64), array(), $runA['runID'], $runA['token']), 'start');
    $row = g2ml_ledgerGet($conB, $id);
    assert_same('started', $row['stepStatus']);
    assert_same('5', (string) $row['statementsDone']);
    assert_same((string) $runB['runID'], (string) $row['runID']);
    assert_same($sum, $row['fileChecksum']);
    assert_same(null, $row['outcomeMessage']);

    // A wrong token is refused too, and the real holder can still finish.
    assert_false(g2ml_ledgerRecordFinish($conB, $id, 'done', 9, '', $runB['runID'], 'not-the-token'));
    assert_true(g2ml_ledgerRecordFinish($conB, $id, 'done', 9, '', $runB['runID'], $runB['token']));
    assert_same('done', g2ml_ledgerGet($conB, $id)['stepStatus']);

    // Marking another dead run's step interrupted works for the current holder only.
    $other = g2ml_ledgerStepID('migration', '921_other.sql');
    assert_true(g2ml_ledgerRecordStart($conB, $other, 'migration', '921_other.sql', $sum, array('runID' => $runA['runID'])));
    assert_false(g2ml_ledgerMarkInterrupted($conB, $other, 'x', $runA['runID'], $runA['token']));
    assert_true(g2ml_ledgerMarkInterrupted($conB, $other, 'x', $runB['runID'], $runB['token']));

    // Release the lock and clear the ledger and the runs.
    assert_true(g2ml_runLockRelease($conB, $runB['runID'], $runB['token']));
    mysqli_query($conA, 'DELETE FROM `tblUpgradeLedger`');
    mysqli_query($conA, 'DELETE FROM `tblUpgradeRuns`');
});

// Test: ledger (W3): a write inside an open transaction is refused, not silently lost
test('ledger (W3): a write inside an open transaction is refused, not silently lost', function () use (&$g2mlW3): void
{
    $con = g2ml_w3_connect($g2mlW3['a']);
    mysqli_query($con, 'DELETE FROM `tblUpgradeLedger`');
    mysqli_query($con, 'DELETE FROM `tblUpgradeRuns`');
    $sum = str_repeat('6', 64);
    $id  = g2ml_ledgerStepID('migration', '922_trx.sql');

    // A write must be accepted and leave no refusal.
    assert_true(g2ml_ledgerRecordStart($con, $id, 'migration', '922_trx.sql', $sum), 'trx1');
    assert_same('', g2ml_ledgerLastRefusal());

    // Autocommit switched off.
    mysqli_autocommit($con, false);
    assert_false(g2ml_ledgerRecordFinish($con, $id, 'done', 1), 'trx2');
    assert_true(str_contains(g2ml_ledgerLastRefusal(), 'transaction'));
    assert_false(g2ml_ledgerRecordProgress($con, $id, 1), 'trx3');
    assert_false(g2ml_ledgerMarkInterrupted($con, $id), 'trx4');
    assert_false(g2ml_ledgerRecordMarked($con, 'seed:923_trx', 'seed', '923_trx.sql', $sum, 'baseline'), 'trx5');
    assert_false(g2ml_runLockRenew($con, 1, 'x'), 'trx6');
    assert_false(g2ml_runLockRelease($con, 1, 'x'), 'trx7');
    $refused = g2ml_runLockAcquire($con);
    assert_false($refused['acquired'], 'trx8');
    assert_same('in-transaction', $refused['reason']);
    mysqli_rollback($con);
    mysqli_autocommit($con, true);

    // An explicit transaction that has touched a table.
    mysqli_begin_transaction($con);
    mysqli_query($con, "UPDATE `tblUpgradeLedger` SET `statementsDone` = 1 WHERE `stepID` = '" . $id . "'");
    assert_false(g2ml_ledgerRecordFinish($con, $id, 'done', 1), 'trx9');
    assert_true(str_contains(g2ml_ledgerLastRefusal(), 'transaction'));
    mysqli_rollback($con);

    // A bare START TRANSACTION that has touched nothing yet is seen too.
    mysqli_query($con, 'START TRANSACTION');
    assert_false(g2ml_ledgerRecordFinish($con, $id, 'done', 1), 'bare start transaction');
    mysqli_query($con, 'ROLLBACK');

    // Outside any transaction it works again, and the earlier refusal changed nothing.
    assert_same('started', g2ml_ledgerGet($con, $id)['stepStatus']);
    assert_true(g2ml_ledgerRecordFinish($con, $id, 'done', 1), 'trx10');
    assert_same('', g2ml_ledgerLastRefusal());
    mysqli_query($con, 'DELETE FROM `tblUpgradeLedger`');
});

// Test: ledger (W3): a start refuses to reset a finished step that cannot run again, or one another live run is working on
test('ledger (W3): a start refuses to reset a finished step that cannot run again, or one another live run is working on', function () use (&$g2mlW3): void
{
    $con = g2ml_w3_connect($g2mlW3['a']);
    $two = g2ml_w3_connect($g2mlW3['a']);
    mysqli_query($con, 'DELETE FROM `tblUpgradeLedger`');
    mysqli_query($con, 'DELETE FROM `tblUpgradeRuns`');
    $sum = str_repeat('5', 64);

    // Done, baseline and adopted migrations are never started again.
    foreach (array('done', 'baseline', 'adopted') as $index => $status)
    {
        $id = 'migration:93' . $index . '_x';

        // A step recorded as done must start and finish.
        if ($status === 'done')
        {
            assert_true(g2ml_ledgerRecordStart($con, $id, 'migration', '93' . $index . '_x.sql', $sum));
            assert_true(g2ml_ledgerRecordFinish($con, $id, 'done', 1));
        }
        else
        {
            assert_true(g2ml_ledgerRecordMarked($con, $id, 'migration', '93' . $index . '_x.sql', $sum, $status));
        }

        assert_false(g2ml_ledgerRecordStart($con, $id, 'migration', '93' . $index . '_x.sql', str_repeat('4', 64)), $status . ' migration');
        assert_true(str_contains(g2ml_ledgerLastRefusal(), 're-runnable'));
        assert_same($status, g2ml_ledgerGet($con, $id)['stepStatus']);
        assert_same($sum, g2ml_ledgerGet($con, $id)['fileChecksum']);
        // A re-runnable step (a seed) may be started again.
        assert_true(g2ml_ledgerRecordStart($con, $id, 'seed', '93' . $index . '_x.sql', str_repeat('4', 64), array(), 0, '', true), $status . ' seed');
        assert_same('started', g2ml_ledgerGet($con, $id)['stepStatus']);
    }

    // A step started by another run that is alive cannot be taken by a different run.
    $live = g2ml_runLockAcquire($con, array('via' => 'wizard'));
    $id   = 'migration:940_live';
    assert_true(g2ml_ledgerRecordStart($con, $id, 'migration', '940_live.sql', $sum, array(), $live['runID'], $live['token']));
    assert_false(g2ml_ledgerRecordStart($two, $id, 'migration', '940_live.sql', $sum, array('runID' => $live['runID'] + 100)));
    assert_same((string) $live['runID'], (string) g2ml_ledgerGet($con, $id)['runID']);
    // The same run may start it again (a retry within the run).
    assert_true(g2ml_ledgerRecordStart($con, $id, 'migration', '940_live.sql', $sum, array(), $live['runID'], $live['token']));
    // Once that run has gone quiet, another can take the step.
    g2ml_w3_age($con, $live['runID'], 20);
    assert_true(g2ml_ledgerRecordStart($two, $id, 'migration', '940_live.sql', $sum, array('runID' => $live['runID'] + 100)));
    assert_same((string) ($live['runID'] + 100), (string) g2ml_ledgerGet($con, $id)['runID']);

    // Clear the ledger and the runs.
    mysqli_query($con, 'DELETE FROM `tblUpgradeLedger`');
    mysqli_query($con, 'DELETE FROM `tblUpgradeRuns`');
});

// Test: migration 060 (W3): schema, migration and the library end in the same shape; running it twice changes nothing
test('migration 060 (W3): schema, migration and the library end in the same shape; running it twice changes nothing', function () use (&$g2mlW3): void
{
    g2ml_w3_create($g2mlW3['schema']);
    g2ml_w3_create($g2mlW3['mig']);
    $schema = g2ml_w3_connect($g2mlW3['schema']);
    $mig    = g2ml_w3_connect($g2mlW3['mig']);
    $lib    = g2ml_w3_connect($g2mlW3['lib']);

    // Make the two tables from the schema file and from the migration.
    g2ml_w3_file($schema, 'schema/060_upgrade_ledger.sql');
    g2ml_w3_file($mig, 'migrations/060_upgrade_ledger.sql');

    // The schema file, the migration and the library must all give the same two tables.
    $shape = g2ml_w3_shape($schema);
    assert_same(2, count($shape['tables']));
    assert_same($shape, g2ml_w3_shape($mig), 'schema file and migration');
    assert_same($shape, g2ml_w3_shape($lib), 'the library creating its own tables');

    // Running either again changes nothing, and keeps the rows that are there.
    mysqli_query($mig, "INSERT INTO `tblUpgradeLedger` (`stepID`, `stepKind`, `fileName`, `stepStatus`, `recordedAt`) VALUES ('migration:x', 'migration', 'x.sql', 'done', UTC_TIMESTAMP())");
    g2ml_w3_file($mig, 'migrations/060_upgrade_ledger.sql');
    g2ml_w3_file($mig, 'migrations/060_upgrade_ledger.sql');
    g2ml_w3_file($schema, 'schema/060_upgrade_ledger.sql');
    assert_same($shape, g2ml_w3_shape($mig));
    assert_same($shape, g2ml_w3_shape($schema));
    assert_same('1', g2ml_w3_value($mig, 'SELECT COUNT(*) FROM `tblUpgradeLedger`'));

    // Both tables are InnoDB with the project's collation.
    assert_same('2', g2ml_w3_value($schema, "SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `ENGINE` = 'InnoDB' AND `TABLE_COLLATION` = 'utf8mb4_unicode_ci'"));
});

// Test: undo 060 (W3): removes only what the migration made, refuses while there are rows, and is safe twice
test('undo 060 (W3): removes only what the migration made, refuses while there are rows, and is safe twice', function () use (&$g2mlW3): void
{
    $conn = g2ml_w3_connect($g2mlW3['mig']);

    // A table that was already there, to show the undo leaves it alone.
    mysqli_query($conn, 'DELETE FROM `tblUpgradeLedger`');
    mysqli_query($conn, 'CREATE TABLE `tblW3Bystander` (`id` INT NOT NULL PRIMARY KEY, `note` VARCHAR(20) NOT NULL) ENGINE=InnoDB');
    mysqli_query($conn, "INSERT INTO `tblW3Bystander` VALUES (1, 'stays')");
    $bystander = g2ml_w3_value($conn, "SELECT CONCAT(`id`, `note`) FROM `tblW3Bystander`");

    // Read the outcome the undo file leaves behind.
    $outcome = function () use ($conn): string
    {
        return g2ml_w3_value($conn, 'SELECT @g2ml_undo_outcome');
    };

    // A row in either table makes the undo refuse and change nothing.
    mysqli_query($conn, "INSERT INTO `tblUpgradeRuns` (`lockSlot`, `lockTokenHash`, `startedAt`, `heartbeatAt`) VALUES (1, REPEAT('a', 64), UTC_TIMESTAMP(), UTC_TIMESTAMP())");
    $before = g2ml_w3_shape($conn);
    g2ml_w3_file($conn, 'migrations_undo/060_upgrade_ledger.sql');
    assert_true(str_starts_with($outcome(), 'REFUSED'), $outcome());
    assert_same($before, g2ml_w3_shape($conn));
    assert_same('1', g2ml_w3_value($conn, 'SELECT COUNT(*) FROM `tblUpgradeRuns`'));

    // Clear the runs and add a ledger row; the undo file must refuse while rows exist.
    mysqli_query($conn, 'DELETE FROM `tblUpgradeRuns`');
    mysqli_query($conn, "INSERT INTO `tblUpgradeLedger` (`stepID`, `stepKind`, `fileName`, `stepStatus`, `recordedAt`) VALUES ('migration:x', 'migration', 'x.sql', 'done', UTC_TIMESTAMP())");
    g2ml_w3_file($conn, 'migrations_undo/060_upgrade_ledger.sql');
    assert_true(str_starts_with($outcome(), 'REFUSED'), $outcome());
    assert_same($before, g2ml_w3_shape($conn));

    // Empty tables go; the bystander stays.
    mysqli_query($conn, 'DELETE FROM `tblUpgradeLedger`');
    g2ml_w3_file($conn, 'migrations_undo/060_upgrade_ledger.sql');
    assert_true(str_starts_with($outcome(), 'Undone'), $outcome());
    assert_same(array('tblW3Bystander'), array_column(mysqli_fetch_all(mysqli_query($conn, 'SELECT `TABLE_NAME` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE()'), MYSQLI_ASSOC), 'TABLE_NAME'));
    assert_same($bystander, g2ml_w3_value($conn, "SELECT CONCAT(`id`, `note`) FROM `tblW3Bystander`"));

    // Twice is safe.
    g2ml_w3_file($conn, 'migrations_undo/060_upgrade_ledger.sql');
    assert_true(str_starts_with($outcome(), 'Nothing'), $outcome());

    // And the migration puts them back as before.
    g2ml_w3_file($conn, 'migrations/060_upgrade_ledger.sql');
    $schemaConn = g2ml_w3_connect($g2mlW3['schema']);
    $withBystander = g2ml_w3_shape($conn);
    assert_same(3, count($withBystander['tables']));
    $withBystander['tables']  = array_values(array_filter($withBystander['tables'], function (array $row): bool { return $row[0] !== 'tblW3Bystander'; }));
    $withBystander['columns'] = array_values(array_filter($withBystander['columns'], function (array $row): bool { return $row[0] !== 'tblW3Bystander'; }));
    $withBystander['indexes'] = array_values(array_filter($withBystander['indexes'], function (array $row): bool { return $row[0] !== 'tblW3Bystander'; }));
    assert_same(g2ml_w3_shape($schemaConn), $withBystander);
});
