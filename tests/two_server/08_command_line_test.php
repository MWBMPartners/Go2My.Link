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
 * 🧪 Two-server tests — the real command-line program (L8, #383)
 * ============================================================================
 *
 * Runs web/_sql/move_old_data.php as a CHILD PROCESS, exactly as the owner
 * would, over the two servers: --copy-from-old (with --then-move), --finish,
 * the encryption defaults for the NEW server, and the refusals. The new
 * server's sign-in comes from the G2ML_MOVE_DB_* environment variables, the old
 * password from G2ML_OLD_PASSWORD. The old server's invented read-only user and
 * password are checked never to appear in anything the program prints.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (L8)
 * ============================================================================
 */

declare(strict_types=1);

/**
 * Run the program as a child process.
 *
 * @param  array<int, string>    $arguments
 * @param  array<string, string> $environment  Extra environment variables.
 * @return array{exit: int, out: string, err: string, command: string}
 */
function g2ml_ts_cli(array $arguments, array $environment = []): array
{
    $command = array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/web/_sql/move_old_data.php'], $arguments);
    $env     = array_merge(['PATH' => (string) getenv('PATH')], $environment);
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);

    // Stop when the program could not be started.
    if (!is_resource($process))
    {
        throw new RuntimeException('Could not start the program');
    }

    // Close its input, read everything it printed and wrote as errors, and wait for it to finish.
    fclose($pipes[0]);
    $out  = (string) stream_get_contents($pipes[1]);
    $err  = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);

    return ['exit' => $exit, 'out' => $out, 'err' => $err, 'command' => implode(' ', $command)];
}

/**
 * The options every copy run needs.
 *
 * @param  string $oldDb
 * @param  string $tempDb
 * @param  string $siteDb
 * @return array<int, string>
 */
function g2ml_ts_cli_base(string $oldDb, string $tempDb, string $siteDb): array
{
    global $g2mlTs;

    // Find the old server's address.
    $old = g2ml_ts_server('old');

    return [
        '--old-db=' . $oldDb,
        '--old-host=' . $old['host'],
        '--old-port=' . $old['port'],
        '--old-user=' . $g2mlTs['roUser'],
        '--old-private-network',
        '--old-ca-file=' . $g2mlTs['caFile'],
        '--temp-db=' . $tempDb,
        '--new-db=' . $siteDb,
    ];
}

/**
 * The environment of the child: the new server's sign-in and the old password.
 *
 * @return array<string, string>
 */
function g2ml_ts_cli_env(): array
{
    global $g2mlTs;

    // Make sure the new server's test user exists, then find the new server's address.
    g2ml_ts_make_new_user();
    $new = g2ml_ts_server('new');

    return [
        'G2ML_MOVE_DB_HOST' => (string) $new['host'],
        'G2ML_MOVE_DB_PORT' => (string) $new['port'],
        'G2ML_MOVE_DB_USER' => 'g2ml_ts_newuser',
        'G2ML_MOVE_DB_PASS' => (string) $g2mlTs['newUserPass'],
        'G2ML_OLD_PASSWORD' => $g2mlTs['roPassword'],
        // The test site already has its global administrator (D-134), so the program asks for them.
        'G2ML_ADMIN_USER'     => (string) $g2mlTs['admin']['username'],
        'G2ML_ADMIN_PASSWORD' => (string) $g2mlTs['admin']['password'],
    ];
}

/**
 * Everything one run printed must be free of the passwords.
 *
 * @param  array<string, mixed> $run
 * @return void
 */
function g2ml_ts_cli_assert_no_secrets(array $run): void
{
    global $g2mlTs;

    // The new user's password is read once, as the letter x when none is set, so an empty string is never searched for.
    if (isset($g2mlTs['newUserPass'])) // The test made a new user password.
    {
        $newUserPassword = $g2mlTs['newUserPass']; // Use it.
    }
    else // None was made.
    {
        $newUserPassword = 'x'; // A stand-in so the search below has something to look for.
    }

    // None of the passwords may appear in the output, the error output or the command line.
    foreach ([$g2mlTs['roPassword'], (string) $newUserPassword, $g2mlTs['rwPassword'], (string) $g2mlTs['admin']['password']] as $secret)
    {
        assert_false(str_contains($run['out'], $secret), 'not in the output');
        assert_false(str_contains($run['err'], $secret), 'not in the error output');
        assert_false(str_contains($run['command'], $secret), 'not in the command line');
    }
}

// Set up an old database with the empty handle put right, a new site and a temporary database.
test('#383 L8 command line set-up: an old database with the empty handle put right, a new site, a temporary database', function () use (&$g2mlTs): void
{
    $suffix = $g2mlTs['suffix'];
    $old    = g2ml_ts_root('old');

    // Names for the old database, the new site and the temporary database.
    $g2mlTs['cli'] = ['old' => 'g2ml_ts_cliold_' . $suffix, 'site' => 'g2ml_ts_clisite_' . $suffix, 'temp' => 'g2ml_ts_clitmp_' . $suffix];

    // Make the old database, load the fixture into it and add history rows.
    g2ml_ts_create_database('old', $g2mlTs['cli']['old']);
    g2ml_ts_load_fixture('old', $g2mlTs['cli']['old'], $g2mlTs['fixtureNew']);
    g2ml_ts_exec($old, 'UPDATE `' . $g2mlTs['cli']['old'] . "`.`tblCustomerOrg` SET `custOrgHandle` = 'fx-fixed-ts' WHERE `custOrgHandle` IS NULL");
    $high = (int) g2ml_ts_value($old, 'SELECT MAX(`logUID`) FROM `' . $g2mlTs['cli']['old'] . '`.`tblActivityLog`');
    g2ml_ts_add_history($old, $g2mlTs['cli']['old'], $high + 1, $high + 1500);
    g2ml_ts_exec($old, 'GRANT SELECT ON `' . $g2mlTs['cli']['old'] . "`.* TO '" . $g2mlTs['roUser'] . "'@'%'");

    // Make the new site, the temporary database and the new server's test user.
    g2ml_ts_new_site($g2mlTs['cli']['site']);
    g2ml_ts_create_database('new', $g2mlTs['cli']['temp']);
    g2ml_ts_make_new_user();

    // No table may exist in the temporary database yet.
    assert_same('0', g2ml_ts_value(g2ml_ts_root('new'), "SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = '" . $g2mlTs['cli']['temp'] . "'"));
});

// A password-like option is refused with exit 2, and nothing of its value is printed.
test('#383 L8 command line: a password-like option is refused with exit 2, and nothing of its value is printed', function () use (&$g2mlTs): void
{
    $secret = 'Leaky-Invented-Pass-9';

    // Try each password-like option.
    foreach (['--old-password=' . $secret, '--password=' . $secret, '--new-pass=' . $secret] as $option)
    {
        $run = g2ml_ts_cli(array_merge(g2ml_ts_cli_base($g2mlTs['cli']['old'], $g2mlTs['cli']['temp'], $g2mlTs['cli']['site']), ['--copy-from-old', $option]), g2ml_ts_cli_env());

        // It exits with 2, never repeats the value, and says passwords are never taken from the command line.
        assert_same(2, $run['exit'], $option);
        assert_false(str_contains($run['out'] . $run['err'], $secret), 'the value is not repeated: ' . $option);
        assert_contains('never taken from the command line', $run['err']);
    }

    // Nothing was copied.
    assert_same('0', g2ml_ts_value(g2ml_ts_root('new'), "SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = '" . $g2mlTs['cli']['temp'] . "'"), 'nothing was copied');
});

// The new server is checked by default on a remote host, so the self-signed new server is refused without a certificate file and nothing is copied.
test('#383 L8 command line: the new server is checked by default on a remote host, so the self-signed new server is refused without --new-ca-file and nothing is copied', function () use (&$g2mlTs): void
{
    $run = g2ml_ts_cli(array_merge(g2ml_ts_cli_base($g2mlTs['cli']['old'], $g2mlTs['cli']['temp'], $g2mlTs['cli']['site']), ['--copy-from-old', '--then-move']), g2ml_ts_cli_env());

    assert_same(1, $run['exit'], $run['out'] . $run['err']);
    assert_contains('checked certificate', $run['err']);
    assert_contains('certificate', $run['err']);
    $madeTableNames = g2ml_ts_value(g2ml_ts_root('new'), "SELECT GROUP_CONCAT(`TABLE_NAME`) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = '" . $g2mlTs['cli']['temp'] . "'"); // The names of any tables in the temporary database, null when there are none.
    if (!isset($madeTableNames)) // The query gave nothing back.
    {
        $madeTableNames = ''; // Nothing means no table, so compare an empty string.
    }
    assert_same('', $madeTableNames, 'no table was made'); // The refused run left no table behind.
    assert_same('0', g2ml_ts_value(g2ml_ts_root('new'), 'SELECT COUNT(*) FROM `' . $g2mlTs['cli']['site'] . '`.`tblShortURLs`'), 'nothing moved');
    g2ml_ts_cli_assert_no_secrets($run);
});

// The copy and move over both servers with the certificate file ends with PASS and exit 0.
test('#383 L8 command line: --copy-from-old --then-move over the two servers with --new-ca-file ends with PASS (accepted) and exit 0', function () use (&$g2mlTs): void
{
    $oldDb = $g2mlTs['cli']['old'];
    $site  = $g2mlTs['cli']['site'];
    $temp  = $g2mlTs['cli']['temp'];

    // Run the copy and the move with every acceptance given.
    $run = g2ml_ts_cli(array_merge(
        g2ml_ts_cli_base($oldDb, $temp, $site),
        ['--new-ca-file=' . $g2mlTs['caFile'], '--links-owner=Salem874', '--accept-request-data', '--accept-link-decisions', '--accept-history-decisions', '--copy-from-old', '--then-move']
    ), g2ml_ts_cli_env());

    // It exits with 0, connects read-only, says PASS and holds no secrets.
    assert_same(0, $run['exit'], "exit code\n" . substr($run['out'], -1500) . "\n" . $run['err']);
    assert_contains('Connected to the old database (read-only).', $run['out']);
    assert_contains('PASS (accepted)', $run['out']);
    g2ml_ts_cli_assert_no_secrets($run);

    // Count the history rows in the old database.
    $oldRoot = g2ml_ts_root('old');
    $newRoot = g2ml_ts_root('new');
    $rows    = (string) g2ml_ts_value($oldRoot, 'SELECT COUNT(*) FROM `' . $oldDb . '`.`tblActivityLog`');

    // The copy and the site hold every history row, and the links arrived.
    assert_same($rows, (string) g2ml_ts_value($newRoot, 'SELECT COUNT(*) FROM `' . $temp . '`.`tblActivityLog`'), 'the copy holds every history row');
    assert_same($rows, (string) g2ml_ts_value($newRoot, 'SELECT COUNT(*) FROM `' . $site . "`.`tblActivityLog` WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') IS NOT NULL"), 'and they all arrived in the new site');
    assert_true((int) g2ml_ts_value($newRoot, 'SELECT COUNT(*) FROM `' . $site . '`.`tblShortURLs`') > 1, 'links arrived');

    // D-140: an organisation's link goes to its administrator.
    $ownerOf = 'SELECT `u`.`username` FROM `' . $site . '`.`tblShortURLs` `s` INNER JOIN `' . $site . '`.`tblUsers` `u` ON `u`.`userUID` = `s`.`createdByUserUID` WHERE `s`.`shortCode` = ';
    assert_same('fx_acme_admin', (string) g2ml_ts_value($newRoot, $ownerOf . "'fxdemo1'"));
});

// With no encryption on the new server a warning is printed, and it works only because it was typed.
test('#383 L8 command line: with --new-encryption=none on a remote host a warning is printed, and it works only because it was typed', function () use (&$g2mlTs): void
{
    $run = g2ml_ts_cli(array_merge(
        g2ml_ts_cli_base($g2mlTs['cli']['old'], $g2mlTs['cli']['temp'], $g2mlTs['cli']['site']),
        ['--new-encryption=none', '--copy-from-old']
    ), g2ml_ts_cli_env());

    // It works, warns that the connection is not encrypted, and holds no secrets.
    assert_same(0, $run['exit'], $run['out'] . $run['err']);
    assert_contains('WARNING: the connection to the NEW server is not encrypted', $run['err']);
    g2ml_ts_cli_assert_no_secrets($run);

    // The noverify choice also warns.
    $noverify = g2ml_ts_cli(array_merge(
        g2ml_ts_cli_base($g2mlTs['cli']['old'], $g2mlTs['cli']['temp'], $g2mlTs['cli']['site']),
        ['--new-encryption=noverify', '--copy-from-old']
    ), g2ml_ts_cli_env());

    // It works and warns that the certificate is not checked.
    assert_same(0, $noverify['exit'], $noverify['out'] . $noverify['err']);
    assert_contains('WARNING: the certificate of the NEW server is not checked', $noverify['err']);

    // A certificate file with anything but verify is refused as a mistake.
    $mixed = g2ml_ts_cli(array_merge(
        g2ml_ts_cli_base($g2mlTs['cli']['old'], $g2mlTs['cli']['temp'], $g2mlTs['cli']['site']),
        ['--new-encryption=none', '--new-ca-file=' . $g2mlTs['caFile'], '--copy-from-old']
    ), g2ml_ts_cli_env());
    assert_same(2, $mixed['exit']);
});

// A wrong old password and a misused option give plain messages without the password.
test('#383 L8 command line: wrong old password and an old option misuse give plain messages without the password', function () use (&$g2mlTs): void
{
    $env                      = g2ml_ts_cli_env();
    $env['G2ML_OLD_PASSWORD'] = 'Wrong-Invented-Old-Pass-3';
    $run                      = g2ml_ts_cli(array_merge(
        g2ml_ts_cli_base($g2mlTs['cli']['old'], $g2mlTs['cli']['temp'], $g2mlTs['cli']['site']),
        ['--new-ca-file=' . $g2mlTs['caFile'], '--copy-from-old']
    ), $env);

    // It exits with 1, says the user name or password was not accepted, and never repeats the password.
    assert_same(1, $run['exit']);
    assert_contains('user name or password was not accepted', $run['err']);
    assert_false(str_contains($run['out'] . $run['err'], 'Wrong-Invented-Old-Pass-3'));

    // Passing both the copy and the finish options is refused with exit 2.
    $both = g2ml_ts_cli(array_merge(g2ml_ts_cli_base($g2mlTs['cli']['old'], $g2mlTs['cli']['temp'], $g2mlTs['cli']['site']), ['--copy-from-old', '--finish']), g2ml_ts_cli_env());
    assert_same(2, $both['exit']);

    // The old-server options without --copy-from-old or --finish.
    $stray = g2ml_ts_cli(['--old-db=' . $g2mlTs['cli']['old'], '--temp-db=' . $g2mlTs['cli']['temp'], '--new-db=' . $g2mlTs['cli']['site']], g2ml_ts_cli_env());
    assert_same(2, $stray['exit']);
});

// Finishing empties the temporary database and touches nothing else.
test('#383 L8 command line: --finish empties the temporary database and touches nothing else', function () use (&$g2mlTs): void
{
    $site    = $g2mlTs['cli']['site'];
    $temp    = $g2mlTs['cli']['temp'];
    $newRoot = g2ml_ts_root('new');

    // Note the site's counts and check the temporary database has tables.
    $before = g2ml_ts_value($newRoot, 'SELECT COUNT(*) FROM `' . $site . '`.`tblActivityLog`') . '/' . g2ml_ts_value($newRoot, 'SELECT COUNT(*) FROM `' . $site . '`.`tblShortURLs`');
    assert_true((int) g2ml_ts_value($newRoot, "SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = '" . $temp . "'") > 0, 'there is a copy to empty');

    // Run the finish step.
    $run = g2ml_ts_cli(array_merge(
        g2ml_ts_cli_base($g2mlTs['cli']['old'], $temp, $site),
        ['--new-ca-file=' . $g2mlTs['caFile'], '--finish']
    ), g2ml_ts_cli_env());

    // It works, says it emptied the database and holds no secrets.
    assert_same(0, $run['exit'], $run['out'] . $run['err']);
    assert_contains('emptied', $run['out']);
    g2ml_ts_cli_assert_no_secrets($run);

    // No tables are left in the temporary database, and the site is unchanged.
    assert_same('0', g2ml_ts_value($newRoot, "SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = '" . $temp . "'"), 'no table left in the temporary database');
    assert_same($before, g2ml_ts_value($newRoot, 'SELECT COUNT(*) FROM `' . $site . '`.`tblActivityLog`') . '/' . g2ml_ts_value($newRoot, 'SELECT COUNT(*) FROM `' . $site . '`.`tblShortURLs`'), 'the new site is untouched');

    // Finishing again is harmless.
    $again = g2ml_ts_cli(array_merge(g2ml_ts_cli_base($g2mlTs['cli']['old'], $temp, $site), ['--new-ca-file=' . $g2mlTs['caFile'], '--finish']), g2ml_ts_cli_env());
    assert_same(0, $again['exit'], $again['out'] . $again['err']);
});

// On an installed site the import is refused without a global administrator, with a wrong password or an ordinary account.
test('D-134 command line: on an installed site the import is refused without a global administrator, with a wrong password or an ordinary account, and changes nothing', function () use (&$g2mlTs): void
{
    $site    = $g2mlTs['cli']['site'];
    $temp    = 'g2ml_ts_cligate_' . $g2mlTs['suffix'];
    $newRoot = g2ml_ts_root('new');

    // Make the temporary database.
    g2ml_ts_create_database('new', $temp);

    // An ordinary account on the same site, with its own invented password. It also means the site is in use, not a first install (D-135).
    $statement = mysqli_prepare($newRoot, 'INSERT INTO `' . $site . '`.`tblUsers` (`username`, `email`, `passwordHash`, `role`) VALUES (?, ?, ?, ?)');
    $name      = 'ordinary_gate';
    $email     = 'ordinary.gate@example.test';
    $hash      = password_hash('Ordinary-Invented-Pass-4', PASSWORD_DEFAULT);
    $role      = 'User';
    mysqli_stmt_bind_param($statement, 'ssss', $name, $email, $hash, $role);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);

    // A snapshot of the tables, links, history and users, as one text.
    $snapshot = function () use ($newRoot, $site, $temp): string
    {
        $tables = g2ml_ts_value($newRoot, "SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = '" . $temp . "'");
        $links  = g2ml_ts_value($newRoot, 'SELECT COUNT(*) FROM `' . $site . '`.`tblShortURLs`');
        $logs   = g2ml_ts_value($newRoot, 'SELECT COUNT(*) FROM `' . $site . '`.`tblActivityLog`');
        $users  = g2ml_ts_value($newRoot, 'SELECT COUNT(*) FROM `' . $site . '`.`tblUsers`');

        return $tables . '/' . $links . '/' . $logs . '/' . $users;
    };

    // Take the snapshot before the refused attempts.
    $before = $snapshot();

    // The credentials to try: none, a wrong password, an ordinary account and an account that does not exist.
    $cases = [
        'no credentials'   => ['', ''],
        'wrong password'   => [(string) $g2mlTs['admin']['username'], 'Wrong-Invented-Admin-Pass-5'],
        'ordinary account' => ['ordinary_gate', 'Ordinary-Invented-Pass-4'],
        'no such account'  => ['nobody_here', 'Whatever-Invented-6'],
    ];

    // Try each set of credentials.
    foreach ($cases as $label => $pair)
    {
        $env = g2ml_ts_cli_env();
        unset($env['G2ML_ADMIN_USER'], $env['G2ML_ADMIN_PASSWORD']);

        // Give the credentials, unless none are meant.
        if ($pair[0] !== '')
        {
            $env['G2ML_ADMIN_USER']     = $pair[0];
            $env['G2ML_ADMIN_PASSWORD'] = $pair[1];
        }

        foreach ([['--copy-from-old', '--then-move'], ['--finish'], ['--step=move'], ['--step=all']] as $route)
        {
            // The two --step routes work on one server, so they take no old-server options.
            if ($route[0] === '--step=move' || $route[0] === '--step=all')
            {
                $arguments = ['--old-db=' . $g2mlTs['cli']['old'], '--new-db=' . $site];
            }
            else
            {
                $arguments = array_merge(g2ml_ts_cli_base($g2mlTs['cli']['old'], $temp, $site), ['--new-ca-file=' . $g2mlTs['caFile']]);
            }

            // Run the program.
            $run = g2ml_ts_cli(array_merge($arguments, $route), $env);

            // Every attempt is refused with exit 4, and no password is repeated.
            assert_same(4, $run['exit'], $label . ' / ' . $route[0] . ' is refused with exit 4: ' . $run['out'] . $run['err']);
            g2ml_ts_cli_assert_no_secrets($run);
            assert_false(str_contains($run['out'] . $run['err'], 'Wrong-Invented-Admin-Pass-5'), 'the wrong password is not repeated');
            assert_false(str_contains($run['out'] . $run['err'], 'Ordinary-Invented-Pass-4'), 'the other password is not repeated');
        }
    }

    // No refusal made a table or changed a row.
    assert_same($before, $snapshot(), 'no refusal created a table or changed a row');

    // A password option on the command line stays refused, whatever its name.
    $env = g2ml_ts_cli_env();
    $run = g2ml_ts_cli(array_merge(g2ml_ts_cli_base($g2mlTs['cli']['old'], $temp, $site), ['--admin-password=Typed-Here-7', '--copy-from-old']), $env);
    assert_same(2, $run['exit']);
    assert_false(str_contains($run['out'] . $run['err'], 'Typed-Here-7'));

    // The right administrator and password get through: the copy runs.
    $allowed = g2ml_ts_cli(array_merge(g2ml_ts_cli_base($g2mlTs['cli']['old'], $temp, $site), ['--new-ca-file=' . $g2mlTs['caFile'], '--copy-from-old']), g2ml_ts_cli_env());
    assert_same(0, $allowed['exit'], $allowed['out'] . $allowed['err']);
    assert_contains('Signed in as a global administrator', $allowed['out']);
    assert_true((int) g2ml_ts_value($newRoot, "SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = '" . $temp . "'") > 0, 'the copy was made');
    g2ml_ts_cli_assert_no_secrets($allowed);
});

// A first install, with only the first administrator and no lock file, needs no credentials.
test('D-134 command line: a first install (only the first administrator, no lock file) needs no credentials', function () use (&$g2mlTs): void
{
    $lock = dirname(__DIR__, 2) . '/web/_auth_keys/.installed';

    // Skip when this checkout has an install lock file.
    if (file_exists($lock))
    {
        echo '        SKIPPED: this checkout has an install lock file, so it cannot stand in for a first install' . PHP_EOL;
        return;
    }

    // The names of the new site, the temporary database and the new root connection.
    $suffix  = $g2mlTs['suffix'];
    $site    = 'g2ml_ts_clifirst_' . $suffix;
    $temp    = 'g2ml_ts_clifirsttmp_' . $suffix;
    $newRoot = g2ml_ts_root('new');

    // Make the new site, the temporary database and the new server's test user.
    g2ml_ts_new_site($site);
    g2ml_ts_create_database('new', $temp);
    g2ml_ts_make_new_user();

    // The fresh site holds only the installer's own global administrator: still a first install.
    assert_same('1', g2ml_ts_value($newRoot, 'SELECT COUNT(*) FROM `' . $site . '`.`tblUsers`'));

    // Take the administrator's credentials away from the environment.
    $env = g2ml_ts_cli_env();
    unset($env['G2ML_ADMIN_USER'], $env['G2ML_ADMIN_PASSWORD']);

    // Run the copy with no credentials.
    $run = g2ml_ts_cli(array_merge(g2ml_ts_cli_base($g2mlTs['cli']['old'], $temp, $site), ['--new-ca-file=' . $g2mlTs['caFile'], '--copy-from-old']), $env);

    // It works, and nobody was asked to sign in.
    assert_same(0, $run['exit'], $run['out'] . $run['err']);
    assert_false(str_contains($run['out'], 'Signed in as a global administrator'), 'nobody was asked');
    assert_true((int) g2ml_ts_value($newRoot, "SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = '" . $temp . "'") > 0, 'the copy was made');
    g2ml_ts_cli_assert_no_secrets($run);
});
