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
 * 🧪 Integration tests — follow-ups #372, #376 and #380, against a database
 * ============================================================================
 *
 *   #372  /logout on both sites shows a button and signs nobody out by a
 *         plain visit or a form without its token; the button's form does.
 *   #376  an organisation administrator cannot remove a global administrator;
 *         a revoked global-administrator type is not undone by a stale role;
 *         createOrganisation() keeps a global administrator's session role.
 *   #380  a test site's devices page lists and signs out only its own
 *         sign-ins; going back to "stay" ends the test site's sign-ins.
 *
 * Pages are asked for over HTTP from the copy of the site that
 * debug_access_test.php starts. The helpers of signin_length_test.php and
 * test_gate_test.php are used inside the tests: every file is loaded before
 * any test runs.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #372, #376, #380
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

if (!isset($db) || !($db instanceof mysqli)) // No database to test against.
{
    return; // Skip the file.
}

if (!function_exists('g2mlDebugTest_site')) // The shared copy of the site is set up there.
{
    require_once __DIR__ . '/debug_access_test.php'; // Load its helpers.
}

/**
 * A signed-in browser for one account on one address: a sign-in row and the
 * PHP session file holding it.
 *
 * @param  mysqli $db       The test database.
 * @param  int    $userUID  The account.
 * @param  string $role     Its role.
 * @param  string $copy     The copy the sign-in belongs to ('production', 'alpha', ...).
 * @return array{token: string, cookie: string}  The sign-in token and the Cookie header.
 */
function g2mlFollowIt_signedIn(mysqli $db, int $userUID, string $role, string $copy = 'production'): array
{
    $token  = g2mlSignInIt_row($db, $userUID, ['ticked' => 0, 'copy' => $copy, 'expires' => 3600]); // The sign-in row.
    $sid    = g2mlSignInIt_session($token, $userUID, $role); // The session file.
    $name   = g2ml_sessionCookieName($copy); // That copy's cookie name.

    return ['token' => $token, 'cookie' => $name . '=' . $sid]; // Both.
}

/**
 * An account type row written directly.
 *
 * @param  mysqli $db        The test database.
 * @param  int    $userUID   The account.
 * @param  string $typeID    For example 'global-admin'.
 * @param  int    $isActive  1 on, 0 revoked.
 * @return void
 */
function g2mlFollowIt_type(mysqli $db, int $userUID, string $typeID, int $isActive): void
{
    $statement = $db->prepare("INSERT INTO `tblUserAccountTypes` (`userUID`, `orgHandle`, `accountTypeID`, `isActive`) VALUES (?, '[default]', ?, ?)"); // The row.
    $statement->bind_param('isi', $userUID, $typeID, $isActive); // Its values.
    $statement->execute(); // Written.
    $statement->close(); // Done.
}

/**
 * The stored role of an account.
 *
 * @param  mysqli $db       The test database.
 * @param  int    $userUID  The account.
 * @return string
 */
function g2mlFollowIt_role(mysqli $db, int $userUID): string
{
    return (string) $db->query('SELECT `role` FROM `tblUsers` WHERE `userUID` = ' . $userUID)->fetch_row()[0]; // As stored.
}

test('#372: on go2my.link a visit to /logout shows the button; only its form, with the token, signs out', function () use ($db): void
{
    g2mlGateTest_mark(''); // The address decides.
    $person  = g2mlSignInIt_user($db, 'User'); // An account.
    $browser = g2mlFollowIt_signedIn($db, $person['uid'], 'User'); // Signed in on go2my.link.

    $visit = g2mlDebugTest_raw('main', 'go2my.link', '/index.php?route=logout', $browser['cookie']); // A link, an image, a bookmark.
    assert_same(200, $visit['status'], $visit['headers']); // A page, not a redirect.
    assert_contains('<form method="post" action="/logout"', $visit['body']); // The button's form.
    assert_contains('Cache-Control: no-store', $visit['headers']); // Never stored.
    assert_same(1, (int) g2mlSignInIt_rowValue($db, $browser['token'], '`isActive`'), 'A plain visit signed the person out'); // Still signed in.

    $forged = g2mlDebugTest_raw('main', 'go2my.link', '/index.php?route=logout', $browser['cookie'], ['_csrf_token' => str_repeat('0', 64)]); // Another site's form.
    assert_same(200, $forged['status']); // Refused, with the button again.
    assert_contains('You are still signed in.', $forged['body']); // Said so.
    assert_same(1, (int) g2mlSignInIt_rowValue($db, $browser['token'], '`isActive`'), 'A form without our token signed the person out'); // Still signed in.

    $out = g2mlDebugTest_signOut('main', 'go2my.link', $browser['cookie'])['out']; // The button.
    assert_same(303, $out['status'], $out['headers']); // Sent on.
    assert_contains('Location: /?logged_out=1', $out['headers']); // To the home page.
    assert_same(0, (int) g2mlSignInIt_rowValue($db, $browser['token'], '`isActive`'), 'The button did not sign the person out'); // Signed out.

    $nobody = g2mlDebugTest_raw('main', 'go2my.link', '/index.php?route=logout', ''); // Not signed in.
    assert_same(303, $nobody['status']); // Nothing to sign out.
    assert_contains('Location: /', $nobody['headers']); // The home page.
});

test('#372: the dashboard has its own /logout, open to people who are not signed in', function () use ($db): void
{
    g2mlGateTest_mark(''); // The address decides.
    $person  = g2mlSignInIt_user($db, 'User'); // An account.
    $browser = g2mlFollowIt_signedIn($db, $person['uid'], 'User'); // Signed in.

    $home = g2mlDebugTest_raw('admin', 'admin.go2my.link', '/index.php', $browser['cookie']); // The dashboard.
    assert_same(200, $home['status']); // Signed in.
    assert_contains('<form method="post" action="/logout" class="m-0">', $home['body']); // The menu's form, to the dashboard itself.

    $visit = g2mlDebugTest_raw('admin', 'admin.go2my.link', '/index.php?route=logout', $browser['cookie']); // A plain visit.
    assert_same(200, $visit['status']); // The button.
    assert_contains('Sign out?', $visit['body']); // Its heading.
    assert_same(1, (int) g2mlSignInIt_rowValue($db, $browser['token'], '`isActive`'), 'A plain visit signed the person out'); // Still signed in.

    $sent = g2mlDebugTest_signOut('admin', 'admin.go2my.link', $browser['cookie']); // The button.
    assert_same(303, $sent['out']['status'], $sent['out']['headers']); // Sent on.
    assert_contains('Location: /logout', $sent['out']['headers']); // On the dashboard itself, which its policy allows.
    assert_same(0, (int) g2mlSignInIt_rowValue($db, $browser['token'], '`isActive`'), 'The button did not sign the person out'); // Signed out.

    $after = g2mlDebugTest_raw('admin', 'admin.go2my.link', '/index.php?route=logout', g2mlDebugTest_mergeCookies($sent['cookie'], $sent['out'])); // Where the browser lands.
    assert_same(200, $after['status'], $after['headers']); // Not sent to sign in.
    assert_contains('You are signed out', $after['body']); // Said so.

    $closed = g2mlDebugTest_raw('admin', 'admin.go2my.link', '/index.php?route=profile', ''); // Any other page.
    assert_same(302, $closed['status']); // Still needs a sign-in.
});

test('#380: on a test site the devices page lists and signs out only that test site\'s sign-ins', function () use ($db): void
{
    g2mlGateTest_mark(''); // The address decides: alpha.
    $admin  = g2mlSignInIt_user($db, 'GlobalAdmin'); // Let through the gate.
    $live   = g2mlSignInIt_row($db, $admin['uid'], ['ticked' => 0, 'expires' => 3600, 'device' => 'Firefox on Linux']); // On the live site.
    $other  = g2mlSignInIt_row($db, $admin['uid'], ['ticked' => 0, 'copy' => 'alpha', 'expires' => 3600, 'device' => 'Safari on iOS']); // Another alpha device.
    $mine   = g2mlFollowIt_signedIn($db, $admin['uid'], 'GlobalAdmin', 'alpha'); // This alpha device.

    $page = g2mlDebugTest_raw('admin', 'alpha.admin.go2my.link', '/index.php?route=profile/sessions', $mine['cookie']); // The page.
    assert_same(200, $page['status'], $page['headers']); // Shown.
    assert_contains('only the sign-ins made on this test site are shown', $page['body']); // Said so.
    assert_contains('Safari on iOS', $page['body']); // The other alpha device.
    assert_false(str_contains($page['body'], 'Firefox on Linux'), 'The live sign-in is listed on a test site'); // Not shown.

    $cookie = g2mlDebugTest_mergeCookies($mine['cookie'], $page); // A renewed session, if any.
    $token  = g2mlSignInIt_token($page['body'], 'value="revoke_all_others"'); // The form's token.
    assert_true($token !== '', 'No "Sign out all other devices" form'); // There.
    $answer = g2mlDebugTest_raw('admin', 'alpha.admin.go2my.link', '/index.php?route=profile/sessions', $cookie, ['action' => 'revoke_all_others', '_csrf_token' => $token]); // Pressed.
    assert_true(in_array($answer['status'], [200, 303], true), $answer['headers']); // Done.

    assert_same(0, (int) g2mlSignInIt_rowValue($db, $other, '`isActive`'), 'The other alpha device is still signed in'); // Ended.
    assert_same(1, (int) g2mlSignInIt_rowValue($db, $live, '`isActive`'), 'A test site signed out the live sign-in'); // Untouched (#380).

});

test('#380: going back to "stay" ends every sign-in on that test site and its unused hand-overs, and nothing else', function () use ($db): void
{
    $person = g2mlSignInIt_user($db, 'User'); // An account.
    $alpha  = g2mlSignInIt_row($db, $person['uid'], ['ticked' => 0, 'copy' => 'alpha', 'expires' => 3600]); // On alpha.
    $beta   = g2mlSignInIt_row($db, $person['uid'], ['ticked' => 0, 'copy' => 'beta', 'expires' => 3600]); // On beta.
    $live   = g2mlSignInIt_row($db, $person['uid'], ['ticked' => 0, 'expires' => 3600]); // On the live site.
    $db->query("INSERT INTO `tblTestCopyHandOvers` (`tokenHash`, `userUID`, `copyName`, `targetHost`, `expiresAt`) VALUES ('" . hash('sha256', 'follow380' . $person['uid']) . "', " . $person['uid'] . ", 'alpha', 'alpha.go2my.link', DATE_ADD(NOW(), INTERVAL 1 MINUTE))"); // An unused hand-over.

    $ended = g2ml_testSignInEndCopy('alpha'); // Back to "stay".
    assert_true(is_int($ended) && $ended >= 1, 'Nothing was ended'); // Counted.
    assert_same(0, (int) g2mlSignInIt_rowValue($db, $alpha, '`isActive`'), 'The alpha sign-in is still on'); // Ended.
    assert_same(1, (int) g2mlSignInIt_rowValue($db, $beta, '`isActive`'), 'Another test site was touched'); // Untouched.
    assert_same(1, (int) g2mlSignInIt_rowValue($db, $live, '`isActive`'), 'The live sign-in was touched'); // Untouched.
    assert_same(0, (int) $db->query("SELECT COUNT(*) FROM `tblTestCopyHandOvers` WHERE `usedAt` IS NULL AND `copyName` = 'alpha' AND `userUID` = " . $person['uid'])->fetch_row()[0], 'An unused hand-over to alpha still works'); // Gone.
    assert_same(false, g2ml_testSignInEndCopy('production'), 'The live site\'s sign-ins could be ended'); // Never.
});

test('#380: the staff page ends the sign-ins when a test site goes back to "stay", and says so', function () use ($db): void
{
    $staff  = g2mlDebugTest_signIn($db, 'GlobalAdmin', 'GlobalAdmin'); // An administrator's session.
    $cookie = 'G2ML_SESSION=' . $staff; // The live cookie name.
    $person = g2mlSignInIt_user($db, 'User'); // Someone on alpha.
    $alpha  = g2mlSignInIt_row($db, $person['uid'], ['ticked' => 0, 'copy' => 'alpha', 'expires' => 3600]); // Signed in there.

    try
    {
        g2mlSignInTest_setMode($db, 'alpha', 'live'); // alpha takes go2my.link sign-ins.
        g2mlGateTest_mark('live'); // The live copy.
        $page  = g2mlGateTest_request('admin', 'admin.go2my.link', '/index.php?route=staff/test-access', [], $cookie); // The page.
        $token = g2mlGateTest_token($page['body'], 'name="change" value="signin"', 'name="copy" value="alpha"'); // Alpha's form.
        $saved = g2mlGateTest_request('admin', 'admin.go2my.link', '/index.php?route=staff/test-access', ['change' => 'signin', 'copy' => 'alpha', 'signin_mode' => 'stay', '_csrf_token' => $token], $cookie); // Back to "stay".
        assert_contains('Sign-ins ended on Alpha:', $saved['body']); // Said so.
        assert_same('stay', g2ml_testSignInModeRead('alpha')); // Saved.
        assert_same(0, (int) g2mlSignInIt_rowValue($db, $alpha, '`isActive`'), 'The alpha sign-in survived the switch back'); // Ended (#380).

        $logged = $db->query("SELECT CAST(`logData` AS CHAR) AS `data` FROM `tblActivityLog` WHERE `logAction` = 'test_signin_changed' ORDER BY `logUID` DESC LIMIT 1")->fetch_assoc(); // The record.
        $details = json_decode((string) $logged['data'], true); // Its details.
        assert_true(isset($details['signInsEnded']) && is_int($details['signInsEnded']) && $details['signInsEnded'] >= 1, 'The count is not recorded'); // Recorded.
    }
    finally
    {
        g2mlSignInTest_reset($db); // Back to the default.
        g2mlGateTest_mark(''); // Unmarked.
    }
});

test('#376: an organisation administrator cannot remove a global administrator from the organisation', function () use ($db): void
{
    $saved  = $_SESSION; // The run's own session values.
    $handle = 'f376' . bin2hex(random_bytes(3)); // A new organisation.

    try
    {
        $founder = g2mlSignInIt_user($db, 'User'); // Becomes its administrator.
        $_SESSION = ['user_uid' => $founder['uid'], 'session_token' => g2mlSignInIt_row($db, $founder['uid'], ['ticked' => 0, 'expires' => 3600]), 'user_role' => 'User', 'user_org_handle' => '[default]', 'user_email' => $founder['email'], 'email_verified' => 1]; // Signed in.
        $created = createOrganisation('Org 376', $handle); // Created.
        assert_true($created['success'], json_encode($created)); // Worked.
        assert_same('Admin', $_SESSION['user_role']); // An ordinary founder becomes its administrator.

        $staff = g2mlSignInIt_user($db, 'GlobalAdmin'); // A global administrator, role set directly.
        $db->query("UPDATE `tblUsers` SET `orgHandle` = '" . $db->real_escape_string($handle) . "' WHERE `userUID` = " . $staff['uid']); // In the organisation.

        $removed = removeMember($handle, $staff['uid']); // The organisation administrator tries.
        assert_false($removed['success'], 'An organisation administrator removed a global administrator'); // Refused (#376).
        assert_contains('global administrator', (string) $removed['error']); // Said so.
        assert_same($handle, (string) $db->query('SELECT `orgHandle` FROM `tblUsers` WHERE `userUID` = ' . $staff['uid'])->fetch_row()[0], 'Moved anyway'); // Still there.
        assert_same('GlobalAdmin', g2mlFollowIt_role($db, $staff['uid'])); // Unchanged.
    }
    finally
    {
        $_SESSION = $saved; // As it was.
        $db->query("UPDATE `tblUsers` SET `orgHandle` = '[default]' WHERE `orgHandle` = '" . $db->real_escape_string($handle) . "'"); // Members back.
        $db->query("DELETE FROM `tblUserAccountTypes` WHERE `orgHandle` = '" . $db->real_escape_string($handle) . "'"); // Their types there.
        $db->query("DELETE FROM `tblOrganisations` WHERE `orgHandle` = '" . $db->real_escape_string($handle) . "'"); // The organisation.
    }
});

test('#376: a revoked global-administrator type is not brought back by a stale stored role', function () use ($db): void
{
    $saved = $_SESSION; // The run's own session values.
    $made  = []; // Accounts made here, whose type rows are removed afterwards.

    try
    {
        $direct = g2mlSignInIt_user($db, 'GlobalAdmin'); // Role set directly, no type row.
        $made[] = $direct; // Remembered.
        assert_true(g2ml_orgIsGlobalAdmin($direct['uid']), 'A directly set global administrator is not counted'); // Counted, as before.

        $typed  = g2mlSignInIt_user($db, 'User'); // Role not yet worked out.
        $made[] = $typed; // Remembered.
        g2mlFollowIt_type($db, $typed['uid'], 'global-admin', 1); // An active type.
        assert_true(g2ml_orgIsGlobalAdmin($typed['uid']), 'An active global-administrator type is not counted'); // Counted.

        $revoked = g2mlSignInIt_user($db, 'GlobalAdmin'); // A stale stored role...
        $made[]  = $revoked; // Remembered.
        g2mlFollowIt_type($db, $revoked['uid'], 'global-admin', 0); // ...with its type revoked.
        assert_false(g2ml_orgIsGlobalAdmin($revoked['uid']), 'A stale role counted although the type was revoked'); // Not counted (#376).

        // The keep step checks again: with the type revoked in the meantime, nothing is put back.
        $db->query("UPDATE `tblUsers` SET `role` = 'Admin' WHERE `userUID` = " . $revoked['uid']); // Lowered by the change.
        $_SESSION = ['user_uid' => $revoked['uid'], 'user_role' => 'Admin']; // Their own session.
        g2ml_orgKeepGlobalAdmin($revoked['uid'], true); // Told it was one before.
        assert_same('Admin', g2mlFollowIt_role($db, $revoked['uid']), 'The keep step brought a revoked global administrator back'); // Not put back.
        assert_same('Admin', $_SESSION['user_role']); // The session says the same.

        // With no type row at all, the earlier reading stands and the role is put back.
        $db->query("UPDATE `tblUsers` SET `role` = 'Admin' WHERE `userUID` = " . $direct['uid']); // Lowered by the change.
        $_SESSION = ['user_uid' => $direct['uid'], 'user_role' => 'Admin']; // Their own session.
        g2ml_orgKeepGlobalAdmin($direct['uid'], true); // Told it was one before.
        assert_same('GlobalAdmin', g2mlFollowIt_role($db, $direct['uid']), 'A directly set global administrator was lowered'); // Put back.
        assert_same('GlobalAdmin', $_SESSION['user_role']); // The session says the same.
    }
    finally
    {
        $_SESSION = $saved; // As it was.

        foreach ($made as $account) // Each account made here.
        {
            $db->query('DELETE FROM `tblUserAccountTypes` WHERE `userUID` = ' . $account['uid']); // Its types.
        }
    }
});

test('#376: a global administrator who creates an organisation keeps that role in the session', function () use ($db): void
{
    $saved  = $_SESSION; // The run's own session values.
    $handle = 'g376' . bin2hex(random_bytes(3)); // A new organisation.

    try
    {
        $founder = g2mlSignInIt_user($db, 'GlobalAdmin'); // Role set directly.
        $_SESSION = ['user_uid' => $founder['uid'], 'session_token' => g2mlSignInIt_row($db, $founder['uid'], ['ticked' => 0, 'expires' => 3600]), 'user_role' => 'GlobalAdmin', 'user_org_handle' => '[default]', 'user_email' => $founder['email'], 'email_verified' => 1]; // Signed in.
        $created = createOrganisation('Org 376 staff', $handle); // Created.
        assert_true($created['success'], json_encode($created)); // Worked.
        assert_same('GlobalAdmin', g2mlFollowIt_role($db, $founder['uid'])); // Kept in the database, as before.
        assert_same('GlobalAdmin', $_SESSION['user_role'], 'The session was lowered to Admin'); // Kept in the session too (#376).
    }
    finally
    {
        $_SESSION = $saved; // As it was.
        $db->query("UPDATE `tblUsers` SET `orgHandle` = '[default]' WHERE `orgHandle` = '" . $db->real_escape_string($handle) . "'"); // Members back.
        $db->query("DELETE FROM `tblUserAccountTypes` WHERE `orgHandle` = '" . $db->real_escape_string($handle) . "'"); // Their types there.
        $db->query("DELETE FROM `tblOrganisations` WHERE `orgHandle` = '" . $db->real_escape_string($handle) . "'"); // The organisation.
    }
});
