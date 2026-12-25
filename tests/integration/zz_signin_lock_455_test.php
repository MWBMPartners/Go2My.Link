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
 * 🧪 Integration tests — the sign-in lock (#455, D-171)
 * ============================================================================
 *
 * Calls loginUser() directly, setting the visitor's address for each call.
 * "Known" addresses are ones the account has signed in from before. Uses the
 * account helper of api_plan_access_test.php and the e-mail stand-in of
 * zz_api_key_resume_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * ============================================================================
 */

declare(strict_types=1);

if (!isset($db) || !($db instanceof mysqli)) // No test database.
{
    return; // Nothing to register.
}

require_once __DIR__ . '/../../web/_functions/activity_logger.php'; // loginUser() records what happens.
require_once __DIR__ . '/../../web/_functions/auth.php'; // loginUser() and resetPassword().

/**
 * Run one test with its own account, then tidy up.
 *
 * @param  callable $work  Receives the account: ['uid' => int, 'email' => string].
 * @return void
 */
function g2mlLockTest_withAccount(callable $work): void
{
    g2mlKeyResumeTest_quietEmail(); // No real e-mail leaves the test.
    $savedSession = $_SESSION; // Keep the run's own session values.
    $savedServer  = $_SERVER;  // And its request values.
    dbDelete('DELETE FROM `tblFormAttempts`'); // No counts left from other tests.
    $userUID = g2mlApiPlanTest_user('[default]', 'User'); // A fresh account.
    dbUpdate( // With a known password and a confirmed address.
        'UPDATE `tblUsers` SET `passwordHash` = ?, `emailVerified` = 1, `lastLoginIP` = NULL WHERE `userUID` = ?', // Password, confirmed address, no last sign-in.
        'si', // Text and a number.
        [g2ml_hashPassword('Right-Password-455!'), $userUID] // The password the tests type.
    );
    $row = dbSelectOne('SELECT `email` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$userUID]); // Its address.
    set_error_handler(function (): bool // The test run has no real session to renew, so that warning is kept quiet.
    {
        return true; // Handled.
    }, E_WARNING); // Only warnings are caught.

    try
    {
        $work(['uid' => $userUID, 'email' => (string) $row['email']]); // The test itself.
    }
    finally
    {
        restore_error_handler(); // Normal warnings again.
        unset($GLOBALS['g2ml_email_send_override']); // Remove the e-mail stand-in.
        dbDelete('DELETE FROM `tblFormAttempts`'); // The counts.
        dbDelete('DELETE FROM `tblUserSessions` WHERE `userUID` = ?', 'i', [$userUID]); // Its sign-ins.
        dbDelete('DELETE FROM `tblActivityLog` WHERE `userUID` = ?', 'i', [$userUID]); // Its records.
        dbDelete('DELETE FROM `tblUsers` WHERE `userUID` = ?', 'i', [$userUID]); // The account.
        $_SESSION = $savedSession; // Put the session back.
        $_SERVER  = $savedServer;  // And the request.
    }
}

/**
 * One sign-in attempt from an address.
 *
 * @param  array{uid: int, email: string} $account
 * @param  string                         $address
 * @param  bool                           $rightPassword
 * @return array<string, mixed>           What loginUser() answered.
 */
function g2mlLockTest_try(array $account, string $address, bool $rightPassword = false): array
{
    $_SERVER['REMOTE_ADDR'] = $address; // Where the visitor is.
    $password = 'wrong-password'; // A wrong one by default.

    if ($rightPassword) // Asked for the right one.
    {
        $password = 'Right-Password-455!'; // The account's own.
    }

    return loginUser($account['email'], $password); // Try it.
}

/**
 * The account's stored count and lock.
 *
 * @param  array{uid: int, email: string} $account
 * @return array<string, mixed>
 */
function g2mlLockTest_row(array $account): array
{
    return (array) dbSelectOne('SELECT `failedLoginAttempts`, `lockedUntil` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$account['uid']]); // The two values.
}

/**
 * How many counted places there are under one name.
 *
 * @param  string $formKey
 * @return int
 */
function g2mlLockTest_places(string $formKey): int
{
    $row = dbSelectOne('SELECT COUNT(*) AS `number` FROM `tblFormAttempts` WHERE `formKey` = ?', 's', [$formKey]); // Count them.

    return (int) $row['number']; // As a number.
}

/**
 * Mark the account's lock as one that ran out a minute ago.
 *
 * @param  array{uid: int, email: string} $account
 * @param  int                            $attempts  The count left behind.
 * @return void
 */
function g2mlLockTest_expiredLock(array $account, int $attempts = 5): void
{
    dbUpdate( // The same clock and format the site writes with.
        'UPDATE `tblUsers` SET `failedLoginAttempts` = ?, `lockedUntil` = ? WHERE `userUID` = ?', // Set both.
        'isi', // Number, time, number.
        [$attempts, date('Y-m-d H:i:s', time() - 60), $account['uid']] // A minute in the past.
    );
}

/**
 * Make an address one the account has signed in from.
 *
 * @param  array{uid: int, email: string} $account
 * @param  string                         $address
 * @return void
 */
function g2mlLockTest_known(array $account, string $address): void
{
    dbUpdate('UPDATE `tblUsers` SET `lastLoginIP` = ? WHERE `userUID` = ?', 'si', [$address, $account['uid']]); // As a sign-in records it.
}

/**
 * Run a piece of work with the two sign-in settings changed, then put them back.
 *
 * @param  mysqli   $db
 * @param  int      $maxAttempts     security.max_login_attempts.
 * @param  int      $lockoutSeconds  security.lockout_duration.
 * @param  callable $work
 * @return void
 */
function g2mlLockTest_withSettings(mysqli $db, int $maxAttempts, int $lockoutSeconds, callable $work): void
{
    $savedCache  = $GLOBALS['_g2ml_settings_cache']; // What the run had read.
    $savedLoaded = $GLOBALS['_g2ml_settings_loaded']; // And which scopes.
    $restore = [ // What puts them back.
        g2mlLimitsTest_setting($db, 'security.max_login_attempts', (string) $maxAttempts, 'integer'), // How many in a row.
        g2mlLimitsTest_setting($db, 'security.lockout_duration', (string) $lockoutSeconds, 'integer'), // For how long.
    ];
    loadSettingsCache(); // Read the settings again.
    assert_same($lockoutSeconds, (int) getSetting('security.lockout_duration', -1)); // The change is in force.

    try
    {
        $work(); // The test itself.
    }
    finally
    {
        foreach ($restore as $putBack) // Each setting.
        {
            $putBack(); // As it was.
        }

        $GLOBALS['_g2ml_settings_cache']  = $savedCache; // As it was.
        $GLOBALS['_g2ml_settings_loaded'] = $savedLoaded; // As it was.
    }
}

/**
 * How many of a run of wrong passwords were actually tried, with any lock lifted before each.
 *
 * @param  array{uid: int, email: string} $account
 * @param  string                         $address
 * @param  int                            $times
 * @return int
 */
function g2mlLockTest_tried(array $account, string $address, int $times): int
{
    $tried = 0; // None yet.

    for ($i = 0; $i < $times; $i++) // Each guess.
    {
        dbUpdate('UPDATE `tblUsers` SET `failedLoginAttempts` = 0, `lockedUntil` = NULL WHERE `userUID` = ?', 'i', [$account['uid']]); // No lock in the way.

        if (!g2mlLockTest_try($account, $address)['locked']) // The password was looked at.
        {
            $tried++; // Count it.
        }
    }

    return $tried; // How many.
}

/**
 * Lock the account with five wrong passwords from a stranger.
 *
 * @param  array{uid: int, email: string} $account
 * @return void
 */
function g2mlLockTest_strangerLocks(array $account): void
{
    for ($i = 0; $i < 5; $i++) // Five wrong ones.
    {
        g2mlLockTest_try($account, '203.0.113.10'); // From a stranger.
    }

    assert_true(isAccountLocked(g2mlLockTest_row($account))['locked']); // It is locked.
}

test('#455: after a lock runs out, one wrong password does not lock again', function (): void
{
    g2mlLockTest_withAccount(function (array $account): void
    {
        g2mlLockTest_expiredLock($account); // Five wrong, lock over.
        g2mlLockTest_try($account, '203.0.113.10'); // One more wrong one.
        $row = g2mlLockTest_row($account); // What is stored now.
        assert_same(1, (int) $row['failedLoginAttempts']); // The count started again.
        assert_same(null, $row['lockedUntil']); // No new lock.
    });
});

test('#455: after a lock runs out, five more wrong passwords lock again', function (): void
{
    g2mlLockTest_withAccount(function (array $account): void
    {
        g2mlLockTest_expiredLock($account); // Lock over.

        for ($i = 0; $i < 5; $i++) // Five wrong ones.
        {
            g2mlLockTest_try($account, '203.0.113.10'); // From a stranger.
        }

        assert_true(isAccountLocked(g2mlLockTest_row($account))['locked']); // Locked again.
        assert_true(g2mlLockTest_try($account, '203.0.113.10', true)['locked']); // Even the right one is refused.
    });
});

test('#455: while strangers hold the lock, the right password from a known address signs in', function (): void
{
    g2mlLockTest_withAccount(function (array $account): void
    {
        g2mlLockTest_known($account, '198.51.100.7'); // The owner's usual place.

        for ($i = 0; $i < 5; $i++) // A stranger locks the account.
        {
            g2mlLockTest_try($account, '203.0.113.10'); // Wrong.
        }

        assert_true(isAccountLocked(g2mlLockTest_row($account))['locked']); // Locked for strangers.
        assert_true(g2mlLockTest_try($account, '198.51.100.7', true)['success']); // The owner still gets in.
    });
});

test('#455: an address from an earlier sign-in counts as known', function (): void
{
    g2mlLockTest_withAccount(function (array $account): void
    {
        assert_true(g2mlLockTest_try($account, '198.51.100.21', true)['success']); // Sign in from one place.
        assert_true(g2mlLockTest_try($account, '198.51.100.22', true)['success']); // Then from another.

        for ($i = 0; $i < 5; $i++) // A stranger locks the account.
        {
            g2mlLockTest_try($account, '203.0.113.10'); // Wrong.
        }

        assert_true(g2mlLockTest_try($account, '198.51.100.21', true)['success']); // The earlier place still works.
    });
});

test('#455: while locked, the right password from an unknown address is refused', function (): void
{
    g2mlLockTest_withAccount(function (array $account): void
    {
        g2mlLockTest_known($account, '198.51.100.7'); // A known place exists.

        for ($i = 0; $i < 5; $i++) // A stranger locks the account.
        {
            g2mlLockTest_try($account, '203.0.113.10'); // Wrong.
        }

        $answer = g2mlLockTest_try($account, '203.0.113.11', true); // Right password, unknown place.
        assert_false($answer['success']); // Refused.
        assert_true($answer['locked']); // As locked.
    });
});

test('#455: after five wrong from a known address it is treated as a stranger, not refused', function (): void
{
    g2mlLockTest_withAccount(function (array $account): void
    {
        g2mlLockTest_known($account, '198.51.100.7'); // The usual place.

        for ($i = 0; $i < 5; $i++) // Five wrong from it.
        {
            assert_false(g2mlLockTest_try($account, '198.51.100.7')['locked']); // Each is checked.
        }

        assert_same(null, g2mlLockTest_row($account)['lockedUntil']); // No account-wide lock.
        assert_same(0, g2mlLockTest_places('login_account')); // Nothing on the strangers' count yet.
        g2mlLockTest_try($account, '198.51.100.7'); // A sixth.
        assert_same(1, g2mlLockTest_places('login_account')); // Counted as a stranger's.
        assert_same(1, (int) g2mlLockTest_row($account)['failedLoginAttempts']); // And against the account.
        assert_true(g2mlLockTest_try($account, '198.51.100.7', true)['success']); // No lock is running, so the right one signs in.
    });
});

test('#455: once a known address has used its tries, a lock applies to it too', function (): void
{
    g2mlLockTest_withAccount(function (array $account): void
    {
        g2mlLockTest_known($account, '198.51.100.7'); // The usual place.

        for ($i = 0; $i < 10; $i++) // Five on its own count, then five as a stranger.
        {
            g2mlLockTest_try($account, '198.51.100.7'); // Wrong.
        }

        assert_true(isAccountLocked(g2mlLockTest_row($account))['locked']); // Locked.
        assert_true(g2mlLockTest_try($account, '198.51.100.7', true)['locked']); // For that address as well.
    });
});

test('#455: wrong passwords from one known address do not count against another', function (): void
{
    g2mlLockTest_withAccount(function (array $account): void
    {
        assert_true(g2mlLockTest_try($account, '198.51.100.21', true)['success']); // The office.
        assert_true(g2mlLockTest_try($account, '198.51.100.22', true)['success']); // Home.

        for ($i = 0; $i < 5; $i++) // Somebody in the office.
        {
            g2mlLockTest_try($account, '198.51.100.21'); // Wrong.
        }

        g2mlLockTest_strangerLocks($account); // And a stranger locks the account.
        assert_true(g2mlLockTest_try($account, '198.51.100.22', true)['success']); // Home still gets in.
    });
});

test('#455: known addresses share a daily limit, after which they are treated as strangers', function (): void
{
    g2mlLockTest_withAccount(function (array $account): void
    {
        g2mlLockTest_known($account, '198.51.100.7'); // The usual place.

        for ($round = 0; $round < 4; $round++) // Four rounds of four wrong and one right: sixteen wrong.
        {
            for ($i = 0; $i < 4; $i++) // Four wrong.
            {
                assert_false(g2mlLockTest_try($account, '198.51.100.7')['locked']); // Checked.
            }

            assert_true(g2mlLockTest_try($account, '198.51.100.7', true)['success']); // The right one clears the short count only.
        }

        for ($i = 0; $i < 3; $i++) // Three more: nineteen wrong in the day.
        {
            g2mlLockTest_try($account, '198.51.100.7'); // Wrong.
        }

        assert_same(0, g2mlLockTest_places('login_account')); // All on the known count.
        g2mlLockTest_try($account, '198.51.100.7'); // The twentieth.
        assert_same(1, g2mlLockTest_places('login_account')); // The known count is used up, so it is a stranger's.
    });
});

test('#455: at the default settings strangers get 77 wrong passwords a day; a known address still works', function (): void
{
    g2mlLockTest_withAccount(function (array $account): void
    {
        g2mlLockTest_known($account, '198.51.100.7'); // The usual place.

        assert_same(77, g2mlLockTest_tried($account, '203.0.113.10', 90)); // 96 a day, less the 19 kept for known places.
        dbUpdate('UPDATE `tblUsers` SET `failedLoginAttempts` = 0, `lockedUntil` = NULL WHERE `userUID` = ?', 'i', [$account['uid']]); // No lock running.
        assert_true(g2mlLockTest_try($account, '192.0.2.200', true)['locked']); // The next is refused even with the right password.
        assert_true(g2mlLockTest_try($account, '198.51.100.7', true)['success']); // The owner's usual place still works.
    });
});

test('#455: with stricter settings the day allows no more than the old lock did', function () use ($db): void
{
    g2mlLockTest_withSettings($db, 5, 3600, function (): void // Five, then an hour: 24 a day before.
    {
        g2mlLockTest_withAccount(function (array $account): void
        {
            g2mlLockTest_known($account, '198.51.100.7'); // The usual place.

            $strangers = g2mlLockTest_tried($account, '203.0.113.10', 40); // From a stranger.
            $known     = g2mlLockTest_tried($account, '198.51.100.7', 40); // From the usual place.

            assert_same(20, $strangers); // The strangers' share.
            assert_same(4, $known); // The known places' share: 24 together.
        });
    });
});

test('#455: when the settings allow under two guesses a day, everything works as before', function () use ($db): void
{
    g2mlLockTest_withSettings($db, 5, 86400, function (): void // Five, then a whole day.
    {
        g2mlLockTest_withAccount(function (array $account): void
        {
            g2mlLockTest_known($account, '198.51.100.7'); // The usual place.
            g2mlLockTest_expiredLock($account); // A lock that has run out.
            g2mlLockTest_try($account, '203.0.113.10'); // One wrong one.
            assert_true(isAccountLocked(g2mlLockTest_row($account))['locked']); // It locks at once, as before.
            assert_true(g2mlLockTest_try($account, '198.51.100.7', true)['locked']); // And for a known place too.
        });
    });
});

test('#455: a limit of 0 tries is read as 1, so a known address still signs in', function () use ($db): void
{
    g2mlLockTest_withSettings($db, 0, 900, function (): void // Nothing allowed, as set.
    {
        g2mlLockTest_withAccount(function (array $account): void
        {
            g2mlLockTest_known($account, '198.51.100.7'); // The usual place.
            assert_true(g2mlLockTest_try($account, '198.51.100.7', true)['success']); // The owner gets in.
        });
    });
});

test('#455: an address used before a password reset is no longer trusted', function (): void
{
    g2mlLockTest_withAccount(function (array $account): void
    {
        assert_true(g2mlLockTest_try($account, '198.51.100.7', true)['success']); // Signed in from here before.
        $token = bin2hex(random_bytes(32)); // A reset link's secret.
        dbUpdate( // Stored as the site does.
            'UPDATE `tblUsers` SET `passwordResetToken` = ?, `passwordResetExpiry` = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE `userUID` = ?', // The link and its end time.
            'si', // Text and a number.
            [hash('sha256', $token), $account['uid']] // Only the fingerprint is stored.
        );
        $_SERVER['REMOTE_ADDR'] = '198.51.100.99'; // Reset from somewhere else.
        assert_true(resetPassword($token, 'Right-Password-455!x')['success']); // Reset.
        g2mlLockTest_strangerLocks($account); // A stranger locks the account.
        $_SERVER['REMOTE_ADDR'] = '198.51.100.7'; // The old place.
        assert_true(loginUser($account['email'], 'Right-Password-455!x')['locked']); // Held by the lock like anyone new.
    });
});

test('#455: a password change keeps trust only in the sign-in that made it', function (): void
{
    g2mlLockTest_withAccount(function (array $account): void
    {
        assert_true(g2mlLockTest_try($account, '198.51.100.31', true)['success']); // An earlier sign-in.
        assert_true(g2mlLockTest_try($account, '198.51.100.32', true)['success']); // The one that changes the password.
        assert_true(changePassword($account['uid'], 'Right-Password-455!', 'Right-Password-455!x', g2ml_test_count_root())['success']); // Changed.
        g2mlLockTest_strangerLocks($account); // A stranger locks the account.

        $_SERVER['REMOTE_ADDR'] = '198.51.100.31'; // The earlier place.
        assert_true(loginUser($account['email'], 'Right-Password-455!x')['locked']); // No longer trusted.
        $_SERVER['REMOTE_ADDR'] = '198.51.100.32'; // Where the change was made.
        assert_true(loginUser($account['email'], 'Right-Password-455!x')['success']); // Still trusted.
    });
});

test('#455: a lock and a used-up count are refused in the same words', function (): void
{
    g2mlLockTest_withAccount(function (array $account): void
    {
        g2mlLockTest_strangerLocks($account); // Locked.
        $byLock = g2mlLockTest_try($account, '203.0.113.11', true); // Refused by the lock.
        g2mlLockTest_tried($account, '203.0.113.10', 80); // Use up the strangers' day.
        dbUpdate('UPDATE `tblUsers` SET `failedLoginAttempts` = 0, `lockedUntil` = NULL WHERE `userUID` = ?', 'i', [$account['uid']]); // No lock running.
        $byCount = g2mlLockTest_try($account, '203.0.113.11', true); // Refused by the count.

        assert_true($byCount['locked']); // Refused.
        assert_same($byLock['error'], $byCount['error']); // In the same words.
        assert_same(g2ml_words('login.locked_message', 'Account temporarily locked. Please try again later or reset your password.'), $byLock['error']); // The translatable ones.
    });
});

test('#455: a guess is refused, not tried, when the count is busy', function (): void
{
    g2mlLockTest_withAccount(function (array $account): void
    {
        $other = g2ml_test_connect( // A second connection, to hold the lock a busy site would hold.
            getenv('G2ML_TEST_DB_SOCKET'), // As the runner connects.
            g2ml_test_env('G2ML_TEST_DB_HOST', '127.0.0.1'), // Server.
            (int) g2ml_test_env('G2ML_TEST_DB_PORT', '3306'), // Port.
            g2ml_test_env('G2ML_TEST_DB_NAME', 'mwtools_Go2MyLink'), // Database.
            g2ml_test_env('G2ML_TEST_DB_USER', 'root'), // User.
            g2ml_test_env('G2ML_TEST_DB_PASS', '') // Password.
        );
        $row     = dbSelectOne('SELECT `passwordHash` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$account['uid']]); // For the count's name.
        $subject = g2ml_signInCountHash($account['uid'], (string) $row['passwordHash']); // Whose count.
        $name    = 'g2ml_form_' . substr(hash('sha256', 'login_account|' . $subject), 0, 40); // The lock's name.
        mysqli_query($other, "SELECT GET_LOCK('" . $name . "', 1)"); // Held elsewhere.

        try
        {
            $answer = g2mlLockTest_try($account, '203.0.113.11', true); // Even the right password.
        }
        finally
        {
            mysqli_close($other); // The lock goes with the connection.
        }

        assert_false($answer['success']); // Not tried.
        assert_true($answer['locked']); // Refused.
    });
});

test('#455: a password reset clears every count and the lock at once', function (): void
{
    g2mlLockTest_withAccount(function (array $account): void
    {
        g2mlLockTest_known($account, '198.51.100.7'); // The usual place.

        for ($i = 0; $i < 5; $i++) // Fill both kinds of count.
        {
            g2mlLockTest_try($account, '198.51.100.7'); // Known.
            g2mlLockTest_try($account, '203.0.113.10'); // Stranger.
        }

        $token = bin2hex(random_bytes(32)); // A reset link's secret.
        dbUpdate( // Stored as the site does.
            'UPDATE `tblUsers` SET `passwordResetToken` = ?, `passwordResetExpiry` = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE `userUID` = ?', // The link and its end time.
            'si', // Text and a number.
            [hash('sha256', $token), $account['uid']] // Only the fingerprint is stored.
        );
        assert_true(resetPassword($token, 'Another-Password-455!')['success']); // Reset.
        $_SERVER['REMOTE_ADDR'] = '198.51.100.7'; // The known place.
        assert_true(loginUser($account['email'], 'Another-Password-455!')['success']); // Straight in.
        $_SERVER['REMOTE_ADDR'] = '203.0.113.10'; // The stranger's place.
        assert_true(loginUser($account['email'], 'Another-Password-455!')['success']); // Straight in too.
    });
});

test('#455: refused attempts do not use up the daily limit', function (): void
{
    g2mlLockTest_withAccount(function (array $account): void
    {
        for ($i = 0; $i < 5; $i++) // Lock it.
        {
            g2mlLockTest_try($account, '203.0.113.10'); // Wrong.
        }

        assert_same(5, g2mlLockTest_places('login_account')); // Five counted.

        for ($i = 0; $i < 6; $i++) // Six refused.
        {
            g2mlLockTest_try($account, '203.0.113.10'); // Refused by the lock.
        }

        assert_same(5, g2mlLockTest_places('login_account')); // Still five.
    });
});

test('#455: IPv6 addresses in one /64 block count as one known connection', function (): void
{
    g2mlLockTest_withAccount(function (array $account): void
    {
        g2mlLockTest_known($account, '2001:db8:1:2::1'); // The usual block.

        for ($i = 0; $i < 5; $i++) // A stranger locks the account.
        {
            g2mlLockTest_try($account, '2001:db8:9:9::1'); // Another block.
        }

        assert_true(g2mlLockTest_try($account, '2001:db8:1:2:aaaa::9', true)['success']); // Same block, new address.
    });
});

test('#455: the placeholder address is never a known one', function (): void
{
    g2mlLockTest_withAccount(function (array $account): void
    {
        g2mlLockTest_known($account, '0.0.0.0'); // What is stored when no address was reported.

        for ($i = 0; $i < 5; $i++) // Lock it.
        {
            g2mlLockTest_try($account, '203.0.113.10'); // Wrong.
        }

        assert_true(g2mlLockTest_try($account, '0.0.0.0', true)['locked']); // Still a stranger.
    });
});

test('#455: if the counts cannot be kept, the account lock works as it did before', function () use ($db): void
{
    g2mlLockTest_withAccount(function (array $account) use ($db): void
    {
        g2mlLockTest_known($account, '198.51.100.7'); // A known place.
        mysqli_query($db, 'RENAME TABLE `tblFormAttempts` TO `tblFormAttemptsAway455`'); // The counts are unavailable.

        try
        {
            for ($i = 0; $i < 5; $i++) // Five wrong.
            {
                g2mlLockTest_try($account, '203.0.113.10'); // Stranger.
            }

            assert_true(isAccountLocked(g2mlLockTest_row($account))['locked']); // Locked.
            assert_true(g2mlLockTest_try($account, '198.51.100.7', true)['locked']); // The known place cannot be counted, so the lock applies to it.

            g2mlLockTest_expiredLock($account); // The lock runs out.
            g2mlLockTest_try($account, '203.0.113.10'); // One wrong one.
            assert_true(isAccountLocked(g2mlLockTest_row($account))['locked']); // With no daily limit possible, it locks at once, as before.
        }
        finally
        {
            mysqli_query($db, 'RENAME TABLE `tblFormAttemptsAway455` TO `tblFormAttempts`'); // Put it back.
        }
    });
});

test('#455: the connection that reset the password is trusted, whatever strangers do before the sign-in', function (): void
{
    g2mlLockTest_withAccount(function (array $account): void
    {
        $token = bin2hex(random_bytes(32)); // A reset link's secret.
        dbUpdate( // Stored as the site does.
            'UPDATE `tblUsers` SET `passwordResetToken` = ?, `passwordResetExpiry` = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE `userUID` = ?', // The link and its end time.
            'si', // Text and a number.
            [hash('sha256', $token), $account['uid']] // Only the fingerprint is stored.
        );
        $_SERVER['REMOTE_ADDR'] = '198.51.100.40'; // A place never signed in from.
        assert_true(resetPassword($token, 'Right-Password-455!x')['success']); // Reset.
        g2mlLockTest_tried($account, '203.0.113.10', 90); // Strangers use up their whole day.
        dbUpdate('UPDATE `tblUsers` SET `failedLoginAttempts` = 5, `lockedUntil` = ? WHERE `userUID` = ?', 'si', [date('Y-m-d H:i:s', time() + 900), $account['uid']]); // And a lock is running.
        $_SERVER['REMOTE_ADDR'] = '198.51.100.40'; // Where the reset was made.
        assert_true(loginUser($account['email'], 'Right-Password-455!x')['success']); // Still gets in.
    });
});

test('#455: the connection that changed the password is trusted, even if its sign-in began elsewhere', function (): void
{
    g2mlLockTest_withAccount(function (array $account): void
    {
        assert_true(g2mlLockTest_try($account, '198.51.100.31', true)['success']); // Signed in from here.
        $_SERVER['REMOTE_ADDR'] = '198.51.100.50'; // The address has changed since.
        assert_true(changePassword($account['uid'], 'Right-Password-455!', 'Right-Password-455!x', g2ml_test_count_root())['success']); // Changed.
        dbDelete('DELETE FROM `tblUserSessions` WHERE `userUID` = ?', 'i', [$account['uid']]); // Signed out.
        g2mlLockTest_strangerLocks($account); // A stranger locks the account.
        $_SERVER['REMOTE_ADDR'] = '198.51.100.50'; // Where the change was made.
        assert_true(loginUser($account['email'], 'Right-Password-455!x')['success']); // Trusted.
    });
});

test('#455: the record of a password change or reset is written before the e-mail about it', function (): void
{
    g2mlLockTest_withAccount(function (array $account): void
    {
        $seen = []; // How many records there were each time an e-mail was about to go.
        $GLOBALS['g2ml_email_send_override'] = function () use ($account, &$seen): bool // Stands in for the mail server.
        {
            $row = dbSelectOne( // The records the sign-in lock reads.
                'SELECT COUNT(*) AS `number` FROM `tblActivityLog` WHERE `userUID` = ? AND `logAction` IN (\'password_reset\', \'change_password\') AND `logStatus` = \'success\'', // Either kind.
                'i', // A number.
                [$account['uid']] // This account.
            );
            $seen[] = (int) $row['number']; // Kept for the check below.

            return true; // Sent.
        };
        $_SERVER['REMOTE_ADDR'] = '198.51.100.60'; // Where both are done from.
        assert_true(changePassword($account['uid'], 'Right-Password-455!', 'Right-Password-455!x', g2ml_test_count_root())['success']); // Changed.
        $token = bin2hex(random_bytes(32)); // A reset link's secret.
        dbUpdate( // Stored as the site does.
            'UPDATE `tblUsers` SET `passwordResetToken` = ?, `passwordResetExpiry` = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE `userUID` = ?', // The link and its end time.
            'si', // Text and a number.
            [hash('sha256', $token), $account['uid']] // Only the fingerprint is stored.
        );
        assert_true(resetPassword($token, 'Right-Password-455!y')['success']); // Reset.
        assert_same([1, 2], $seen); // Each record was there before its e-mail.
    });
});

test('#455: a password change made before the latest one gives no trust', function (): void
{
    g2mlLockTest_withAccount(function (array $account): void
    {
        $_SERVER['REMOTE_ADDR'] = '198.51.100.50'; // An old change from here.
        assert_true(changePassword($account['uid'], 'Right-Password-455!', 'Right-Password-455!x', g2ml_test_count_root())['success']); // Changed.
        dbUpdate('UPDATE `tblActivityLog` SET `createdAt` = DATE_SUB(`createdAt`, INTERVAL 1 DAY) WHERE `userUID` = ?', 'i', [$account['uid']]); // A day ago.
        $_SERVER['REMOTE_ADDR'] = '198.51.100.51'; // The latest change from here.
        assert_true(changePassword($account['uid'], 'Right-Password-455!x', 'Right-Password-455!y', g2ml_test_count_root())['success']); // Changed again.
        g2mlLockTest_strangerLocks($account); // A stranger locks the account.
        $_SERVER['REMOTE_ADDR'] = '198.51.100.50'; // The old change's place.
        assert_true(loginUser($account['email'], 'Right-Password-455!y')['locked']); // Not trusted.
    });
});

test('#455: wrong passwords sent at the same moment cannot pass the five-try lock', function (): void
{
    g2mlLockTest_withAccount(function (array $account): void
    {
        $startAt   = number_format(microtime(true) + 1.5, 4, '.', ''); // When they all begin.
        $processes = []; // The workers.

        for ($i = 0; $i < 20; $i++) // Twenty at once.
        {
            $command = [PHP_BINARY, dirname(__DIR__) . '/fixtures/signin_race_worker.php', $startAt, $account['email'], '203.0.113.10']; // One wrong password.
            $pipes   = []; // Its output.
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes); // Start it.
            assert_true(is_resource($process), 'Could not start a worker'); // It started.
            $processes[] = [$process, $pipes[1]]; // Keep it.
        }

        $answers = ['tried' => 0, 'locked' => 0]; // How they ended.

        foreach ($processes as [$process, $pipe]) // Each worker.
        {
            $answer = trim((string) stream_get_contents($pipe)); // What it said.
            fclose($pipe); // Done with its output.
            proc_close($process); // And with it.
            assert_true(isset($answers[$answer]), 'A worker failed: ' . $answer); // One of the two.
            $answers[$answer]++; // Count it.
        }

        assert_same(['tried' => 5, 'locked' => 15], $answers); // Only five passwords were looked at.
    });
});

test('#455: when the strangers\' share is under the lock\'s own tries, the old lock is used unchanged', function () use ($db): void
{
    g2mlLockTest_withSettings($db, 5, 21600, function (): void // Five, then six hours: 4 a day, so 3 for strangers.
    {
        g2mlLockTest_withAccount(function (array $account): void
        {
            for ($i = 0; $i < 4; $i++) // Four wrong: more than the strangers' share would have been.
            {
                assert_false(g2mlLockTest_try($account, '203.0.113.10')['locked']); // Each is tried.
            }

            assert_true(g2mlLockTest_try($account, '203.0.113.11', true)['success']); // A new connection still gets in.

            for ($i = 0; $i < 5; $i++) // Five wrong lock it, as they always did.
            {
                g2mlLockTest_try($account, '203.0.113.10'); // Wrong.
            }

            assert_true(isAccountLocked(g2mlLockTest_row($account))['locked']); // Locked.
            g2mlLockTest_expiredLock($account); // The lock runs out.
            g2mlLockTest_try($account, '203.0.113.10'); // One wrong one.
            assert_true(isAccountLocked(g2mlLockTest_row($account))['locked']); // Locked at once, so no more guesses a day than before.
            assert_same(0, g2mlLockTest_places('login_account')); // No counts are used.
        });
    });
});
