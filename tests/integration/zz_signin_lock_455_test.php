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

test('#455: five wrong from a known address stop that address but do not lock the account', function (): void
{
    g2mlLockTest_withAccount(function (array $account): void
    {
        g2mlLockTest_known($account, '198.51.100.7'); // The usual place.

        for ($i = 0; $i < 5; $i++) // Five wrong from it.
        {
            assert_false(g2mlLockTest_try($account, '198.51.100.7')['locked']); // Each is checked.
        }

        assert_true(g2mlLockTest_try($account, '198.51.100.7', true)['locked']); // The sixth is refused unchecked.
        assert_same(null, g2mlLockTest_row($account)['lockedUntil']); // No account-wide lock.
        assert_true(g2mlLockTest_try($account, '203.0.113.11', true)['success']); // Other places are unaffected.
    });
});

test('#455: all known addresses together have a daily limit, which signing in does not clear', function (): void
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

        for ($i = 0; $i < 4; $i++) // Four more: twenty wrong in the day.
        {
            assert_false(g2mlLockTest_try($account, '198.51.100.7')['locked']); // Still checked.
        }

        assert_true(g2mlLockTest_try($account, '198.51.100.7', true)['locked']); // The day's twenty are used, even for the right password.
    });
});

test('#455: strangers get 80 wrong passwords a day per account; a known address still works', function (): void
{
    g2mlLockTest_withAccount(function (array $account): void
    {
        g2mlLockTest_known($account, '198.51.100.7'); // The usual place.

        for ($i = 0; $i < 80; $i++) // Eighty checked guesses, the lock lifted each time.
        {
            dbUpdate('UPDATE `tblUsers` SET `failedLoginAttempts` = 0, `lockedUntil` = NULL WHERE `userUID` = ?', 'i', [$account['uid']]); // No lock in the way.
            assert_false(g2mlLockTest_try($account, '203.0.113.' . ($i % 200))['locked']); // Each is checked.
        }

        dbUpdate('UPDATE `tblUsers` SET `failedLoginAttempts` = 0, `lockedUntil` = NULL WHERE `userUID` = ?', 'i', [$account['uid']]); // No lock running.
        assert_true(g2mlLockTest_try($account, '192.0.2.200', true)['locked']); // The next is refused even with the right password.
        assert_true(g2mlLockTest_try($account, '198.51.100.7', true)['success']); // The owner's usual place still works.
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
