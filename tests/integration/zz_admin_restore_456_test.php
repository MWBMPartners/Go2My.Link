<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * ============================================================================
 * 🧪 Integration tests — restoring a global administrator (#456, D-172)
 * ============================================================================
 *
 * Runs the setup wizard's page in child PHP processes against a throwaway
 * database, and follows the restore route: the link on the sign-in page, the
 * code from the server file, choosing an administrator, and the reset link sent
 * by e-mail or shown on screen. E-mail is caught by giving PHP a stand-in
 * "sendmail" program, so nothing is really sent.
 *
 * Every value is invented. Helper names start g2ml_456r_.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #456
 * ============================================================================
 */

declare(strict_types=1);

// $db and the connection settings ($socket, $host, $port, $user, $password)
// come from tests/run_integration.php.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

require_once dirname(__DIR__, 2) . '/web/_functions/security.php'; // g2ml_hashPassword(), when this file runs on its own.
require_once dirname(__DIR__) . '/setup_wizard_harness.php';

// The throwaway database, made unique for this run.
$g2ml456r = [
    'database' => 'g2ml_456r_' . bin2hex(random_bytes(5)),
    'host'     => $host,
    'port'     => $port,
    'user'     => $user,
    'password' => $password,
    'socket'   => $socket,
    'link'     => null,
    'ids'      => [],
    'secret'   => 'Invented-Restore-Password-1',
];

/**
 * The connection to the throwaway database (made on first use).
 *
 * @return mysqli
 */
function g2ml_456r_link(): mysqli
{
    global $g2ml456r;

    if (!($g2ml456r['link'] instanceof mysqli)) // Not open yet.
    {
        $link = g2ml_test_connect($g2ml456r['socket'], $g2ml456r['host'], $g2ml456r['port'], $g2ml456r['database'], $g2ml456r['user'], $g2ml456r['password']);

        if ($link === null) // Refused.
        {
            throw new RuntimeException('Could not open a connection to the throwaway database');
        }

        // The same character set as the site.
        mysqli_set_charset($link, 'utf8mb4');
        mysqli_query($link, "SET time_zone = '+00:00'");
        $g2ml456r['link'] = $link;
    }

    return $g2ml456r['link'];
}

/**
 * Run a statement, stopping loudly when it fails.
 *
 * @param  string $sql
 * @return void
 */
function g2ml_456r_exec(string $sql): void
{
    if (mysqli_query(g2ml_456r_link(), $sql) === false) // Refused.
    {
        throw new RuntimeException('Query failed: ' . mysqli_error(g2ml_456r_link()) . ' — ' . substr($sql, 0, 200));
    }
}

/**
 * The first column of the first row of a query.
 *
 * @param  string $sql
 * @return string|null
 */
function g2ml_456r_value(string $sql): ?string
{
    $result = mysqli_query(g2ml_456r_link(), $sql);
    $row    = mysqli_fetch_row($result);
    mysqli_free_result($result);

    if (!is_array($row) || $row[0] === null) // Nothing.
    {
        return null;
    }

    return (string) $row[0];
}

/**
 * Start again with a fresh set of accounts: two usable global administrators
 * and one of each account that must never be restored.
 *
 * @return void
 */
function g2ml_456r_accounts(): void
{
    global $g2ml456r;

    // Start from no grants.
    g2ml_456r_exec('DELETE FROM `tblUserAccountTypes`');
    g2ml_456r_exec('DELETE FROM `tblUsers`');
    g2ml_456r_exec('DELETE FROM `tblActivityLog`');

    $hash     = g2ml_hashPassword($g2ml456r['secret']);
    $accounts = [ // Label => role, active, suspended, erased, grant expired.
        'boss'      => ['GlobalAdmin', 1, 0, false, false],
        'deputy'    => ['GlobalAdmin', 1, 0, false, false],
        'ordinary'  => ['User', 1, 0, false, false],
        'suspended' => ['GlobalAdmin', 1, 1, false, false],
        'inactive'  => ['GlobalAdmin', 0, 0, false, false],
        'erased'    => ['GlobalAdmin', 1, 0, true, false],
        'expired'   => ['GlobalAdmin', 1, 0, false, true],
    ];
    $type = g2ml_456r_value("SELECT `accountTypeID` FROM `tblAccountTypes` WHERE `roleName` = 'GlobalAdmin' LIMIT 1");

    // One account for each case the page must treat differently.
    foreach ($accounts as $label => [$role, $active, $suspended, $erased, $expired])
    {
        $username = $label;
        $password = $hash;

        if ($erased) // As the erasure code leaves it.
        {
            $username = '[erased-' . $label . ']';
            $password = '';
        }

        // Add this account.
        g2ml_456r_exec("INSERT INTO `tblUsers` (`username`, `email`, `passwordHash`, `firstName`, `role`, `isActive`, `isSuspended`, `emailVerified`) VALUES ('" . $username . "', '" . $label . "-person@example.com', '" . $password . "', 'Sam', '" . $role . "', " . $active . ', ' . $suspended . ', 1)');
        $id = (int) mysqli_insert_id(g2ml_456r_link());
        $g2ml456r['ids'][$label] = $id;

        if ($expired) // Its administrator grant ran out yesterday, so its role in effect is not the stored one.
        {
            g2ml_456r_exec('INSERT INTO `tblUserAccountTypes` (`userUID`, `orgHandle`, `accountTypeID`, `expiresAt`, `isActive`) VALUES (' . $id . ", '[default]', '" . $type . "', DATE_SUB(NOW(), INTERVAL 1 DAY), 1)");
        }
    }
}

/**
 * A copy of the site pointing at the throwaway database, with e-mail caught in
 * a file and PHP's log in another. Null when the server is reached by a socket.
 *
 * @param  string $folder    'web', or 'alpha' for a test copy.
 * @param  bool   $mailWorks Whether the stand-in mailer accepts messages.
 * @return array<string, mixed>|null
 */
function g2ml_456r_copy(string $folder = 'web', bool $mailWorks = true): ?array
{
    global $g2ml456r;

    if ($g2ml456r['socket'] !== false && $g2ml456r['socket'] !== '') // The credentials file has no socket.
    {
        echo "  SKIPPED LOUDLY: the test server is reached by a socket\n";
        return null;
    }

    if (!g2ml_swh_available()) // No child processes.
    {
        echo "  SKIPPED LOUDLY: shell_exec() is not available\n";
        return null;
    }

    // Make a private copy of the site for the wizard to run in.
    $copy = g2ml_swh_make($folder);
    $text = "<?php\n"
        . 'define(\'DB_HOST\', ' . var_export((string) $g2ml456r['host'], true) . ");\n"
        . 'define(\'DB_USER\', ' . var_export((string) $g2ml456r['user'], true) . ");\n"
        . 'define(\'DB_PASS\', ' . var_export((string) $g2ml456r['password'], true) . ");\n"
        . 'define(\'DB_NAME\', ' . var_export($g2ml456r['database'], true) . ");\n"
        . 'define(\'DB_PORT\', ' . (string) (int) $g2ml456r['port'] . ");\n"
        . 'define(\'ENCRYPTION_SALT\', ' . var_export(str_repeat('a1b2c3d4', 8), true) . ");\n";
    file_put_contents($copy['auth'] . '/auth_creds.php', $text);
    file_put_contents($copy['auth'] . '/.installed', "installed\n");

    $mailer = 'cat >> ' . $copy['base'] . '/mail.txt'; // Keeps what would have been sent.

    if (!$mailWorks) // A mail system that refuses everything.
    {
        $mailer = '/bin/false'; // A bare "false" would be read by PHP as the word for "off".
    }

    // Settings for the child process: where its e-mail and errors go.
    $copy['ini'] = ['sendmail_path' => $mailer, 'log_errors' => '1', 'error_log' => $copy['base'] . '/php.log'];
    $copy['get'] = ['way' => 'restore'];

    return $copy;
}

/**
 * The text of a file in a copy ('' when it is not there).
 *
 * @param  array<string, mixed> $copy
 * @param  string               $name
 * @return string
 */
function g2ml_456r_file(array $copy, string $name): string
{
    $path = $copy['base'] . '/' . $name;

    if (!is_file($path)) // Never written.
    {
        return '';
    }

    return (string) file_get_contents($path);
}

/**
 * Press "Make a recovery code", read it off the server and type it in.
 *
 * @param  array<string, mixed> $copy
 * @return array{status: int, body: string, session: string}  The page after coming in.
 */
function g2ml_456r_comeIn(array $copy): array
{
    $made = g2ml_swh_submit($copy, '', ['action' => 'recovery_make']);
    $file = json_decode((string) @file_get_contents($copy['auth'] . '/.setup_recovery_token'), true);
    assert_true(is_array($file), 'a recovery code was written to the server (status ' . $made['status'] . ')');
    $used = g2ml_swh_submit($copy, $made['session'], ['action' => 'recovery_use', 'code' => $file['code']]);
    assert_same(303, $used['status'], 'the recovery code is accepted');

    return g2ml_swh_request($copy, 'GET', [], $used['session']);
}

/**
 * The reset token stored for an account (its fingerprint), or null.
 *
 * @param  string $label
 * @return string|null
 */
function g2ml_456r_stored(string $label): ?string
{
    global $g2ml456r;

    return g2ml_456r_value('SELECT `passwordResetToken` FROM `tblUsers` WHERE `userUID` = ' . (int) $g2ml456r['ids'][$label]);
}

/**
 * The restore token in some text ('' when there is none).
 *
 * @param  string $text
 * @return string
 */
function g2ml_456r_token(string $text): string
{
    $found = [];

    // Take the link out of the text, when there is one.
    if (preg_match('/reset-password\?token=(server-[0-9a-f]{64})/', $text, $found) === 1)
    {
        return $found[1];
    }

    return '';
}

/**
 * Press one of the two restore buttons.
 *
 * @param  array<string, mixed> $copy
 * @param  string               $session
 * @param  string               $action  'restore_email' or 'restore_show'.
 * @param  int                  $userUID
 * @return array{status: int, body: string, session: string}
 */
function g2ml_456r_press(array $copy, string $session, string $action, int $userUID): array
{
    return g2ml_swh_submit($copy, $session, ['action' => $action, 'account' => (string) $userUID]);
}

// Test: make the throwaway database.
test('#456 restore: set-up of the throwaway database', function () use (&$g2ml456r): void
{
    global $db;

    // Where the real tables are.
    $here = mysqli_fetch_row(mysqli_query($db, 'SELECT DATABASE()'))[0];
    mysqli_query($db, 'CREATE DATABASE `' . $g2ml456r['database'] . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

    // Copy the shape of each table needed.
    foreach (['tblUsers', 'tblAccountTypes', 'tblUserAccountTypes', 'tblActivityLog', 'tblSettings', 'tblUserSessions', 'tblFormAttempts', 'tblErrorLog'] as $table)
    {
        g2ml_456r_exec('CREATE TABLE `' . $table . '` LIKE `' . $here . '`.`' . $table . '`');
    }

    g2ml_456r_exec('INSERT INTO `tblAccountTypes` SELECT * FROM `' . $here . '`.`tblAccountTypes`');
    // The settings table has a column the database works out itself, so only the others are copied.
    $columns = mysqli_fetch_row(mysqli_query($db, "SELECT GROUP_CONCAT(CONCAT('`', `COLUMN_NAME`, '`')) FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblSettings' AND `EXTRA` NOT LIKE '%GENERATED%'"))[0];
    g2ml_456r_exec('INSERT INTO `tblSettings` (' . $columns . ') SELECT ' . $columns . ' FROM `' . $here . '`.`tblSettings`');
    g2ml_456r_exec("UPDATE `tblSettings` SET `settingValue` = '0' WHERE `settingID` = 'security.password_leak_check'");
    assert_true(true);
});

// Test: the link is on the sign-in page of the live copy only.
test('#456 restore: the sign-in page links to it, except on a test copy', function (): void
{
    g2ml_456r_accounts();
    $copy = g2ml_456r_copy();
    $test = g2ml_456r_copy('alpha');

    // Skip when a copy could not be made.
    if ($copy === null || $test === null)
    {
        return;
    }

    try
    {
        unset($copy['get'], $test['get']); // The ordinary sign-in page.
        assert_contains('href="?way=restore"', g2ml_swh_request($copy)['body']);
        assert_false(str_contains(g2ml_swh_request($test)['body'], 'way=restore'));
    }
    finally
    {
        g2ml_swh_remove($copy['base']);
        g2ml_swh_remove($test['base']);
    }
});

// Test: no recovery code without the restore link.
test('#456 restore: without the restore link a working site still makes no recovery code', function (): void
{
    g2ml_456r_accounts();
    $copy = g2ml_456r_copy();

    // Skip when a copy could not be made.
    if ($copy === null)
    {
        return;
    }

    // Press the button, then remove the copy.
    try
    {
        unset($copy['get']);
        $answer = g2ml_swh_submit($copy, '', ['action' => 'recovery_make']);
        assert_same(400, $answer['status']);
        assert_false(is_file($copy['auth'] . '/.setup_recovery_token'));
    }
    finally
    {
        g2ml_swh_remove($copy['base']);
    }
});

// Test: who is listed.
test('#456 restore: on a working site the code lets the person in, listing only usable global administrators', function (): void
{
    g2ml_456r_accounts();
    $copy = g2ml_456r_copy();

    // Skip when a copy could not be made.
    if ($copy === null)
    {
        return;
    }

    try
    {
        $page = g2ml_456r_comeIn($copy);
        assert_contains('Restore an administrator', $page['body']);
        assert_contains('boss', $page['body']);
        assert_contains('deputy', $page['body']);
        assert_false(str_contains($page['body'], 'boss-person@example.com')); // Partly hidden.
        assert_contains('b***@e***.com', $page['body']);

        // None of the unusable accounts is listed.
        foreach (['ordinary', 'suspended', 'inactive', 'erased', 'expired'] as $label)
        {
            assert_false(str_contains($page['body'], $label), $label . ' must not be offered');
        }

        // Nothing else the wizard does is offered.
        assert_false(str_contains($page['body'], 'Upgrade the database'));
    }
    finally
    {
        g2ml_swh_remove($copy['base']);
    }
});

// Test: every other wizard action is refused.
test('#456 restore: the restore grant can only restore', function (): void
{
    g2ml_456r_accounts();
    $copy = g2ml_456r_copy();

    // Skip when a copy could not be made.
    if ($copy === null)
    {
        return;
    }

    // Come in with a code, then try the other actions.
    try
    {
        $in = g2ml_456r_comeIn($copy);

        // Each one is refused.
        foreach (['upgrade_run', 'upgrade_backup', 'old_check', 'old_move', 'setup_database', 'setup_build', 'setup_admin', 'setup_finish'] as $action)
        {
            $answer = g2ml_swh_submit($copy, $in['session'], ['action' => $action]);
            assert_same(409, $answer['status'], $action);
        }
    }
    finally
    {
        g2ml_swh_remove($copy['base']);
    }
});

// Test: a number sent by hand is checked again.
test('#456 restore: an account that is not a usable global administrator is refused even when its number is sent by hand', function () use (&$g2ml456r): void
{
    g2ml_456r_accounts();
    $copy = g2ml_456r_copy();

    // Skip when a copy could not be made.
    if ($copy === null)
    {
        return;
    }

    // Come in with a code, then send each number.
    try
    {
        $in = g2ml_456r_comeIn($copy);

        // Each unusable account is refused.
        foreach (['ordinary', 'suspended', 'inactive', 'erased', 'expired'] as $label)
        {
            $answer = g2ml_456r_press($copy, $in['session'], 'restore_show', $g2ml456r['ids'][$label]);
            assert_same(403, $answer['status'], $label);
            assert_same(null, g2ml_456r_stored($label), $label);
            assert_same('', g2ml_456r_token($answer['body']), $label);
        }

        // And nothing was recorded.
        assert_same('0', g2ml_456r_value("SELECT COUNT(*) FROM `tblActivityLog` WHERE `logAction` = 'admin_restore'"));
    }
    finally
    {
        g2ml_swh_remove($copy['base']);
    }
});

// Test: the link shown on screen.
test('#456 restore: showing the link records it, keeps the old password, tells the other administrators, and leaves the link out of every log', function () use (&$g2ml456r): void
{
    g2ml_456r_accounts();
    $copy = g2ml_456r_copy();

    // Skip when a copy could not be made.
    if ($copy === null)
    {
        return;
    }

    // Come in with a code and ask to see the link.
    try
    {
        $boss = (int) $g2ml456r['ids']['boss'];
        $hash = g2ml_456r_value('SELECT `passwordHash` FROM `tblUsers` WHERE `userUID` = ' . $boss);
        $in   = g2ml_456r_comeIn($copy);
        $page = g2ml_456r_press($copy, $in['session'], 'restore_show', $boss);
        assert_same(200, $page['status']);
        $token = g2ml_456r_token($page['body']);
        assert_true($token !== '', 'the link is on the page');
        assert_contains('https://go2my.link/reset-password?token=server-', $page['body']);
        assert_same('server-' . hash('sha256', $token), g2ml_456r_stored('boss'));
        assert_same($hash, g2ml_456r_value('SELECT `passwordHash` FROM `tblUsers` WHERE `userUID` = ' . $boss), 'the old password keeps working');
        assert_same('started', g2ml_456r_value("SELECT `logStatus` FROM `tblActivityLog` WHERE `logAction` = 'admin_restore' AND `userUID` = " . $boss));

        $mail = quoted_printable_decode(g2ml_456r_file($copy, 'mail.txt'));
        assert_contains('boss-person@example.com', $mail); // The account itself is told.
        assert_contains('deputy-person@example.com', $mail); // And the other administrator.
        assert_false(str_contains($mail, 'suspended-person@example.com'));
        assert_false(str_contains($mail, 'server-')); // The notices never carry the link.

        // Everything the log holds about requests.
        $log = (string) g2ml_456r_value("SELECT GROUP_CONCAT(CONCAT_WS(' ', `logData`, `requestPath`, `requestReferer`) SEPARATOR ' ') FROM `tblActivityLog`");
        assert_false(str_contains($log, $token));
        assert_false(str_contains(g2ml_456r_file($copy, 'php.log'), $token));

        // Look in every session file.
        foreach (glob($copy['root'] . '/_sessions/setup/*') as $file)
        {
            assert_false(str_contains((string) file_get_contents($file), $token));
        }
    }
    finally
    {
        g2ml_swh_remove($copy['base']);
    }
});

// Test: the link sent by e-mail.
test('#456 restore: e-mailing the link sends it and does not put it on the page', function () use (&$g2ml456r): void
{
    g2ml_456r_accounts();
    $copy = g2ml_456r_copy();

    // Skip when a copy could not be made.
    if ($copy === null)
    {
        return;
    }

    // Come in with a code and ask for the e-mail.
    try
    {
        $in   = g2ml_456r_comeIn($copy);
        $page = g2ml_456r_press($copy, $in['session'], 'restore_email', (int) $g2ml456r['ids']['boss']);
        assert_same(200, $page['status']);
        assert_same('', g2ml_456r_token($page['body']));
        $token = g2ml_456r_token(quoted_printable_decode(g2ml_456r_file($copy, 'mail.txt')));
        assert_true($token !== '', 'the e-mail carries the link');
        assert_same('server-' . hash('sha256', $token), g2ml_456r_stored('boss'));
        assert_false(str_contains(g2ml_456r_file($copy, 'php.log'), $token));
    }
    finally
    {
        g2ml_swh_remove($copy['base']);
    }
});

// Test: a failed e-mail is said.
test('#456 restore: when the e-mail cannot be sent the page says so', function () use (&$g2ml456r): void
{
    g2ml_456r_accounts();
    $copy = g2ml_456r_copy('web', false);

    // Skip when a copy could not be made.
    if ($copy === null)
    {
        return;
    }

    // Come in with a code, with a mailer that always fails.
    try
    {
        $in   = g2ml_456r_comeIn($copy);
        $page = g2ml_456r_press($copy, $in['session'], 'restore_email', (int) $g2ml456r['ids']['boss']);
        assert_same(503, $page['status']);
        assert_contains('could not be sent', $page['body']);
    }
    finally
    {
        g2ml_swh_remove($copy['base']);
    }
});

// Test: no record, no link.
test('#456 restore: when the record cannot be written no link is made', function () use (&$g2ml456r): void
{
    g2ml_456r_accounts();
    $copy = g2ml_456r_copy();

    // Skip when a copy could not be made.
    if ($copy === null)
    {
        return;
    }

    // Come in with a code first.
    try
    {
        $in = g2ml_456r_comeIn($copy);
        g2ml_456r_exec('RENAME TABLE `tblActivityLog` TO `tblActivityLogAway`');

        // Take the log table away, and always put it back.
        try
        {
            $page = g2ml_456r_press($copy, $in['session'], 'restore_show', (int) $g2ml456r['ids']['boss']);
        }
        finally
        {
            g2ml_456r_exec('RENAME TABLE `tblActivityLogAway` TO `tblActivityLog`');
        }

        // The page says it could not be done.
        assert_same(503, $page['status']);
        assert_same('', g2ml_456r_token($page['body']));
        assert_same(null, g2ml_456r_stored('boss'));
    }
    finally
    {
        g2ml_swh_remove($copy['base']);
    }
});

// Test: a password sign-in does not restore.
test('#456 restore: somebody signed in with a password is not offered it', function () use (&$g2ml456r): void
{
    g2ml_456r_accounts();
    $copy = g2ml_456r_copy();

    // Skip when a copy could not be made.
    if ($copy === null)
    {
        return;
    }

    // Sign in as usual, then look and press.
    try
    {
        $in   = g2ml_swh_submit($copy, '', ['action' => 'sign_in', 'login' => 'boss', 'password' => $g2ml456r['secret']]);
        $page = g2ml_swh_request($copy, 'GET', [], $in['session']);
        assert_contains('Signed in as boss', $page['body']);
        assert_false(str_contains($page['body'], 'restore_show'));
        $answer = g2ml_456r_press($copy, $in['session'], 'restore_show', (int) $g2ml456r['ids']['deputy']);
        assert_same(400, $answer['status']);
        assert_same(null, g2ml_456r_stored('deputy'));
    }
    finally
    {
        g2ml_swh_remove($copy['base']);
    }
});

// Test: a test copy is refused.
test('#456 restore: a test copy makes no code, takes no code and restores nobody', function () use (&$g2ml456r): void
{
    g2ml_456r_accounts();
    $copy = g2ml_456r_copy('alpha');

    // Skip when a copy could not be made.
    if ($copy === null)
    {
        return;
    }

    // Each of the three actions is refused.
    try
    {
        assert_same(400, g2ml_swh_submit($copy, '', ['action' => 'recovery_make'])['status']);
        assert_false(is_file($copy['auth'] . '/.setup_recovery_token'));
        $code = str_repeat('ab', 32);
        file_put_contents($copy['auth'] . '/.setup_recovery_token', json_encode(['code' => $code, 'made' => time()]));
        assert_same(400, g2ml_swh_submit($copy, '', ['action' => 'recovery_use', 'code' => $code])['status']);
        assert_same(400, g2ml_456r_press($copy, '', 'restore_show', (int) $g2ml456r['ids']['boss'])['status']);
        assert_same(null, g2ml_456r_stored('boss'));
    }
    finally
    {
        g2ml_swh_remove($copy['base']);
    }
});

// Test: the warning on a closed site.
test('#456 restore: a closed site is said to stop the link working until it is opened', function () use (&$g2ml456r): void
{
    g2ml_456r_accounts();
    $copy = g2ml_456r_copy();

    // Skip when a copy could not be made.
    if ($copy === null)
    {
        return;
    }

    // Close the site, then look.
    try
    {
        file_put_contents($copy['auth'] . '/.maintenance', json_encode(['until' => 0, 'reason' => 'test']));
        $in   = g2ml_456r_comeIn($copy);
        $page = g2ml_456r_press($copy, $in['session'], 'restore_show', (int) $g2ml456r['ids']['boss']);
        assert_contains('will not work until the site is open', $page['body']);
        assert_contains('Open the site to visitors now', $page['body']);
    }
    finally
    {
        g2ml_swh_remove($copy['base']);
    }
});

test('#456 restore: after a breach response with e-mail broken, the whole path ends in a working sign-in', function () use (&$g2ml456r): void
{
    g2ml_456r_accounts();
    g2ml_456r_exec('UPDATE `tblUsers` SET `forcePasswordReset` = 1'); // Every password cancelled.
    $boss = (int) $g2ml456r['ids']['boss'];
    g2ml_456r_exec('UPDATE `tblUsers` SET `emailVerified` = 0 WHERE `userUID` = ' . $boss); // And never confirmed.
    $copy = g2ml_456r_copy('web', false);

    // Skip when a copy could not be made.
    if ($copy === null)
    {
        return;
    }

    try
    {
        unset($copy['get']); // Nobody can sign in, so the wizard offers recovery by itself.
        $in = g2ml_456r_comeIn($copy);
        assert_contains('restore_show', $in['body']); // The restore form is offered to a recovery session too.
        $page  = g2ml_456r_press($copy, $in['session'], 'restore_show', $boss);
        $token = g2ml_456r_token($page['body']);
        assert_true($token !== '', 'the link is shown');

        // The command that uses the link in a new process.
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/fixtures/server_restore_worker.php')
            . ' ' . escapeshellarg($g2ml456r['database']) . ' ' . escapeshellarg($token) . ' boss-person@example.com ' . escapeshellarg('Entirely-New-Words-456!');
        $output = (string) shell_exec($command . ' 2>/dev/null');
        $lines  = explode("\n", trim($output));
        $answer = json_decode((string) end($lines), true);
        assert_true(is_array($answer), $output);
        assert_true($answer['reset'], $answer['resetError']);
        assert_true($answer['signIn'], $answer['signInError']);
        assert_same('1', g2ml_456r_value('SELECT `emailVerified` FROM `tblUsers` WHERE `userUID` = ' . $boss));
        assert_contains('server_restore', (string) g2ml_456r_value("SELECT `logData` FROM `tblActivityLog` WHERE `logAction` = 'password_reset' AND `userUID` = " . $boss));
    }
    finally
    {
        g2ml_swh_remove($copy['base']);
    }
});

/**
 * Use a restore link in a new process, after something else has happened first.
 *
 * @param  string $token  The link's token.
 * @param  string $first  '' for nothing, 'forgot' or 'breach'.
 * @return array<string, mixed>  What the worker printed.
 */
function g2ml_456r_use(string $token, string $first): array
{
    global $g2ml456r;

    // The command that uses the link.
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/fixtures/server_restore_worker.php')
        . ' ' . escapeshellarg($g2ml456r['database']) . ' ' . escapeshellarg($token) . ' boss-person@example.com ' . escapeshellarg('Entirely-New-Words-456!') . ' ' . escapeshellarg($first);
    $output = (string) shell_exec($command . ' 2>/dev/null');
    $lines  = explode("\n", trim($output));
    $answer = json_decode((string) end($lines), true);
    assert_true(is_array($answer), $output);

    return $answer;
}

// Test: a stranger cannot cancel a restore link.
test('#456 restore: "Forgot password" leaves a waiting restore link alone, with the usual answer and no e-mail', function () use (&$g2ml456r): void
{
    g2ml_456r_accounts();
    $copy = g2ml_456r_copy();

    // Skip when a copy could not be made.
    if ($copy === null)
    {
        return;
    }

    // Always clean up afterwards.
    try
    {
        $in    = g2ml_456r_comeIn($copy);
        $page  = g2ml_456r_press($copy, $in['session'], 'restore_show', (int) $g2ml456r['ids']['boss']);
        $token = g2ml_456r_token($page['body']);
        $use   = g2ml_456r_use($token, 'forgot');
        assert_true($use['forgot'], 'the visitor gets the usual answer');
        assert_same(0, $use['forgotEmails']);
        assert_true($use['reset'], $use['resetError']);
    }
    finally
    {
        g2ml_swh_remove($copy['base']);
    }
});

// Test: an expired restore link no longer holds anything back.
test('#456 restore: once a restore link has run out, "Forgot password" works again', function () use (&$g2ml456r): void
{
    g2ml_456r_accounts();
    $copy = g2ml_456r_copy();

    // Skip when a copy could not be made.
    if ($copy === null)
    {
        return;
    }

    // Always clean up afterwards.
    try
    {
        $boss  = (int) $g2ml456r['ids']['boss'];
        $in    = g2ml_456r_comeIn($copy);
        $page  = g2ml_456r_press($copy, $in['session'], 'restore_show', $boss);
        $token = g2ml_456r_token($page['body']);
        $old   = g2ml_456r_stored('boss');
        g2ml_456r_exec('UPDATE `tblUsers` SET `passwordResetExpiry` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE `userUID` = ' . $boss);
        $use = g2ml_456r_use($token, 'forgot');
        assert_same(1, $use['forgotEmails']);
        assert_false($use['reset']);
        assert_true(g2ml_456r_stored('boss') !== $old);
    }
    finally
    {
        g2ml_swh_remove($copy['base']);
    }
});

// Test: the breach response still cancels it.
test('#456 restore: the breach response cancels a waiting restore link', function () use (&$g2ml456r): void
{
    g2ml_456r_accounts();
    $copy = g2ml_456r_copy();

    // Skip when a copy could not be made.
    if ($copy === null)
    {
        return;
    }

    // Always clean up afterwards.
    try
    {
        $in   = g2ml_456r_comeIn($copy);
        $page = g2ml_456r_press($copy, $in['session'], 'restore_show', (int) $g2ml456r['ids']['boss']);
        $use  = g2ml_456r_use(g2ml_456r_token($page['body']), 'breach');
        assert_false($use['reset']);
    }
    finally
    {
        g2ml_swh_remove($copy['base']);
    }
});

// Test: the page does not wait for the notices.
test('#456 restore: the page with the link is printed before any notice e-mail is sent', function () use (&$g2ml456r): void
{
    g2ml_456r_accounts();
    $copy = g2ml_456r_copy();

    // Skip when a copy could not be made.
    if ($copy === null)
    {
        return;
    }

    try
    {
        // A script, because a semicolon in the setting itself would start a comment.
        file_put_contents($copy['base'] . '/mailer.sh', 'cat >> ' . $copy['base'] . "/mail.txt\necho SENDMAIL-RAN\n");
        $copy['ini']['sendmail_path'] = 'sh ' . $copy['base'] . '/mailer.sh'; // Its mark lands in the child's output.
        $in    = g2ml_456r_comeIn($copy);
        $page  = g2ml_456r_press($copy, $in['session'], 'restore_show', (int) $g2ml456r['ids']['boss']);
        $end   = strpos($page['body'], '</html>');
        $first = strpos($page['body'], 'SENDMAIL-RAN');
        assert_true($end !== false && $first !== false, 'the page and the notices are both there');
        assert_true($first > $end, 'the notices are sent after the page');
    }
    finally
    {
        g2ml_swh_remove($copy['base']);
    }
});

// Test: the notices say what really happened.
test('#456 restore: the notices say a link was asked for, and never that one was sent when it was not', function () use (&$g2ml456r): void
{
    g2ml_456r_accounts();
    $copy = g2ml_456r_copy('web', false);

    // Skip when a copy could not be made.
    if ($copy === null)
    {
        return;
    }

    try
    {
        // Every message is refused, but what was asked to be sent is still kept.
        file_put_contents($copy['base'] . '/mailer.sh', 'cat >> ' . $copy['base'] . "/mail.txt\nexit 1\n");
        $copy['ini']['sendmail_path'] = 'sh ' . $copy['base'] . '/mailer.sh';
        $in   = g2ml_456r_comeIn($copy);
        $page = g2ml_456r_press($copy, $in['session'], 'restore_email', (int) $g2ml456r['ids']['boss']);
        assert_same(503, $page['status']);
        $mail = quoted_printable_decode(g2ml_456r_file($copy, 'mail.txt'));
        assert_contains('asked for a password reset link', $mail);
        assert_contains('could not be e-mailed', $mail);
        assert_false(str_contains($mail, 'was e-mailed to that account'));
        assert_false(str_contains($mail, 'being restored'));
        // A link nobody received must not hold "Forgot password" back.
        assert_same(null, g2ml_456r_stored('boss'));
    }
    finally
    {
        g2ml_swh_remove($copy['base']);
    }
});

// Test: what a restore session is told it may do.
test('#456 restore: the restore screen says the closed site can be reopened from it', function (): void
{
    g2ml_456r_accounts();
    $copy = g2ml_456r_copy();

    // Skip when a copy could not be made.
    if ($copy === null)
    {
        return;
    }

    // Always clean up afterwards.
    try
    {
        $page = g2ml_456r_comeIn($copy);
        assert_contains('reopen the site if it is closed for maintenance', $page['body']);
        assert_false(str_contains($page['body'], 'can do nothing else here'));
    }
    finally
    {
        g2ml_swh_remove($copy['base']);
    }
});

// Test: remove what was made.
test('#456 restore: clean-up of the throwaway database', function () use (&$g2ml456r): void
{
    global $db;

    // Only when the database was made.
    if ($g2ml456r['link'] instanceof mysqli)
    {
        $g2ml456r['link']->close();
        $g2ml456r['link'] = null;
    }

    // Drop the throwaway database.
    mysqli_query($db, 'DROP DATABASE IF EXISTS `' . $g2ml456r['database'] . '`');
    assert_true(true);
});
