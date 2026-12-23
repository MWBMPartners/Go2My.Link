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
 * 🧪 Two-server tests — rights, and what goes wrong on connecting (L6, #383)
 * ============================================================================
 *
 * 1. A database user on the old server that IS allowed to write: the library
 *    must still not be able to change anything, because of its guard (only
 *    reading statements are sent) and its read-only transaction (the old server
 *    itself refuses any write). Both layers are tried on their own.
 * 2. A user that may only read works too, and the old server refuses a write
 *    for it as well.
 * 3. A wrong password, an unknown user, a wrong database and a port nobody
 *    listens on each give the plain sentence for the right error number, and
 *    no sentence, answer or log line holds the password.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (L6)
 * ============================================================================
 */

declare(strict_types=1);

/**
 * The counts and a fingerprint of the old database as the old server's own
 * root sees them, to prove nothing changed.
 *
 * @return array<string, string>
 */
function g2ml_ts_old_state(): array
{
    global $g2mlTs;

    // Open the old server as its own root user so we can see every table.
    $root  = g2ml_ts_root('old');
    $state = [];

    // Go through every table in the old database.
    foreach (g2ml_ts_rows($root, "SELECT `TABLE_NAME` AS `t` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = '" . $g2mlTs['oldDb'] . "' ORDER BY `TABLE_NAME`") as $row)
    {
        $table = (string) $row['t'];
        $names = [];

        // Collect the column names of this table, in their stored order.
        foreach (g2ml_ts_rows($root, "SELECT `COLUMN_NAME` AS `c` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = '" . $g2mlTs['oldDb'] . "' AND `TABLE_NAME` = '" . $table . "' ORDER BY `ORDINAL_POSITION`") as $column)
        {
            $names[] = (string) $column['c'];
        }

        // Keep a fingerprint of the table, so any later change to it shows up.
        $state[$table] = g2ml_ts_snapshot($root, $g2mlTs['oldDb'], $table, $names);
    }

    return $state;
}

// Check that a user who is allowed to write still cannot change anything through the library's guard.
test('#383 L6 a user that may WRITE: the library\'s guard refuses every writing statement, nothing in the old database changes', function () use (&$g2mlTs): void
{
    $before = g2ml_ts_old_state();
    $answer = g2ml_ts_open(g2ml_ts_settings(['user' => $g2mlTs['rwUser']]), $g2mlTs['rwPassword']);

    // The library must open the connection for this writing user.
    assert_true($answer['ok'], $answer['message']);

    // Prove first that this user really can write on its own: a second, plain
    // connection (not the library's) can insert into the decoy table.
    $server = g2ml_ts_server('old');
    $plain  = g2ml_test_connect(false, (string) $server['host'], (int) $server['port'], $g2mlTs['oldDb'], $g2mlTs['rwUser'], $g2mlTs['rwPassword']);
    assert_true($plain instanceof mysqli, 'the writing user can sign in plainly');
    assert_true(mysqli_query($plain, 'INSERT INTO `ts_decoy` (`id`) VALUES (2)') === true, 'and really is allowed to write');
    mysqli_query($plain, 'DELETE FROM `ts_decoy` WHERE `id` = 2');
    mysqli_close($plain);

    // Every kind of writing statement that the guard has to refuse.
    $statements = [
        "INSERT INTO `ts_decoy` (`id`) VALUES (3)",
        "UPDATE `tblActivityLog` SET `logAction` = 'changed' WHERE `logUID` = 1",
        'DELETE FROM `ts_decoy`',
        'DROP TABLE `ts_decoy`',
        "CREATE TABLE `ts_new` (`id` int)",
        'TRUNCATE TABLE `ts_decoy`',
        'CALL `anything`()',
        'SELECT 1; DELETE FROM `ts_decoy`',
        '/* a comment */ DELETE FROM `ts_decoy`',
        "SELECT * FROM `ts_decoy` INTO OUTFILE '/tmp/g2ml_ts_out.txt'",
        'GRANT ALL ON *.* TO `x`',
    ];

    // Send each statement through the guard.
    foreach ($statements as $sql)
    {
        $result = g2ml_ts_guarded($answer['link'], $sql);

        // The guard must refuse it, with the right code, before anything reaches the server.
        assert_false($result['ok'], 'refused: ' . $sql);
        assert_same('statement_refused', $result['code'], $sql);
        assert_same(0, $result['number'], 'refused before it was sent: ' . $sql);
    }

    // Without the read-only transaction the query function refuses, even for a read.
    $noTransaction = g2ml_oldSourceQuery($answer['link'], 'SELECT 1');
    assert_false($noTransaction['ok']);
    assert_same('no_read_only_transaction', $noTransaction['code']);

    // The set-up statement runner has the same guard.
    $direct = g2ml_oldSourceRunStatement($answer['link'], 'DELETE FROM `ts_decoy`');
    assert_false($direct['ok']);
    assert_same('statement_refused', $direct['code']);

    // Close the connection the library gave us.
    $answer['link']->close();

    // Nothing in the old database may have changed, and the decoy table keeps its one row.
    assert_same($before, g2ml_ts_old_state(), 'every table of the old database is exactly as before');
    assert_same('1', (string) g2ml_ts_value(g2ml_ts_root('old'), 'SELECT COUNT(*) FROM `' . $g2mlTs['oldDb'] . '`.`ts_decoy`'));
});

// Check that the old server itself still refuses writes even if the guard were skipped.
test('#383 L6 a user that may WRITE: if the guard were skipped, the old server itself still refuses, in the session and in the read-only transaction', function () use (&$g2mlTs): void
{
    $before = g2ml_ts_old_state();
    $answer = g2ml_ts_open(g2ml_ts_settings(['user' => $g2mlTs['rwUser']]), $g2mlTs['rwPassword']);

    // The library must open the connection for this writing user.
    assert_true($answer['ok'], $answer['message']);

    // Take the raw connection and make errors come back as values instead of exceptions.
    $link = $answer['link'];
    mysqli_report(MYSQLI_REPORT_OFF);

    // The statements the old server must refuse on its own.
    $refused = [
        "INSERT INTO `ts_decoy` (`id`) VALUES (4)",
        "UPDATE `tblActivityLog` SET `logAction` = 'changed' WHERE `logUID` = 1",
        'DELETE FROM `ts_decoy`',
        'DROP TABLE `ts_decoy`',
        'CREATE TABLE `ts_new` (`id` int)',
        'TRUNCATE TABLE `ts_decoy`',
        'ALTER TABLE `ts_decoy` ADD COLUMN `x` int',
    ];

    // 1. Straight on the connection as the library hands it over (read-only for the whole session).
    foreach ($refused as $sql)
    {
        $done = @mysqli_query($link, $sql);
        assert_true($done === false, 'the old server refuses it in the session: ' . $sql . ' (error ' . mysqli_errno($link) . ')');
        assert_same(1792, mysqli_errno($link), 'error 1792 "cannot execute in a read only transaction": ' . $sql);
    }

    // 2. Inside the library's own read-only transaction, with the session setting
    //    taken off. Only the statements that change rows are tried here: a
    //    statement that changes the table's DEFINITION (DROP, CREATE, ALTER,
    //    TRUNCATE) ends any transaction first on both servers, so the
    //    transaction cannot stop those. For those, the session setting (tried
    //    above) and the guard are what protect the old database.
    mysqli_query($link, 'SET SESSION TRANSACTION READ WRITE');

    // Only the statements that change rows are tried inside the transaction.
    $rowStatements = [$refused[0], $refused[1], $refused[2]];

    // Try them inside the library's own read-only transaction and note each result.
    $inside = g2ml_oldSourceReadOnly($link, function (mysqli $inner) use ($rowStatements): array
    {
        $numbers = [];

        // Run each row-changing statement and note whether it failed and with which error number.
        foreach ($rowStatements as $sql)
        {
            $done      = @mysqli_query($inner, $sql);
            $numbers[] = [$done === false, mysqli_errno($inner)];
        }

        return $numbers;
    });

    // The transaction must have started and given back its notes.
    assert_true(is_array($inside), 'the read-only transaction could start');

    // Every statement must have been refused with error 1792.
    foreach ($inside as $index => $pair)
    {
        assert_true($pair[0], 'refused inside the read-only transaction: ' . $rowStatements[$index]);
        assert_same(1792, $pair[1], 'error 1792 inside the transaction: ' . $rowStatements[$index]);
    }

    // Close the connection the library gave us.
    $link->close();

    // The old database must be exactly as before, and the decoy row must still be there.
    assert_same($before, g2ml_ts_old_state(), 'the old database is exactly as before');
    assert_same('1', (string) g2ml_ts_value(g2ml_ts_root('old'), 'SELECT COUNT(*) FROM `' . $g2mlTs['oldDb'] . '`.`ts_decoy`'), 'the decoy table is still there with its one row');
});

// Check that a user who can only read works, and that its writes are refused.
test('#383 L6 a user that may only SELECT works: reads succeed, writes are refused by the old server and by the guard', function () use (&$g2mlTs): void
{
    $before = g2ml_ts_old_state();
    $answer = g2ml_ts_open(g2ml_ts_settings(), $g2mlTs['roPassword']);

    // The library must open the connection for the read-only user.
    assert_true($answer['ok'], $answer['message']);

    // A count of the activity log through the guard must succeed and match the real count.
    $count = g2ml_ts_guarded($answer['link'], 'SELECT COUNT(*) AS `n` FROM `tblActivityLog`');
    assert_true($count['ok'], $count['message']);
    assert_same((string) g2ml_ts_value(g2ml_ts_root('old'), 'SELECT COUNT(*) FROM `' . $g2mlTs['oldDb'] . '`.`tblActivityLog`'), (string) $count['rows'][0]['n']);

    // A read with a value filled in must succeed and find exactly one row.
    $withValue = g2ml_ts_guarded($answer['link'], 'SELECT `logUID` FROM `tblActivityLog` WHERE `logUID` = ?', [1]);
    assert_true($withValue['ok'], $withValue['message']);
    assert_same(1, count($withValue['rows']));

    // A delete through the guard must be refused.
    $refused = g2ml_ts_guarded($answer['link'], 'DELETE FROM `ts_decoy`');
    assert_false($refused['ok']);
    assert_same('statement_refused', $refused['code']);

    // Also try a delete straight on the connection; the old server must refuse it.
    mysqli_report(MYSQLI_REPORT_OFF);
    $done = @mysqli_query($answer['link'], 'DELETE FROM `ts_decoy`');
    assert_true($done === false, 'the old server refuses the write');
    assert_true(in_array(mysqli_errno($answer['link']), [1792, 1142], true), 'error ' . mysqli_errno($answer['link']));

    // A table it may not read at all (a table in another database).
    $other = g2ml_ts_guarded($answer['link'], 'SELECT COUNT(*) FROM `mysql`.`user`');
    assert_false($other['ok'], 'another database is not readable');
    assert_true(in_array($other['number'], [1142, 1143, 1044], true), 'number ' . $other['number']);
    assert_same(g2ml_oldSourceErrorSentence($other['number']), $other['message']);

    // Close the connection the library gave us.
    $answer['link']->close();

    // The old database must be exactly as before.
    assert_same($before, g2ml_ts_old_state());
});

// Check that a wrong password or unknown user gives error 1045, the plain sentence, and no password anywhere.
test('#383 L6 a wrong password and an unknown user give 1045 and the plain sentence, and no password anywhere', function () use (&$g2mlTs): void
{
    $logFile = sys_get_temp_dir() . '/g2ml_ts_errorlog_' . bin2hex(random_bytes(4)) . '.txt';
    $g2mlTs['files'][] = $logFile;
    $oldLog = ini_set('error_log', $logFile);

    // Use an invented wrong password and keep the session notes for the later search.
    $wrongPassword = 'Wrong-Invented-Pass-77';
    $session       = [];
    $wrong         = g2ml_ts_open(g2ml_ts_settings(), $wrongPassword, $session);

    // A wrong password must give 1045 with the plain sentence.
    assert_false($wrong['ok']);
    assert_same(1045, $wrong['number']);
    assert_same('cannot_connect', $wrong['code']);
    assert_same(g2ml_oldSourceErrorSentence(1045) , $wrong['message']);
    assert_contains('user name or password was not accepted', $wrong['message']);
    assert_same(null, $wrong['link']);

    // An unknown user must be turned away in the same way.
    $unknown = g2ml_ts_open(g2ml_ts_settings(['user' => 'g2ml_ts_nobody']), $wrongPassword);

    // It must give the same error and the very same sentence.
    assert_false($unknown['ok']);
    assert_same(1045, $unknown['number']);
    assert_same($wrong['message'], $unknown['message'], 'the same sentence: a stranger learns nothing about which user names exist');

    // The right user name with the other user's right password is just as wrong.
    $swapped = g2ml_ts_open(g2ml_ts_settings(), $g2mlTs['rwPassword']);
    assert_false($swapped['ok']);
    assert_same(1045, $swapped['number']);

    // Gather every answer and note, then make sure no password shows up in any of them.
    $everything = json_encode([$wrong, $unknown, $swapped, $session, $g2mlTs['warnings']]);
    assert_false(str_contains($everything, $wrongPassword), 'the typed password is nowhere in the answers, the session or the PHP warnings');
    assert_false(str_contains($everything, $g2mlTs['rwPassword']));
    assert_false(str_contains($everything, $g2mlTs['roPassword']));

    // And not in the server log.
    if ($oldLog !== false)
    {
        ini_set('error_log', (string) $oldLog);
    }

    // Read the server log, if one was written.
    $logged = '';

    // Only read the log when the file exists.
    if (is_file($logFile))
    {
        $logged = (string) file_get_contents($logFile);
    }

    // The wrong password and the real passwords must not be in the log.
    assert_false(str_contains($logged, $wrongPassword), 'not in the error log');
    assert_false(str_contains($logged, $g2mlTs['rwPassword']), 'not in the error log');
});

// Check the error numbers for a wrong database name.
test('#383 L6 the wrong database: 1044 for a user that has no right to the name, 1049 where the user may look and there is none', function () use (&$g2mlTs): void
{
    $nobody = g2ml_ts_open(g2ml_ts_settings(['database' => 'g2ml_ts_no_such_db']), $g2mlTs['roPassword']);

    // A user with rights on one database only must be told it has no right to the other.
    assert_false($nobody['ok']);
    assert_same(1044, $nobody['number'], 'a user with rights only on one database is told it has no right to the other');
    assert_same(g2ml_oldSourceErrorSentence(1044), $nobody['message']);
    assert_contains('not allowed to use that database', $nobody['message']);

    // The root account may use any name, so the name that is not there is reported as missing.
    $server = g2ml_ts_server('old');
    $root   = g2ml_ts_open(g2ml_ts_settings(['user' => 'root', 'database' => 'g2ml_ts_no_such_db']), (string) $server['password']);

    // The root account may look at any name, so the missing database is reported as missing.
    assert_false($root['ok']);
    assert_same(1049, $root['number']);
    assert_same(g2ml_oldSourceErrorSentence(1049), $root['message']);
    assert_contains('no database with that name', $root['message']);
    assert_false(str_contains(json_encode($root), (string) $server['password']), 'not even the root password is in the answer');
});

// Check the plain sentences for a closed port and for a name that cannot be looked up.
test('#383 L6 a port nobody listens on, and a name nobody can look up, give plain sentences', function () use (&$g2mlTs): void
{
    $closed = g2ml_ts_open(g2ml_ts_settings(['port' => 3999]), $g2mlTs['roPassword']);

    // A closed port must give a "could not be reached" sentence and no password.
    assert_false($closed['ok']);
    assert_true(in_array($closed['number'], [2002, 2003], true), 'number ' . $closed['number']);
    assert_same(g2ml_oldSourceErrorSentence($closed['number']), $closed['message']);
    assert_contains('could not be reached', $closed['message']);
    assert_false(str_contains(json_encode($closed), $g2mlTs['roPassword']));

    // A host name that does not exist must give the host-not-found sentence.
    $unknown = g2ml_ts_open(g2ml_ts_settings(['host' => 'g2ml-ts-no-such-server.invalid']), $g2mlTs['roPassword']);

    // It must fail with the host-not-found code and the matching sentence.
    assert_false($unknown['ok']);
    assert_same('host_not_found', $unknown['code']);
    assert_same(g2ml_oldSourceRuleSentence('host_not_found'), $unknown['message']);

    // A port number that is not allowed must be refused with its own code.
    $badPort = g2ml_ts_open(g2ml_ts_settings(['port' => 80]), $g2mlTs['roPassword']);
    assert_false($badPort['ok']);
    assert_same('port_invalid', $badPort['code']);
});
