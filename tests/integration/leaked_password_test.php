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
 * 🧪 Integration test — a leaked password is refused wherever one is set (#351)
 * ============================================================================
 *
 * Owner decision D-120. The real registerUser(), changePassword(),
 * resetPassword() and loginUser() against the database, with a stand-in for the
 * service: no test contacts it.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @author     MWBM Partners Ltd (MWservices)
 * @since      v1.0.0 — Launch (#351)
 * ============================================================================
 */

declare(strict_types=1);

require_once __DIR__ . '/../../web/_functions/auth.php'; // The account functions.

// The password the stand-in lists as leaked, and one it does not.
const G2ML_LEAK_IT_LISTED = 'Listed-Password-351!';
const G2ML_LEAK_IT_CLEAR  = 'Clear-Password-351!';

/**
 * Run a body with the check switched on and a stand-in that lists one password,
 * then put the setting and the usual stand-in back.
 *
 * @param  bool     $reachable  False: the stand-in gives no answer.
 * @param  bool     $on         Whether the setting is on.
 * @param  callable $body       Given the list of addresses asked, by reference.
 * @return void
 */
function g2mlLeakIT_with(bool $reachable, bool $on, callable $body): void
{
    $usual = $GLOBALS['g2ml_leaked_password_transport']; // From bootstrap.php.
    $cache = $GLOBALS['_g2ml_settings_cache']; // The settings as loaded.
    $asked = []; // The addresses asked.

    $GLOBALS['g2ml_leaked_password_transport'] = function (string $url) use (&$asked, $reachable): string|false
    {
        $asked[] = $url; // Note it.

        if (!$reachable) // Pretend the service is down.
        {
            return false; // No answer.
        }

        return substr(strtoupper(sha1(G2ML_LEAK_IT_LISTED)), 5) . ':7'; // One listed password.
    };

    $GLOBALS['_g2ml_settings_cache']['System']['security.password_leak_check'] = $on; // The switch.

    $hadMail = isset($GLOBALS['g2ml_email_send_override']); // Was a mail stand-in set?
    $mail    = null; // The earlier one, if any.

    if ($hadMail) // There was one.
    {
        $mail = $GLOBALS['g2ml_email_send_override']; // Keep it.
    }

    $GLOBALS['g2ml_email_send_override'] = static function (): bool
    {
        return true; // No e-mail is sent by these tests.
    };

    try
    {
        $body($asked); // The test itself.
    }
    finally
    {
        $GLOBALS['g2ml_leaked_password_transport'] = $usual; // Put back.
        $GLOBALS['_g2ml_settings_cache'] = $cache; // Put back.
        unset($GLOBALS['g2ml_email_send_override']); // Remove this one.

        if ($hadMail) // There was one before.
        {
            $GLOBALS['g2ml_email_send_override'] = $mail; // Put it back.
        }
    }
}

/**
 * The stored password hash and reset token of one account.
 */
function g2mlLeakIT_row(mysqli $db, string $email): ?array
{
    $statement = mysqli_prepare($db, 'SELECT `userUID`, `passwordHash`, `passwordResetToken` FROM `tblUsers` WHERE `email` = ?'); // Prepared.
    mysqli_stmt_bind_param($statement, 's', $email); // Whose.
    mysqli_stmt_execute($statement); // Ask.
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($statement)); // The row.
    mysqli_stmt_close($statement); // Release.

    if (!is_array($row)) // No such account.
    {
        return null; // None.
    }

    return $row; // The account.
}

/**
 * Allow a password to be saved once in a test, with a fresh account.
 */
function g2mlLeakIT_account(mysqli $db): array
{
    $email = 'leak351-' . bin2hex(random_bytes(6)) . '@example.test'; // A new address.
    assert_true(registerUser($email, G2ML_LEAK_IT_CLEAR, 'Leak', 'Tester', true, true)['success']); // Made.

    return g2mlLeakIT_row($db, $email) + ['email' => $email]; // The account.
}

/**
 * Give an account a new reset link and return its secret.
 */
function g2mlLeakIT_resetToken(mysqli $db, int $userUID): string
{
    $token     = bin2hex(random_bytes(32)); // The secret.
    $tokenHash = hash('sha256', $token); // As stored.
    $statement = mysqli_prepare($db, 'UPDATE `tblUsers` SET `passwordResetToken` = ?, `passwordResetExpiry` = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE `userUID` = ?'); // Prepared.
    mysqli_stmt_bind_param($statement, 'si', $tokenHash, $userUID); // Values.
    mysqli_stmt_execute($statement); // Write.
    mysqli_stmt_close($statement); // Release.

    return $token; // The secret.
}

/**
 * Register the leaked-password checks that need a real database: the seeded
 * setting, and the sign-up, change and reset paths refusing a known leaked password.
 *
 * @param  mysqli $db The database connection the checks use.
 * @return void
 */
function g2ml_leakedPassword_register(mysqli $db): void
{
    test('#351: the seeded setting exists once and is a yes/no value', function () use ($db): void
    {
        $result = mysqli_query($db, "SELECT `settingDefault`, `settingDataType` FROM `tblSettings` WHERE `settingID` = 'security.password_leak_check'"); // The row.
        assert_same([['settingDefault' => '1', 'settingDataType' => 'boolean']], mysqli_fetch_all($result, MYSQLI_ASSOC)); // On by default.
    });

    test('#351: sign-up, change and reset refuse a leaked password and save nothing; sign-in never asks', function () use ($db): void
    {
        require_once __DIR__ . '/../../web/_functions/email.php'; // The e-mails a sign-up and a reset send.

        $email = 'leak351-' . bin2hex(random_bytes(6)) . '@example.test'; // A new address.

        g2mlLeakIT_with(true, true, function (array &$asked) use ($db, $email): void
        {
            $refused = registerUser($email, G2ML_LEAK_IT_LISTED, 'Leak', 'Tester', true, true); // Sign up.
            assert_false($refused['success']); // Refused.
            assert_contains('leaked from other websites', $refused['error']); // Plainly.
            assert_same(null, g2mlLeakIT_row($db, $email)); // No account.

            assert_true(registerUser($email, G2ML_LEAK_IT_CLEAR, 'Leak', 'Tester', true, true)['success']); // Another is fine.
            $before = g2mlLeakIT_row($db, $email); // As made.

            // An address already in use gets the same refusal, so the answer
            // does not say whether it has an account.
            assert_same($refused['error'], registerUser($email, G2ML_LEAK_IT_LISTED, 'Leak', 'Tester', true, true)['error']); // The same.

            $change = changePassword((int) $before['userUID'], G2ML_LEAK_IT_CLEAR, G2ML_LEAK_IT_LISTED, g2ml_test_count_root()); // Change.
            assert_same($refused['error'], $change['error']); // Refused.
            assert_same($before['passwordHash'], g2mlLeakIT_row($db, $email)['passwordHash']); // Unchanged.

            $token     = bin2hex(random_bytes(32)); // A reset link.
            $tokenHash = hash('sha256', $token); // As stored.
            $statement = mysqli_prepare($db, 'UPDATE `tblUsers` SET `passwordResetToken` = ?, `passwordResetExpiry` = DATE_ADD(NOW(), INTERVAL 1 DAY), `forcePasswordReset` = 1 WHERE `email` = ?'); // A forced reset.
            mysqli_stmt_bind_param($statement, 'ss', $tokenHash, $email); // Values.
            mysqli_stmt_execute($statement); // Write.
            mysqli_stmt_close($statement); // Release.

            $reset = resetPassword($token, G2ML_LEAK_IT_LISTED); // Reset.
            assert_same($refused['error'], $reset['error']); // Refused.
            assert_same($tokenHash, g2mlLeakIT_row($db, $email)['passwordResetToken']); // The link still works.
            assert_same($before['passwordHash'], g2mlLeakIT_row($db, $email)['passwordHash']); // Unchanged.
            assert_true(resetPassword($token, 'Other-Clear-Password-351!')['success']); // Second try.

            $count = count($asked); // So far.
            loginUser($email, G2ML_LEAK_IT_LISTED); // Sign in with a listed password.
            loginUser($email, 'Other-Clear-Password-351!'); // And the right one.
            assert_same($count, count($asked)); // Never asked.
        });
    });

    test('#351: the setup wizard refuses a leaked first administrator password unless the check is switched off', function () use ($db): void
    {
        require_once __DIR__ . '/../../web/_functions/setup/install_steps.php'; // The wizard's check.

        $read   = mysqli_fetch_assoc(mysqli_query($db, "SELECT `settingValue` FROM `tblSettings` WHERE `settingID` = 'security.password_leak_check' AND `settingScope` = 'System'")); // The value this run set.
        $before = (string) $read['settingValue']; // To put back.
        $usual  = $GLOBALS['g2ml_leaked_password_transport']; // From bootstrap.php.

        $GLOBALS['g2ml_leaked_password_transport'] = static function (string $url): string
        {
            return substr(strtoupper(sha1(G2ML_LEAK_IT_LISTED)), 5) . ':3'; // One listed password.
        };

        try
        {
            mysqli_query($db, "UPDATE `tblSettings` SET `settingValue` = '1' WHERE `settingID` = 'security.password_leak_check' AND `settingScope` = 'System'"); // On.
            assert_contains('leaked from other websites', g2ml_installLeakedPasswordError($db, G2ML_LEAK_IT_LISTED)); // Refused.
            assert_same('', g2ml_installLeakedPasswordError($db, G2ML_LEAK_IT_CLEAR)); // Another is fine.

            mysqli_query($db, "UPDATE `tblSettings` SET `settingValue` = '0' WHERE `settingID` = 'security.password_leak_check' AND `settingScope` = 'System'"); // Off.
            assert_same('', g2ml_installLeakedPasswordError($db, G2ML_LEAK_IT_LISTED)); // Not asked.
        }
        finally
        {
            $statement = mysqli_prepare($db, "UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingID` = 'security.password_leak_check' AND `settingScope` = 'System'"); // Put back.
            mysqli_stmt_bind_param($statement, 's', $before); // The value.
            mysqli_stmt_execute($statement); // Write.
            mysqli_stmt_close($statement); // Release.
            $GLOBALS['g2ml_leaked_password_transport'] = $usual; // Put back.
        }
    });

    test('#351: an unreachable service accepts the password, and the switch stops the request', function (): void
    {
        require_once __DIR__ . '/../../web/_functions/email.php'; // The e-mail a sign-up sends.

        foreach ([[false, true, 1], [true, false, 0]] as [$reachable, $on, $requests])
        {
            g2mlLeakIT_with($reachable, $on, function (array &$asked) use ($requests): void
            {
                $logFile  = (string) tempnam(sys_get_temp_dir(), 'g2mlleak'); // Keep log lines off the screen.
                $previous = ini_set('error_log', $logFile); // Catch them.

                try
                {
                    $email = 'leak351-' . bin2hex(random_bytes(6)) . '@example.test'; // A new address.
                    assert_true(registerUser($email, G2ML_LEAK_IT_LISTED, 'Leak', 'Tester', true, true)['success']); // Accepted.
                    assert_same($requests, count($asked)); // Asked, or not.
                }
                finally
                {
                    ini_set('error_log', (string) $previous); // Put back.
                    unlink($logFile); // Remove.
                }
            });
        }
    });
}

if (isset($db) && $db instanceof mysqli)
{
    g2ml_leakedPassword_register($db); // Register at include time.
}
