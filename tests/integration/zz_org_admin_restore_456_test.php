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
 * 🧪 Integration tests — a new administrator for an organisation (#456, D-172)
 * ============================================================================
 *
 * g2ml_staffGiveOrgAdmin() (web/_functions/org_admin_restore.php): who may use
 * it, which people may be promoted, what is recorded and who is told. Also the
 * two figures the dashboard's warnings are built from
 * (web/_functions/admin_account_events.php).
 *
 * Every value is invented. Helper names start g2ml_456o_.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #456
 * ============================================================================
 */

declare(strict_types=1);

// $db comes from tests/run_integration.php.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

require_once dirname(__DIR__) . '/database_helpers.php';

// The application's own database connection uses the same test database as the runner.
if (!defined('DB_HOST'))
{
    // Each constant, the environment variable it comes from, and what to use when that is empty.
    foreach (['DB_HOST' => ['G2ML_TEST_DB_HOST', '127.0.0.1'], 'DB_PORT' => ['G2ML_TEST_DB_PORT', '3306'], 'DB_NAME' => ['G2ML_TEST_DB_NAME', 'mwtools_Go2MyLink'], 'DB_USER' => ['G2ML_TEST_DB_USER', 'root'], 'DB_PASS' => ['G2ML_TEST_DB_PASS', '']] as $g2ml456oConstant => [$g2ml456oVariable, $g2ml456oDefault])
    {
        $g2ml456oValue = getenv($g2ml456oVariable);

        // Use the default when the variable is empty.
        if ($g2ml456oValue === false || $g2ml456oValue === '')
        {
            $g2ml456oValue = $g2ml456oDefault;
        }

        // The port is a number.
        if ($g2ml456oConstant === 'DB_PORT')
        {
            $g2ml456oValue = (int) $g2ml456oValue;
        }

        // Define it.
        define($g2ml456oConstant, $g2ml456oValue);
    }

    // The character set the site uses.
    define('DB_CHARSET', 'utf8mb4');
}

// Load the code under test.
foreach (['db_connect', 'db_query', 'security', 'settings', 'activity_logger', 'email', 'auth', 'org', 'account_types', 'session', 'environment', 'main_site_url', 'admin_account_events', 'org_admin_restore'] as $g2ml456oName)
{
    require_once dirname(__DIR__, 2) . '/web/_functions/' . $g2ml456oName . '.php';
}

// The invented organisation and password.
const G2ML_456O_ORG      = 'org456test';
const G2ML_456O_PASSWORD = 'Invented-Staff-Password-456';

/**
 * Make an account for these tests.
 *
 * @param  string $orgHandle
 * @param  string $role
 * @param  array  $changes   Column => value instead of the defaults.
 * @return int
 */
function g2ml_456o_user(string $orgHandle, string $role, array $changes = []): int
{
    $name   = 'org456' . bin2hex(random_bytes(5));
    $values = array_merge(['passwordHash' => g2ml_hashPassword(G2ML_456O_PASSWORD), 'isActive' => 1, 'isSuspended' => 0, 'emailVerified' => 1], $changes);
    $id     = dbInsert(
        'INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `role`, `isActive`, `isSuspended`, `emailVerified`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        'sssssiii',
        [$orgHandle, $name, $name . '@org456.test', $values['passwordHash'], $role, $values['isActive'], $values['isSuspended'], $values['emailVerified']]
    );
    assert_true($id !== false, 'account made');

    return (int) $id;
}

/**
 * Run something signed in as an account, then put the session back.
 *
 * @param  int      $userUID
 * @param  string   $role
 * @param  callable $action
 * @return mixed
 */
function g2ml_456o_as(int $userUID, string $role, callable $action): mixed
{
    $token = bin2hex(random_bytes(32));
    dbInsert('INSERT INTO `tblUserSessions` (`userUID`, `sessionToken`, `expiresAt`, `isActive`) VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY), 1)', 'is', [$userUID, hash('sha256', $token)]);
    $saved                       = $_SESSION;
    $_SESSION                    = ['user_uid' => $userUID, 'session_token' => $token, 'user_role' => $role, 'user_org_handle' => '[default]'];

    // Always put the session back.
    try
    {
        return $action();
    }
    finally
    {
        $_SESSION = $saved;
    }
}

/**
 * A private folder for the count of wrong passwords, removed by the caller.
 *
 * @return string
 */
function g2ml_456o_root(): string
{
    $root = sys_get_temp_dir() . '/g2ml_456o_' . bin2hex(random_bytes(5));
    mkdir($root . '/_auth_keys', 0700, true);

    return $root;
}

/**
 * Remove that folder.
 *
 * @param  string $root
 * @return void
 */
function g2ml_456o_removeRoot(string $root): void
{
    foreach ((array) glob($root . '/_auth_keys/{,.}[!.]*', GLOB_BRACE) as $file)
    {
        @unlink((string) $file);
    }

    // Remove the folders.
    @rmdir($root . '/_auth_keys');
    @rmdir($root);
}

/**
 * The addresses e-mailed while something ran.
 *
 * @param  callable $work
 * @param  bool     $works  Whether the stand-in mailer accepts them.
 * @return array{0: mixed, 1: array<int, string>}
 */
function g2ml_456o_mail(callable $work, bool $works = true): array
{
    $sent  = [];
    $saved = null;

    // Keep any stand-in mailer already there.
    if (isset($GLOBALS['g2ml_email_send_override']))
    {
        $saved = $GLOBALS['g2ml_email_send_override'];
    }

    // Record who would have been e-mailed.
    $GLOBALS['g2ml_email_send_override'] = function (string $to) use (&$sent, $works): bool
    {
        $sent[] = $to;

        return $works;
    };

    // Always put the old mailer back.
    try
    {
        $result = $work();
    }
    finally
    {
        $GLOBALS['g2ml_email_send_override'] = $saved;
    }

    return [$result, $sent];
}

/**
 * An account's address.
 *
 * @param  int $userUID
 * @return string
 */
function g2ml_456o_email(int $userUID): string
{
    $row = dbSelectOne('SELECT `email` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$userUID]);

    return (string) $row['email'];
}

/**
 * Remove everything these tests made.
 *
 * @return void
 */
function g2ml_456o_clean(): void
{
    dbDelete("DELETE FROM `tblActivityLog` WHERE `logAction` IN ('org_admin_given', 'admin_restore') OR `orgHandle` = ?", 's', [G2ML_456O_ORG]);
    dbDelete("DELETE FROM `tblUsers` WHERE `username` LIKE 'org456%'");
    dbDelete('DELETE FROM `tblOrganisations` WHERE `orgHandle` = ?', 's', [G2ML_456O_ORG]);
}

// Test: every refusal.
test('#456 organisation: every refusal leaves the role as it was, records nothing and sends nothing', function (): void
{
    g2ml_456o_clean();
    dbInsert('INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `tierID`, `isActive`) VALUES (?, ?, ?, 1)', 'sss', [G2ML_456O_ORG, 'Organisation 456', 'free']);
    $root = g2ml_456o_root();

    // Always clean up.
    try
    {
        $staff  = g2ml_456o_user('[default]', 'GlobalAdmin');
        $lost   = g2ml_456o_user(G2ML_456O_ORG, 'Admin');
        $member = g2ml_456o_user(G2ML_456O_ORG, 'User');
        $plain  = g2ml_456o_user(G2ML_456O_ORG, 'User');

        $cases = [ // Name => [actor, actor's role, organisation, target, password, how checked, live copy].
            'not a global administrator' => [$lost, 'Admin', G2ML_456O_ORG, $member, G2ML_456O_PASSWORD, 'known_contact', true],
            'a session that only claims to be one' => [$plain, 'GlobalAdmin', G2ML_456O_ORG, $member, G2ML_456O_PASSWORD, 'known_contact', true],
            'no password' => [$staff, 'GlobalAdmin', G2ML_456O_ORG, $member, '', 'known_contact', true],
            'a wrong password' => [$staff, 'GlobalAdmin', G2ML_456O_ORG, $member, 'wrong', 'known_contact', true],
            'a test copy' => [$staff, 'GlobalAdmin', G2ML_456O_ORG, $member, G2ML_456O_PASSWORD, 'known_contact', false],
            'the default organisation' => [$staff, 'GlobalAdmin', '[default]', g2ml_456o_user('[default]', 'User'), G2ML_456O_PASSWORD, 'known_contact', true],
            'not in the organisation' => [$staff, 'GlobalAdmin', G2ML_456O_ORG, g2ml_456o_user('[default]', 'User'), G2ML_456O_PASSWORD, 'known_contact', true],
            'suspended' => [$staff, 'GlobalAdmin', G2ML_456O_ORG, g2ml_456o_user(G2ML_456O_ORG, 'User', ['isSuspended' => 1]), G2ML_456O_PASSWORD, 'known_contact', true],
            'inactive' => [$staff, 'GlobalAdmin', G2ML_456O_ORG, g2ml_456o_user(G2ML_456O_ORG, 'User', ['isActive' => 0]), G2ML_456O_PASSWORD, 'known_contact', true],
            'unconfirmed' => [$staff, 'GlobalAdmin', G2ML_456O_ORG, g2ml_456o_user(G2ML_456O_ORG, 'User', ['emailVerified' => 0]), G2ML_456O_PASSWORD, 'known_contact', true],
            'erased' => [$staff, 'GlobalAdmin', G2ML_456O_ORG, g2ml_456o_user(G2ML_456O_ORG, 'User', ['passwordHash' => '']), G2ML_456O_PASSWORD, 'known_contact', true],
            'a global administrator' => [$staff, 'GlobalAdmin', G2ML_456O_ORG, g2ml_456o_user(G2ML_456O_ORG, 'GlobalAdmin'), G2ML_456O_PASSWORD, 'known_contact', true],
            'already an administrator' => [$staff, 'GlobalAdmin', G2ML_456O_ORG, $lost, G2ML_456O_PASSWORD, 'known_contact', true],
            'no way of checking' => [$staff, 'GlobalAdmin', G2ML_456O_ORG, $member, G2ML_456O_PASSWORD, 'they said so', true],
        ];

        // Run each case and check that nothing happened.
        foreach ($cases as $name => [$actor, $actorRole, $org, $target, $password, $how, $live])
        {
            $before = dbSelectOne('SELECT `role` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$target])['role'];
            [$result, $sent] = g2ml_456o_mail(function () use ($actor, $actorRole, $org, $target, $password, $how, $live, $root)
            {
                return g2ml_456o_as($actor, $actorRole, function () use ($org, $target, $password, $how, $live, $root)
                {
                    return g2ml_staffGiveOrgAdmin($root, $org, $target, $password, $how, time(), $live);
                });
            });
            assert_false($result['success'], $name);
            assert_true($result['error'] !== '', $name);
            assert_same($before, dbSelectOne('SELECT `role` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$target])['role'], $name);
            assert_same([], $sent, $name);
        }

        // And nothing was recorded.
        assert_same(0, (int) dbSelectOne("SELECT COUNT(*) AS `total` FROM `tblActivityLog` WHERE `logAction` = 'org_admin_given'")['total']);
    }
    finally
    {
        g2ml_456o_removeRoot($root);
        g2ml_456o_clean();
    }
});

// Test: the successful change.
test('#456 organisation: the member becomes an administrator, it is recorded, and everyone concerned is told', function (): void
{
    g2ml_456o_clean();
    dbInsert('INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `tierID`, `isActive`) VALUES (?, ?, ?, 1)', 'sss', [G2ML_456O_ORG, 'Organisation 456', 'free']);
    $root = g2ml_456o_root();

    // Always clean up.
    try
    {
        $staff  = g2ml_456o_user('[default]', 'GlobalAdmin');
        $lost   = g2ml_456o_user(G2ML_456O_ORG, 'Admin');
        $member = g2ml_456o_user(G2ML_456O_ORG, 'User');
        $other  = g2ml_456o_user(G2ML_456O_ORG, 'User');

        // Activity logging is off and the staff member asks not to be tracked: a staff action is recorded all the same.
        $_SERVER['HTTP_DNT'] = '1';
        getSetting('analytics.log_activity', true);
        $savedSettings = $GLOBALS['_g2ml_settings_cache'];
        $GLOBALS['_g2ml_settings_cache']['System']['analytics.log_activity'] = false;

        // Make the change as the staff member.
        [$result, $sent] = g2ml_456o_mail(function () use ($staff, $member, $root)
        {
            return g2ml_456o_as($staff, 'GlobalAdmin', function () use ($staff, $member, $root)
            {
                $answer = g2ml_staffGiveOrgAdmin($root, G2ML_456O_ORG, $member, G2ML_456O_PASSWORD, 'phone_on_file', time(), true);
                assert_same($staff, $_SESSION['user_uid'], 'nobody is switched to another account');

                return $answer;
            });
        });

        // Leave no trace for later tests.
        unset($_SERVER['HTTP_DNT']);
        $GLOBALS['_g2ml_settings_cache'] = $savedSettings;

        // It worked and every message went.
        assert_true($result['success'], $result['error']);
        assert_same(0, $result['emailFailed']);
        assert_same('Admin', dbSelectOne('SELECT `role` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$member])['role']);
        assert_same('Admin', dbSelectOne('SELECT `role` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$lost])['role'], 'the old administrator is not demoted');
        $record = dbSelectOne("SELECT `userUID`, `logData` FROM `tblActivityLog` WHERE `logAction` = 'org_admin_given' AND `logStatus` = 'success'");
        assert_same($staff, (int) $record['userUID']);
        assert_contains('phone_on_file', (string) $record['logData']);
        sort($sent);
        $expected = [g2ml_456o_email($lost), g2ml_456o_email($member)];
        sort($expected);
        assert_same($expected, $sent);
    }
    finally
    {
        g2ml_456o_removeRoot($root);
        g2ml_456o_clean();
    }
});

// Test: a failed e-mail is counted.
test('#456 organisation: an e-mail that cannot be sent is counted, so the page can say so', function (): void
{
    g2ml_456o_clean();
    dbInsert('INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `tierID`, `isActive`) VALUES (?, ?, ?, 1)', 'sss', [G2ML_456O_ORG, 'Organisation 456', 'free']);
    $root = g2ml_456o_root();

    // Always clean up.
    try
    {
        $staff  = g2ml_456o_user('[default]', 'GlobalAdmin');
        $member = g2ml_456o_user(G2ML_456O_ORG, 'User');

        // Make the change with a mailer that fails.
        [$result] = g2ml_456o_mail(function () use ($staff, $member, $root)
        {
            return g2ml_456o_as($staff, 'GlobalAdmin', function () use ($member, $root)
            {
                return g2ml_staffGiveOrgAdmin($root, G2ML_456O_ORG, $member, G2ML_456O_PASSWORD, 'other', time(), true);
            });
        }, false);

        // Changed, with one failure.
        assert_true($result['success'], $result['error']);
        assert_same(1, $result['emailFailed']);
    }
    finally
    {
        g2ml_456o_removeRoot($root);
        g2ml_456o_clean();
    }
});

// Test: other spellings of the shared organisation.
test('#456 organisation: no spelling of the shared organisation is accepted, on the change or on the page', function (): void
{
    g2ml_456o_clean();
    $root = g2ml_456o_root();

    // Always clean up.
    try
    {
        $staff  = g2ml_456o_user('[default]', 'GlobalAdmin');
        $member = g2ml_456o_user('[default]', 'User');
        $words  = g2ml_words('org_restore.error_default', 'Nothing changed. That is not an organisation that can have its own administrator.');

        // The database treats all of these as the same handle.
        foreach (['[default]', '[DEFAULT]', '[Default]', '[default] ', '[default]   ', '[défault]', '[DÉFAULT] '] as $spelling)
        {
            [$result, $sent] = g2ml_456o_mail(function () use ($staff, $member, $root, $spelling)
            {
                return g2ml_456o_as($staff, 'GlobalAdmin', function () use ($member, $root, $spelling)
                {
                    return g2ml_staffGiveOrgAdmin($root, $spelling, $member, G2ML_456O_PASSWORD, 'known_contact', time(), true);
                });
            });
            assert_false($result['success'], $spelling);
            assert_same($words, $result['error'], $spelling);
            assert_same([], $sent, $spelling);
            assert_same('User', dbSelectOne('SELECT `role` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$member])['role'], $spelling);

            // The page shows no members and says why.
            $found = g2ml_orgAdminFind($spelling);
            assert_same(null, $found['organisation'], $spelling);
            assert_same($words, $found['error'], $spelling);
        }

        // And nothing was recorded.
        assert_same(0, (int) dbSelectOne("SELECT COUNT(*) AS `total` FROM `tblActivityLog` WHERE `logAction` = 'org_admin_given'")['total']);
    }
    finally
    {
        g2ml_456o_removeRoot($root);
        g2ml_456o_clean();
    }
});

// Test: the stored handle is the one used.
test('#456 organisation: another spelling of a real handle is changed, recorded and e-mailed under the stored one', function (): void
{
    g2ml_456o_clean();
    dbInsert('INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `tierID`, `isActive`) VALUES (?, ?, ?, 1)', 'sss', [G2ML_456O_ORG, 'Organisation 456', 'free']);
    $root = g2ml_456o_root();

    // Always clean up.
    try
    {
        $staff  = g2ml_456o_user('[default]', 'GlobalAdmin');
        $member = g2ml_456o_user(G2ML_456O_ORG, 'User');
        $bodies = [];
        assert_same(G2ML_456O_ORG, g2ml_orgAdminFind('ORG456TEST ')['organisation']['orgHandle']);
        $GLOBALS['g2ml_email_send_override'] = function (string $to, string $subject, string $body = '') use (&$bodies): bool
        {
            $bodies[] = $body;

            // The stand-in says the message went.
            return true;
        };
        $result = g2ml_456o_as($staff, 'GlobalAdmin', function () use ($member, $root)
        {
            return g2ml_staffGiveOrgAdmin($root, 'ORG456TEST', $member, G2ML_456O_PASSWORD, 'other', time(), true);
        });
        assert_true($result['success'], $result['error']);
        assert_same(G2ML_456O_ORG, dbSelectOne("SELECT `orgHandle` FROM `tblActivityLog` WHERE `logAction` = 'org_admin_given' AND `logStatus` = 'success'")['orgHandle']);
        assert_false(str_contains(implode(' ', $bodies), 'ORG456TEST'));
    }
    finally
    {
        unset($GLOBALS['g2ml_email_send_override']);
        g2ml_456o_removeRoot($root);
        g2ml_456o_clean();
    }
});

// Test: a long member list.
test('#456 organisation: a member list cut at 200 says so, and a search reaches the rest', function (): void
{
    g2ml_456o_clean();
    dbInsert('INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `tierID`, `isActive`) VALUES (?, ?, ?, 1)', 'sss', [G2ML_456O_ORG, 'Organisation 456', 'free']);

    // Always clean up.
    try
    {
        // Two hundred members: exactly full, so nothing is cut.
        for ($number = 100; $number < 300; $number = $number + 1)
        {
            dbInsert('INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`) VALUES (?, ?, ?, ?)', 'ssss', [G2ML_456O_ORG, 'org456m' . $number, 'org456m' . $number . '@org456.test', 'x']);
        }

        // Exactly full.
        $list = g2ml_orgAdminMembers(G2ML_456O_ORG, '');
        assert_same(200, count($list['members']));
        assert_false($list['cut']);

        // One more, last in the order.
        dbInsert('INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`) VALUES (?, ?, ?, ?)', 'ssss', [G2ML_456O_ORG, 'org456zlast', 'org456-far_away@org456.test', 'x']);
        $list = g2ml_orgAdminMembers(G2ML_456O_ORG, '');
        assert_same(200, count($list['members']));
        assert_true($list['cut']);

        // Found by user name and by part of the address.
        foreach (['zlast', 'far_away@'] as $find)
        {
            $list = g2ml_orgAdminMembers(G2ML_456O_ORG, $find);
            assert_same(['org456zlast'], array_column($list['members'], 'username'), $find);
            assert_false($list['cut']);
        }

        // The signs the database treats as "anything" are only themselves.
        assert_same([], g2ml_orgAdminMembers(G2ML_456O_ORG, '%')['members']);
        assert_same([], g2ml_orgAdminMembers(G2ML_456O_ORG, 'org456m1_0')['members']);
    }
    finally
    {
        g2ml_456o_clean();
    }
});

// Test: a slow mail system.
test('#456 notices: no new message is started once the time allowed has passed', function (): void
{
    $tried = 0;
    $GLOBALS['g2ml_email_send_override'] = function () use (&$tried): bool
    {
        $tried = $tried + 1;
        sleep(2); // A mail system that hangs.

        return false;
    };

    // Always put the mailer back.
    try
    {
        $count = g2ml_sendAdminNotices(['a@org456.test', 'b@org456.test', 'c@org456.test'], 'Subject', 'Heading', ['Line'], 1);
    }
    finally
    {
        unset($GLOBALS['g2ml_email_send_override']);
    }

    // Only the first was tried; all three count as not sent.
    assert_same(1, $tried);
    assert_same(3, $count['failed']);
});

// Test: the dashboard figures.
test('#456 dashboard: restores of the last 30 days are listed, and only accounts that could sign in are counted', function (): void
{
    g2ml_456o_clean();

    // Always clean up.
    try
    {
        $before = g2ml_usableGlobalAdminCount();
        assert_true(is_int($before));
        $usable = g2ml_456o_user('[default]', 'GlobalAdmin');
        assert_same($before + 1, g2ml_usableGlobalAdminCount());

        // None of these accounts could sign in.
        foreach (['isSuspended' => 1, 'isActive' => 0, 'emailVerified' => 0, 'passwordHash' => ''] as $column => $value)
        {
            g2ml_456o_user('[default]', 'GlobalAdmin', [$column => $value]);
        }

        // Nor could one that must change its password.
        $forced = g2ml_456o_user('[default]', 'GlobalAdmin');
        dbUpdate('UPDATE `tblUsers` SET `forcePasswordReset` = 1 WHERE `userUID` = ?', 'i', [$forced]);
        assert_same($before + 1, g2ml_usableGlobalAdminCount());

        // One restore inside the 30 days and one outside.
        dbInsert("INSERT INTO `tblActivityLog` (`logAction`, `logStatus`, `userUID`, `ipAddress`, `createdAt`) VALUES ('admin_restore', 'started', ?, '0.0.0.0', DATE_SUB(NOW(), INTERVAL 29 DAY))", 'i', [$usable]);
        dbInsert("INSERT INTO `tblActivityLog` (`logAction`, `logStatus`, `userUID`, `ipAddress`, `createdAt`) VALUES ('admin_restore', 'started', ?, '0.0.0.0', DATE_SUB(NOW(), INTERVAL 31 DAY))", 'i', [$usable]);
        $restores = g2ml_recentAdminRestores();
        assert_same(1, count($restores));
        assert_true(str_starts_with($restores[0]['username'], 'org456'));
    }
    finally
    {
        g2ml_456o_clean();
    }
});

// Test: the written steps.
test('#456 second global administrator: the written database steps in docs/DEPLOYMENT.md work', function () use ($db): void
{
    g2ml_456o_clean();

    // Always clean up.
    try
    {
        $user = g2ml_456o_user('[default]', 'User');
        $text = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/DEPLOYMENT.md');
        assert_true(preg_match('/### Adding a second global administrator.*?```sql\n(.*?)```/s', $text, $found) === 1, 'the steps are written');
        $statements = str_replace('SET @newAdmin = 0;', 'SET @newAdmin = ' . $user . ';', $found[1]);
        assert_true(mysqli_multi_query($db, $statements), mysqli_error($db));

        // Read the result of every statement.
        while (mysqli_more_results($db))
        {
            assert_true(mysqli_next_result($db), mysqli_error($db));
        }

        // The account now counts as a global administrator.
        assert_same('GlobalAdmin', dbSelectOne('SELECT ' . g2ml_effectiveRoleSQL('u') . ' AS `role` FROM `tblUsers` AS `u` WHERE `u`.`userUID` = ?', 'i', [$user])['role']);
        assert_same('GlobalAdmin', getEffectiveRole($user));
    }
    finally
    {
        g2ml_456o_clean();
    }
});
