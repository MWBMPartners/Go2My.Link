<?php
/**
 * Passwords, e-mailed links and paused API keys (#351), against the test
 * database. Named to run late because it loads the e-mail functions (see
 * zz_api_key_resume_test.php).
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #351
 */

// Check types strictly.
declare(strict_types=1);

// Do nothing without a test database.
if (!isset($db) || !($db instanceof mysqli))
{
    return; // Hand it back.
}

// The blocking trigger and account helpers.
require_once __DIR__ . '/zz_breach_failure_test.php';
// The organisation and erasure helpers.
require_once __DIR__ . '/erasure_complete_test.php';

/**
 * Give an account one signed-in session.
 *
 * @param  int $userUID  The account.
 * @return string        The session's secret.
 */
function g2mlGaps351_session(int $userUID): string
{
    // A new secret.
    $token = bin2hex(random_bytes(32));
    // Store it as the site does.
    dbInsert(
        'INSERT INTO `tblUserSessions` (`userUID`, `sessionToken`, `expiresAt`, `isActive`) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY), 1)',
        'is',
        [$userUID, hash('sha256', $token)]
    );

    // Hand it back.
    return $token;
}

test('#351: a password is left unchanged, and said so, when other sessions cannot be ended', function () use ($db): void
{
    // Both ways of setting a password.
    foreach (['change_password', 'password_reset'] as $action)
    {
        // An account with a link and a session on another device.
        $account = g2mlBreachFailTest_account();
        g2mlGaps351_session($account['userUID']); // Another signed-in device.
        // What is stored now.
        $sql    = 'SELECT `passwordHash`, `passwordResetToken` FROM `tblUsers` WHERE `userUID` = ?';
        $before = dbSelectOne($sql, 'i', [$account['userUID']]); // Keep it.

        // Refuse ending this account's sessions.
        g2mlBreachFailTest_blocked($db, 'tblUserSessions', 'OLD.`userUID` = ' . $account['userUID'], function () use ($account, $action, $sql, $before): void
        {
            // What the person is told.
            $result = [];

            // Count e-mails while trying.
            $sent = g2mlBreachFailTest_emails(function () use ($account, $action, &$result): void
            {
                // Pick the way.
                if ($action === 'change_password')
                {
                    $result = changePassword($account['userUID'], 'Old-Pass-344-word!', 'New-Pass-351-word!', g2ml_test_count_root()); // Keep it.
                }
                else
                {
                    $result = resetPassword($account['token'], 'New-Pass-351-word!'); // Keep it.
                }
            });

            // Reported as a failure, with the true reason.
            assert_false($result['success'], $action);
            assert_contains('could not sign out your other sessions', $result['error']); // The page or message has this.
            // Nothing half done: same password, same link.
            assert_same($before, dbSelectOne($sql, 'i', [$account['userUID']]), $action);
            // No "password changed" e-mail.
            assert_same(0, $sent, $action);
            // Recorded.
            $logged = dbSelectOne(
                "SELECT COUNT(*) AS `n` FROM `tblActivityLog` WHERE `logAction` = ? AND `logStatus` = 'sessions_not_ended' AND `userUID` = ?",
                'si',
                [$action, $account['userUID']]
            );
            assert_same(1, (int) $logged['n'], $action); // These must match.
            // "Sign out other devices" can tell failure from none.
            assert_same(false, revokeAllOtherSessions($account['userUID'], 'another'), $action);
        });
    }
});

test('#351: changing the password keeps this session and ends the others', function (): void
{
    // Keep the test run's own session values.
    $saved = $_SESSION;
    // An account signed in twice.
    $account = g2mlBreachFailTest_account();
    $mine    = g2mlGaps351_session($account['userUID']); // Keep it.
    g2mlGaps351_session($account['userUID']); // Another signed-in device.

    try
    {
        // This browser holds the first.
        $_SESSION = ['session_token' => $mine];
        // Change the password.
        g2mlBreachFailTest_emails(function () use ($account): void
        {
            assert_true(changePassword($account['userUID'], 'Old-Pass-344-word!', 'New-Pass-351-word!', g2ml_test_count_root())['success']); // This must be true.
        });
        // Only this one stays on, with a new token since #368, so a copy of
        // this browser's sign-in cookie stops working too.
        $on = dbSelect('SELECT `sessionToken` FROM `tblUserSessions` WHERE `userUID` = ? AND `isActive` = 1', 'i', [$account['userUID']]);
        assert_same([['sessionToken' => hash('sha256', (string) $_SESSION['session_token'])]], $on); // This browser's sign-in, and no other.
        assert_not_same($mine, $_SESSION['session_token']); // A new token.
    }
    finally
    {
        $_SESSION = $saved; // Set the session.
    }
});

test('#351: cancelled organisation links are sent again before erasure, and lapse after it', function () use ($db): void
{
    // Test data to remove afterwards.
    $world = g2ml_erase247_world();

    try
    {
        // A sole member whose question has been e-mailed, not yet erased.
        $solo    = g2ml_erase247_solo($db, $world);
        $request = g2ml_requestDataDeletion($solo['person'], null, 'off'); // The erasure request.
        assert_true($request['success']); // It must hold.
        $requestUID = (int) $request['requestUID']; // The erasure request.
        g2ml_erase247_mailer(true); // Collect e-mails instead of sending.
        assert_same('asked', g2ml_orgChoiceAskIfNeeded($db, $solo['person'], $requestUID)); // These must match.
        $first = g2ml_erase247_mailed_token(); // The e-mailed secret.

        // Cancel, as the breach response does.
        $cancelled = g2ml_orgChoiceCancelLinks();
        assert_true($cancelled !== false && $cancelled['resend'] >= 1); // It must hold.
        assert_same(null, g2ml_orgChoiceFind($first), 'The old link is dead'); // These must match.

        // The erasure still completes, and sends a new link.
        g2ml_erase247_mailer(true);
        assert_true(g2ml_processDataDeletion($requestUID, $solo['actor'])); // This must be true.
        assert_same(1, count($GLOBALS['g2ml_erase247_mail']), 'Sent again, once'); // These must match.
        $second = g2ml_erase247_mailed_token(); // The e-mailed secret.
        assert_true($second !== $first && g2ml_orgChoiceFind($second) !== null, 'The new link works'); // It must hold.

        // Cancel again, now that the account is erased.
        $cancelled = g2ml_orgChoiceCancelLinks();
        assert_true($cancelled !== false && $cancelled['lapsing'] >= 1); // It must hold.
        assert_same(null, g2ml_orgChoiceFind($second), 'The new link is dead too'); // These must match.
        $row = g2ml_erase247_row($db, 'SELECT `status`, `orgChoiceDeadline` FROM `tblDataDeletionRequests` WHERE `requestUID` = ?', [$requestUID]); // Read it back.
        assert_same('completed', $row['status']); // These must match.
        assert_true($row['orgChoiceDeadline'] !== null, 'The deadline stays'); // It must hold.

        // At the deadline the details are removed.
        g2ml_erase247_run($db, 'UPDATE `tblDataDeletionRequests` SET `orgChoiceDeadline` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE `requestUID` = ?', [$requestUID]);
        g2ml_orgChoiceApplyExpired(50, microtime(true) + 30); // The timed job's step.
        assert_same('remove', g2ml_erase247_row($db, 'SELECT `orgChoice` FROM `tblDataDeletionRequests` WHERE `requestUID` = ?', [$requestUID])['orgChoice']); // These must match.
    }
    finally
    {
        g2ml_erase247_cleanup($db, $world); // Remove the test data.
    }
});

test('#351: the breach response cancels the links, and reports it when it cannot', function () use ($db): void
{
    // Test data to remove afterwards.
    $world = g2ml_erase247_world();

    try
    {
        // A waiting link.
        $solo    = g2ml_erase247_solo($db, $world);
        $request = g2ml_requestDataDeletion($solo['person'], null, 'off'); // The erasure request.
        $requestUID = (int) $request['requestUID']; // The erasure request.
        g2ml_erase247_mailer(true); // Collect e-mails instead of sending.
        assert_same('asked', g2ml_orgChoiceAskIfNeeded($db, $solo['person'], $requestUID)); // These must match.

        // It works: counted (the run itself is undone afterwards).
        $out = g2mlBreachFailTest_run();
        assert_true($out['result']['stats']['org_links_resend'] >= 1); // It must hold.

        // It cannot: named as a failed step.
        g2mlBreachFailTest_blocked($db, 'tblDataDeletionRequests', 'OLD.`requestUID` = ' . $requestUID, function (): void
        {
            $out = g2mlBreachFailTest_run(); // Run the response.
            assert_false($out['result']['success']); // This must be false.
            assert_same(['org_links'], $out['result']['failed_steps']); // These must match.
        });
        assert_true(g2ml_orgChoiceFind(g2ml_erase247_mailed_token()) !== null, 'Still working, as reported'); // This must be true.
    }
    finally
    {
        g2ml_erase247_cleanup($db, $world); // Remove the test data.
    }
});

test('#351: a refused paused key is logged by its number and uses no allowance', function (): void
{
    // A paused key.
    $owner = g2mlKeyPauseTest_owner();
    g2mlKeyPauseTest_force($owner['userUID']); // Pause it.

    // The check names the key by number.
    $reason = null;
    $number = null; // Nothing yet.
    assert_same(null, g2ml_apiVerifyKey($owner['key'], $reason, $number)); // These must match.
    assert_same($owner['apiKeyUID'], $number); // These must match.
    // A wrong secret names nothing.
    assert_same(null, g2ml_apiVerifyKey(substr($owner['key'], 0, -4) . 'zzzz', $reason, $number));
    assert_same(null, $number); // These must match.

    // A real call writes the number to the request log.
    assert_same(401, g2mlApiPlanTest_call($owner['key'], 'ping')['status']);
    $row = dbSelectOne('SELECT `responseCode`, `endpoint`, `requestBody` FROM `tblAPIRequestLog` WHERE `apiKeyUID` = ?', 'i', [$owner['apiKeyUID']]); // Read it back.
    assert_same(401, (int) $row['responseCode']); // These must match.
    // Never the key.
    assert_false(str_contains((string) json_encode($row), $owner['key']));

    // That refusal does not count against the key.
    $keyRow = dbSelectOne('SELECT `apiKeyUID`, `rateLimitOverride`, `orgHandle` FROM `tblAPIKeys` WHERE `apiKeyUID` = ?', 'i', [$owner['apiKeyUID']]);
    $keyRow['rateLimitOverride'] = 1; // An allowance of one.
    assert_true(g2ml_apiCheckRateLimit($keyRow)['allowed']); // This must be true.
});

test('#351: a breach response during an erasure never leaves its question without a deadline', function () use ($db): void
{
    // Test data to remove afterwards.
    $world = g2ml_erase247_world();

    try
    {
        // A sole member asking to be erased.
        $solo       = g2ml_erase247_solo($db, $world);
        $requestUID = (int) g2ml_requestDataDeletion($solo['person'], null, 'off')['requestUID']; // The erasure request.
        $sql        = 'SELECT `status`, `orgChoice`, `orgChoiceTokenHash`, `orgChoiceDeadline`, `orgChoiceSendFailedAt` FROM `tblDataDeletionRequests` WHERE `requestUID` = ?'; // Its state.
        // The breach response runs after the link is stored and before the erasure is saved.
        $GLOBALS['g2ml_orgChoiceMailer'] = function (): bool
        {
            assert_true(g2ml_orgChoiceCancelLinks() !== false); // It must work.

            return true; // The e-mail went.
        };
        assert_true(g2ml_processDataDeletion($requestUID, $solo['actor'])); // The erasure completes.
        $row = g2ml_erase247_row($db, $sql, [$requestUID]); // Read it back.
        assert_same(null, $row['orgChoiceTokenHash']); // The link is dead.
        assert_true($row['orgChoiceDeadline'] !== null, 'A deadline remains'); // So it cannot be stuck.
        // A second try of an erased account sends nothing and does not wait.
        g2ml_erase247_mailer(true);
        assert_same('none', g2ml_orgChoiceAskIfNeeded($db, $solo['person'], $requestUID)); // Nothing to ask.
        assert_same(0, count($GLOBALS['g2ml_erase247_mail'])); // No e-mail.
        // At the deadline the details are removed.
        g2ml_erase247_run($db, 'UPDATE `tblDataDeletionRequests` SET `orgChoiceDeadline` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE `requestUID` = ?', [$requestUID]);
        g2ml_orgChoiceApplyExpired(50, microtime(true) + 30); // The timed job's step.
        assert_same('remove', g2ml_erase247_row($db, $sql, [$requestUID])['orgChoice']); // Settled.
    }
    finally
    {
        g2ml_erase247_cleanup($db, $world); // Remove the test data.
    }
});

test('#351: a cancelled link that cannot be sent again starts the retry period afresh', function () use ($db): void
{
    // Test data to remove afterwards.
    $world = g2ml_erase247_world();

    try
    {
        // A question already e-mailed, with an old failure from before it got through.
        $solo       = g2ml_erase247_solo($db, $world);
        $requestUID = (int) g2ml_requestDataDeletion($solo['person'], null, 'off')['requestUID']; // The erasure request.
        g2ml_erase247_mailer(true); // E-mail works.
        assert_same('asked', g2ml_orgChoiceAskIfNeeded($db, $solo['person'], $requestUID)); // Asked.
        g2ml_erase247_run($db, 'UPDATE `tblDataDeletionRequests` SET `orgChoiceSendFailedAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 100 DAY) WHERE `requestUID` = ?', [$requestUID]);
        assert_true(g2ml_orgChoiceCancelLinks() !== false); // Cancel.
        // The new e-mail fails: the erasure waits, although the old failure was long ago.
        g2ml_erase247_mailer(false);
        assert_false(g2ml_processDataDeletion($requestUID, $solo['actor'])); // Not erased yet.
        $row = g2ml_erase247_row($db, 'SELECT `status`, `orgChoiceDeadline`, (`orgChoiceSendFailedAt` > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)) AS `fresh` FROM `tblDataDeletionRequests` WHERE `requestUID` = ?', [$requestUID]); // Read it back.
        assert_same(['status' => 'pending', 'orgChoiceDeadline' => null, 'fresh' => 1], $row); // Waiting, counted from now.
        // Then it works.
        g2ml_erase247_mailer(true);
        assert_true(g2ml_processDataDeletion($requestUID, $solo['actor'])); // Erased.
        assert_same(1, count($GLOBALS['g2ml_erase247_mail'])); // Asked once.
    }
    finally
    {
        g2ml_erase247_cleanup($db, $world); // Remove the test data.
    }
});

test('#351: the statements shown for running by hand are the ones the code runs', function (): void
{
    // The repository.
    $root = dirname(__DIR__, 2);
    // The code, with its one value filled in and all spacing made single.
    $code = (string) file_get_contents($root . '/web/_functions/data_rights.php'); // Read it.
    $code = substr($code, (int) strpos($code, 'function g2ml_orgChoiceCancelLinks')); // From the function on.
    $code = (string) preg_replace('/\s+/', ' ', str_replace('NOT LIKE ?', "NOT LIKE '%" . G2ML_ERASED_EMAIL_DOMAIN . "'", $code)); // Tidy.
    // The page and the seed, with their quoting undone.
    $page = str_replace("\\'", "'", (string) file_get_contents($root . '/web/Go2My.Link/_admin/public_html/pages/security/breach-response.php'));
    $seed = str_replace("''", "'", (string) file_get_contents($root . '/web/_sql/seeds/112_session_signout_org_link_words.sql'));

    // Both places.
    foreach ([$page, $seed] as $text)
    {
        // The two statements.
        assert_same(1, preg_match('/First: (UPDATE .+?) ; Second: (UPDATE .+? IS NOT NULL)/', $text, $found));
        assert_contains($found[1], $code); // The first.
        assert_contains($found[2], $code); // The second.
    }
});

test('#351: a successful sign-in forgets a forced-reset token left in the browser', function (): void
{
    // Keep the test run's own session values.
    $saved = $_SESSION;
    // An account with a known password and a confirmed address.
    $account = g2mlBreachFailTest_account();
    dbUpdate('UPDATE `tblUsers` SET `emailVerified` = 1, `forcePasswordReset` = 0 WHERE `userUID` = ?', 'i', [$account['userUID']]); // Ready to sign in.
    $user = dbSelectOne('SELECT `email` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$account['userUID']]); // Its address.

    try
    {
        // Left over from an earlier attempt.
        $_SESSION = ['forced_reset_token' => 'old', 'unmailed_reset_hash' => 'old'];
        // The test run has no real session to renew, so that warning is kept quiet.
        set_error_handler(function (): bool
        {
            return true; // Handled.
        }, E_WARNING);

        try
        {
            g2mlBreachFailTest_emails(function () use ($user): void
            {
                assert_true(loginUser($user['email'], 'Old-Pass-344-word!')['success']); // Signed in.
            });
        }
        finally
        {
            restore_error_handler(); // Normal warnings again.
        }

        assert_false(isset($_SESSION['forced_reset_token'])); // Forgotten.
        assert_false(isset($_SESSION['unmailed_reset_hash'])); // Forgotten.
    }
    finally
    {
        $_SESSION = $saved; // Set the session.
    }
});
