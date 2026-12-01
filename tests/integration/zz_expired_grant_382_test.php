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
 * 🧪 Integration tests — #382: an expired grant loses its powers at once
 * ============================================================================
 *
 * Against a database, with real requests to the temporary copy of the site that
 * debug_access_test.php starts. The helpers of signin_length_test.php,
 * test_gate_test.php, timed_jobs_test.php and followups_372_380_test.php are
 * used inside the tests: every file is loaded before any test runs.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #382
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

if (!isset($db) || !($db instanceof mysqli)) // No database to test against.
{
    return; // Skip the file.
}

require_once dirname(__DIR__, 2) . '/web/_functions/debug_access.php'; // g2ml_signedInGlobalAdminUID().

/**
 * Give an account one grant, replacing any of that type it holds in that organisation.
 *
 * @param  mysqli   $db       The test database.
 * @param  int      $userUID  The account.
 * @param  string   $typeID   'user', 'admin' or 'global-admin'.
 * @param  int|null $seconds  Seconds until it runs out (negative: already has), or null for never.
 * @param  int      $active   1 on, 0 revoked.
 * @param  string   $org      The organisation.
 * @return void
 */
function g2mlExpiry_grant(mysqli $db, int $userUID, string $typeID, ?int $seconds, int $active = 1, string $org = '[default]'): void
{
    $statement = $db->prepare('REPLACE INTO `tblUserAccountTypes` (`userUID`, `orgHandle`, `accountTypeID`, `expiresAt`, `isActive`) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND), ?)'); // A NULL number of seconds gives a NULL time.
    $statement->bind_param('issii', $userUID, $org, $typeID, $seconds, $active); // Its values.
    $statement->execute(); // Written.
    $statement->close(); // Done.
}

/**
 * The role an account counts as now.
 *
 * @param  int $userUID  The account.
 * @return string
 */
function g2mlExpiry_effective(int $userUID): string
{
    return g2ml_signInAccountRole($userUID); // The code under test.
}

/**
 * An account with a role and, optionally, one grant; its grants are removed at the end of the run.
 *
 * @param  mysqli $db    The test database.
 * @param  string $role  The stored role.
 * @return array{uid: int, email: string}
 */
function g2mlExpiry_user(mysqli $db, string $role): array
{
    $user = g2mlSignInIt_user($db, $role); // The account.
    $uid  = $user['uid']; // Its number.

    register_shutdown_function(function () use ($uid): void // Removed at the end.
    {
        $connection = g2ml_test_connect(getenv('G2ML_TEST_DB_SOCKET'), g2ml_test_env('G2ML_TEST_DB_HOST', '127.0.0.1'), (int) g2ml_test_env('G2ML_TEST_DB_PORT', '3306'), g2ml_test_env('G2ML_TEST_DB_NAME', 'mwtools_Go2MyLink'), g2ml_test_env('G2ML_TEST_DB_USER', 'root'), g2ml_test_env('G2ML_TEST_DB_PASS', '')); // A fresh connection.

        if ($connection !== null) // Reached.
        {
            $connection->query('DELETE FROM `tblUserAccountTypes` WHERE `userUID` = ' . $uid); // Its grants.
            $connection->close(); // Done.
        }
    });

    return $user; // Who.
}

test('#382: which stored roles still count', function () use ($db): void
{
    $cases = [ // Stored role, grants [type, seconds, active], the role that counts.
        'global, set directly, no grant'          => ['GlobalAdmin', [], 'GlobalAdmin'],
        'global, set directly, only a user grant' => ['GlobalAdmin', [['user', null, 1]], 'GlobalAdmin'],
        'global, permanent grant'                 => ['GlobalAdmin', [['global-admin', null, 1]], 'GlobalAdmin'],
        'global, grant not yet run out'           => ['GlobalAdmin', [['global-admin', 3600, 1]], 'GlobalAdmin'],
        'global, grant run out'                   => ['GlobalAdmin', [['global-admin', -60, 1]], 'User'],
        'global, grant revoked'                   => ['GlobalAdmin', [['global-admin', null, 0]], 'User'],
        'admin, set directly, no grant'           => ['Admin', [], 'Admin'],
        'admin, grant run out'                    => ['Admin', [['admin', -60, 1]], 'User'],
        'admin, grant not yet run out'            => ['Admin', [['admin', 3600, 1]], 'Admin'],
        'admin, global grant run out only'        => ['Admin', [['global-admin', -60, 1]], 'Admin'],
        'user, global grant live, never promoted' => ['User', [['global-admin', null, 1]], 'User'],
    ];

    foreach ($cases as $name => $case) // Each one.
    {
        $user = g2mlExpiry_user($db, $case[0]); // The account.

        foreach ($case[1] as $grant) // Its grants.
        {
            g2mlExpiry_grant($db, $user['uid'], $grant[0], $grant[1], $grant[2]); // Written.
        }

        assert_same($case[2], g2mlExpiry_effective($user['uid']), $name); // What counts.
        assert_same($case[0], g2mlFollowIt_role($db, $user['uid']), $name . ': reading changed the stored role'); // Reading writes nothing.
    }

    $both = g2mlExpiry_user($db, 'GlobalAdmin'); // An expired global grant over a live Admin one.
    g2mlExpiry_grant($db, $both['uid'], 'global-admin', -60); // Run out.
    g2mlExpiry_grant($db, $both['uid'], 'admin', null); // Still held.
    assert_same('Admin', g2mlExpiry_effective($both['uid'])); // What is left.
});

test('#382: a request after the grant ran out loses the staff pages, and the stored role is written back on the live copy', function () use ($db): void
{
    g2mlGateTest_mark(''); // The address decides.
    $staff   = g2mlExpiry_user($db, 'GlobalAdmin'); // A global administrator.
    g2mlExpiry_grant($db, $staff['uid'], 'global-admin', 3600); // For an hour.
    $browser = g2mlFollowIt_signedIn($db, $staff['uid'], 'GlobalAdmin'); // Signed in, the session saying so.
    $path    = '/index.php?route=staff/test-access'; // A staff page.

    assert_same(200, g2mlDebugTest_raw('admin', 'admin.go2my.link', $path, $browser['cookie'])['status']); // Allowed while it lasts.

    g2mlExpiry_grant($db, $staff['uid'], 'global-admin', -60); // It runs out.
    g2mlGateTest_mark('live'); // The live copy writes the role back.

    try
    {
        $after = g2mlDebugTest_raw('admin', 'admin.go2my.link', $path, $browser['cookie']); // The next request.
        assert_same(403, $after['status'], $after['headers']); // Refused at once.
        assert_same('User', g2mlFollowIt_role($db, $staff['uid']), 'The stored role was not written back'); // Synced when seen.
        assert_same(1, (int) g2mlSignInIt_rowValue($db, $browser['token'], '`isActive`')); // Still signed in, as an ordinary person.
    }
    finally
    {
        g2mlGateTest_mark(''); // Unmarked.
    }
});

test('#382: a copy that is not live refuses too, but leaves the shared stored role alone', function () use ($db): void
{
    g2mlGateTest_mark(''); // Nothing marks the copy.
    $staff   = g2mlExpiry_user($db, 'GlobalAdmin'); // A global administrator.
    g2mlExpiry_grant($db, $staff['uid'], 'global-admin', -60); // Run out.
    $browser = g2mlFollowIt_signedIn($db, $staff['uid'], 'GlobalAdmin', 'alpha'); // On alpha.

    $answer = g2mlDebugTest_raw('admin', 'alpha.admin.go2my.link', '/index.php', $browser['cookie']); // A test site's dashboard.
    assert_same(403, $answer['status'], $answer['headers']); // The gate lets only administrators and named people in.
    assert_same('GlobalAdmin', g2mlFollowIt_role($db, $staff['uid'])); // Not written from a test copy.
});

test('#382: a directly set global administrator keeps the staff pages and the stored role', function () use ($db): void
{
    g2mlGateTest_mark('live'); // The live copy, which writes roles back.

    try
    {
        $direct  = g2mlExpiry_user($db, 'GlobalAdmin'); // No grant row.
        $browser = g2mlFollowIt_signedIn($db, $direct['uid'], 'GlobalAdmin'); // Signed in.
        assert_same(200, g2mlDebugTest_raw('admin', 'admin.go2my.link', '/index.php?route=staff/test-access', $browser['cookie'])['status']); // Allowed.
        assert_true(is_int(g2ml_roleSyncStored())); // The timed job's write.
        assert_true(syncEffectiveRole($direct['uid'])); // And the one after a grant change.
        assert_same('GlobalAdmin', g2mlFollowIt_role($db, $direct['uid'])); // Kept.
    }
    finally
    {
        g2mlGateTest_mark(''); // Unmarked.
    }
});

test('#382: a kept sign-in that comes back from its cookie after the grant ran out is an ordinary one', function () use ($db): void
{
    g2mlGateTest_mark(''); // The address decides.
    $staff = g2mlExpiry_user($db, 'GlobalAdmin'); // A global administrator...
    g2mlExpiry_grant($db, $staff['uid'], 'global-admin', -60); // ...whose grant has run out.
    $token = g2mlSignInIt_row($db, $staff['uid'], ['expires' => 20 * 3600]); // A kept sign-in.

    $answer = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=staff/test-access', [], 'G2ML_SIGNIN=' . $token); // Only the cookie.
    assert_same(403, $answer['status'], $answer['headers']); // Signed in, without the powers.
});

test('#382: the programming interface refuses the key of an owner whose grant ran out', function () use ($db): void
{
    g2mlGateTest_mark(''); // Local rules for "localhost".
    $owner = g2mlExpiry_user($db, 'GlobalAdmin'); // A global administrator...
    g2mlExpiry_grant($db, $owner['uid'], 'global-admin', 3600); // ...for an hour.
    $made = g2ml_apiGenerateKey($owner['uid'], '[default]', 'Expiry', ['urls:read'], null); // Their key.
    assert_true($made['success'], json_encode($made)); // Made.
    $headers = ['Authorization' => 'Bearer ' . $made['plaintextKey']]; // As a program sends it.
    $path    = '/api/v1/index.php?_apiroute=ping'; // The smallest request.

    $before = g2mlGateTest_request('main', 'localhost', $path, [], '', $headers); // While it lasts.
    assert_same(200, $before['status'], $before['body']); // Works.

    g2mlExpiry_grant($db, $owner['uid'], 'global-admin', -60); // It runs out; the stored role still says GlobalAdmin.
    $after = g2mlGateTest_request('main', 'localhost', $path, [], '', $headers); // The next call.
    assert_same(401, $after['status'], $after['body']); // Refused at once.
    assert_false(g2ml_apiGenerateKey($owner['uid'], '[default]', 'Expiry 2', ['urls:read'], null)['success'], 'A new key was made'); // No new one.

    $db->query('DELETE FROM `tblAPIKeys` WHERE `userUID` = ' . $owner['uid']); // Removed.
});

test('#382: the other places that read the role: granting, analytics, the breach response and e-mails', function () use ($db): void
{
    $saved = $_SESSION; // The run's own session values.
    $staff = g2mlExpiry_user($db, 'GlobalAdmin'); // A global administrator...
    g2mlExpiry_grant($db, $staff['uid'], 'global-admin', -60); // ...whose grant has run out.

    try
    {
        assert_false(canGrantAccountType($staff['uid'], 'global-admin', '[default]'), 'An expired administrator can still grant'); // No.
        assert_false(_g2ml_analyticsIsGlobalAdmin($staff['uid'])); // Plan limits apply again.
        assert_same('not_named', g2ml_testGateAccountLookup($staff['uid'], 'alpha', null)); // Test sites: no longer let in as staff.
        $_SESSION = ['user_uid' => $staff['uid'], 'session_token' => g2mlSignInIt_row($db, $staff['uid'], ['ticked' => 0, 'expires' => 3600])]; // Signed in.
        assert_same(0, g2ml_signedInGlobalAdminUID()); // No debug output or staff changes.
        $listed = dbSelect('SELECT `u`.`userUID` FROM `tblUsers` AS `u` WHERE ' . g2ml_effectiveRoleSQL('u') . " = 'GlobalAdmin' AND `u`.`userUID` = ?", 'i', [$staff['uid']]); // As the timed-jobs notice asks.
        assert_same(0, count($listed)); // Not e-mailed.
    }
    finally
    {
        $_SESSION = $saved; // As it was.
    }
});

test('#382: an expired Admin grant stops an organisation key, and giving it again renews it', function () use ($db): void
{
    $person = g2mlExpiry_user($db, 'Admin'); // An organisation administrator...
    g2mlExpiry_grant($db, $person['uid'], 'admin', -60); // ...whose grant has run out.

    assert_false(g2ml_apiOwnerMayHoldKey(['orgHandle' => '[default]', 'role' => g2mlExpiry_effective($person['uid'])], '[default]')); // No key.
    assert_true(assignAccountType($person['uid'], 'admin', '[default]')['success']); // Given again.
    assert_same('Admin', g2mlExpiry_effective($person['uid']), 'Giving an expired type again did not renew it'); // Counts again.
    assert_same('Admin', g2mlFollowIt_role($db, $person['uid'])); // Stored too.
    assert_same(null, $db->query('SELECT `expiresAt` FROM `tblUserAccountTypes` WHERE `userUID` = ' . $person['uid'] . " AND `accountTypeID` = 'admin'")->fetch_row()[0]); // With the new expiry: never.
});

test('#382: the timed job, called at its address, writes expired roles back and leaves the rest', function () use ($db): void
{
    $saved = g2mlTimedJobsTest_saveSettings($db, G2ML_TIMED_JOBS_TEST_SETTINGS); // Put back afterwards.
    $token = bin2hex(random_bytes(32)); // A token.

    $expired = g2mlExpiry_user($db, 'GlobalAdmin'); // Run out.
    g2mlExpiry_grant($db, $expired['uid'], 'global-admin', -60);
    $direct = g2mlExpiry_user($db, 'GlobalAdmin'); // Set directly.
    $admin  = g2mlExpiry_user($db, 'Admin'); // An expired organisation administrator.
    g2mlExpiry_grant($db, $admin['uid'], 'admin', -60);

    try
    {
        g2mlTimedJobsTest_store($db, 'cron.enabled', '1'); // On.
        g2mlTimedJobsTest_store($db, 'cron.dispatch_token_hash', g2ml_timedJobsHashToken($token)); // The token.
        g2mlTimedJobsTest_store($db, 'retention.enforcement_enabled', '0'); // The role write-back runs whatever this says.
        g2mlTimedJobsTest_mark('live'); // Only the live copy runs jobs.

        $answer = g2mlTimedJobsTest_call('admin.go2my.link', '/cron.php?job=retention', ['X-G2ML-Cron-Token' => $token]); // Called.
        assert_contains(' 200', $answer['status'], $answer['body']); // Ran.
        assert_contains('"expiredRoles"', $answer['body']); // Reported.

        assert_same('User', g2mlFollowIt_role($db, $expired['uid'])); // Written back.
        assert_same('User', g2mlFollowIt_role($db, $admin['uid'])); // Written back.
        assert_same('GlobalAdmin', g2mlFollowIt_role($db, $direct['uid'])); // Left alone.
    }
    finally
    {
        g2mlTimedJobsTest_mark(''); // Unmarked.
        g2mlTimedJobsTest_restoreSettings($db, $saved); // As they were.
        $db->query('DELETE FROM `tblScheduledJobRuns`'); // The run's record.
    }
});

test('#382: a database fault promotes and demotes nobody', function () use ($db): void
{
    $direct = g2mlExpiry_user($db, 'GlobalAdmin'); // Set directly.
    $person = g2mlExpiry_user($db, 'User'); // With a live global grant, never synced.
    g2mlExpiry_grant($db, $person['uid'], 'global-admin', null);

    assert_true($db->query('RENAME TABLE `tblUserAccountTypes` TO `tblUserAccountTypes_382`') === true, $db->error); // The fault.

    try
    {
        assert_false(syncEffectiveRole($direct['uid'])); // Refused.
        assert_false(syncEffectiveRole($person['uid'])); // Refused.
        assert_false(g2ml_roleSyncStored()); // Refused.
        assert_same(['error' => 'query_failed'], g2ml_retentionSyncExpiredRoles()); // Reported as failed.
    }
    finally
    {
        $db->query('RENAME TABLE `tblUserAccountTypes_382` TO `tblUserAccountTypes`'); // Back.
    }

    assert_same('GlobalAdmin', g2mlFollowIt_role($db, $direct['uid'])); // Unchanged.
    assert_same('User', g2mlFollowIt_role($db, $person['uid'])); // Unchanged.
});

test('#382: a test site without migration 058 says why it lists and signs out no devices', function () use ($db): void
{
    g2mlGateTest_mark(''); // The address decides: alpha.
    $staff   = g2mlExpiry_user($db, 'GlobalAdmin'); // Let through the gate.
    $browser = g2mlFollowIt_signedIn($db, $staff['uid'], 'GlobalAdmin', 'alpha'); // Signed in.
    $other   = g2mlSignInIt_row($db, $staff['uid'], ['ticked' => 0, 'expires' => 3600]); // A live sign-in.

    assert_true($db->query('ALTER TABLE `tblUserSessions` RENAME COLUMN `copyName` TO `copyName_382`') === true, $db->error); // As before 058.

    try
    {
        $page = g2mlDebugTest_raw('admin', 'alpha.admin.go2my.link', '/index.php?route=profile/sessions', $browser['cookie']); // The page.
        assert_same(200, $page['status'], $page['headers']); // Shown.
        assert_contains('a database update (number 058) has not been applied', $page['body']); // The reason.
        assert_false(str_contains($page['body'], 'No signed-in devices were found'), 'Claims there are none'); // Not claimed.

        $sent = g2mlDebugTest_raw('admin', 'alpha.admin.go2my.link', '/index.php?route=profile/sessions', g2mlDebugTest_mergeCookies($browser['cookie'], $page), ['action' => 'revoke_all_others']); // A form sent anyway.
        assert_contains('a database update (number 058) has not been applied', $sent['body']); // The reason, not "try again".
        assert_false(str_contains($sent['body'], 'Your other devices were not signed out'), 'The old message is still shown'); // Gone.
    }
    finally
    {
        $db->query('ALTER TABLE `tblUserSessions` RENAME COLUMN `copyName_382` TO `copyName`'); // Back.
    }

    assert_same(1, (int) g2mlSignInIt_rowValue($db, $other, '`isActive`')); // Untouched.
});
