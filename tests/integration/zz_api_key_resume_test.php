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
 * 🧪 Integration tests — a new password resumes paused API keys (#344, D-060)
 * ============================================================================
 *
 * These need the e-mail functions. Loading them changes what later tests do
 * (they would try to send real mail), so this file is named to run last and
 * loads them only inside its tests. The e-mail test seam answers instead of
 * sending anything.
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

// The helpers that make an account with a key.
require_once __DIR__ . '/api_key_pause_test.php';

/**
 * Load the e-mail functions and make them send nothing.
 */
function g2mlKeyResumeTest_quietEmail(): void
{
    // The password e-mails.
    require_once dirname(__DIR__, 2) . '/web/_functions/email.php';

    // Answer "sent" without sending.
    $GLOBALS['g2ml_email_send_override'] = function (): bool
    {
        // Pretend it went.
        return true;
    };
}

test('API key pause (#344): completing a password reset resumes the key', function (): void
{
    // A paused account.
    $owner = g2mlKeyPauseTest_owner();
    // Require a new password.
    g2mlKeyPauseTest_force($owner['userUID']);
    // A reset link's secret.
    $token = bin2hex(random_bytes(32));
    // Store it as the site does.
    dbUpdate(
        'UPDATE `tblUsers` SET `passwordResetToken` = ?, `passwordResetExpiry` = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE `userUID` = ?',
        'si',
        [hash('sha256', $token), $owner['userUID']]
    );
    // Paused before the reset.
    assert_same(null, g2ml_apiVerifyKey($owner['key']));
    // Send no real e-mail.
    g2mlKeyResumeTest_quietEmail();

    try
    {
        // Set the new password.
        assert_true(resetPassword($token, 'Pause-Test-Pass-344!')['success']);
    }
    finally
    {
        // Remove the e-mail seam.
        unset($GLOBALS['g2ml_email_send_override']);
    }

    // The same key works again.
    assert_true(g2ml_apiVerifyKey($owner['key']) !== null);
});

test('API key pause (#344): changing the password also ends the pause', function (): void
{
    // An account with a key.
    $owner = g2mlKeyPauseTest_owner();
    // Paused, but with a current password that still checks.
    dbUpdate(
        'UPDATE `tblUsers` SET `passwordHash` = ?, `forcePasswordReset` = 1 WHERE `userUID` = ?',
        'si',
        [g2ml_hashPassword('Old-Pass-344-word!'), $owner['userUID']]
    );
    // Send no real e-mail.
    g2mlKeyResumeTest_quietEmail();

    try
    {
        // Change it.
        assert_true(changePassword($owner['userUID'], 'Old-Pass-344-word!', 'New-Pass-344-word!', g2ml_test_count_root())['success']);
    }
    finally
    {
        // Remove the e-mail seam.
        unset($GLOBALS['g2ml_email_send_override']);
    }

    // The pending forced reset is cleared.
    $after = dbSelectOne('SELECT `forcePasswordReset` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$owner['userUID']]);
    // Zero means no new password is required.
    assert_same(0, (int) $after['forcePasswordReset']);
    // The key works again.
    assert_true(g2ml_apiVerifyKey($owner['key']) !== null);
});
