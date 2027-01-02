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
 * 🧪 Unit tests — who may open the setup wizard (#383, piece W7a)
 * ============================================================================
 *
 * Checks web/_functions/setup/wizard_access.php and the page
 * web/Go2My.Link/_admin/public_html/setup/index.php without a database:
 *
 *   - the decision table for the way in (install, sign-in, unlock, recovery,
 *     refused), including every refusal: plain HTTP, a test copy, a lock file
 *     that cannot be checked, a count of wrong guesses that cannot be read;
 *   - the sign-in rules (wrong password, not a usable global administrator,
 *     two-step sign-in, forced password change);
 *   - the session's time limits and that it ends when the site changes;
 *   - the counting of wrong guesses (per connection, overall lock, forgetting);
 *   - the install and recovery code files (private, made once, used once, a
 *     planted link never followed, a wrong guess never destroying the code);
 *   - the page itself, run in a child PHP process on a temporary copy of the
 *     folder layout: every refusal, the CSRF check, the install code, the
 *     recovery code and the limits.
 *
 * The database parts (accounts, sign-in) are in
 * tests/integration/setup_wizard_access_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (W7a)
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/setup/wizard_access.php';
require_once dirname(__DIR__) . '/setup_wizard_harness.php';

/**
 * Facts for a working, secure, live site with a usable global administrator.
 *
 * @param  array<string, mixed> $changes
 * @return array<string, mixed>
 */
function g2ml_swa_facts(array $changes = array()): array
{
    $facts = array(
        'https'         => true,
        'test_copy'     => false,
        'lock_state'    => 'present',
        'lockdown'      => false,
        'database'      => 'ready',
        'accounts'      => 3,
        'admins_any'    => 1,
        'admins_usable' => 1,
        'other_rows'    => 2,
    );

    // Copy each change over the standard facts.
    foreach ($changes as $key => $value)
    {
        $facts[$key] = $value;
    }

    return $facts;
}

/**
 * A temporary folder for the file tests.
 *
 * @return string
 */
function g2ml_swa_folder(): string
{
    $folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml_swa_' . bin2hex(random_bytes(6));
    mkdir($folder, 0700);

    return $folder;
}

/**
 * An account that may sign in, with changes.
 *
 * @param  array<string, mixed> $changes
 * @return array<string, mixed>
 */
function g2ml_swa_account(array $changes = array()): array
{
    $account = array(
        'found'                => true,
        'password_ok'          => true,
        'is_global_admin'      => true,
        'is_active'            => true,
        'is_suspended'         => false,
        'is_erased'            => false,
        'is_locked_out'        => false,
        'two_factor_on'        => false,
        'must_change_password' => false,
    );

    // Copy each change over the standard account.
    foreach ($changes as $key => $value)
    {
        $account[$key] = $value;
    }

    return $account;
}

// ============================================================================
// The way in
// ============================================================================

test('W7a access: a working site offers the sign-in, and a locked sign-in offers only unlocking', function (): void
{
    assert_same('signin', g2ml_wizardAccessMode(g2ml_swa_facts())['mode']);
    assert_same('unlock', g2ml_wizardAccessMode(g2ml_swa_facts(array('lockdown' => true)))['mode']);
    // A site without a lock file but with a usable administrator is a working site too (the lock was lost).
    assert_same('signin', g2ml_wizardAccessMode(g2ml_swa_facts(array('lock_state' => 'absent')))['mode']);
});

// Check that a new site offers the install code, and only when nothing of a working site is there.
test('W7a access: a new site offers the install code, and only when nothing of a working site is there', function (): void
{
    $new = g2ml_swa_facts(array('lock_state' => 'absent', 'database' => 'none', 'accounts' => null, 'admins_any' => null, 'admins_usable' => null, 'other_rows' => null));
    assert_same('install', g2ml_wizardAccessMode($new)['mode']);

    // A site with empty tables and no accounts still counts as new.
    $half = g2ml_swa_facts(array('lock_state' => 'absent', 'accounts' => 0, 'admins_any' => 0, 'admins_usable' => 0, 'other_rows' => 0));
    assert_same('install', g2ml_wizardAccessMode($half)['mode']);

    // Imported accounts only (other_rows 0, accounts 40): still a first install (D-135).
    assert_same('install', g2ml_wizardAccessMode(g2ml_swa_facts(array('lock_state' => 'absent', 'accounts' => 40, 'admins_any' => 0, 'admins_usable' => 0, 'other_rows' => 0)))['mode']);

    // The plan's second guard: a global administrator of ANY state means not a new site, even with no lock file.
    assert_same('recovery', g2ml_wizardAccessMode(g2ml_swa_facts(array('lock_state' => 'absent', 'admins_any' => 1, 'admins_usable' => 0, 'other_rows' => 0)))['mode']);

    // Ordinary accounts and no administrator: not a first install.
    assert_same('recovery', g2ml_wizardAccessMode(g2ml_swa_facts(array('lock_state' => 'absent', 'admins_any' => 0, 'admins_usable' => 0, 'other_rows' => 1)))['mode']);

    // A lock file means installed: never the install code.
    assert_same('recovery', g2ml_wizardAccessMode(g2ml_swa_facts(array('lock_state' => 'present', 'database' => 'none')))['mode']);
    assert_same('recovery', g2ml_wizardAccessMode(g2ml_swa_facts(array('lock_state' => 'present', 'accounts' => 0, 'admins_any' => 0, 'admins_usable' => 0, 'other_rows' => 0)))['mode']);
});

test('W7a access: recovery is offered only when signing in is impossible', function (): void
{
    assert_same('recovery', g2ml_wizardAccessMode(g2ml_swa_facts(array('database' => 'unreadable')))['mode']);
    assert_same('recovery', g2ml_wizardAccessMode(g2ml_swa_facts(array('admins_usable' => 0)))['mode']);
    // An account count that could not be read never lets anyone sign in or install.
    assert_same('recovery', g2ml_wizardAccessMode(g2ml_swa_facts(array('admins_usable' => null)))['mode']);
    assert_same('recovery', g2ml_wizardAccessMode(g2ml_swa_facts(array('lock_state' => 'absent', 'other_rows' => null, 'admins_any' => 0, 'admins_usable' => 0)))['mode']);
    // A database state the rule does not know counts as unreadable.
    assert_same('recovery', g2ml_wizardAccessMode(g2ml_swa_facts(array('database' => 'odd')))['mode']);
    // A half-installed site whose database cannot be read is recovered, never installed over.
    assert_same('recovery', g2ml_wizardAccessMode(g2ml_swa_facts(array('lock_state' => 'absent', 'database' => 'unreadable')))['mode']);
});

// Check that any doubt makes the wizard refuse.
test('W7a access: every doubt refuses (plain HTTP, unknown copy, lock or count)', function (): void
{
    assert_same(array('mode' => 'refused', 'reason' => 'not_https'), g2ml_wizardAccessMode(g2ml_swa_facts(array('https' => false))));
    assert_same('not_https', g2ml_wizardAccessMode(g2ml_swa_facts(array('https' => 'yes')))['reason']);
    assert_same('copy_unknown', g2ml_wizardAccessMode(g2ml_swa_facts(array('test_copy' => null)))['reason']);
    assert_same('attempts_unreadable', g2ml_wizardAccessMode(g2ml_swa_facts(array('lockdown' => null)))['reason']);
    assert_same('lock_unknown', g2ml_wizardAccessMode(g2ml_swa_facts(array('lock_state' => 'unknown')))['reason']);
    assert_same('lock_unknown', g2ml_wizardAccessMode(g2ml_swa_facts(array('lock_state' => null)))['reason']);
    assert_same('not_https', g2ml_wizardAccessMode(array())['reason']);
});

// Check that a test copy can only be signed in to, never installed or recovered.
test('W7a access: a test copy is never installed or recovered, only signed in to (D-029)', function (): void
{
    assert_same('signin', g2ml_wizardAccessMode(g2ml_swa_facts(array('test_copy' => true)))['mode']);
    assert_same('unlock', g2ml_wizardAccessMode(g2ml_swa_facts(array('test_copy' => true, 'lockdown' => true)))['mode']);
    assert_same('test_copy', g2ml_wizardAccessMode(g2ml_swa_facts(array('test_copy' => true, 'lock_state' => 'absent', 'database' => 'none')))['reason']);
    assert_same('test_copy', g2ml_wizardAccessMode(g2ml_swa_facts(array('test_copy' => true, 'database' => 'unreadable')))['reason']);
    assert_same('test_copy', g2ml_wizardAccessMode(g2ml_swa_facts(array('test_copy' => true, 'admins_usable' => 0)))['reason']);
});

// Check when a connection is believed to be HTTPS.
test('W7a access: HTTPS is believed from the server, from a trusted proxy only, and plain HTTP only on this computer', function (): void
{
    assert_true(g2ml_wizardIsHttps(array('HTTPS' => 'on'), false));
    assert_true(g2ml_wizardIsHttps(array('HTTPS' => '1'), false));
    assert_false(g2ml_wizardIsHttps(array('HTTPS' => 'off', 'HTTP_HOST' => 'admin.go2my.link'), false));
    assert_false(g2ml_wizardIsHttps(array('HTTPS' => ''), false));
    assert_false(g2ml_wizardIsHttps(array('HTTP_X_FORWARDED_PROTO' => 'https'), false), 'a forwarded header from anyone is not believed');
    assert_true(g2ml_wizardIsHttps(array('HTTP_X_FORWARDED_PROTO' => 'https'), true));
    assert_true(g2ml_wizardIsHttps(array('HTTP_HOST' => 'localhost:8080', 'REMOTE_ADDR' => '127.0.0.1'), false));
    assert_false(g2ml_wizardIsHttps(array('HTTP_HOST' => 'localhost', 'REMOTE_ADDR' => '203.0.113.5'), false), 'a Host header alone is not enough');
    assert_false(g2ml_wizardIsHttps(array('HTTP_HOST' => 'admin.go2my.link', 'REMOTE_ADDR' => '127.0.0.1'), false));
    assert_false(g2ml_wizardIsHttps(array('HTTPS' => array('on')), false));
});

// Check which folders, markers and addresses make a test copy.
test('W7a access: a test folder, marker or address makes a test copy, with no exception for a development server', function (): void
{
    assert_true(g2ml_wizardIsTestCopy('alpha', 'admin.go2my.link'));
    assert_true(g2ml_wizardIsTestCopy('rc', 'localhost'));
    assert_true(g2ml_wizardIsTestCopy('live', 'admin.beta.go2my.link'));
    assert_true(g2ml_wizardIsTestCopy('unknown', 'alpha.go2my.link'));
    assert_false(g2ml_wizardIsTestCopy('live', 'admin.go2my.link'));
    assert_false(g2ml_wizardIsTestCopy('unknown', 'example.com'));
});

// ============================================================================
// The sign-in
// ============================================================================

test('W7a sign-in: only a usable global administrator with the right password, no two-step sign-in and no forced change', function (): void
{
    assert_same('', g2ml_wizardSignInDecide(g2ml_swa_account()));
    assert_same('wrong_password', g2ml_wizardSignInDecide(g2ml_swa_account(array('password_ok' => false))));
    assert_same('wrong_password', g2ml_wizardSignInDecide(g2ml_swa_account(array('found' => false))), 'an unknown account reads like a wrong password');
    assert_same('wrong_password', g2ml_wizardSignInDecide(array()));
    assert_same('not_allowed', g2ml_wizardSignInDecide(g2ml_swa_account(array('is_global_admin' => false))));
    assert_same('not_allowed', g2ml_wizardSignInDecide(g2ml_swa_account(array('is_active' => false))));
    assert_same('not_allowed', g2ml_wizardSignInDecide(g2ml_swa_account(array('is_suspended' => true))));
    assert_same('not_allowed', g2ml_wizardSignInDecide(g2ml_swa_account(array('is_erased' => true))));
    assert_same('', g2ml_wizardSignInDecide(g2ml_swa_account(array('is_locked_out' => true))), 'the site\'s lock does not stop the wizard, which counts its own wrong guesses (#455)'); // A stray lock fact is ignored.
    assert_same('not_allowed', g2ml_wizardSignInDecide(g2ml_swa_account(array('is_active' => 1))), 'only exactly true counts');
    assert_same('two_factor', g2ml_wizardSignInDecide(g2ml_swa_account(array('two_factor_on' => true))));
    assert_same('two_factor', g2ml_wizardSignInDecide(g2ml_swa_account(array('two_factor_on' => null))));
    assert_same('must_change_password', g2ml_wizardSignInDecide(g2ml_swa_account(array('must_change_password' => true))));
    // Re-checking a signed-in account needs no password, but every other rule still holds.
    assert_same('', g2ml_wizardSignInDecide(g2ml_swa_account(array('password_ok' => false)), false));
    assert_same('not_allowed', g2ml_wizardSignInDecide(g2ml_swa_account(array('password_ok' => false, 'is_suspended' => true)), false));
});

// ============================================================================
// The session
// ============================================================================

// Check that a session lasts 30 minutes from its last action and 8 hours at most.
test('W7a session: lasts 30 minutes from the last action and 8 hours at most', function (): void
{
    $now     = 1800000000;
    $session = array('mode' => 'signin', 'user_uid' => 7, 'granted_at' => $now - 100, 'last_at' => $now - 100);

    // A fresh session must pass, one at the idle limit must pass, and one just past a limit must be refused.
    assert_same('', g2ml_wizardSessionCheck($session, $now, 'signin'));
    assert_same('', g2ml_wizardSessionCheck(array('mode' => 'signin', 'user_uid' => 7, 'granted_at' => $now - 1800, 'last_at' => $now - 1800), $now, 'signin'));
    assert_same('expired', g2ml_wizardSessionCheck(array('mode' => 'signin', 'user_uid' => 7, 'granted_at' => $now - 1801, 'last_at' => $now - 1801), $now, 'signin'));
    assert_same('too_long', g2ml_wizardSessionCheck(array('mode' => 'signin', 'user_uid' => 7, 'granted_at' => $now - (8 * 3600) - 1, 'last_at' => $now - 10), $now, 'signin'));
});

// Check that damaged, future-dated or out-of-place sessions are refused.
test('W7a session: damaged, future-dated or out-of-place sessions are refused', function (): void
{
    $now = 1800000000;

    assert_same('none', g2ml_wizardSessionCheck(null, $now, 'signin'));
    assert_same('none', g2ml_wizardSessionCheck(array(), $now, 'signin'));
    assert_same('damaged', g2ml_wizardSessionCheck(array('mode' => 'signin'), $now, 'signin'));
    assert_same('damaged', g2ml_wizardSessionCheck(array('mode' => 'unlock', 'user_uid' => 0, 'granted_at' => $now, 'last_at' => $now), $now, 'unlock'), 'unlocking is never a session');
    assert_same('damaged', g2ml_wizardSessionCheck(array('mode' => 'signin', 'user_uid' => 0, 'granted_at' => $now, 'last_at' => $now), $now, 'signin'), 'a sign-in with no account');
    assert_same('damaged', g2ml_wizardSessionCheck(array('mode' => 'signin', 'user_uid' => '7', 'granted_at' => $now, 'last_at' => $now), $now, 'signin'));
    assert_same('clock', g2ml_wizardSessionCheck(array('mode' => 'signin', 'user_uid' => 7, 'granted_at' => $now + 5, 'last_at' => $now + 5), $now, 'signin'));
    assert_same('clock', g2ml_wizardSessionCheck(array('mode' => 'signin', 'user_uid' => 7, 'granted_at' => $now, 'last_at' => $now - 5), $now, 'signin'));
    // The site changed under the session: the install finished, the database came back, or it broke.
    assert_same('mode_changed', g2ml_wizardSessionCheck(array('mode' => 'install', 'user_uid' => 0, 'granted_at' => $now, 'last_at' => $now), $now, 'recovery'));
    assert_same('mode_changed', g2ml_wizardSessionCheck(array('mode' => 'recovery', 'user_uid' => 0, 'granted_at' => $now, 'last_at' => $now), $now, 'signin'));
    // D-137: a new lock stops new sign-ins only; somebody already signed in stays in.
    assert_same('', g2ml_wizardSessionCheck(array('mode' => 'signin', 'user_uid' => 7, 'granted_at' => $now, 'last_at' => $now), $now, 'unlock'));
});

// Check that a session made by a recovery code keeps working through a lock and a new lock.
test('W7a session: a recovery code typed while locked gives a session that outlasts the lock and any new one (D-137)', function (): void
{
    $now     = 1800000000;
    $session = array('mode' => 'unlocked', 'user_uid' => 0, 'granted_at' => $now, 'last_at' => $now);

    // It must pass for the signed-in and the locked modes but not for recovery or install.
    assert_same('', g2ml_wizardSessionCheck($session, $now, 'signin'), 'the lock has been lifted');
    assert_same('', g2ml_wizardSessionCheck($session, $now, 'unlock'), 'a stranger has locked it again');
    assert_same('mode_changed', g2ml_wizardSessionCheck($session, $now, 'recovery'));
    assert_same('mode_changed', g2ml_wizardSessionCheck($session, $now, 'install'));
    assert_same('mode_changed', g2ml_wizardSessionCheck($session, $now, 'refused'));
    assert_same('expired', g2ml_wizardSessionCheck($session, $now + 1801, 'signin'), 'the same time limits');
});

// Check that IPv6 addresses are counted by their /64 block, and IPv4-mapped ones as IPv4.
test('W7a limits: IPv6 addresses are counted by their /64 block, IPv4-mapped ones as IPv4 (D-137)', function (): void
{
    $key = str_repeat('e', 64);

    // Addresses in the same block must give the same key and different blocks must not.
    assert_same(g2ml_wizardAddressKey($key, '2001:db8:1:2::1'), g2ml_wizardAddressKey($key, '2001:DB8:1:2:ffff:ffff:ffff:ffff'), 'one /64 block');
    assert_same(g2ml_wizardAddressKey($key, '2001:db8:1:2::1'), g2ml_wizardAddressKey($key, '2001:0db8:0001:0002:0000:0000:0000:0009'), 'written out in full');
    assert_not_same(g2ml_wizardAddressKey($key, '2001:db8:1:2::1'), g2ml_wizardAddressKey($key, '2001:db8:1:3::1'), 'the next block');
    assert_same(g2ml_wizardAddressKey($key, '203.0.113.5'), g2ml_wizardAddressKey($key, '::ffff:203.0.113.5'));
    assert_same(g2ml_wizardAddressKey($key, '203.0.113.5'), g2ml_wizardAddressKey($key, '::ffff:cb00:7105'));
    assert_not_same(g2ml_wizardAddressKey($key, '::ffff:203.0.113.5'), g2ml_wizardAddressKey($key, '::ffff:203.0.113.6'), 'mapped addresses are not one block');
    assert_not_same(g2ml_wizardAddressKey($key, '203.0.113.5'), g2ml_wizardAddressKey($key, '203.0.113.6'));
    assert_same(g2ml_wizardAddressKey($key, 'fe80::1%eth0'), g2ml_wizardAddressKey($key, 'fe80::2'), 'a zone name is not part of the block');
    assert_not_same(g2ml_wizardAddressKey($key, 'nonsense'), g2ml_wizardAddressKey($key, 'other'), 'an odd value is kept as it is');
});

// Check that a form from another site is refused by its Origin header.
test('W7a session: a form from another site is refused by its Origin header', function (): void
{
    assert_true(g2ml_wizardOriginOk(array('HTTP_HOST' => 'admin.go2my.link')));
    assert_true(g2ml_wizardOriginOk(array('HTTP_HOST' => 'admin.go2my.link', 'HTTP_ORIGIN' => 'https://admin.go2my.link')));
    assert_true(g2ml_wizardOriginOk(array('HTTP_HOST' => 'localhost:8080', 'HTTP_ORIGIN' => 'http://localhost:8080')));
    assert_false(g2ml_wizardOriginOk(array('HTTP_HOST' => 'admin.go2my.link', 'HTTP_ORIGIN' => 'https://evil.example')));
    assert_false(g2ml_wizardOriginOk(array('HTTP_HOST' => 'admin.go2my.link', 'HTTP_ORIGIN' => 'null')));
    assert_false(g2ml_wizardOriginOk(array('HTTP_HOST' => 'admin.go2my.link', 'HTTP_ORIGIN' => array('x'))));
});

// ============================================================================
// Counting wrong guesses
// ============================================================================

// Check that five wrong passwords stop a connection for 15 minutes, and ten wrong codes likewise.
test('W7a limits: five wrong passwords stop a connection for 15 minutes, ten wrong codes likewise', function (): void
{
    $now    = 1800000000;
    $record = g2ml_wizardAttemptsEmpty(str_repeat('a', 64));
    $one    = g2ml_wizardAddressKey($record['key'], '203.0.113.1');
    $two    = g2ml_wizardAddressKey($record['key'], '203.0.113.2');

    // The key must be short, must not contain the address, and must differ between connections.
    assert_same(32, strlen($one));
    assert_false(strpos($one, '203') !== false, 'the address itself is never kept');
    assert_not_same($one, $two);

    // Record five wrong passwords, each allowed before it is recorded.
    for ($index = 0; $index < 5; $index++)
    {
        assert_same('ok', g2ml_wizardAttemptsAllow($record, $one, 'password', $now));
        $record = g2ml_wizardAttemptsFail($record, $one, 'password', $now);
    }

    // The sixth must be stopped for that connection only, and be allowed again after 15 minutes.
    assert_same('address', g2ml_wizardAttemptsAllow($record, $one, 'password', $now));
    assert_same('ok', g2ml_wizardAttemptsAllow($record, $two, 'password', $now), 'another connection is not stopped');
    assert_same('ok', g2ml_wizardAttemptsAllow($record, $one, 'code', $now), 'passwords and codes are counted apart');
    assert_same('ok', g2ml_wizardAttemptsAllow($record, $one, 'password', $now + 901), 'free again after 15 minutes');

    // Record ten wrong codes from the other connection.
    for ($index = 0; $index < 10; $index++)
    {
        $record = g2ml_wizardAttemptsFail($record, $two, 'code', $now);
    }

    // The eleventh code must be stopped, but codes never lock the sign-in.
    assert_same('address', g2ml_wizardAttemptsAllow($record, $two, 'code', $now));
    assert_same(0, $record['lockdown'], 'codes never lock the sign-in');

    // A success must forget that connection's wrong passwords and nobody else's.
    $record = g2ml_wizardAttemptsClear($record, $one, 'password');
    assert_same('ok', g2ml_wizardAttemptsAllow($record, $one, 'password', $now), 'a success forgets that connection\'s wrong passwords');
    assert_same('address', g2ml_wizardAttemptsAllow($record, $two, 'code', $now), 'and nobody else\'s');
});

// Check that twenty wrong passwords in an hour from anywhere lock the sign-in until a recovery code.
test('W7a limits: twenty wrong passwords in an hour from anywhere lock the sign-in until a recovery code', function (): void
{
    $now    = 1800000000;
    $record = g2ml_wizardAttemptsEmpty(str_repeat('b', 64));

    // Record nineteen wrong passwords from nineteen different addresses.
    for ($index = 0; $index < 19; $index++)
    {
        $record = g2ml_wizardAttemptsFail($record, g2ml_wizardAddressKey($record['key'], '198.51.100.' . (string) $index), 'password', $now + $index);
    }

    // The twentieth must set the lock.
    assert_same(0, $record['lockdown']);
    $record = g2ml_wizardAttemptsFail($record, g2ml_wizardAddressKey($record['key'], '198.51.100.99'), 'password', $now + 30);
    assert_same($now + 30, $record['lockdown']);

    // A new address must be refused for passwords during the lock, but may still type a code.
    $fresh = g2ml_wizardAddressKey($record['key'], '192.0.2.200');
    assert_same('lockdown', g2ml_wizardAttemptsAllow($record, $fresh, 'password', $now + 40));
    assert_same('ok', g2ml_wizardAttemptsAllow($record, $fresh, 'code', $now + 40), 'a code can still be typed to lift it');

    // The lock does not end by itself, even after every wrong guess is forgotten (a day later).
    $later = g2ml_wizardAttemptsPrune($record, $now + 90000);
    assert_same(0, count($later['failures']));
    assert_same('lockdown', g2ml_wizardAttemptsAllow($later, $fresh, 'password', $now + 90000));

    // Lifting the lock must let passwords through again.
    $lifted = g2ml_wizardAttemptsLift($record);
    assert_same(0, $lifted['lockdown']);
    assert_same('ok', g2ml_wizardAttemptsAllow($lifted, $fresh, 'password', $now + 40));
});

// Check that old entries are forgotten, later-dated ones count as now, and a damaged record is not trusted.
test('W7a limits: old entries are forgotten, later-dated ones count as now (#408); a damaged record is not trusted', function (): void
{
    $now    = 1800000000;
    $record = g2ml_wizardAttemptsEmpty(str_repeat('c', 64));
    $record['failures'] = array(
        array('t' => $now - 90000, 'a' => 'x', 'k' => 'password'),
        array('t' => $now + 4000, 'a' => 'x', 'k' => 'password'),
        array('t' => $now - 10, 'a' => 'x', 'k' => 'password'),
    );

    // Prune the record; only the old entry must go, and the later-dated entry must go a day later.
    $pruned = g2ml_wizardAttemptsPrune($record, $now);
    assert_same(2, count($pruned['failures']), 'only the old entry is forgotten');
    assert_same($now, $pruned['failures'][0]['t'], 'a later-dated entry counts as made now, so it goes after the usual time (D-137)');
    assert_same(0, count(g2ml_wizardAttemptsPrune($pruned, $now + 86401)['failures']), 'and it is gone a day later');
    assert_same(null, g2ml_wizardAttemptsShape('nonsense'));
    assert_same(null, g2ml_wizardAttemptsShape(array('key' => 'short', 'failures' => array(), 'lockdown' => 0)));
    assert_same(null, g2ml_wizardAttemptsShape(array('key' => str_repeat('d', 64), 'failures' => array(array('t' => 'soon')), 'lockdown' => 0)));
    assert_same(null, g2ml_wizardAttemptsShape(array('key' => str_repeat('d', 64), 'failures' => array(), 'lockdown' => '0')));
    assert_true(is_array(g2ml_wizardAttemptsShape(array('key' => str_repeat('d', 64), 'failures' => array(), 'lockdown' => 0))));
});

/**
 * A record holding wrong passwords, each from a different address, one every
 * $gap seconds, counted one at a time as the wizard counts them (#458).
 *
 * @param  int $number  How many wrong passwords.
 * @param  int $start   When the first was made.
 * @param  int $gap     Seconds between one and the next.
 * @return array<string, mixed>
 */
function g2ml_swa_spread(int $number, int $start, int $gap): array
{
    $record = g2ml_wizardAttemptsEmpty(str_repeat('e', 64)); // Nothing counted yet.

    for ($index = 0; $index < $number; $index++) // Each guess.
    {
        $record = g2ml_wizardAttemptsFail($record, 'address-' . (string) $index, 'password', $start + ($index * $gap)); // Counted.
    }

    return $record; // The record afterwards.
}

// Check that guessing slowly (19 an hour) locks the sign-in at the 60th wrong password in a day (#458).
test('#458 wizard: 19 wrong passwords an hour lock the sign-in at the 60th in a day', function (): void
{
    $now = 1800000000; // A fixed moment.

    // 19 an hour is one every 190 seconds: never 20 within any hour.
    $record = g2ml_swa_spread(59, $now, 190); // One short of the day's limit.
    assert_same(0, $record['lockdown'], '59 are not yet enough');

    $record = g2ml_wizardAttemptsFail($record, 'one-more', 'password', $now + (59 * 190)); // The 60th.
    assert_same($now + (59 * 190), $record['lockdown'], 'the 60th locks');
});

// Check the hour's limit is judged by each entry's time, not only by what has been forgotten (#458).
test('#458 wizard: 20 wrong passwords within an hour still lock, and 20 over longer do not', function (): void
{
    $now = 1800000000; // A fixed moment.

    // Twenty wrong passwords spread over 57 minutes: the twentieth locks the sign-in.
    assert_same($now + 3600, g2ml_swa_spread(20, $now + 3600 - (19 * 180), 180)['lockdown'], '20 within the hour lock');

    // Nineteen at the start of the hour, then one an hour after the first: the first still counts, so this one locks.
    assert_same($now + 3600, g2ml_wizardAttemptsFail(g2ml_swa_spread(19, $now, 1), 'x', 'password', $now + 3600)['lockdown'], 'the first, exactly an hour old, still counts');

    // The first of the nineteen is now over an hour old, so it no longer counts and this one does not lock.
    assert_same(0, g2ml_wizardAttemptsFail(g2ml_swa_spread(19, $now, 1), 'x', 'password', $now + 3620)['lockdown'], 'entries over an hour old do not count towards the hour');
});

// Check that 59 in a day do not lock, and that entries over a day old are forgotten (#458).
test('#458 wizard: 59 wrong passwords in a day do not lock, and they are forgotten after a day', function (): void
{
    $now    = 1800000000; // A fixed moment.
    $record = g2ml_swa_spread(59, $now, 1400); // Spread over nearly 23 hours.

    // Judged by the times of the entries.
    assert_same(0, $record['lockdown'], '59 in a day do not lock');
    assert_same(59, count($record['failures']), 'all of them are still on record');
    assert_same(59, count(g2ml_wizardAttemptsPrune($record, $now + 86400)['failures']), 'the first is kept for a full day');
    assert_same(58, count(g2ml_wizardAttemptsPrune($record, $now + 86401)['failures']), 'and forgotten just after');

    $later = g2ml_wizardAttemptsFail($record, 'x', 'password', $now + 86401); // The first has gone, so this is the 59th.
    assert_same(0, $later['lockdown'], 'a forgotten entry no longer counts');
});

// Check that recovery and install codes are still forgotten after an hour (#458).
test('#458 wizard: wrong codes are forgotten after an hour, wrong passwords after a day', function (): void
{
    $now    = 1800000000; // A fixed moment.
    $record = g2ml_wizardAttemptsEmpty(str_repeat('f', 64)); // Nothing counted yet.

    // Three wrong guesses: two codes (one just over an hour old, one exactly an hour old) and a password just over an hour old.
    $record['failures'] = array(
        array('t' => $now - 3601, 'a' => 'x', 'k' => 'code'),
        array('t' => $now - 3600, 'a' => 'y', 'k' => 'code'),
        array('t' => $now - 3601, 'a' => 'z', 'k' => 'password'),
    );

    // The code just over an hour old is forgotten; the code exactly an hour old and the password are kept.
    assert_same(array('y', 'z'), array_column(g2ml_wizardAttemptsPrune($record, $now)['failures'], 'a'));
});

// Check that a recovery code lifts the day's lock, and the count starts again (#458).
test('#458 wizard: the recovery code lifts the lock set by the day\'s limit', function (): void
{
    $now    = 1800000000; // A fixed moment.
    $record = g2ml_swa_spread(60, $now, 190); // Locked by the day's limit.

    // While the day's lock is on, a password is refused.
    assert_same('lockdown', g2ml_wizardAttemptsAllow($record, 'owner', 'password', $now + 12000));
    assert_same('ok', g2ml_wizardAttemptsAllow($record, 'owner', 'code', $now + 12000), 'a code can still be typed');

    $lifted = g2ml_wizardAttemptsLift($record); // The code was right.
    assert_same('ok', g2ml_wizardAttemptsAllow($lifted, 'owner', 'password', $now + 12000));
    assert_same(0, g2ml_wizardAttemptsFail($lifted, 'owner', 'password', $now + 12000)['lockdown'], 'one mistake does not lock it again');
});

// Check that a record file written before this change still reads, and its entries count (#458).
test('#458 wizard: a record file written by the earlier version still reads and counts', function (): void
{
    $folder = g2ml_swa_folder(); // A throwaway folder.
    $file   = $folder . '/.setup_attempts'; // The record.
    $now    = time(); // Now.

    try
    {
        $entries = array(); // The list of entries, in the shape the earlier version wrote them.

        // Nineteen wrong passwords, each from its own address and made ten seconds ago.
        for ($index = 0; $index < 19; $index++)
        {
            $entries[] = array('t' => $now - 10, 'a' => 'address-' . (string) $index, 'k' => 'password');
        }

        // Write the record the earlier version left: its key, the nineteen passwords and no lock.
        file_put_contents($file, json_encode(array('key' => str_repeat('a', 64), 'failures' => $entries, 'lockdown' => 0)));

        // Reserve the twentieth wrong password: it is still allowed, and counting it sets the lock.
        assert_same('ok', g2ml_wizardAttemptsReserve($file, 'x', 'password', $now));

        // Reading the record now shows the lock, which proves the earlier entries were counted.
        assert_true(g2ml_wizardAttemptsUpdate($file, null, $now)['lockdown'] > 0, 'the old entries counted towards the 20');
    }
    finally
    {
        g2ml_swh_remove($folder);
    }
});

// Check that after the server's clock is put back, later-dated entries count as now and are not kept for longer than a day (#458).
test('#458 wizard: a clock that goes backwards is safe', function (): void
{
    $now    = 1800000000; // A fixed moment.
    $record = g2ml_swa_spread(59, $now, 1400); // 59 over nearly a day.
    $back   = $now - 200000; // The clock is put back over two days.

    // Put the clock back: all 59 entries must still be on record and count as made now.
    $pruned = g2ml_wizardAttemptsPrune($record, $back);
    assert_same(59, count($pruned['failures']), 'none is lost');
    assert_same(array($back), array_values(array_unique(array_column($pruned['failures'], 't'))), 'each counts as made now');
    assert_true(g2ml_wizardAttemptsFail($record, 'x', 'password', $back)['lockdown'] > 0, 'they still count, so the limit holds');
    assert_same(0, count(g2ml_wizardAttemptsPrune($pruned, $back + 86401)['failures']), 'and they go a day later');

    // An entry only slightly ahead keeps its own time and still counts.
    $near = g2ml_swa_spread(19, $now + 60, 0);
    assert_true(g2ml_wizardAttemptsFail($near, 'x', 'password', $now)['lockdown'] > 0);
});

// Check that a guess is counted before it is checked, and that a damaged file locks the sign-in.
test('W7a limits: the file counts a guess before it is checked, and a damaged file locks the sign-in', function (): void
{
    $folder = g2ml_swa_folder();
    $file   = $folder . '/.setup_attempts';
    $now    = time();

    // Make a new record; it must be private to the site.
    try
    {
        $record = g2ml_wizardAttemptsUpdate($file, null, $now);
        assert_true(is_array($record), 'a new record is made');
        assert_same(0600, fileperms($file) & 0777, 'the record is private');

        // Make the key for one test address.
        $address = g2ml_wizardAddressKey($record['key'], '203.0.113.9');

        // Reserve five guesses; each must be allowed.
        for ($index = 0; $index < 5; $index++)
        {
            assert_same('ok', g2ml_wizardAttemptsReserve($file, $address, 'password', $now));
        }

        // The sixth must be refused and must not be counted again.
        assert_same('address', g2ml_wizardAttemptsReserve($file, $address, 'password', $now), 'the sixth is not even checked');
        assert_same(5, count(g2ml_wizardAttemptsUpdate($file, null, $now)['failures']), 'a refused guess is not counted again');

        // Break the file; the sign-in must then be locked.
        file_put_contents($file, '{"broken":');
        $damaged = g2ml_wizardAttemptsUpdate($file, null, $now);
        assert_true(is_array($damaged));
        assert_true($damaged['lockdown'] > 0, 'nobody can tell what a damaged record held, so the sign-in is locked');

        // Put a folder where the file belongs; both calls must refuse.
        unlink($file);
        mkdir($file);
        assert_same(null, g2ml_wizardAttemptsUpdate($file, null, $now), 'a folder in its place refuses');
        assert_same('error', g2ml_wizardAttemptsReserve($file, $address, 'code', $now));
        rmdir($file);

        // Put a link where the file belongs; it must never be followed.
        symlink($folder . '/elsewhere', $file);
        assert_same(null, g2ml_wizardAttemptsUpdate($file, null, $now), 'a planted link is never followed');
        assert_false(file_exists($folder . '/elsewhere'));
        unlink($file);

        // A missing folder must refuse.
        assert_same(null, g2ml_wizardAttemptsUpdate($folder . '/missing/.setup_attempts', null, $now), 'no folder refuses');
    }
    finally
    {
        g2ml_swh_remove($folder);
    }
});

/**
 * Write a small PHP script that loads the rules and runs some code, for a test
 * that needs a second process.
 *
 * @param  string $folder
 * @param  string $code    PHP statements; $argv holds the arguments.
 * @return string  The script's path.
 */
function g2ml_swa_script(string $folder, string $code): string
{
    $rules  = dirname(__DIR__, 2) . '/web/_functions/setup/wizard_access.php';
    $script = $folder . '/child.php';
    file_put_contents($script, "<?php\nrequire " . var_export($rules, true) . ";\n" . $code . "\n");

    return $script;
}

// Check that a write that fails leaves the record as it was.
test('W7a limits: a write that fails leaves the record as it was, never broken', function (): void
{
    if (!g2ml_swh_available())
    {
        echo "  SKIPPED LOUDLY: shell_exec() is not available, so a full disk was not imitated\n";
        return;
    }

    // Make a folder for the record and write a first record.
    $folder = g2ml_swa_folder();
    $file   = $folder . '/records/.setup_attempts';
    mkdir($folder . '/records', 0700);

    // Run the failing write in a separate process.
    try
    {
        $record = g2ml_wizardAttemptsUpdate($file, null, time());
        $before = (string) file_get_contents($file);
        $script = g2ml_swa_script($folder, 'echo "verdict=" . g2ml_wizardAttemptsReserve($argv[1], str_repeat("a", 32), "code", time());');

        // "ulimit -f 0" lets the process make no file bigger than nothing, so every write fails, as on a full disk.
        $command = "trap '' XFSZ; ulimit -f 0; exec " . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($file);
        $output  = (string) shell_exec('sh -c ' . escapeshellarg($command) . ' 2>/dev/null');

        // Nothing must be checked, and the record must be exactly as before with no part-written file left.
        assert_contains('verdict=error', $output, 'nothing is checked when the guess cannot be counted');
        clearstatcache();
        assert_same($before, (string) file_get_contents($file), 'the record is exactly as it was');
        assert_same(array(), glob($folder . '/records/.setup_attempts.tmp-*'), 'no part-written file is left');
        assert_same(0, g2ml_wizardAttemptsUpdate($file, null, time())['lockdown'], 'and so nothing is locked');
    }
    finally
    {
        g2ml_swh_remove($folder);
    }
});

// Check that a change replaces the file whole and that only reading never rewrites it.
test('W7a limits: a change replaces the file whole; only reading never rewrites it', function (): void
{
    $folder = g2ml_swa_folder();
    $file   = $folder . '/.setup_attempts';
    $now    = time();

    // Write an old record and note the file's identity.
    try
    {
        $old = array('key' => str_repeat('a', 64), 'failures' => array(array('t' => $now - 5000, 'a' => 'x', 'k' => 'code')), 'lockdown' => 0);
        file_put_contents($file, json_encode($old));
        clearstatcache();
        $inode = fileinode($file);

        // Reading must not count the old entry and must not replace the file.
        $read = g2ml_wizardAttemptsUpdate($file, null, $now);
        assert_same(0, count($read['failures']), 'the old entry is not counted');
        clearstatcache();
        assert_same($inode, fileinode($file), 'reading does not replace the file');
        assert_same(json_encode($old), (string) file_get_contents($file), 'or change it');

        // Hold the file open, then reserve a guess.
        $held = fopen($file, 'r');
        assert_same('ok', g2ml_wizardAttemptsReserve($file, 'y', 'code', $now));
        clearstatcache();
        assert_not_same($inode, fileinode($file), 'a new file is renamed over the old one');
        assert_same(json_encode($old), stream_get_contents($held), 'somebody reading meanwhile still sees a whole record');
        fclose($held);
        assert_same(0600, fileperms($file) & 0777, 'the new file is private too');
        assert_same(array(), glob($folder . '/.setup_attempts.tmp-*'));
    }
    finally
    {
        g2ml_swh_remove($folder);
    }
});

// Check that a request that read the clock earlier never wipes out later guesses.
test('W7a limits: a request that read the clock a second earlier never wipes out later guesses (#408)', function (): void
{
    $folder  = g2ml_swa_folder();
    $file    = $folder . '/.setup_attempts';
    $now     = time();
    $address = str_repeat('a', 32);

    try
    {
        // Five requests that read the clock at $now + 1 get the lock first...
        for ($index = 0; $index < 5; $index++)
        {
            assert_same('ok', g2ml_wizardAttemptsReserve($file, $address, 'password', $now + 1));
        }

        // ...then one that read the clock a second earlier, at $now, gets its turn.
        assert_same('address', g2ml_wizardAttemptsReserve($file, $address, 'password', $now), 'the five later-dated guesses still count');
        assert_same(5, count(g2ml_wizardAttemptsUpdate($file, null, $now + 1)['failures']), 'and none of them was lost from the file');
        assert_same('address', g2ml_wizardAttemptsReserve($file, $address, 'password', $now + 1), 'so the limit still holds afterwards');

        // The same for codes, which have a limit of ten, and for the hourly lock on passwords.
        for ($index = 0; $index < 10; $index++)
        {
            assert_same('ok', g2ml_wizardAttemptsReserve($file, $address, 'code', $now + 1));
        }

        // Codes must be limited in the same way.
        assert_same('address', g2ml_wizardAttemptsReserve($file, $address, 'code', $now), 'codes too');

        // Fifteen more addresses each use up a password guess.
        for ($index = 0; $index < 15; $index++)
        {
            assert_same('ok', g2ml_wizardAttemptsReserve($file, str_repeat('b', 31) . dechex($index), 'password', $now + 1));
        }

        // The sign-in must now be locked and every guess must still be on record.
        $after = g2ml_wizardAttemptsUpdate($file, null, $now);
        assert_true($after['lockdown'] > 0, 'twenty wrong passwords lock the sign-in even when read by an earlier clock');
        assert_same(30, count($after['failures']), 'every guess is still on record');
    }
    finally
    {
        g2ml_swh_remove($folder);
    }
});

// Check that after the clock is put back, an address at its limit waits the usual time and no longer.
test('W7a limits: after the clock is put back, an address at its limit waits the usual time and no longer (#408)', function (): void
{
    $folder  = g2ml_swa_folder();
    $file    = $folder . '/.setup_attempts';
    $now     = time();
    $address = str_repeat('a', 32);

    // Use up the limit, then go back an hour and check the wait is the usual one.
    try
    {
        for ($index = 0; $index < 5; $index++)
        {
            assert_same('ok', g2ml_wizardAttemptsReserve($file, $address, 'password', $now));
        }

        // The clock goes back an hour. The refused try must record the reset times.
        $back = $now - 3600;
        assert_same('address', g2ml_wizardAttemptsReserve($file, $address, 'password', $back), 'still at the limit');
        assert_same('ok', g2ml_wizardAttemptsReserve($file, $address, 'password', $back + 901), 'allowed after the usual quarter hour');

        // A request that is only a little behind leaves newer times alone.
        $record = g2ml_wizardAttemptsEmpty(str_repeat('c', 64));
        $record['failures'] = array(array('t' => $now + 60, 'a' => 'x', 'k' => 'password'));
        assert_same($now + 60, g2ml_wizardAttemptsPrune($record, $now)['failures'][0]['t']);
    }
    finally
    {
        g2ml_swh_remove($folder);
    }
});

// Check that forty guesses sent at the same moment get exactly five checks.
test('W7a limits: forty guesses sent at the same moment get exactly five checks, even as the file is first made', function (): void
{
    if (!function_exists('proc_open'))
    {
        echo "  SKIPPED LOUDLY: proc_open() is not available, so requests were not run side by side\n";
        return;
    }

    // Make a folder and a file name for the shared record.
    $folder = g2ml_swa_folder();
    $file   = $folder . '/.setup_attempts';

    // Start forty child processes three times over and count their answers.
    try
    {
        $script = g2ml_swa_script($folder, 'while (microtime(true) < (float) $argv[2]) { usleep(200); }' . "\n"
            . '$record = g2ml_wizardAttemptsUpdate($argv[1], null, time());' . "\n"
            . 'if ($record === null) { echo "unreadable"; exit; }' . "\n"
            . 'if ($record["lockdown"] !== 0) { echo "locked"; exit; }' . "\n"
            . 'echo g2ml_wizardAttemptsReserve($argv[1], str_repeat("a", 32), "password", time() + (int) $argv[3]);');

        // Every other request behaves as if it read the clock a second later,
        // which is what happens when requests straddle the turn of a second
        // (#408): the earlier-dated ones must still count the later-dated guesses.
        for ($round = 0; $round < 3; $round++)
        {
            if (file_exists($file))
            {
                unlink($file);
            }

            // Choose a start moment a little ahead so all forty begin together.
            $start     = sprintf('%.6F', microtime(true) + 1.5);
            $processes = array();
            $outputs   = array();

            // Start the forty processes.
            for ($index = 0; $index < 40; $index++)
            {
                $pipes       = array();
                $processes[] = proc_open(array(PHP_BINARY, $script, $file, $start, (string) ($index % 2)), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
                $outputs[]   = $pipes;
            }

            // Count each kind of answer.
            $counts = array();

            // Read each process's answer.
            foreach ($processes as $index => $process)
            {
                $answer = (string) stream_get_contents($outputs[$index][1]);
                fclose($outputs[$index][1]);
                fclose($outputs[$index][2]);
                proc_close($process);

                // Start the count for a new kind of answer.
                if (!isset($counts[$answer]))
                {
                    $counts[$answer] = 0;
                }

                // Add this answer to the count.
                $counts[$answer] = $counts[$answer] + 1;
            }

            // There must be exactly five checks and thirty-five refusals every round.
            ksort($counts);
            assert_same(array('address' => 35, 'ok' => 5), $counts, 'round ' . (string) $round . ', answers ' . json_encode($counts));
        }
    }
    finally
    {
        g2ml_swh_remove($folder);
    }
});

// ============================================================================
// Old session files
// ============================================================================

// Check that session files older than the idle time are deleted, and nothing else is.
test('W7a session: session files older than the idle time are deleted, and nothing else is', function (): void
{
    $folder = g2ml_swa_folder();
    $now    = time();

    // Make files of different ages, then sweep.
    try
    {
        foreach (array('sess_old' => 1801, 'sess_mine' => 5000, 'sess_fresh' => 1700, 'keep.txt' => 5000, 'target' => 5000) as $name => $age)
        {
            file_put_contents($folder . '/' . $name, 'x');
            touch($folder . '/' . $name, $now - $age);
        }

        // Add a link that must be left alone.
        symlink($folder . '/target', $folder . '/sess_link');

        // Sweep the folder for old files, except this request's own.
        g2ml_wizardSessionSweep($folder, $now, 'mine');
        clearstatcache();

        // Only the old file must be gone.
        assert_false(file_exists($folder . '/sess_old'));
        assert_true(file_exists($folder . '/sess_mine'), 'this request\'s own file is left, so its end is reported');
        assert_true(file_exists($folder . '/sess_fresh'));
        assert_true(file_exists($folder . '/keep.txt'));
        assert_true(file_exists($folder . '/target'));
        assert_true(is_link($folder . '/sess_link'), 'a link is left alone');
    }
    finally
    {
        g2ml_swh_remove($folder);
    }
});

// Check that a visit to the page removes session files that have run out.
test('W7a page: a visit removes session files that have run out', function (): void
{
    if (!g2ml_swh_available())
    {
        echo "  SKIPPED LOUDLY: shell_exec() is not available, so the page was not run\n";
        return;
    }

    // Make a copy of the folder layout to run the page in.
    $copy = g2ml_swh_make();

    // Visit once, age the session file, then visit again.
    try
    {
        $first    = g2ml_swh_request($copy);
        $sessions = $copy['root'] . '/_sessions/setup';
        $stale    = $sessions . '/sess_' . $first['session'];
        assert_true(is_file($stale), 'the session file is in the copy\'s own folder');
        touch($stale, time() - 7200);

        // The second visit must delete the aged file.
        g2ml_swh_request($copy);
        clearstatcache();
        assert_false(file_exists($stale));
    }
    finally
    {
        g2ml_swh_remove($copy['base']);
    }
});

// ============================================================================
// The install and recovery codes
// ============================================================================

// Check that the install code is made once, privately, and compared exactly.
test('W7a codes: the install code is made once, privately, and compared exactly', function (): void
{
    $folder = g2ml_swa_folder();
    $file   = $folder . '/.install_token';

    // With no file, nothing matches and no file is made.
    try
    {
        assert_false(g2ml_wizardInstallTokenMatches($file, str_repeat('a', 64)), 'no file, no match (and no file is made)');
        assert_false(file_exists($file));

        // Making the code must give a private file with a code of the right shape.
        assert_true(g2ml_wizardInstallTokenEnsure($file));
        assert_same(0600, fileperms($file) & 0777);
        $code = trim((string) file_get_contents($file));
        assert_true(g2ml_wizardCodeShapeOk($code));

        // Making it again must not replace it.
        assert_true(g2ml_wizardInstallTokenEnsure($file));
        assert_same($code, trim((string) file_get_contents($file)), 'never replaced once made');

        // The right code must match even with spaces and capitals, but short or empty ones must not.
        assert_true(g2ml_wizardInstallTokenMatches($file, $code));
        assert_true(g2ml_wizardInstallTokenMatches($file, '  ' . strtoupper($code) . "\n"), 'spaces and capitals are forgiven');
        assert_false(g2ml_wizardInstallTokenMatches($file, substr($code, 0, 63)));
        assert_false(g2ml_wizardInstallTokenMatches($file, ''));
        assert_false(g2ml_wizardInstallTokenMatches($file, array($code)));
        assert_false(g2ml_wizardInstallTokenMatches($file, str_repeat('0', 64)));

        // A file that is not a code must never match.
        file_put_contents($file, 'short');
        assert_false(g2ml_wizardInstallTokenMatches($file, 'short'), 'a file that is not a code never matches');
        assert_false(g2ml_wizardInstallTokenEnsure($file));
        unlink($file);

        // A planted link must never be written through.
        symlink($folder . '/target', $file);
        assert_false(g2ml_wizardInstallTokenEnsure($file), 'a planted link is never written through');
        assert_false(file_exists($folder . '/target'));
    }
    finally
    {
        g2ml_swh_remove($folder);
    }
});

// Check that a recovery code is made only when none is working, works once, and lasts 60 minutes.
test('W7a codes: a recovery code is made only when none is working, works once, for 60 minutes', function (): void
{
    $folder = g2ml_swa_folder();
    $file   = $folder . '/.setup_recovery_token';
    $now    = time();

    // Make a code and check it is private.
    try
    {
        assert_same('made', g2ml_wizardRecoveryMake($file, $now));
        assert_same(0600, fileperms($file) & 0777);
        $first = g2ml_wizardRecoveryParse((string) file_get_contents($file));
        assert_true(is_array($first));

        // Making another while one exists must not replace it.
        assert_same('exists', g2ml_wizardRecoveryMake($file, $now + 60), 'nobody can keep replacing it while the owner reads it');
        assert_same($first['code'], g2ml_wizardRecoveryParse((string) file_get_contents($file))['code']);

        // A wrong guess must be refused without destroying the code.
        assert_false(g2ml_wizardRecoveryUse($file, str_repeat('f', 64), $now), 'a wrong guess is refused...');
        assert_true(file_exists($file), '...and does not destroy the code');
        assert_false(g2ml_wizardRecoveryUse($file, 'not a code', $now));

        // A code that is too old must be refused; a good one works once and is gone.
        assert_false(g2ml_wizardRecoveryUse($file, $first['code'], $now + 3601), 'too old');
        assert_true(g2ml_wizardRecoveryUse($file, $first['code'], $now + 10));
        assert_false(file_exists($file), 'used once, gone');
        assert_false(g2ml_wizardRecoveryUse($file, $first['code'], $now + 11), 'never twice');
        assert_same(array(), glob($folder . '/.setup_recovery_token.used-*'), 'the claimed copy is removed too');

        // After that, a new one can be made, and an old one is replaced.
        assert_same('made', g2ml_wizardRecoveryMake($file, $now));
        $second = g2ml_wizardRecoveryParse((string) file_get_contents($file));
        assert_same('made', g2ml_wizardRecoveryMake($file, $now + 3601), 'an old one is replaced');
        assert_not_same($second['code'], g2ml_wizardRecoveryParse((string) file_get_contents($file))['code']);

        // A code from the future is not trusted, and is replaced.
        file_put_contents($file, json_encode(array('code' => str_repeat('e', 64), 'made' => $now + 500)));
        assert_false(g2ml_wizardRecoveryUse($file, str_repeat('e', 64), $now));
        assert_same('made', g2ml_wizardRecoveryMake($file, $now));

        // A planted link must never be followed.
        unlink($file);
        symlink($folder . '/target', $file);
        assert_same('failed', g2ml_wizardRecoveryMake($file, $now), 'a planted link is never followed');
        assert_false(file_exists($folder . '/target'));
    }
    finally
    {
        g2ml_swh_remove($folder);
    }
});

// Check that a new private file is never written through something already there.
test('W7a codes: a new private file is never written through something already there', function (): void
{
    $folder = g2ml_swa_folder();

    // A first write must work, a second must not, and missing folders or folders as files must fail.
    try
    {
        assert_true(g2ml_wizardWriteNewFile($folder . '/one', 'x'));
        assert_false(g2ml_wizardWriteNewFile($folder . '/one', 'y'));
        assert_same('x', file_get_contents($folder . '/one'));
        assert_false(g2ml_wizardWriteNewFile($folder . '/none/one', 'x'));
        assert_same(null, g2ml_wizardReadFile($folder . '/missing'));
        assert_same(null, g2ml_wizardReadFile($folder));
    }
    finally
    {
        g2ml_swh_remove($folder);
    }
});

// Check that a missing credentials file means nothing installed and that a link or folder in its place is unreadable.
test('W7a database: no credentials file means nothing installed; a link or folder in its place is unreadable', function (): void
{
    $folder = g2ml_swa_folder();

    // With no file, the state must be none.
    try
    {
        assert_same('none', g2ml_wizardCredentials($folder . '/auth_creds.php')['state']);
        mkdir($folder . '/auth_creds.php');
        assert_same('unreadable', g2ml_wizardCredentials($folder . '/auth_creds.php')['state']);
        rmdir($folder . '/auth_creds.php');
        symlink($folder . '/elsewhere.php', $folder . '/auth_creds.php');
        assert_same('unreadable', g2ml_wizardCredentials($folder . '/auth_creds.php')['state']);
        assert_same(null, g2ml_wizardConnect(array('state' => 'unreadable')));
        assert_same(null, g2ml_wizardConnect(array()));
    }
    finally
    {
        g2ml_swh_remove($folder);
    }
});

// ============================================================================
// The page's source: what a child process cannot show (headers)
// ============================================================================

// Check that the page sends strict headers, uses no shorthand and shows nothing before the checks.
test('W7a page: strict headers, no shorthand, and nothing on screen before the checks', function (): void
{
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/Go2My.Link/_admin/public_html/setup/index.php');

    // The page must hold each strict header.
    assert_contains("frame-ancestors 'none'", $source);
    assert_contains("default-src 'none'", $source);
    assert_contains("form-action 'self'", $source);
    assert_contains('Cache-Control: no-store, private', $source);
    assert_contains('X-Robots-Tag: noindex, nofollow', $source);
    assert_contains('Referrer-Policy: no-referrer', $source);
    assert_same(0, preg_match('/(require|include)[^;]*(page_init|_includes)/', $source), 'the wizard must not load page_init.php: it must work while the database is broken');

    // The folder's own .htaccess sends the same strict headers, because the dashboard's .htaccess one folder up
    // sets a looser policy and SAMEORIGIN framing with "Header set", which can replace what the page sends.
    $htaccess = (string) file_get_contents(dirname(__DIR__, 2) . '/web/Go2My.Link/_admin/public_html/setup/.htaccess');
    assert_contains("Header set Content-Security-Policy \"default-src 'none'; style-src 'self'; img-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'\"", $htaccess);
    assert_contains("header(\"Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'\");", $source, 'the page and the folder send the same policy');
    assert_contains('Header set X-Frame-Options "DENY"', $htaccess);
    assert_contains('Header set Cache-Control "no-store, private"', $htaccess);
    assert_false(strpos($htaccess, 'RewriteEngine') !== false, 'no rewrite rules here, so the dashboard\'s HTTPS redirect still applies');
    assert_contains('<link rel="stylesheet" href="setup.css">', $source);
    $sheet = (string) file_get_contents(dirname(__DIR__, 2) . '/web/Go2My.Link/_admin/public_html/setup/setup.css');
    assert_contains('@media (prefers-color-scheme: dark)', $sheet, 'follows a dark device');
    assert_contains('@media (prefers-contrast: more)', $sheet, 'follows a device asking for more contrast (#354)');
    assert_contains('@media (forced-colors: active)', $sheet, 'keeps edges in a Windows high-contrast theme');
    assert_contains('outline: 3px solid var(--accent);', $sheet, 'a visible focus outline');
    assert_false(strpos($source, '<style') !== false, 'no inline style: the policy allows only the folder\'s own file');

    // The refusal comes before the session starts, so a refused request gets no cookie.
    assert_true(strpos($source, "if (\$g2mlSetupMode === 'refused')") < strpos($source, 'g2ml_wizardSessionStart('));

    // Neither file may use the banned shorthand.
    foreach (array($source, (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/setup/wizard_access.php')) as $code)
    {
        assert_false(strpos($code, '??') !== false, 'no ?? (D-053)');
        assert_same(0, preg_match('/\bmatch\s*\(/', $code), 'no match (D-053)');
        assert_same(0, preg_match('/<\?=/', $code), 'no short echo');
    }
});

// ============================================================================
// The page, run as a browser would use it
// ============================================================================

// Check that plain HTTP, a test folder, a test address and an odd method are refused without a session.
test('W7a page: plain HTTP, a test folder, a test address and an odd method are refused without a session', function (): void
{
    if (!g2ml_swh_available())
    {
        echo "  SKIPPED LOUDLY: shell_exec() is not available, so the page was not run\n";
        return;
    }

    // Make a copy of the folder layout to run the page in.
    $copy = g2ml_swh_make();

    // Plain HTTP must be refused with a message that mentions https.
    try
    {
        $plain = g2ml_swh_request($copy, 'GET', array(), '', array('HTTPS' => 'off'));
        assert_same(403, $plain['status']);
        assert_contains('https://', $plain['body']);
        assert_same('', $plain['session'], 'no session for a refused request');
        assert_false(file_exists($copy['auth'] . '/.setup_attempts'), 'nothing is written over plain HTTP');
        assert_false(file_exists($copy['auth'] . '/.install_token'));

        // A test address must be refused and no session must be made.
        $address = g2ml_swh_request($copy, 'GET', array(), '', array('HTTP_HOST' => 'admin.alpha.go2my.link'));
        assert_same(403, $address['status']);
        assert_contains('test copy', $address['body']);
        assert_same('', $address['session']);
        assert_false(file_exists($copy['auth'] . '/.install_token'), 'no install code is made on a test copy');

        // An odd method must be refused with 405.
        $method = g2ml_swh_request($copy, 'PUT');
        assert_same(405, $method['status']);
    }
    finally
    {
        g2ml_swh_remove($copy['base']);
    }

    // Make a copy that counts as a test copy.
    $alpha = g2ml_swh_make('alpha');

    // A test copy must be refused and no install code made.
    try
    {
        $refused = g2ml_swh_request($alpha);
        assert_same(403, $refused['status']);
        assert_contains('test copy', $refused['body']);
        assert_false(file_exists($alpha['auth'] . '/.install_token'));

        // The recovery route is refused on a test copy too.
        file_put_contents($alpha['auth'] . '/.installed', "installed\n");
        assert_same(403, g2ml_swh_request($alpha)['status']);
    }
    finally
    {
        g2ml_swh_remove($alpha['base']);
    }
});

// Check that files the check cannot use refuse the whole wizard.
test('W7a page: files the check cannot use refuse the whole wizard', function (): void
{
    if (!g2ml_swh_available())
    {
        echo "  SKIPPED LOUDLY: shell_exec() is not available, so the page was not run\n";
        return;
    }

    // Make a copy of the folder layout to run the page in.
    $copy = g2ml_swh_make();

    // With a folder where the attempts file belongs, the page must refuse without naming any file.
    try
    {
        mkdir($copy['auth'] . '/.setup_attempts');
        $refused = g2ml_swh_request($copy);
        assert_same(503, $refused['status']);
        assert_false(strpos($refused['body'], '_auth_keys') !== false, 'the refusal names no file');
        assert_contains('<h1>The setup wizard is not available</h1>', $refused['body']);
        assert_same('', $refused['session']);
        rmdir($copy['auth'] . '/.setup_attempts');

        // A credentials file that cannot be loaded is "unreadable": recovery, never the install code.
        file_put_contents($copy['auth'] . '/auth_creds.php', "<?php\nthrow new RuntimeException('broken');\n");
        $broken = g2ml_swh_request($copy);
        assert_same(200, $broken['status']);
        assert_contains('Recover the setup wizard', $broken['body']);
        assert_false(file_exists($copy['auth'] . '/.install_token'));
    }
    finally
    {
        g2ml_swh_remove($copy['base']);
    }
});

// Check that the install code lets a new site in and that wrong codes, missing form codes and too many tries do not.
test('W7a page: the install code lets a new site in; a wrong code, a missing CSRF code and too many tries do not', function (): void
{
    if (!g2ml_swh_available())
    {
        echo "  SKIPPED LOUDLY: shell_exec() is not available, so the page was not run\n";
        return;
    }

    // Make a copy of the folder layout to run the page in.
    $copy = g2ml_swh_make();

    // Open the page; it must offer the install form and make a private code that is never shown.
    try
    {
        $page = g2ml_swh_request($copy);
        assert_same(200, $page['status']);
        assert_contains('<h1>Install Go2My.Link</h1>', $page['body']);
        assert_contains('autocomplete="one-time-code"', $page['body']);
        assert_true(is_file($copy['auth'] . '/.install_token'), 'the code file is made for the owner to read');
        assert_same(0600, fileperms($copy['auth'] . '/.install_token') & 0777);
        $code = trim((string) file_get_contents($copy['auth'] . '/.install_token'));
        assert_false(strpos($page['body'], $code) !== false, 'the code is never shown');

        // The right code without the form code must do nothing.
        $noCsrf = g2ml_swh_request($copy, 'POST', array('action' => 'install_code', 'code' => $code), $page['session']);
        assert_same(400, $noCsrf['status'], 'the right code without the CSRF code does nothing');
        assert_false(strpos($noCsrf['body'], 'You are in') !== false);

        // A form from another site must do nothing.
        $foreign = g2ml_swh_request($copy, 'POST', array('action' => 'install_code', 'code' => $code, '_csrf' => g2ml_swh_csrf($page['body'])), $page['session'], array('HTTP_ORIGIN' => 'https://evil.example'));
        assert_same(400, $foreign['status'], 'a form from another site does nothing');

        // The sign-in form must not exist on a new site.
        $wrongAction = g2ml_swh_submit($copy, $page['session'], array('action' => 'sign_in', 'login' => 'a', 'password' => 'b'));
        assert_same(400, $wrongAction['status'], 'a new site has no sign-in');

        // Keep the session number for the guesses.
        $session = $page['session'];

        // Ten wrong codes must each be refused.
        for ($index = 0; $index < 10; $index++)
        {
            $wrong = g2ml_swh_submit($copy, $session, array('action' => 'install_code', 'code' => str_repeat('0', 64)));
            assert_same(401, $wrong['status']);
            $session = $wrong['session'];
        }

        // After ten wrong codes, even the right one must wait.
        $limited = g2ml_swh_submit($copy, $session, array('action' => 'install_code', 'code' => $code));
        assert_same(429, $limited['status'], 'after ten wrong codes even the right one waits');

        // Another connection must not be held up.
        $other = g2ml_swh_submit($copy, '', array('action' => 'install_code', 'code' => $code), array('REMOTE_ADDR' => '203.0.113.77'));
        assert_same(303, $other['status'], 'another connection is not held up');
        assert_not_same('', $other['session']);

        // The new session must be inside the wizard.
        $inside = g2ml_swh_request($copy, 'GET', array(), $other['session'], array('REMOTE_ADDR' => '203.0.113.77'));
        assert_same(200, $inside['status']);
        assert_contains('You are in the setup wizard', $inside['body']);
        assert_contains('install code', $inside['body']);

        // Sending the code again must do nothing.
        $twice = g2ml_swh_submit($copy, $other['session'], array('action' => 'install_code', 'code' => $code), array('REMOTE_ADDR' => '203.0.113.77'));
        assert_same(400, $twice['status'], 'already in');

        // Once installed (the lock file appears), the install session ends at once.
        file_put_contents($copy['auth'] . '/.installed', "installed\n");
        $after = g2ml_swh_request($copy, 'GET', array(), $other['session'], array('REMOTE_ADDR' => '203.0.113.77'));
        assert_contains('Your setup session has ended', $after['body']);
        assert_contains('Recover the setup wizard', $after['body']);

        // On an installed site the install code must do nothing.
        $out = g2ml_swh_submit($copy, $other['session'], array('action' => 'install_code', 'code' => $code), array('REMOTE_ADDR' => '203.0.113.77'));
        assert_same(400, $out['status'], 'the install code does nothing on an installed site');
    }
    finally
    {
        g2ml_swh_remove($copy['base']);
    }
});

// Check that the session number changes when access is granted, and that signing out ends it.
test('W7a page: the session number changes when access is granted, and signing out ends it', function (): void
{
    if (!g2ml_swh_available())
    {
        echo "  SKIPPED LOUDLY: shell_exec() is not available, so the page was not run\n";
        return;
    }

    // Make a copy of the folder layout to run the page in.
    $copy = g2ml_swh_make();

    // Open the page and read the install code.
    try
    {
        $page = g2ml_swh_request($copy);
        $code = trim((string) file_get_contents($copy['auth'] . '/.install_token'));
        $in   = g2ml_swh_request($copy, 'POST', array('action' => 'install_code', 'code' => $code, '_csrf' => g2ml_swh_csrf($page['body'])), $page['session']);

        // Entering the code must give a new session number.
        assert_same(303, $in['status']);
        assert_not_same($page['session'], $in['session'], 'a number planted before is worthless after (session fixation)');

        // The old session number must give nothing.
        $old = g2ml_swh_request($copy, 'GET', array(), $page['session']);
        assert_false(strpos($old['body'], 'You are in') !== false, 'the old number gives nothing');

        // Signing out must end the session and return to the install page.
        $out = g2ml_swh_submit($copy, $in['session'], array('action' => 'sign_out'));
        assert_same(303, $out['status']);
        $after = g2ml_swh_request($copy, 'GET', array(), $out['session']);
        assert_contains('You have left the setup wizard', $after['body']);
        assert_contains('<h1>Install Go2My.Link</h1>', $after['body']);
    }
    finally
    {
        g2ml_swh_remove($copy['base']);
    }
});

// Check that an installed site nobody can sign in to is recovered with a one-time code.
test('W7a page: an installed site nobody can sign in to is recovered with a one-time code', function (): void
{
    if (!g2ml_swh_available())
    {
        echo "  SKIPPED LOUDLY: shell_exec() is not available, so the page was not run\n";
        return;
    }

    // Make a copy of the folder layout to run the page in.
    $copy = g2ml_swh_make();

    // Mark the site as installed, then open the page.
    try
    {
        file_put_contents($copy['auth'] . '/.installed', "installed\n");

        // The page must offer recovery and make no install code.
        $page = g2ml_swh_request($copy);
        assert_same(200, $page['status']);
        assert_contains('<h1>Recover the setup wizard</h1>', $page['body']);
        assert_false(file_exists($copy['auth'] . '/.install_token'), 'an installed site never makes an install code');
        assert_false(file_exists($copy['auth'] . '/.setup_recovery_token'), 'no code until somebody asks');

        // Making a recovery code without the form code must do nothing.
        $noCsrf = g2ml_swh_request($copy, 'POST', array('action' => 'recovery_make'), $page['session']);
        assert_same(400, $noCsrf['status']);
        assert_false(file_exists($copy['auth'] . '/.setup_recovery_token'), 'nothing is made without the CSRF code');

        // Make a recovery code with the form code.
        $made = g2ml_swh_submit($copy, $page['session'], array('action' => 'recovery_make'));
        assert_same(303, $made['status']);
        $code = g2ml_wizardRecoveryParse((string) file_get_contents($copy['auth'] . '/.setup_recovery_token'))['code'];

        // Asking again must not replace it, and the page must say it is waiting.
        $again = g2ml_swh_submit($copy, $made['session'], array('action' => 'recovery_make'));
        $shown = g2ml_swh_request($copy, 'GET', array(), $again['session']);
        assert_contains('still waiting on the server', $shown['body']);
        assert_same($code, g2ml_wizardRecoveryParse((string) file_get_contents($copy['auth'] . '/.setup_recovery_token'))['code']);

        // The install form must do nothing here.
        $installCode = g2ml_swh_submit($copy, $again['session'], array('action' => 'install_code', 'code' => $code));
        assert_same(400, $installCode['status'], 'the install form does nothing here');

        // A wrong recovery code must be refused and must not destroy the right one.
        $wrong = g2ml_swh_submit($copy, $again['session'], array('action' => 'recovery_use', 'code' => str_repeat('1', 64)));
        assert_same(401, $wrong['status']);
        assert_true(file_exists($copy['auth'] . '/.setup_recovery_token'), 'a wrong guess does not destroy the code');

        // The right code must let the person in once.
        $in = g2ml_swh_submit($copy, $wrong['session'], array('action' => 'recovery_use', 'code' => $code));
        assert_same(303, $in['status']);
        assert_false(file_exists($copy['auth'] . '/.setup_recovery_token'), 'used once');
        $inside = g2ml_swh_request($copy, 'GET', array(), $in['session']);
        assert_contains('You came in with a recovery code', $inside['body']);

        // The same code must never work a second time.
        $other = g2ml_swh_submit($copy, '', array('action' => 'recovery_use', 'code' => $code), array('REMOTE_ADDR' => '203.0.113.88'));
        assert_same(401, $other['status'], 'the same code never works twice');
    }
    finally
    {
        g2ml_swh_remove($copy['base']);
    }
});

// Check the session a code gives when the sign-in page's "restore an administrator" link was used.
test('#456 session: a restore session lasts while the site is installed, and allows restoring', function (): void
{
    require_once dirname(__DIR__, 2) . '/web/_functions/setup/restore_screens.php';

    // A restore session made just now.
    $now     = 1800000000;
    $session = array('mode' => 'restore', 'user_uid' => 0, 'granted_at' => $now, 'last_at' => $now);

    // The mode exists.
    assert_true(in_array('restore', g2ml_wizardSessionModes(), true));
    assert_same('', g2ml_wizardSessionCheck($session, $now, 'signin'), 'a working site');
    assert_same('', g2ml_wizardSessionCheck($session, $now, 'unlock'), 'the sign-in has been locked meanwhile');
    assert_same('', g2ml_wizardSessionCheck($session, $now, 'recovery'), 'the last administrator has been switched off meanwhile');
    assert_same('mode_changed', g2ml_wizardSessionCheck($session, $now, 'install'));
    assert_same('mode_changed', g2ml_wizardSessionCheck($session, $now, 'refused'));

    // Only sessions opened with a code from the server may restore.
    assert_true(g2ml_restoreAllowedMode('restore'));
    assert_true(g2ml_restoreAllowedMode('recovery'));
    assert_true(g2ml_restoreAllowedMode('unlocked'));
    assert_false(g2ml_restoreAllowedMode('signin'));
    assert_false(g2ml_restoreAllowedMode('install'));
});

// Check that the address beside each account shows only its first letters.
test('#456 restore: e-mail addresses are partly hidden', function (): void
{
    require_once dirname(__DIR__, 2) . '/web/_functions/setup/restore_screens.php';

    // Invented addresses and what is shown of them.
    assert_same('b***@e***.com', g2ml_restoreMaskEmail('boss-person@example.com'));
    assert_same('a***@o***.uk', g2ml_restoreMaskEmail('a@office.co.uk'));
    assert_same('x***@l***', g2ml_restoreMaskEmail('x@localhost'));
    assert_same('***', g2ml_restoreMaskEmail('not an address'));
    assert_same('***', g2ml_restoreMaskEmail('@example.com'));
    assert_same('***', g2ml_restoreMaskEmail('someone@'));
});

// Test: wrong codes from very many addresses (#456).
test('#456 wizard: stored wrong codes have an overall limit that never keeps anybody out', function (): void
{
    $record = g2ml_wizardAttemptsEmpty(str_repeat('ab', 32));
    $now    = 1800000000;

    // Some wrong passwords, which a flood of codes must not push out.
    for ($number = 0; $number < 3; $number = $number + 1)
    {
        $record = g2ml_wizardAttemptsFail($record, 'password-address', 'password', $now);
    }

    // A wrong code from each of many addresses.
    for ($number = 0; $number < 2000; $number = $number + 1)
    {
        $record = g2ml_wizardAttemptsFail($record, 'stranger-' . $number, 'code', $now);
    }

    // The passwords and the newest codes are what is left.
    assert_same(G2ML_WIZARD_STORED_CODES + 3, count($record['failures']));
    assert_same('stranger-1999', $record['failures'][count($record['failures']) - 1]['a'], 'the newest are kept');
    assert_same('ok', g2ml_wizardAttemptsAllow($record, 'owner', 'code', $now), 'the owner is not locked out');
});
