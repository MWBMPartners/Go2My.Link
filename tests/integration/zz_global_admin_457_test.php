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
 * 🧪 Integration tests — adding and removing global administrators (#457, D-173)
 * ============================================================================
 *
 * g2ml_staffAddGlobalAdmin() and g2ml_staffRemoveGlobalAdmin()
 * (web/_functions/global_admin.php): who may use them, who may be chosen, the
 * rule that at least one usable global administrator always remains (also when
 * two removals happen at the same moment), what a removed person keeps, what
 * is recorded and who is told. Also here, as they share the same accounts:
 * the hold on erasing the last global administrator (#461, D-173), the limit
 * on wrong current passwords when changing a password (#462), and the review
 * points on the staff page.
 *
 * The rule counts EVERY account in the database, so while these tests run any
 * global administrator left by other files is suspended for the time and put
 * back afterwards.
 *
 * Every value is invented. Helper names start g2ml_457_.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #457
 * ============================================================================
 */

declare(strict_types=1); // Exact types only.

// $db comes from tests/run_integration.php.
if (!isset($db) || !($db instanceof mysqli)) // No database.
{
    return; // Nothing to run.
}

require_once dirname(__DIR__) . '/database_helpers.php'; // The shared helpers.

// The application's own database connection uses the same test database as the runner.
if (!defined('DB_HOST')) // Not yet defined by an earlier file.
{
    // Each constant, the environment variable it comes from, and what to use when that is empty.
    foreach (['DB_HOST' => ['G2ML_TEST_DB_HOST', '127.0.0.1'], 'DB_PORT' => ['G2ML_TEST_DB_PORT', '3306'], 'DB_NAME' => ['G2ML_TEST_DB_NAME', 'mwtools_Go2MyLink'], 'DB_USER' => ['G2ML_TEST_DB_USER', 'root'], 'DB_PASS' => ['G2ML_TEST_DB_PASS', '']] as $g2ml457Constant => [$g2ml457Variable, $g2ml457Default]) // Each setting.
    {
        $g2ml457Value = getenv($g2ml457Variable); // From the environment.

        // Use the default when the variable is empty.
        if ($g2ml457Value === false || $g2ml457Value === '') // Not set.
        {
            $g2ml457Value = $g2ml457Default; // The default.
        }

        // The port is a number.
        if ($g2ml457Constant === 'DB_PORT') // The port...
        {
            $g2ml457Value = (int) $g2ml457Value; // ...is a number.
        }

        define($g2ml457Constant, $g2ml457Value); // Under the site's own name.
    }

    // The character set the site uses.
    define('DB_CHARSET', 'utf8mb4'); // As the site uses.
}

// Load the code under test.
foreach (['db_connect', 'db_query', 'security', 'settings', 'activity_logger', 'email', 'auth', 'org', 'account_types', 'session', 'environment', 'main_site_url', 'admin_account_events', 'global_admin', 'data_rights', 'cron'] as $g2ml457Name) // Each file.
{
    require_once dirname(__DIR__, 2) . '/web/_functions/' . $g2ml457Name . '.php'; // Loaded.
}

// The invented password.
const G2ML_457_PASSWORD = 'Invented-Staff-Password-457'; // Invented.

/**
 * Make an account, with a 'global-admin' grant for a global administrator.
 *
 * @param  string $role     Stored role.
 * @param  array  $changes  Column => value instead of the defaults; 'grant' => false for none.
 * @return int
 */
function g2ml_457_user(string $role = 'User', array $changes = []): int
{
    $name   = 'ga457' . bin2hex(random_bytes(5)); // A name of its own.
    $values = array_merge(['passwordHash' => g2ml_hashPassword(G2ML_457_PASSWORD), 'isActive' => 1, 'isSuspended' => 0, 'emailVerified' => 1, 'forcePasswordReset' => 0, 'orgHandle' => '[default]', 'grant' => true], $changes); // The defaults, then the changes.
    $id     = (int) dbInsert( // The account.
        'INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `role`, `isActive`, `isSuspended`, `emailVerified`, `forcePasswordReset`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', // Its columns.
        'sssssiiii', // Their types.
        [$values['orgHandle'], $name, $name . '@ga457.test', $values['passwordHash'], $role, $values['isActive'], $values['isSuspended'], $values['emailVerified'], $values['forcePasswordReset']] // Their values.
    );
    assert_true($id > 0, 'account made'); // It exists.

    // A global administrator normally holds the grant too.
    if ($role === 'GlobalAdmin' && $values['grant'] === true) // The usual shape.
    {
        g2ml_457_grant($id, 'global-admin', '[default]'); // With the grant.
    }

    return $id; // Its number.
}

/**
 * Give an account type directly.
 *
 * @param  int         $userUID
 * @param  string      $type
 * @param  string      $org
 * @param  int         $active
 * @param  string|null $expires  'future', 'past' or null.
 * @return void
 */
function g2ml_457_grant(int $userUID, string $type, string $org, int $active = 1, ?string $expires = null): void
{
    $sql = 'NULL'; // No end date.

    // A date relative to now.
    if ($expires === 'future') // Ending later.
    {
        $sql = 'DATE_ADD(NOW(), INTERVAL 1 DAY)'; // Tomorrow.
    }

    // Already run out.
    if ($expires === 'past') // Already ended.
    {
        $sql = 'DATE_SUB(NOW(), INTERVAL 1 DAY)'; // Yesterday.
    }

    assert_true(dbInsert('INSERT INTO `tblUserAccountTypes` (`userUID`, `orgHandle`, `accountTypeID`, `expiresAt`, `isActive`) VALUES (?, ?, ?, ' . $sql . ', ?)', 'issi', [$userUID, $org, $type, $active]) !== false, 'grant made'); // The row.
}

/**
 * The role that counts now.
 *
 * @param  int $userUID
 * @return string
 */
function g2ml_457_role(int $userUID): string
{
    return (string) dbSelectOne('SELECT ' . g2ml_effectiveRoleSQL('u') . ' AS `role` FROM `tblUsers` AS `u` WHERE `u`.`userUID` = ?', 'i', [$userUID])['role']; // As every check reads it.
}

/**
 * Run something signed in as an account, then put the session back.
 *
 * @param  int      $userUID
 * @param  callable $action
 * @return mixed
 */
function g2ml_457_as(int $userUID, callable $action): mixed
{
    $token = bin2hex(random_bytes(32)); // A sign-in token.
    dbInsert('INSERT INTO `tblUserSessions` (`userUID`, `sessionToken`, `expiresAt`, `isActive`) VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY), 1)', 'is', [$userUID, hash('sha256', $token)]); // Stored as the site stores it.
    $saved    = $_SESSION; // Kept to put back.
    $_SESSION = ['user_uid' => $userUID, 'session_token' => $token, 'user_role' => 'GlobalAdmin', 'user_org_handle' => '[default]']; // Signed in.

    // Always put the session back.
    try
    {
        return $action(); // The work.
    }
    finally // Whatever happened.
    {
        $_SESSION = $saved; // Put back.
    }
}

/**
 * Add or remove as somebody, with a fresh count of wrong passwords.
 *
 * @param  string $what      'add' or 'remove'.
 * @param  int    $actor
 * @param  int    $target
 * @param  string $password
 * @param  bool   $live
 * @return array
 */
function g2ml_457_do(string $what, int $actor, int $target, string $password = G2ML_457_PASSWORD, bool $live = true): array
{
    $root = sys_get_temp_dir() . '/g2ml_457_' . bin2hex(random_bytes(5)); // A private folder...
    mkdir($root . '/_auth_keys', 0700, true); // ...for the count of wrong passwords.

    // Always remove the folder.
    try
    {
        return g2ml_457_as($actor, function () use ($what, $root, $target, $password, $live): array // Signed in as them.
        {
            // Which of the two.
            if ($what === 'add') // Addition.
            {
                return g2ml_staffAddGlobalAdmin($root, $target, $password, time(), $live); // Asked.
            }

            return g2ml_staffRemoveGlobalAdmin($root, $target, $password, time(), $live); // Removal.
        });
    }
    finally // Whatever happened.
    {
        foreach ((array) glob($root . '/_auth_keys/{,.}[!.]*', GLOB_BRACE) as $file) // Each file.
        {
            @unlink((string) $file); // Removed.
        }

        // Remove the folders.
        @rmdir($root . '/_auth_keys'); // Then the folders,
        @rmdir($root); // both of them.
    }
}

/**
 * How many records of an action there are.
 *
 * @param  string $action
 * @return int
 */
function g2ml_457_records(string $action): int
{
    return (int) dbSelectOne('SELECT COUNT(*) AS `total` FROM `tblActivityLog` WHERE `logAction` = ?', 's', [$action])['total']; // Counted.
}

/**
 * Run a test with a clean set of accounts: other files' global administrators
 * are made unusable for the time and put back.
 *
 * @param  callable $work
 * @return void
 */
function g2ml_457_world(callable $work): void
{
    g2ml_457_clean(); // Start empty.
    $others = dbSelect("SELECT `userUID` FROM `tblUsers` WHERE `role` = 'GlobalAdmin' AND `isSuspended` = 0"); // Other files' administrators.

    // Set aside.
    foreach ((array) $others as $row) // Each.
    {
        dbUpdate('UPDATE `tblUsers` SET `isSuspended` = 1 WHERE `userUID` = ?', 'i', [(int) $row['userUID']]); // Set aside.
    }

    // Always put back.
    try
    {
        $work(); // The test.
    }
    finally // Whatever happened.
    {
        foreach ((array) $others as $row) // Each.
        {
            dbUpdate('UPDATE `tblUsers` SET `isSuspended` = 0 WHERE `userUID` = ?', 'i', [(int) $row['userUID']]); // Put back.
        }

        g2ml_457_clean(); // Leave nothing.
    }
}

/**
 * Remove everything these tests made.
 *
 * @return void
 */
function g2ml_457_clean(): void
{
    dbDelete("DELETE FROM `tblActivityLog` WHERE `logAction` IN ('global_admin_given', 'global_admin_removed')"); // The records.
    dbDelete("DELETE FROM `tblDataDeletionRequests` WHERE `userUID` IN (SELECT `userUID` FROM `tblUsers` WHERE `username` LIKE 'ga457%')"); // Erasure requests.
    dbDelete("DELETE FROM `tblUsers` WHERE `username` LIKE 'ga457%'"); // The accounts.
    dbDelete("DELETE FROM `tblOrganisations` WHERE `orgHandle` = 'org457test'"); // The organisation.
}

// Test: who may use it, and the password.
test('#457 global administrator: only a global administrator, on the live copy, with their password', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        $staff  = g2ml_457_user('GlobalAdmin'); // Staff.
        $second = g2ml_457_user('GlobalAdmin'); // Another.
        $plain  = g2ml_457_user('User'); // An ordinary account.
        $admin  = g2ml_457_user('Admin'); // An organisation administrator.

        // Every refusal, for both changes.
        foreach ([['add', $plain], ['remove', $second]] as [$what, $target]) // Both changes.
        {
            $before = g2ml_457_role($target); // Before.
            assert_false(g2ml_457_do($what, $plain, $target)['success'], $what . ': an ordinary account whose session claims to be staff'); // A session is not proof.
            assert_false(g2ml_457_do($what, $admin, $target)['success'], $what . ': an organisation administrator'); // Nor is an organisation role.
            assert_false(g2ml_457_do($what, $staff, $target, '')['success'], $what . ': no password'); // The password is needed,
            assert_false(g2ml_457_do($what, $staff, $target, 'wrong')['success'], $what . ': wrong password'); // and must be right.
            assert_false(g2ml_457_do($what, $staff, $target, G2ML_457_PASSWORD, false)['success'], $what . ': a test copy'); // Not on a test copy.
            assert_same($before, g2ml_457_role($target), $what . ' changed nothing'); // As it was.
        }

        assert_same(0, g2ml_457_records('global_admin_given') + g2ml_457_records('global_admin_removed')); // Not even recorded.
    });
});

// Test: wrong passwords are limited.
test('#457 global administrator: too many wrong passwords lock the change', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        $staff = g2ml_457_user('GlobalAdmin'); // Staff.
        $plain = g2ml_457_user('User'); // The target.
        $root  = sys_get_temp_dir() . '/g2ml_457_' . bin2hex(random_bytes(5)); // One folder for all the tries,
        mkdir($root . '/_auth_keys', 0700, true); // so they are counted together.

        $last = g2ml_457_as($staff, function () use ($root, $plain): array // Signed in.
        {
            // Many wrong tries, then the right one.
            for ($try = 0; $try < 30; $try++) // Thirty times.
            {
                g2ml_staffAddGlobalAdmin($root, $plain, 'wrong', time(), true); // Wrong.
            }

            return g2ml_staffAddGlobalAdmin($root, $plain, G2ML_457_PASSWORD, time(), true); // Right, but too late.
        });

        assert_false($last['success']); // Refused.
        assert_same('User', g2ml_457_role($plain)); // Unchanged.

        foreach ((array) glob($root . '/_auth_keys/{,.}[!.]*', GLOB_BRACE) as $file) // Tidy.
        {
            @unlink((string) $file); // Each file.
        }

        @rmdir($root . '/_auth_keys'); // The inner folder.
        @rmdir($root); // The outer one.
    });
});

// Test: which accounts may be added.
test('#457 global administrator: only an active, confirmed, not suspended, not erased account can be added', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        $staff   = g2ml_457_user('GlobalAdmin'); // Staff.
        $pending = g2ml_457_user('User'); // About to be erased.
        dbInsert("INSERT INTO `tblDataDeletionRequests` (`userUID`, `requestType`, `status`) VALUES (?, 'deletion', 'pending')", 'i', [$pending]); // The request.
        $cases = [ // Name => account.
            'no such account'          => 999999999, // A number nobody has.
            'switched off'             => g2ml_457_user('User', ['isActive' => 0]), // Inactive.
            'suspended'                => g2ml_457_user('User', ['isSuspended' => 1]), // Suspended.
            'unconfirmed'              => g2ml_457_user('User', ['emailVerified' => 0]), // Address not confirmed.
            'erased'                   => g2ml_457_user('User', ['passwordHash' => '']), // No password left.
            'waiting to be erased'     => $pending, // Erasure waiting.
            'already one'              => g2ml_457_user('GlobalAdmin'), // Nothing to add.
        ];

        // Each is refused and unchanged.
        foreach ($cases as $name => $target) // Each.
        {
            $result = g2ml_457_do('add', $staff, $target); // Tried.
            assert_false($result['success'], $name); // Refused,
            assert_true($result['error'] !== '', $name); // with a reason.
        }

        assert_same(0, g2ml_457_records('global_admin_given')); // Nothing recorded.
    });
});

// Test: a successful addition.
test('#457 global administrator: adding gives the role and its grant, ends old sign-ins, records with logging off and tells all', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        $staff  = g2ml_457_user('GlobalAdmin'); // Staff.
        $other  = g2ml_457_user('GlobalAdmin'); // A second.
        $target = g2ml_457_user('User'); // The new one.
        dbInsert('INSERT INTO `tblUserSessions` (`userUID`, `sessionToken`, `expiresAt`, `isActive`) VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY), 1)', 'is', [$target, hash('sha256', 'old' . $target)]); // A sign-in they already had.

        // Logging off and "do not track": a staff action is kept all the same.
        $_SERVER['HTTP_DNT'] = '1'; // Asks not to be tracked.
        getSetting('analytics.log_activity', true); // Load the settings,
        $settings = $GLOBALS['_g2ml_settings_cache']; // keep them,
        $GLOBALS['_g2ml_settings_cache']['System']['analytics.log_activity'] = false; // and switch logging off.
        $result = g2ml_457_do('add', $staff, $target); // Add.
        unset($_SERVER['HTTP_DNT']); // Put the header back.
        $GLOBALS['_g2ml_settings_cache'] = $settings; // And the settings.

        assert_true($result['success'], $result['error']); // Worked.
        assert_same('GlobalAdmin', g2ml_457_role($target)); // Counts now.
        assert_same(1, (int) dbSelectOne("SELECT `isActive` FROM `tblUserAccountTypes` WHERE `userUID` = ? AND `accountTypeID` = 'global-admin'", 'i', [$target])['isActive']); // With its grant.
        assert_same(0, (int) dbSelectOne('SELECT COUNT(*) AS `total` FROM `tblUserSessions` WHERE `userUID` = ? AND `isActive` = 1', 'i', [$target])['total']); // Old sign-ins ended.
        $record = dbSelectOne("SELECT `userUID`, `logData` FROM `tblActivityLog` WHERE `logAction` = 'global_admin_given' AND `logStatus` = 'success'"); // The record.
        assert_same($staff, (int) $record['userUID']); // By the person who did it.
        assert_contains((string) $target, (string) $record['logData']); // About the person changed.
        $expected = []; // Who should be told.

        // Staff, the other and the new one are all told.
        foreach ([$staff, $other, $target] as $id) // Each.
        {
            $expected[] = (string) dbSelectOne('SELECT `email` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$id])['email']; // Their address.
        }

        sort($expected); // Same order.
        $told = $result['tell']['addresses']; // Who would be told.
        sort($told); // Same order.
        assert_same($expected, $told); // The same people.
    });
});

// Test: an organisation administrator keeps that role when the global one is taken back.
test('#457 global administrator: removing gives back the organisation role, keeps the records and ends the sign-ins', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        dbInsert("INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `tierID`, `isActive`) VALUES ('org457test', 'Organisation 457', 'free', 1)"); // An organisation.
        $staff  = g2ml_457_user('GlobalAdmin'); // Staff.
        $orgAdm = g2ml_457_user('Admin', ['orgHandle' => 'org457test']); // No 'admin' grant row: role set directly.

        assert_true(g2ml_457_do('add', $staff, $orgAdm)['success']); // Promoted.
        dbInsert('INSERT INTO `tblUserSessions` (`userUID`, `sessionToken`, `expiresAt`, `isActive`) VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY), 1)', 'is', [$orgAdm, hash('sha256', 'new' . $orgAdm)]); // A sign-in made as a global administrator.

        $result = g2ml_457_do('remove', $staff, $orgAdm); // Taken back.
        assert_true($result['success'], $result['error']); // Worked.
        assert_same('Admin', g2ml_457_role($orgAdm)); // Their organisation role is back.
        assert_same(false, g2ml_orgIsGlobalAdmin($orgAdm)); // Not by any other test either.
        $grant = dbSelectOne("SELECT `isActive` FROM `tblUserAccountTypes` WHERE `userUID` = ? AND `accountTypeID` = 'global-admin'", 'i', [$orgAdm]); // The grant.
        assert_same(0, (int) $grant['isActive'], 'the grant is kept and switched off'); // Still there.
        assert_same(0, (int) dbSelectOne('SELECT COUNT(*) AS `total` FROM `tblUserSessions` WHERE `userUID` = ? AND `isActive` = 1', 'i', [$orgAdm])['total']); // Signed out.
        assert_same(1, g2ml_457_records('global_admin_removed') - 1, 'started and success'); // Two records.
        $email = (string) dbSelectOne('SELECT `email` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$orgAdm])['email']; // Their address.
        assert_true(in_array($email, $result['tell']['addresses'], true), 'the removed person is told too'); // Told.

        // A stale reading taken before the removal cannot bring the role back.
        dbUpdate("UPDATE `tblUsers` SET `role` = 'GlobalAdmin' WHERE `userUID` = ?", 'i', [$orgAdm]); // Put the old stored role back.
        assert_same('Admin', g2ml_457_role($orgAdm), 'the organisation role, not the global one'); // It gives nothing.
    });
});

// Test: a directly-set administrator (no grant row) can be removed and stays removed.
test('#457 global administrator: removing a role set straight in the database leaves a switched-off record', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        $staff  = g2ml_457_user('GlobalAdmin'); // Staff.
        $direct = g2ml_457_user('GlobalAdmin', ['grant' => false]); // No grant row.

        $result = g2ml_457_do('remove', $staff, $direct); // Removed.
        assert_true($result['success'], $result['error']); // Worked.
        assert_same('User', g2ml_457_role($direct)); // Gone.
        dbUpdate("UPDATE `tblUsers` SET `role` = 'GlobalAdmin' WHERE `userUID` = ?", 'i', [$direct]); // A stale write,
        assert_same('User', g2ml_457_role($direct)); // which counts for nothing.
        dbUpdate("UPDATE `tblUsers` SET `role` = 'User' WHERE `userUID` = ?", 'i', [$direct]); // Put right again.
        assert_false(g2ml_457_do('remove', $staff, $direct)['success'], 'nothing left to remove'); // Refused.
    });
});

// Test: the last usable one stays.
test('#457 global administrator: no removal may leave no usable global administrator', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        $staff = g2ml_457_user('GlobalAdmin'); // The only one.
        assert_false(g2ml_457_do('remove', $staff, $staff)['success'], 'removing oneself as the only one'); // Nobody else yet.

        // None of these others is usable.
        g2ml_457_user('GlobalAdmin', ['isActive' => 0]); // Switched off.
        g2ml_457_user('GlobalAdmin', ['isSuspended' => 1]); // Suspended.
        g2ml_457_user('GlobalAdmin', ['emailVerified' => 0]); // Unconfirmed.
        g2ml_457_user('GlobalAdmin', ['passwordHash' => '']); // Erased.
        g2ml_457_user('GlobalAdmin', ['passwordHash' => '[INVALIDATED]']); // Passwords cancelled.
        g2ml_457_user('GlobalAdmin', ['forcePasswordReset' => 1]); // Told to set a new one.
        $expired = g2ml_457_user('GlobalAdmin', ['grant' => false]); // Stored role, grant run out.
        g2ml_457_grant($expired, 'global-admin', '[default]', 1, 'past'); // Run out.
        $revoked = g2ml_457_user('GlobalAdmin', ['grant' => false]); // Another stored role...
        g2ml_457_grant($revoked, 'global-admin', '[default]', 0); // ...with its grant switched off.
        $temporary = g2ml_457_user('GlobalAdmin', ['grant' => false]); // Good today, gone tomorrow.
        g2ml_457_grant($temporary, 'global-admin', '[default]', 1, 'future'); // Ends tomorrow.
        $hidden = g2ml_457_user('User'); // A live grant the stored role does not show.
        g2ml_457_grant($hidden, 'global-admin', '[default]'); // Granted, stored as User.
        $erasing = g2ml_457_user('GlobalAdmin'); // About to be erased.
        dbInsert("INSERT INTO `tblDataDeletionRequests` (`userUID`, `requestType`, `status`) VALUES (?, 'deletion', 'pending')", 'i', [$erasing]); // The request.

        $result = g2ml_457_do('remove', $staff, $staff); // Try to leave.
        assert_false($result['success'], 'none of the others counts'); // Refused,
        assert_same(g2ml_words('global_admins.error_last', 'Nothing changed. At least one other global administrator who can sign in must remain.'), $result['error']); // for this reason.
        assert_same('GlobalAdmin', g2ml_457_role($staff)); // Unchanged.
        assert_same(0, g2ml_457_records('global_admin_removed')); // Nothing recorded.

        // A stale or hidden one may still be tidied away while a usable one remains.
        assert_true(g2ml_457_do('remove', $staff, $hidden)['success'], 'the hidden grant'); // Tidied.
        assert_true(g2ml_457_do('remove', $staff, $expired)['success'], 'the expired grant'); // Tidied.

        // With a second usable one, removing oneself works.
        $second = g2ml_457_user('GlobalAdmin'); // A second real one.
        $result = g2ml_457_do('remove', $staff, $staff); // Leave.
        assert_true($result['success'], $result['error']); // Worked.
        assert_true($result['self']); // Said so.
        assert_same('User', g2ml_457_role($staff)); // Gone.
        assert_same('GlobalAdmin', g2ml_457_role($second)); // The other stays.
    });
});

// Test: two removals at the same moment.
test('#457 global administrator: two removals at the same moment cannot remove both', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        // Each pair is [who asks, who is removed]: each other, then each themself.
        foreach (['each other', 'themselves'] as $how) // Both ways.
        {
            $one = g2ml_457_user('GlobalAdmin'); // One.
            $two = g2ml_457_user('GlobalAdmin'); // Two.

            // Slow the write down, so both are certainly in progress at once.
            assert_true(dbRawQuery('CREATE TRIGGER `g2ml_457_slow` BEFORE UPDATE ON `tblUserAccountTypes` FOR EACH ROW DO SLEEP(2)') !== false); // A pause inside the write.

            // Always drop it.
            try
            {
                $pairs = [[$one, $two], [$two, $one]]; // A removes B while B removes A.

                // Each removes themself instead.
                if ($how === 'themselves') // The other way.
                {
                    $pairs = [[$one, $one], [$two, $two]]; // Each leaves.
                }

                $running = []; // The two processes.

                foreach ($pairs as [$actor, $target]) // Each.
                {
                    $pipes   = []; // Its output.
                    $command = [PHP_BINARY, dirname(__DIR__) . '/fixtures/global_admin_race_worker.php', (string) $actor, (string) $target, G2ML_457_PASSWORD]; // The command, no shell.
                    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes); // Started.
                    assert_true(is_resource($process)); // It started.
                    $running[] = [$process, $pipes]; // Kept.
                }

                $answers = []; // What each said.

                foreach ($running as [$process, $pipes]) // Each.
                {
                    $output    = trim((string) stream_get_contents($pipes[1])); // Its answer.
                    $errors    = (string) stream_get_contents($pipes[2]); // Any complaint.
                    proc_close($process); // Ended.
                    assert_true($output === 'yes' || $output === 'no', 'worker said: ' . $output . ' ' . $errors); // A real answer.
                    $answers[] = $output; // Kept.
                }
            }
            finally // Whatever happened.
            {
                dbRawQuery('DROP TRIGGER `g2ml_457_slow`'); // The pause goes.
            }

            sort($answers); // Either order.
            assert_same(['no', 'yes'], $answers, $how); // Exactly one worked.
            $left = (int) (g2ml_457_role($one) === 'GlobalAdmin') + (int) (g2ml_457_role($two) === 'GlobalAdmin'); // How many are left.
            assert_same(1, $left, $how); // One.
            dbDelete("DELETE FROM `tblUsers` WHERE `username` LIKE 'ga457%'"); // Clear for the next way.
        }
    });
});

// Test: the lists.
test('#457 global administrator: the page lists every holder, and the search finds only accounts not already one', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        $staff  = g2ml_457_user('GlobalAdmin'); // Staff.
        $hidden = g2ml_457_user('User'); // Stored as User...
        g2ml_457_grant($hidden, 'global-admin', '[default]'); // ...with a live grant.
        $plain = g2ml_457_user('User'); // Ordinary.
        $gone  = g2ml_457_user('GlobalAdmin', ['passwordHash' => '']); // Erased.
        $listed = []; // Number => counts.

        foreach (g2ml_globalAdminList() as $row) // Each.
        {
            $listed[(int) $row['userUID']] = (int) $row['usable']; // Kept.
        }

        assert_same(1, $listed[$staff]); // Counts.
        assert_same(0, $listed[$hidden]); // Listed, does not count.
        assert_false(isset($listed[$plain]) || isset($listed[$gone])); // Not listed.

        $found = []; // Numbers found.

        foreach (g2ml_globalAdminCandidates('ga457')['accounts'] as $row) // Each.
        {
            $found[] = (int) $row['userUID']; // Kept.
        }

        assert_true(in_array($plain, $found, true)); // Ordinary accounts are offered.
        assert_false(in_array($staff, $found, true) || in_array($gone, $found, true)); // Holders and erased ones are not.
        assert_same([], g2ml_globalAdminCandidates('ga457%')['accounts'], 'the percent sign is only itself'); // No wildcard.
    });
});

// Test: over a real web server, where the database connection is closed when the script ends.
test('#457 global administrator: the page over a real server makes the change and then sends the notices', function () use ($db): void
{
    // The shared copy of the site and its helpers.
    if (!function_exists('g2mlDebugTest_site'))
    {
        require_once __DIR__ . '/debug_access_test.php'; // Load them.
    }

    g2ml_457_world(function () use ($db): void
    {
        $site    = g2mlDebugTest_site(); // A temporary copy, served.
        $channel = $site['web'] . '/.g2ml-channel'; // Which copy it says it is.
        file_put_contents($channel, 'live'); // Only the live copy changes anything.

        // Always take the mark away again.
        try
        {
            $session = g2mlDebugTest_signIn($db, 'GlobalAdmin', 'GlobalAdmin'); // Staff.
            dbUpdate("UPDATE `tblUsers` SET `passwordHash` = ? WHERE `username` LIKE 'dbg319%' AND `role` = 'GlobalAdmin'", 's', [g2ml_hashPassword(G2ML_457_PASSWORD)]); // Give them a password.
            $target = g2ml_457_user('User'); // To be added.
            $cookie = g2ml_sessionCookieName(g2ml_environmentForHost('admin.go2my.link')) . '=' . $session; // As a browser holds it.
            $path   = '/index.php?route=staff/global-administrators'; // The page.
            $page   = g2mlDebugTest_raw('admin', 'admin.go2my.link', $path . '&find=ga457', $cookie); // Search.
            assert_same(200, $page['status']); // Shown.
            $cookie = g2mlDebugTest_mergeCookies($cookie, $page); // Any new cookie.
            preg_match_all('~<form\b.*?</form>~s', $page['body'], $forms); // Each form, one at a time (the list can be long).
            $adds = array_values(array_filter($forms[0], function (string $one): bool { return str_contains($one, 'name="change" value="add"'); })); // The add form.
            assert_same(1, count($adds), 'the add form'); // Just one.
            preg_match_all('~<input type="hidden" name="([^"]+)" value="([^"]*)">~', $adds[0], $hidden, PREG_SET_ORDER); // Its hidden fields.
            $fields = ['change' => 'add', 'account' => (string) $target, 'current_password' => G2ML_457_PASSWORD]; // What the form sends with its hidden fields.

            foreach ($hidden as $field) // Each hidden one.
            {
                $fields[$field[1]] = $field[2]; // Sent back as a browser does.
            }

            dbDelete("DELETE FROM `tblActivityLog` WHERE `logAction` = 'send_email'"); // Count from nothing.
            $answer = g2mlDebugTest_raw('admin', 'admin.go2my.link', $path, $cookie, $fields); // Press.
            assert_same(303, $answer['status']); // Changed, and sent on.
            assert_same('GlobalAdmin', g2ml_457_role($target)); // Done.
            $sent = 0; // Attempts written down.

            // The sending happens after the answer, so wait a little for it.
            for ($try = 0; $try < 100 && $sent === 0; $try++)
            {
                usleep(100000); // A tenth of a second.
                $sent = (int) dbSelectOne("SELECT COUNT(*) AS `total` FROM `tblActivityLog` WHERE `logAction` = 'send_email'")['total']; // Accepted or refused, each is recorded.
            }

            assert_true($sent >= 1, 'no message was ever handed to the mail system'); // Told.
        }
        finally
        {
            @unlink($channel); // As the other tests expect it.
            dbDelete("DELETE FROM `tblUsers` WHERE `username` LIKE 'dbg319%' AND `role` = 'GlobalAdmin' AND `firstName` = 'Debug' AND `passwordHash` <> 'x'"); // The account made here.
        }
    });
});

// ============================================================================
// Review points on #457
// ============================================================================

/**
 * The stored e-mail address of an account.
 *
 * @param  int $userUID
 * @return string
 */
function g2ml_457_email(int $userUID): string
{
    return (string) dbSelectOne('SELECT `email` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$userUID])['email']; // As stored.
}

/**
 * Serve a temporary copy of the site as the live one, run something against
 * it, and take the live mark away again.
 *
 * @param  callable $work  Given a function that asks the site as one account.
 * @return void
 */
function g2ml_457_live_site(callable $work): void
{
    // The shared copy of the site and its helpers.
    if (!function_exists('g2mlDebugTest_site')) // Not loaded yet.
    {
        require_once __DIR__ . '/debug_access_test.php'; // Load them.
    }

    $site    = g2mlDebugTest_site(); // A temporary copy, served.
    $channel = $site['web'] . '/.g2ml-channel'; // Which copy it says it is.
    file_put_contents($channel, 'live'); // Only the live copy changes anything.

    // Sign in as an account, then ask for pages as a browser would.
    $browser = function (int $userUID) use ($site): callable // One browser each.
    {
        $token = bin2hex(random_bytes(32)); // Their sign-in.
        $name  = 'ga457' . bin2hex(random_bytes(8)); // Their PHP session.
        $data  = ''; // The session file's text.
        dbUpdate('UPDATE `tblUsers` SET `termsAcceptedAt` = NOW() WHERE `userUID` = ?', 'i', [$userUID]); // Or every page asks them first.
        dbInsert('INSERT INTO `tblUserSessions` (`userUID`, `sessionToken`, `expiresAt`, `isActive`) VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY), 1)', 'is', [$userUID, hash('sha256', $token)]); // Stored as the site stores it.

        foreach (['user_uid' => $userUID, 'session_token' => $token, 'user_role' => 'GlobalAdmin', 'user_org_handle' => '[default]', '_g2ml_session_created' => time()] as $key => $value) // What the site reads.
        {
            $data .= $key . '|' . serialize($value); // As PHP writes it.
        }

        file_put_contents($site['sessions'] . '/sess_' . $name, $data); // Ready for the first request.
        $cookie = g2ml_sessionCookieName(g2ml_environmentForHost('admin.go2my.link')) . '=' . $name; // As a browser holds it.

        return function (string $path, ?array $fields = null) use (&$cookie): array // One request.
        {
            if ($fields === null) // Only looking.
            {
                $fields = []; // Nothing to send.
            }

            $page   = g2mlDebugTest_raw('admin', 'admin.go2my.link', $path, $cookie, $fields); // Asked.
            $cookie = g2mlDebugTest_mergeCookies($cookie, $page); // Keep any new cookie.

            return $page; // Status and body.
        };
    };

    // Always take the mark away again.
    try
    {
        $work($browser); // The test.
    }
    finally // Whatever happened.
    {
        @unlink($channel); // As the other tests expect it.
    }
}

/**
 * Fill in one form of a page as a browser would: its hidden fields and the
 * values given.
 *
 * @param  string $body    The page.
 * @param  string $marker  Text only the wanted form holds.
 * @param  array  $values  What the person types or ticks.
 * @return array<string, string>
 */
function g2ml_457_form(string $body, string $marker, array $values): array
{
    preg_match_all('~<form\b.*?</form>~s', $body, $forms); // Each form.
    $wanted = array_values(array_filter($forms[0], function (string $one) use ($marker): bool { return str_contains($one, $marker); })); // The one asked for.
    assert_true(count($wanted) === 1, 'no single form holds: ' . $marker); // Just one.
    preg_match_all('~<input type="hidden" name="([^"]+)" value="([^"]*)">~', $wanted[0], $hidden, PREG_SET_ORDER); // Its hidden fields.

    foreach ($hidden as $field) // Each hidden one.
    {
        $values[$field[1]] = $field[2]; // Sent back as a browser does.
    }

    return $values; // Ready to send.
}

// The staff page's address inside the test copy.
const G2ML_457_PAGE = '/index.php?route=staff/global-administrators';

test('#457 review: the person changed is e-mailed first, and the message says who made the change', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        $staff  = g2ml_457_user('GlobalAdmin'); // Staff.
        g2ml_457_user('GlobalAdmin'); // Another, told too.
        $target = g2ml_457_user('User'); // The one changed.
        $name   = (string) dbSelectOne('SELECT `username` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$staff])['username']; // Who acts.

        foreach (['add', 'remove'] as $what) // Both changes.
        {
            $result = g2ml_457_do($what, $staff, $target); // Change.
            assert_true($result['success'], $result['error']); // Worked.
            assert_same(g2ml_457_email($target), $result['tell']['addresses'][0], $what . ': the person changed comes first'); // Sending stops after a time limit.
            assert_contains($name, implode(' ', $result['tell']['lines']), $what . ': who did it'); // Named.
        }
    });
});

test('#457 review: adding makes a role with an end date permanent', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        $staff     = g2ml_457_user('GlobalAdmin'); // Staff.
        $temporary = g2ml_457_user('GlobalAdmin', ['grant' => false]); // Ends tomorrow.
        g2ml_457_grant($temporary, 'global-admin', '[default]', 1, 'future'); // With an end.

        $result = g2ml_457_do('add', $staff, $temporary); // Made permanent.
        assert_true($result['success'], $result['error']); // Worked.
        assert_same(null, dbSelectOne("SELECT `expiresAt` FROM `tblUserAccountTypes` WHERE `userUID` = ? AND `accountTypeID` = 'global-admin'", 'i', [$temporary])['expiresAt'], 'the end date is gone'); // No end now.
    });
});

test('#457 review: with no record written, nothing is changed', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        $staff  = g2ml_457_user('GlobalAdmin'); // Staff.
        $second = g2ml_457_user('GlobalAdmin'); // To be removed.
        $plain  = g2ml_457_user('User'); // To be added.
        assert_true(dbRawQuery("CREATE TRIGGER `g2ml_457_norecord` BEFORE INSERT ON `tblActivityLog` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no records'") !== false); // The log refuses.

        // Always drop it.
        try
        {
            foreach ([['add', $plain, 'User'], ['remove', $second, 'GlobalAdmin']] as [$what, $target, $role]) // Both changes.
            {
                $result = g2ml_457_do($what, $staff, $target); // Tried.
                assert_false($result['success'], $what); // Refused.
                assert_same(g2ml_words('global_admins.error_record', 'Nothing changed, because this could not be written to the activity log.'), $result['error'], $what); // For this reason.
                assert_same($role, g2ml_457_role($target), $what); // Unchanged.
            }
        }
        finally // Whatever happened.
        {
            dbRawQuery('DROP TRIGGER `g2ml_457_norecord`'); // The log works again.
        }
    });
});

test('#457 review: somebody who loses the role while their request waits for the lock changes nothing', function () use ($db): void
{
    g2ml_457_world(function () use ($db): void // A clean set.
    {
        $actor  = g2ml_457_user('GlobalAdmin'); // Asks, then loses the role while waiting.
        $target = g2ml_457_user('GlobalAdmin'); // Would be removed.
        g2ml_457_user('GlobalAdmin'); // A third, so the last-one rule would allow the removal.
        $lock = 'SELECT %s(' . G2ML_GLOBAL_ADMIN_LOCK_SQL . '%s) AS `got`'; // Taking and giving back.
        assert_same(1, (int) $db->query(sprintf($lock, 'GET_LOCK', ', 5'))->fetch_assoc()['got']); // Held by the test.
        $command = [PHP_BINARY, dirname(__DIR__) . '/fixtures/global_admin_race_worker.php', (string) $actor, (string) $target, G2ML_457_PASSWORD]; // The removal, no shell.
        $pipes   = []; // Its output.
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes); // Started.

        // Always give the lock back.
        try
        {
            $waiting = 0; // Is it at the lock?

            for ($try = 0; $try < 80 && $waiting === 0; $try++) // Up to eight seconds.
            {
                usleep(100000); // A tenth of a second.
                $waiting = (int) $db->query("SELECT COUNT(*) AS `total` FROM `information_schema`.`PROCESSLIST` WHERE `INFO` LIKE 'SELECT GET_LOCK(%' AND `ID` <> CONNECTION_ID()")->fetch_assoc()['total']; // The worker's statement.
            }

            assert_same(1, $waiting, 'the removal is waiting for the lock'); // It passed the first role check.
            dbUpdate("UPDATE `tblUsers` SET `role` = 'User' WHERE `userUID` = ?", 'i', [$actor]); // The role goes,
            dbUpdate('UPDATE `tblUserAccountTypes` SET `isActive` = 0 WHERE `userUID` = ?', 'i', [$actor]); // and its grant.
        }
        finally // Whatever happened.
        {
            $db->query(sprintf($lock, 'RELEASE_LOCK', '')); // The worker goes on.
            $output = trim((string) stream_get_contents($pipes[1])); // Its answer.
            proc_close($process); // Ended.
        }

        assert_same('no', $output); // Refused.
        assert_same('GlobalAdmin', g2ml_457_role($target)); // Unchanged.
    });
});

test('#457 review: the dashboard counts only global administrators who can be relied on', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        g2ml_457_user('GlobalAdmin'); // One who counts.
        $temporary = g2ml_457_user('GlobalAdmin', ['grant' => false]); // Ends tomorrow.
        g2ml_457_grant($temporary, 'global-admin', '[default]', 1, 'future'); // With an end.
        $erasing = g2ml_457_user('GlobalAdmin'); // Waiting to be erased.
        dbInsert("INSERT INTO `tblDataDeletionRequests` (`userUID`, `requestType`, `status`) VALUES (?, 'deletion', 'pending')", 'i', [$erasing]); // The request.

        assert_same(1, g2ml_usableGlobalAdminCount()); // Only the first.
    });
});

test('#457 review: on the page, a refused add keeps the search, and a role with an end date can be made permanent', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        g2ml_457_live_site(function (callable $browser): void
        {
            $staff     = g2ml_457_user('GlobalAdmin'); // Staff.
            $temporary = g2ml_457_user('GlobalAdmin', ['grant' => false]); // Ends tomorrow.
            g2ml_457_grant($temporary, 'global-admin', '[default]', 1, 'future'); // With an end.
            $target = g2ml_457_user('User'); // Searched for.
            $ask    = $browser($staff); // Signed in.
            $page   = $ask(G2ML_457_PAGE . '&find=ga457'); // Search.
            assert_contains('API keys', $page['body'], 'the page says old API keys work again'); // Said before anyone is added.

            $fields  = g2ml_457_form($page['body'], 'id="global-admin-new-' . $target . '"', ['change' => 'add', 'account' => (string) $target, 'current_password' => 'wrong']); // A wrong password.
            $refused = $ask(G2ML_457_PAGE, $fields); // Press.
            assert_contains('id="global-admin-new-' . $target . '"', $refused['body'], 'the matches are still there'); // Not lost.
            assert_contains('value="ga457"', $refused['body'], 'the search box keeps what was typed'); // Nor the text.

            $fields = g2ml_457_form($page['body'], 'id="global-admin-permanent-' . $temporary . '"', ['change' => 'add', 'account' => (string) $temporary, 'current_password' => G2ML_457_PASSWORD]); // Make permanent.
            assert_same(303, $ask(G2ML_457_PAGE, $fields)['status']); // Changed, and sent on.
            assert_same(null, dbSelectOne("SELECT `expiresAt` FROM `tblUserAccountTypes` WHERE `userUID` = ? AND `accountTypeID` = 'global-admin'", 'i', [$temporary])['expiresAt']); // No end now.
        });
    });
});

test('#457 review: removing yourself shows a clear confirmation', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        g2ml_457_live_site(function (callable $browser): void
        {
            $staff = g2ml_457_user('GlobalAdmin'); // Leaves.
            g2ml_457_user('GlobalAdmin'); // Stays.
            $ask    = $browser($staff); // Signed in.
            $page   = $ask(G2ML_457_PAGE); // The page.
            $fields = g2ml_457_form($page['body'], 'value="remove"', ['change' => 'remove', 'account' => (string) $staff, 'current_password' => G2ML_457_PASSWORD]); // Remove myself.
            $answer = $ask(G2ML_457_PAGE, $fields); // Press.

            // The answer itself says it: a redirect would land on the sign-in page, without the message.
            assert_same(200, $answer['status']); // Shown at once.
            assert_contains('You are no longer a global administrator', $answer['body']); // In plain words.
            assert_same('User', g2ml_457_role($staff)); // Done.
        });
    });
});

// ============================================================================
// #461: the last global administrator is not erased
// ============================================================================

/**
 * A waiting erasure request made long enough ago to be due.
 *
 * @param  int $userUID
 * @return int  The request's number.
 */
function g2ml_461_request(int $userUID): int
{
    $id = (int) dbInsert("INSERT INTO `tblDataDeletionRequests` (`userUID`, `requestType`, `status`, `createdAt`) VALUES (?, 'deletion', 'pending', DATE_SUB(NOW(), INTERVAL 400 DAY))", 'i', [$userUID]); // Old enough.
    assert_true($id > 0); // Made.

    return $id; // Its number.
}

/**
 * One request as stored.
 *
 * @param  int $requestUID
 * @return array<string, mixed>
 */
function g2ml_461_row(int $requestUID): array
{
    return (array) dbSelectOne('SELECT `status`, `lastAttemptAt` FROM `tblDataDeletionRequests` WHERE `requestUID` = ?', 'i', [$requestUID]); // As stored.
}

test('#461 asking: the only global administrator is accepted and told it is held; with a second one it is not', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        $GLOBALS['g2ml_email_send_override'] = function (): bool { return true; }; // No real e-mail.

        // Always remove the stand-in.
        try
        {
            $sole   = g2ml_457_user('GlobalAdmin'); // The only one.
            $result = g2ml_457_as($sole, function () use ($sole): array { return g2ml_requestDataDeletion($sole, null, 'off'); }); // Asked.
            assert_true($result['success']); // Accepted,
            assert_true($result['held']); // and held.
            assert_same('pending', g2ml_461_row((int) $result['requestUID'])['status']); // Recorded as usual, so it can be cancelled.

            dbDelete('DELETE FROM `tblDataDeletionRequests` WHERE `userUID` = ?', 'i', [$sole]); // Start again.
            g2ml_457_user('GlobalAdmin'); // A second.
            $result = g2ml_457_as($sole, function () use ($sole): array { return g2ml_requestDataDeletion($sole, null, 'off'); }); // Asked.
            assert_true($result['success']); // Accepted,
            assert_false($result['held']); // and not held.

            $plain  = g2ml_457_user('User'); // Not an administrator.
            $result = g2ml_457_as($plain, function () use ($plain): array { return g2ml_requestDataDeletion($plain, null, 'off'); }); // Asked.
            assert_false($result['held']); // Never held.
        }
        finally // Whatever happened.
        {
            unset($GLOBALS['g2ml_email_send_override']); // Real sending again.
        }
    });
});

test('#461 erasing: the only global administrator is not erased, and is once another is appointed', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        $sole    = g2ml_457_user('GlobalAdmin'); // The only one.
        $plain   = g2ml_457_user('User'); // To be appointed.
        $request = g2ml_461_request($sole); // Waiting.
        $outcome = null; // What happened.

        assert_false(g2ml_processDataDeletion($request, $plain, $outcome)); // Not erased.
        assert_same('held', $outcome); // Held, which is not a failure.
        assert_same('pending', g2ml_461_row($request)['status']); // Still waiting.
        assert_same('GlobalAdmin', g2ml_457_role($sole)); // Untouched.

        // They can appoint the other one while their own request waits.
        assert_true(g2ml_457_do('add', $sole, $plain)['success']); // Appointed.
        assert_true(g2ml_processDataDeletion($request, $plain, $outcome)); // Now erased.
        assert_same('completed', g2ml_461_row($request)['status']); // Done.
    });
});

test('#461 erasing: two global administrators who both ask are both held', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        $one     = g2ml_457_user('GlobalAdmin'); // One.
        $two     = g2ml_457_user('GlobalAdmin'); // Two.
        $first   = g2ml_461_request($one); // Both ask.
        $second  = g2ml_461_request($two); // Both ask.
        $outcome = null; // What happened.

        foreach ([$first, $second] as $request) // Either would leave nobody who is staying.
        {
            assert_false(g2ml_processDataDeletion($request, $one, $outcome)); // Not erased.
            assert_same('held', $outcome); // Held.
        }
    });
});

test('#461 both checks use the lock that adding and removing use', function () use ($db): void
{
    g2ml_457_world(function () use ($db): void // A clean set.
    {
        $staff   = g2ml_457_user('GlobalAdmin'); // Staff.
        g2ml_457_user('GlobalAdmin'); // So nothing is held.
        $request = g2ml_461_request($staff); // Waiting.
        $plain   = g2ml_457_user('User'); // Asks while the lock is held.
        $lock    = 'SELECT %s(' . G2ML_GLOBAL_ADMIN_LOCK_SQL . '%s) AS `got`'; // Taking and giving back.
        assert_same(1, (int) $db->query(sprintf($lock, 'GET_LOCK', ', 5'))->fetch_assoc()['got']); // A change is "being made".

        // Always give it back.
        try
        {
            $outcome = null; // What happened.
            assert_false(g2ml_processDataDeletion($request, $plain, $outcome)); // Waits, then leaves it.
            assert_same('failed', $outcome); // Tried again next run.
            $asked = g2ml_457_as($plain, function () use ($plain): array { return g2ml_requestDataDeletion($plain, null, 'off'); }); // Asked.
            assert_false($asked['success']); // Told to try again.
        }
        finally // Whatever happened.
        {
            $db->query(sprintf($lock, 'RELEASE_LOCK', '')); // Given back.
        }

        assert_same('pending', g2ml_461_row($request)['status']); // Nothing happened.
    });
});

test('#461 the timed job counts a held request as held, never as failed', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        $sole    = g2ml_457_user('GlobalAdmin'); // The only one.
        $actor   = g2ml_457_user('User'); // Recorded as carrying out erasures.
        $request = g2ml_461_request($sole); // Due.
        getSetting('gdpr.deletion_job_enabled', false); // Load the settings,
        $settings = $GLOBALS['_g2ml_settings_cache']; // keep them,
        $GLOBALS['_g2ml_settings_cache']['System']['gdpr.deletion_job_enabled'] = true; // switch the job on,
        $GLOBALS['_g2ml_settings_cache']['System']['gdpr.deletion_job_actor_uid'] = $actor; // name the account,
        $GLOBALS['_g2ml_settings_cache']['System']['gdpr.deletion_job_batch'] = 100; // and take them all.

        // Always put the settings back; other files' waiting requests are set aside.
        $others = (array) dbSelect("SELECT `requestUID` FROM `tblDataDeletionRequests` WHERE `status` = 'pending' AND `requestType` = 'deletion' AND `requestUID` <> ?", 'i', [$request]); // Theirs.

        foreach ($others as $row) // Each.
        {
            dbUpdate("UPDATE `tblDataDeletionRequests` SET `status` = 'processing' WHERE `requestUID` = ?", 'i', [(int) $row['requestUID']]); // Set aside.
        }

        try
        {
            $GLOBALS['_g2ml_settings_cache']['System']['gdpr.deletion_job_dry_run'] = true; // Looking only.
            $report = g2ml_cronRunDeletionJob(30); // Run.
            assert_same([], $report['wouldProcess']); // Would not erase it,
            assert_same([$request], $report['held']); // and says why.

            $GLOBALS['_g2ml_settings_cache']['System']['gdpr.deletion_job_dry_run'] = false; // For real.

            for ($run = 0; $run < 2; $run++) // Every time, not only the first.
            {
                $report = g2ml_cronRunDeletionJob(30); // Run.
                assert_same(0, $report['failed']); // Not a failure.
                assert_same(0, $report['processed']); // Nothing erased.
                assert_same(1, $report['held']); // Held.
            }

            assert_same('pending', g2ml_461_row($request)['status']); // Still waiting.
        }
        finally // Whatever happened.
        {
            $GLOBALS['_g2ml_settings_cache'] = $settings; // As before.

            foreach ($others as $row) // Each.
            {
                dbUpdate("UPDATE `tblDataDeletionRequests` SET `status` = 'pending' WHERE `requestUID` = ?", 'i', [(int) $row['requestUID']]); // Put back.
            }
        }
    });
});

test('#461 on the page, a held request is explained and can still be cancelled', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        g2ml_457_live_site(function (callable $browser): void
        {
            $sole   = g2ml_457_user('GlobalAdmin'); // The only one.
            $ask    = $browser($sole); // Signed in.
            $path   = '/index.php?route=privacy/delete'; // The page.
            $page   = $ask($path); // Shown.
            $fields = g2ml_457_form($page['body'], 'name="confirm_password"', ['confirm_password' => G2ML_457_PASSWORD, 'link_choice' => 'off']); // Ask to be erased.
            assert_same(303, $ask($path, $fields)['status']); // Accepted.
            $page = $ask($path); // Shown again.
            assert_contains('no other global administrator can be relied on', $page['body']); // Why it waits.
            assert_contains('with no end date on the role', $page['body']); // The same words as the dashboard.
            assert_contains('/staff/global-administrators', $page['body']); // Where to go.

            $request = (int) dbSelectOne('SELECT `requestUID` FROM `tblDataDeletionRequests` WHERE `userUID` = ?', 'i', [$sole])['requestUID']; // The request.
            $fields  = g2ml_457_form($page['body'], 'name="requestUID"', ['action' => 'cancel']); // Cancel it.
            assert_same(303, $ask($path, $fields)['status']); // Accepted.
            assert_same('rejected', g2ml_461_row($request)['status']); // Cancelled.
        });
    });
});

// ============================================================================
// #462: wrong current passwords are limited on the change-password form
// ============================================================================

test('#462 changing a password: wrong current passwords are counted with the other re-checks and locked', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        $person = g2ml_457_user('User'); // Changes their password.
        $root   = sys_get_temp_dir() . '/g2ml_462_' . bin2hex(random_bytes(5)); // One folder for the count.
        mkdir($root . '/_auth_keys', 0700, true); // Private.
        $now = time(); // One moment.

        // Always remove the folder.
        try
        {
            for ($try = 0; $try < 5; $try++) // Five wrong ones.
            {
                assert_false(changePassword($person, 'wrong', 'Another-Invented-Password-462!', $root, $now)['success']); // Refused.
            }

            $hash   = (string) dbSelectOne('SELECT `passwordHash` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$person])['passwordHash']; // Before.
            $result = changePassword($person, G2ML_457_PASSWORD, 'Another-Invented-Password-462!', $root, $now); // Right, but locked.
            assert_false($result['success']); // Refused.
            assert_contains('too many wrong passwords', strtolower($result['error'])); // Said why.
            assert_same($hash, (string) dbSelectOne('SELECT `passwordHash` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$person])['passwordHash']); // Unchanged.
            assert_same('locked', g2ml_updateAdminReauth($root, $person, G2ML_457_PASSWORD, $hash, $now)['reason'], 'the same count as the staff pages'); // Shared.
        }
        finally // Whatever happened.
        {
            foreach ((array) glob($root . '/_auth_keys/{,.}[!.]*', GLOB_BRACE) as $file) // Each file.
            {
                @unlink((string) $file); // Removed.
            }

            @rmdir($root . '/_auth_keys'); // The inner folder.
            @rmdir($root); // The outer one.
        }
    });
});

// ============================================================================
// Review points on #461 and #463
// ============================================================================

/**
 * Whether the global-administrator lock is free, asked from the test's own
 * connection (the site's connection could take its own lock twice).
 *
 * @param  mysqli $db
 * @return bool
 */
function g2ml_461_lock_free(mysqli $db): bool
{
    return (int) $db->query('SELECT IS_FREE_LOCK(' . G2ML_GLOBAL_ADMIN_LOCK_SQL . ') AS `free`')->fetch_assoc()['free'] === 1; // 1 is free.
}

/**
 * Switch the timed erasure job on for one test, with only the given requests
 * waiting, and put everything back.
 *
 * @param  array<int, int> $requests  The requests of this test.
 * @param  int             $batch     How many one run takes.
 * @param  bool            $dryRun    Looking only.
 * @param  callable        $work      The test.
 * @return void
 */
function g2ml_461_job(array $requests, int $batch, bool $dryRun, callable $work): void
{
    getSetting('gdpr.deletion_job_enabled', false); // Load the settings,
    $settings = $GLOBALS['_g2ml_settings_cache']; // keep them,
    $GLOBALS['_g2ml_settings_cache']['System']['gdpr.deletion_job_enabled'] = true; // switch the job on,
    $GLOBALS['_g2ml_settings_cache']['System']['gdpr.deletion_job_dry_run'] = $dryRun; // as asked,
    $GLOBALS['_g2ml_settings_cache']['System']['gdpr.deletion_job_actor_uid'] = g2ml_457_user('User'); // name an account,
    $GLOBALS['_g2ml_settings_cache']['System']['gdpr.deletion_job_batch'] = $batch; // and size the batch.

    $marks  = implode(',', array_map('intval', $requests)); // This test's requests.
    $others = (array) dbSelect("SELECT `requestUID` FROM `tblDataDeletionRequests` WHERE `status` = 'pending' AND `requestType` = 'deletion' AND `requestUID` NOT IN (" . $marks . ')'); // Other files'.

    foreach ($others as $row) // Each.
    {
        dbUpdate("UPDATE `tblDataDeletionRequests` SET `status` = 'processing' WHERE `requestUID` = ?", 'i', [(int) $row['requestUID']]); // Set aside.
    }

    // Always put back.
    try
    {
        $work(); // The test.
    }
    finally // Whatever happened.
    {
        $GLOBALS['_g2ml_settings_cache'] = $settings; // As before.

        foreach ($others as $row) // Each.
        {
            dbUpdate("UPDATE `tblDataDeletionRequests` SET `status` = 'pending' WHERE `requestUID` = ?", 'i', [(int) $row['requestUID']]); // Put back.
        }
    }
}

test('#461 review: a request cancelled while the erasure waits for the lock is not carried out', function () use ($db): void
{
    g2ml_457_world(function () use ($db): void // A clean set.
    {
        $person  = g2ml_457_user('User'); // Asks, then cancels.
        $actor   = g2ml_457_user('User'); // Recorded as carrying it out.
        $request = g2ml_461_request($person); // Waiting.
        $lock    = 'SELECT %s(' . G2ML_GLOBAL_ADMIN_LOCK_SQL . '%s) AS `got`'; // Taking and giving back.
        assert_same(1, (int) $db->query(sprintf($lock, 'GET_LOCK', ', 5'))->fetch_assoc()['got']); // Held by the test.
        $command = [PHP_BINARY, dirname(__DIR__) . '/fixtures/erasure_race_worker.php', (string) $request, (string) $actor]; // The erasure, no shell.
        $pipes   = []; // Its output.
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes); // Started.

        // Always give the lock back.
        try
        {
            $waiting = 0; // Is it at the lock?

            for ($try = 0; $try < 80 && $waiting === 0; $try++) // Up to eight seconds.
            {
                usleep(100000); // A tenth of a second.
                $waiting = (int) $db->query("SELECT COUNT(*) AS `total` FROM `information_schema`.`PROCESSLIST` WHERE `INFO` LIKE 'SELECT GET_LOCK(%' AND `ID` <> CONNECTION_ID()")->fetch_assoc()['total']; // The worker's statement.
            }

            assert_same(1, $waiting, 'the erasure is waiting for the lock'); // It has read the request.
            dbUpdate("UPDATE `tblDataDeletionRequests` SET `status` = 'rejected' WHERE `requestUID` = ?", 'i', [$request]); // Cancelled.
        }
        finally // Whatever happened.
        {
            $db->query(sprintf($lock, 'RELEASE_LOCK', '')); // The worker goes on.
            $output = trim((string) stream_get_contents($pipes[1])); // Its answer.
            proc_close($process); // Ended.
        }

        assert_same('cancelled', $output); // Not erased, and not a failure.
        assert_same('rejected', g2ml_461_row($request)['status']); // Still cancelled.
        assert_false(str_starts_with((string) dbSelectOne('SELECT `username` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$person])['username'], '[erased-')); // Untouched.
    });
});

test('#461 review: nothing is erased when the role cannot be read, and a dry run does not say it would be', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        $person  = g2ml_457_user('User'); // Waiting to be erased.
        $actor   = g2ml_457_user('User'); // Recorded as carrying it out.
        $request = g2ml_461_request($person); // Due.

        g2ml_461_job([$request], 100, true, function () use ($person, $actor, $request): void
        {
            assert_true(dbRawQuery('RENAME TABLE `tblUserAccountTypes` TO `g2ml_461_away`') !== false); // The role cannot be read.

            // Always put the table back.
            try
            {
                assert_same(null, g2ml_globalAdminErasureState($person)); // Not known.
                $outcome = null; // What happened.
                assert_false(g2ml_processDataDeletion($request, $actor, $outcome)); // Not erased.
                assert_same('failed', $outcome); // Tried again next run.
                $report = g2ml_cronRunDeletionJob(30); // Looking only.
                assert_same([], $report['wouldProcess']); // A live run would not erase it,
                assert_same([$request], $report['unchecked']); // and it says so.
            }
            finally // Whatever happened.
            {
                dbRawQuery('RENAME TABLE `g2ml_461_away` TO `tblUserAccountTypes`'); // Back.
            }

            assert_same('pending', g2ml_461_row($request)['status']); // Still waiting.
        });
    });
});

test('#461 review: the lock is given back after a fault during an erasure', function () use ($db): void
{
    g2ml_457_world(function () use ($db): void // A clean set.
    {
        $leaving = g2ml_457_user('GlobalAdmin'); // Erased, with the lock kept.
        $staying = g2ml_457_user('GlobalAdmin'); // So nothing is held.
        $request = g2ml_461_request($leaving); // Waiting.
        assert_true(dbRawQuery("CREATE TRIGGER `g2ml_461_fault` BEFORE UPDATE ON `tblDataDeletionRequests` FOR EACH ROW BEGIN IF NEW.`status` = 'completed' THEN SIGNAL SQLSTATE '45000'; END IF; END") !== false); // Marking it done fails.

        // Always drop it.
        try
        {
            $outcome = null; // What happened.

            assert_false(g2ml_processDataDeletion($request, $staying, $outcome)); // The erasure.
            assert_same('failed', $outcome); // The fault happened.
            assert_same('pending', g2ml_461_row($request)['status']); // Not marked done,
            assert_false(str_starts_with(g2ml_465_username($leaving), '[erased-'), 'undone with it'); // and nothing erased (#465).
            assert_true(g2ml_461_lock_free($db), 'the lock is free again'); // Given back.
        }
        finally // Whatever happened.
        {
            dbRawQuery('DROP TRIGGER `g2ml_461_fault`'); // Removed.
        }
    });
});

test('#461 review: a refused request gives the lock back at once', function () use ($db): void
{
    g2ml_457_world(function () use ($db): void // A clean set.
    {
        dbInsert("INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`) VALUES ('org457test', 'Invented 457')"); // The organisation.
        $owner = g2ml_457_user('User', ['orgHandle' => 'org457test']); // Its only member.

        $asked = g2ml_457_as($owner, function () use ($owner): array { return g2ml_requestDataDeletion($owner, null, 'off', 'bogus'); }); // Refused answer.
        assert_false($asked['success']); // Refused.
        assert_true(g2ml_461_lock_free($db), 'the lock is free again'); // Not left held.
    });
});

test('#461 review: a held request does not block the others when a run takes one', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        $sole   = g2ml_457_user('GlobalAdmin'); // The only one.
        $person = g2ml_457_user('User'); // Waits behind them.
        $first  = g2ml_461_request($sole); // Held, and older.
        $second = g2ml_461_request($person); // Due too.
        dbUpdate('UPDATE `tblDataDeletionRequests` SET `createdAt` = DATE_SUB(`createdAt`, INTERVAL 1 DAY) WHERE `requestUID` = ?', 'i', [$first]); // Certainly first.

        g2ml_461_job([$first, $second], 1, false, function () use ($first, $second): void
        {
            $report = g2ml_cronRunDeletionJob(30); // First run.
            assert_same(1, $report['held']); // The held one.
            $report = g2ml_cronRunDeletionJob(30); // Second run.
            assert_same(1, $report['processed']); // The other one.
            assert_same('completed', g2ml_461_row($second)['status']); // Erased.
            assert_same('pending', g2ml_461_row($first)['status']); // Still waiting.
        });
    });
});

test('#463 the delete-account page counts wrong passwords, even with a link choice that is refused', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        g2ml_457_live_site(function (callable $browser): void
        {
            $person = g2ml_457_user('User'); // Signed in by somebody guessing.
            $ask    = $browser($person); // Their browser.
            $path   = '/index.php?route=privacy/delete'; // The page.
            $page   = $ask($path); // Shown.
            $send   = function (string $password) use ($ask, $path, &$page): array // One guess, with a choice that is refused.
            {
                $fields = g2ml_457_form($page['body'], 'name="confirm_password"', ['confirm_password' => $password, 'link_choice' => 'bogus']); // Filled in.
                $page   = $ask($path, $fields); // Sent.

                return $page; // The answer.
            };

            $send(G2ML_457_PASSWORD); // Right, but the choice is refused.
            $count = function (string $status) use ($person): int // Records of one kind.
            {
                return (int) dbSelectOne("SELECT COUNT(*) AS `total` FROM `tblActivityLog` WHERE `userUID` = ? AND `logAction` = 'data_deletion_failed' AND `logStatus` = ?", 'is', [$person, $status])['total']; // Counted.
            };
            assert_same(1, $count('refused_after_password')); // A right guess leaves a trace.

            for ($try = 0; $try < 5; $try++) // Five wrong ones.
            {
                assert_not_contains_461('too many wrong passwords', $send('wrong')['body']); // Answered as wrong.
            }

            assert_contains('too many wrong passwords', $send(G2ML_457_PASSWORD)['body']); // Even the right one is refused.
            assert_same(1, $count('refused_after_password')); // It was not looked at.
            assert_same(6, $count('wrong_password')); // Each try recorded.
            assert_same(0, (int) dbSelectOne('SELECT COUNT(*) AS `total` FROM `tblDataDeletionRequests` WHERE `userUID` = ?', 'i', [$person])['total']); // Nothing asked.
            dbDelete('DELETE FROM `tblActivityLog` WHERE `userUID` = ?', 'i', [$person]); // Tidy.
            dbDelete('DELETE FROM `tblFormAttempts`'); // The record caps.
        });
    });
});

// ============================================================================
// #465: cancelling while an erasure runs
// ============================================================================

/**
 * An account's user name, which says whether it has been erased.
 *
 * @param  int $userUID
 * @return string
 */
function g2ml_465_username(int $userUID): string
{
    return (string) dbSelectOne('SELECT `username` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$userUID])['username']; // As stored.
}

test('#465 a request cancelled after the erasure has started is not carried out', function () use ($db): void
{
    g2ml_457_world(function () use ($db): void // A clean set.
    {
        $person  = g2ml_457_user('User'); // Asks, then cancels.
        $actor   = g2ml_457_user('User'); // Recorded as carrying it out.
        $request = g2ml_461_request($person); // Waiting.
        $db->begin_transaction(); // The test holds the account row,
        $db->query('SELECT `userUID` FROM `tblUsers` WHERE `userUID` = ' . $person . ' FOR UPDATE'); // so the erasure stops inside its own transaction.
        $command = [PHP_BINARY, dirname(__DIR__) . '/fixtures/erasure_race_worker.php', (string) $request, (string) $actor]; // The erasure, no shell.
        $pipes   = []; // Its output.
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes); // Started.
        $output  = ''; // Its answer.

        // Always let the account row go.
        try
        {
            $waiting = 0; // Is it at the account row?

            for ($try = 0; $try < 80 && $waiting === 0; $try++) // Up to eight seconds.
            {
                usleep(100000); // A tenth of a second.
                $waiting = (int) $db->query("SELECT COUNT(*) AS `total` FROM `information_schema`.`PROCESSLIST` WHERE `INFO` LIKE 'SELECT `email`, `username`, `emailVerified`%' AND `ID` <> CONNECTION_ID()")->fetch_assoc()['total']; // The worker's statement.
            }

            assert_same(1, $waiting, 'the erasure is inside its transaction'); // Past every earlier check.
            assert_same('cancelled', g2ml_cancelDataDeletion($request, $person)); // Cancelled now.
            $db->commit(); // The erasure goes on.
        }
        finally // Whatever happened.
        {
            $db->rollback(); // Harmless after the commit.
            $output = trim((string) stream_get_contents($pipes[1])); // Its answer.
            proc_close($process); // Ended.
        }

        assert_same('cancelled', $output); // Stopped, and said why.
        assert_same('rejected', g2ml_461_row($request)['status']); // Still cancelled.
        assert_false(str_starts_with(g2ml_465_username($person), '[erased-'), 'not erased'); // Untouched.
    });
});

test('#465 cancelling changes only a waiting request of the same person, and says so', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        $person  = g2ml_457_user('User'); // Asks.
        $other   = g2ml_457_user('User'); // Somebody else.
        $request = g2ml_461_request($person); // Waiting.

        assert_same('not_pending', g2ml_cancelDataDeletion($request, $other)); // Not theirs.
        assert_same('pending', g2ml_461_row($request)['status']); // Untouched.
        dbUpdate("UPDATE `tblDataDeletionRequests` SET `status` = 'completed' WHERE `requestUID` = ?", 'i', [$request]); // Erased meanwhile.
        assert_same('not_pending', g2ml_cancelDataDeletion($request, $person)); // Too late.
        assert_same('completed', g2ml_461_row($request)['status']); // Still done.
        dbUpdate("UPDATE `tblDataDeletionRequests` SET `status` = 'pending' WHERE `requestUID` = ?", 'i', [$request]); // Waiting again.
        assert_same('cancelled', g2ml_cancelDataDeletion($request, $person)); // Theirs and waiting.
        assert_same('rejected', g2ml_461_row($request)['status']); // Done.
    });
});

test('#465 the timed job does not count a request cancelled during its batch as failed', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        $first  = g2ml_461_request(g2ml_457_user('User')); // Taken first.
        $second = g2ml_461_request(g2ml_457_user('User')); // Cancelled while the first runs.
        dbUpdate('UPDATE `tblDataDeletionRequests` SET `createdAt` = DATE_SUB(`createdAt`, INTERVAL 1 DAY) WHERE `requestUID` = ?', 'i', [$first]); // Certainly first.

        g2ml_461_job([$first, $second], 2, false, function () use ($first, $second): void
        {
            // The record of the first one cancels the second, as a person could at that moment.
            assert_true(dbRawQuery("CREATE TRIGGER `g2ml_465_cancel` AFTER INSERT ON `tblActivityLog` FOR EACH ROW BEGIN IF NEW.`logAction` = 'data_deletion_executed' THEN UPDATE `tblDataDeletionRequests` SET `status` = 'rejected' WHERE `requestUID` = " . $second . "; END IF; END") !== false);

            // Always drop it.
            try
            {
                $report = g2ml_cronRunDeletionJob(30); // One run.
                assert_same(1, $report['processed']); // The first.
                assert_same(0, $report['failed']); // Nothing failed.
                assert_same(1, $report['cancelled']); // The second.
                assert_same('rejected', g2ml_461_row($second)['status']); // Still cancelled.
            }
            finally // Whatever happened.
            {
                dbRawQuery('DROP TRIGGER `g2ml_465_cancel`'); // Removed.
            }
        });
    });
});

test('#463 review: wrong passwords do not use up the record of a later right guess', function (): void
{
    g2ml_457_world(function (): void // A clean set.
    {
        $person = g2ml_457_user('User'); // Guessed at.
        dbDelete('DELETE FROM `tblFormAttempts`'); // Fresh caps.

        // Always tidy up.
        try
        {
            for ($try = 0; $try < G2ML_SECURITY_LOG_MAX_PER_HOUR + 1; $try++) // More than the cap.
            {
                logActivity('data_deletion_failed', 'wrong_password', 401, ['userUID' => $person]); // A wrong one.
                logActivity('change_password', 'wrong_current', 401, ['userUID' => $person]); // And here.
            }

            $root = sys_get_temp_dir() . '/g2ml_465_' . bin2hex(random_bytes(5)); // A folder for the count.
            mkdir($root . '/_auth_keys', 0700, true); // Private.
            $result = changePassword($person, G2ML_457_PASSWORD, 'weak', $root, time()); // Right, with a weak new one.

            foreach ((array) glob($root . '/_auth_keys/{,.}[!.]*', GLOB_BRACE) as $file) // Each file.
            {
                @unlink((string) $file); // Removed.
            }

            @rmdir($root . '/_auth_keys'); // The inner folder.
            @rmdir($root); // The outer one.
            assert_false($result['success']); // Refused,
            $total = (int) dbSelectOne("SELECT COUNT(*) AS `total` FROM `tblActivityLog` WHERE `userUID` = ? AND `logAction` = 'change_password' AND `logStatus` = 'refused_after_password'", 'i', [$person])['total']; // Records of it.
            assert_same(1, $total); // and the right guess left a trace.
            logActivity('data_deletion_failed', 'refused_after_password', 400, ['userUID' => $person]); // The erasure page's.
            $total = (int) dbSelectOne("SELECT COUNT(*) AS `total` FROM `tblActivityLog` WHERE `userUID` = ? AND `logAction` = 'data_deletion_failed' AND `logStatus` = 'refused_after_password'", 'i', [$person])['total']; // Records of it.
            assert_same(1, $total); // Not hidden by the wrong ones.
        }
        finally // Whatever happened.
        {
            dbDelete('DELETE FROM `tblActivityLog` WHERE `userUID` = ?', 'i', [$person]); // Tidy.
            dbDelete('DELETE FROM `tblFormAttempts`'); // The record caps.
        }
    });
});

/**
 * Fail when a page holds a sentence it should not.
 *
 * @param  string $needle
 * @param  string $haystack
 * @return void
 */
function assert_not_contains_461(string $needle, string $haystack): void
{
    assert_false(str_contains($haystack, $needle), 'the page should not say: ' . $needle); // Absent.
}
