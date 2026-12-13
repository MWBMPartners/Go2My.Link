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
 * Integration test — a whole first installation through the wizard's page
 * (#383 W7b)
 * ============================================================================
 *
 * The page (admin.go2my.link/setup/) is run in a child PHP process once per
 * request, as a browser with JavaScript off would use it, against an empty
 * database made for this file: the install code, the database details, the
 * build ONE STEP PER REQUEST, the first administrator, and the last step.
 * Halfway through, the browser's session is thrown away, and a new one must be
 * able to take over. At the end the two components' credentials files are
 * loaded and used.
 *
 * The test database user needs permission to create and drop databases.
 * Every value is invented. Helper names start g2ml_wi_.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (W7b)
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

// $db and the connection settings ($socket, $host, $port, $user, $password)
// come from tests/run_integration.php.
if (!isset($db) || !($db instanceof mysqli)) // No test database.
{
    return; // Nothing to do.
}

require_once dirname(__DIR__, 2) . '/web/_functions/setup/install_screens.php'; // The code under test.
require_once dirname(__DIR__) . '/setup_wizard_harness.php'; // Runs the page.
require_once dirname(__DIR__) . '/install_support.php'; // Runs an SQL file.

/**
 * One value from a database on the test server.
 *
 * @param  mysqli $db
 * @param  string $sql
 * @return string
 */
function g2ml_wi_value(mysqli $db, string $sql): string // Reads one value.
{
    $result = mysqli_query($db, $sql); // Run it.

    if (!($result instanceof mysqli_result)) // It failed.
    {
        throw new G2mlAssertionError('Query failed: ' . mysqli_error($db) . ' in ' . $sql); // Say why.
    }

    $row = mysqli_fetch_row($result); // The first row.
    mysqli_free_result($result); // Freed.

    if (!is_array($row)) // No row.
    {
        return ''; // Empty.
    }

    return (string) $row[0]; // The value.
}

if (!g2ml_swh_available()) // The page cannot be run.
{
    echo "SKIPPED (setup wizard install): shell_exec is switched off here\n"; // Said.
    return; // Skipped.
}

$g2mlWiName = 'g2ml_wi_' . bin2hex(random_bytes(5)); // A name for this run.

// A database with the "wrong" text rule, as a hosting panel would leave it.
if (mysqli_query($db, 'CREATE DATABASE `' . $g2mlWiName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci') !== true) // Made with the wrong text rule.
{
    test('setup install: the test database user can create a scratch database', function () use ($db): void // Report it.
    {
        assert_true(false, 'CREATE DATABASE failed: ' . mysqli_error($db)); // Failed.
    });

    return; // Stop.
}

$g2mlWiCopy           = g2ml_swh_make('live'); // A live copy.
$g2mlWiCopy['define'] = array('G2ML_SETUP_MAX_STEPS' => 1); // One step per request.
$g2mlWiHost           = $host; // The server name typed.

if ($socket !== false && $socket !== '') // A socket is used.
{
    // The form takes a server name only; "localhost" uses PHP's default socket.
    $g2mlWiHost         = 'localhost'; // The form takes a name.
    $g2mlWiCopy['ini']  = array('mysqli.default_socket' => $socket); // PHP is told the socket.
}

$g2mlWi = array( // What the tests share.
    'name'    => $g2mlWiName, // The database.
    'copy'    => $g2mlWiCopy, // The copy.
    'session' => '', // The browser's session.
    'form'    => array( // The database form.
        'action'      => 'setup_database', // Which form.
        'db_host'     => $g2mlWiHost, // Server.
        'db_port'     => (string) $port, // Port.
        'db_name'     => $g2mlWiName, // Name.
        'db_user'     => (string) $user, // User.
        'db_password' => (string) $password, // Password.
    ),
    'admin'   => array( // The administrator form.
        'action'                 => 'setup_admin', // Which form.
        'admin_username'         => 'Salem874', // User name.
        'admin_email'            => 'Owner@Example.test', // Mixed capitals on purpose.
        'admin_first'            => 'First', // First name.
        'admin_last'             => 'Owner', // Last name.
        'admin_password'         => 'Install-Test-Password-1', // Invented.
        'admin_password_confirm' => 'Install-Test-Password-1', // Typed twice.
    ),
);

register_shutdown_function(function () use ($g2mlWiName, $socket, $host, $port, $user, $password): void // Tidy up at the end.
{
    $driver = new mysqli_driver(); // Error settings.
    $mode   = $driver->report_mode; // As they were.
    mysqli_report(MYSQLI_REPORT_OFF); // No exceptions here.
    $link = g2ml_test_connect($socket, $host, $port, $g2mlWiName, $user, $password); // Connect.

    if ($link instanceof mysqli) // Connected.
    {
        mysqli_query($link, 'DROP DATABASE IF EXISTS `' . $g2mlWiName . '`'); // Removed.
        mysqli_close($link); // Closed.
    }

    mysqli_report($mode); // Restored.
});

/**
 * Send a form as the browser would, then follow a redirect.
 *
 * @param  array<string, string> $form
 * @return array{status: int, posted: int, body: string}
 */
function g2ml_wi_send(array $form): array // Sends a form.
{
    global $g2mlWi; // Shared values.

    $posted             = g2ml_swh_submit($g2mlWi['copy'], $g2mlWi['session'], $form); // Posted.
    $g2mlWi['session']  = $posted['session']; // Session kept.
    $status             = $posted['status']; // Status.
    $body               = $posted['body']; // Body.

    if ($status === 303) // A redirect.
    {
        $page              = g2ml_swh_request($g2mlWi['copy'], 'GET', array(), $g2mlWi['session']); // Followed.
        $g2mlWi['session'] = $page['session']; // Session kept.
        $body              = $page['body']; // The new body.
    }

    return array('status' => (int) $status, 'posted' => (int) $posted['status'], 'body' => $body); // Both statuses.
}

/**
 * The install code, typed on a new browser.
 *
 * @return array{status: int, posted: int, body: string}
 */
function g2ml_wi_enter(): array // Enters the install code.
{
    global $g2mlWi; // Shared values.

    $g2mlWi['session'] = ''; // A new browser.
    g2ml_swh_request($g2mlWi['copy']); // The first visit writes the code file.
    $code = trim((string) file_get_contents($g2mlWi['copy']['auth'] . '/.install_token')); // Read as the owner would.

    return g2ml_wi_send(array('action' => 'install_code', 'code' => $code)); // Sent.
}

test('setup install: the install code opens the requirements and database screen', function (): void // The first screen.
{
    $page = g2ml_wi_enter(); // Enter.

    assert_same(303, $page['posted']); // Redirected.
    assert_contains('name="db_password"', $page['body']); // The database form.
    assert_false(str_contains($page['body'], 'name="admin_username"')); // Not the last form.
});

test('setup install: a step out of turn, and wrong database details, save nothing', function (): void // Refusals.
{
    global $g2mlWi; // Shared values.

    foreach (array('setup_build', 'setup_admin', 'setup_finish') as $action) // Later steps.
    {
        $page = g2ml_wi_send(array_merge($g2mlWi['admin'], array('action' => $action))); // Sent early.
        assert_same(409, $page['posted'], $action); // Refused.
    }

    $wrong = $g2mlWi['form']; // A wrong password.
    $wrong['db_password'] = 'not-the-password-zzz'; // Changed.
    $page = g2ml_wi_send($wrong); // Sent.
    assert_same(422, $page['posted']); // Refused.
    assert_false(str_contains($page['body'], 'not-the-password-zzz'), 'A password is never shown again'); // Not shown.
    assert_false(file_exists($g2mlWi['copy']['auth'] . '/auth_creds.php')); // Nothing saved.
    assert_false(file_exists($g2mlWi['copy']['auth'] . '/.installed')); // Not locked.
});

test('setup install: a database holding other tables is refused', function () use ($socket, $host, $port, $user, $password): void // Someone else's tables.
{
    global $g2mlWi; // Shared values.

    $link = g2ml_test_connect($socket, $host, $port, $g2mlWi['name'], $user, $password); // Connect.
    mysqli_query($link, 'CREATE TABLE `somebodyElse` (`id` INT)'); // A foreign table.
    $page = g2ml_wi_send($g2mlWi['form']); // Sent.
    mysqli_query($link, 'DROP TABLE `somebodyElse`'); // Removed.
    mysqli_close($link); // Closed.

    assert_same(422, $page['posted']); // Refused.
    assert_contains('holds tables that are not this site', $page['body']); // Why.
    assert_false(file_exists($g2mlWi['copy']['auth'] . '/auth_creds.php')); // Nothing saved.
});

test('setup install: tables imported by hand, with no record of an installation, are refused', function () use ($socket, $host, $port, $user, $password): void // A hand import.
{
    global $g2mlWi; // Shared values.

    $link = g2ml_test_connect($socket, $host, $port, $g2mlWi['name'], $user, $password); // Connect.
    mysqli_query($link, 'CREATE TABLE `tblSettings` (`id` INT)'); // A site table.
    g2ml_test_runSqlFile($link, dirname(__DIR__, 2) . '/web/_sql/schema/060_upgrade_ledger.sql'); // Empty record tables.
    $page = g2ml_wi_send($g2mlWi['form']); // Sent.

    foreach (array('tblSettings', 'tblUpgradeLedger', 'tblUpgradeRuns') as $table) // Each table made.
    {
        mysqli_query($link, 'DROP TABLE IF EXISTS `' . $table . '`'); // Removed.
    }

    mysqli_close($link); // Closed.

    assert_same(422, $page['posted']); // Refused.
    assert_contains('no record of an installation', $page['body']); // Why.
});

test('setup install: right details are saved, private, and the text rule is corrected', function () use ($db): void // The right details.
{
    global $g2mlWi; // Shared values.

    $page = g2ml_wi_send($g2mlWi['form']); // Sent.

    assert_same(303, $page['posted'], $page['body']); // Accepted.
    assert_contains('Build the database', $page['body']); // The next screen.
    assert_same(0600, fileperms($g2mlWi['copy']['auth'] . '/auth_creds.php') & 0777); // Private.
    assert_same('utf8mb4_unicode_ci', g2ml_wi_value($db, "SELECT `DEFAULT_COLLATION_NAME` FROM `information_schema`.`SCHEMATA` WHERE `SCHEMA_NAME` = '" . $g2mlWi['name'] . "'")); // Corrected.
});

test('setup install: the database is built one step per request, surviving a lost session', function () use ($db): void // The build.
{
    global $g2mlWi; // Shared values.

    $creds = (string) file_get_contents($g2mlWi['copy']['auth'] . '/auth_creds.php'); // The file as saved.

    for ($i = 0; $i < 3; $i++) // Three presses.
    {
        $page = g2ml_wi_send(array('action' => 'setup_build')); // One press.
        assert_same(303, $page['posted'], $page['body']); // Accepted.
    }

    assert_contains('3 of ', $page['body']); // Three done.
    assert_contains('Continue', $page['body']); // More to do.

    // The browser is closed part way: the run still holds its lock.
    g2ml_wi_enter(); // A new browser.
    $page = g2ml_wi_send(array('action' => 'setup_build')); // Presses the button.
    assert_same(409, $page['posted'], 'A run that was working a moment ago is not taken over'); // Refused.

    // Ten quiet minutes later it can be, with a tick.
    mysqli_query($db, 'UPDATE `' . $g2mlWi['name'] . '`.`tblUpgradeRuns` SET `heartbeatAt` = `heartbeatAt` - INTERVAL 1 HOUR WHERE `lockSlot` = 1'); // Time passes.
    $page = g2ml_swh_request($g2mlWi['copy'], 'GET', array(), $g2mlWi['session']); // The screen.
    assert_contains('name="take_over"', $page['body']); // Takeover offered.
    $page = g2ml_wi_send(array('action' => 'setup_build', 'take_over' => '1')); // Taken.
    assert_same(303, $page['posted'], $page['body']); // Accepted.

    $requests = 4; // Presses that did a step.

    while (!str_contains($page['body'], 'name="admin_username"')) // Until built.
    {
        $page = g2ml_wi_send(array('action' => 'setup_build')); // Again.
        $requests++; // Counted.
        assert_same(303, $page['posted'], $page['body']); // Accepted.
        assert_true($requests < 400, 'The build never finishes'); // Not for ever.
    }

    $steps = g2ml_stepsForMode(g2ml_stepsLoad()['manifest'], 'fresh', g2ml_stepsSqlRoot())['steps']; // What a new install runs.
    assert_same(count($steps), $requests, 'One step per request'); // As many presses.
    assert_same('0', g2ml_wi_value($db, 'SELECT COUNT(*) FROM `' . $g2mlWi['name'] . "`.`tblUpgradeLedger` WHERE `stepStatus` NOT IN ('done', 'baseline')")); // All recorded.
    assert_same('2', g2ml_wi_value($db, "SELECT COUNT(*) FROM `information_schema`.`ROUTINES` WHERE `ROUTINE_SCHEMA` = '" . $g2mlWi['name'] . "'")); // Both procedures.
    assert_same($creds, (string) file_get_contents($g2mlWi['copy']['auth'] . '/auth_creds.php'), 'The credentials file is not rewritten'); // Unchanged.
});

test('setup install: the first administrator is made and signed in, but the site is not locked yet', function () use ($db): void // The administrator.
{
    global $g2mlWi; // Shared values.

    $bad = $g2mlWi['admin']; // A copy of the form.
    $bad['admin_password_confirm'] = 'something-else-entirely'; // Passwords differ.
    $page = g2ml_wi_send($bad); // Sent.
    assert_same(422, $page['posted']); // Refused.

    // A folder in the way: no account is made without the files.
    file_put_contents($g2mlWi['copy']['root'] . '/Lnks.page/.auth', 'in the way'); // A file where a folder goes.
    $page = g2ml_wi_send($g2mlWi['admin']); // Sent.
    assert_true($page['posted'] !== 303, 'It must not succeed'); // Refused.
    assert_same('0', g2ml_wi_value($db, 'SELECT COUNT(*) FROM `' . $g2mlWi['name'] . '`.`tblUsers`')); // No account.
    unlink($g2mlWi['copy']['root'] . '/Lnks.page/.auth'); // Removed.

    $page = g2ml_wi_send($g2mlWi['admin']); // Sent again.
    assert_same(303, $page['posted'], $page['body']); // Accepted.
    assert_contains('name="action" value="setup_finish"', $page['body']); // The last step offered.
    assert_false(file_exists($g2mlWi['copy']['auth'] . '/.installed')); // Not locked.

    assert_same('1', g2ml_wi_value($db, 'SELECT COUNT(*) FROM `' . $g2mlWi['name'] . "`.`tblUsers` AS `u` INNER JOIN `" . $g2mlWi['name'] . "`.`tblUserAccountTypes` AS `a` ON `a`.`userUID` = `u`.`userUID` WHERE `u`.`username` = 'Salem874' AND `u`.`email` = 'owner@example.test' AND `u`.`role` = 'GlobalAdmin' AND `a`.`accountTypeID` = 'global-admin'")); // Account and type.
});

test('setup install: a person who comes back before finishing signs in and finishes', function () use ($db, $socket): void // Coming back.
{
    global $g2mlWi; // Shared values.

    $g2mlWi['session'] = ''; // A new browser.
    $page = g2ml_swh_request($g2mlWi['copy']); // The first screen.
    assert_contains('name="action" value="sign_in"', $page['body'], 'The install code no longer opens anything'); // Sign-in only.

    $page = g2ml_wi_send(array('action' => 'sign_in', 'login' => 'Salem874', 'password' => 'Install-Test-Password-1')); // Sign in.
    assert_contains('name="action" value="setup_finish"', $page['body']); // The last step.

    $page = g2ml_wi_send(array('action' => 'setup_finish')); // Finish.
    assert_same(303, $page['posted'], $page['body']); // Accepted.
    assert_contains('Installation complete', $page['body']); // Said.
    assert_true(file_exists($g2mlWi['copy']['auth'] . '/.installed')); // Locked.
    assert_false(file_exists($g2mlWi['copy']['auth'] . '/.install_token')); // Code removed.
    assert_same("live\n", (string) file_get_contents($g2mlWi['copy']['root'] . '/.g2ml-channel')); // Marked live.

    foreach (G2ML_INSTALL_COMPONENTS as $component) // Each component.
    {
        $include = $g2mlWi['copy']['root'] . '/' . $component . '/.auth/auth_creds.php'; // Its include.
        $code    = 'require ' . var_export($include, true) . ';' // Load it.
            . '$c = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);' // Connect with it.
            . 'echo $c->query("SELECT COUNT(*) FROM `tblUsers`")->fetch_row()[0], "|", strlen(ENCRYPTION_SALT), "|", strlen(ENCRYPTION_KEY_SECONDARY);'; // Use it.
        $setting = ''; // No extra setting.

        if ($socket !== false && $socket !== '') // A socket.
        {
            $setting = ' -d ' . escapeshellarg('mysqli.default_socket=' . $socket); // Told to the child.
        }

        assert_same('1|64|64', shell_exec(escapeshellarg(PHP_BINARY) . $setting . ' -r ' . escapeshellarg($code) . ' 2>&1'), $component); // It works.
    }

    $page = g2ml_wi_send(array('action' => 'setup_finish')); // Again.
    assert_same(409, $page['posted'], 'Finishing is offered once'); // Refused.
});

test('setup install: afterwards the install steps cannot be sent, and a lost lock file does not reopen them', function () use ($db): void // Afterwards.
{
    global $g2mlWi; // Shared values.

    $page = g2ml_wi_send(array_merge($g2mlWi['admin'], array('admin_username' => 'another', 'admin_email' => 'another@example.test'))); // Another administrator.
    assert_same(409, $page['posted']); // Refused.

    unlink($g2mlWi['copy']['auth'] . '/.installed'); // The lock is lost.
    $g2mlWi['session'] = ''; // A new browser.
    $page = g2ml_swh_request($g2mlWi['copy']); // The first screen.
    assert_false(str_contains($page['body'], 'value="install_code"'), 'A database with a global administrator is never installed again'); // No install offered.
    assert_same('1', g2ml_wi_value($db, 'SELECT COUNT(*) FROM `' . $g2mlWi['name'] . '`.`tblUsers`')); // Still one account.

    g2ml_swh_remove($g2mlWi['copy']['base']); // Remove the copy.
});
