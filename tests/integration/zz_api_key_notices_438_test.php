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
 * 🧪 Integration tests — telling people about API keys (#438)
 * ============================================================================
 *
 * The real API keys page is loaded in this process, signed in as an invented
 * administrator, and e-mails are caught by the test seam in email.php
 * ($GLOBALS['g2ml_email_send_override']), so nothing is sent.
 *
 * Every value is invented. Helper names start g2ml_438_.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #438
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
    foreach (['DB_HOST' => ['G2ML_TEST_DB_HOST', '127.0.0.1'], 'DB_PORT' => ['G2ML_TEST_DB_PORT', '3306'], 'DB_NAME' => ['G2ML_TEST_DB_NAME', 'mwtools_Go2MyLink'], 'DB_USER' => ['G2ML_TEST_DB_USER', 'root'], 'DB_PASS' => ['G2ML_TEST_DB_PASS', '']] as $g2ml438Constant => [$g2ml438Variable, $g2ml438Default]) // Each setting.
    {
        $g2ml438Value = getenv($g2ml438Variable); // From the environment.

        // Use the default when the variable is empty.
        if ($g2ml438Value === false || $g2ml438Value === '') // Not set.
        {
            $g2ml438Value = $g2ml438Default; // The default.
        }

        // The port is a number.
        if ($g2ml438Constant === 'DB_PORT') // The port...
        {
            $g2ml438Value = (int) $g2ml438Value; // ...is a number.
        }

        define($g2ml438Constant, $g2ml438Value); // Under the site's own name.
    }

    // The character set the site uses.
    define('DB_CHARSET', 'utf8mb4'); // As the site uses.
}

// Load the code under test.
foreach (['db_connect', 'db_query', 'security', 'settings', 'activity_logger', 'email', 'auth', 'org', 'account_types', 'session', 'environment', 'main_site_url', 'user_time', 'pricing', 'entitlements', 'api_auth', 'data_rights', 'admin_account_events'] as $g2ml438Name) // Each file.
{
    require_once dirname(__DIR__, 2) . '/web/_functions/' . $g2ml438Name . '.php'; // Loaded.
}

require_once dirname(__DIR__, 2) . '/web/_includes/accessibility.php'; // The page uses formField().

/**
 * The organisations these tests make: two ordinary ones on a plan with the API.
 */
const G2ML_438_ORG   = 'org438test'; // Invented.
const G2ML_438_OTHER = 'org438other'; // Invented.

/**
 * Make an account.
 *
 * @param  string $role     Stored role.
 * @param  string $org      Organisation handle.
 * @param  array  $changes  Column => value instead of the defaults.
 * @return array{uid: int, email: string, name: string}
 */
function g2ml_438_user(string $role, string $org, array $changes = []): array
{
    $name   = 'kn438' . bin2hex(random_bytes(5)); // A name of its own.
    $values = array_merge(['isActive' => 1, 'isSuspended' => 0], $changes); // The defaults, then the changes.
    $uid    = (int) dbInsert( // The account.
        "INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `role`, `isActive`, `isSuspended`, `emailVerified`, `forcePasswordReset`) VALUES (?, ?, ?, 'not-a-real-hash', ?, ?, ?, 1, 0)", // Its columns.
        'ssssii', // Their types.
        [$org, $name, $name . '@kn438.test', $role, $values['isActive'], $values['isSuspended']] // Their values.
    );
    assert_true($uid > 0, 'account made'); // It exists.

    return ['uid' => $uid, 'email' => $name . '@kn438.test', 'name' => $name]; // For the test.
}

/**
 * Remove everything these tests made.
 *
 * @return void
 */
function g2ml_438_clean(): void
{
    dbDelete("DELETE FROM `tblActivityLog` WHERE `logAction` IN ('api_key_created', 'api_key_revoked')"); // The records.
    dbDelete("DELETE FROM `tblAPIKeys` WHERE `userUID` IN (SELECT `userUID` FROM `tblUsers` WHERE `username` LIKE 'kn438%')"); // The keys.
    dbDelete("DELETE FROM `tblUsers` WHERE `username` LIKE 'kn438%'"); // The accounts.
    dbDelete("DELETE FROM `tblOrganisations` WHERE `orgHandle` IN ('org438test', 'org438other')"); // The organisations.
}

/**
 * Run a test with the two organisations and their people, catching e-mails.
 *
 * @param  callable $work  Given the world.
 * @return void
 */
function g2ml_438_world(callable $work): void
{
    g2ml_438_clean(); // Start empty.

    // The two organisations, on the Enterprise plan, which includes the API.
    foreach ([G2ML_438_ORG, G2ML_438_OTHER] as $handle) // Each.
    {
        assert_true(dbInsert("INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `orgURL`, `tierID`) VALUES (?, ?, 'https://example.com', 'enterprise')", 'ss', [$handle, $handle . ' Ltd']) !== false, 'organisation made'); // Made.
    }

    $world = [ // The people.
        'admin'     => g2ml_438_user('Admin', G2ML_438_ORG), // Acts.
        'second'    => g2ml_438_user('Admin', G2ML_438_ORG), // Also an administrator.
        'member'    => g2ml_438_user('User', G2ML_438_ORG), // Not told.
        'off'       => g2ml_438_user('Admin', G2ML_438_ORG, ['isActive' => 0]), // Switched off: not told.
        'suspended' => g2ml_438_user('Admin', G2ML_438_ORG, ['isSuspended' => 1]), // Suspended: not told.
        'other'     => g2ml_438_user('Admin', G2ML_438_OTHER), // Another organisation: not told.
    ];

    $GLOBALS['g2ml_438_mail'] = []; // Nothing caught yet.
    $GLOBALS['g2ml_438_mail_works'] = true; // The mail system answers.
    $GLOBALS['g2ml_email_send_override'] = function (string $to, string $subject, string $body, string $headers): bool // The test seam.
    {
        // The body is sent "quoted-printable", which breaks long lines: decoded, or a word (or a key) could hide across a break.
        $GLOBALS['g2ml_438_mail'][] = ['to' => $to, 'all' => $subject . "\n" . quoted_printable_decode($body) . "\n" . $headers]; // Caught.

        return (bool) $GLOBALS['g2ml_438_mail_works']; // As asked.
    };

    // Always tidy up.
    try
    {
        $work($world); // The test.
    }
    finally // Whatever happened.
    {
        unset($GLOBALS['g2ml_email_send_override'], $GLOBALS['g2ml_438_mail'], $GLOBALS['g2ml_438_mail_works']); // The seam goes.
        g2ml_438_clean(); // Leave nothing.
    }
}

/**
 * Load the real API keys page signed in as somebody, after sending a form.
 *
 * @param  int    $userUID
 * @param  string $org
 * @param  array  $post    The form's values, without the token.
 * @param  string $token   The token to send; '' makes a new one.
 * @return array{html: string, token: string}
 */
function g2ml_438_page(int $userUID, string $org, array $post, string $token = ''): array
{
    $session = bin2hex(random_bytes(32)); // A sign-in token.
    dbInsert('INSERT INTO `tblUserSessions` (`userUID`, `sessionToken`, `expiresAt`, `isActive`) VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY), 1)', 'is', [$userUID, hash('sha256', $session)]); // Stored as the site stores it.
    $savedSession = $_SESSION; // Kept to put back.
    $savedPost    = $_POST; // The same.
    $savedServer  = $_SERVER; // The same.
    $kept         = []; // Carried from the last load: tokens and remembered results.

    if (isset($GLOBALS['g2ml_438_session'])) // An earlier load in this test.
    {
        $kept = $GLOBALS['g2ml_438_session']; // The same browser.
    }

    $_SESSION = array_merge($kept, ['user_uid' => $userUID, 'session_token' => $session, 'user_role' => 'Admin', 'user_org_handle' => $org]); // Signed in.
    $_SERVER['REQUEST_METHOD'] = 'POST'; // A form sent.

    // Make the token the form would have carried.
    if ($token === '') // None given.
    {
        $formName = 'api_keys_create'; // The create form.

        if ($post['action_type'] === 'revoke_key') // One form for each key.
        {
            $formName = 'revoke_key_' . $post['api_key_uid']; // Its name.
        }

        $token = g2ml_generateCSRFToken($formName); // As the page would.
    }

    $_POST = array_merge($post, ['_csrf_token' => $token]); // The form.

    // Always put everything back.
    try
    {
        ob_start(); // The page prints.
        (static function (): void // Its own variables.
        {
            require dirname(__DIR__, 2) . '/web/Go2My.Link/_admin/public_html/pages/api-keys/index.php'; // The real page.
        })();
        $html = (string) ob_get_clean(); // What it printed.
        g2ml_sendPendingAdminNotices(); // What the front controller does last.
    }
    finally // Whatever happened.
    {
        $GLOBALS['g2ml_438_session'] = $_SESSION; // For a second load.
        $_SESSION = $savedSession; // Put back.
        $_POST    = $savedPost; // The same.
        $_SERVER  = $savedServer; // The same.
        unset($GLOBALS['_g2ml_after_save']); // Nothing redirects here.
    }

    return ['html' => $html, 'token' => $token]; // For the test.
}

/**
 * Create a key through the page and return its number and its plain text.
 *
 * @param  int    $userUID
 * @param  string $org
 * @return array{uid: int, key: string, token: string, html: string}
 */
function g2ml_438_create(int $userUID, string $org = G2ML_438_ORG): array
{
    unset($GLOBALS['g2ml_438_session']); // A new browser.
    $page = g2ml_438_page($userUID, $org, ['action_type' => 'create_key', 'key_name' => 'Build server 438', 'scopes' => ['urls:read', 'urls:write'], 'expires_at' => '2099-01-01', 'date_zone' => 'UTC']); // The form.
    assert_same(1, preg_match('/g2ml_[A-Za-z0-9_-]{8}_[A-Za-z0-9_-]{43}/', $page['html'], $found), 'the page shows the new key: ' . substr(strip_tags($page['html']), 0, 400)); // Shown once.
    $row = dbSelectOne('SELECT `apiKeyUID` FROM `tblAPIKeys` WHERE `apiKey` = ?', 's', [hash('sha256', $found[0])]); // Stored as a fingerprint.

    return ['uid' => (int) $row['apiKeyUID'], 'key' => $found[0], 'token' => $page['token'], 'html' => $page['html']]; // For the test.
}

/**
 * The records of one action, newest last.
 *
 * @param  string $action
 * @return array<int, array<string, mixed>>
 */
function g2ml_438_records(string $action): array
{
    return (array) dbSelect('SELECT *, CAST(`logData` AS CHAR) AS `dataText` FROM `tblActivityLog` WHERE `logAction` = ? ORDER BY `logUID`', 's', [$action]); // Whole rows.
}

/**
 * Who was e-mailed, in order of address.
 *
 * @return array<int, string>
 */
function g2ml_438_sentTo(): array
{
    $to = array_column($GLOBALS['g2ml_438_mail'], 'to'); // Each address.
    sort($to); // A steady order.

    return $to; // The list.
}

/**
 * Fail if the key or its fingerprint appears in any caught e-mail or record.
 *
 * @param  string $key
 * @return void
 */
function g2ml_438_assertNoKey(string $key): void
{
    $rows = (array) dbSelect("SELECT *, CAST(`logData` AS CHAR) AS `dataText` FROM `tblActivityLog` WHERE `logAction` IN ('api_key_created', 'api_key_revoked', 'send_email')", '', []); // The records, e-mail ones too.
    $text = (string) json_encode([$GLOBALS['g2ml_438_mail'], $rows]); // All of it.
    $secret = substr($key, strlen('g2ml_') + 9); // The part after the start of the key.

    assert_false(str_contains($text, $secret), 'The secret part of the key is in an e-mail or a record'); // Never.
    assert_false(str_contains($text, hash('sha256', $key)), 'The fingerprint of the key is in an e-mail or a record'); // Nor this.
}

// Test: making a key writes a record and tells the administrators.
test('#438: a new key is recorded and every active administrator of the organisation is e-mailed once', function (): void
{
    g2ml_438_world(function (array $world): void // The two organisations.
    {
        $made    = g2ml_438_create($world['admin']['uid']); // Through the page.
        $records = g2ml_438_records('api_key_created'); // The record.
        assert_same(1, count($records)); // One.
        assert_same($world['admin']['uid'], (int) $records[0]['userUID']); // Who did it.
        assert_same(G2ML_438_ORG, $records[0]['orgHandle']); // For which organisation.
        $data = json_decode((string) $records[0]['dataText'], true); // Its details.
        $start = 'g2ml_' . substr($made['key'], strlen('g2ml_'), 8); // The start of the key.
        assert_same($made['uid'], (int) $data['apiKeyUID']); // The key's number.
        assert_same($start, $data['keyStart']); // Kept, not blanked by the log's cleaning.
        assert_same('Build server 438', $data['keyName']); // Its name.
        assert_same(['urls:read', 'urls:write'], $data['permissions']); // What it may do.
        assert_same('2099-01-01 23:59:59', $data['expiresAt']); // Until when.

        $expected = [$world['admin']['email'], $world['second']['email']]; // The two active administrators.
        sort($expected); // A steady order.
        assert_same($expected, g2ml_438_sentTo()); // Nobody else, not the other organisation's.

        // Each e-mail says which key and what it may do.
        foreach ($GLOBALS['g2ml_438_mail'] as $mail) // Each.
        {
            foreach (['Build server 438', $start, 'urls:read', 'urls:write', '2099-01-01', G2ML_438_ORG] as $word) // Each fact.
            {
                assert_contains($word, $mail['all']); // Said.
            }

            assert_false(str_contains($mail['all'], 'api_keys.mail'), 'a missing translation shows as its key'); // Words, not names.
        }

        g2ml_438_assertNoKey($made['key']); // Never the key.
    });
});

// Test: a double click makes, records and e-mails once.
test('#438: the create form sent twice makes one record and one e-mail each', function (): void
{
    g2ml_438_world(function (array $world): void // The two organisations.
    {
        $made  = g2ml_438_create($world['admin']['uid']); // The first click.
        $again = g2ml_438_page($world['admin']['uid'], G2ML_438_ORG, ['action_type' => 'create_key', 'key_name' => 'Build server 438', 'scopes' => ['urls:read', 'urls:write'], 'expires_at' => '2099-01-01', 'date_zone' => 'UTC'], $made['token']); // The second.
        assert_contains($made['key'], $again['html']); // The same key again (#291).
        assert_same(1, count(g2ml_438_records('api_key_created'))); // One record.
        assert_same(2, count($GLOBALS['g2ml_438_mail'])); // One each.
    });
});

// Test: withdrawing.
test('#438: withdrawing a key records when and by whom, and tells the administrators once', function (): void
{
    g2ml_438_world(function (array $world): void // The two organisations.
    {
        $made = g2ml_438_create($world['admin']['uid']); // A key.
        $GLOBALS['g2ml_438_mail'] = []; // Only the withdrawal.
        $form = ['action_type' => 'revoke_key', 'api_key_uid' => (string) $made['uid']]; // The row's button.
        g2ml_438_page($world['second']['uid'], G2ML_438_ORG, $form); // By the other administrator.

        $row = dbSelectOne('SELECT `isActive`, `revokedByUserUID`, ABS(TIMESTAMPDIFF(SECOND, `revokedAt`, NOW())) AS `age` FROM `tblAPIKeys` WHERE `apiKeyUID` = ?', 'i', [$made['uid']]); // The key.
        assert_same(0, (int) $row['isActive']); // Withdrawn.
        assert_same($world['second']['uid'], (int) $row['revokedByUserUID']); // By whom.
        assert_true($row['age'] !== null && (int) $row['age'] < 60, 'withdrawn just now'); // When.

        $mine = g2ml_exportAPIKeys(getDB(), $world['admin']['uid']); // The owner's copy of their data.
        assert_true(!empty($mine[0]['revokedAt']), 'the date is in the copy'); // Theirs to know.
        assert_false(array_key_exists('revokedByUserUID', $mine[0]), 'who withdrew it is somebody else'); // Not theirs.

        $records = g2ml_438_records('api_key_revoked'); // The record.
        assert_same(1, count($records)); // One.
        assert_same($world['second']['uid'], (int) $records[0]['userUID']); // Who.
        assert_same(2, count($GLOBALS['g2ml_438_mail'])); // Both administrators.
        assert_contains('Build server 438', $GLOBALS['g2ml_438_mail'][0]['all']); // Which key.
        g2ml_438_assertNoKey($made['key']); // Never the key.

        // A second withdrawal changes nothing and sends nothing.
        dbUpdate("UPDATE `tblAPIKeys` SET `revokedAt` = '2020-01-01 00:00:00' WHERE `apiKeyUID` = ?", 'i', [$made['uid']]); // A date to notice.
        g2ml_438_page($world['admin']['uid'], G2ML_438_ORG, $form); // Again.
        $after = dbSelectOne('SELECT `revokedAt`, `revokedByUserUID` FROM `tblAPIKeys` WHERE `apiKeyUID` = ?', 'i', [$made['uid']]); // The key.
        assert_same('2020-01-01 00:00:00', $after['revokedAt']); // The date stands.
        assert_same($world['second']['uid'], (int) $after['revokedByUserUID']); // And the person.
        assert_same(1, count(g2ml_438_records('api_key_revoked'))); // No new record.
        assert_same(2, count($GLOBALS['g2ml_438_mail'])); // No new e-mail.

        // Another organisation cannot withdraw it, and nobody hears of a try.
        assert_false(g2ml_apiRevokeKey($made['uid'], G2ML_438_OTHER, $world['other']['uid'])); // Refused.
    });
});

// Test: the shared organisation.
test('#438: in the shared [default] organisation only the key\'s owner is told', function (): void
{
    g2ml_438_world(function (array $world): void // The two organisations.
    {
        $owner    = g2ml_438_user('Admin', '[default]'); // The key's owner.
        $stranger = g2ml_438_user('Admin', '[default]'); // Shares the organisation, and no more.
        $key      = (int) dbInsert("INSERT INTO `tblAPIKeys` (`userUID`, `orgHandle`, `apiKey`, `apiKeyPrefix`, `keyName`, `permissions`) VALUES (?, '[default]', ?, 'kn438def', 'Shared 438', '[\"urls:read\"]')", 'is', [$owner['uid'], hash('sha256', 'invented-438')]); // Their key.
        assert_true($key > 0); // Made.

        g2ml_apiKeyTell('created', $key, '[default]', $owner['uid']); // As the page does.
        g2ml_sendPendingAdminNotices(); // Sent.

        assert_same([$owner['email']], g2ml_438_sentTo()); // Only the owner.
        assert_false(str_contains($GLOBALS['g2ml_438_mail'][0]['all'], $stranger['name'])); // No stranger named.
        assert_contains('Shared 438', $GLOBALS['g2ml_438_mail'][0]['all']); // Which key.
    });
});

// Test: a mail fault never undoes anything.
test('#438: a mail system that refuses or throws does not stop a key being made or withdrawn', function (): void
{
    g2ml_438_world(function (array $world): void // The two organisations.
    {
        $GLOBALS['g2ml_438_mail_works'] = false; // Refuses.
        $made = g2ml_438_create($world['admin']['uid']); // Still made.
        $GLOBALS['g2ml_email_send_override'] = function (): bool // Now it breaks outright.
        {
            throw new RuntimeException('no mail today'); // As a fault would.
        };
        g2ml_438_page($world['admin']['uid'], G2ML_438_ORG, ['action_type' => 'revoke_key', 'api_key_uid' => (string) $made['uid']]); // Withdraw.

        assert_same(0, (int) dbSelectOne('SELECT `isActive` FROM `tblAPIKeys` WHERE `apiKeyUID` = ?', 'i', [$made['uid']])['isActive']); // Withdrawn.
        assert_same(1, count(g2ml_438_records('api_key_revoked'))); // And recorded.
    });
});

// Test: before migration 066.
test('#438: without migration 066 a key can still be withdrawn, recorded and told', function () use ($db): void
{
    g2ml_438_world(function (array $world) use ($db): void // The two organisations.
    {
        $made = g2ml_438_create($world['admin']['uid']); // A key.
        $GLOBALS['g2ml_438_mail'] = []; // Only the withdrawal.

        // Take the two columns away, as on a database not yet brought up to date.
        assert_true(mysqli_query($db, 'ALTER TABLE `tblAPIKeys` DROP FOREIGN KEY `FK_apikey_revoked_by`') === true, mysqli_error($db)); // The link first.
        assert_true(mysqli_query($db, 'ALTER TABLE `tblAPIKeys` DROP INDEX `IDX_api_key_revoked_by`, DROP COLUMN `revokedByUserUID`, DROP COLUMN `revokedAt`') === true, mysqli_error($db)); // Then the columns.

        // Always put them back.
        try
        {
            g2ml_438_page($world['admin']['uid'], G2ML_438_ORG, ['action_type' => 'revoke_key', 'api_key_uid' => (string) $made['uid']]); // Withdraw.
            assert_same(0, (int) dbSelectOne('SELECT `isActive` FROM `tblAPIKeys` WHERE `apiKeyUID` = ?', 'i', [$made['uid']])['isActive']); // Withdrawn.
            assert_same(1, count(g2ml_438_records('api_key_revoked'))); // Recorded.
            assert_same(2, count($GLOBALS['g2ml_438_mail'])); // Told.
        }
        finally // Whatever happened.
        {
            g2ml_438_restoreColumns($db); // As the migration makes them.
        }
    });
});

/**
 * Put the columns of migration 066 back by running the migration file.
 *
 * @param  mysqli $db
 * @return void
 */
function g2ml_438_restoreColumns(mysqli $db): void
{
    require_once dirname(__DIR__) . '/install_support.php'; // The statement splitter.
    $text = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/migrations/066_api_key_withdrawal.sql'); // The file.

    // Each statement in turn.
    foreach (g2ml_test_splitSql($text) as $statement) // One at a time.
    {
        // The file names the live database; the test one is already selected.
        if (preg_match('/^\s*USE\s/i', $statement) === 1) // That line.
        {
            continue; // Skipped.
        }

        assert_true(mysqli_query($db, $statement) !== false, mysqli_error($db)); // Run.
    }
}

// Test: account erasure.
test('#438: erasing an account sets the withdrawal date on a kept key and takes its name out of the records', function (): void
{
    g2ml_438_world(function (array $world): void // The two organisations.
    {
        $made      = g2ml_438_create($world['admin']['uid']); // Their key, in an organisation that carries on.
        $withdrawn = g2ml_438_create($world['admin']['uid']); // One already withdrawn...
        dbUpdate("UPDATE `tblAPIKeys` SET `isActive` = 0, `revokedAt` = '2020-01-01 00:00:00' WHERE `apiKeyUID` = ?", 'i', [$withdrawn['uid']]); // ...long ago.

        // The site's own connection, which works in UTC whatever zone the database server is in.
        g2ml_eraseAPIKeys(getDB(), $world['admin']['uid']); // As account erasure does.

        $row = dbSelectOne('SELECT `isActive`, `revokedByUserUID`, ABS(TIMESTAMPDIFF(SECOND, `revokedAt`, NOW())) AS `age` FROM `tblAPIKeys` WHERE `apiKeyUID` = ?', 'i', [$made['uid']]); // The kept key.
        assert_same(0, (int) $row['isActive']); // Switched off.
        assert_true($row['age'] !== null && (int) $row['age'] < 60, 'dated now'); // Dated.
        assert_same('2020-01-01 00:00:00', dbSelectOne('SELECT `revokedAt` FROM `tblAPIKeys` WHERE `apiKeyUID` = ?', 'i', [$withdrawn['uid']])['revokedAt']); // The old date stands.

        // The records stay; only the name goes.
        $records = g2ml_438_records('api_key_created'); // Both.
        assert_same(2, count($records)); // Kept.

        foreach ($records as $record) // Each.
        {
            assert_false(str_contains((string) $record['dataText'], 'Build server 438'), 'the key name is still in a record'); // Gone.
            assert_contains('g2ml_', (string) $record['dataText']); // The rest stays.
        }
    });
});

// ----------------------------------------------------------------------------
// Review fixes: the hourly cap, names with line breaks, and '[default]'.
// ----------------------------------------------------------------------------

/**
 * Make a key row directly, without the page.
 *
 * @param  int    $userUID  Owner.
 * @param  string $org      Organisation handle.
 * @param  string $name     Key name.
 * @return int              The key's number.
 */
function g2ml_438_key(int $userUID, string $org, string $name = 'Capped 438'): int
{
    $prefix = substr(bin2hex(random_bytes(8)), 0, 8); // A start of its own.
    $uid    = (int) dbInsert("INSERT INTO `tblAPIKeys` (`userUID`, `orgHandle`, `apiKey`, `apiKeyPrefix`, `keyName`, `permissions`) VALUES (?, ?, ?, ?, ?, '[\"urls:read\"]')", 'issss', [$userUID, $org, hash('sha256', random_bytes(16)), $prefix, $name]); // The row.
    assert_true($uid > 0, 'key made'); // It exists.

    return $uid; // For the test.
}

/**
 * Hold the database's clock at half past an hour, so a test of the hourly cap
 * cannot run across the turn of an hour.
 *
 * @param  int $hoursOn  Hours after the present one.
 * @return string        When that hour ends, as the e-mail should say it.
 */
function g2ml_438_clock(int $hoursOn = 0): string
{
    $moment = (int) (floor(time() / 3600) * 3600) + 1800 + ($hoursOn * 3600); // Half past.
    assert_true(mysqli_query(getDB(), 'SET `timestamp` = ' . $moment) === true); // Held there.

    return 'until ' . gmdate('H:00', $moment + 1800) . ' (UTC)'; // The next full hour.
}

/**
 * Tell people about one more key, send what is waiting, and say what was sent.
 *
 * @param  string $event  'created' or 'revoked'.
 * @param  int    $owner  The key's owner, who also acts.
 * @param  string $org    Organisation handle.
 * @return array<int, array{to: string, all: string}>
 */
function g2ml_438_tellOne(string $event, int $owner, string $org): array
{
    $GLOBALS['g2ml_438_mail'] = []; // Only this one.
    g2ml_apiKeyTell($event, g2ml_438_key($owner, $org), $org, $owner); // As the page does.
    g2ml_sendPendingAdminNotices(); // Sent.

    return $GLOBALS['g2ml_438_mail']; // What went.
}

// Test: the hourly cap on an organisation.
test('#438: an organisation is e-mailed about at most 20 new keys and 20 withdrawals an hour, and every one is recorded', function (): void
{
    g2ml_438_world(function (array $world): void // The two organisations.
    {
        // Always let the clock go again.
        try
        {
            $until = g2ml_438_clock(); // Half past.

            // Both events, counted apart.
            foreach (['created' => 'api_key_created', 'revoked' => 'api_key_revoked'] as $event => $action) // Each.
            {
                // Twenty-two in one hour.
                for ($number = 1; $number <= 22; $number++) // Each one.
                {
                    $mail = g2ml_438_tellOne($event, $world['admin']['uid'], G2ML_438_ORG); // One more.

                    if ($number > 20) // Over the cap.
                    {
                        assert_same(0, count($mail), $event . ' ' . $number . ' was e-mailed'); // Nothing.
                        continue; // Next.
                    }

                    assert_same(2, count($mail), $event . ' ' . $number . ' was not e-mailed'); // Both administrators.
                    $last = str_contains($mail[0]['all'], $until); // The closing words, with the exact end time.
                    assert_same($number === 20, $last, $event . ' ' . $number . ': closing words'); // Only on the last.

                    if ($last) // It also says where to look.
                    {
                        assert_contains('check the API keys page', $mail[0]['all']); // Said.
                    }
                }

                assert_same(22, count(g2ml_438_records($action))); // Every one recorded.
            }

            assert_same(1, count(g2ml_438_tellOne('created', $world['other']['uid'], G2ML_438_OTHER))); // Another organisation is not affected.

            g2ml_438_clock(1); // The next hour.
            assert_same(2, count(g2ml_438_tellOne('created', $world['admin']['uid'], G2ML_438_ORG))); // E-mailed again.
        }
        finally // Whatever happened.
        {
            mysqli_query(getDB(), 'SET `timestamp` = DEFAULT'); // The real clock.
        }
    });
});

// Test: a record that cannot be written must not cost the e-mail as well.
test('#438: when the security record cannot be written the e-mail is sent, capped or not, without the closing words', function () use ($db): void
{
    g2ml_438_world(function (array $world) use ($db): void // The two organisations.
    {
        // Refuses new records about API keys, while the old ones can still be counted.
        $block = "CREATE TRIGGER `g2ml438_block` BEFORE INSERT ON `tblActivityLog` FOR EACH ROW IF NEW.`logAction` IN ('api_key_created', 'api_key_revoked') THEN SIGNAL SQLSTATE '45000'; END IF"; // One statement.

        // Always take the block away and let the clock go again.
        try
        {
            $until = g2ml_438_clock(); // Half past.

            // Nineteen recorded, so the next would be the twentieth.
            for ($number = 1; $number <= 19; $number++) // Each one.
            {
                g2ml_438_tellOne('created', $world['admin']['uid'], G2ML_438_ORG); // Recorded and sent.
            }

            // At the last place, then past it.
            foreach ([19, 20] as $recorded) // How many records stand.
            {
                assert_true(mysqli_query($db, $block) === true, mysqli_error($db)); // Records now fail.
                $mail = g2ml_438_tellOne('created', $world['admin']['uid'], G2ML_438_ORG); // One more.
                assert_true(mysqli_query($db, 'DROP TRIGGER `g2ml438_block`') === true, mysqli_error($db)); // Records work again.
                assert_same($recorded, count(g2ml_438_records('api_key_created'))); // It was not recorded.
                assert_same(2, count($mail), 'after ' . $recorded . ' records, not e-mailed'); // Still told.
                assert_false(str_contains($mail[0]['all'], $until), 'after ' . $recorded . ' records, closing words'); // Not the last one.

                // The twentieth that is recorded closes the hour, as usual.
                if ($recorded === 19) // Once.
                {
                    $last = g2ml_438_tellOne('created', $world['admin']['uid'], G2ML_438_ORG); // Recorded.
                    assert_contains($until, $last[0]['all']); // Says so.
                }
            }
        }
        finally // Whatever happened.
        {
            mysqli_query($db, 'DROP TRIGGER IF EXISTS `g2ml438_block`'); // No block left behind.
            mysqli_query(getDB(), 'SET `timestamp` = DEFAULT'); // The real clock.
        }
    });
});

// Test: the cap in the shared organisation is each owner's own.
test('#438: in the shared [default] organisation the hourly cap is counted for each owner', function (): void
{
    g2ml_438_world(function (array $world): void // The two organisations.
    {
        $first  = g2ml_438_user('User', '[default]'); // One person.
        $second = g2ml_438_user('User', '[default]'); // Another.

        // Always let the clock go again.
        try
        {
            g2ml_438_clock(); // Half past.

            // The first person uses their twenty.
            for ($number = 1; $number <= 20; $number++) // Each one.
            {
                assert_same(1, count(g2ml_438_tellOne('created', $first['uid'], '[default]'))); // Only them.
            }

            assert_same(0, count(g2ml_438_tellOne('created', $first['uid'], '[default]'))); // Capped.
            assert_same(1, count(g2ml_438_tellOne('created', $second['uid'], '[default]'))); // The other is not.
        }
        finally // Whatever happened.
        {
            mysqli_query(getDB(), 'SET `timestamp` = DEFAULT'); // The real clock.
        }
    });
});

// Test: a count that cannot be taken never stops an e-mail or the change.
test('#438: when the activity log cannot be read the e-mail is still sent and the key still withdrawn', function () use ($db): void
{
    g2ml_438_world(function (array $world) use ($db): void // The two organisations.
    {
        $made = g2ml_438_create($world['admin']['uid']); // A key.
        $GLOBALS['g2ml_438_mail'] = []; // Only the withdrawal.
        assert_true(mysqli_query($db, 'RENAME TABLE `tblActivityLog` TO `tblActivityLog438`') === true, mysqli_error($db)); // Out of reach.

        // Always put it back.
        try
        {
            g2ml_438_page($world['admin']['uid'], G2ML_438_ORG, ['action_type' => 'revoke_key', 'api_key_uid' => (string) $made['uid']]); // Withdraw.

            // The page's record failed too, so no count was tried. Now say the record was written: the count is tried, fails, and must not stop the e-mail.
            $pageMail = $GLOBALS['g2ml_438_mail']; // What the page sent.
            $GLOBALS['g2ml_438_mail'] = []; // Only the direct call.
            g2ml_apiKeyEmailNotice('revoked', g2ml_apiKeyNoticeFacts(g2ml_438_key($world['admin']['uid'], G2ML_438_ORG, 'Uncountable'), G2ML_438_ORG), $world['admin']['uid'], true); // Record said to stand.
            g2ml_sendPendingAdminNotices(); // Sent.
            assert_same(2, count($GLOBALS['g2ml_438_mail'])); // Still told.
            $GLOBALS['g2ml_438_mail'] = $pageMail; // Back to the page's own.
        }
        finally // Whatever happened.
        {
            assert_true(mysqli_query($db, 'RENAME TABLE `tblActivityLog438` TO `tblActivityLog`') === true, mysqli_error($db)); // Back.
        }

        assert_same(0, (int) dbSelectOne('SELECT `isActive` FROM `tblAPIKeys` WHERE `apiKeyUID` = ?', 'i', [$made['uid']])['isActive']); // Withdrawn.
        assert_same(2, count($GLOBALS['g2ml_438_mail'])); // Told.
    });
});

// Test: a key name cannot add lines to the e-mail.
test('#438: line breaks and control characters in a key name become one space in the e-mail', function (): void
{
    g2ml_438_world(function (array $world): void // The two organisations.
    {
        $name = "Evil\r\n\r\nSigned: us\t\x07now\u{2028}here\u{0085}end"; // Breaks, a tab, a bell and two Unicode line ends.
        g2ml_apiKeyTell('created', g2ml_438_key($world['admin']['uid'], G2ML_438_ORG, $name), G2ML_438_ORG, $world['admin']['uid']); // As the page does.
        g2ml_sendPendingAdminNotices(); // Sent.

        assert_contains('Name: Evil Signed: us now here end', $GLOBALS['g2ml_438_mail'][0]['all']); // On one line.
    });
});

// Test: the database decides what '[default]' is.
test('#438: a handle the database treats as [default] gets the shared-organisation rule', function (): void
{
    g2ml_438_world(function (array $world): void // The two organisations.
    {
        $owner = g2ml_438_user('Admin', '[default]'); // The key's owner.
        g2ml_438_user('Admin', '[default]'); // A stranger, who must hear nothing.

        // Spellings the database counts as the same.
        foreach (['[default] ', '[DEFAULT]', "[d\u{00e9}fault]"] as $spelling) // Each.
        {
            $mail = g2ml_438_tellOne('created', $owner['uid'], $spelling); // Told under that spelling.

            assert_same([$owner['email']], array_column($mail, 'to'), 'spelling ' . json_encode($spelling)); // Only the owner.
            assert_contains('on your account', $mail[0]['all']); // Worded for one person.
        }
    });
});
