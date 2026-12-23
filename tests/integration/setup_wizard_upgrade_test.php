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
 * Integration test — upgrades and recovery through the wizard's page
 * (#383 W7c)
 * ============================================================================
 *
 * A site is installed into a database made for this file, then three upgrade
 * steps made up for the test are added to a temporary copy's list of steps
 * (one changes data, one only adds, one removes data). The page is run once per
 * request, as a browser with JavaScript off would use it: closing the site,
 * the backup in pieces, the download, the steps one per request, what happens
 * to other holds on the site (#409), a test copy, and a recovery code.
 *
 * The test database user needs permission to create and drop databases.
 * Every value is invented. Helper names start g2ml_wu_.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (W7c)
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

// $db and the connection settings come from tests/run_integration.php.
if (!isset($db) || !($db instanceof mysqli)) // No test database.
{
    return; // Nothing to do.
}

require_once dirname(__DIR__, 2) . '/web/_functions/setup/upgrade_screens.php'; // The code under test.
require_once dirname(__DIR__) . '/setup_wizard_harness.php'; // Runs the page.

if (!g2ml_swh_available()) // The page cannot be run.
{
    echo "SKIPPED (setup wizard upgrade): shell_exec is switched off here\n"; // Said.
    return; // Skipped.
}

$g2mlWuName = 'g2ml_wu_' . bin2hex(random_bytes(5)); // A name for this run.

if (mysqli_query($db, 'CREATE DATABASE `' . $g2mlWuName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci') !== true) // A scratch database.
{
    test('setup upgrade: the test database user can create a scratch database', function () use ($db): void // Report it.
    {
        assert_true(false, 'CREATE DATABASE failed: ' . mysqli_error($db)); // Failed.
    });

    return; // Stop.
}

/**
 * A copy of the site as uploaded, naming the scratch database.
 *
 * @param  string               $folder 'web' (marked live) or 'alpha' (a test copy).
 * @param  array<string, mixed> $typed  The database details.
 * @param  string               $socket The socket ('' for none).
 * @return array<string, mixed>
 */
function g2ml_wu_copy(string $folder, array $typed, string $socket): array
{
    $copy = g2ml_swh_make($folder); // The files.

    if ($folder === 'web') // The live copy says so, as the upload does.
    {
        file_put_contents($copy['root'] . '/.g2ml-channel', "live\n"); // The marker.
    }

    if ($socket !== '') // A socket is used.
    {
        $copy['ini'] = array('mysqli.default_socket' => $socket); // PHP is told the socket.
    }

    $file = $copy['auth'] . '/auth_creds.php'; // The credentials file.
    g2ml_installCredsSave($file, g2ml_wizardCredentials($file), $typed, false, time()); // Written as the installer does.

    return $copy; // The copy.
}

/**
 * Add the three made-up upgrade steps to a copy's list.
 *
 * @param  string $root The copy's folder.
 * @return void
 */
function g2ml_wu_addSteps(string $root): void
{
    $sql = $root . '/_sql'; // The SQL folder.

    file_put_contents($sql . '/migrations/900_wu_changes.sql', "UPDATE `tblWuThings` SET `note` = 'changed' WHERE `thingID` = 1;\n"); // Changes a row.
    file_put_contents($sql . '/migrations/901_wu_adds.sql', "CREATE TABLE IF NOT EXISTS `tblWuAdded` (`addedID` INT NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;\n"); // Adds.
    file_put_contents($sql . '/migrations/902_wu_removes.sql', "DELETE FROM `tblWuThings` WHERE `thingID` = 2;\n"); // Removes a row.

    $manifest = json_decode((string) file_get_contents($sql . '/steps.json'), true); // The list.
    $steps    = array( // File => kind of change, shared, allowed word.
        'migrations/900_wu_changes.sql' => array('changes', false, array('update'), array('tblWuThings')),
        'migrations/901_wu_adds.sql'    => array('untouched', true, array(), array('tblWuAdded')),
        'migrations/902_wu_removes.sql' => array('removes', false, array('delete'), array('tblWuThings')),
    );

    $added = array(); // The entries.

    foreach ($steps as $file => $about) // Each one.
    {
        $allowsBecause = ''; // Only needed with an allowed word.

        if (count($about[2]) > 0) // One is.
        {
            $allowsBecause = $about[2][0] . ': made up for the test.'; // Why.
        }

        $added[] = array(
            'file'                    => $file,
            'kind'                    => 'migration',
            'when'                    => 'upgrade',
            'rerunnable'              => true,
            'rerunnableBecause'       => 'Made up for the test; running it twice changes nothing more.',
            'sharedSafe'              => $about[1],
            'automaticallyApplicable' => false,
            'phase'                   => 'any',
            'rerunAfterCode'          => false,
            'needsMaintenance'        => false,
            'existingData'            => $about[0],
            'allows'                  => $about[2],
            'allowsBecause'           => $allowsBecause,
            'probe'                   => array(array('check' => 'rowValue', 'table' => 'tblWuThings', 'where' => array('thingID' => 1, 'note' => 'never-this'))),
            'probeBecause'            => '',
            'touches'                 => $about[3],
            'after'                   => array(),
            'note'                    => 'Made up for the test.',
        ); // The entry.
    }

    $before = 0; // Where the data move starts: it must stay last.

    while ($before < count($manifest['steps']) && $manifest['steps'][$before]['kind'] !== 'data-move') // Not there yet.
    {
        $before++; // Next.
    }

    array_splice($manifest['steps'], $before, 0, $added); // Put in front of it.
    file_put_contents($sql . '/steps.json', json_encode($manifest)); // Saved.
}

$g2mlWuHost   = $host; // The server name.
$g2mlWuSocket = ''; // No socket.

if ($socket !== false && $socket !== '') // A socket is used.
{
    $g2mlWuHost   = 'localhost'; // PHP's default socket.
    $g2mlWuSocket = (string) $socket; // Kept.
}

$g2mlWuTyped = array('host' => $g2mlWuHost, 'port' => (int) $port, 'name' => $g2mlWuName, 'user' => (string) $user, 'password' => (string) $password); // The details.
$g2mlWuLink  = g2ml_test_connect($socket, $host, $port, $g2mlWuName, $user, $password); // Our own connection.
mysqli_set_charset($g2mlWuLink, 'utf8mb4'); // As the site uses.

// The installed site: built by the plan engine, one administrator.
$g2mlWuGuard = 0; // Never for ever.

do
{
    $g2mlWuRun = g2ml_planRun($g2mlWuLink, dirname(__DIR__, 2) . '/web', 'fresh', array('budgetSeconds' => 60)); // Build it.
    $g2mlWuGuard++; // One more.
}
while ($g2mlWuRun['status'] === 'paused' && $g2mlWuGuard < 100); // Until built.

g2ml_installCreateAdmin($g2mlWuLink, array('username' => 'Salem874', 'email' => 'owner@example.test', 'firstName' => 'First', 'lastName' => 'Owner', 'password' => 'Upgrade-Test-Password-1', 'confirm' => 'Upgrade-Test-Password-1')); // The account.
mysqli_query($g2mlWuLink, 'CREATE TABLE `tblWuThings` (`thingID` INT NOT NULL PRIMARY KEY, `note` VARCHAR(50) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'); // Invented data.
mysqli_query($g2mlWuLink, "INSERT INTO `tblWuThings` (`thingID`, `note`) VALUES (1, 'first'), (2, 'second')"); // Two rows.

$g2mlWu = array( // What the tests share.
    'copy'    => g2ml_wu_copy('web', $g2mlWuTyped, $g2mlWuSocket), // The live copy.
    'test'    => g2ml_wu_copy('alpha', $g2mlWuTyped, $g2mlWuSocket), // A test copy of the same database.
    'link'    => $g2mlWuLink, // The database.
    'session' => '', // The browser's session.
);
g2ml_installWriteLock($g2mlWu['copy']['root'], time()); // Installed.
g2ml_wu_addSteps($g2mlWu['copy']['root']); // New files arrive.
g2ml_wu_addSteps($g2mlWu['test']['root']); // On the test copy too.
$g2mlWu['copy']['define'] = array('G2ML_SETUP_MAX_STEPS' => 1, 'G2ML_UPGRADE_MAX_BACKUP_UNITS' => 1); // One piece per request.

register_shutdown_function(function () use ($db, $g2mlWuName): void // Tidy up at the end.
{
    mysqli_query($db, 'DROP DATABASE IF EXISTS `' . $g2mlWuName . '`'); // Removed.
});

/**
 * Send a form as the browser would, then follow a redirect.
 *
 * @param  array<string, string> $form
 * @param  string                $which  'copy' or 'test'.
 * @return array{posted: int, body: string, raw: string}
 */
function g2ml_wu_send(array $form, string $which = 'copy'): array
{
    global $g2mlWu; // Shared values.

    $posted            = g2ml_swh_submit($g2mlWu[$which], $g2mlWu['session'], $form); // Posted.
    $g2mlWu['session'] = $posted['session']; // Session kept.
    $body              = $posted['body']; // Body.

    if ($posted['status'] === 303) // A redirect.
    {
        $page              = g2ml_swh_request($g2mlWu[$which], 'GET', array(), $g2mlWu['session']); // Followed.
        $g2mlWu['session'] = $page['session']; // Session kept.
        $body              = $page['body']; // The new page.
    }

    return array('posted' => (int) $posted['status'], 'body' => $body, 'raw' => $posted['body']); // All.
}

/**
 * Sign in on a new browser.
 *
 * @param  string $which 'copy' or 'test'.
 * @return array{posted: int, body: string, raw: string}
 */
function g2ml_wu_signIn(string $which = 'copy'): array
{
    global $g2mlWu; // Shared values.

    $g2mlWu['session'] = ''; // A new browser.

    return g2ml_wu_send(array('action' => 'sign_in', 'login' => 'Salem874', 'password' => 'Upgrade-Test-Password-1'), $which); // Signed in.
}

/**
 * One value from the scratch database.
 *
 * @param  string $sql
 * @return string
 */
function g2ml_wu_value(string $sql): string
{
    global $g2mlWu; // Shared values.

    $row = mysqli_fetch_row(mysqli_query($g2mlWu['link'], $sql)); // The first row.

    if (!is_array($row)) // None.
    {
        return ''; // Empty.
    }

    return (string) $row[0]; // The value.
}

/**
 * Which hold is on the live copy ('' for none).
 *
 * @return string
 */
function g2ml_wu_hold(): string
{
    global $g2mlWu; // Shared values.

    $flag = g2ml_maintenanceFlagState(g2ml_maintenanceFlagPath($g2mlWu['copy']['root']), time()); // The file.

    if ($flag['state'] !== 'on') // Open.
    {
        return ''; // None.
    }

    return $flag['reason']; // Why.
}

/**
 * The closing the run form on a page was made for ('' when it names none).
 *
 * @param  string $body The page.
 * @return string
 */
function g2ml_wu_closing(string $body): string
{
    $found = array(); // The match.

    if (preg_match('/name="closing" value="(\d+)"/', $body, $found) === 1) // The hidden field.
    {
        return $found[1]; // Its value.
    }

    return ''; // None.
}

/**
 * How many made-up steps the record shows as done.
 *
 * @return string
 */
function g2ml_wu_done(): string
{
    return g2ml_wu_value("SELECT COUNT(*) FROM `tblUpgradeLedger` WHERE `stepID` LIKE '%wu\\_%' AND `stepStatus` = 'done'"); // Counted.
}

test('setup upgrade: a signed-in administrator sees what waits, and nothing has run', function (): void // Looking.
{
    $page = g2ml_wu_signIn(); // In.

    assert_same(303, $page['posted']); // Signed in.
    assert_contains('Upgrade the database', $page['body']); // The screen.
    assert_contains('migrations/900_wu_changes.sql', $page['body']); // Listed.
    assert_contains('value="upgrade_close"', $page['body']); // The first button.
    assert_contains('<progress', $page['body']); // Progress.
    assert_false(str_contains($page['body'], 'value="upgrade_run"')); // Not before the data is saved.
    assert_same('0', g2ml_wu_done()); // Nothing ran.
    assert_same('', g2ml_wu_hold()); // Looking closes nothing.
});

test('setup upgrade: a run sent early closes the site and changes no data', function (): void // Out of turn.
{
    $page = g2ml_wu_send(array('action' => 'upgrade_run', 'removals' => '1')); // Too early.

    assert_same(409, $page['posted']); // Refused.
    assert_same('upgrade', g2ml_wu_hold()); // Closed.

    $page = g2ml_wu_send(array('action' => 'upgrade_run', 'removals' => '1')); // Still no backup.

    assert_same(409, $page['posted']); // Refused.
    assert_same('first', g2ml_wu_value('SELECT `note` FROM `tblWuThings` WHERE `thingID` = 1')); // Untouched.
    assert_same('0', g2ml_wu_done()); // Nothing ran.
});

test('setup upgrade: requests that are not from a signed-in wizard page change nothing', function (): void // Access.
{
    global $g2mlWu; // Shared values.

    $form = array('action' => 'upgrade_close', 'backup' => 'targeted'); // A change.
    $page = g2ml_swh_request($g2mlWu['copy'], 'POST', $form + array('_csrf' => str_repeat('0', 64)), $g2mlWu['session']); // Wrong code.
    assert_same(400, $page['status']); // Refused.

    $good = g2ml_swh_csrf(g2ml_swh_request($g2mlWu['copy'], 'GET', array(), $g2mlWu['session'])['body']); // The right code.
    $page = g2ml_swh_request($g2mlWu['copy'], 'POST', $form + array('_csrf' => $good), $g2mlWu['session'], array('HTTP_ORIGIN' => 'https://elsewhere.example')); // Another site.
    assert_same(400, $page['status']); // Refused.

    $page = g2ml_swh_request($g2mlWu['copy'], 'POST', $form + array('_csrf' => $good), $g2mlWu['session'], array('HTTPS' => 'off')); // Not secure.
    assert_same(403, $page['status']); // Refused.

    $page = g2ml_swh_submit($g2mlWu['copy'], '', $form); // Nobody signed in.
    assert_same(400, $page['status']); // Refused.

    assert_false(is_dir($g2mlWu['copy']['root'] . '/_backups/upgrade')); // No backup was made.
});

test('setup upgrade: the backup is made in pieces and can be downloaded', function (): void // The backup.
{
    $page  = g2ml_wu_send(array('action' => 'upgrade_close', 'backup' => 'targeted')); // Started.
    $turns = 0; // Requests made.

    assert_same(303, $page['posted']); // Worked.

    while (str_contains($page['body'], 'value="upgrade_backup"') && $turns < 60) // Part way.
    {
        $page = g2ml_wu_send(array('action' => 'upgrade_backup')); // Carried on.
        $turns++; // One more.
    }

    assert_true($turns > 0, 'the backup took only one request'); // In pieces.
    assert_contains('backup made since the site was closed is complete', $page['body']); // Ready.
    assert_contains('value="upgrade_run"', $page['body']); // The run button.
    assert_contains('name="removals"', $page['body']); // The extra tick.

    preg_match('/name="run" value="([^"]+)"><input type="hidden" name="file" value="([^"]+)"/', $page['body'], $found); // The first file.
    assert_same(3, count($found)); // There is a button.
    $file = g2ml_wu_send(array('action' => 'upgrade_download', 'run' => $found[1], 'file' => $found[2])); // Asked for.
    assert_same(200, $file['posted']); // Sent.
    assert_contains("\x1f\x8b\x08", $file['raw']); // A gzip file (the server's log line shares the child's output here).

    $bad = g2ml_wu_send(array('action' => 'upgrade_download', 'run' => $found[1], 'file' => '../../_auth_keys/auth_creds.php')); // Not a backup file.
    assert_same(403, $bad['posted']); // Refused.
});

test('setup upgrade: once the site has been opened again the earlier backup no longer counts', function (): void // Stale.
{
    $page = g2ml_wu_send(array('action' => 'maintenance_off')); // Opened by hand.

    assert_same('', g2ml_wu_hold()); // Open.
    assert_false(str_contains($page['body'], 'value="upgrade_run"')); // Not ready any more.

    sleep(1); // A later second, so the old backup is clearly older than the new closing.
    g2ml_wu_send(array('action' => 'upgrade_run', 'removals' => '1')); // Closes again.
    $page = g2ml_wu_send(array('action' => 'upgrade_run', 'removals' => '1')); // The old backup is not used.

    assert_same(409, $page['posted']); // Refused.
    assert_same('0', g2ml_wu_done()); // Nothing ran.
});

test('setup upgrade: ticks from before this closing never run a step, on a double click or a resend', function (): void // Old ticks.
{
    g2ml_wu_send(array('action' => 'maintenance_off')); // Start from an open site.
    sleep(1); // A new second.
    $page = g2ml_wu_send(array('action' => 'upgrade_close', 'backup' => 'none')); // An export by hand.
    $form = array('action' => 'upgrade_run', 'closing' => g2ml_wu_closing($page['body']), 'exported' => '1', 'removals' => '1'); // The form as shown, ticked.
    g2ml_wu_send(array('action' => 'maintenance_off')); // The site is opened before it is sent.
    sleep(1); // A later second than that closing.

    assert_same(409, g2ml_wu_send($form)['posted']); // The first press closes the site.
    assert_same('upgrade', g2ml_wu_hold()); // Closed.
    assert_same(409, g2ml_wu_send($form)['posted'], 'double click'); // The second press of a double click.
    sleep(1); // Later.
    assert_same(409, g2ml_wu_send($form)['posted'], 'resend'); // The browser sends it again.
    assert_same('0', g2ml_wu_done()); // Nothing ran.
    assert_same('first', g2ml_wu_value('SELECT `note` FROM `tblWuThings` WHERE `thingID` = 1')); // Untouched.

    unset($form['closing']); // A form that names no closing.
    assert_same(409, g2ml_wu_send($form)['posted'], 'no closing named'); // Not accepted either.
    assert_same('0', g2ml_wu_done()); // Nothing ran.
});

test('setup upgrade: the steps run one per request, and the site opens again', function (): void // The run.
{
    $page = g2ml_wu_send(array('action' => 'upgrade_close', 'backup' => 'none')); // Exporting by hand.

    assert_contains('name="exported"', $page['body']); // The tick.

    $closing = g2ml_wu_closing($page['body']); // Which closing the form is for.
    $page    = g2ml_wu_send(array('action' => 'upgrade_run', 'closing' => $closing, 'exported' => '1')); // The removal is not agreed.
    assert_same(409, $page['posted']); // Refused.
    assert_same('0', g2ml_wu_done()); // Nothing ran.

    $page = g2ml_wu_send(array('action' => 'upgrade_run', 'closing' => $closing, 'exported' => '1', 'removals' => '1')); // One step.
    assert_same(303, $page['posted']); // Worked.
    assert_same('1', g2ml_wu_done()); // One only.
    assert_same('upgrade', g2ml_wu_hold()); // Still closed.
    assert_contains('Continue the upgrade', $page['body']); // Carry on.

    $turns = 0; // Requests made.

    while (str_contains($page['body'], 'value="upgrade_run"') && $turns < 10) // More to do.
    {
        $page = g2ml_wu_send(array('action' => 'upgrade_run')); // The ticks are remembered.
        $turns++; // One more.
    }

    assert_same('3', g2ml_wu_done()); // All three.
    assert_same('changed', g2ml_wu_value('SELECT `note` FROM `tblWuThings` WHERE `thingID` = 1')); // Changed.
    assert_same('1', g2ml_wu_value('SELECT COUNT(*) FROM `tblWuThings`')); // Removed.
    assert_same('', g2ml_wu_hold()); // Open.
    assert_contains('The database is up to date', $page['body']); // Said.
});

test('setup upgrade: an upgrade never shortens or lifts another hold (#409)', function (): void // Other holds.
{
    global $g2mlWu; // Shared values.

    $root = $g2mlWu['copy']['root']; // The copy.
    $now  = time(); // Now.

    g2ml_maintenanceStart($root, $g2mlWu['link'], 'old-import', 0, $now); // The old-data hold: no end time.
    $started = g2ml_maintenanceUpgradeStart($root, $g2mlWu['link'], $now); // An upgrade.
    assert_same(array(true, false, 0), array($started['ok'], $started['ours'], $started['until'])); // Closed already, not ours.
    assert_true(g2ml_maintenanceUpgradeEnd($root, $g2mlWu['link'], $now)); // Ends nothing.
    assert_same('old-import', g2ml_wu_hold()); // Still there.
    g2ml_maintenanceEnd($root, $g2mlWu['link']); // Cleared.

    g2ml_maintenanceSaveSettings($g2mlWu['link'], '1', 0); // Switched on by hand.
    $started = g2ml_maintenanceUpgradeStart($root, $g2mlWu['link'], $now); // An upgrade.
    assert_false($started['ours']); // Not ours.
    g2ml_maintenanceUpgradeEnd($root, $g2mlWu['link'], $now); // Ends nothing.
    assert_true(g2ml_maintenanceStoredOn($g2mlWu['link'], $now)); // Still on.
    g2ml_maintenanceEnd($root, $g2mlWu['link']); // Cleared.

    $started = g2ml_maintenanceUpgradeStart($root, $g2mlWu['link'], $now); // On an open site.
    assert_true($started['ours']); // Ours.
    assert_false(g2ml_maintenanceEndImportHold($root, $g2mlWu['link'])); // The old-data stage cannot lift it.
    assert_same('upgrade', g2ml_wu_hold()); // Still there.
    g2ml_maintenanceUpgradeEnd($root, $g2mlWu['link'], $now); // Ours to end.
    assert_same('', g2ml_wu_hold()); // Open.
});

test('setup upgrade: a test copy runs only what adds, and never closes the site or makes a backup', function (): void // A test copy.
{
    global $g2mlWu; // Shared values.

    mysqli_query($g2mlWu['link'], "DELETE FROM `tblUpgradeLedger` WHERE `stepID` LIKE '%wu\\_%'"); // As if not run.
    mysqli_query($g2mlWu['link'], "UPDATE `tblWuThings` SET `note` = 'first' WHERE `thingID` = 1"); // As before.

    $page = g2ml_wu_signIn('test'); // In, on the test copy.
    assert_contains('This is a test copy', $page['body']); // Said.
    assert_false(str_contains($page['body'], 'value="upgrade_close"')); // No closing.

    foreach (array('upgrade_close', 'upgrade_backup', 'upgrade_download', 'upgrade_reauth') as $action) // Live only.
    {
        assert_same(403, g2ml_wu_send(array('action' => $action, 'backup' => 'full'), 'test')['posted'], $action); // Refused.
    }

    g2ml_wu_send(array('action' => 'upgrade_run'), 'test'); // The adding step.
    assert_same('1', g2ml_wu_done()); // Only that one.
    assert_same('first', g2ml_wu_value('SELECT `note` FROM `tblWuThings` WHERE `thingID` = 1')); // Untouched.
    assert_same('', g2ml_wu_hold()); // Nothing closed.
    assert_false(is_dir($g2mlWu['test']['root'] . '/_backups/upgrade')); // No backup.
});

test('setup upgrade: on a test copy a hand-made answer cannot record a step only the live site may run', function (): void // A forged answer.
{
    global $g2mlWu; // Shared values.

    $root     = $g2mlWu['test']['root']; // The test copy.
    $manifest = json_decode((string) file_get_contents($root . '/_sql/steps.json'), true); // Its list.

    foreach ($manifest['steps'] as $position => $step) // Find the step that changes data.
    {
        if ($step['file'] === 'migrations/900_wu_changes.sql') // It.
        {
            $manifest['steps'][$position]['rerunnable']        = false; // Not safe to run twice,
            $manifest['steps'][$position]['rerunnableBecause'] = ''; // so no reason is given,
            $manifest['steps'][$position]['probe']             = array( // and its check finds only part of it: a person must answer.
                array('check' => 'rowValue', 'table' => 'tblWuThings', 'where' => array('thingID' => 1, 'note' => 'first')),
                array('check' => 'rowValue', 'table' => 'tblWuThings', 'where' => array('thingID' => 1, 'note' => 'never-this')),
            );
        }
    }

    file_put_contents($root . '/_sql/steps.json', json_encode($manifest)); // Saved.

    $stepID = ''; // The step's name in the record.

    foreach (g2ml_planBuild($g2mlWu['link'], $root, 'test-copy', array('copyChannel' => 'alpha'))['items'] as $item) // Each step.
    {
        if ($item['file'] === 'migrations/900_wu_changes.sql') // It.
        {
            $stepID = $item['stepID']; // Its name.
        }
    }

    assert_true($stepID !== '', 'the made-up step is not in the plan'); // Found.

    g2ml_wu_signIn('test'); // In.

    foreach (array('done', 'run-again') as $answer) // Either answer.
    {
        g2ml_wu_send(array('action' => 'upgrade_run', 'step_1' => $stepID, 'decision_1' => $answer), 'test'); // Made by hand.
        assert_same('0', g2ml_wu_value("SELECT COUNT(*) FROM `tblUpgradeLedger` WHERE `stepID` = '" . mysqli_real_escape_string($g2mlWu['link'], $stepID) . "'"), $answer); // Not recorded.
    }

    assert_same('first', g2ml_wu_value('SELECT `note` FROM `tblWuThings` WHERE `thingID` = 1')); // Untouched.
});

test('setup upgrade: a recovery code can run the upgrade, but never downloads', function (): void // Recovery.
{
    global $g2mlWu; // Shared values.

    mysqli_query($g2mlWu['link'], 'UPDATE `tblUsers` SET `isActive` = 0'); // Nobody can sign in.
    $g2mlWu['session'] = ''; // A new browser.
    $page = g2ml_wu_send(array('action' => 'recovery_make')); // A code.
    $code = g2ml_wizardRecoveryParse((string) file_get_contents($g2mlWu['copy']['auth'] . '/.setup_recovery_token'))['code']; // Read as the owner would.
    $page = g2ml_wu_send(array('action' => 'recovery_use', 'code' => $code)); // In.

    assert_same(303, $page['posted']); // Accepted.
    assert_contains('Upgrade the database', $page['body']); // The screen.
    assert_false(str_contains($page['body'], 'value="upgrade_download"')); // No downloads.
    assert_same(403, g2ml_wu_send(array('action' => 'upgrade_download', 'run' => 'x', 'file' => 'y'))['posted']); // Refused.

    $page  = g2ml_wu_send(array('action' => 'upgrade_close', 'backup' => 'none')); // Closed.
    $page  = g2ml_wu_send(array('action' => 'upgrade_run', 'closing' => g2ml_wu_closing($page['body']), 'exported' => '1', 'removals' => '1')); // Run.
    $turns = 0; // Requests made.

    while (str_contains($page['body'], 'value="upgrade_run"') && $turns < 10) // More.
    {
        $page = g2ml_wu_send(array('action' => 'upgrade_run')); // Carried on.
        $turns++; // One more.
    }

    assert_same('3', g2ml_wu_done()); // All three.
    assert_same('', g2ml_wu_hold()); // Open.
    mysqli_query($g2mlWu['link'], 'UPDATE `tblUsers` SET `isActive` = 1'); // Put back.
});
