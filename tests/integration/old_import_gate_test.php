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
 * 🧪 Integration tests — who may run the old-data import (owner decision D-134)
 * ============================================================================
 *
 * Runs web/_functions/setup/old_import_gate.php against a real MySQL or MariaDB
 * server, in a throwaway database made for this file (the test database the
 * runner gives is never written to). The throwaway database holds small copies
 * of the three tables the gate reads (tblUsers, tblAccountTypes and
 * tblUserAccountTypes) with the real column names; a first test checks those
 * columns still exist in the real schema, so the copies cannot drift away.
 *
 * It checks: a first install is allowed with nobody asked; once a global
 * administrator exists, or the lock file is there, everyone is refused except a
 * current global administrator with a fresh password; ordinary staff, a
 * suspended, switched-off, locked-out or erased administrator, an expired
 * global-administrator grant, a wrong password and a stale or future time are
 * refused; a missing table and a closed connection refuse; and that EVERY
 * refusal leaves every table exactly as it was (compared by checksum).
 *
 * Every value is invented. Helper names start g2ml_oig_i_.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383, #389 (D-134)
 * ============================================================================
 */

declare(strict_types=1);

// $db and the connection settings ($socket, $host, $port, $user, $password)
// come from tests/run_integration.php.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

require_once dirname(__DIR__, 2) . '/web/_functions/setup/old_import_gate.php';

$g2mlOigMapMade = false; // Becomes true once the import's record table is made.
$g2mlOigSuffix  = bin2hex(random_bytes(5));
$g2mlOig       = [
    'database' => 'g2ml_oig_' . $g2mlOigSuffix,
    'empty'    => 'g2ml_oig_none_' . $g2mlOigSuffix,
    'folder'   => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml_oig_i_' . $g2mlOigSuffix,
    'socket'   => $socket,
    'host'     => $host,
    'port'     => $port,
    'user'     => $user,
    'password' => $password,
    'link'     => null,
    'ids'      => [],
    'secret'   => 'Invented-Gate-Password-1',
];

/**
 * Open a connection to the test server, on the given database ('' for none).
 *
 * @param  string $database
 * @return mysqli
 */
function g2ml_oig_i_connect(string $database): mysqli
{
    global $g2mlOig;

    // Open a connection to the throwaway database.
    $connection = g2ml_test_connect($g2mlOig['socket'], $g2mlOig['host'], $g2mlOig['port'], $database, $g2mlOig['user'], $g2mlOig['password']);

    // Stop when no connection could be made.
    if ($connection === null)
    {
        throw new RuntimeException('Could not open a connection to the test server');
    }

    // Use four-byte Unicode on the connection.
    mysqli_set_charset($connection, 'utf8mb4');

    return $connection;
}

/**
 * The throwaway database's connection (made on first use).
 *
 * @return mysqli
 */
function g2ml_oig_i_link(): mysqli
{
    global $g2mlOig;

    // Open the shared connection the first time it is asked for.
    if (!($g2mlOig['link'] instanceof mysqli))
    {
        $g2mlOig['link'] = g2ml_oig_i_connect($g2mlOig['database']);
    }

    return $g2mlOig['link'];
}

/**
 * Run a statement on the throwaway database, stopping loudly when it fails.
 *
 * @param  string $sql
 * @return void
 */
function g2ml_oig_i_exec(string $sql): void
{
    $link = g2ml_oig_i_link();

    // A failed query is a setup fault, so stop with the database's message and the start of the SQL.
    if (mysqli_query($link, $sql) === false)
    {
        throw new RuntimeException('Query failed: ' . mysqli_error($link) . ' — SQL: ' . substr($sql, 0, 200));
    }
}

/**
 * A checksum of every table the gate reads, so a test can show that nothing
 * changed. Includes the row counts.
 *
 * @return string
 */
function g2ml_oig_i_snapshot(): string
{
    global $g2mlOigMapMade;

    // Start the list of table summaries.
    $link  = g2ml_oig_i_link();
    $parts = [];

    // These tables are summarised.
    $tables = ['tblUsers', 'tblAccountTypes', 'tblUserAccountTypes'];

    // Include the import map once it has been made.
    if ($g2mlOigMapMade)
    {
        $tables[] = 'tblLegacyImportMap';
    }

    // Add a checksum and a row count for each table to the list.
    foreach ($tables as $table)
    {
        $result = mysqli_query($link, 'CHECKSUM TABLE `' . $table . '`');
        $row    = mysqli_fetch_row($result);
        mysqli_free_result($result);
        $count  = mysqli_query($link, 'SELECT COUNT(*) FROM `' . $table . '`');
        $total  = mysqli_fetch_row($count);
        mysqli_free_result($count);
        $parts[] = $table . '=' . (string) $row[1] . '/' . (string) $total[0];
    }

    return implode(' ', $parts);
}

/**
 * Add an invented account and return its number.
 *
 * @param  string               $label    Names the account (also its user name).
 * @param  array<string, mixed> $changes  Columns to set instead of the defaults.
 * @return int
 */
function g2ml_oig_i_user(string $label, array $changes = []): int
{
    global $g2mlOig;

    // The values of a test user unless the caller changes them: an active, ordinary, unlocked account.
    $values = [
        'username'     => 'oig_' . $label,
        'passwordHash' => g2ml_hashPassword($g2mlOig['secret']),
        'role'         => 'User',
        'isActive'     => 1,
        'isSuspended'  => 0,
        'lockedUntil'  => null,
    ];

    // Replace each default the caller changed.
    foreach ($changes as $key => $value)
    {
        $values[$key] = $value;
    }

    // Insert the user and read back its new number.
    $statement = mysqli_prepare(g2ml_oig_i_link(), 'INSERT INTO `tblUsers` (`username`, `passwordHash`, `role`, `isActive`, `isSuspended`, `lockedUntil`) VALUES (?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($statement, 'sssiis', $values['username'], $values['passwordHash'], $values['role'], $values['isActive'], $values['isSuspended'], $values['lockedUntil']);
    mysqli_stmt_execute($statement);
    $id = (int) mysqli_insert_id(g2ml_oig_i_link());
    mysqli_stmt_close($statement);

    // Remember the number under its label.
    $g2mlOig['ids'][$label] = $id;

    return $id;
}

/**
 * Ask the gate on the throwaway database. Defaults: the command line, the right
 * database name and lock file. The clock is the real one (the gate ignores any 'now').
 *
 * @param  array<string, mixed> $request  Request keys that replace the defaults.
 * @param  string|null          $lock     Another lock file path.
 * @param  mysqli|null          $link     Another connection.
 * @return array<string, mixed>
 */
function g2ml_oig_i_gate(array $request, ?string $lock = null, ?mysqli $link = null): array
{
    global $g2mlOig;

    // Start from the database and the command-line channel.
    $full = ['site_database' => $g2mlOig['database'], 'channel' => 'command_line'];

    // Add the caller's request values.
    foreach ($request as $key => $value)
    {
        $full[$key] = $value;
    }

    // With no lock file given, use the one in the test folder.
    if ($lock === null)
    {
        $lock = $g2mlOig['folder'] . DIRECTORY_SEPARATOR . '.installed';
    }

    // Use the shared connection when none was given.
    if ($link === null)
    {
        $link = g2ml_oig_i_link();
    }

    return g2ml_oldImportAllowed($link, $lock, $full);
}

/**
 * Ask the gate as if the clock read another time. The public entry point does
 * not allow that (its clock is time()), so this reads the facts the same way
 * and moves only the clock in them before the decision.
 *
 * @param  int                  $userUID
 * @param  array<string, mixed> $request  Request keys.
 * @param  int                  $clock    The time the decision should see.
 * @return array<string, mixed>
 */
function g2ml_oig_i_at(int $userUID, array $request, int $clock): array
{
    global $g2mlOig;

    // Start from the database, the command-line channel and the caller's user number.
    $full = ['site_database' => $g2mlOig['database'], 'channel' => 'command_line', 'user_uid' => $userUID];

    // Add the caller's request values.
    foreach ($request as $key => $value)
    {
        $full[$key] = $value;
    }

    // Gather the facts as the gate would, then set the clock to the time given.
    $facts        = g2ml_oldImportGatherFacts(g2ml_oig_i_link(), $g2mlOig['folder'] . DIRECTORY_SEPARATOR . '.installed', $full);
    $facts['now'] = $clock;

    return g2ml_oldImportDecide($facts);
}

/**
 * Ask the gate, the way the wizard does, for an account number.
 *
 * @param  int                  $userUID
 * @param  array<string, mixed> $more     Further request keys.
 * @return array<string, mixed>
 */
function g2ml_oig_i_ask(int $userUID, array $more = []): array
{
    $request = ['user_uid' => $userUID];

    // Add the extra request values.
    foreach ($more as $key => $value)
    {
        $request[$key] = $value;
    }

    return g2ml_oig_i_gate($request);
}

// The throwaway tables must use column names that exist in the real schema.
test('D-134 gate (database): the throwaway tables use column names that exist in the real schema', function () use (&$g2mlOig): void
{
    global $db;

    // The columns each throwaway table is expected to have.
    $wanted = [
        'tblUsers'            => ['userUID', 'orgHandle', 'username', 'passwordHash', 'role', 'isActive', 'isSuspended', 'lockedUntil'],
        'tblAccountTypes'     => ['accountTypeID', 'roleName', 'isActive'],
        'tblUserAccountTypes' => ['userUID', 'orgHandle', 'accountTypeID', 'isActive', 'expiresAt'],
    ];

    // Read the real column names of each table and check each wanted column is there.
    foreach ($wanted as $table => $columns)
    {
        $statement = mysqli_prepare($db, 'SELECT `COLUMN_NAME` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ?');
        mysqli_stmt_bind_param($statement, 's', $table);
        mysqli_stmt_execute($statement);
        $result = mysqli_stmt_get_result($statement);
        $found  = [];

        // Read every column name the database lists for the table.
        while (true)
        {
            $row = mysqli_fetch_assoc($result);

            // Stop at the end of the rows.
            if (!is_array($row))
            {
                break;
            }

            // Keep the column name.
            $found[] = (string) $row['COLUMN_NAME'];
        }

        // Close the statement.
        mysqli_stmt_close($statement);

        if (count($found) === 0)
        {
            // The runner's database has no such table (it was not imported): nothing to compare with.
            continue;
        }

        // Each wanted column must exist.
        foreach ($columns as $column)
        {
            assert_true(in_array($column, $found, true), $table . '.' . $column . ' exists in the real schema');
        }
    }
});

// Set up the throwaway databases.
test('D-134 gate (database): set-up of the throwaway database', function () use (&$g2mlOig): void
{
    global $db;

    // Make the folder that will hold the lock file.
    mkdir($g2mlOig['folder'], 0700);

    // Make the throwaway databases, one for the tables and one left empty.
    mysqli_query($db, 'CREATE DATABASE `' . $g2mlOig['database'] . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    mysqli_query($db, 'CREATE DATABASE `' . $g2mlOig['empty'] . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

    // Make the three throwaway tables and the account types they refer to.
    g2ml_oig_i_exec("CREATE TABLE `tblUsers` (`userUID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, `orgHandle` VARCHAR(50) NOT NULL DEFAULT '[default]', `username` VARCHAR(50) NOT NULL, `passwordHash` VARCHAR(255) NOT NULL, `role` ENUM('GlobalAdmin', 'Admin', 'User', 'Anonymous') NOT NULL DEFAULT 'User', `isActive` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1, `isSuspended` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0, `lockedUntil` DATETIME DEFAULT NULL, PRIMARY KEY (`userUID`), UNIQUE KEY `UQ_username` (`username`)) ENGINE=InnoDB");
    g2ml_oig_i_exec("CREATE TABLE `tblAccountTypes` (`accountTypeID` VARCHAR(50) NOT NULL, `roleName` ENUM('GlobalAdmin', 'Admin', 'User', 'Anonymous') NOT NULL DEFAULT 'User', `isActive` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1, PRIMARY KEY (`accountTypeID`)) ENGINE=InnoDB");
    g2ml_oig_i_exec("CREATE TABLE `tblUserAccountTypes` (`userUID` BIGINT UNSIGNED NOT NULL, `orgHandle` VARCHAR(50) NOT NULL, `accountTypeID` VARCHAR(50) NOT NULL, `expiresAt` DATETIME DEFAULT NULL, `isActive` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1) ENGINE=InnoDB");
    g2ml_oig_i_exec("INSERT INTO `tblAccountTypes` (`accountTypeID`, `roleName`) VALUES ('global-admin', 'GlobalAdmin'), ('admin', 'Admin'), ('user', 'User')");

    // The user table starts empty.
    assert_same('0', (string) mysqli_fetch_row(mysqli_query(g2ml_oig_i_link(), 'SELECT COUNT(*) FROM `tblUsers`'))[0]);
});

// An empty site is a first install: allowed on the command line, and on the web only with every proof.
test('D-134 gate (database): an empty site is a first install: allowed on the command line, and on the web only with every proof', function () use (&$g2mlOig): void
{
    $cli = g2ml_oig_i_gate([]);
    assert_true($cli['allowed'], 'a first install on the command line');
    assert_same('first_install', $cli['mode']);

    // The web with every proof is allowed.
    $proofs = ['channel' => 'web', 'install_token_ok' => true, 'https' => true, 'test_copy' => false];
    assert_true(g2ml_oig_i_gate($proofs)['allowed'], 'the web with every proof');

    // Each missing or wrong proof on its own is refused.
    foreach ([['install_token_ok', false], ['https', false], ['test_copy', true]] as $pair)
    {
        $request            = $proofs;
        $request[$pair[0]] = $pair[1];
        assert_false(g2ml_oig_i_gate($request)['allowed'], 'refused with ' . $pair[0] . ' = ' . var_export($pair[1], true));
    }

    // The web with no proof is refused.
    assert_false(g2ml_oig_i_gate(['channel' => 'web'])['allowed'], 'the web with no proof');
});

// With the first administrator already there and no lock file, it is still a first install.
test('D-134 gate (database): the first administrator already being there is still a first install while the lock is absent', function () use (&$g2mlOig): void
{
    g2ml_oig_i_user('admin_ok', ['role' => 'GlobalAdmin']);

    // It is still allowed, because there is no record table and nobody is asked.
    assert_true(g2ml_oig_i_gate([])['allowed'], 'only an administrator row (and no record table): still a first install, nobody asked');
});

// An administrator whose grant has expired counts as an ordinary row, so it is not a first install.
test('D-134 gate (database): an administrator whose grant has expired counts as an ordinary row, so it is not a first install', function () use (&$g2mlOig): void
{
    $web    = ['channel' => 'web', 'install_token_ok' => true, 'https' => true, 'test_copy' => false];
    $lapsed = g2ml_oig_i_user('lapsed', ['role' => 'GlobalAdmin']);

    // Before the grant exists, a stored administrator is only a row, so it is allowed.
    assert_true(g2ml_oig_i_gate([])['allowed'], 'before the grant, a stored administrator is only an administrator row');

    // Give the administrator a grant that has already run out.
    g2ml_oig_i_exec("INSERT INTO `tblUserAccountTypes` (`userUID`, `orgHandle`, `accountTypeID`, `expiresAt`, `isActive`) VALUES (" . $lapsed . ", '[default]', 'global-admin', '2001-01-01 00:00:00', 1)");

    // Now it is an ordinary row, so it is refused on the command line, on the web with every proof, and with no token.
    assert_false(g2ml_oig_i_gate([])['allowed'], 'a stored GlobalAdmin whose grant ran out is an ordinary row: not a first install');
    assert_false(g2ml_oig_i_gate($web)['allowed'], 'the same on the web with every proof');
    assert_false(g2ml_oig_i_gate(['channel' => 'web'])['allowed'], 'and with no token at all');

    // Remove the grant and the user.
    g2ml_oig_i_exec('DELETE FROM `tblUserAccountTypes` WHERE `userUID` = ' . $lapsed);
    g2ml_oig_i_exec('DELETE FROM `tblUsers` WHERE `userUID` = ' . $lapsed);

    // Back to administrator rows only, so it is allowed again.
    assert_true(g2ml_oig_i_gate([])['allowed'], 'back to administrator rows only');
});

// The lock file makes it a site in use, so a caller who is nobody is refused.
test('D-134 gate (database): the lock file makes it a site in use, so a caller who is nobody is refused', function () use (&$g2mlOig): void
{
    $lock = $g2mlOig['folder'] . DIRECTORY_SEPARATOR . '.installed';
    file_put_contents($lock, 'installed');

    // Take a snapshot of the tables, then ask the gate.
    $before   = g2ml_oig_i_snapshot();
    $decision = g2ml_oig_i_gate([]);

    // The caller is refused with the standard refusal message, even with every web proof, and nothing changes.
    assert_false($decision['allowed'], 'nobody is signed in, and the site is locked');
    assert_same(G2ML_OLD_IMPORT_REFUSAL, $decision['message']);
    assert_false(g2ml_oig_i_gate(['channel' => 'web', 'install_token_ok' => true, 'https' => true, 'test_copy' => false])['allowed'], 'even with every web proof');
    assert_same($before, g2ml_oig_i_snapshot(), 'the refusals changed nothing');

    // Remove the lock file.
    unlink($lock);
});

// An ordinary account row means the site is in use, even with no lock file.
test('D-134 gate (database): an ordinary account row means the site is in use, even with no lock file', function () use (&$g2mlOig): void
{
    g2ml_oig_i_user('early_user');

    // Take a snapshot of the tables before asking the gate.
    $before = g2ml_oig_i_snapshot();

    // With nobody asked, and on the web with every proof, the gate refuses.
    assert_false(g2ml_oig_i_gate([])['allowed'], 'nobody asked: refused');
    assert_false(g2ml_oig_i_gate(['channel' => 'web', 'install_token_ok' => true, 'https' => true, 'test_copy' => false])['allowed'], 'refused on the web even with every proof');

    // An ordinary account with the right password is refused, because it is not a global administrator.
    $ordinary = g2ml_oig_i_ask($g2mlOig['ids']['early_user'], ['password' => $g2mlOig['secret']]);
    assert_false($ordinary['allowed'], 'an ordinary account with the right password is refused');
    assert_same('not_global_admin', $ordinary['reason']);

    // Nothing changed in the tables.
    assert_same($before, g2ml_oig_i_snapshot(), 'nothing changed');
});

// Accounts the import brought in do not count, but a suspended or erased ordinary row does.
test('D-134 gate (database): accounts the import brought in do not count, but a suspended or erased ordinary row does', function () use (&$g2mlOig): void
{
    global $g2mlOigMapMade;

    // The ordinary row goes; the import's record table appears; a row it brought in is added.
    g2ml_oig_i_exec("DELETE FROM `tblUsers` WHERE `username` = 'oig_early_user'");
    g2ml_oig_i_exec("CREATE TABLE `tblLegacyImportMap` (`legacyTable` VARCHAR(64) NOT NULL, `legacyKey` VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL, `newKey` VARCHAR(255) NOT NULL, `movedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (`legacyTable`, `legacyKey`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $g2mlOigMapMade = true;

    // Add an account and record it in the import map as brought in from the old customers table.
    $imported = g2ml_oig_i_user('imported');
    g2ml_oig_i_exec("INSERT INTO `tblLegacyImportMap` (`legacyTable`, `legacyKey`, `newKey`) VALUES ('tblCustomers', SHA2('invented-old-name', 256), '" . $imported . "')");

    // With an administrator and an imported account only, it is still a first install.
    assert_true(g2ml_oig_i_gate([])['allowed'], 'an administrator and an imported account only: still a first install');

    // A record for another old table with the same number does not make an account "imported".
    $other = g2ml_oig_i_user('other_table');
    g2ml_oig_i_exec("INSERT INTO `tblLegacyImportMap` (`legacyTable`, `legacyKey`, `newKey`) VALUES ('tblCustomerOrg', SHA2('invented-org', 256), '" . $other . "')");
    assert_false(g2ml_oig_i_gate([])['allowed'], 'a record from another old table does not count');
    g2ml_oig_i_exec("DELETE FROM `tblUsers` WHERE `userUID` = " . $other);

    // A suspended ordinary row counts as a row.
    $suspended = g2ml_oig_i_user('suspended_plain', ['isSuspended' => 1]);
    assert_false(g2ml_oig_i_gate([])['allowed'], 'a suspended ordinary row counts as a row');
    g2ml_oig_i_exec("DELETE FROM `tblUsers` WHERE `userUID` = " . $suspended);

    // An erased ordinary row counts as a row.
    g2ml_oig_i_user('erased_plain', ['username' => '[erased-77]', 'passwordHash' => '']);
    assert_false(g2ml_oig_i_gate([])['allowed'], 'an erased ordinary row counts as a row');
    g2ml_oig_i_exec("DELETE FROM `tblUsers` WHERE `username` = '[erased-77]'");

    // With the extra rows gone it is a first install again.
    assert_true(g2ml_oig_i_gate([])['allowed'], 'back to administrator and imported rows only');

    // An ordinary account again, for the tests that follow.
    g2ml_oig_i_user('early_user');
    assert_false(g2ml_oig_i_gate([])['allowed']);
});

// A current global administrator is allowed with the right password or a recent step, and the window slides.
test('D-134 gate (database): a current global administrator is allowed with the right password or a recent step, and the window slides', function () use (&$g2mlOig): void
{
    $admin = $g2mlOig['ids']['admin_ok'];
    $start = time();

    // The right password typed now is allowed, and the window starts at the real time.
    $typed = g2ml_oig_i_ask($admin, ['password' => $g2mlOig['secret']]);
    assert_true($typed['allowed'], 'the right password typed now');
    assert_same('global_admin', $typed['mode']);
    assert_true($typed['reauth_at'] >= $start && $typed['reauth_at'] <= time(), 'the window starts at the real time');
    assert_same($typed['reauth_at'], $typed['typed_at']);

    // A time in the request is not believed, and a longer window is not given.
    $lied = g2ml_oig_i_ask($admin, ['password' => $g2mlOig['secret'], 'now' => 5, 'max_minutes' => 600]);
    assert_true($lied['allowed']);
    assert_true($lied['reauth_at'] >= $start, 'a made-up time is ignored');
    $widened = g2ml_oig_i_ask($admin, ['reauth_at' => time() - 1200, 'typed_at' => time() - 1200, 'max_minutes' => 600]);
    assert_false($widened['allowed'], 'a 20 minute gap is still refused with a longer window asked for');

    // Remember when the password was typed.
    $t0 = $typed['typed_at'];

    // 10 minutes later, no password: allowed, window renewed, typed time kept.
    $next = g2ml_oig_i_at($admin, ['reauth_at' => $typed['reauth_at'], 'typed_at' => $t0], $t0 + 600);
    assert_true($next['allowed']);
    assert_same($t0 + 600, $next['reauth_at']);
    assert_same($t0, $next['typed_at']);

    // A gap over 15 minutes needs the password again.
    assert_false(g2ml_oig_i_at($admin, ['reauth_at' => $next['reauth_at'], 'typed_at' => $t0], $t0 + 600 + 901)['allowed']);

    // The 8 hour cap, with a recent last step.
    assert_false(g2ml_oig_i_at($admin, ['reauth_at' => $t0 + 28800, 'typed_at' => $t0], $t0 + 28800 + 1)['allowed'], 'over 8 hours since the password');
    assert_true(g2ml_oig_i_at($admin, ['reauth_at' => $t0 + 28800 - 60, 'typed_at' => $t0], $t0 + 28800)['allowed'], 'exactly 8 hours');

    // By user name, the way the command line asks.
    assert_true(g2ml_oig_i_gate(['username' => 'oig_admin_ok', 'password' => $g2mlOig['secret']])['allowed'], 'found by user name');

    // The wizard's helper hands back the two times to keep.
    $kept = g2ml_oldImportReauthenticate(g2ml_oig_i_link(), $g2mlOig['folder'] . DIRECTORY_SEPARATOR . '.installed', $g2mlOig['database'], $admin, $g2mlOig['secret']);
    assert_true($kept['ok']);
    assert_true($kept['reauth_at'] >= $start);
    assert_same($kept['reauth_at'], $kept['typed_at']);
});

// Wrong password, stale time, future time, other people and odd accounts are refused, and nothing changes.
test('D-134 gate (database): wrong password, stale time, future time, other people and odd accounts are refused, and nothing changes', function () use (&$g2mlOig): void
{
    $admin = $g2mlOig['ids']['admin_ok'];
    $now   = time();

    // Make the odd accounts: an ordinary administrator, suspended, switched off, locked, erased and expired.
    $staff     = g2ml_oig_i_user('staff', ['role' => 'Admin']);
    $suspended = g2ml_oig_i_user('suspended', ['role' => 'GlobalAdmin', 'isSuspended' => 1]);
    $off       = g2ml_oig_i_user('off', ['role' => 'GlobalAdmin', 'isActive' => 0]);
    $locked    = g2ml_oig_i_user('locked', ['role' => 'GlobalAdmin', 'lockedUntil' => '2099-01-01 00:00:00']);
    $erased    = g2ml_oig_i_user('erased', ['role' => 'GlobalAdmin', 'username' => '[erased-99]', 'passwordHash' => '']);
    $expired   = g2ml_oig_i_user('expired', ['role' => 'GlobalAdmin']);
    $noRow     = 999999;

    // An expired global-administrator grant lowers the stored role (the rule of #382).
    g2ml_oig_i_exec("INSERT INTO `tblUserAccountTypes` (`userUID`, `orgHandle`, `accountTypeID`, `expiresAt`, `isActive`) VALUES (" . $expired . ", '[default]', 'global-admin', '2001-01-01 00:00:00', 1)");

    // Take a snapshot of the tables before the refusals.
    $before = g2ml_oig_i_snapshot();

    // Ask the gate for every kind of refused case.
    $cases = [
        'wrong password'       => g2ml_oig_i_ask($admin, ['password' => 'Not-The-Password']),
        'no password, no time' => g2ml_oig_i_ask($admin),
        'stale time'           => g2ml_oig_i_ask($admin, ['reauth_at' => $now - 3600, 'typed_at' => $now - 3600]),
        'future time'          => g2ml_oig_i_ask($admin, ['reauth_at' => $now + 60, 'typed_at' => $now - 60]),
        'no typed time'        => g2ml_oig_i_ask($admin, ['reauth_at' => $now - 60]),
        'ordinary Admin'       => g2ml_oig_i_ask($staff, ['password' => $g2mlOig['secret']]),
        'suspended'            => g2ml_oig_i_ask($suspended, ['password' => $g2mlOig['secret']]),
        'switched off'         => g2ml_oig_i_ask($off, ['password' => $g2mlOig['secret']]),
        'locked out'           => g2ml_oig_i_ask($locked, ['password' => $g2mlOig['secret']]),
        'erased'               => g2ml_oig_i_ask($erased, ['password' => $g2mlOig['secret']]),
        'expired grant'        => g2ml_oig_i_ask($expired, ['password' => $g2mlOig['secret']]),
        'no such account'      => g2ml_oig_i_ask($noRow, ['password' => $g2mlOig['secret']]),
        'nobody named'         => g2ml_oig_i_gate(['password' => $g2mlOig['secret']]),
        'empty password'       => g2ml_oig_i_ask($admin, ['password' => '', 'reauth_at' => 0]),
        'wrong database name'  => g2ml_oig_i_ask($admin, ['password' => $g2mlOig['secret'], 'site_database' => 'some_other_database']),
        'no database name'     => g2ml_oig_i_ask($admin, ['password' => $g2mlOig['secret'], 'site_database' => '']),
        'database name case'   => g2ml_oig_i_ask($admin, ['password' => $g2mlOig['secret'], 'site_database' => strtoupper($g2mlOig['database'])]),
    ];

    // Each case is refused with the fixed sentence, names no account and stores no time.
    foreach ($cases as $label => $decision)
    {
        assert_false($decision['allowed'], $label . ' is refused');
        assert_same(G2ML_OLD_IMPORT_REFUSAL, $decision['message'], $label . ' gets the fixed sentence');
        assert_false(str_contains($decision['message'], 'oig_'), $label . ' names no account');
        assert_same(0, $decision['reauth_at'], $label . ' stores no time');
    }

    // A wrong database name has its own reason.
    assert_same('wrong_database', $cases['wrong database name']['reason']);

    // The wizard's helper gives no time for a wrong password.
    $bad = g2ml_oldImportReauthenticate(g2ml_oig_i_link(), $g2mlOig['folder'] . DIRECTORY_SEPARATOR . '.installed', $g2mlOig['database'], $admin, 'Not-The-Password');
    assert_false($bad['ok']);
    assert_same(0, $bad['reauth_at']);

    // No refusal changed any table.
    assert_same($before, g2ml_oig_i_snapshot(), 'no refusal changed any table');

    // The setup wizard does not look at the sign-in page's lock (#455); the command line above still does.
    assert_true(g2ml_oig_i_ask($locked, ['password' => $g2mlOig['secret'], 'ignore_sign_in_lock' => true])['allowed'], 'the lock is not looked at for the wizard');

    // Typing the password again while locked: the wizard's own helper accepts the right one (#455).
    $again = g2ml_oldImportReauthenticate(g2ml_oig_i_link(), $g2mlOig['folder'] . DIRECTORY_SEPARATOR . '.installed', $g2mlOig['database'], $locked, $g2mlOig['secret']);
    assert_true($again['ok'], 'a retyped right password is accepted while the sign-in page lock runs');
});

test('D-134 gate (database): a missing table, a closed connection, a connection on the wrong database and an unreadable lock folder refuse', function () use (&$g2mlOig): void
{
    // A database with no tables at all: the account rows cannot be read.
    $empty    = g2ml_oig_i_connect($g2mlOig['empty']);
    $decision = g2ml_oig_i_gate(['site_database' => $g2mlOig['empty']], null, $empty);
    assert_false($decision['allowed'], 'no users table: refused, not treated as a first install');
    assert_same('rows_unknown', $decision['reason']);

    // The right tables, but the connection is on another database than the one named.
    $wrong = g2ml_oig_i_gate(['site_database' => $g2mlOig['database']], null, $empty);
    assert_false($wrong['allowed'], 'a connection on another database is refused');
    assert_same('wrong_database', $wrong['reason']);

    // A connection with no database selected at all.
    $none = g2ml_oig_i_connect('');
    $noDb = g2ml_oig_i_gate(['site_database' => $g2mlOig['database']], null, $none);
    assert_false($noDb['allowed'], 'a connection with no database selected is refused');
    mysqli_close($none);
    mysqli_close($empty);

    // A connection that has been closed.
    $closed = g2ml_oig_i_connect($g2mlOig['database']);
    mysqli_close($closed);
    assert_false(g2ml_oig_i_gate([], null, $closed)['allowed'], 'a closed connection refuses');

    // A lock file path whose folder does not exist is doubt, not "absent": even a real administrator is refused.
    $missing = $g2mlOig['folder'] . DIRECTORY_SEPARATOR . 'missing' . DIRECTORY_SEPARATOR . '.installed';
    $other   = g2ml_oig_i_gate(['user_uid' => $g2mlOig['ids']['admin_ok'], 'password' => $g2mlOig['secret']], $missing);
    assert_false($other['allowed'], 'a lock file that cannot be checked refuses');
    assert_same('lock_unknown', $other['reason']);

    // The same doubt with nobody asked.
    assert_false(g2ml_oig_i_gate([], $missing)['allowed']);
});

// Clean up everything this file made.
test('D-134 gate (database): clean-up removes everything this file made', function () use (&$g2mlOig): void
{
    global $db;

    // Close the shared connection if it was opened.
    if ($g2mlOig['link'] instanceof mysqli)
    {
        mysqli_close($g2mlOig['link']);
    }

    // Drop both throwaway databases.
    mysqli_query($db, 'DROP DATABASE IF EXISTS `' . $g2mlOig['database'] . '`');
    mysqli_query($db, 'DROP DATABASE IF EXISTS `' . $g2mlOig['empty'] . '`');

    // Remove the lock folder if it is there.
    if (is_dir($g2mlOig['folder']))
    {
        rmdir($g2mlOig['folder']);
    }

    // Both databases and the folder must now be gone.
    $left = mysqli_query($db, "SELECT COUNT(*) FROM `information_schema`.`SCHEMATA` WHERE `SCHEMA_NAME` IN ('" . $g2mlOig['database'] . "', '" . $g2mlOig['empty'] . "')");
    assert_same('0', (string) mysqli_fetch_row($left)[0]);
    assert_false(is_dir($g2mlOig['folder']));
});
