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
 * 🧪 Integration tests — API keys pause until a new password (#344, D-060)
 * ============================================================================
 *
 * Uses the helpers and the temporary web server in api_plan_access_test.php,
 * which this file loads first. The tests that set a new password are in
 * zz_api_key_resume_test.php.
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

// The helpers this file shares, which also load the functions under test.
require_once __DIR__ . '/api_plan_access_test.php';
// The breach response.
require_once dirname(__DIR__, 2) . '/web/_functions/breach_response.php';

/**
 * Make a global administrator (never limited by plan) with one key.
 *
 * @return array{userUID: int, key: string, apiKeyUID: int}
 */
function g2mlKeyPauseTest_owner(): array
{
    // A fresh account.
    $userUID = g2mlApiPlanTest_user('[default]', 'GlobalAdmin');
    // A key for it.
    $created = g2ml_apiGenerateKey($userUID, '[default]', 'Pause', ['urls:read'], null);

    // Stop if the key could not be made.
    assert_true($created['success']);

    // Hand back what the tests need.
    return ['userUID' => $userUID, 'key' => $created['plaintextKey'], 'apiKeyUID' => $created['apiKeyUID']];
}

/**
 * The stored key row, to show that pausing writes nothing.
 *
 * @param  int $apiKeyUID  The key.
 * @return array<string, mixed>
 */
function g2mlKeyPauseTest_row(int $apiKeyUID): array
{
    // Every column of the one row.
    return (array) dbSelectOne('SELECT * FROM `tblAPIKeys` WHERE `apiKeyUID` = ?', 'i', [$apiKeyUID]);
}

/**
 * Require a new password from one account.
 *
 * @param int $userUID  The account.
 */
function g2mlKeyPauseTest_force(int $userUID): void
{
    // Set the same flag the breach response sets.
    dbUpdate('UPDATE `tblUsers` SET `forcePasswordReset` = 1 WHERE `userUID` = ?', 'i', [$userUID]);
}

test('API key pause (#344): the breach response\'s password step pauses a key and writes nothing to it', function (): void
{
    // An account with a working key.
    $owner = g2mlKeyPauseTest_owner();

    // Everything below is undone, so other tests keep their accounts.
    dbBeginTransaction();

    try
    {
        // The key works before.
        assert_true(g2ml_apiVerifyKey($owner['key']) !== null);
        // Remember the stored key.
        $before = g2mlKeyPauseTest_row($owner['apiKeyUID']);

        // The real breach step.
        g2ml_invalidateAllPasswords();

        // Ask again, collecting the reason.
        $reason = null;
        $answer = g2ml_apiVerifyKey($owner['key'], $reason);

        // Refused, with the reason, and the row untouched.
        assert_same(null, $answer);
        // The reason is the pause.
        assert_same('password_reset', $reason);
        // Not one column changed.
        assert_same($before, g2mlKeyPauseTest_row($owner['apiKeyUID']));
    }
    finally
    {
        // Put every account back.
        dbRollback();
    }
});

test('API key pause (#344): the reason is given only for a key that would otherwise work', function (): void
{
    // An account that must set a new password.
    $owner = g2mlKeyPauseTest_owner();
    // Pause it.
    g2mlKeyPauseTest_force($owner['userUID']);

    // Right prefix, wrong secret: no reason.
    $reason = 'left over';
    // The wrong key is refused.
    assert_same(null, g2ml_apiVerifyKey(substr($owner['key'], 0, -4) . 'zzzz', $reason));
    // And learns nothing.
    assert_same(null, $reason);

    // A revoked key: no reason.
    assert_true(g2ml_apiRevokeKey($owner['apiKeyUID'], '[default]'));
    // The revoked key is refused.
    assert_same(null, g2ml_apiVerifyKey($owner['key'], $reason));
    // And learns nothing.
    assert_same(null, $reason);
});

test('API key pause (#344): the API answers 401 and says why', function (): void
{
    // A working key.
    $owner = g2mlKeyPauseTest_owner();
    // It is accepted.
    assert_same(200, g2mlApiPlanTest_call($owner['key'], 'ping')['status']);

    // Pause it.
    g2mlKeyPauseTest_force($owner['userUID']);
    $answer = g2mlApiPlanTest_call($owner['key'], 'ping');

    // Refused with the paused sentence.
    assert_same(401, $answer['status']);
    // The paused sentence is sent.
    assert_same(g2ml_apiKeyPausedMessage(), $answer['body']['error']['message']);

    // A wrong secret still gets the ordinary sentence.
    $wrong = g2mlApiPlanTest_call(substr($owner['key'], 0, -4) . 'zzzz', 'ping');
    // No reason for a wrong key.
    assert_same('Invalid or expired API key.', $wrong['body']['error']['message']);
});

test('API key pause (#344): the keys list marks a paused key', function (): void
{
    // A paused key.
    $owner = g2mlKeyPauseTest_owner();
    g2mlKeyPauseTest_force($owner['userUID']);

    // Collect the mark for that key.
    $pending = null;

    // Look through the organisation's keys.
    foreach (g2ml_apiListKeys('[default]') as $listed)
    {
        // Only the key made here.
        if ((int) $listed['apiKeyUID'] === $owner['apiKeyUID'])
        {
            // Keep its mark.
            $pending = (int) $listed['ownerPasswordPending'];
        }
    }

    // Marked as waiting for a password.
    assert_same(1, $pending);
});
