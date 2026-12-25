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
 * 🧪 Integration tests — security events are recorded, and capped (#348)
 * ============================================================================
 *
 * Sends real requests to the main site's test server and reads the activity
 * log. Uses the helpers of visitor_limits_test.php. The test visitor is always
 * 127.0.0.1.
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

require_once __DIR__ . '/../../web/_functions/activity_logger.php'; // For the direct age-check test.
require_once __DIR__ . '/../../web/_functions/auth.php'; // For loginUser() and changePassword().

/**
 * Forget this visitor's counts and every record these tests look at.
 *
 * @param  mysqli $db
 * @return void
 */
function g2mlSecurityTest_clear(mysqli $db): void
{
    g2mlLimitsTest_clear($db); // Counts, and sign-in and link records.
    g2mlLimitsTest_query($db, "DELETE FROM `tblActivityLog` WHERE `ipAddress` IN ('127.0.0.1', '198.51.100.48')"); // The rest.
}

/**
 * The records of one kind written for the test visitor.
 *
 * @param  mysqli $db
 * @param  string $action
 * @param  string $status
 * @return array<int, array<string, mixed>>  Oldest first.
 */
function g2mlSecurityTest_rows(mysqli $db, string $action, string $status): array
{
    return g2mlLimitsTest_query( // Read them.
        $db,
        "SELECT `userUID`, `requestReferer`, `requestUserAgent`, `requestPath`, CAST(`logData` AS CHAR) AS `data` FROM `tblActivityLog` WHERE `ipAddress` = '127.0.0.1' AND `logAction` = ? AND `logStatus` = ? ORDER BY `logUID`",
        [$action, $status]
    );
}

/**
 * Send the contact form with a security token that is wrong.
 *
 * @param  array<int, string> $headers
 * @return array{status: int, headers: array<int, string>, body: string}
 */
function g2mlSecurityTest_badToken(array $headers): array
{
    return g2mlLimitsTest_request('/index.php?route=contact', '', $headers, ['_csrf_token' => 'not-the-token']); // Post it.
}

// Each way a record used to be lost. 'dnt' is the value of compliance.always_assume_dnt.
$g2mlSecurityTestVisitors = [
    'a visitor who is logged'          => ['headers' => [], 'logging' => '1', 'dnt' => '0', 'minimal' => false],
    'Do Not Track'                     => ['headers' => ['DNT: 1'], 'logging' => '1', 'dnt' => '0', 'minimal' => true],
    'activity logging switched off'    => ['headers' => [], 'logging' => '0', 'dnt' => '0', 'minimal' => true],
    'everybody treated as not tracked' => ['headers' => [], 'logging' => '1', 'dnt' => '1', 'minimal' => true],
];

foreach ($g2mlSecurityTestVisitors as $g2mlSecurityTestName => $g2mlSecurityTestVisitor)
{
    test('security records (#348): unknown address, bad token and reached limit are recorded with ' . $g2mlSecurityTestName, function () use ($db, $g2mlSecurityTestVisitor): void
    {
        g2mlSecurityTest_clear($db); // Start clean.
        $restore = [ // Settings for this visitor.
            g2mlLimitsTest_setting($db, 'analytics.log_activity', $g2mlSecurityTestVisitor['logging'], 'boolean'),
            g2mlLimitsTest_setting($db, 'compliance.always_assume_dnt', $g2mlSecurityTestVisitor['dnt'], 'boolean'),
            g2mlLimitsTest_setting($db, 'ratelimit.anonymous_per_hour', '1', 'integer'),
        ];
        $headers = array_merge($g2mlSecurityTestVisitor['headers'], ['Referer: https://example.com/from348', 'User-Agent: Agent348']); // Details to keep or drop.

        try
        {
            g2mlLimitsTest_signIn($headers, 'nobody348@example.test', 'wrong-password'); // No such account.
            g2mlSecurityTest_badToken($headers); // Refused token.
            assert_same(201, g2mlLimitsTest_shorten($headers), 'First link'); // Uses the one place.
            assert_same(429, g2mlLimitsTest_shorten($headers), 'Second link refused'); // Reaches the limit.

            $signIn = g2mlSecurityTest_rows($db, 'login', 'unknown_email'); // The sign-in.
            $token  = g2mlSecurityTest_rows($db, 'csrf_failure', 'error'); // The token.
            $limit  = g2mlSecurityTest_rows($db, 'rate_limited', 'failed'); // The limit.

            // Each of the three records was written once.
            assert_same(1, count($signIn), 'Unknown address recorded once');
            assert_same(1, count($token), 'Refused token recorded once');
            assert_same(1, count($limit), 'Reached limit recorded once');
            assert_contains('contact_form', $token[0]['data']);
            assert_contains('anonymous_link', $limit[0]['data']);
            assert_same(null, $signIn[0]['userUID'], 'No account number');
            assert_false(str_contains((string) $signIn[0]['data'], 'nobody348@'), 'Never the whole address');

            // For a visitor whose details must not be kept, the records must hold no address, referring page or browser details.
            if ($g2mlSecurityTestVisitor['minimal'])
            {
                assert_false(str_contains((string) $signIn[0]['data'], 'email'), 'No address at all');

                foreach ([$signIn[0], $token[0], $limit[0]] as $row) // Each record.
                {
                    assert_same(null, $row['requestReferer'], 'No referring page');
                    assert_same(null, $row['requestUserAgent'], 'No browser details');
                    assert_false(str_contains((string) $row['requestPath'], '?'), 'No query part');
                }
            }
            else
            {
                assert_contains('[email:n***(at)example.test:', $signIn[0]['data']);
                assert_same('Agent348', $token[0]['requestUserAgent']);
            }
        }
        finally
        {
            foreach ($restore as $undo) // Put the settings back.
            {
                $undo();
            }

            g2mlSecurityTest_clear($db); // Tidy.
        }
    });
}

test('security records (#348): repeats are capped per address, and refusals and the CAPTCHA behave as before', function () use ($db): void
{
    g2mlSecurityTest_clear($db); // Start clean.
    $restore = [
        g2mlLimitsTest_setting($db, 'auth.login_captcha_threshold', '100', 'integer'), // Never reached here.
        g2mlLimitsTest_setting($db, 'ratelimit.anonymous_per_hour', '1', 'integer'),
    ];

    // The first link is allowed for this visitor.
    try
    {
        assert_same(201, g2mlLimitsTest_shorten([]), 'First link');

        for ($i = 0; $i < 13; $i++) // Three more than the cap.
        {
            g2mlSecurityTest_badToken([]);
            assert_same(429, g2mlLimitsTest_shorten([]), 'Still refused after the cap');
        }

        // Switched on only now: the link form would ask for it too.
        $restore[] = g2mlLimitsTest_keys($db); // CAPTCHA keys, so failed sign-ins are counted.

        for ($i = 0; $i < 13; $i++) // Three more than the cap.
        {
            $answer = g2mlLimitsTest_signIn([], 'nobody' . $i . '@example.test', 'wrong-password');
            assert_contains('Invalid email or password.', $answer['body']);
        }

        foreach ([['login', 'unknown_email'], ['csrf_failure', 'error'], ['rate_limited', 'failed']] as $kind) // Each kind.
        {
            $rows = g2mlSecurityTest_rows($db, $kind[0], $kind[1]);
            assert_same(10, count($rows), $kind[0] . ' capped at 10');
            assert_contains('furtherNotRecorded', $rows[9]['data']);
            assert_false(str_contains($rows[8]['data'], 'furtherNotRecorded'), 'Only the last says so');
        }

        // The refused links are not counted for the CAPTCHA, but every failed sign-in is.
        $counts = g2mlLimitsTest_query($db, "SELECT `formKey`, COUNT(*) AS `n` FROM `tblFormAttempts` WHERE `formKey` IN ('login_failure', 'anonymous_link') GROUP BY `formKey` ORDER BY `formKey`");
        assert_same(1, (int) $counts[0]['n'], 'Refused links are still not counted');
        assert_same(13, (int) $counts[1]['n'], 'Every failed sign-in still counts for the CAPTCHA');

        // An hour later, records are written again.
        g2mlLimitsTest_query($db, "UPDATE `tblFormAttempts` SET `createdAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 61 MINUTE) WHERE `formKey` = 'log_csrf'");
        g2mlSecurityTest_badToken([]);
        assert_same(11, count(g2mlSecurityTest_rows($db, 'csrf_failure', 'error')));
    }
    finally
    {
        foreach ($restore as $undo)
        {
            $undo();
        }

        // Clear the counts and records this test made.
        g2mlSecurityTest_clear($db);
    }
});

test('security records (#348): the account lock works as before while its records are capped', function () use ($db): void
{
    g2mlSecurityTest_clear($db); // Start clean.
    $email = 'locked348@secrec.test';
    g2mlLimitsTest_query($db, "DELETE FROM `tblUsers` WHERE `email` = ?", [$email]);
    g2mlLimitsTest_query(
        $db,
        "INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `firstName`, `lastName`, `displayName`, `role`, `emailVerified`, `isActive`, `isSuspended`, `createdAt`, `termsAcceptedAt`) VALUES ('[default]', 'locked348', ?, ?, 'Lock', 'Test', 'Lock Test', 'User', 1, 1, 0, NOW(), NOW())",
        [$email, password_hash('Right-Password-348', PASSWORD_DEFAULT)]
    );
    $restore = [
        g2mlLimitsTest_setting($db, 'security.max_login_attempts', '3', 'integer'),
        g2mlLimitsTest_setting($db, 'analytics.log_activity', '0', 'boolean'), // Records are kept anyway.
    ];

    try
    {
        for ($i = 0; $i < 3; $i++) // Three wrong passwords lock it.
        {
            g2mlLimitsTest_signIn([], $email, 'wrong-password');
        }

        for ($i = 0; $i < 12; $i++) // Even the right one is refused now.
        {
            $answer = g2mlLimitsTest_signIn([], $email, 'Right-Password-348');
            assert_contains('temporarily locked', $answer['body']);
        }

        // The wrong-password, locked-account and locked-out records are written the expected number of times.
        assert_same(2, count(g2mlSecurityTest_rows($db, 'login', 'wrong_password')));
        assert_same(1, count(g2mlSecurityTest_rows($db, 'login', 'account_locked')));
        assert_same(10, count(g2mlSecurityTest_rows($db, 'login', 'locked_out')));
        assert_same(3, (int) g2mlLimitsTest_query($db, 'SELECT `failedLoginAttempts` AS `n` FROM `tblUsers` WHERE `email` = ?', [$email])[0]['n']);
    }
    finally
    {
        foreach ($restore as $undo)
        {
            $undo();
        }

        // Remove the test account and the records the test made.
        g2mlLimitsTest_query($db, "DELETE FROM `tblUsers` WHERE `email` = ?", [$email]);
        g2mlSecurityTest_clear($db);
    }
});

test('security records (#348): a bad token on the LinksPage age check writes no security record', function () use ($db): void
{
    g2mlSecurityTest_clear($db); // Start clean.
    $before = null; // The address to put back.

    // Remember the visitor address that was set before, so it can be put back.
    if (isset($_SERVER['REMOTE_ADDR']))
    {
        $before = $_SERVER['REMOTE_ADDR'];
    }

    // Pretend to be a visitor on a documentation address.
    $_SERVER['REMOTE_ADDR'] = '198.51.100.48';

    // A bad token on the age check writes no record, while the same call for another form does.
    try
    {
        assert_false(g2ml_validateCSRFToken('wrong', 'linkspage_agegate_confirm_some-page'));
        assert_same(0, count(g2mlLimitsTest_query($db, "SELECT `logUID` FROM `tblActivityLog` WHERE `ipAddress` = '198.51.100.48'")));

        // The same call for another form is recorded, so the check above means something.
        assert_false(g2ml_validateCSRFToken('wrong', 'contact_form'));
        assert_same(1, count(g2mlLimitsTest_query($db, "SELECT `logUID` FROM `tblActivityLog` WHERE `ipAddress` = '198.51.100.48' AND `logAction` = 'csrf_failure'")));
    }
    finally
    {
        if ($before === null)
        {
            unset($_SERVER['REMOTE_ADDR']);
        }
        else
        {
            $_SERVER['REMOTE_ADDR'] = $before;
        }

        // Put the visitor address back, then remove the attempt counts and records.
        g2mlLimitsTest_query($db, 'DELETE FROM `tblFormAttempts`');
        g2mlSecurityTest_clear($db);
    }
});

test('security records (#348): text typed into the sign-in e-mail box that is not an address is never stored', function () use ($db): void
{
    g2mlSecurityTest_clear($db); // Start clean.

    try
    {
        foreach (['Typed-Secret-348', 'Typed@Secret-348'] as $typed) // Without and with an "@".
        {
            g2mlLimitsTest_signIn([], $typed, 'wrong-password');
        }

        $rows = g2mlSecurityTest_rows($db, 'login', 'unknown_email'); // Both are recorded.
        assert_same(2, count($rows));

        foreach ($rows as $row) // Neither holds any of it.
        {
            assert_contains('[not an email address]', $row['data']);
            assert_false(str_contains(strtolower($row['data']), 'secret'), $row['data']);
        }
    }
    finally
    {
        g2mlSecurityTest_clear($db);
    }
});

test('security records (#348): role refusals and wrong current passwords are capped per address', function () use ($db): void
{
    g2mlSecurityTest_clear($db); // Start clean.
    $before = null; // The address to put back.

    // Remember the visitor address that was set before, so it can be put back.
    if (isset($_SERVER['REMOTE_ADDR']))
    {
        $before = $_SERVER['REMOTE_ADDR'];
    }

    // Use the local test address and create an account to attack with wrong passwords.
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $email = 'flood348@secrec.test';
    g2mlLimitsTest_query($db, 'DELETE FROM `tblUsers` WHERE `email` = ?', [$email]);
    g2mlLimitsTest_query(
        $db,
        "INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `firstName`, `lastName`, `displayName`, `role`, `emailVerified`, `isActive`, `isSuspended`, `createdAt`, `termsAcceptedAt`) VALUES ('[default]', 'flood348', ?, ?, 'Flood', 'Test', 'Flood Test', 'User', 1, 1, 0, NOW(), NOW())",
        [$email, password_hash('Right-Password-348', PASSWORD_DEFAULT)]
    );
    $userUID = (int) g2mlLimitsTest_query($db, 'SELECT `userUID` AS `n` FROM `tblUsers` WHERE `email` = ?', [$email])[0]['n'];

    try
    {
        for ($i = 0; $i < 13; $i++) // Three more than the cap.
        {
            assert_false(changePassword($userUID, 'wrong-password', 'Another-Password-348', g2ml_test_count_root())['success']);
            assert_true(logActivity('auth', 'insufficient_role', 403, ['userUID' => $userUID, 'logData' => ['required' => 'GlobalAdmin']]));
        }

        foreach ([['change_password', 'wrong_current'], ['auth', 'insufficient_role']] as $kind) // Each kind.
        {
            $rows = g2mlSecurityTest_rows($db, $kind[0], $kind[1]);
            assert_same(10, count($rows), $kind[0] . ' capped at 10');
            assert_contains('furtherNotRecorded', (string) $rows[9]['data']);
            assert_false(str_contains((string) $rows[8]['data'], 'furtherNotRecorded'), 'Only the last says so');
        }

        assert_contains('GlobalAdmin', g2mlSecurityTest_rows($db, 'auth', 'insufficient_role')[9]['data']); // Details kept.
    }
    finally
    {
        if ($before === null)
        {
            unset($_SERVER['REMOTE_ADDR']);
        }
        else
        {
            $_SERVER['REMOTE_ADDR'] = $before;
        }

        // Put the visitor address back, then remove the counts, records and test account.
        g2mlLimitsTest_query($db, 'DELETE FROM `tblFormAttempts`');
        g2mlSecurityTest_clear($db);
        g2mlLimitsTest_query($db, 'DELETE FROM `tblUsers` WHERE `email` = ?', [$email]);
    }
});

/**
 * The processor time this process has used so far, in seconds (user plus
 * system). Falls back to the wall clock where the host cannot say (#375).
 */
function g2mlSecurityTest_cpuSeconds(): float
{
    $usage = getrusage(); // What the operating system reports.

    if (!is_array($usage) || !isset($usage['ru_utime.tv_sec'], $usage['ru_utime.tv_usec'], $usage['ru_stime.tv_sec'], $usage['ru_stime.tv_usec'])) // Not reported.
    {
        return microtime(true); // The wall clock.
    }

    return (float) $usage['ru_utime.tv_sec'] + ((float) $usage['ru_utime.tv_usec'] / 1000000) + (float) $usage['ru_stime.tv_sec'] + ((float) $usage['ru_stime.tv_usec'] / 1000000); // Both parts.
}

test('security records (#348): a switched-off account takes as long to refuse as a wrong password', function () use ($db): void
{
    g2mlSecurityTest_clear($db); // Start clean.
    $email = 'off348@secrec.test';
    g2mlLimitsTest_query($db, 'DELETE FROM `tblUsers` WHERE `email` = ?', [$email]);
    g2mlLimitsTest_query(
        $db,
        "INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `firstName`, `lastName`, `displayName`, `role`, `emailVerified`, `isActive`, `isSuspended`, `createdAt`, `termsAcceptedAt`) VALUES ('[default]', 'off348', ?, ?, 'Off', 'Test', 'Off Test', 'User', 1, 0, 0, NOW(), NOW())",
        [$email, g2ml_hashPassword('Right-Password-348')]
    );

    try
    {
        // #375: the test must not depend on how busy the machine is. Two
        // things make it steady. (1) It measures the processor time this
        // process itself used, not the time on the wall clock: a busy machine
        // makes a step wait, which the wall clock counts and processor time
        // does not. A refusal that skipped the password check would use almost
        // no processor time, so the test still catches it. (2) It times nine
        // of each, turn about, and compares the MEDIANS (the middle value), so
        // one slow or one fast run cannot decide the result either way.
        $storedHash = g2ml_hashPassword('Right-Password-348'); // Same method and cost as the account's.
        $oneCheck   = []; // Processor time of each single password check.
        $refusal    = []; // Processor time of each refused sign-in.

        for ($i = 0; $i < 9; $i++) // Nine of each.
        {
            $start = g2mlSecurityTest_cpuSeconds(); // Clock before one password check.
            assert_false(g2ml_verifyPassword('wrong-password', $storedHash));
            $oneCheck[] = g2mlSecurityTest_cpuSeconds() - $start; // Keep it.

            $start = g2mlSecurityTest_cpuSeconds(); // Clock before one refused sign-in.
            assert_false(loginUser($email, 'wrong-password')['success']);
            $refusal[] = g2mlSecurityTest_cpuSeconds() - $start; // Keep it.
        }

        sort($oneCheck); // Smallest first.
        sort($refusal); // Smallest first.

        // The password check must have used measurable time, and a refused sign-in must cost at least 60 percent of one check, so a refusal cannot skip the hash.
        assert_true($oneCheck[4] > 0.01, 'A password check used no measurable processor time (' . $oneCheck[4] . ' s), so the comparison would prove nothing');
        assert_true($refusal[4] > $oneCheck[4] * 0.6, 'Median refusal used ' . $refusal[4] . ' s of processor time; median single check uses ' . $oneCheck[4] . ' s');
    }
    finally
    {
        g2mlLimitsTest_query($db, 'DELETE FROM `tblFormAttempts`');
        g2mlSecurityTest_clear($db);
        g2mlLimitsTest_query($db, 'DELETE FROM `tblUsers` WHERE `email` = ?', [$email]);
    }
});
