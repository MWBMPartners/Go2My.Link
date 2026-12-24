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
 * 🧪 Integration tests — who may open the setup wizard (#383, piece W7a)
 * ============================================================================
 *
 * Runs web/_functions/setup/wizard_access.php, and the wizard's page in child
 * PHP processes, against a real MySQL or MariaDB server, in a throwaway
 * database made for this file. Its three tables (tblUsers, tblAccountTypes and
 * tblUserAccountTypes) are made LIKE the real ones in the runner's database,
 * so the real columns are used, and the account types are copied from it.
 *
 * It checks: which accounts count as global administrators who can sign in
 * (suspended, locked, erased, two-step sign-in, forced password change and an
 * expired grant do not); the sign-in by user name or e-mail address; the page's
 * sign-in, its limits, the lock after twenty wrong passwords and unlocking it
 * with a recovery code (which also lets the person in, except on a test
 * copy), and a new lock leaving signed-in people in; a signed-in person put out when their account stops
 * qualifying; a test copy allowing only the sign-in; a broken accounts table
 * offering recovery; and that EVERY refusal leaves every table as it was
 * (compared by checksum). The connection is checked to be set up (UTF-8, UTC)
 * by the wizard itself.
 *
 * Every value is invented. Helper names start g2ml_swa_i_.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (W7a)
 * ============================================================================
 */

declare(strict_types=1);

// $db and the connection settings ($socket, $host, $port, $user, $password)
// come from tests/run_integration.php.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

require_once dirname(__DIR__, 2) . '/web/_functions/setup/wizard_access.php';
require_once dirname(__DIR__) . '/setup_wizard_harness.php';

// The names of the two throwaway databases, made unique for this run.
$g2mlSwaSuffix = bin2hex(random_bytes(5));
$g2mlSwa       = [
    'database' => 'g2ml_swa_' . $g2mlSwaSuffix,
    'bare'     => 'g2ml_swa_bare_' . $g2mlSwaSuffix,
    'socket'   => $socket,
    'host'     => $host,
    'port'     => $port,
    'user'     => $user,
    'password' => $password,
    'link'     => null,
    'secret'   => 'Invented-Wizard-Password-1',
    'ids'      => [],
    'adminType' => '',
];

/**
 * Credentials for the wizard's own connection to a throwaway database.
 *
 * @param  string $database
 * @return array<string, mixed>
 */
function g2ml_swa_i_creds(string $database): array
{
    global $g2mlSwa;

    // The credentials the wizard is given for the throwaway database.
    $creds = ['state' => 'ready', 'host' => $g2mlSwa['host'], 'user' => $g2mlSwa['user'], 'password' => $g2mlSwa['password'], 'name' => $database, 'port' => $g2mlSwa['port']];

    // Add the socket when the tests use one.
    if ($g2mlSwa['socket'] !== false && $g2mlSwa['socket'] !== '')
    {
        $creds['socket'] = $g2mlSwa['socket'];
    }

    return $creds;
}

/**
 * The throwaway database's connection (made on first use).
 *
 * @return mysqli
 */
function g2ml_swa_i_link(): mysqli
{
    global $g2mlSwa;

    // Connect once, and reuse the connection.
    if (!($g2mlSwa['link'] instanceof mysqli))
    {
        $link = g2ml_test_connect($g2mlSwa['socket'], $g2mlSwa['host'], $g2mlSwa['port'], $g2mlSwa['database'], $g2mlSwa['user'], $g2mlSwa['password']);

        // Stop with an error when the connection cannot be made.
        if ($link === null)
        {
            throw new RuntimeException('Could not open a connection to the throwaway database');
        }

        // Use the four-byte Unicode character set and a UTC clock, and keep the connection.
        mysqli_set_charset($link, 'utf8mb4');
        mysqli_query($link, "SET time_zone = '+00:00'");
        $g2mlSwa['link'] = $link;
    }

    return $g2mlSwa['link'];
}

/**
 * Run a statement on the throwaway database, stopping loudly when it fails.
 *
 * @param  string $sql
 * @return void
 */
function g2ml_swa_i_exec(string $sql): void
{
    $link = g2ml_swa_i_link();

    // Stop with the database's message when the query failed.
    if (mysqli_query($link, $sql) === false)
    {
        throw new RuntimeException('Query failed: ' . mysqli_error($link) . ' — SQL: ' . substr($sql, 0, 200));
    }
}

/**
 * A checksum of the three tables, with their row counts.
 *
 * @return string
 */
function g2ml_swa_i_snapshot(): string
{
    $link  = g2ml_swa_i_link();
    $parts = [];

    // Take a checksum of each account table.
    foreach (['tblUsers', 'tblAccountTypes', 'tblUserAccountTypes'] as $table)
    {
        $result  = mysqli_query($link, 'CHECKSUM TABLE `' . $table . '`');
        $row     = mysqli_fetch_row($result);
        mysqli_free_result($result);
        $count   = mysqli_query($link, 'SELECT COUNT(*) FROM `' . $table . '`');
        $total   = mysqli_fetch_row($count);
        mysqli_free_result($count);
        $parts[] = $table . '=' . (string) $row[1] . '/' . (string) $total[0];
    }

    return implode(' ', $parts);
}

/**
 * Add an invented account and return its number.
 *
 * @param  string               $label    Its user name (and the start of its e-mail address).
 * @param  array<string, mixed> $changes  Columns to set instead of the defaults.
 * @return int
 */
function g2ml_swa_i_user(string $label, array $changes = []): int
{
    global $g2mlSwa;

    // The default values for a test user.
    $values = [
        'username'           => $label,
        'email'              => $label . '@example.com',
        'passwordHash'       => g2ml_hashPassword($g2mlSwa['secret']),
        'role'               => 'User',
        'isActive'           => 1,
        'isSuspended'        => 0,
        'twoFactorEnabled'   => 0,
        'forcePasswordReset' => 0,
    ];

    // Apply the changes the test asks for.
    foreach ($changes as $key => $value)
    {
        $values[$key] = $value;
    }

    // Insert the user and take the new number.
    $statement = mysqli_prepare(g2ml_swa_i_link(), 'INSERT INTO `tblUsers` (`username`, `email`, `passwordHash`, `role`, `isActive`, `isSuspended`, `twoFactorEnabled`, `forcePasswordReset`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    mysqli_stmt_bind_param($statement, 'ssssiiii', $values['username'], $values['email'], $values['passwordHash'], $values['role'], $values['isActive'], $values['isSuspended'], $values['twoFactorEnabled'], $values['forcePasswordReset']);
    mysqli_stmt_execute($statement);
    $id = (int) mysqli_insert_id(g2ml_swa_i_link());
    mysqli_stmt_close($statement);

    // Remember the user's number under its label.
    $g2mlSwa['ids'][$label] = $id;

    return $id;
}

/**
 * Change one column of one account (values are written by the test only).
 *
 * @param  int    $userUID
 * @param  string $setSql  For example "`isSuspended` = 1".
 * @return void
 */
function g2ml_swa_i_set(int $userUID, string $setSql): void
{
    g2ml_swa_i_exec('UPDATE `tblUsers` SET ' . $setSql . ' WHERE `userUID` = ' . (string) $userUID);
}

/**
 * The facts the wizard reads for the throwaway database.
 *
 * @return array<string, int|null>
 */
function g2ml_swa_i_facts(): array
{
    return g2ml_wizardDatabaseFacts(g2ml_swa_i_link());
}

/**
 * Write a credentials file for a copy, pointing at the throwaway database.
 * Returns false when the runner uses a socket (the site's file has no socket).
 *
 * @param  array<string, mixed> $copy
 * @return bool
 */
function g2ml_swa_i_credsFile(array $copy): bool
{
    global $g2mlSwa;

    // With a socket in use, a credentials file cannot be written, so give nothing.
    if ($g2mlSwa['socket'] !== false && $g2mlSwa['socket'] !== '')
    {
        return false;
    }

    // Build a credentials file for the copy.
    $text = "<?php\n"
        . 'define(\'DB_HOST\', ' . var_export((string) $g2mlSwa['host'], true) . ");\n"
        . 'define(\'DB_USER\', ' . var_export((string) $g2mlSwa['user'], true) . ");\n"
        . 'define(\'DB_PASS\', ' . var_export((string) $g2mlSwa['password'], true) . ");\n"
        . 'define(\'DB_NAME\', ' . var_export($g2mlSwa['database'], true) . ");\n"
        . 'define(\'DB_PORT\', ' . (string) (int) $g2mlSwa['port'] . ");\n";

    // Write the credentials file and mark the copy as installed.
    file_put_contents($copy['auth'] . '/auth_creds.php', $text);
    file_put_contents($copy['auth'] . '/.installed', "installed\n");

    return true;
}

// Test: W7a wizard (database): set-up of the throwaway database, with the real table definitions
test('W7a wizard (database): set-up of the throwaway database, with the real table definitions', function () use (&$g2mlSwa): void
{
    global $db;

    // Remember which database the tests normally use.
    $here = mysqli_fetch_row(mysqli_query($db, 'SELECT DATABASE()'))[0];

    // Make the two throwaway databases.
    mysqli_query($db, 'CREATE DATABASE `' . $g2mlSwa['database'] . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    mysqli_query($db, 'CREATE DATABASE `' . $g2mlSwa['bare'] . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

    // Copy the three account tables' definitions.
    foreach (['tblUsers', 'tblAccountTypes', 'tblUserAccountTypes'] as $table)
    {
        g2ml_swa_i_exec('CREATE TABLE `' . $table . '` LIKE `' . $here . '`.`' . $table . '`');
    }

    // Copy the account types.
    g2ml_swa_i_exec('INSERT INTO `tblAccountTypes` SELECT * FROM `' . $here . '`.`tblAccountTypes`');

    // The account types must hold a global administrator.
    $type = mysqli_fetch_row(mysqli_query(g2ml_swa_i_link(), "SELECT `accountTypeID` FROM `tblAccountTypes` WHERE `roleName` = 'GlobalAdmin' LIMIT 1"));
    assert_true(is_array($type), 'the seeded account types include a global-administrator type');
    $g2mlSwa['adminType'] = (string) $type[0];
});

// Test: W7a wizard (database): the wizard sets up its own connection (UTF-8 text, UTC clock)
test('W7a wizard (database): the wizard sets up its own connection (UTF-8 text, UTC clock)', function () use (&$g2mlSwa): void
{
    $modeBefore = (new mysqli_driver())->report_mode;
    $link       = g2ml_wizardConnect(g2ml_swa_i_creds($g2mlSwa['database']));
    assert_true($link instanceof mysqli);
    assert_same($modeBefore, (new mysqli_driver())->report_mode, 'the request-wide reporting mode is put back (other code relies on it)');

    // The wizard's connection must use UTC, UTF-8 and the right database.
    $row = mysqli_fetch_row(mysqli_query($link, 'SELECT @@session.time_zone, @@character_set_connection, DATABASE()'));
    assert_same('+00:00', $row[0]);
    assert_same('utf8mb4', $row[1]);
    assert_same($g2mlSwa['database'], $row[2]);
    $link->close();

    // A wrong password must give nothing, quietly.
    $wrong = g2ml_swa_i_creds($g2mlSwa['database']);
    $wrong['password'] = 'not-the-password';
    assert_same(null, g2ml_wizardConnect($wrong), 'a refused connection gives nothing, quietly');
});

// Test: W7a wizard (database): no accounts table, or an empty one, is a new site
test('W7a wizard (database): no accounts table, or an empty one, is a new site', function () use (&$g2mlSwa): void
{
    $bare = g2ml_wizardConnect(g2ml_swa_i_creds($g2mlSwa['bare']));
    assert_same(['accounts' => 0, 'admins_any' => 0, 'admins_usable' => 0, 'other_rows' => 0], g2ml_wizardDatabaseFacts($bare));
    $bare->close();

    // With no accounts there must be no accounts, no administrators and no other rows.
    assert_same(['accounts' => 0, 'admins_any' => 0, 'admins_usable' => 0, 'other_rows' => 0], g2ml_swa_i_facts());
});

// Test: W7a wizard (database): only a global administrator who could really sign in counts as usable
test('W7a wizard (database): only a global administrator who could really sign in counts as usable', function () use (&$g2mlSwa): void
{
    $plain = g2ml_swa_i_user('swa_plain');
    $facts = g2ml_swa_i_facts();
    assert_same(1, $facts['other_rows']);
    assert_same(0, $facts['admins_any']);

    // Add an administrator; it must count as usable.
    $admin = g2ml_swa_i_user('swa_admin', ['role' => 'GlobalAdmin']);
    $facts = g2ml_swa_i_facts();
    assert_same(1, $facts['admins_any']);
    assert_same(1, $facts['admins_usable']);
    assert_same(1, $facts['other_rows'], 'an administrator is not an "other" account');

    // Each way of making the administrator unusable, with how to mend it.
    $cases = [
        '`isSuspended` = 1'                                           => '`isSuspended` = 0',
        '`isActive` = 0'                                              => '`isActive` = 1',
        '`twoFactorEnabled` = 1'                                      => '`twoFactorEnabled` = 0',
        '`forcePasswordReset` = 1'                                    => '`forcePasswordReset` = 0',
        "`passwordHash` = '', `username` = '[erased-1]'"              => "`passwordHash` = '" . g2ml_hashPassword($g2mlSwa['secret']) . "', `username` = 'swa_admin'",
    ];

    // Break the administrator in turn, then check the count falls and returns once mended.
    foreach ($cases as $break => $mend)
    {
        g2ml_swa_i_set($admin, $break);
        $facts = g2ml_swa_i_facts();
        assert_same(1, $facts['admins_any'], $break . ' is still a global administrator');
        assert_same(0, $facts['admins_usable'], $break . ' cannot sign in');
        g2ml_swa_i_set($admin, $mend);
    }

    // A lock from wrong passwords on the site does not count against the wizard (#455): a stranger could
    // otherwise throw the only global administrator out of it.
    g2ml_swa_i_set($admin, '`lockedUntil` = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR)'); // Locked for another hour.
    assert_same(1, g2ml_swa_i_facts()['admins_usable']);
    $account = g2ml_wizardAccountFacts(g2ml_swa_i_link(), 'swa_admin', $g2mlSwa['secret']); // Signing in while locked.
    assert_same('', g2ml_wizardSignInDecide($account, true)); // Sign-in is allowed.
    $again = g2ml_wizardAccountFacts(g2ml_swa_i_link(), '', '', $admin); // And the re-check of a running session.
    assert_same('', g2ml_wizardSignInDecide($again, false)); // A running session stays.
    g2ml_swa_i_set($admin, '`lockedUntil` = NULL');

    // An expired global-administrator grant makes an ordinary account (#382): then it is an "other" account.
    g2ml_swa_i_exec("INSERT INTO `tblUserAccountTypes` (`userUID`, `orgHandle`, `accountTypeID`, `isActive`, `expiresAt`) VALUES (" . (string) $admin . ", '[default]', '" . $g2mlSwa['adminType'] . "', 1, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY))");
    $facts = g2ml_swa_i_facts();
    assert_same(0, $facts['admins_any']);
    assert_same(2, $facts['other_rows']);
    g2ml_swa_i_exec('DELETE FROM `tblUserAccountTypes` WHERE `userUID` = ' . (string) $admin);

    // After all the mending the administrator is usable, and a plain user was counted as no administrator.
    assert_same(1, g2ml_swa_i_facts()['admins_usable']);
    assert_true($plain > 0);
});

// Test: W7a wizard (database): the sign-in looks up by user name or e-mail address and checks the password
test('W7a wizard (database): the sign-in looks up by user name or e-mail address and checks the password', function () use (&$g2mlSwa): void
{
    $link  = g2ml_swa_i_link();
    $admin = $g2mlSwa['ids']['swa_admin'];

    // Looking up by user name must find the administrator, and the password must be accepted.
    $byName = g2ml_wizardAccountFacts($link, 'swa_admin', $g2mlSwa['secret']);
    assert_same('', g2ml_wizardSignInDecide($byName));
    assert_same($admin, $byName['user_uid']);

    // Looking up by e-mail address, ignoring capitals and spaces, must find the same administrator.
    $byEmail = g2ml_wizardAccountFacts($link, '  SWA_ADMIN@example.com ', $g2mlSwa['secret']);
    assert_same('', g2ml_wizardSignInDecide($byEmail));

    // A wrong password, an unknown name and a plain user must each be refused for the right reason.
    assert_same('wrong_password', g2ml_wizardSignInDecide(g2ml_wizardAccountFacts($link, 'swa_admin', 'wrong')));
    assert_same('wrong_password', g2ml_wizardSignInDecide(g2ml_wizardAccountFacts($link, 'nobody_here', $g2mlSwa['secret'])));
    assert_same('not_allowed', g2ml_wizardSignInDecide(g2ml_wizardAccountFacts($link, 'swa_plain', $g2mlSwa['secret'])), 'an ordinary account with the right password');

    // Two-step sign-in must ask for a code, and a forced password change must be asked for.
    g2ml_swa_i_set($admin, '`twoFactorEnabled` = 1');
    assert_same('two_factor', g2ml_wizardSignInDecide(g2ml_wizardAccountFacts($link, 'swa_admin', $g2mlSwa['secret'])));
    g2ml_swa_i_set($admin, '`twoFactorEnabled` = 0, `forcePasswordReset` = 1');
    assert_same('must_change_password', g2ml_wizardSignInDecide(g2ml_wizardAccountFacts($link, 'swa_admin', $g2mlSwa['secret'])));
    g2ml_swa_i_set($admin, '`forcePasswordReset` = 0, `isSuspended` = 1');
    assert_same('not_allowed', g2ml_wizardSignInDecide(g2ml_wizardAccountFacts($link, 'swa_admin', $g2mlSwa['secret'])));
    assert_same('not_allowed', g2ml_wizardSignInDecide(g2ml_wizardAccountFacts($link, '', '', $admin), false), 'the re-check on a later request sees it too');
    g2ml_swa_i_set($admin, '`isSuspended` = 0');
    assert_same('', g2ml_wizardSignInDecide(g2ml_wizardAccountFacts($link, '', '', $admin), false));

    // A name that is also somebody else's e-mail address matches two accounts: refused, never a guess.
    $odd = g2ml_swa_i_user('swa_admin@example.com', ['email' => 'swa_odd@example.com']);
    assert_same('wrong_password', g2ml_wizardSignInDecide(g2ml_wizardAccountFacts($link, 'swa_admin@example.com', $g2mlSwa['secret'])));
    g2ml_swa_i_exec('DELETE FROM `tblUsers` WHERE `userUID` = ' . (string) $odd);
});

// Test: W7a wizard (database): a broken accounts table gives no numbers, so nobody signs in or installs
test('W7a wizard (database): a broken accounts table gives no numbers, so nobody signs in or installs', function () use (&$g2mlSwa): void
{
    $bare = g2ml_wizardConnect(g2ml_swa_i_creds($g2mlSwa['bare']));
    mysqli_query($bare, "CREATE TABLE `tblUsers` (`userUID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, `username` VARCHAR(50) NOT NULL, `role` VARCHAR(20) NOT NULL DEFAULT 'User')");
    mysqli_query($bare, "INSERT INTO `tblUsers` (`username`, `role`) VALUES ('swa_left', 'GlobalAdmin')");

    // Read the facts from the bare database.
    $facts = g2ml_wizardDatabaseFacts($bare);
    assert_same(1, $facts['accounts']);
    assert_same(null, $facts['admins_usable'], 'the role tables are missing, so the count is unknown');

    // The wizard must offer recovery.
    $access = g2ml_wizardAccessMode(['https' => true, 'test_copy' => false, 'lock_state' => 'absent', 'lockdown' => false, 'database' => 'ready', 'accounts' => $facts['accounts'], 'admins_any' => $facts['admins_any'], 'admins_usable' => $facts['admins_usable'], 'other_rows' => $facts['other_rows']]);
    assert_same('recovery', $access['mode']);

    // A missing column must count as a database failure, not a wrong password.
    $account = g2ml_wizardAccountFacts($bare, 'swa_left', 'anything');
    assert_true($account['error'], 'a missing column is a database failure, not a wrong password');
    $bare->close();
});

// Test: W7a wizard (page and database): the sign-in, its limits, the lock and unlocking it; every refusal changes no row
test('W7a wizard (page and database): the sign-in, its limits, the lock and unlocking it; every refusal changes no row', function () use (&$g2mlSwa): void
{
    if (!g2ml_swh_available())
    {
        echo "  SKIPPED LOUDLY: shell_exec() is not available, so the page was not run\n";
        return;
    }

    // Make the copy of the site for this test.
    $copy = g2ml_swh_make();

    // Run the checks, putting the copy away at the end.
    try
    {
        if (!g2ml_swa_i_credsFile($copy))
        {
            echo "  SKIPPED LOUDLY: the test server is reached by a socket, which the site's credentials file cannot name\n";
            return;
        }

        // Take a snapshot of the account rows.
        $before = g2ml_swa_i_snapshot();

        // The sign-in page must open with a password field.
        $page = g2ml_swh_request($copy);
        assert_same(200, $page['status']);
        assert_contains('<h1>Sign in to the setup wizard</h1>', $page['body']);
        assert_contains('autocomplete="current-password"', $page['body']);

        // A sign-in without the token must be refused.
        $noCsrf = g2ml_swh_request($copy, 'POST', ['action' => 'sign_in', 'login' => 'swa_admin', 'password' => $g2mlSwa['secret']], $page['session']);
        assert_same(400, $noCsrf['status']);

        // Keep the page's session.
        $session = $page['session'];

        // Five wrong passwords must each be refused.
        for ($index = 0; $index < 5; $index++)
        {
            $wrong = g2ml_swh_submit($copy, $session, ['action' => 'sign_in', 'login' => 'swa_admin', 'password' => 'wrong-' . (string) $index]);
            assert_same(401, $wrong['status']);
            assert_contains('The user name or password is not right.', $wrong['body']);
            $session = $wrong['session'];
        }

        // The sixth attempt must be refused with 429 even with the right password.
        $limited = g2ml_swh_submit($copy, $session, ['action' => 'sign_in', 'login' => 'swa_admin', 'password' => $g2mlSwa['secret']]);
        assert_same(429, $limited['status'], 'the sixth try from one connection is not checked, even with the right password');

        // An ordinary user must be refused.
        $plain = g2ml_swh_submit($copy, '', ['action' => 'sign_in', 'login' => 'swa_plain', 'password' => $g2mlSwa['secret']], ['REMOTE_ADDR' => '203.0.113.20']);
        assert_same(403, $plain['status']);
        assert_contains('cannot use the setup wizard', $plain['body']);

        // A working site must offer no recovery code.
        $installTry = g2ml_swh_submit($copy, '', ['action' => 'recovery_make'], ['REMOTE_ADDR' => '203.0.113.20']);
        assert_same(400, $installTry['status'], 'a working site offers no recovery code');
        assert_false(file_exists($copy['auth'] . '/.setup_recovery_token'));

        // The administrator must sign in and be let into the wizard.
        $in = g2ml_swh_submit($copy, '', ['action' => 'sign_in', 'login' => 'swa_admin@example.com', 'password' => $g2mlSwa['secret']], ['REMOTE_ADDR' => '203.0.113.21']);
        assert_same(303, $in['status']);
        $inside = g2ml_swh_request($copy, 'GET', [], $in['session'], ['REMOTE_ADDR' => '203.0.113.21']);
        assert_contains('Signed in as swa_admin, a global administrator.', $inside['body']);

        // The checks must not have changed any row.
        assert_same($before, g2ml_swa_i_snapshot(), 'nothing the access check did changed a row');

        // Suspending the account puts the person out on their next request.
        g2ml_swa_i_set($g2mlSwa['ids']['swa_admin'], '`isSuspended` = 1');
        $out = g2ml_swh_request($copy, 'GET', [], $in['session'], ['REMOTE_ADDR' => '203.0.113.21']);
        assert_contains('Your setup session has ended', $out['body']);
        assert_false(strpos($out['body'], 'Signed in as') !== false);
        g2ml_swa_i_set($g2mlSwa['ids']['swa_admin'], '`isSuspended` = 0');

        // A second administrator with two-step sign-in is refused even with the right password.
        $second = g2ml_swa_i_user('swa_two_step', ['role' => 'GlobalAdmin', 'twoFactorEnabled' => 1]);
        $twoStep = g2ml_swh_submit($copy, '', ['action' => 'sign_in', 'login' => 'swa_two_step', 'password' => $g2mlSwa['secret']], ['REMOTE_ADDR' => '203.0.113.22']);
        assert_same(403, $twoStep['status']);
        assert_contains('two-step sign-in', $twoStep['body']);
        g2ml_swa_i_exec('DELETE FROM `tblUsers` WHERE `userUID` = ' . (string) $second);

        // The test's own updates above changed the rows' "updated" times: compare from here on.
        $before = g2ml_swa_i_snapshot();

        // Twenty wrong passwords from twenty connections lock the sign-in for everybody. The count starts
        // again here, so the tries above (which also counted) do not bring the lock forward.
        unlink($copy['auth'] . '/.setup_attempts');
        $signedIn = g2ml_swh_submit($copy, '', ['action' => 'sign_in', 'login' => 'swa_admin', 'password' => $g2mlSwa['secret']], ['REMOTE_ADDR' => '203.0.113.23']);
        assert_same(303, $signedIn['status']);

        // Guess the password twenty times.
        for ($index = 0; $index < 20; $index++)
        {
            $guess = g2ml_swh_submit($copy, '', ['action' => 'sign_in', 'login' => 'swa_admin', 'password' => 'guess-' . (string) $index], ['REMOTE_ADDR' => '198.51.100.' . (string) ($index + 1)]);
            assert_same(401, $guess['status'], 'guess ' . (string) $index);
        }

        // The page must say sign-in is locked and offer no password field.
        $locked = g2ml_swh_request($copy, 'GET', [], '', ['REMOTE_ADDR' => '192.0.2.50']);
        assert_contains('sign-in is locked', $locked['body']);
        assert_false(strpos($locked['body'], 'name="password"') !== false, 'no password field while locked');

        // The right password must do nothing while locked.
        $lockedSignIn = g2ml_swh_submit($copy, '', ['action' => 'sign_in', 'login' => 'swa_admin', 'password' => $g2mlSwa['secret']], ['REMOTE_ADDR' => '192.0.2.51']);
        assert_same(400, $lockedSignIn['status'], 'the right password does nothing while locked');

        // D-137: the lock stops new sign-ins, but somebody already signed in stays in.
        $stillIn = g2ml_swh_request($copy, 'GET', [], $signedIn['session'], ['REMOTE_ADDR' => '203.0.113.23']);
        assert_contains('Signed in as swa_admin', $stillIn['body']);

        // Ask for a recovery code, and read it from its file.
        $made = g2ml_swh_submit($copy, '', ['action' => 'recovery_make'], ['REMOTE_ADDR' => '192.0.2.52']);
        assert_same(303, $made['status']);
        $code = g2ml_wizardRecoveryParse((string) file_get_contents($copy['auth'] . '/.setup_recovery_token'))['code'];

        // D-137: the recovery code unlocks AND lets the person in.
        $unlocked = g2ml_swh_submit($copy, $made['session'], ['action' => 'recovery_use', 'code' => $code], ['REMOTE_ADDR' => '192.0.2.52']);
        assert_same(303, $unlocked['status']);
        assert_not_same($made['session'], $unlocked['session'], 'a new session number on coming in');
        assert_same(0, g2ml_wizardAttemptsUpdate($copy['auth'] . '/.setup_attempts', null, time())['lockdown']);
        $afterUnlock = g2ml_swh_request($copy, 'GET', [], $unlocked['session'], ['REMOTE_ADDR' => '192.0.2.52']);
        assert_contains('You are in the setup wizard', $afterUnlock['body']);
        assert_contains('sign-in was locked', $afterUnlock['body']);

        // The same stranger locks it again at once: the owner stays in.
        for ($index = 0; $index < 20; $index++)
        {
            g2ml_swh_submit($copy, '', ['action' => 'sign_in', 'login' => 'swa_admin', 'password' => 'again-' . (string) $index], ['REMOTE_ADDR' => '198.51.100.' . (string) ($index + 101)]);
        }

        // Unlock, then lock again; the page must say you are in the wizard.
        assert_true(g2ml_wizardAttemptsUpdate($copy['auth'] . '/.setup_attempts', null, time())['lockdown'] > 0);
        $relocked = g2ml_swh_request($copy, 'GET', [], $unlocked['session'], ['REMOTE_ADDR' => '192.0.2.52']);
        assert_contains('You are in the setup wizard', $relocked['body']);

        // No refusal and no unlock may have changed a row.
        assert_same($before, g2ml_swa_i_snapshot(), 'no refusal and no unlock changed a row');
    }
    finally
    {
        g2ml_swh_remove($copy['base']);
    }
});

// Test: W7a wizard (page and database): a test copy offers only the sign-in; an installed site with no usable administrator offers recovery
test('W7a wizard (page and database): a test copy offers only the sign-in; an installed site with no usable administrator offers recovery', function () use (&$g2mlSwa): void
{
    if (!g2ml_swh_available())
    {
        echo "  SKIPPED LOUDLY: shell_exec() is not available, so the page was not run\n";
        return;
    }

    // Make a copy for the test site.
    $alpha = g2ml_swh_make('alpha');

    // Run the checks, putting the copy away at the end.
    try
    {
        if (!g2ml_swa_i_credsFile($alpha))
        {
            echo "  SKIPPED LOUDLY: the test server is reached by a socket, which the site's credentials file cannot name\n";
            return;
        }

        // Make the copy look like a site that is not installed.
        unlink($alpha['auth'] . '/.installed');

        // The sign-in page must open.
        $page = g2ml_swh_request($alpha);
        assert_same(200, $page['status']);
        assert_contains('<h1>Sign in to the setup wizard</h1>', $page['body']);

        // The test copy must refuse the recovery and install-code actions.
        $recovery = g2ml_swh_submit($alpha, $page['session'], ['action' => 'recovery_make']);
        assert_same(400, $recovery['status']);
        $install = g2ml_swh_submit($alpha, $page['session'], ['action' => 'install_code', 'code' => str_repeat('a', 64)]);
        assert_same(400, $install['status']);
        assert_false(file_exists($alpha['auth'] . '/.install_token'));

        // The administrator must sign in.
        $in = g2ml_swh_submit($alpha, $page['session'], ['action' => 'sign_in', 'login' => 'swa_admin', 'password' => $g2mlSwa['secret']]);
        assert_same(303, $in['status']);

        // A locked test copy: a recovery code lifts the lock and lets nobody in (D-029).
        $locked                = g2ml_wizardAttemptsUpdate($alpha['auth'] . '/.setup_attempts', null, time());
        $locked['lockdown']    = time();
        file_put_contents($alpha['auth'] . '/.setup_attempts', json_encode($locked));
        $made = g2ml_swh_submit($alpha, '', ['action' => 'recovery_make']);
        assert_same(303, $made['status']);
        $code     = g2ml_wizardRecoveryParse((string) file_get_contents($alpha['auth'] . '/.setup_recovery_token'))['code'];
        $unlocked = g2ml_swh_submit($alpha, $made['session'], ['action' => 'recovery_use', 'code' => $code]);
        assert_same(303, $unlocked['status']);
        $after = g2ml_swh_request($alpha, 'GET', [], $unlocked['session']);
        assert_contains('sign-in is unlocked', $after['body']);
        assert_contains('<h1>Sign in to the setup wizard</h1>', $after['body']);
        assert_false(strpos($after['body'], 'You are in') !== false);

        // No usable administrator on a test copy: refused outright (no recovery there).
        g2ml_swa_i_set($g2mlSwa['ids']['swa_admin'], '`isSuspended` = 1');
        $refused = g2ml_swh_request($alpha, 'GET', [], $in['session']);
        assert_same(403, $refused['status']);
        g2ml_swa_i_set($g2mlSwa['ids']['swa_admin'], '`isSuspended` = 0');
    }
    finally
    {
        g2ml_swh_remove($alpha['base']);
    }

    // Make a copy for the live site.
    $live = g2ml_swh_make();

    // Run the checks, putting the copy away at the end.
    try
    {
        if (!g2ml_swa_i_credsFile($live))
        {
            return;
        }

        // Force a password change; the page must offer recovery, then undo it.
        g2ml_swa_i_set($g2mlSwa['ids']['swa_admin'], '`forcePasswordReset` = 1');
        $page = g2ml_swh_request($live);
        assert_contains('<h1>Recover the setup wizard</h1>', $page['body'], 'its only administrator must change a password first, so nobody can sign in here');
        g2ml_swa_i_set($g2mlSwa['ids']['swa_admin'], '`forcePasswordReset` = 0');

        // The install code is never offered once a global administrator exists, even without the lock file.
        unlink($live['auth'] . '/.installed');
        $noLock = g2ml_swh_request($live);
        assert_contains('<h1>Sign in to the setup wizard</h1>', $noLock['body']);
        assert_false(file_exists($live['auth'] . '/.install_token'));
    }
    finally
    {
        g2ml_swh_remove($live['base']);
    }
});

// Test: W7a wizard (database): clean-up of the throwaway databases
test('W7a wizard (database): clean-up of the throwaway databases', function () use (&$g2mlSwa): void
{
    global $db;

    // Close the connection and forget it.
    if ($g2mlSwa['link'] instanceof mysqli)
    {
        $g2mlSwa['link']->close();
        $g2mlSwa['link'] = null;
    }

    // Drop both throwaway databases.
    mysqli_query($db, 'DROP DATABASE IF EXISTS `' . $g2mlSwa['database'] . '`');
    mysqli_query($db, 'DROP DATABASE IF EXISTS `' . $g2mlSwa['bare'] . '`');

    // They must be gone.
    assert_same(0, (int) mysqli_fetch_row(mysqli_query($db, "SELECT COUNT(*) FROM `information_schema`.`SCHEMATA` WHERE `SCHEMA_NAME` IN ('" . $g2mlSwa['database'] . "', '" . $g2mlSwa['bare'] . "')"))[0]);
});
