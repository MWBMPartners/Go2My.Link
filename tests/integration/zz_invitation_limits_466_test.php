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
 * 🧪 Integration tests — limits on organisation invitations (#466)
 * ============================================================================
 *
 * inviteMember() (web/_functions/org.php) sends an e-mail to any address. It
 * was limited only by the number still waiting, so inviting, cancelling and
 * inviting again had no end. These check the hourly and daily limits for an
 * organisation and for a person, that cancelled invitations still count, that
 * rows are kept, that the numbers are settings, and that a busy lock refuses.
 *
 * Every value is invented. Helper names start g2ml_466_.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #466
 * ============================================================================
 */

declare(strict_types=1); // Exact types only.

// $db comes from tests/run_integration.php.
if (!isset($db) || !($db instanceof mysqli)) // No database.
{
    return; // Nothing to run.
}

require_once dirname(__DIR__) . '/database_helpers.php'; // The shared helpers.

// The application's own database connection uses the same test database as the runner.
if (!defined('DB_HOST')) // Not yet defined by an earlier file.
{
    // Each constant, the environment variable it comes from, and what to use when that is empty.
    foreach (['DB_HOST' => ['G2ML_TEST_DB_HOST', '127.0.0.1'], 'DB_PORT' => ['G2ML_TEST_DB_PORT', '3306'], 'DB_NAME' => ['G2ML_TEST_DB_NAME', 'mwtools_Go2MyLink'], 'DB_USER' => ['G2ML_TEST_DB_USER', 'root'], 'DB_PASS' => ['G2ML_TEST_DB_PASS', '']] as $g2ml466Constant => [$g2ml466Variable, $g2ml466Default]) // Each setting.
    {
        $g2ml466Value = getenv($g2ml466Variable); // From the environment.

        if ($g2ml466Value === false || $g2ml466Value === '') // Not set.
        {
            $g2ml466Value = $g2ml466Default; // The default.
        }

        if ($g2ml466Constant === 'DB_PORT') // The port...
        {
            $g2ml466Value = (int) $g2ml466Value; // ...is a number.
        }

        define($g2ml466Constant, $g2ml466Value); // Under the site's own name.
    }

    define('DB_CHARSET', 'utf8mb4'); // As the site uses.
}

// Load the code under test.
foreach (['db_connect', 'db_query', 'security', 'settings', 'activity_logger', 'email', 'auth', 'org', 'account_types', 'session', 'environment', 'main_site_url'] as $g2ml466Name) // Each file.
{
    require_once dirname(__DIR__, 2) . '/web/_functions/' . $g2ml466Name . '.php'; // Loaded.
}

/**
 * Make an invented organisation and sign in a new administrator of it.
 *
 * @param  string|null $keepUser  A user number to keep signed in (moved to the new organisation), or null for a new one.
 * @return array{org: string, user: int}
 */
function g2ml_466_admin(?string $keepUser = null): array
{
    $name = 'inv' . bin2hex(random_bytes(4)); // Unique.
    dbInsert('INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `tierID`, `isActive`) VALUES (?, ?, ?, 1)', 'sss', [$name, 'Organisation ' . $name, 'free']); // The organisation.

    if ($keepUser === null) // A new person.
    {
        $userUID = (int) dbInsert('INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `role`, `firstName`, `lastName`, `isActive`, `emailVerified`) VALUES (?, ?, ?, ?, ?, ?, ?, 1, 1)', 'sssssss', [$name, $name, $name . '@inv466.test', 'x', 'Admin', 'Invented', 'Person']); // Made.
    }
    else // The same person, now in the new organisation.
    {
        $userUID = (int) $keepUser; // Theirs.
        dbUpdate('UPDATE `tblUsers` SET `orgHandle` = ? WHERE `userUID` = ?', 'si', [$name, $userUID]); // Moved.
    }

    $token = 'plain-' . bin2hex(random_bytes(12)); // A made-up session.
    dbInsert("INSERT INTO `tblUserSessions` (`userUID`, `sessionToken`, `ipAddress`, `userAgent`, `deviceInfo`, `expiresAt`, `isActive`) VALUES (?, ?, '203.0.113.9', 'IntegrationTest/1.0', 'Test', DATE_ADD(NOW(), INTERVAL 1 HOUR), 1)", 'is', [$userUID, hash('sha256', $token)]); // Signed in.
    $_SESSION = ['session_token' => $token, 'user_uid' => $userUID, 'user_role' => 'Admin', 'user_org_handle' => $name]; // As a request has it.

    return ['org' => $name, 'user' => $userUID]; // Who.
}

/**
 * Set the four limits, then reload the settings.
 *
 * @param  array<int, int|string> $numbers  Organisation hour, organisation day, person hour, person day.
 * @return void
 */
function g2ml_466_limits(array $numbers): void
{
    $names = ['org.invitations_per_hour', 'org.invitations_per_day', 'org.invitations_per_person_per_hour', 'org.invitations_per_person_per_day']; // In order.

    foreach ($names as $at => $name) // Each.
    {
        dbUpdate("UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingID` = ? AND `settingScope` = 'System'", 'ss', [(string) $numbers[$at], $name]); // Saved.
    }

    loadSettingsCache(); // Read afresh.
}

/**
 * Run a case with e-mail caught, and the seeded limits put back after.
 *
 * @param  callable $body  Given the list of addresses written to.
 * @return void
 */
function g2ml_466_case(callable $body): void
{
    $sent = new ArrayObject(); // The addresses.
    $GLOBALS['g2ml_email_send_override'] = function (string $to) use ($sent): bool { $sent[] = $to; return true; }; // No real e-mail.
    $session = $_SESSION; // Put back after.

    try // Always tidy up.
    {
        $body($sent); // The case.
    }
    finally // Always.
    {
        unset($GLOBALS['g2ml_email_send_override']); // Real sending again.
        g2ml_466_limits([20, 50, 20, 50]); // The seeded numbers.
        $_SESSION = $session; // As before.
    }
}

/**
 * Invite one new invented address.
 *
 * @param  string $org  The organisation.
 * @return array
 */
function g2ml_466_invite(string $org): array
{
    return inviteMember($org, 'to-' . bin2hex(random_bytes(5)) . '@stranger466.test'); // Sent, or refused.
}

/**
 * Invite, then cancel.
 *
 * @param  string $org  The organisation.
 * @return array  The invitation's answer.
 */
function g2ml_466_inviteAndCancel(string $org): array
{
    $answer = g2ml_466_invite($org); // Sent.

    if ($answer['success']) // Then taken back.
    {
        $row = dbSelectOne("SELECT `invitationUID` FROM `tblOrgInvitations` WHERE `orgHandle` = ? AND `status` = 'pending' ORDER BY `invitationUID` DESC LIMIT 1", 's', [$org]); // The newest.
        assert_true(cancelInvitation((int) $row['invitationUID'], $org)['success'], 'cancel'); // Cancelled.
    }

    return $answer; // The answer.
}

/**
 * How many invitation rows an organisation has.
 *
 * @param  string $org  The organisation.
 * @return int
 */
function g2ml_466_rows(string $org): int
{
    return (int) dbSelectOne('SELECT COUNT(*) AS `total` FROM `tblOrgInvitations` WHERE `orgHandle` = ?', 's', [$org])['total']; // All states.
}

test('#466: the four limits are seeded as settings: 20 an hour and 50 a day, for an organisation and for a person', function (): void
{
    $rows = dbSelect("SELECT `settingID`, `settingValue` FROM `tblSettings` WHERE `settingID` LIKE 'org.invitations\\_per%' AND `settingScope` = 'System' ORDER BY `settingID`", '', []); // As seeded.
    $found = []; // Name => value.

    foreach ($rows as $row) // Each.
    {
        $found[$row['settingID']] = $row['settingValue']; // Kept.
    }

    // Each name and the number it was seeded with.
    assert_same(['org.invitations_per_day' => '50', 'org.invitations_per_hour' => '20', 'org.invitations_per_person_per_day' => '50', 'org.invitations_per_person_per_hour' => '20'], $found);
});

test('#466: inviting and cancelling over and over stops at the hourly limit, and every row is kept', function (): void
{
    g2ml_466_case(function (ArrayObject $sent): void
    {
        $who = g2ml_466_admin(); // An administrator.
        g2ml_466_limits([3, 0, 0, 0]); // Three an hour for the organisation.

        foreach ([1, 2, 3] as $number) // Three go.
        {
            assert_true(g2ml_466_inviteAndCancel($who['org'])['success'], 'invitation ' . $number);
        }

        $fourth = g2ml_466_invite($who['org']); // One more.
        assert_false($fourth['success'], 'the fourth must be refused');
        assert_contains('3', $fourth['error']); // Says the number.
        assert_contains('hour', $fourth['error']); // And the period.
        assert_same(3, g2ml_466_rows($who['org']), 'no row for the refused one, and none removed');
        assert_same(3, count($sent), 'no fourth e-mail');

        dbUpdate('UPDATE `tblOrgInvitations` SET `createdAt` = DATE_SUB(NOW(), INTERVAL 61 MINUTE) WHERE `orgHandle` = ?', 's', [$who['org']]); // An hour passes.
        assert_true(g2ml_466_invite($who['org'])['success'], 'open again after an hour');
    });
});

test('#466: the daily limit counts the last 24 hours', function (): void
{
    g2ml_466_case(function (): void
    {
        $who = g2ml_466_admin(); // An administrator.
        g2ml_466_limits([0, 2, 0, 0]); // Two a day.
        assert_true(g2ml_466_inviteAndCancel($who['org'])['success']); // One.
        assert_true(g2ml_466_inviteAndCancel($who['org'])['success']); // Two.
        dbUpdate('UPDATE `tblOrgInvitations` SET `createdAt` = DATE_SUB(NOW(), INTERVAL 23 HOUR) WHERE `orgHandle` = ?', 's', [$who['org']]); // Nearly a day ago.
        $third = g2ml_466_invite($who['org']); // Still counted.
        assert_false($third['success']);
        assert_contains('24 hours', $third['error']);
        dbUpdate('UPDATE `tblOrgInvitations` SET `createdAt` = DATE_SUB(NOW(), INTERVAL 25 HOUR) WHERE `orgHandle` = ?', 's', [$who['org']]); // Over a day ago.
        assert_true(g2ml_466_invite($who['org'])['success'], 'open again');
    });
});

test('#466: a person is limited across organisations, both by the hour and by the day', function (): void
{
    g2ml_466_case(function (): void
    {
        $first = g2ml_466_admin(); // One organisation.
        g2ml_466_limits([0, 0, 2, 3]); // Two an hour and three a day for a person.
        assert_true(g2ml_466_invite($first['org'])['success']); // One.
        assert_true(g2ml_466_invite($first['org'])['success']); // Two.
        $second = g2ml_466_admin((string) $first['user']); // The same person, another organisation.
        $hour   = g2ml_466_invite($second['org']); // Refused.
        assert_false($hour['success']);
        assert_contains('You have sent', $hour['error']);
        dbUpdate('UPDATE `tblOrgInvitations` SET `createdAt` = DATE_SUB(NOW(), INTERVAL 2 HOUR) WHERE `invitedByUserUID` = ?', 'i', [$first['user']]); // Two hours on.
        assert_true(g2ml_466_invite($second['org'])['success'], 'the third today');
        dbUpdate('UPDATE `tblOrgInvitations` SET `createdAt` = DATE_SUB(NOW(), INTERVAL 2 HOUR) WHERE `invitedByUserUID` = ?', 'i', [$first['user']]); // Again.
        $day = g2ml_466_invite($second['org']); // The fourth today.
        assert_false($day['success']);
        assert_contains('24 hours', $day['error']);
    });
});

test('#466: with the settings missing the seeded numbers still apply', function (): void
{
    g2ml_466_case(function (): void
    {
        $who = g2ml_466_admin(); // An administrator.
        dbUpdate("UPDATE `tblSettings` SET `settingID` = CONCAT('kept466.', `settingID`) WHERE `settingID` LIKE 'org.invitations\\_per%'", '', []); // Set aside.
        loadSettingsCache(); // Gone.

        try // Put them back.
        {
            for ($number = 1; $number <= 20; $number++) // Twenty go.
            {
                assert_true(g2ml_466_invite($who['org'])['success'], 'invitation ' . $number);
            }

            assert_false(g2ml_466_invite($who['org'])['success'], 'the twenty-first');
        }
        finally // Always.
        {
            dbUpdate("UPDATE `tblSettings` SET `settingID` = SUBSTRING(`settingID`, 9) WHERE `settingID` LIKE 'kept466.%'", '', []); // Back.
            loadSettingsCache(); // Read afresh.
        }
    });
});

/**
 * Write invitation rows directly, made some hours ago.
 *
 * @param  array{org: string, user: int} $who    The organisation and inviter.
 * @param  int                           $count  How many.
 * @param  int                           $hours  How long ago.
 * @return void
 */
function g2ml_466_insertRows(array $who, int $count, int $hours): void
{
    for ($number = 0; $number < $count; $number++) // Each.
    {
        dbInsert("INSERT INTO `tblOrgInvitations` (`orgHandle`, `email`, `role`, `invitationToken`, `invitedByUserUID`, `expiresAt`, `status`, `createdAt`) VALUES (?, ?, 'User', ?, ?, DATE_ADD(NOW(), INTERVAL 1 DAY), 'cancelled', DATE_SUB(NOW(), INTERVAL ? HOUR))", 'sssii', [$who['org'], 'row-' . bin2hex(random_bytes(5)) . '@stranger466.test', hash('sha256', random_bytes(16)), $who['user'], $hours]); // One.
    }
}

// Each setting, its place in the list, its built-in number and the age of rows that only it can count.
foreach ([['org.invitations_per_hour', 0, 20, 0], ['org.invitations_per_day', 1, 50, 2], ['org.invitations_per_person_per_hour', 2, 20, 0], ['org.invitations_per_person_per_day', 3, 50, 2]] as [$g2ml466Name, $g2ml466At, $g2ml466Number, $g2ml466Age]) // Each.
{
    test('#466: a blank or bad value in ' . $g2ml466Name . ' keeps the built-in limit; only 0 switches it off', function () use ($g2ml466At, $g2ml466Number, $g2ml466Age): void
    {
        g2ml_466_case(function () use ($g2ml466At, $g2ml466Number, $g2ml466Age): void
        {
            $who = g2ml_466_admin(); // An administrator.
            g2ml_466_insertRows($who, $g2ml466Number - 1, $g2ml466Age); // One short of the limit.
            $numbers = [0, 0, 0, 0]; // The other three off.

            foreach (['', '  ', 'abc', '-1', '2.5', 'off', '1e3'] as $bad) // Each bad value.
            {
                $numbers[$g2ml466At] = $bad; // Set.
                g2ml_466_limits($numbers); // Saved and read.
                assert_same(null, g2ml_invitationLimitRefusal($who['org'], $who['user']), 'one short of the limit with "' . $bad . '"');
                g2ml_466_insertRows($who, 1, $g2ml466Age); // Now full.
                assert_contains((string) $g2ml466Number, (string) g2ml_invitationLimitRefusal($who['org'], $who['user']), 'full with "' . $bad . '"');
                dbUpdate("UPDATE `tblOrgInvitations` SET `createdAt` = DATE_SUB(NOW(), INTERVAL 48 HOUR) WHERE `orgHandle` = ? AND `createdAt` > DATE_SUB(NOW(), INTERVAL 24 HOUR) ORDER BY `invitationUID` DESC LIMIT 1", 's', [$who['org']]); // One fewer again.
            }

            g2ml_466_insertRows($who, 1, $g2ml466Age); // Full.
            $numbers[$g2ml466At] = '0'; // Switched off on purpose.
            g2ml_466_limits($numbers); // Saved and read.
            assert_same(null, g2ml_invitationLimitRefusal($who['org'], $who['user']), '0 switches it off');
        });
    });
}

test('#466: when another request holds the organisation, nothing is sent', function () use ($db): void
{
    g2ml_466_case(function (ArrayObject $sent) use ($db): void
    {
        $who  = g2ml_466_admin(); // An administrator.
        $name = "CONCAT('g2ml_invite_', LEFT(SHA2(CONCAT(DATABASE(), '|org|" . $who['org'] . "'), 256), 40))"; // The lock the code takes.
        assert_same('1', (string) $db->query('SELECT GET_LOCK(' . $name . ', 0) AS `got`')->fetch_assoc()['got']); // Held by the test.

        try // Always let go.
        {
            $answer = g2ml_466_invite($who['org']); // Waits, then gives up.
        }
        finally // Always.
        {
            $db->query('SELECT RELEASE_LOCK(' . $name . ')'); // Let go.
        }

        // Refused, with nothing written and nothing sent.
        assert_false($answer['success']);
        assert_same(0, g2ml_466_rows($who['org']), 'nothing written');
        assert_same(0, count($sent), 'nothing sent');
    });
});
