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
 * 🧪 Unit tests — who may run the old-data import (owner decision D-134)
 * ============================================================================
 *
 * The decision table of web/_functions/setup/old_import_gate.php, with no
 * database: first install yes or no, global administrator yes or no, password
 * fresh or stale, unknown facts (a database error or an unreadable lock file),
 * ordinary staff, a suspended, switched-off, locked-out or erased account.
 * Also the lock-file reader and the command-line gate's refusals before any
 * connection. Helper names start g2ml_oig_ so they cannot clash.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383, #389 (D-134)
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/setup/old_import_gate.php';

/**
 * Facts for a global administrator on an installed site whose password was
 * typed again 5 minutes ago. A test changes only the part it is about.
 *
 * @param  array<string, mixed> $changes  Keys to replace.
 * @return array<string, mixed>
 */
function g2ml_oig_facts(array $changes): array
{
    $facts = [
        'database_ok' => true,
        'lock_state'  => 'present',
        'other_rows'  => 3,
        'channel'     => 'command_line',
        'user'        => ['is_global_admin' => true, 'is_active' => true, 'is_suspended' => false, 'is_erased' => false, 'is_locked_out' => false],
        'password_ok' => false,
        'reauth_at'   => 1000000 - 300,
        'typed_at'    => 1000000 - 600,
        'now'         => 1000000,
        'max_minutes' => 15,
    ];

    // Replace each default fact with the change asked for.
    foreach ($changes as $key => $value)
    {
        $facts[$key] = $value;
    }

    return $facts;
}

/**
 * Change one key of the account part of the facts.
 *
 * @param  string $key
 * @param  mixed  $value
 * @return array<string, mixed>
 */
function g2ml_oig_user_with(string $key, mixed $value): array
{
    $user       = ['is_global_admin' => true, 'is_active' => true, 'is_suspended' => false, 'is_erased' => false, 'is_locked_out' => false];
    $user[$key] = $value;

    return g2ml_oig_facts(['user' => $user]);
}

/**
 * Facts for a first install on the command line: no lock file, no other rows.
 *
 * @param  array<string, mixed> $changes
 * @return array<string, mixed>
 */
function g2ml_oig_first(array $changes): array
{
    $facts = ['database_ok' => true, 'lock_state' => 'absent', 'other_rows' => 0, 'channel' => 'command_line'];

    // Replace each default fact with the change asked for.
    foreach ($changes as $key => $value)
    {
        $facts[$key] = $value;
    }

    return $facts;
}

/**
 * Facts for a first install over the web with every proof given.
 *
 * @param  array<string, mixed> $changes
 * @return array<string, mixed>
 */
function g2ml_oig_first_web(array $changes): array
{
    return g2ml_oig_first(array_merge(['channel' => 'web', 'install_token_ok' => true, 'https' => true, 'test_copy' => false], $changes));
}

// Test: D-134 gate: a first install is allowed with nobody asked, on the command line and on the web with every proof
test('D-134 gate: a first install is allowed with nobody asked, on the command line and on the web with every proof', function (): void
{
    $cli = g2ml_oldImportDecide(g2ml_oig_first([]));

    // Check the results.
    assert_true($cli['allowed']);
    assert_same('first_install', $cli['mode']);
    assert_same('', $cli['message']);
    assert_same(0, $cli['reauth_at']);

    // The web is allowed with a valid install token, HTTPS and no test copy.
    assert_true(g2ml_oldImportDecide(g2ml_oig_first_web([]))['allowed'], 'the web with token, https and not a test copy');

    // The default channel is the web, the stricter one.
    $noChannel = g2ml_oig_first(['install_token_ok' => true, 'https' => true, 'test_copy' => false]);
    unset($noChannel['channel']);
    assert_true(g2ml_oldImportDecide($noChannel)['allowed'], 'proofs given, channel left out: treated as the web, and the proofs hold');

    // Check that with no channel and no proofs the first install is refused.
    $bare = g2ml_oig_first([]);
    unset($bare['channel']);
    assert_false(g2ml_oldImportDecide($bare)['allowed'], 'no channel and no proofs: treated as the web and refused');
});

// Test: D-134 gate: a web first install needs the token, https and not a test copy
test('D-134 gate: a web first install needs the token, https and not a test copy', function (): void
{
    foreach ([['install_token_ok', false], ['install_token_ok', null], ['https', false], ['https', null], ['test_copy', true], ['test_copy', null], ['test_copy', 0], ['install_token_ok', 1]] as $pair)
    {
        $facts = g2ml_oig_first_web([$pair[0] => $pair[1]]);

        // Remove the fact when the case is that it is missing.
        if ($pair[1] === null)
        {
            unset($facts[$pair[0]]);
        }

        // Ask the gate and check it refuses with the no-account reason.
        $decision = g2ml_oldImportDecide($facts);
        assert_false($decision['allowed'], 'refused with ' . $pair[0] . ' = ' . var_export($pair[1], true));
        assert_same('no_account', $decision['reason']);
    }

    // A channel the gate does not know is refused.
    assert_false(g2ml_oldImportDecide(g2ml_oig_first(['channel' => 'telephone']))['allowed'], 'an unknown channel is refused');
});

// Test: D-134 gate: a first install needs the lock file absent AND no other account rows
test('D-134 gate: a first install needs the lock file absent AND no other account rows', function (): void
{
    foreach ([['present', 0], ['absent', 1], ['present', 1], ['absent', 5]] as $pair)
    {
        $decision = g2ml_oldImportDecide(g2ml_oig_first(['lock_state' => $pair[0], 'other_rows' => $pair[1]]));

        // Check the results.
        assert_false($decision['allowed'], 'lock ' . $pair[0] . ', other rows ' . $pair[1] . ' and nobody signed in is refused');
        assert_same('refused', $decision['mode']);
        assert_same(G2ML_OLD_IMPORT_REFUSAL, $decision['message']);
    }

    // An ordinary account row (even a suspended or erased one) is counted by the reader as "other rows", so it refuses.
    assert_false(g2ml_oldImportDecide(g2ml_oig_first_web(['other_rows' => 1]))['allowed'], 'one ordinary row on the web');
});

// Test: D-134 gate: any doubt about the database, the lock file or the row count refuses, even on what looks like a first install
test('D-134 gate: any doubt about the database, the lock file or the row count refuses, even on what looks like a first install', function (): void
{
    foreach ([['unknown', 0], ['', 0], ['maybe', 0], [null, 0], ['absent', null], ['absent', -1], ['absent', '0'], ['absent', 0.0]] as $pair)
    {
        $decision = g2ml_oldImportDecide(['database_ok' => true, 'channel' => 'command_line', 'lock_state' => $pair[0], 'other_rows' => $pair[1]]);

        // Check the results.
        assert_false($decision['allowed'], 'doubtful facts are refused: ' . var_export($pair, true));
    }

    // Check that other kinds of value for the database fact are refused.
    foreach ([false, null, 'yes', 1] as $value)
    {
        $decision = g2ml_oldImportDecide(g2ml_oig_first(['database_ok' => $value]));
        assert_false($decision['allowed'], 'a connection not known to be on the site database: ' . var_export($value, true));
        assert_same('wrong_database', $decision['reason']);
    }

    // Check that a missing database fact is refused.
    $missing = g2ml_oig_first([]);
    unset($missing['database_ok']);
    assert_false(g2ml_oldImportDecide($missing)['allowed']);

    // With no facts at all, the gate refuses.
    assert_false(g2ml_oldImportDecide([])['allowed'], 'no facts at all is refused');
});

// Test: D-134 gate: an installed site accepts a current global administrator with a fresh password
test('D-134 gate: an installed site accepts a current global administrator with a fresh password', function (): void
{
    $decision = g2ml_oldImportDecide(g2ml_oig_facts([]));

    // Check the results.
    assert_true($decision['allowed']);
    assert_same('global_admin', $decision['mode']);

    // A password typed in this very request counts as fresh whatever the old time says, and starts both times.
    $now = g2ml_oldImportDecide(g2ml_oig_facts(['password_ok' => true, 'reauth_at' => 0, 'typed_at' => 0]));
    assert_true($now['allowed']);
    assert_same(1000000, $now['reauth_at']);
    assert_same(1000000, $now['typed_at']);

    // The edges: exactly 15 minutes is fresh, one second more is not.
    assert_true(g2ml_oldImportDecide(g2ml_oig_facts(['reauth_at' => 1000000 - 900]))['allowed']);
    assert_false(g2ml_oldImportDecide(g2ml_oig_facts(['reauth_at' => 1000000 - 901]))['allowed']);

    // The number of minutes can be changed.
    assert_true(g2ml_oldImportDecide(g2ml_oig_facts(['reauth_at' => 1000000 - 120, 'max_minutes' => 3]))['allowed']);
    assert_false(g2ml_oldImportDecide(g2ml_oig_facts(['reauth_at' => 1000000 - 200, 'max_minutes' => 3]))['allowed']);

    // A site in use with its lock file deleted still needs the administrator (an ordinary row exists).
    assert_true(g2ml_oldImportDecide(g2ml_oig_facts(['lock_state' => 'absent', 'other_rows' => 1]))['allowed']);
    assert_same('global_admin', g2ml_oldImportDecide(g2ml_oig_facts(['lock_state' => 'absent', 'other_rows' => 1]))['mode']);
});

// Test: D-134 gate: a stale, missing or impossible password time refuses
test('D-134 gate: a stale, missing or impossible password time refuses', function (): void
{
    foreach ([0, -5, 1000000 + 1, 1000000 + 100000, 1000000 - 3600] as $time)
    {
        $decision = g2ml_oldImportDecide(g2ml_oig_facts(['reauth_at' => $time]));

        // Check the results.
        assert_false($decision['allowed'], 'a password time of ' . $time . ' is not fresh');
        assert_same('password_not_fresh', $decision['reason']);
    }

    // A missing or odd time, or no record of when the password was typed, is refused.
    assert_false(g2ml_oldImportDecide(g2ml_oig_facts(['now' => 0, 'reauth_at' => 0]))['allowed'], 'no clock is not fresh');
    assert_false(g2ml_oldImportDecide(g2ml_oig_facts(['now' => 0, 'password_ok' => true]))['allowed'], 'no clock, even with a matching password');
    assert_false(g2ml_oldImportDecide(g2ml_oig_facts(['typed_at' => 0]))['allowed'], 'no record of when the password was typed');
    assert_false(g2ml_oldImportDecide(g2ml_oig_facts(['reauth_at' => '999700']))['allowed'], 'a time that is not a whole number is refused');
    assert_false(g2ml_oldImportDecide(g2ml_oig_facts(['password_ok' => 'yes', 'reauth_at' => 0, 'typed_at' => 0]))['allowed'], 'only a real true counts as a matching password');
});

// Test: D-134 gate: ordinary staff, other roles and unknown accounts are refused on an installed site
test('D-134 gate: ordinary staff, other roles and unknown accounts are refused on an installed site', function (): void
{
    $notAdmin = g2ml_oldImportDecide(g2ml_oig_user_with('is_global_admin', false));
    assert_false($notAdmin['allowed']);
    assert_same('not_global_admin', $notAdmin['reason']);

    // A missing, empty or odd account answer, or an administrator flag that is not a real true, is refused.
    assert_false(g2ml_oldImportDecide(g2ml_oig_facts(['user' => null]))['allowed'], 'nobody signed in');
    assert_false(g2ml_oldImportDecide(g2ml_oig_facts(['user' => []]))['allowed'], 'an empty account answer');
    assert_false(g2ml_oldImportDecide(g2ml_oig_facts(['user' => 'admin']))['allowed'], 'an odd account answer');
    assert_false(g2ml_oldImportDecide(g2ml_oig_user_with('is_global_admin', 1))['allowed'], 'only a real true is an administrator');
});

// Test: D-134 gate: a suspended, switched-off, locked-out or erased administrator is refused
test('D-134 gate: a suspended, switched-off, locked-out or erased administrator is refused', function (): void
{
    assert_same('suspended', g2ml_oldImportDecide(g2ml_oig_user_with('is_suspended', true))['reason']);
    assert_same('inactive', g2ml_oldImportDecide(g2ml_oig_user_with('is_active', false))['reason']);
    assert_same('locked_out', g2ml_oldImportDecide(g2ml_oig_user_with('is_locked_out', true))['reason']);
    assert_same('erased', g2ml_oldImportDecide(g2ml_oig_user_with('is_erased', true))['reason']);

    // Check that a missing account fact is doubt, so it refuses.
    foreach (['is_global_admin', 'is_active', 'is_suspended', 'is_erased', 'is_locked_out'] as $key)
    {
        $user = ['is_global_admin' => true, 'is_active' => true, 'is_suspended' => false, 'is_erased' => false, 'is_locked_out' => false];
        unset($user[$key]);

        // Check the results.
        assert_false(g2ml_oldImportDecide(g2ml_oig_facts(['user' => $user]))['allowed'], 'a missing "' . $key . '" fact is doubt, so it refuses');
    }
});

// The setup wizard does not look at the sign-in page's lock (#455).
test('old import gate (#455): the lock is ignored only when the wizard asks for that', function (): void
{
    $facts = g2ml_oig_user_with('is_locked_out', true); // A locked global administrator.
    assert_same('locked_out', g2ml_oldImportDecide($facts)['reason']); // Other callers still refuse.
    $facts['ignore_sign_in_lock'] = true; // As the wizard asks.
    assert_true(g2ml_oldImportDecide($facts)['allowed']); // Allowed.
    $facts['ignore_sign_in_lock'] = 1; // Not a real true.
    assert_false(g2ml_oldImportDecide($facts)['allowed']); // Refused.

    $stage = (string) file_get_contents(__DIR__ . '/../../web/_functions/setup/old_stage.php'); // The wizard's import stage.
    assert_true(str_contains($stage, "'ignore_sign_in_lock' => true,")); // It asks for that.
});

// Test: D-134 gate: every refusal is the one fixed sentence and names nothing sensitive
test('D-134 gate: every refusal is the one fixed sentence and names nothing sensitive', function (): void
{
    $messages = [];

    // Collect the refusal message of each kind of refusal.
    foreach ([g2ml_oig_user_with('is_suspended', true), g2ml_oig_facts(['user' => null]), g2ml_oig_facts(['reauth_at' => 0]), ['lock_state' => 'unknown']] as $facts)
    {
        $decision   = g2ml_oldImportDecide($facts);
        $messages[] = $decision['message'];

        // Check the results.
        assert_false($decision['allowed']);
    }

    // Every refusal must show the same fixed sentence.
    assert_same(1, count(array_unique($messages)), 'all refusals read the same');
    assert_same(G2ML_OLD_IMPORT_REFUSAL, $messages[0]);

    // Check the fixed sentence does not name anything sensitive.
    foreach (['suspended', 'erased', 'database', 'lock file', 'locked out', 'inactive'] as $word)
    {
        assert_false(str_contains(strtolower(G2ML_OLD_IMPORT_REFUSAL), $word), 'the sentence does not say "' . $word . '"');
    }
});

// Test: D-134 gate: each allowed step renews the window, up to 8 hours after the typed password
test('D-134 gate: each allowed step renews the window, up to 8 hours after the typed password', function (): void
{
    $typed   = 5000000;
    $reauth  = $typed;
    $allowed = 0;

    // A long run: a step every 10 minutes for just under 8 hours keeps working, each renewing the window.
    for ($now = $typed + 600; $now < $typed + (8 * 3600); $now = $now + 600)
    {
        $decision = g2ml_oldImportDecide(g2ml_oig_facts(['now' => $now, 'reauth_at' => $reauth, 'typed_at' => $typed]));

        // Check the results.
        assert_true($decision['allowed'], 'step at ' . ($now - $typed) . ' seconds after the password');
        assert_same($now, $decision['reauth_at'], 'the window is renewed to now');
        assert_same($typed, $decision['typed_at'], 'the typed-password time does not move');

        // Carry the renewed time into the next step, and count this allowed step.
        $reauth  = $decision['reauth_at'];
        $allowed = $allowed + 1;
    }

    // More than 40 steps must have been allowed.
    assert_true($allowed > 40, 'many steps were allowed');

    // The cap: the next step over 8 hours after the password is refused, however recent the last step.
    $late = g2ml_oldImportDecide(g2ml_oig_facts(['now' => $typed + (8 * 3600) + 1, 'reauth_at' => $typed + (8 * 3600), 'typed_at' => $typed]));
    assert_false($late['allowed'], 'over 8 hours since the password');
    assert_same('password_not_fresh', $late['reason']);
    assert_same(0, $late['reauth_at'], 'a refusal gives no time to store');

    // Exactly 8 hours is still allowed.
    assert_true(g2ml_oldImportDecide(g2ml_oig_facts(['now' => $typed + (8 * 3600), 'reauth_at' => $typed + (8 * 3600) - 60, 'typed_at' => $typed]))['allowed']);

    // A gap of over 15 minutes needs the password again, though the 8 hours are not up.
    assert_false(g2ml_oldImportDecide(g2ml_oig_facts(['now' => $typed + 3600, 'reauth_at' => $typed + 3600 - 901, 'typed_at' => $typed]))['allowed'], 'a 15 minute gap');

    // The typed password again restarts the cap.
    $again = g2ml_oldImportDecide(g2ml_oig_facts(['now' => $typed + (9 * 3600), 'password_ok' => true, 'reauth_at' => 0, 'typed_at' => $typed]));
    assert_true($again['allowed']);
    assert_same($typed + (9 * 3600), $again['typed_at']);

    // Every step, renewed or not, still needs a current active administrator.
    assert_false(g2ml_oldImportDecide(g2ml_oig_user_with('is_suspended', true))['allowed']);
    assert_false(g2ml_oldImportDecide(g2ml_oig_user_with('is_global_admin', false))['allowed']);

    // A refusal gives no new time at all.
    $refused = g2ml_oldImportDecide(g2ml_oig_facts(['user' => null]));
    assert_same(0, $refused['reauth_at']);
    assert_same(0, $refused['typed_at']);
});

// Test: D-134 gate: the command-line channel is believed only when PHP runs on the command line
test('D-134 gate: the command-line channel is believed only when PHP runs on the command line', function (): void
{
    assert_same('command_line', g2ml_oldImportChannel('command_line', 'cli'));
    assert_same('web', g2ml_oldImportChannel('command_line', 'apache2handler'), 'claimed command line under a web server');
    assert_same('web', g2ml_oldImportChannel('command_line', 'fpm-fcgi'));
    assert_same('web', g2ml_oldImportChannel('command_line', 'cli-server'), 'the built-in web server is the web');
    assert_same('web', g2ml_oldImportChannel('command_line', ''));
    assert_same('web', g2ml_oldImportChannel('web', 'cli'));
    assert_same('web', g2ml_oldImportChannel('anything', 'cli'));
    assert_same('web', g2ml_oldImportChannel('', 'cli'));
});

test('D-134 gate: a caller cannot widen the 15 minute window, only shorten it', function (): void
{
    // 20 minutes since the last step, with a wider window asked for.
    foreach ([60, 600, 100000] as $minutes)
    {
        assert_false(g2ml_oldImportDecide(g2ml_oig_facts(['reauth_at' => 1000000 - 1200, 'typed_at' => 1000000 - 1200, 'max_minutes' => $minutes]))['allowed'], 'a window of ' . $minutes . ' minutes asked for');
    }

    // 14 minutes is fine at the cap, and 14 minutes is too long for a 10 minute window.
    assert_true(g2ml_oldImportDecide(g2ml_oig_facts(['reauth_at' => 1000000 - 840, 'typed_at' => 1000000 - 840, 'max_minutes' => 600]))['allowed']);
    assert_false(g2ml_oldImportDecide(g2ml_oig_facts(['reauth_at' => 1000000 - 840, 'typed_at' => 1000000 - 840, 'max_minutes' => 10]))['allowed']);
});

// Test: D-134 gate: the gate reads its clock from time() and not from the request (source check)
test('D-134 gate: the gate reads its clock from time() and not from the request (source check)', function (): void
{
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/setup/old_import_gate.php');

    // The gate must read the clock itself and never take the time from the request.
    assert_contains('$now = time();', $source);
    assert_false(str_contains($source, "\$request['now']"), 'the request is never asked for a time');
});

// Test: D-134 gate: the lock file reader tells present, absent and unknown apart
test('D-134 gate: the lock file reader tells present, absent and unknown apart', function (): void
{
    $folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml_oig_' . bin2hex(random_bytes(4));
    mkdir($folder, 0700);

    // Work out the lock file's path.
    $lock = $folder . DIRECTORY_SEPARATOR . '.installed';

    // A readable folder with no lock file reports the lock as absent.
    assert_same('absent', g2ml_oldImportLockState($lock), 'a readable folder with no lock file');

    // Check a lock file that exists is reported as present.
    file_put_contents($lock, 'x');
    assert_same('present', g2ml_oldImportLockState($lock));
    unlink($lock);

    // A lock file that is a link leading nowhere still counts as present.
    if (function_exists('symlink') && @symlink($folder . DIRECTORY_SEPARATOR . 'nowhere', $lock))
    {
        assert_same('present', g2ml_oldImportLockState($lock), 'a broken link is still something at the lock path');
        unlink($lock);
    }

    // Check the results.
    assert_same('unknown', g2ml_oldImportLockState(''), 'no path');
    assert_same('unknown', g2ml_oldImportLockState($folder . DIRECTORY_SEPARATOR . 'missing' . DIRECTORY_SEPARATOR . '.installed'), 'a folder that is not there');

    // A folder that cannot be looked into (skipped when running as the super-user, who can read anything).
    $isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;

    // Check an unreadable folder is reported as unknown, when this is possible.
    if (!$isRoot && chmod($folder, 0000))
    {
        assert_same('unknown', g2ml_oldImportLockState($lock), 'an unreadable folder is doubt, not "absent"');
        chmod($folder, 0700);
    }

    // Remove the folder made for the test.
    rmdir($folder);
});

// Test: D-134 gate: the default freshness is 15 minutes
test('D-134 gate: the default freshness is 15 minutes', function (): void
{
    assert_same(15, G2ML_OLD_IMPORT_REAUTH_MINUTES);

    // Make facts with no number of minutes given.
    $facts = g2ml_oig_facts(['reauth_at' => 1000000 - 899, 'typed_at' => 1000000 - 899]);
    unset($facts['max_minutes']);

    // With no time limit given, the default limit is used and the step is allowed.
    assert_true(g2ml_oldImportDecide($facts)['allowed'], 'the default is used when no number is given');
});

// Test: D-134 gate: the command-line route holds the gate and no password option
test('D-134 gate: the command-line route holds the gate and no password option', function (): void
{
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/move_old_data.php');

    // Check the results.
    assert_contains('g2ml_move_gate(', $source);
    assert_contains('G2ML_ADMIN_PASSWORD', $source);
    assert_contains("if (\$step === 'move' || \$step === 'all')", $source, 'only the writing steps are gated');

    // Load the move program's functions only, not its run.
    if (!defined('G2ML_MOVE_FUNCTIONS_ONLY'))
    {
        define('G2ML_MOVE_FUNCTIONS_ONLY', true);
    }

    require_once dirname(__DIR__, 2) . '/web/_sql/move_old_data.php';

    // Check each spelling of the administrator password option is refused.
    foreach (['--admin-password=x', '--admin-pass=x', '--g2ml-admin-password=x'] as $argument)
    {
        $parsed = g2ml_move_parse_options(['--old-db=old', $argument]);
        assert_true($parsed['error'] !== '', $argument . ' is refused');
    }
});
