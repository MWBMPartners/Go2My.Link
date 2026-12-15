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
 * 🧪 Two-server tests — the whole old-data import through the wizard's page
 * (L7, #389 and #383)
 * ============================================================================
 *
 * A new site is installed through admin.go2my.link/setup/, then the old data
 * is brought across through the same page from the OLD server's container,
 * ONE batch or file per request, as a browser with JavaScript off would do it.
 * On the way: a wrong password, a killed request, a closed browser, a stopped
 * check, newer records, every refused kind of request, finishing, and running
 * it again later on the locked site. Every record is invented.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (W8), #389 (L7)
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/setup_wizard_harness.php'; // Runs the page in a child process.
require_once dirname(__DIR__, 2) . '/web/_functions/maintenance.php'; // Reading and setting the hold (W5).

/**
 * Whether the site is held closed: the private file's reason ('' when off) and
 * the database setting ('1', '0', or '' when there is none).
 *
 * @return array{file: string, setting: string}
 */
function g2ml_w9_hold(): array
{
    global $g2mlW9;

    // Read whether the private closing file is present, and its reason.
    $flag = g2ml_maintenanceFlagState(g2ml_maintenanceFlagPath($g2mlW9['copy']['root']), time());
    $file = '';

    // Only an "on" file counts as a reason the site is held closed.
    if ($flag['state'] === 'on')
    {
        $file = $flag['reason'];
    }

    // Read the closing setting from the new site's own settings table.
    $setting = (string) g2ml_ts_value(g2ml_ts_root('new'), 'SELECT `settingValue` FROM `' . $g2mlW9['site'] . "`.`tblSettings` WHERE `settingID` = 'maintenance.enabled' AND `settingScope` = 'System'");

    return array('file' => $file, 'setting' => $setting);
}

/**
 * The site is closed for this import.
 *
 * @param  string $when Said when it is not.
 * @return void
 */
function g2ml_w9_assert_closed(string $when): void
{
    assert_same('old-import', g2ml_w9_hold()['file'], 'open ' . $when);
}

/**
 * Both switches are off.
 *
 * @param  string $when Said when it is not.
 * @return void
 */
function g2ml_w9_assert_open(string $when): void
{
    assert_same('', g2ml_w9_hold()['file'], 'closed ' . $when);
    assert_true(g2ml_w9_hold()['setting'] !== '1', 'the setting is still on ' . $when);
}

/**
 * Send a form as the browser would, keep its cookies, then follow a redirect.
 *
 * @param  array<string, string> $form
 * @return array{posted: int, body: string}
 */
function g2ml_w9_send(array $form): array
{
    global $g2mlW9;

    // Send the form and keep the new session number the wizard hands back.
    $posted              = g2ml_swh_submit($g2mlW9['copy'], $g2mlW9['session'], $form);
    $g2mlW9['session']   = $posted['session'];
    $g2mlW9['copy']['cookie'] = array();

    // Keep the old-database key cookie only when the page sent one.
    if ($posted['oldkey'] !== '')
    {
        $g2mlW9['copy']['cookie'] = array('g2ml_old_source_key' => $posted['oldkey']);
    }

    // Take the body of the answer, and follow a redirect to the page it points at.
    $body = $posted['body'];

    // After a redirect (303) the page shown is the one to read.
    if ($posted['status'] === 303)
    {
        $page              = g2ml_swh_request($g2mlW9['copy'], 'GET', array(), $g2mlW9['session']);
        $g2mlW9['session'] = $page['session'];
        $body              = $page['body'];
    }

    return array('posted' => $posted['status'], 'body' => $body);
}

/**
 * The page as it is now.
 *
 * @return string
 */
function g2ml_w9_page(): string
{
    global $g2mlW9;

    // Ask the wizard for its page as it is now, and keep the session.
    $page              = g2ml_swh_request($g2mlW9['copy'], 'GET', array(), $g2mlW9['session']);
    $g2mlW9['session'] = $page['session'];

    return $page['body'];
}

/**
 * The saved note of the run.
 *
 * @return array<string, mixed>
 */
function g2ml_w9_state(): array
{
    global $g2mlW9;

    // The note the wizard keeps about the old-data run.
    $file = $g2mlW9['copy']['auth'] . '/.old_import_state.json';

    // With no note yet the run has not started.
    if (!is_file($file))
    {
        return array('phase' => 'none');
    }

    return (array) json_decode((string) file_get_contents($file), true);
}

/**
 * Everything an import step could change: the site's counts, the temporary
 * database (tables, rows and the copier's progress) and the private note.
 *
 * @return string
 */
function g2ml_w9_snapshot(): string
{
    global $g2mlW9;

    // The new server and the first part of the snapshot, the saved note.
    $root  = g2ml_ts_root('new');
    $parts = array((string) @file_get_contents($g2mlW9['copy']['auth'] . '/.old_import_state.json'));

    // Add the row count of each main table of the new site.
    foreach (array('tblOrganisations', 'tblUsers', 'tblCategories', 'tblShortURLs', 'tblActivityLog', 'tblSettings') as $table)
    {
        $parts[] = $table . '=' . g2ml_ts_value($root, 'SELECT COUNT(*) FROM `' . $g2mlW9['site'] . '`.`' . $table . '`');
    }

    // The move's own record of what it brought across and left behind: every row, not only how many (#389 review).
    foreach (array('tblLegacyImportMap', 'tblLegacyImportSkipped') as $table)
    {
        $found = g2ml_ts_value($root, "SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = '" . $g2mlW9['site'] . "' AND `TABLE_NAME` = '" . $table . "'");

        // Add every row of the move's own record tables when they exist, and a marker when they do not.
        if ($found === '1')
        {
            $parts[] = $table . '=' . json_encode(g2ml_ts_rows($root, 'SELECT * FROM `' . $g2mlW9['site'] . '`.`' . $table . '` ORDER BY 1, 2'));
        }
        else
        {
            $parts[] = $table . '=absent';
        }
    }

    // Add what the temporary database holds, table by table.
    foreach (g2ml_ts_rows($root, "SELECT `TABLE_NAME` AS `t` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = '" . $g2mlW9['temp'] . "' ORDER BY `TABLE_NAME`") as $row)
    {
        $parts[] = $row['t'] . '=' . g2ml_ts_value($root, 'SELECT COUNT(*) FROM `' . $g2mlW9['temp'] . '`.`' . $row['t'] . '`');

        // The copier's progress tables are recorded row by row, not only counted.
        if ($row['t'] === 'g2ml_copy_state' || $row['t'] === 'g2ml_verify_results')
        {
            $parts[] = json_encode(g2ml_ts_rows($root, 'SELECT * FROM `' . $g2mlW9['temp'] . '`.`' . $row['t'] . '` ORDER BY 1, 2, 3'));
        }
    }

    return implode('|', $parts);
}

/**
 * Sign in to the wizard from a new browser.
 *
 * @return array{posted: int, body: string}
 */
function g2ml_w9_signin(): array
{
    global $g2mlW9;

    // Start from a browser with no session and no cookies.
    $g2mlW9['session']        = '';
    $g2mlW9['copy']['cookie'] = array();

    return g2ml_w9_send(array('action' => 'sign_in', 'login' => 'Salem874', 'password' => $g2mlW9['adminPassword']));
}

/**
 * The form that tests the old database.
 *
 * @param  array<string, string> $changes
 * @return array<string, string>
 */
function g2ml_w9_testForm(array $changes = array()): array
{
    global $g2mlTs, $g2mlW9;

    // The old server's address and port, for the form.
    $server = g2ml_ts_server('old');

    return array_merge(array(
        'action'           => 'old_test',
        'old_host'         => (string) $server['host'],
        'old_port'         => (string) $server['port'],
        'old_database'     => $g2mlW9['old'],
        'old_user'         => $g2mlTs['roUser'],
        'old_password'     => $g2mlTs['roPassword'],
        'old_encryption'   => 'noverify',
        'old_ack_noverify' => '1',
        'old_private'      => '1',
        'temp_db'          => $g2mlW9['temp'],
    ), $changes);
}

/**
 * Press a button until the note says the phase has changed.
 *
 * @param  array<string, string> $form
 * @param  string                $while The phase that means "not finished".
 * @return int How many presses it took.
 */
function g2ml_w9_until(array $form, string $while): int
{
    $presses = 0;

    // Press the button again and again until the phase changes.
    do
    {
        $page    = g2ml_w9_send($form);
        $presses = $presses + 1;
        assert_same(303, $page['posted'], $page['body']);
        assert_true($presses < 100, 'It never finishes');
    }
    while (g2ml_w9_state()['phase'] === $while);

    return $presses;
}

/**
 * Put the test probes into the copy's own stage files (#389 review). The real
 * files are never changed. Each probe acts only while its flag file is in the
 * copy's _auth_keys folder, and removes the flag when it acts:
 *   - kill_004, kill_007, kill_verify, kill_finish: the host kills the request
 *     after the work, just before the note is saved (move after 004, move after
 *     a history batch, the end of the check after moving, finish);
 *   - kill_piece: the host kills the request after a piece of the check has
 *     run, before its answers are saved;
 *   - suspend_after_piece: after the first piece of a copy, move or check
 *     request, the account is suspended, as another administrator might do.
 *
 * @return void
 */
function g2ml_w9_probes(): void
{
    global $g2mlW9;

    // The stage file in the copy of the site, which gets the test probes.
    $stage = $g2mlW9['copy']['root'] . '/_functions/setup/old_stage.php';
    $real  = (string) file_get_contents($stage);
    $kill  = <<<'PROBE'
$0    // TEST PROBE (09_wizard_test.php only).
    $probeKill  = '';
    $probePhase = '';

    if (isset($state['phase']) && is_string($state['phase']))
    {
        $probePhase = $state['phase'];
    }

    if ($probePhase === 'move' && isset($state['move_index']) && $state['move_index'] === 5)
    {
        $probeKill = 'kill_004';
    }

    if ($probePhase === 'move' && isset($state['history_left']) && $state['history_left'] !== null)
    {
        $probeKill = 'kill_007';
    }

    if ($probePhase === 'verified')
    {
        $probeKill = 'kill_verify';
    }

    if ($probePhase === 'finished')
    {
        $probeKill = 'kill_finish';
    }

    if ($probeKill !== '' && is_file($context['copyRoot'] . '/_auth_keys/' . $probeKill))
    {
        unlink($context['copyRoot'] . '/_auth_keys/' . $probeKill);
        shell_exec('kill -9 ' . getmypid());
        sleep(5);
    }

PROBE;
    $more = <<<'PROBE'
$0    // TEST PROBE (09_wizard_test.php only).
    $probeFlag = dirname(__DIR__, 2) . '/_auth_keys/suspend_after_piece';

    if ($done === 1 && is_file($probeFlag))
    {
        unlink($probeFlag);
        $GLOBALS['g2mlSetupDb']->query("UPDATE `tblUsers` SET `isSuspended` = 1 WHERE `username` = 'Salem874'");
    }

PROBE;
    $patched = preg_replace('/^function g2ml_oldStageSave\(.*\n\{\n/m', $kill, $real, 1, $foundSave);
    $patched = preg_replace('/^function g2ml_oldStageMore\(.*\n\{\n/m', $more, (string) $patched, 1, $foundMore);
    assert_same(1, $foundSave, 'the note probe was put in');
    assert_same(1, $foundMore, 'the loop probe was put in');
    file_put_contents($stage, $patched);

    // The check file in the copy of the site, which gets its own probe.
    $verify = $g2mlW9['copy']['root'] . '/_functions/setup/old_verify.php';
    $piece  = <<<'PROBE'
$0    // TEST PROBE (09_wizard_test.php only).
    if ($kind === 'history_new' && is_file(dirname(__DIR__, 2) . '/_auth_keys/kill_piece'))
    {
        unlink(dirname(__DIR__, 2) . '/_auth_keys/kill_piece');
        shell_exec('kill -9 ' . getmypid());
        sleep(5);
    }

PROBE;
    $patched = preg_replace('/^function g2ml_oldVerifySavePiece\(.*\n\{\n/m', $piece, (string) file_get_contents($verify), 1, $foundPiece);
    assert_same(1, $foundPiece, 'the piece probe was put in');
    file_put_contents($verify, $patched);
}

/**
 * Raise a probe's flag and press a button until the request is killed by it.
 *
 * @param  string                $flag
 * @param  array<string, string> $form
 * @return int How many presses it took.
 */
function g2ml_w9_killpress(string $flag, array $form): int
{
    global $g2mlW9;

    // Raise the flag that makes the next request be killed.
    touch($g2mlW9['copy']['auth'] . '/' . $flag);

    // Press the button until a request is killed, at most 40 times.
    for ($press = 1; $press <= 40; $press = $press + 1)
    {
        $screen            = g2ml_swh_request($g2mlW9['copy'], 'GET', array(), $g2mlW9['session']);
        $g2mlW9['session'] = $screen['session'];
        $sent              = g2ml_swh_request($g2mlW9['copy'], 'POST', array_merge($form, array('_csrf' => g2ml_swh_csrf($screen['body']))), $screen['session']);

        // A status of 0 means the request was killed.
        if ($sent['status'] === 0)
        {
            assert_false(is_file($g2mlW9['copy']['auth'] . '/' . $flag), 'the flag was left');

            // Report how many presses it took.
            return $press;
        }

        // Keep the new session and press again.
        $g2mlW9['session'] = $sent['session'];
    }

    // The request never died, so the probe did not work.
    throw new RuntimeException('The request was never killed: ' . $flag);
}

/**
 * How many old records have two rows in the move's record (never allowed).
 *
 * @return string
 */
function g2ml_w9_dupes(): string
{
    global $g2mlW9;

    return (string) g2ml_ts_value(g2ml_ts_root('new'), 'SELECT COUNT(*) FROM (SELECT `legacyTable`, `legacyKey` FROM `' . $g2mlW9['site'] . '`.`tblLegacyImportMap` GROUP BY `legacyTable`, `legacyKey` HAVING COUNT(*) > 1) `d`');
}

/**
 * How many pieces of the check after moving are saved.
 *
 * @return int
 */
function g2ml_w9_pieces(): int
{
    global $g2mlW9;

    // Does the table of check results exist yet?
    $found = g2ml_ts_value(g2ml_ts_root('new'), "SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = '" . $g2mlW9['temp'] . "' AND `TABLE_NAME` = 'g2ml_verify_results'");

    // No results table means no pieces are saved.
    if ($found !== '1')
    {
        return 0;
    }

    return (int) g2ml_ts_value(g2ml_ts_root('new'), 'SELECT COUNT(*) FROM `' . $g2mlW9['temp'] . "`.`g2ml_verify_results` WHERE `pieceKind` <> 'plan'");
}

/**
 * Press "Check the result" until the check is finished.
 *
 * @return int How many presses it took.
 */
function g2ml_w9_verify(): int
{
    $presses = 0;

    // Press the button again and again until the check is finished.
    do
    {
        $page    = g2ml_w9_send(array('action' => 'old_verify'));
        $presses = $presses + 1;
        assert_same(303, $page['posted'], $page['body']);
        assert_true($presses < 100, 'The check never finishes');
    }
    while (g2ml_w9_state()['phase'] === 'verifying');

    return $presses;
}

/**
 * Accept both kinds of list on the finished check, from the page that shows them.
 *
 * @return array{posted: int, body: string}
 */
function g2ml_w9_accept(): array
{
    $page = g2ml_w9_page();
    assert_contains('name="action" value="old_accept_lists"', $page);

    return g2ml_w9_send(array('action' => 'old_accept_lists', 'verify_run' => (string) g2ml_w9_state()['verify_run'], 'accept_links' => '1', 'accept_history' => '1'));
}

// Skip all the tests if this machine cannot run a child process.
if (!g2ml_swh_available())
{
    echo 'SKIPPED (setup wizard old-data import): shell_exec is switched off here' . PHP_EOL;
    return;
}

// The state shared by the tests: the site copy, the session and the made-up database names.
$g2mlW9 = array(
    'copy'          => g2ml_swh_make('live'),
    'session'       => '',
    'site'          => 'g2ml_ts_w9site_' . $g2mlTs['suffix'],
    'temp'          => 'g2ml_ts_w9tmp_' . $g2mlTs['suffix'],
    'old'           => 'g2ml_ts_w9old_' . $g2mlTs['suffix'],
    'adminPassword' => 'Wizard-Import-Password-1',
);
$g2mlW9['copy']['define'] = array('G2ML_SETUP_MAX_STEPS' => 1);

// Set up the old database, with enough history for several batches.
test('L7 page set-up: the old database on the old server, with enough history for several batches', function () use (&$g2mlW9): void
{
    global $g2mlTs;

    // Put the test probes into the copy, make the three databases and load the old data.
    g2ml_w9_probes();
    g2ml_ts_create_database('new', $g2mlW9['site']);
    g2ml_ts_create_database('new', $g2mlW9['temp']);
    g2ml_ts_create_database('old', $g2mlW9['old']);
    g2ml_ts_load_fixture('old', $g2mlW9['old'], $g2mlTs['fixtureNew']);
    g2ml_ts_exec(g2ml_ts_root('old'), 'GRANT SELECT ON `' . $g2mlW9['old'] . "`.* TO '" . $g2mlTs['roUser'] . "'@'%'");

    // Enough history for several batches of 10,000 (30,000 rows added).
    $columns = array();

    // List the columns of the old history table.
    foreach (g2ml_ts_rows(g2ml_ts_root('old'), "SELECT `COLUMN_NAME` AS `c` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = '" . $g2mlW9['old'] . "' AND `TABLE_NAME` = 'tblActivityLog' AND `COLUMN_NAME` <> 'logUID'") as $column)
    {
        $columns[] = '`' . $column['c'] . '`';
    }

    // Build a query that adds many extra history rows from one existing row.
    $digits = 'SELECT 0 AS `n` UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9';
    $list   = implode(', ', $columns);
    g2ml_ts_exec(g2ml_ts_root('old'), 'INSERT INTO `' . $g2mlW9['old'] . '`.`tblActivityLog` (`logUID`, ' . $list . ') SELECT 1000000 + `a`.`n` + 10 * `b`.`n` + 100 * `c`.`n` + 1000 * `d`.`n` + 10000 * `e`.`n`, ' . $list
        . ' FROM (SELECT * FROM `' . $g2mlW9['old'] . '`.`tblActivityLog` ORDER BY `logUID` LIMIT 1) AS `h`, (' . $digits . ') `a`, (' . $digits . ') `b`, (' . $digits . ') `c`, (' . $digits . ') `d`, (SELECT 0 AS `n` UNION ALL SELECT 1 UNION ALL SELECT 2) `e`');

    // Three full batches and a few rows more: the tests below stop a request part way through the third.
    assert_true((int) g2ml_ts_value(g2ml_ts_root('old'), 'SELECT COUNT(*) FROM `' . $g2mlW9['old'] . '`.`tblActivityLog`') > 30000);
});

// Install a new site through the wizard and check the old-data stage is offered.
test('L7 page: a new site is installed through the wizard, and the old-data stage is offered above Finish', function () use (&$g2mlW9): void
{
    $server = g2ml_ts_server('new');

    // Open the wizard and give it the install code that it wrote.
    g2ml_swh_request($g2mlW9['copy']);
    $code = trim((string) file_get_contents($g2mlW9['copy']['auth'] . '/.install_token'));
    g2ml_w9_send(array('action' => 'install_code', 'code' => $code));
    $page = g2ml_w9_send(array('action' => 'setup_database', 'db_host' => (string) $server['host'], 'db_port' => (string) $server['port'], 'db_name' => $g2mlW9['site'], 'db_user' => 'root', 'db_password' => ''));
    assert_same(303, $page['posted'], $page['body']);

    // Before an administrator exists there is no old-data stage, and its buttons do nothing.
    $early = g2ml_w9_send(g2ml_w9_testForm());
    assert_same(403, $early['posted'], $early['body']);
    assert_same('none', g2ml_w9_state()['phase']);

    // W5: the build screen offers to hold the site closed, ticked.
    assert_contains('name="hold_site" value="1" checked="checked"', $page['body']);
    $tries = 0;

    // Keep building until the page asks for an administrator.
    while (!str_contains($page['body'], 'name="admin_username"'))
    {
        $page = g2ml_w9_send(array('action' => 'setup_build', 'hold_site' => '1'));
        $tries++;
        assert_same(303, $page['posted'], $page['body']);
        assert_true($tries < 400, 'The build never finishes');
    }

    // Make the administrator, then check both stages are offered.
    $page = g2ml_w9_send(array('action' => 'setup_admin', 'admin_username' => 'Salem874', 'admin_email' => 'owner@example.test', 'admin_first' => '', 'admin_last' => '', 'admin_password' => $g2mlW9['adminPassword'], 'admin_password_confirm' => $g2mlW9['adminPassword']));
    assert_same(303, $page['posted'], $page['body']);
    assert_contains('name="action" value="old_test"', $page['body']);
    assert_contains('name="action" value="setup_finish"', $page['body']);

    // W5: closed since the build, said plainly with the button; the old-data tick is on, and Finish says what it does.
    g2ml_w9_assert_closed('after the build');
    assert_contains('closed for maintenance', $page['body']);
    assert_contains('name="action" value="maintenance_off"', $page['body']);
    assert_contains('name="hold_site" value="1" checked="checked"', $page['body']);
    assert_contains('so finishing now opens them', $page['body']);

    // W5: the button opens the site, and the tick is not put back by itself.
    $page = g2ml_w9_send(array('action' => 'maintenance_off'));
    assert_same(303, $page['posted'], $page['body']);
    g2ml_w9_assert_open('after the button');
    assert_false(str_contains($page['body'], 'name="action" value="maintenance_off"'));
    assert_contains('name="hold_site" value="1">', $page['body']);
});

// Check a wrong old password is refused, never shown and never kept.
test('L7 page: a wrong old password is refused, never shown and not kept', function () use (&$g2mlW9): void
{
    $page = g2ml_w9_send(g2ml_w9_testForm(array('old_password' => 'Wrong-Old-Password-zzz')));
    assert_same(422, $page['posted'], $page['body']);
    assert_false(str_contains($page['body'], 'Wrong-Old-Password-zzz'));
    assert_same('none', g2ml_w9_state()['phase']);
    assert_true(!isset($g2mlW9['copy']['cookie']['g2ml_old_source_key']), 'no key cookie');
});

// Check the test reads the old database, changes nothing and holds the password only in encrypted form.
test('L7 page: test and check reads the old database, changes nothing, and holds the password only encrypted', function () use (&$g2mlW9): void
{
    global $g2mlTs;

    // W5: unticked on an installation means open, even if something had closed it; ticked means closed.
    assert_true(g2ml_maintenanceStart($g2mlW9['copy']['root'], null, 'old-import', 0, time()));
    $page = g2ml_w9_send(g2ml_w9_testForm());
    assert_same(303, $page['posted'], $page['body']);
    g2ml_w9_assert_open('after a test with the box unticked');
    $page = g2ml_w9_send(g2ml_w9_testForm(array('hold_site' => '1')));
    assert_same(303, $page['posted'], $page['body']);
    g2ml_w9_assert_closed('after a test with the box ticked');
    assert_same('1', g2ml_w9_hold()['setting']);
    assert_contains('This also opens the main site and dashboard to visitors again.', $page['body']);
    assert_contains('Rows to copy', $page['body']);
    assert_contains('Copy the old records', $page['body']);
    assert_false(str_contains($page['body'], $g2mlTs['roPassword']));
    assert_true(isset($g2mlW9['copy']['cookie']['g2ml_old_source_key']), 'the key cookie is set');

    // Gather everything the wizard saved to files, to prove the password is not in them.
    $everything = (string) file_get_contents($g2mlW9['copy']['auth'] . '/.old_import_state.json');

    // Add every session file to the gathered text.
    foreach (glob($g2mlW9['copy']['root'] . '/_sessions/setup/*') as $file)
    {
        $everything .= (string) file_get_contents($file);
    }

    // The password must be in none of the files, and the temporary database must still be empty.
    assert_false(str_contains($everything, $g2mlTs['roPassword']), 'the password is in a file');
    assert_same('0', g2ml_ts_value(g2ml_ts_root('new'), "SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = '" . $g2mlW9['temp'] . "'"), 'the check wrote a table');
});

// Check the copy goes one batch a request, and survives a killed request and a closed browser.
test('L7 page: the copy goes one batch a request, survives a killed request and a closed browser', function () use (&$g2mlW9): void
{
    global $g2mlTs;

    // Press the copy button until some history is copied.
    $presses = 0;

    do
    {
        $page = g2ml_w9_send(array('action' => 'old_copy'));
        $presses++;
        assert_same(303, $page['posted'], $page['body']);
        $historyTableCount = (int) g2ml_ts_value(g2ml_ts_root('new'), "SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = '" . $g2mlW9['temp'] . "' AND `TABLE_NAME` = 'tblActivityLog'"); // Whether the copied history table exists yet (1 when it does).
        $copied = 0; // No history rows are copied until the table exists.
        if ($historyTableCount === 1) // The history table has been made.
        {
            $copied = (int) g2ml_ts_value(g2ml_ts_root('new'), 'SELECT COUNT(*) FROM `' . $g2mlW9['temp'] . '`.`tblActivityLog`'); // Count the history rows copied so far.
        }
        assert_true($presses < 30, 'no history yet');
    }
    while ($copied === 0);

    // Exactly one batch of 10,000 rows must be copied per request.
    assert_same(10000, $copied, 'one batch per request');

    // The host kills the next request after rows are written, before the progress is saved.
    $file   = $g2mlW9['copy']['root'] . '/_functions/setup/old_source_copy.php';
    $real   = (string) file_get_contents($file);
    $broken = preg_replace('/^function g2ml_oldCopySaveState\(.*\n\{\n/m', "$0    shell_exec('kill -9 ' . getmypid());\n    sleep(5);\n", $real, 1, $found);
    assert_same(1, $found);
    $screen = g2ml_swh_request($g2mlW9['copy'], 'GET', array(), $g2mlW9['session']);
    file_put_contents($file, $broken);
    $dead = g2ml_swh_request($g2mlW9['copy'], 'POST', array('action' => 'old_copy', '_csrf' => g2ml_swh_csrf($screen['body'])), $screen['session']);
    file_put_contents($file, $real);
    $g2mlW9['session'] = $screen['session'];
    assert_same(0, $dead['status'], 'the request was not killed');
    assert_same('10000', g2ml_ts_value(g2ml_ts_root('new'), 'SELECT COUNT(*) FROM `' . $g2mlW9['temp'] . '`.`tblActivityLog`'), 'half a batch was kept');

    // The browser is closed: a new one signs in and has to type the old password again.
    $page = g2ml_w9_signin();
    assert_contains('name="old_password"', $page['body']);
    $page = g2ml_w9_send(array('action' => 'old_copy'));
    assert_same(422, $page['posted'], 'carried on without the password');
    $page = g2ml_w9_send(array('action' => 'old_copy', 'old_password' => $g2mlTs['roPassword']));
    assert_same(303, $page['posted'], $page['body']);
    assert_same('20000', g2ml_ts_value(g2ml_ts_root('new'), 'SELECT COUNT(*) FROM `' . $g2mlW9['temp'] . '`.`tblActivityLog`'));

    // #389 review: with several batches allowed in one request, the account is suspended after the first one.
    // The gate is asked again before the second batch, so the request stops there.
    $g2mlW9['copy']['define']['G2ML_SETUP_MAX_STEPS'] = 5;
    touch($g2mlW9['copy']['auth'] . '/suspend_after_piece');
    $page = g2ml_w9_send(array('action' => 'old_copy'));
    $g2mlW9['copy']['define']['G2ML_SETUP_MAX_STEPS'] = 1;
    g2ml_ts_exec(g2ml_ts_root('new'), 'UPDATE `' . $g2mlW9['site'] . "`.`tblUsers` SET `isSuspended` = 0 WHERE `username` = 'Salem874'");
    assert_same(403, $page['posted'], 'the copy carried on after the account was suspended');
    assert_same('30000', g2ml_ts_value(g2ml_ts_root('new'), 'SELECT COUNT(*) FROM `' . $g2mlW9['temp'] . '`.`tblActivityLog`'), 'only the batch before the suspension was copied');
    g2ml_w9_signin();
    $page = g2ml_w9_send(array('action' => 'old_copy', 'old_password' => $g2mlTs['roPassword']));
    assert_same(303, $page['posted'], $page['body']);

    // Carry on pressing until the copy is complete.
    $presses = g2ml_w9_until(array('action' => 'old_copy'), 'copy');
    assert_true($presses >= 1);
    assert_same('copied', g2ml_w9_state()['phase']);
    g2ml_w9_assert_closed('after the copy');
    assert_same(
        g2ml_ts_value(g2ml_ts_root('old'), 'SELECT COUNT(*) FROM `' . $g2mlW9['old'] . '`.`tblActivityLog`'),
        g2ml_ts_value(g2ml_ts_root('new'), 'SELECT COUNT(*) FROM `' . $g2mlW9['temp'] . '`.`tblActivityLog`')
    );
});

// Check every kind of request that may not import is refused and changes nothing.
test('L7 page: every kind of request that may not import is refused and changes nothing', function () use (&$g2mlW9): void
{
    $root   = g2ml_ts_root('new');
    $site   = '`' . $g2mlW9['site'] . '`';
    $screen = g2ml_swh_request($g2mlW9['copy'], 'GET', array(), $g2mlW9['session']);
    $g2mlW9['session'] = $screen['session'];
    $token  = g2ml_swh_csrf($screen['body']);
    $file   = $g2mlW9['copy']['root'] . '/_sessions/setup/sess_' . $g2mlW9['session'];
    $real   = (string) file_get_contents($file);
    $before = g2ml_w9_snapshot();
    $steps  = array('old_test', 'old_accept', 'old_copy', 'old_check', 'old_move', 'old_verify', 'old_accept_lists', 'old_newer', 'old_finish', 'old_discard', 'old_forget');

    // Try every import step with the given request details, and check each is refused and changes nothing.
    $try = function (string $who, array $server = array(), ?string $session = null) use (&$g2mlW9, $steps, $token, $before, $file): void
    {
        foreach ($steps as $action)
        {
            $copy = $g2mlW9['copy'];
            $used = $g2mlW9['session'];

            // Use the given session when one was given.
            if ($session !== null)
            {
                $used = $session;
            }

            // Send the step as that kind of request.
            $sent = g2ml_swh_request($copy, 'POST', g2ml_w9_testForm(array('action' => $action, '_csrf' => $token, 'sure' => '1', 'links_owner' => 'Salem874')), $used, $server);
            assert_true(in_array($sent['status'], array(400, 403), true), $who . ': ' . $action . ' answered ' . $sent['status']);
            assert_same($before, g2ml_w9_snapshot(), $who . ': ' . $action . ' changed something');
        }
    };

    // Try three kinds of request that must all be refused.
    $try('no session', array(), '');
    $try('plain HTTP', array('HTTPS' => ''));
    $try('a test copy address', array('HTTP_HOST' => 'admin.alpha.go2my.link'));

    // #389 review: the stage's own HTTPS check, on its own. The page is made to tell the stage the request is
    // not secure while everything else about it is; the stage must refuse by itself.
    $index = $g2mlW9['copy']['page'];
    $page  = (string) file_get_contents($index);
    $plain = str_replace("\$g2mlSetupInstall['https']        = \$g2mlSetupHttps;", "\$g2mlSetupInstall['https']        = false;", $page);
    assert_true($plain !== $page, 'the page was not changed for the HTTPS test');
    file_put_contents($index, $plain);

    // The stage's own secure-connection check must refuse by itself.
    try
    {
        $try('the stage told the request is not secure');
    }
    finally
    {
        file_put_contents($index, $page);
    }

    // A password typed 16 minutes ago, and one typed more than 8 hours ago but recently renewed.
    foreach (array('stale' => array(time() - 961, time() - 961), 'past the cap' => array(time(), time() - 8 * 3600 - 60)) as $who => $times)
    {
        $aged = preg_replace('/(old_reauth_at";i:)\d+/', '${1}' . $times[0], $real);
        $aged = preg_replace('/(old_typed_at";i:)\d+/', '${1}' . $times[1], (string) $aged);
        $aged = preg_replace('/(password_typed_at";i:)\d+/', '${1}' . $times[1], (string) $aged);
        assert_true($aged !== $real, 'the session was not aged');
        file_put_contents($file, $aged);
        $try($who);
        file_put_contents($file, $real);
    }

    // The account stops being a usable global administrator: the wizard signs the person out.
    foreach (array('suspended' => '`isSuspended` = 1', 'switched off' => '`isActive` = 0', 'two-step on' => '`twoFactorEnabled` = 1', 'password change due' => '`forcePasswordReset` = 1', 'ordinary' => "`role` = 'User'") as $who => $change)
    {
        g2ml_ts_exec($root, 'UPDATE ' . $site . '.`tblUsers` SET ' . $change . " WHERE `username` = 'Salem874'");
        $before = g2ml_w9_snapshot();

        // Try every step as the changed account.
        foreach ($steps as $action)
        {
            file_put_contents($file, $real);
            $sent = g2ml_swh_request($g2mlW9['copy'], 'POST', g2ml_w9_testForm(array('action' => $action, '_csrf' => $token, 'sure' => '1')), $g2mlW9['session']);
            assert_true($sent['status'] !== 303, $who . ': ' . $action . ' succeeded');
            assert_same($before, g2ml_w9_snapshot(), $who . ': ' . $action . ' changed something');
        }

        // Put the account back as a normal administrator.
        g2ml_ts_exec($root, 'UPDATE ' . $site . ".`tblUsers` SET `isSuspended` = 0, `isActive` = 1, `twoFactorEnabled` = 0, `forcePasswordReset` = 0, `role` = 'GlobalAdmin' WHERE `username` = 'Salem874'");
    }

    // Put the saved session back as it was.
    file_put_contents($file, $real);

    // A stale password is cured by typing it again (and a wrong one is not).
    $aged = preg_replace('/((old_reauth_at|old_typed_at|password_typed_at)";i:)\d+/', '${1}1000', $real);
    file_put_contents($file, (string) $aged);
    $page = g2ml_w9_page();
    assert_contains('name="action" value="old_reauth"', $page);
    assert_false(str_contains($page, 'name="action" value="old_check"'), 'an import screen without a fresh password');
    $sent = g2ml_w9_send(array('action' => 'old_reauth', 'admin_password' => 'not-it-at-all-123'));
    assert_same(401, $sent['posted']);
    $sent = g2ml_w9_send(array('action' => 'old_reauth', 'admin_password' => $g2mlW9['adminPassword']));
    assert_same(303, $sent['posted'], $sent['body']);
    assert_contains('name="action" value="old_check"', $sent['body']);
});

// Check the check stops, newer records fix it, and the move then runs and passes.
test('L7 page: the check stops, newer records fix it, then the move runs a file or batch a request and passes', function () use (&$g2mlW9): void
{
    global $g2mlTs;

    // Remember how many links there are before anything is checked.
    $root   = g2ml_ts_root('new');
    $site   = '`' . $g2mlW9['site'] . '`';
    $before = g2ml_ts_value($root, 'SELECT COUNT(*) FROM ' . $site . '.`tblShortURLs`');

    // A check that finds a problem must stop and change nothing.
    $page = g2ml_w9_send(array('action' => 'old_check', 'accept_request_data' => '1'));
    assert_same(200, $page['posted'], $page['body']);
    assert_contains('The step stopped', $page['body']);
    assert_same('copied', g2ml_w9_state()['phase']);
    $early = g2ml_w9_send(array('action' => 'old_move', 'links_owner' => 'Salem874'));
    assert_same(409, $early['posted'], 'moved without a passed check');

    // Fix the old data and ask for the newer records.
    g2ml_ts_exec(g2ml_ts_root('old'), 'UPDATE `' . $g2mlW9['old'] . "`.`tblCustomerOrg` SET `custOrgHandle` = 'fx-fixed-w9' WHERE `custOrgHandle` IS NULL");
    $page = g2ml_w9_send(array('action' => 'old_newer', 'old_password' => $g2mlTs['roPassword']));
    assert_same(303, $page['posted'], $page['body']);

    // If the newer records need copying, copy them.
    if (g2ml_w9_state()['phase'] === 'copy')
    {
        g2ml_w9_until(array('action' => 'old_copy'), 'copy');
    }

    // The check must now pass and still change nothing.
    $page = g2ml_w9_send(array('action' => 'old_check'));
    assert_same(200, $page['posted'], $page['body']);
    assert_same('checked', g2ml_w9_state()['phase'], $page['body']);
    assert_contains('Move the records', $page['body']);
    g2ml_w9_assert_closed('after the check before moving');
    assert_same($before, g2ml_ts_value($root, 'SELECT COUNT(*) FROM ' . $site . '.`tblShortURLs`'), 'a check wrote');

    // A missing or unknown owner for the links must be refused.
    foreach (array('', 'nobody-here') as $owner)
    {
        $page = g2ml_w9_send(array('action' => 'old_move', 'links_owner' => $owner));
        assert_same(422, $page['posted'], 'moved with no owner');
    }

    // Start the move with a real owner, one file per request.
    $page = g2ml_w9_send(array('action' => 'old_move', 'links_owner' => 'Salem874'));
    assert_same(303, $page['posted'], $page['body']);
    assert_same(1, g2ml_w9_state()['move_index'], 'one file per request');

    // #389 review: another request holds the import lock (a double click): refused, nothing changes.
    $server = g2ml_ts_server('new');
    $holder = g2ml_test_connect(false, (string) $server['host'], (int) $server['port'], '', 'root', (string) $server['password']);
    assert_true($holder instanceof mysqli, 'a second connection opens');
    $lock   = mysqli_query($holder, "SELECT GET_LOCK('g2ml_oi_" . substr(sha1($g2mlW9['site']), 0, 40) . "', 0)");
    assert_same('1', (string) $lock->fetch_row()[0]);
    $before = g2ml_w9_snapshot();
    $page   = g2ml_w9_send(array('action' => 'old_move'));
    assert_same(409, $page['posted'], 'ran while another step held the lock');
    assert_same($before, g2ml_w9_snapshot(), 'a refused press changed something');
    mysqli_close($holder);

    // #389 review: the host kills the request after 004 has committed, before the note is saved. Running it again adds nothing.
    while (g2ml_w9_state()['move_index'] < 4)
    {
        $page = g2ml_w9_send(array('action' => 'old_move'));
        assert_same(303, $page['posted'], $page['body']);
    }

    // Kill a request after the move's step 4 committed, and run it again.
    g2ml_w9_killpress('kill_004', array('action' => 'old_move'));
    assert_same(4, g2ml_w9_state()['move_index'], 'the note was saved although the request was killed');
    $links = g2ml_ts_value($root, 'SELECT COUNT(*) FROM ' . $site . '.`tblShortURLs`');
    $page  = g2ml_w9_send(array('action' => 'old_move'));
    assert_same(303, $page['posted'], $page['body']);
    assert_same(5, g2ml_w9_state()['move_index']);
    assert_same($links, g2ml_ts_value($root, 'SELECT COUNT(*) FROM ' . $site . '.`tblShortURLs`'), '004 run again added links');
    assert_same('0', g2ml_w9_dupes(), 'an old record has two rows in the move\'s record');

    // #389 review: the host kills a request after a history batch has committed, before the note is saved.
    g2ml_w9_killpress('kill_007', array('action' => 'old_move'));
    $moved = (int) g2ml_ts_value($root, 'SELECT COUNT(*) FROM ' . $site . ".`tblActivityLog` WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') IS NOT NULL");
    assert_true($moved > 0, 'the killed batch was not kept');

    // #389 review: several steps allowed in one request, the account suspended after the first: the gate stops the second.
    $index = g2ml_w9_state()['move_index'];
    $g2mlW9['copy']['define']['G2ML_SETUP_MAX_STEPS'] = 5;
    touch($g2mlW9['copy']['auth'] . '/suspend_after_piece');
    $page = g2ml_w9_send(array('action' => 'old_move'));
    $g2mlW9['copy']['define']['G2ML_SETUP_MAX_STEPS'] = 1;
    g2ml_ts_exec($root, 'UPDATE ' . $site . ".`tblUsers` SET `isSuspended` = 0 WHERE `username` = 'Salem874'");
    assert_same(403, $page['posted'], 'the move carried on after the account was suspended');
    assert_same(
        $moved + 10000,
        (int) g2ml_ts_value($root, 'SELECT COUNT(*) FROM ' . $site . ".`tblActivityLog` WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') IS NOT NULL"),
        'only the batch before the suspension was moved'
    );
    assert_same($index, g2ml_w9_state()['move_index']);
    g2ml_w9_signin();

    // Carry on until the whole history is moved.
    $presses = g2ml_w9_until(array('action' => 'old_move'), 'move');
    assert_true($presses >= 1, 'the history took several requests: ' . $presses);
    assert_same('moved', g2ml_w9_state()['phase']);
    assert_same('0', g2ml_w9_dupes(), 'an old record has two rows in the move\'s record');

    // D-140: an organisation's link goes to its administrator.
    $ownerOf = 'SELECT `u`.`username` FROM ' . $site . '.`tblShortURLs` `s` INNER JOIN ' . $site . '.`tblUsers` `u` ON `u`.`userUID` = `s`.`createdByUserUID` WHERE `s`.`shortCode` = ';
    assert_same('fx_acme_admin', (string) g2ml_ts_value($root, $ownerOf . "'fxdemo1'"));
    g2ml_w9_assert_closed('after the move, before the check of the result');

    // Finishing before the result is checked must be refused.
    $page = g2ml_w9_send(array('action' => 'old_finish'));
    assert_same(409, $page['posted'], 'finished before the check of the result');

    // #389: the check after moving runs one piece a request here, and keeps every piece as it goes.
    $page = g2ml_w9_send(array('action' => 'old_verify'));
    assert_same(303, $page['posted'], $page['body']);
    assert_same('verifying', g2ml_w9_state()['phase'], $page['body']);
    assert_contains('Continue checking', $page['body']);
    $runID = (string) g2ml_w9_state()['verify_run'];

    // The host kills a request after a piece of the history has been checked, before its answers are saved.
    g2ml_w9_killpress('kill_piece', array('action' => 'old_verify'));
    assert_same('verifying', g2ml_w9_state()['phase']);
    assert_same($runID, g2ml_w9_state()['verify_run'], 'a killed piece started the run again');

    // #389 review: several pieces allowed in one request, the account suspended after the first: the gate stops the second.
    $pieces = g2ml_w9_pieces();
    $g2mlW9['copy']['define']['G2ML_SETUP_MAX_STEPS'] = 5;
    touch($g2mlW9['copy']['auth'] . '/suspend_after_piece');
    $page = g2ml_w9_send(array('action' => 'old_verify'));
    $g2mlW9['copy']['define']['G2ML_SETUP_MAX_STEPS'] = 1;
    g2ml_ts_exec($root, 'UPDATE ' . $site . ".`tblUsers` SET `isSuspended` = 0 WHERE `username` = 'Salem874'");
    assert_same(403, $page['posted'], 'the check carried on after the account was suspended');
    assert_same($pieces + 1, g2ml_w9_pieces(), 'only the piece before the suspension was checked');
    g2ml_w9_signin();

    // The host kills the request that finished the check, before the note is saved: the next press only saves the result.
    g2ml_w9_killpress('kill_verify', array('action' => 'old_verify'));
    assert_same('verifying', g2ml_w9_state()['phase'], 'the note was saved although the request was killed');
    $pieces = g2ml_w9_pieces();
    $page   = g2ml_w9_send(array('action' => 'old_verify'));
    assert_same(303, $page['posted'], $page['body']);
    assert_same('verified', g2ml_w9_state()['phase']);
    assert_same($pieces, g2ml_w9_pieces(), 'pieces were checked again');
    assert_same($runID, g2ml_w9_state()['verify_run']);
    assert_contains('Result of the check', $page['body']);
    assert_contains('5. Overall', $page['body']);
    assert_contains('Ten moved links', $page['body']);
    assert_contains('Copy taken at', $page['body']);
    assert_contains('password is no longer held', $page['body'], 'the sign-in after the suspension forgot the old password, and the page says so');

    // W5: a check that still needs a decision keeps the site closed.
    assert_same('NEEDS YOUR DECISION', g2ml_w9_state()['verdict']);
    g2ml_w9_assert_closed('after a check that needs a decision');

    // The lists stay on the page, read from the temporary database, every time it is opened.
    $again = g2ml_w9_page();
    assert_contains('5. Overall', $again);
    assert_contains('Old links left behind', $again);
    assert_contains('value="' . $runID . '"', $again);

    // Accepting is refused for another run's lists, and for lists this person's page has not shown.
    $wrong = g2ml_w9_send(array('action' => 'old_accept_lists', 'verify_run' => str_repeat('0', 32), 'accept_links' => '1', 'accept_history' => '1'));
    assert_same(409, $wrong['posted'], 'accepted the lists of another run');
    $file   = $g2mlW9['copy']['root'] . '/_sessions/setup/sess_' . $g2mlW9['session'];
    $real   = (string) file_get_contents($file);
    $token  = g2ml_swh_csrf($again);
    $unseen = str_replace('old_lists_shown";s:32:"' . $runID . '"', 'old_lists_shown";s:32:"' . str_repeat('f', 32) . '"', $real);
    assert_true($unseen !== $real, 'the session does not say the lists were shown');
    file_put_contents($file, $unseen);
    $before = g2ml_w9_snapshot();
    $blind  = g2ml_swh_request($g2mlW9['copy'], 'POST', array('action' => 'old_accept_lists', '_csrf' => $token, 'verify_run' => $runID, 'accept_links' => '1', 'accept_history' => '1'), $g2mlW9['session']);
    assert_same(409, $blind['status'], 'accepted lists that were not shown');
    assert_same($before, g2ml_w9_snapshot(), 'a refused acceptance changed something');
    $nothing = g2ml_w9_send(array('action' => 'old_accept_lists', 'verify_run' => $runID));
    assert_same(422, $nothing['posted'], 'accepted with nothing ticked');

    // Accept the lists, which must be allowed and must pass the check.
    $page = g2ml_w9_accept();
    assert_same(303, $page['posted'], $page['body']);
    assert_true(in_array(g2ml_w9_state()['verdict'], array('PASS', 'PASS (accepted)'), true), $page['body']);
    assert_same($pieces, g2ml_w9_pieces(), 'accepting checked the pieces again');
    g2ml_w9_assert_open('after the check passed');
    assert_false(str_contains($page['body'], 'This also opens the main site'));
    assert_same(
        g2ml_ts_value(g2ml_ts_root('old'), 'SELECT COUNT(*) FROM `' . $g2mlW9['old'] . '`.`tblActivityLog`'),
        g2ml_ts_value($root, "SELECT COUNT(*) FROM " . $site . ".`tblActivityLog` WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') IS NOT NULL")
    );
});

// Check newer records after a move, then that finishing empties the temporary database.
test('L7 page: newer records after a move, then finish empties the temporary database and forgets the details', function () use (&$g2mlW9): void
{
    global $g2mlTs;

    // The new server and the old history table's name.
    $root = g2ml_ts_root('new');
    $old  = '`' . $g2mlW9['old'] . '`.`tblActivityLog`';

    // Add one newer history row to the old server.
    g2ml_ts_exec(g2ml_ts_root('old'), 'CREATE TEMPORARY TABLE `' . $g2mlW9['old'] . '`.`g2ml_one` LIKE ' . $old);
    g2ml_ts_exec(g2ml_ts_root('old'), 'INSERT INTO `' . $g2mlW9['old'] . '`.`g2ml_one` SELECT * FROM ' . $old . ' ORDER BY `logUID` DESC LIMIT 1');
    g2ml_ts_exec(g2ml_ts_root('old'), 'UPDATE `' . $g2mlW9['old'] . '`.`g2ml_one` SET `logUID` = `logUID` + 1');
    g2ml_ts_exec(g2ml_ts_root('old'), 'INSERT INTO ' . $old . ' SELECT * FROM `' . $g2mlW9['old'] . '`.`g2ml_one`');

    $page = g2ml_w9_send(array('action' => 'old_newer', 'old_password' => $g2mlTs['roPassword'])); // The earlier sign-in (after the suspension) forgot it.
    assert_same(303, $page['posted'], $page['body']);

    // Copy the newer records when the page asks for it.
    if (g2ml_w9_state()['phase'] === 'copy')
    {
        g2ml_w9_until(array('action' => 'old_copy'), 'copy');
    }

    // The earlier result must be cleared, then the newer records are checked and moved.
    assert_same('', g2ml_w9_state()['verdict'], 'the earlier result still counts');
    g2ml_w9_send(array('action' => 'old_check'));
    g2ml_w9_send(array('action' => 'old_move', 'links_owner' => 'Salem874'));

    // Move the newer records, when a move is needed.
    if (g2ml_w9_state()['phase'] === 'move')
    {
        g2ml_w9_until(array('action' => 'old_move'), 'move');
    }

    // Run the check after moving, until it is finished.
    $page = g2ml_w9_send(array('action' => 'old_verify'));
    assert_same('verifying', g2ml_w9_state()['phase'], $page['body']);
    g2ml_w9_verify();
    assert_same('verified', g2ml_w9_state()['phase']);
    assert_contains('history rows newer than the copy', g2ml_w9_page(), 'the password typed for newer records is held, so the old server was asked');
    $page = g2ml_w9_accept();
    assert_true(in_array(g2ml_w9_state()['verdict'], array('PASS', 'PASS (accepted)'), true), $page['body']);
    assert_same(
        g2ml_ts_value(g2ml_ts_root('old'), 'SELECT COUNT(*) FROM ' . $old),
        g2ml_ts_value($root, 'SELECT COUNT(*) FROM `' . $g2mlW9['site'] . "`.`tblActivityLog` WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') IS NOT NULL")
    );

    // #389 review: the host kills finishing after the temporary database is emptied, before the note is saved.
    // The page still offers Finish (saying the lists are gone), and pressing it again finishes.
    g2ml_w9_killpress('kill_finish', array('action' => 'old_finish'));
    assert_same('verified', g2ml_w9_state()['phase'], 'the note was saved although the request was killed');
    assert_same('0', g2ml_ts_value($root, "SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = '" . $g2mlW9['temp'] . "'"));
    $screen = g2ml_w9_page();
    assert_contains('no longer in the temporary database', $screen);
    assert_contains('name="action" value="old_finish"', $screen);
    assert_false(str_contains($screen, 'name="action" value="old_accept_lists"'), 'lists that are gone can be accepted');

    assert_true(g2ml_maintenanceStart($g2mlW9['copy']['root'], null, 'old-import', 0, time())); // W5: held again, to see Finish open it.
    $page = g2ml_w9_send(array('action' => 'old_finish'));
    assert_same(303, $page['posted'], $page['body']);
    assert_same('finished', g2ml_w9_state()['phase']);
    g2ml_w9_assert_open('after Finish');
    assert_true(!isset(g2ml_w9_state()['settings']), 'the details are still there');
    assert_same('0', g2ml_ts_value($root, "SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = '" . $g2mlW9['temp'] . "'"));
    assert_true(!isset($g2mlW9['copy']['cookie']['g2ml_old_source_key']), 'the key cookie is still set');
});

test('L7 page: after the installation is finished and locked, a signed-in global administrator can run it later', function () use (&$g2mlW9): void
{
    // W5: finishing while the old-data stage was never started skips it, and opens the site.
    $note = $g2mlW9['copy']['auth'] . '/.old_import_state.json';
    assert_true(rename($note, $note . '.aside'));
    assert_true(g2ml_maintenanceStart($g2mlW9['copy']['root'], null, 'old-import', 0, time()));
    $page = g2ml_w9_send(array('action' => 'setup_finish'));
    assert_same(303, $page['posted'], $page['body']);
    g2ml_w9_assert_open('after finishing with no old data started');
    assert_contains('are now open to visitors', $page['body']);

    // W5: finishing with the stage started and not passed leaves it closed, and says so with the button.
    assert_true(unlink($g2mlW9['copy']['auth'] . '/.installed'));
    assert_true(rename($note . '.aside', $note));
    assert_true(g2ml_maintenanceStart($g2mlW9['copy']['root'], null, 'old-import', 0, time()));
    $page = g2ml_w9_send(array('action' => 'setup_finish'));
    assert_same(303, $page['posted'], $page['body']);
    assert_true(is_file($g2mlW9['copy']['auth'] . '/.installed'));
    g2ml_w9_assert_closed('after finishing part way through the old data');
    assert_contains('still closed to visitors', $page['body']);
    assert_contains('name="action" value="maintenance_off"', $page['body']);
    $page = g2ml_w9_send(array('action' => 'maintenance_off'));
    assert_same(303, $page['posted'], $page['body']);
    g2ml_w9_assert_open('after the button on the locked site');

    // W5: a locked, working site is never offered the hold, and asking for it anyway does nothing.
    $page = g2ml_w9_signin();
    assert_contains('name="action" value="old_test"', $page['body']);
    assert_false(str_contains($page['body'], 'name="action" value="setup_finish"'));
    assert_false(str_contains($page['body'], 'name="hold_site"'), 'the hold is offered on a locked site');
    $page = g2ml_w9_send(g2ml_w9_testForm(array('hold_site' => '1')));
    assert_same(303, $page['posted'], $page['body']);
    g2ml_w9_assert_open('after a forged tick on a locked site');
    assert_contains('Copy the old records', $page['body']);
    assert_false(str_contains($page['body'], 'name="fresh_copy"'), 'an empty temporary database was called an earlier copy');

    // #389 review: a copy left in the temporary database is never used again without being asked.
    $history = '`' . $g2mlW9['temp'] . '`.`tblActivityLog`';
    $presses = 0;

    // Press the copy button until some history has been copied.
    do
    {
        $page    = g2ml_w9_send(array('action' => 'old_copy'));
        $presses = $presses + 1;
        assert_same(303, $page['posted'], $page['body']);
        assert_true($presses < 30, 'no history copied');
    }
    while (g2ml_ts_value(g2ml_ts_root('new'), "SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = '" . $g2mlW9['temp'] . "' AND `TABLE_NAME` = 'tblActivityLog'") !== '1'
        || g2ml_ts_value(g2ml_ts_root('new'), 'SELECT COUNT(*) FROM ' . $history) === '0');

    assert_same('10000', g2ml_ts_value(g2ml_ts_root('new'), 'SELECT COUNT(*) FROM ' . $history));
    unlink($g2mlW9['copy']['auth'] . '/.old_import_state.json'); // The note is lost; the copy stays.
    $page = g2ml_w9_send(g2ml_w9_testForm());
    assert_same(303, $page['posted'], $page['body']);
    assert_contains('still holds a copy from an earlier run', $page['body']);
    assert_contains('name="fresh_copy"', $page['body']);
    $before = g2ml_w9_snapshot();
    $page   = g2ml_w9_send(array('action' => 'old_copy'));
    assert_same(409, $page['posted'], 'an earlier copy was used again');
    assert_same($before, g2ml_w9_snapshot(), 'a refused copy changed something');
    g2ml_ts_exec(g2ml_ts_root('new'), 'UPDATE ' . $history . ' SET `logAction` = \'stale\' LIMIT 5'); // Marks rows of the earlier copy.
    $page = g2ml_w9_send(array('action' => 'old_copy', 'fresh_copy' => '1'));
    assert_same(303, $page['posted'], $page['body']);
    assert_same('copy', g2ml_w9_state()['phase']);
    assert_true((int) g2ml_ts_value(g2ml_ts_root('new'), 'SELECT COUNT(*) FROM ' . $history) < 10000, 'the copy did not start again from nothing');
    assert_same('0', g2ml_ts_value(g2ml_ts_root('new'), 'SELECT COUNT(*) FROM ' . $history . " WHERE `logAction` = 'stale'"), 'rows of the earlier copy were kept');

    // W5: with the site still held from the installation, Discard says it will open it, and does.
    assert_true(g2ml_maintenanceStart($g2mlW9['copy']['root'], null, 'old-import', 0, time()));
    assert_contains('This also opens the main site and dashboard to visitors again.', g2ml_w9_page());
    $page = g2ml_w9_send(array('action' => 'old_discard', 'sure' => '1'));
    assert_same(303, $page['posted'], $page['body']);
    assert_same('none', g2ml_w9_state()['phase']);
    g2ml_w9_assert_open('after Discard');
});

// When the tests end, delete the copy of the site.
register_shutdown_function(function () use (&$g2mlW9): void
{
    g2ml_swh_remove($g2mlW9['copy']['base']);
});
