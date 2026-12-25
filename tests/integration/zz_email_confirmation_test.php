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
 * 🧪 Integration tests — becoming confirmed, and new links (#350, D-066)
 * ============================================================================
 *
 * Confirming by link or by password reset, older sessions, the wait between two
 * links and the work done after the answer. The "zz" name makes this run late,
 * because it loads the e-mail functions, which earlier tests run without.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #350
 * ============================================================================
 */

// Check types strictly.
declare(strict_types=1);

// Do nothing without a test database.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

// The helpers that make an unconfirmed account.
require_once __DIR__ . '/email_confirmation_test.php';

/**
 * Load the e-mail functions and decide what the mail system answers.
 *
 * @param bool $accepts Whether it accepts messages.
 */
function g2mlConfirmTest_mail(bool $accepts): void
{
    // The e-mail functions.
    require_once dirname(__DIR__, 2) . '/web/_functions/email.php';

    // Answer without sending anything.
    $GLOBALS['g2ml_email_send_override'] = function () use ($accepts): bool
    {
        // The chosen answer.
        return $accepts;
    };
}

/**
 * Give an account a password reset link, as the e-mail carries it.
 *
 * @param  mysqli $db      The test database.
 * @param  int    $userUID The account.
 * @return string          The link's secret part.
 */
function g2mlConfirmTest_resetLink(mysqli $db, int $userUID): string
{
    // A new secret.
    $token = bin2hex(random_bytes(32));
    // Stored as its hash, good for an hour.
    g2mlLimitsTest_query($db, 'UPDATE `tblUsers` SET `passwordResetToken` = ?, `passwordResetExpiry` = ? WHERE `userUID` = ?', [hash('sha256', $token), date('Y-m-d H:i:s', time() + 3600), $userUID]);

    // Hand it back.
    return $token;
}

/**
 * Whether an account's address is confirmed, and how many sessions are on.
 *
 * @param  mysqli $db      The test database.
 * @param  int    $userUID The account.
 * @return array{verified: int, sessions: int}
 */
function g2mlConfirmTest_state(mysqli $db, int $userUID): array
{
    // The account's flag.
    $user = g2mlLimitsTest_query($db, 'SELECT `emailVerified` FROM `tblUsers` WHERE `userUID` = ?', [$userUID]);
    // Its sessions still on.
    $sessions = g2mlLimitsTest_query($db, 'SELECT `sessionUID` FROM `tblUserSessions` WHERE `userUID` = ? AND `isActive` = 1', [$userUID]);

    // Both numbers.
    return ['verified' => (int) $user[0]['emailVerified'], 'sessions' => count($sessions)];
}

test('confirmed address (#350): both confirming links end older sessions for good', function () use ($db): void
{
    // Keep the test run's own session values.
    $saved = $_SESSION;

    try
    {
        // Send nothing real.
        g2mlConfirmTest_mail(true);

        // Each way an address becomes confirmed.
        foreach (['confirmation link', 'password reset link'] as $route)
        {
            // Someone signed in before the address was confirmed.
            $user     = g2mlConfirmTest_user($db);
            $_SESSION = [];
            $old      = createUserSession($user['userUID']);

            // Confirm it.
            switch ($route)
            {
                case 'confirmation link':
                    assert_true(verifyEmail((string) generateEmailVerificationToken($user['userUID']))['success']);
                    break;
                default:
                    assert_true(resetPassword(g2mlConfirmTest_resetLink($db, $user['userUID']), 'New-password-350!')['success']);
                    break;
            }

            // Confirmed, with nothing left signed in.
            assert_same(['verified' => 1, 'sessions' => 0], g2mlConfirmTest_state($db, $user['userUID']), $route);
            // The old browser stays signed out.
            $_SESSION = ['session_token' => $old];
            assert_false(validateUserSession(), $route);
        }
    }
    finally
    {
        $_SESSION = $saved;
        unset($GLOBALS['g2ml_email_send_override']);
        g2mlConfirmTest_cleanUp($db);
    }
});

test('confirmed address (#350, D-066): a link made on screen, or a profile password change, confirms nothing', function () use ($db): void
{
    // Keep the test run's own session values.
    $saved = $_SESSION;

    try
    {
        // Send nothing real.
        g2mlConfirmTest_mail(true);

        // A link this browser was handed without any e-mail.
        $user     = g2mlConfirmTest_user($db);
        $token    = g2mlConfirmTest_resetLink($db, $user['userUID']);
        $_SESSION = ['unmailed_reset_hash' => hash('sha256', $token)];
        assert_true(resetPassword($token, 'New-password-350!')['success']);
        assert_same(0, g2mlConfirmTest_state($db, $user['userUID'])['verified']);

        // A later e-mailed link, in the same browser, does confirm.
        assert_true(resetPassword(g2mlConfirmTest_resetLink($db, $user['userUID']), 'Newer-password-350!')['success']);
        assert_same(1, g2mlConfirmTest_state($db, $user['userUID'])['verified']);

        // Changing the password while signed in does not confirm.
        $other = g2mlConfirmTest_user($db);
        assert_true(changePassword($other['userUID'], G2ML_CONFIRM_TEST_PASSWORD, 'New-password-350!', g2ml_test_count_root())['success']);
        assert_same(0, g2mlConfirmTest_state($db, $other['userUID'])['verified']);
    }
    finally
    {
        $_SESSION = $saved;
        unset($GLOBALS['g2ml_email_send_override']);
        g2mlConfirmTest_cleanUp($db);
    }
});

test('confirmed address (#350): one account gets one new link per waiting time', function () use ($db): void
{
    // An account with a link just made.
    $user = g2mlConfirmTest_user($db);

    try
    {
        // Its link.
        assert_true(is_string(generateEmailVerificationToken($user['userUID'])));
        $sql    = 'SELECT `emailVerifyToken`, `emailVerifyExpiry` FROM `tblUsers` WHERE `userUID` = ?';
        $before = g2mlLimitsTest_query($db, $sql, [$user['userUID']]);

        // Asked again at once, from anywhere: the link is kept.
        assert_same('recently_sent', g2ml_resendVerification($user['email']));
        assert_same($before, g2mlLimitsTest_query($db, $sql, [$user['userUID']]));

        // Sixteen minutes later a new one is made and sent.
        $old = date('Y-m-d H:i:s', time() + 86400 - 960);
        g2mlConfirmTest_mail(true);
        g2mlLimitsTest_query($db, 'UPDATE `tblUsers` SET `emailVerifyExpiry` = ? WHERE `userUID` = ?', [$old, $user['userUID']]);
        assert_same('sent', g2ml_resendVerification($user['email']));
        assert_false($before[0]['emailVerifyToken'] === g2mlLimitsTest_query($db, $sql, [$user['userUID']])[0]['emailVerifyToken']);
        assert_same('recently_sent', g2ml_resendVerification($user['email']));

        // A message that never left does not start a wait.
        g2mlConfirmTest_mail(false);
        g2mlLimitsTest_query($db, 'UPDATE `tblUsers` SET `emailVerifyExpiry` = ? WHERE `userUID` = ?', [$old, $user['userUID']]);
        assert_same('failed', g2ml_resendVerification($user['email']));
        assert_same('failed', g2ml_resendVerification($user['email']));
    }
    finally
    {
        unset($GLOBALS['g2ml_email_send_override']);
        g2mlConfirmTest_cleanUp($db);
    }
});

/**
 * A stand-in for the server function that sends the answer early.
 */
function g2mlConfirmTest_finish(): void
{
    // Note that the answer has gone.
    $GLOBALS['_g2ml_confirm_test_order'][] = 'answer';
}

test('confirmed address (#350): work is done after the answer where the server can, and at once where it cannot', function (): void
{
    // Start an empty record.
    $GLOBALS['_g2ml_confirm_test_order'] = [];
    // The work, which notes when it ran.
    $work = function (): void
    {
        $GLOBALS['_g2ml_confirm_test_order'][] = 'work';
    };

    // No such server function: done at once.
    g2ml_afterResponse($work, '');
    assert_same(['work'], $GLOBALS['_g2ml_confirm_test_order']);

    // With one: nothing yet, then the answer, then the work, once only.
    $GLOBALS['_g2ml_confirm_test_order'] = [];
    $savedSession = $_SESSION;
    g2ml_afterResponse($work, 'g2mlConfirmTest_finish');
    assert_same([], $GLOBALS['_g2ml_confirm_test_order']);
    g2ml_runAfterResponse();
    g2ml_runAfterResponse();
    $_SESSION = $savedSession;
    assert_same(['answer', 'work'], $GLOBALS['_g2ml_confirm_test_order']);

    // The main site's router runs the kept work.
    assert_contains('g2ml_runAfterResponse();', (string) file_get_contents(dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/index.php'));
});
