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
 * 🧪 Integration tests — failed password and breach steps are reported (#344)
 * ============================================================================
 *
 * A temporary database trigger makes one kind of change fail. Named to run
 * last because it loads the e-mail functions (see zz_api_key_resume_test.php).
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #344
 * ============================================================================
 */

// Check types strictly.
declare(strict_types=1);

// Do nothing without a test database.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

// The account helpers and the quiet e-mail helper.
require_once __DIR__ . '/zz_api_key_resume_test.php';

/**
 * Run some work while a trigger refuses chosen updates, then remove it.
 *
 * @param mysqli   $db     The test connection.
 * @param string   $table  The table to guard.
 * @param string   $when   The trigger condition that refuses a row.
 * @param callable $work   What to run.
 */
function g2mlBreachFailTest_blocked(mysqli $db, string $table, string $when, callable $work): void
{
    // Create the trigger before any transaction starts.
    $created = mysqli_query(
        $db,
        'CREATE TRIGGER `g2ml_test_block_344` BEFORE UPDATE ON `' . $table . '` FOR EACH ROW BEGIN IF ' . $when
        . " THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Blocked by test'; END IF; END"
    );

    // Stop if it could not be made.
    assert_true($created !== false);

    try
    {
        // Run the work.
        $work();
    }
    finally
    {
        // Always remove the trigger.
        mysqli_query($db, 'DROP TRIGGER IF EXISTS `g2ml_test_block_344`');
    }
}

/**
 * An account with a known password and an outstanding reset link.
 *
 * @return array{userUID: int, token: string}
 */
function g2mlBreachFailTest_account(): array
{
    // A fresh account.
    $owner = g2mlKeyPauseTest_owner();
    // The link's secret.
    $token = bin2hex(random_bytes(32));
    // Store the password and the link.
    dbUpdate(
        'UPDATE `tblUsers` SET `passwordHash` = ?, `passwordResetToken` = ?, `passwordResetExpiry` = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE `userUID` = ?',
        'ssi',
        [g2ml_hashPassword('Old-Pass-344-word!'), hash('sha256', $token), $owner['userUID']]
    );

    // Hand both back.
    return ['userUID' => $owner['userUID'], 'token' => $token];
}

/**
 * Count the e-mails sent while some work runs.
 *
 * @param  callable $work  What to run.
 * @return int             How many e-mails were asked for.
 */
function g2mlBreachFailTest_emails(callable $work): int
{
    // Load the e-mail functions.
    g2mlKeyResumeTest_quietEmail();
    // Start at none.
    $count = 0;
    // Count instead of sending.
    $GLOBALS['g2ml_email_send_override'] = function () use (&$count): bool
    {
        // One more.
        $count++;
        // Pretend it went.
        return true;
    };

    try
    {
        // Run the work.
        $work();
    }
    finally
    {
        // Remove the e-mail seam.
        unset($GLOBALS['g2ml_email_send_override']);
    }

    // The total.
    return $count;
}

test('#344: changing the password cancels an older reset link', function (): void
{
    // An account with a link.
    $account = g2mlBreachFailTest_account();

    // Change the password.
    g2mlBreachFailTest_emails(function () use ($account): void
    {
        // It works.
        assert_true(changePassword($account['userUID'], 'Old-Pass-344-word!', 'New-Pass-344-word!', g2ml_test_count_root())['success']);
    });

    // The old link no longer works.
    assert_false(validatePasswordResetToken($account['token'])['valid']);
    // Both columns are empty.
    $row = dbSelectOne('SELECT `passwordResetToken`, `passwordResetExpiry` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$account['userUID']]);
    // No token.
    assert_same(null, $row['passwordResetToken']);
    // No expiry.
    assert_same(null, $row['passwordResetExpiry']);
});

test('#344: a password that cannot be saved is reported and no e-mail is sent', function () use ($db): void
{
    // An account with a link.
    $account = g2mlBreachFailTest_account();

    // Refuse changes to this one account.
    g2mlBreachFailTest_blocked($db, 'tblUsers', 'OLD.`userUID` = ' . $account['userUID'], function () use ($account): void
    {
        // Count e-mails over both ways of setting a password.
        $sent = g2mlBreachFailTest_emails(function () use ($account): void
        {
            // Changing reports failure.
            assert_false(changePassword($account['userUID'], 'Old-Pass-344-word!', 'New-Pass-344-word!', g2ml_test_count_root())['success']);
            // Resetting reports failure.
            assert_false(resetPassword($account['token'], 'New-Pass-344-word!')['success']);
        });

        // Nothing was announced.
        assert_same(0, $sent);
    });
});

/**
 * Run the real breach response inside a transaction that is undone afterwards.
 *
 * @param  string|null $salt  A new salt, or null.
 * @return array{result: array, emails: int, logged: bool, lastRun: string}
 */
function g2mlBreachFailTest_run(?string $salt = null): array
{
    // The breach response.
    require_once dirname(__DIR__, 2) . '/web/_functions/breach_response.php';
    // The administrator who runs it.
    $admin = g2mlKeyPauseTest_owner();
    // A session to end.
    dbInsert(
        'INSERT INTO `tblUserSessions` (`userUID`, `sessionToken`, `expiresAt`, `isActive`) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY), 1)',
        'is',
        [$admin['userUID'], hash('sha256', bin2hex(random_bytes(32)))]
    );
    // What will be handed back.
    $out = [];
    // Undo everything afterwards.
    dbBeginTransaction();
    // The audit file cannot be written on a read-only copy: keep that quiet.
    set_error_handler(function (): bool
    {
        // Handled.
        return true;
    }, E_WARNING);

    try
    {
        // No waiting time between test runs.
        setSetting('security.breach_response_cooldown', 0, 'System');
        // Run it, counting e-mails.
        $out['emails'] = g2mlBreachFailTest_emails(function () use (&$out, $admin, $salt): void
        {
            // The real run.
            $out['result'] = g2ml_breachResponse($admin['userUID'], 'test', $salt);
        });
        // Was a failure written to the activity log?
        $row = dbSelectOne(
            "SELECT COUNT(*) AS `n` FROM `tblActivityLog` WHERE `logAction` = 'breach_response' AND `logStatus` = 'failed' AND `userUID` = ?",
            'i',
            [$admin['userUID']]
        );
        // Yes or no.
        $out['logged'] = ((int) $row['n'] > 0);
        // The stored time that starts the waiting period.
        $last = dbSelectOne("SELECT `settingValue` FROM `tblSettings` WHERE `settingID` = 'security.last_breach_response' AND `settingScope` = 'System'");
        // As text.
        $out['lastRun'] = (string) $last['settingValue'];
    }
    finally
    {
        // Normal warnings again.
        restore_error_handler();
        // Put everything back.
        dbRollback();
        // Forget the test waiting time.
        unset($GLOBALS['_g2ml_settings_cache']['System']['security.breach_response_cooldown']);
        // Forget the test run time.
        unset($GLOBALS['_g2ml_settings_cache']['System']['security.last_breach_response']);
    }

    // The result.
    return $out;
}

test('#344: a breach response that cannot cancel passwords fails and sends no e-mail', function () use ($db): void
{
    // Refuse the cancelling change.
    g2mlBreachFailTest_blocked($db, 'tblUsers', "NEW.`passwordHash` = '[INVALIDATED]'", function (): void
    {
        // Run it.
        $out = g2mlBreachFailTest_run();
        // Not a success.
        assert_false($out['result']['success']);
        // Both facts are named.
        assert_same(['passwords', 'emails_not_sent'], $out['result']['failed_steps']);
        // Nobody was told something untrue.
        assert_same(0, $out['emails']);
        // A second run is allowed at once.
        assert_true($out['result']['wait_lifted']);
        // The waiting period was cleared.
        assert_same('', $out['lastRun']);
        // It was logged.
        assert_true($out['logged']);
    });
});

test('#344: a breach response that cannot end sessions fails', function () use ($db): void
{
    // Refuse ending sessions.
    g2mlBreachFailTest_blocked($db, 'tblUserSessions', 'NEW.`isActive` = 0', function (): void
    {
        // Run it.
        $out = g2mlBreachFailTest_run();
        // Not a success.
        assert_false($out['result']['success']);
        // The step is named.
        assert_same(['sessions'], $out['result']['failed_steps']);
        // E-mails went out, so the waiting time stays.
        assert_false($out['result']['wait_lifted']);
        // The run time is kept.
        assert_true($out['lastRun'] !== '');
        // It was logged.
        assert_true($out['logged']);
    });
});

test('#344: a breach response whose salt change fails is not a success', function (): void
{
    // A salt of the wrong shape is refused.
    $out = g2mlBreachFailTest_run('not-a-salt');
    // Not a success.
    assert_false($out['result']['success']);
    // The step is named.
    assert_same(['salt'], $out['result']['failed_steps']);
});
