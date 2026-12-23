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
 * 🧪 Integration tests — no access until the address is confirmed (#350, D-063)
 * ============================================================================
 *
 * Sign-in, an existing session, API keys and the registration page, against a
 * real database. The page tests run the real pages on PHP's built-in server.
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

// The helpers that make an account with a key.
require_once __DIR__ . '/api_key_pause_test.php';
// The helpers that sign in through the real page.
require_once __DIR__ . '/visitor_limits_test.php';
// The helpers that send a real form.
require_once __DIR__ . '/unfinished_controls_test.php';
// The sign-in functions called directly below.
require_once dirname(__DIR__, 2) . '/web/_functions/session.php';
require_once dirname(__DIR__, 2) . '/web/_functions/auth.php';

// The password every account here is given.
const G2ML_CONFIRM_TEST_PASSWORD = 'Right-password-350!';

/**
 * Make an account that has not confirmed its address.
 *
 * @param  mysqli $db  The test database.
 * @return array{userUID: int, email: string}
 */
function g2mlConfirmTest_user(mysqli $db): array
{
    // A name nothing else uses.
    $marker = 'conf350' . bin2hex(random_bytes(6));
    // Its address.
    $email = $marker . '@confirm350.test';

    // The same columns registration fills, with the address not confirmed.
    g2mlLimitsTest_query(
        $db,
        "INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `firstName`, `lastName`, `role`, `isActive`, `emailVerified`, `termsAcceptedAt`) "
        . "VALUES ('[default]', ?, ?, ?, 'Confirm', 'Tester', 'User', 1, 0, NOW())",
        [$marker, $email, g2ml_hashPassword(G2ML_CONFIRM_TEST_PASSWORD)]
    );

    // Hand back what the tests need.
    return ['userUID' => (int) $db->insert_id, 'email' => $email];
}

/**
 * Remove the accounts and counted attempts made here.
 *
 * @param mysqli $db  The test database.
 */
function g2mlConfirmTest_cleanUp(mysqli $db): void
{
    // The accounts (their sessions go with them).
    g2mlLimitsTest_query($db, "DELETE FROM `tblUsers` WHERE `email` LIKE '%@confirm350.test'");
    // The counted form attempts.
    g2mlLimitsTest_query($db, 'DELETE FROM `tblFormAttempts`');
}

test('confirmed address (#350): a right password is refused with the offer, a wrong one learns nothing, and no session is made', function () use ($db): void
{
    // An unconfirmed account.
    $user = g2mlConfirmTest_user($db);

    try
    {
        // A wrong password, asking not to be tracked.
        $wrong = g2mlLimitsTest_signIn(['DNT: 1'], $user['email'], 'wrong-password');
        // The usual answer only.
        assert_contains('Invalid email or password.', $wrong['body']);
        assert_false(str_contains($wrong['body'], 'is not confirmed'));
        assert_false(str_contains($wrong['body'], 'href="/resend-verification"'));

        // The right password.
        $right = g2mlLimitsTest_signIn(['DNT: 1'], $user['email'], G2ML_CONFIRM_TEST_PASSWORD);
        // Not signed in, told why, and offered a new link.
        assert_same(200, $right['status']);
        assert_contains('your email address is not confirmed', $right['body']);
        assert_contains('href="/resend-verification"', $right['body']);

        // No session row.
        assert_same(0, count(g2mlLimitsTest_query($db, 'SELECT `sessionUID` FROM `tblUserSessions` WHERE `userUID` = ?', [$user['userUID']])));
        // Earlier wrong guesses are forgotten.
        assert_same(0, (int) g2mlLimitsTest_query($db, 'SELECT `failedLoginAttempts` FROM `tblUsers` WHERE `userUID` = ?', [$user['userUID']])[0]['failedLoginAttempts']);
        // The refusal is recorded although the visitor asks not to be tracked.
        assert_same(1, count(g2mlLimitsTest_query($db, "SELECT `logUID` FROM `tblActivityLog` WHERE `userUID` = ? AND `logAction` = 'login' AND `logStatus` = 'email_unconfirmed'", [$user['userUID']])));
    }
    finally
    {
        g2mlConfirmTest_cleanUp($db);
    }
});

test('confirmed address (#350): a pending forced reset does not hand an unconfirmed account the new-password form', function () use ($db): void
{
    // An unconfirmed account that must also set a new password.
    $user = g2mlConfirmTest_user($db);
    g2mlLimitsTest_query($db, 'UPDATE `tblUsers` SET `forcePasswordReset` = 1 WHERE `userUID` = ?', [$user['userUID']]);

    try
    {
        // Sign in with the right password.
        $result = loginUser($user['email'], G2ML_CONFIRM_TEST_PASSWORD);
        // Refused for the address, not sent to the reset.
        assert_false($result['success']);
        assert_true(!empty($result['emailUnconfirmed']));
        assert_true(empty($result['forcePasswordReset']));
        // No reset token was made.
        assert_same(null, g2mlLimitsTest_query($db, 'SELECT `passwordResetToken` FROM `tblUsers` WHERE `userUID` = ?', [$user['userUID']])[0]['passwordResetToken']);
    }
    finally
    {
        g2mlConfirmTest_cleanUp($db);
    }
});

test('confirmed address (#350): the confirmation link opens the way to signing in', function () use ($db): void
{
    // An unconfirmed account.
    $user = g2mlConfirmTest_user($db);

    try
    {
        // A fresh link, as the resend page makes it.
        $token = generateEmailVerificationToken($user['userUID']);
        // Click it.
        assert_true(verifyEmail((string) $token)['success']);
        // The real page now signs the person in.
        $signedIn = g2mlLimitsTest_signIn([], $user['email'], G2ML_CONFIRM_TEST_PASSWORD);
        assert_same(302, $signedIn['status']);
    }
    finally
    {
        g2mlConfirmTest_cleanUp($db);
    }
});

test('confirmed address (#350): a session of an unconfirmed account is ended', function () use ($db): void
{
    // An account signed in before confirming was required.
    $user = g2mlConfirmTest_user($db);
    // Keep the test run's own session values.
    $saved = $_SESSION;

    try
    {
        // Its session.
        $_SESSION = [];
        $token    = createUserSession($user['userUID']);
        // Refused while unconfirmed, and forgotten.
        assert_false(validateUserSession());
        assert_true(!isset($_SESSION['session_token']));

        // Only the flag stops it: the real confirming routes also end it (below).
        g2mlLimitsTest_query($db, 'UPDATE `tblUsers` SET `emailVerified` = 1 WHERE `userUID` = ?', [$user['userUID']]);
        $_SESSION['session_token'] = $token;
        assert_true(validateUserSession());
        assert_same($user['userUID'], $_SESSION['user_uid']);
    }
    finally
    {
        $_SESSION = $saved;
        g2mlConfirmTest_cleanUp($db);
    }
});

test('confirmed address (#350): an API key is paused, unchanged, until the owner confirms', function (): void
{
    // A confirmed account with a working key.
    $owner = g2mlKeyPauseTest_owner();
    // Remember the stored key.
    $before = g2mlKeyPauseTest_row($owner['apiKeyUID']);

    // Not confirmed any more.
    dbUpdate('UPDATE `tblUsers` SET `emailVerified` = 0 WHERE `userUID` = ?', 'i', [$owner['userUID']]);
    $reason = null;
    // Refused with the reason, and nothing written to the key.
    assert_same(null, g2ml_apiVerifyKey($owner['key'], $reason));
    assert_same('email_unconfirmed', $reason);
    assert_same($before, g2mlKeyPauseTest_row($owner['apiKeyUID']));

    // The API Keys page is told.
    $listed = array_column(g2ml_apiListKeys('[default]'), 'ownerEmailPending', 'apiKeyUID');
    assert_same(1, (int) $listed[$owner['apiKeyUID']]);

    // A wrong secret learns nothing.
    assert_same(null, g2ml_apiVerifyKey(substr($owner['key'], 0, -4) . 'zzzz', $reason));
    assert_same(null, $reason);

    // Confirmed: the same key works.
    dbUpdate('UPDATE `tblUsers` SET `emailVerified` = 1 WHERE `userUID` = ?', 'i', [$owner['userUID']]);
    assert_true(g2ml_apiVerifyKey($owner['key']) !== null);
});

test('confirmed address (#350): registration says so when the confirmation e-mail is not sent', function () use ($db): void
{
    // Start with no counted attempts.
    g2mlCaptchaTest_forgetAttempts($db);
    // A new address.
    $email = 'new' . bin2hex(random_bytes(6)) . '@confirm350.test';

    try
    {
        // The test image has no mail program, so the send fails.
        $page = g2mlUnfinishedTest_submit('main', '/index.php?route=register', 'register-form', [
            'first_name'       => 'New',
            'last_name'        => 'Person',
            'email'            => $email,
            'password'         => G2ML_CONFIRM_TEST_PASSWORD,
            'confirm_password' => G2ML_CONFIRM_TEST_PASSWORD,
            'accept_terms'     => '1',
            'confirm_age'      => '1',
        ]);

        // The account exists, and the page gives the way forward.
        assert_same(1, count(g2mlLimitsTest_query($db, 'SELECT `userUID` FROM `tblUsers` WHERE `email` = ?', [$email])));
        assert_contains('we could not send the confirmation email', $page['body']);
        assert_contains('href="/resend-verification"', $page['body']);
    }
    finally
    {
        g2mlConfirmTest_cleanUp($db);
    }
});
