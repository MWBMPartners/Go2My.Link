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
 * 🧪 Integration tests — how people sign in on each test site (#158)
 * ============================================================================
 *
 * Owner decisions D-057, D-072 and D-111, with real requests to the temporary
 * copy of the site that tests/integration/debug_access_test.php sets up. That
 * copy is marked "live" while go2my.link's side is asked, and unmarked (so a
 * test address gates it) while a test site's side is asked, as in
 * tests/integration/test_gate_test.php.
 *
 * Covered: reading the choice (unknown and unreadable count as "stay"); a
 * signed-in person on a test copy is never sent to the live site; "shared"
 * (one press, form token, sign-out on go2my.link ends the test sign-in);
 * "live" (password sign-in with a one-time code, straight back; signing out of
 * the test site leaves go2my.link signed in); every refusal (not named, choice
 * "stay" or unreadable, wrong test site, wrong address, used again, expired,
 * forged form token, ?copy= naming somewhere else, an account told to set a
 * new password); the Terms check; the gate's own password form refused; and
 * the staff page with its "I understand" box.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #158
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

if (!isset($db) || !($db instanceof mysqli)) // No database to test against.
{
    return; // Skip the file.
}

if (!function_exists('g2mlGateTest_request')) // The shared helpers are there.
{
    require_once __DIR__ . '/test_gate_test.php'; // Load them.
}

/**
 * Set a test site's sign-in choice in the database, or remove it (null).
 *
 * @param  mysqli      $db    The test database.
 * @param  string      $copy  'alpha', 'beta' or 'rc'.
 * @param  string|null $mode  The value to store, or null for no row at all.
 * @return void
 */
function g2mlSignInTest_setMode(mysqli $db, string $copy, ?string $mode): void
{
    $name = 'auth.test_signin.' . $copy; // The setting.

    $statement = $db->prepare("DELETE FROM `tblSettings` WHERE `settingID` = ? AND `settingScope` IN ('System', 'Default')"); // Any row it has.
    $statement->bind_param('s', $name); // Which.
    $statement->execute(); // Removed.
    $statement->close(); // Done.

    if ($mode === null) // No row wanted.
    {
        return; // Done.
    }

    $statement = $db->prepare("INSERT INTO `tblSettings` (`settingID`, `settingScope`, `settingScopeRef`, `settingValue`, `settingDefault`, `settingDataType`, `isSensitive`, `isEditable`) VALUES (?, 'System', NULL, ?, 'stay', 'string', 0, 1)"); // The new row.
    $statement->bind_param('ss', $name, $mode); // Its values.
    $statement->execute(); // Added.
    $statement->close(); // Done.
}

/**
 * Put every test site back to "stay" and the copy back to unmarked.
 *
 * @param  mysqli $db  The test database.
 * @return void
 */
function g2mlSignInTest_reset(mysqli $db): void
{
    foreach (['alpha', 'beta', 'rc'] as $copy) // Each test site.
    {
        g2mlSignInTest_setMode($db, $copy, 'stay'); // The default.
    }

    g2mlGateTest_mark(''); // Unmarked.
}

/**
 * Ask go2my.link (the copy marked live) for a page, with the live cookie.
 *
 * @param  string                $path    Path and query.
 * @param  string                $sid     The live session number, or ''.
 * @param  array<string, string> $post    Form fields; a POST when not empty.
 * @return array{status: int, headers: string, body: string}
 */
function g2mlSignInTest_live(string $path, string $sid, array $post = []): array
{
    g2mlGateTest_mark('live'); // The live copy.
    $cookie = ''; // No cookie unless signed in.

    if ($sid !== '') // Signed in.
    {
        $cookie = 'G2ML_SESSION=' . $sid; // The live cookie name.
    }

    return g2mlGateTest_request('main', 'go2my.link', $path, $post, $cookie); // Asked.
}

/**
 * Post a hand-over to a test address (the copy unmarked), as a browser would
 * from the given page.
 *
 * @param  string $root      'main', 'admin', 'short' or 'links'.
 * @param  string $host      The test address.
 * @param  string $handOver  The hand-over.
 * @param  string $origin    The Origin header.
 * @return array{status: int, headers: string, body: string}
 */
function g2mlSignInTest_post(string $root, string $host, string $handOver, string $origin): array
{
    g2mlGateTest_mark(''); // The address decides.

    return g2mlGateTest_request($root, $host, '/index.php', ['g2ml_test_handover' => $handOver], '', ['Origin' => $origin]); // Posted.
}

/**
 * The hand-over on a forwarding page, or ''.
 *
 * @param  string $body  The page.
 * @return string
 */
function g2mlSignInTest_handOver(string $body): string
{
    if (preg_match('/name="g2ml_test_handover" value="([0-9a-f]{64}\.[0-9a-f]{64})"/', $body, $found) === 1) // There is one.
    {
        return $found[1]; // It.
    }

    return ''; // None.
}

/**
 * Make a hand-over on go2my.link with the "shared" button, for someone signed
 * in there. The choice must already be "shared".
 *
 * @param  string $sid   The live session number.
 * @param  string $copy  The test site.
 * @return string        The hand-over, or ''.
 */
function g2mlSignInTest_makeShared(string $sid, string $copy): string
{
    $page  = g2mlSignInTest_live('/index.php?route=test-sites', $sid); // go2my.link's page.
    $token = g2mlGateTest_token($page['body'], 'name="copy" value="' . $copy . '"'); // That site's form token.
    $made  = g2mlSignInTest_live('/index.php?route=test-sites', $sid, ['copy' => $copy, '_csrf_token' => $token]); // Pressed.

    return g2mlSignInTest_handOver($made['body']); // The hand-over.
}

/**
 * How many unused hand-overs an account has.
 *
 * @param  mysqli $db       The test database.
 * @param  int    $userUID  The account.
 * @return int
 */
function g2mlSignInTest_unused(mysqli $db, int $userUID): int
{
    return (int) $db->query('SELECT COUNT(*) FROM `tblTestCopyHandOvers` WHERE `usedAt` IS NULL AND `userUID` = ' . $userUID)->fetch_row()[0]; // Counted.
}

test('#158: the choice is read from the live settings, and anything unknown, missing or unreadable is "stay"', function () use ($db): void
{
    try
    {
        g2mlSignInTest_setMode($db, 'alpha', 'live'); // Live.
        assert_same('live', g2ml_testSignInModeRead('alpha')); // Read.
        g2mlSignInTest_setMode($db, 'alpha', 'shared'); // Shared.
        assert_same('shared', g2ml_testSignInMode('alpha')); // Read.
        assert_same('stay', g2ml_testSignInMode('beta')); // Another site keeps its own.
        g2mlSignInTest_setMode($db, 'alpha', 'LIVE'); // Not exactly a choice.
        assert_same('stay', g2ml_testSignInMode('alpha')); // The default.
        g2mlSignInTest_setMode($db, 'alpha', null); // No row at all.
        assert_same('stay', g2ml_testSignInModeRead('alpha')); // The default.

        g2mlSignInTest_setMode($db, 'alpha', 'shared'); // Shared again.
        $db->query('RENAME TABLE `tblSettings` TO `tblSettings_signin158`'); // The table goes missing.

        try
        {
            assert_same(null, g2ml_testSignInModeRead('alpha')); // Cannot be read.
            assert_same('stay', g2ml_testSignInMode('alpha')); // So "stay".
        }
        finally
        {
            $db->query('RENAME TABLE `tblSettings_signin158` TO `tblSettings`'); // Put back.
        }
    }
    finally
    {
        g2mlSignInTest_reset($db); // Back to the default.
    }
});

test('#158 D-057: someone signed in on a test copy is sent to that copy\'s own pages, never the live site', function () use ($db): void
{
    g2mlGateTest_mark(''); // The address decides.
    $person = g2mlGateTest_user($db, 'User'); // A named account.
    g2mlGateTest_name($db, $person['uid'], 'alpha'); // Named for alpha.
    $cookie = 'G2ML_SESSION_ALPHA=' . g2mlGateTest_session($db, $person['uid'], 'User'); // Signed in on alpha.

    foreach (['login' => 'https://alpha.go2my.link/test-sites', 'register' => 'https://alpha.go2my.link/test-sites', 'forgot-password' => 'https://alpha.go2my.link/test-sites', 'reset-password' => 'https://alpha.go2my.link/test-sites'] as $page => $where) // Each page.
    {
        $answer = g2mlGateTest_request('main', 'alpha.go2my.link', '/index.php?route=' . $page, [], $cookie); // Asked.
        assert_contains('Location: ' . $where, $answer['headers'], $page); // This copy.
        assert_false(str_contains($answer['headers'], 'admin.go2my.link'), $page . ' named the live dashboard'); // Never live.
    }

    g2mlGateTest_mark('live'); // The live copy.

    try
    {
        $live   = 'G2ML_SESSION=' . g2mlGateTest_session($db, $person['uid'], 'User'); // Signed in on go2my.link.
        $answer = g2mlGateTest_request('main', 'go2my.link', '/index.php?route=login', [], $live); // Asked.
        assert_contains('Location: https://admin.go2my.link/', $answer['headers']); // As before.
        $answer = g2mlGateTest_request('main', 'go2my.link', '/index.php?route=forgot-password', [], $live); // Asked.
        assert_contains('Location: https://admin.go2my.link/profile', $answer['headers']); // As before.
    }
    finally
    {
        g2mlGateTest_mark(''); // Back to unmarked.
    }
});

test('#158 D-111: "shared" — one press on go2my.link, with a form token, for a named person, and signing out there ends it', function () use ($db): void
{
    $person = g2mlGateTest_user($db, 'User'); // A named account.
    g2mlGateTest_name($db, $person['uid'], 'alpha'); // Named for alpha.
    g2mlGateTest_name($db, $person['uid'], 'beta'); // And beta.
    $sid = g2mlGateTest_session($db, $person['uid'], 'User'); // Signed in on go2my.link.

    try
    {
        g2mlSignInTest_setMode($db, 'alpha', 'shared'); // Alpha shares the sign-in; beta keeps its own.

        $page = g2mlSignInTest_live('/index.php?route=test-sites', $sid); // go2my.link's page.
        assert_same(200, $page['status']); // Shown.
        assert_contains('Open Alpha with your go2my.link sign-in', $page['body']); // Alpha offered.
        assert_false(str_contains($page['body'], 'name="copy" value="beta"'), 'beta, set to "stay", was offered'); // Not beta.
        assert_same('', g2mlSignInTest_handOver($page['body']), 'a hand-over without a press'); // Nothing yet.

        foreach (['', 'forged'] as $badToken) // No token, or a forged one.
        {
            $refused = g2mlSignInTest_live('/index.php?route=test-sites', $sid, ['copy' => 'alpha', '_csrf_token' => $badToken]); // Pressed by another site.
            assert_same('', g2mlSignInTest_handOver($refused['body']), 'a hand-over for a forged press'); // Refused.
            assert_contains('open too long', $refused['body']); // Says so.
        }

        $betaPress = g2mlSignInTest_live('/index.php?route=test-sites', $sid, ['copy' => 'beta', '_csrf_token' => g2mlGateTest_token($page['body'], 'name="copy" value="alpha"')]); // Alpha's token for beta.
        assert_same('', g2mlSignInTest_handOver($betaPress['body']), 'a hand-over for beta with alpha\'s token'); // Refused.
        assert_same(0, g2mlSignInTest_unused($db, $person['uid']), 'a refused press made a hand-over'); // None made.

        $made = g2mlSignInTest_live('/index.php?route=test-sites', $sid, ['copy' => 'alpha', '_csrf_token' => g2mlGateTest_token(g2mlSignInTest_live('/index.php?route=test-sites', $sid)['body'], 'name="copy" value="alpha"')]); // Pressed.
        $handOver = g2mlSignInTest_handOver($made['body']); // The hand-over.
        assert_true($handOver !== '', 'no hand-over after a press'); // Made.
        assert_contains('action="https://alpha.go2my.link/"', $made['body']); // To alpha's main address only.
        assert_contains('https://alpha.go2my.link', $made['headers']); // Allowed by the page's security policy.

        $wrongHost = g2mlSignInTest_post('admin', 'alpha.admin.go2my.link', $handOver, 'https://go2my.link'); // To another address of alpha.
        assert_same(401, $wrongHost['status']); // Refused.
        $wrongCopy = g2mlSignInTest_post('main', 'beta.go2my.link', $handOver, 'https://go2my.link'); // To beta, set to "stay".
        assert_same(401, $wrongCopy['status']); // Refused.
        g2mlSignInTest_setMode($db, 'beta', 'shared'); // Beta shares the sign-in too, and the person is named there.
        $wrongCopy = g2mlSignInTest_post('main', 'beta.go2my.link', $handOver, 'https://go2my.link'); // Alpha's hand-over, to beta.
        assert_same(401, $wrongCopy['status']); // Refused: it is bound to alpha.
        assert_same(1, g2mlSignInTest_unused($db, $person['uid']), 'a refused post used the hand-over up'); // Still unused.

        $used = g2mlSignInTest_post('main', 'alpha.go2my.link', $handOver, 'https://go2my.link'); // As the browser posts it.
        assert_same(303, $used['status']); // Signed in.
        assert_contains('Location: /test-sites', $used['headers']); // To alpha's page of addresses.
        $alphaSid = g2mlGateTest_setCookie($used, 'G2ML_SESSION_ALPHA'); // Alpha's own session.
        assert_true($alphaSid !== '', 'no session on alpha'); // Signed in.
        assert_same('', g2mlGateTest_setCookie($used, 'G2ML_SIGNIN_ALPHA'), 'a "Keep me signed in" cookie was given'); // Unticked.
        assert_same(200, g2mlGateTest_request('main', 'alpha.go2my.link', '/index.php?route=about', [], 'G2ML_SESSION_ALPHA=' . $alphaSid)['status']); // Let in.

        $again = g2mlSignInTest_post('main', 'alpha.go2my.link', $handOver, 'https://go2my.link'); // Used again.
        assert_same(401, $again['status']); // Works once.

        // Signing out on go2my.link ends the alpha sign-in.
        g2mlGateTest_mark('live'); // The live copy.
        g2mlDebugTest_signOut('main', 'go2my.link', 'G2ML_SESSION=' . $sid); // Signed out there, with the button's form (#372).
        assert_same(0, (int) $db->query("SELECT COUNT(*) FROM `tblUserSessions` WHERE `isActive` = 1 AND `copyName` = 'alpha' AND `userUID` = " . $person['uid'])->fetch_row()[0], 'the alpha sign-in is still open'); // Ended.
        g2mlGateTest_mark(''); // The address decides.
        assert_same(401, g2mlGateTest_request('main', 'alpha.go2my.link', '/index.php?route=about', [], 'G2ML_SESSION_ALPHA=' . $alphaSid)['status']); // Asked to sign in again.
    }
    finally
    {
        g2mlSignInTest_reset($db); // Back to the default.
    }
});

test('#158 D-111: "live" — the password on go2my.link each time, a one-time code, straight back; signing out of the test site leaves go2my.link', function () use ($db): void
{
    $person = g2mlGateTest_user($db, 'User', 'Gate-357-Password!'); // A named account.
    g2mlGateTest_name($db, $person['uid'], 'rc'); // Named for rc.

    try
    {
        g2mlSignInTest_setMode($db, 'rc', 'live'); // rc: sign in on go2my.link.

        // The test site's gate offers only go2my.link, and refuses its own form.
        g2mlGateTest_mark(''); // The address decides.
        $gate = g2mlGateTest_request('main', 'rc.go2my.link', '/index.php?route=about'); // Nobody signed in.
        assert_same(401, $gate['status']); // The gate.
        assert_contains('href="https://go2my.link/login?redirect=%2Ftest-sites%3Fcopy%3Drc"', $gate['body']); // The way there.
        assert_false(str_contains($gate['body'], 'type="password"'), 'a password box on a "live" test site'); // None.
        $posted = g2mlGateTest_request('main', 'rc.go2my.link', '/index.php?route=about', ['g2ml_test_gate' => 'sign_in', 'email' => $person['email'], 'password' => 'Gate-357-Password!']); // The right password, sent anyway.
        assert_same(401, $posted['status']); // Still the gate.
        assert_contains('does not take passwords', $posted['body']); // Says so.
        assert_same(0, (int) $db->query("SELECT COUNT(*) FROM `tblUserSessions` WHERE `copyName` = 'rc' AND `userUID` = " . $person['uid'])->fetch_row()[0], 'the password form signed someone in'); // Nobody.

        // Signed in on go2my.link already: no one-press way in, only "sign in again".
        $sid  = g2mlGateTest_session($db, $person['uid'], 'User'); // Signed in on go2my.link.
        $page = g2mlSignInTest_live('/index.php?route=test-sites', $sid); // go2my.link's page.
        assert_contains('Sign in again to open Release candidate', $page['body']); // The way.
        assert_false(str_contains($page['body'], 'name="copy" value="rc"'), 'a one-press button for "live"'); // No button.
        $pressed = g2mlSignInTest_live('/index.php?route=test-sites', $sid, ['copy' => 'rc', '_csrf_token' => 'forged']); // A press anyway.
        assert_same('', g2mlSignInTest_handOver($pressed['body']), 'a hand-over for a press while "live"'); // Refused.
        $notFresh = g2mlSignInTest_live('/index.php?route=test-sites&copy=rc&signed_in=' . str_repeat('a', 32), $sid); // A made-up code.
        assert_same('', g2mlSignInTest_handOver($notFresh['body']), 'a hand-over for a made-up code'); // Refused.
        $form = g2mlSignInTest_live('/index.php?route=login&redirect=%2Ftest-sites%3Fcopy%3Drc', $sid); // The sign-in page, already signed in.
        assert_same(200, $form['status']); // The form is shown, not skipped.
        assert_contains('taken back to the Release candidate test site', $form['body']); // Says where.

        // A password sign-in on go2my.link, made to come back to rc.
        $login = g2mlSignInTest_live('/index.php?route=login&redirect=%2Ftest-sites%3Fcopy%3Drc', ''); // Not signed in.
        $loginSid = g2mlGateTest_setCookie($login, 'G2ML_SESSION'); // Its session.
        $token = g2mlGateTest_token($login['body'], 'login-email'); // Its form token.
        $signed = g2mlGateTest_request('main', 'go2my.link', '/index.php?route=login&redirect=%2Ftest-sites%3Fcopy%3Drc', ['_csrf_token' => $token, 'email' => $person['email'], 'password' => 'Gate-357-Password!', 'redirect' => '/test-sites?copy=rc'], 'G2ML_SESSION=' . $loginSid); // Signed in.
        assert_true(preg_match('#Location: /test-sites\?copy=rc&signed_in=([0-9a-f]{32})#', $signed['headers'], $found) === 1, 'not sent back with a code: ' . $signed['headers']); // The way back.
        $newSid = g2mlGateTest_setCookie($signed, 'G2ML_SESSION'); // The new session.

        $other = g2mlSignInTest_live('/index.php?route=test-sites&copy=rc&signed_in=' . $found[1], $sid); // The code, in another browser's session.
        assert_same('', g2mlSignInTest_handOver($other['body']), 'the code worked in another session'); // Refused.

        $back = g2mlSignInTest_live('/index.php?route=test-sites&copy=rc&signed_in=' . $found[1], $newSid); // The way back.
        $handOver = g2mlSignInTest_handOver($back['body']); // The hand-over.
        assert_true($handOver !== '', 'no hand-over straight after the password'); // Made.
        assert_contains('action="https://rc.go2my.link/"', $back['body']); // To rc's main address.

        $replay = g2mlSignInTest_live('/index.php?route=test-sites&copy=rc&signed_in=' . $found[1], $newSid); // The same code again.
        assert_same('', g2mlSignInTest_handOver($replay['body']), 'the code worked twice'); // Once only.

        $used = g2mlSignInTest_post('main', 'rc.go2my.link', $handOver, 'https://go2my.link'); // Posted.
        assert_same(303, $used['status']); // Signed in.
        $rcSid = g2mlGateTest_setCookie($used, 'G2ML_SESSION_RC'); // rc's session.

        // Signing out of rc leaves go2my.link signed in.
        g2mlGateTest_mark(''); // The address decides.
        g2mlDebugTest_signOut('main', 'rc.go2my.link', 'G2ML_SESSION_RC=' . $rcSid); // Signed out of rc, with the button's form (#372).
        assert_same(0, (int) $db->query("SELECT COUNT(*) FROM `tblUserSessions` WHERE `isActive` = 1 AND `copyName` = 'rc' AND `userUID` = " . $person['uid'])->fetch_row()[0], 'rc is still signed in'); // Ended.
        $still = g2mlSignInTest_live('/index.php?route=test-sites', $newSid); // go2my.link.
        assert_same(200, $still['status']); // Still signed in there.
        assert_contains('Sign in again to open Release candidate', $still['body']); // The page, not the sign-in page.

        // With "live", signing out on go2my.link does not end a test sign-in.
        $login2 = g2mlSignInTest_live('/index.php?route=login&redirect=%2Ftest-sites%3Fcopy%3Drc', $newSid); // Again.
        $signed2 = g2mlGateTest_request('main', 'go2my.link', '/index.php?route=login&redirect=%2Ftest-sites%3Fcopy%3Drc', ['_csrf_token' => g2mlGateTest_token($login2['body'], 'login-email'), 'email' => $person['email'], 'password' => 'Gate-357-Password!', 'redirect' => '/test-sites?copy=rc'], 'G2ML_SESSION=' . $newSid); // Signed in again.
        assert_true(preg_match('#signed_in=([0-9a-f]{32})#', $signed2['headers'], $found2) === 1, 'no code the second time'); // The way back.
        $thirdSid = g2mlGateTest_setCookie($signed2, 'G2ML_SESSION'); // The new session.
        assert_same(1, (int) $db->query("SELECT COUNT(*) FROM `tblUserSessions` WHERE `isActive` = 1 AND `copyName` = 'production' AND `userUID` = " . $person['uid'])->fetch_row()[0], 'the earlier go2my.link sign-in was left open after signing in again'); // Only the new one.
        $handOver2 = g2mlSignInTest_handOver(g2mlSignInTest_live('/index.php?route=test-sites&copy=rc&signed_in=' . $found2[1], $thirdSid)['body']); // Straight back.
        assert_same(303, g2mlSignInTest_post('main', 'rc.go2my.link', $handOver2, 'https://go2my.link')['status']); // Signed in on rc.
        g2mlGateTest_mark('live'); // The live copy.
        g2mlDebugTest_signOut('main', 'go2my.link', 'G2ML_SESSION=' . $thirdSid); // Signed out on go2my.link, with the button's form (#372).
        assert_same(1, (int) $db->query("SELECT COUNT(*) FROM `tblUserSessions` WHERE `isActive` = 1 AND `copyName` = 'rc' AND `userUID` = " . $person['uid'])->fetch_row()[0], '"live": signing out on go2my.link ended the rc sign-in'); // Still open.
    }
    finally
    {
        g2mlSignInTest_reset($db); // Back to the default.
    }
});

test('#158 D-111: a hand-over from go2my.link is refused for "stay", an unreadable choice, too late, a removed name or a forced new password', function () use ($db): void
{
    $person = g2mlGateTest_user($db, 'User'); // A named account.
    g2mlGateTest_name($db, $person['uid'], 'beta'); // Named for beta.
    $sid = g2mlGateTest_session($db, $person['uid'], 'User'); // Signed in on go2my.link.

    try
    {
        g2mlSignInTest_setMode($db, 'beta', 'shared'); // Shared.

        // The choice changed to "stay" after the hand-over was made.
        $handOver = g2mlSignInTest_makeShared($sid, 'beta'); // Made.
        assert_true($handOver !== '', 'no hand-over'); // Made.
        g2mlSignInTest_setMode($db, 'beta', 'stay'); // Back to its own sign-in.
        assert_same(401, g2mlSignInTest_post('main', 'beta.go2my.link', $handOver, 'https://go2my.link')['status'], '"stay"'); // Refused.
        assert_same(1, g2mlSignInTest_unused($db, $person['uid']), 'refused, but used up'); // Not used up.

        // The choice cannot be read.
        g2mlSignInTest_setMode($db, 'beta', 'shared'); // Shared again.
        $db->query('RENAME TABLE `tblSettings` TO `tblSettings_signin158`'); // The table goes missing.

        try
        {
            $unreadable = g2mlSignInTest_post('main', 'beta.go2my.link', $handOver, 'https://go2my.link'); // Posted while the choice cannot be read.
            assert_true($unreadable['status'] !== 303, 'signed in although the choice could not be read'); // Refused (the page may also fail for want of settings).
            assert_same('', g2mlGateTest_setCookie($unreadable, 'G2ML_TEST_PASS_BETA'), 'a pass was given'); // Nothing given.
        }
        finally
        {
            $db->query('RENAME TABLE `tblSettings_signin158` TO `tblSettings`'); // Put back.
        }

        assert_same(1, g2mlSignInTest_unused($db, $person['uid']), 'refused while unreadable, but used up'); // Not used up.
        assert_same(303, g2mlSignInTest_post('main', 'beta.go2my.link', $handOver, 'https://go2my.link')['status'], 'the same hand-over once the choice is readable'); // So the refusals were the choice's.

        // Too late.
        $late = g2mlSignInTest_makeShared($sid, 'beta'); // Made.
        $db->query('UPDATE `tblTestCopyHandOvers` SET `expiresAt` = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE `usedAt` IS NULL AND `userUID` = ' . $person['uid']); // Expired.
        assert_same(401, g2mlSignInTest_post('main', 'beta.go2my.link', $late, 'https://go2my.link')['status'], 'expired'); // Refused.

        // Told to set a new password after it was made.
        $forced = g2mlSignInTest_makeShared($sid, 'beta'); // Made.
        $db->query('UPDATE `tblUsers` SET `forcePasswordReset` = 1 WHERE `userUID` = ' . $person['uid']); // A new password is needed.
        assert_same(401, g2mlSignInTest_post('main', 'beta.go2my.link', $forced, 'https://go2my.link')['status'], 'a forced new password'); // Refused.
        $db->query('UPDATE `tblUsers` SET `forcePasswordReset` = 0 WHERE `userUID` = ' . $person['uid']); // Back.

        // Removed from the list after it was made.
        $removed = g2mlSignInTest_makeShared($sid, 'beta'); // Made.
        assert_true($removed !== '', 'no hand-over before the removal'); // Made.
        $db->query('DELETE FROM `tblTestCopyAccess` WHERE `userUID` = ' . $person['uid']); // Removed.
        assert_same(401, g2mlSignInTest_post('main', 'beta.go2my.link', $removed, 'https://go2my.link')['status'], 'a removed name'); // Refused.

        // Not named: go2my.link offers nothing and makes nothing.
        $none = g2mlSignInTest_live('/index.php?route=test-sites&copy=beta', $sid); // Asked by name.
        assert_contains('cannot be opened from here', $none['body']); // Says so.
        assert_false(str_contains($none['body'], 'name="copy" value="beta"'), 'beta offered to someone not named'); // Nothing offered.
        $press = g2mlSignInTest_live('/index.php?route=test-sites', $sid, ['copy' => 'beta', '_csrf_token' => 'forged']); // Pressed anyway.
        assert_same('', g2mlSignInTest_handOver($press['body']), 'a hand-over for someone not named'); // Refused.
    }
    finally
    {
        $db->query('UPDATE `tblUsers` SET `forcePasswordReset` = 0 WHERE `userUID` = ' . $person['uid']); // Back, whatever happened.
        g2mlSignInTest_reset($db); // Back to the default.
    }
});

test('#158: ?copy= cannot send anyone elsewhere, and the Terms check comes before any hand-over', function () use ($db): void
{
    $person = g2mlGateTest_user($db, 'User'); // A named account.
    g2mlGateTest_name($db, $person['uid'], 'alpha'); // Named for alpha.
    $sid = g2mlGateTest_session($db, $person['uid'], 'User'); // Signed in on go2my.link.

    try
    {
        g2mlSignInTest_setMode($db, 'alpha', 'shared'); // Shared.

        foreach (['https%3A%2F%2Fevil.example', 'evil.example', 'alpha.evil.example', '%2F%2Fevil.example', 'alpha%0D%0ALocation%3A%20https%3A%2F%2Fevil.example', 'ALPHA'] as $copy) // Somewhere else.
        {
            $answer = g2mlSignInTest_live('/index.php?route=test-sites&copy=' . $copy . '&signed_in=' . str_repeat('b', 32), $sid); // Asked.
            assert_same(200, $answer['status'], $copy); // The ordinary page.
            assert_false(str_contains($answer['body'] . $answer['headers'], 'evil.example'), $copy . ' reached the page'); // Nowhere else named.
            assert_same('', g2mlSignInTest_handOver($answer['body']), $copy . ' made a hand-over'); // Nothing made.
        }

        // The Terms come first on go2my.link.
        $db->query('UPDATE `tblUsers` SET `termsAcceptedAt` = NULL WHERE `userUID` = ' . $person['uid']); // Not accepted.
        $held = g2mlSignInTest_live('/index.php?route=test-sites', $sid); // go2my.link's page.
        assert_same(303, $held['status']); // Sent away.
        assert_contains('Location: /accept-terms', $held['headers']); // To accept them.
        assert_same(0, g2mlSignInTest_unused($db, $person['uid']), 'a hand-over before the Terms were accepted'); // None.
        $db->query('UPDATE `tblUsers` SET `termsAcceptedAt` = NOW() WHERE `userUID` = ' . $person['uid']); // Accepted.

        // And on the test site after a hand-over.
        $handOver = g2mlSignInTest_makeShared($sid, 'alpha'); // Made.
        $db->query('UPDATE `tblUsers` SET `termsAcceptedAt` = NULL WHERE `userUID` = ' . $person['uid']); // Not accepted after all.
        $used = g2mlSignInTest_post('main', 'alpha.go2my.link', $handOver, 'https://go2my.link'); // Posted.
        assert_same(303, $used['status']); // Signed in.
        $page = g2mlGateTest_request('main', 'alpha.go2my.link', '/index.php?route=test-sites', [], 'G2ML_SESSION_ALPHA=' . g2mlGateTest_setCookie($used, 'G2ML_SESSION_ALPHA')); // A page on alpha that is closed until then.
        assert_same(303, $page['status']); // Sent away.
        assert_contains('/accept-terms', $page['headers']); // To accept them.
    }
    finally
    {
        $db->query('UPDATE `tblUsers` SET `termsAcceptedAt` = NOW() WHERE `userUID` = ' . $person['uid']); // Back.
        g2mlSignInTest_reset($db); // Back to the default.
    }
});

test('#158 D-057: the staff page saves a choice only with the box ticked, logs it, and only shows it on a test copy', function () use ($db): void
{
    $staff  = g2mlDebugTest_signIn($db, 'GlobalAdmin', 'GlobalAdmin'); // An administrator's session.
    $cookie = 'G2ML_SESSION=' . $staff; // The live cookie name.

    try
    {
        g2mlGateTest_mark('live'); // The live copy.
        $page = g2mlGateTest_request('admin', 'admin.go2my.link', '/index.php?route=staff/test-access', [], $cookie); // The page.
        assert_same(200, $page['status']); // Shown.
        assert_contains('How people sign in on each test site', $page['body']); // The new part.
        assert_contains('name="signin_mode" value="shared"', $page['body']); // The choices.

        $token = g2mlGateTest_token($page['body'], 'name="change" value="signin"', 'name="copy" value="alpha"'); // Alpha's form.
        $unticked = g2mlGateTest_request('admin', 'admin.go2my.link', '/index.php?route=staff/test-access', ['change' => 'signin', 'copy' => 'alpha', 'signin_mode' => 'shared', '_csrf_token' => $token], $cookie); // No tick.
        assert_contains('needs the box ticked', $unticked['body']); // Refused.
        assert_contains('aria-invalid="true"', $unticked['body']); // The box is marked.
        assert_same('stay', g2ml_testSignInModeRead('alpha')); // Unchanged.

        $token = g2mlGateTest_token($unticked['body'], 'name="change" value="signin"', 'name="copy" value="alpha"'); // A fresh token.
        $ticked = g2mlGateTest_request('admin', 'admin.go2my.link', '/index.php?route=staff/test-access', ['change' => 'signin', 'copy' => 'alpha', 'signin_mode' => 'shared', 'understood' => '1', '_csrf_token' => $token], $cookie); // Ticked.
        assert_contains('is now: One sign-in shared with go2my.link', $ticked['body']); // Saved.
        assert_same('shared', g2ml_testSignInModeRead('alpha')); // Saved.
        $logged = $db->query("SELECT CAST(`logData` AS CHAR) AS `data` FROM `tblActivityLog` WHERE `logAction` = 'test_signin_changed' ORDER BY `logUID` DESC LIMIT 1")->fetch_assoc(); // The record.
        assert_true(is_array($logged), 'the change was not logged'); // Logged.
        $details = json_decode((string) $logged['data'], true); // MySQL and MariaDB space the JSON differently.
        assert_same('alpha', $details['copy']); // Which test site.
        assert_same('stay', $details['from']); // From what.
        assert_same('shared', $details['to']); // To what.

        $forged = g2mlGateTest_request('admin', 'admin.go2my.link', '/index.php?route=staff/test-access', ['change' => 'signin', 'copy' => 'alpha', 'signin_mode' => 'stay', '_csrf_token' => 'forged'], $cookie); // A forged form.
        assert_contains('Your session has expired', $forged['body']); // Refused.
        assert_same('shared', g2ml_testSignInModeRead('alpha')); // Unchanged.

        $token = g2mlGateTest_token($forged['body'], 'name="change" value="signin"', 'name="copy" value="alpha"'); // A fresh token.
        $unknown = g2mlGateTest_request('admin', 'admin.go2my.link', '/index.php?route=staff/test-access', ['change' => 'signin', 'copy' => 'alpha', 'signin_mode' => 'everyone', 'understood' => '1', '_csrf_token' => $token], $cookie); // Not a choice.
        assert_contains('That change is not known.', $unknown['body']); // Refused.

        $token = g2mlGateTest_token($unknown['body'], 'name="change" value="signin"', 'name="copy" value="alpha"'); // A fresh token.
        g2mlGateTest_request('admin', 'admin.go2my.link', '/index.php?route=staff/test-access', ['change' => 'signin', 'copy' => 'alpha', 'signin_mode' => 'stay', '_csrf_token' => $token], $cookie); // Back, no tick needed.
        assert_same('stay', g2ml_testSignInModeRead('alpha')); // Saved.

        g2mlGateTest_mark('alpha'); // A test copy: look only.
        $test = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', '/index.php?route=staff/test-access', [], 'G2ML_SESSION_ALPHA=' . $staff); // The page.
        assert_same(200, $test['status']); // Shown.
        assert_contains('In use now: Its own sign-in (the default)', $test['body']); // The choice, read from live.
        assert_false(str_contains($test['body'], 'name="signin_mode"'), 'a form on a test copy'); // No form.
        $refused = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', '/index.php?route=staff/test-access', ['change' => 'signin', 'copy' => 'alpha', 'signin_mode' => 'shared', 'understood' => '1', '_csrf_token' => 'x'], 'G2ML_SESSION_ALPHA=' . $staff); // Tried anyway.
        assert_same(403, $refused['status']); // Refused.
        assert_same('stay', g2ml_testSignInModeRead('alpha')); // Unchanged.
    }
    finally
    {
        g2mlSignInTest_reset($db); // Back to the default.
    }
});
