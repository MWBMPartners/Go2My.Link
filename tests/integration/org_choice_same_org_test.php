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
 * 🧪 Integration tests — #379 an organisation answer is used only for the
 *    organisation it was given about
 * ============================================================================
 *
 * The person who asks for their account to be erased, and is the only member
 * of an organisation, is asked whether its details are removed or kept
 * (D-031), on the Delete Account page or later by e-mail (D-040, D-047).
 * Before #379 neither the saved answer nor the e-mailed question said WHICH
 * organisation it was about, so the erasure applied it to whatever
 * organisation the person belonged to at the time: somebody who said
 * "remove" about one organisation and then moved to another lost the second
 * one's details without ever being asked.
 *
 * These cases drive the real functions in web/_functions/data_rights.php
 * against a real database: the request, the erasure, the e-mailed question,
 * the one-off answer link, the deadline, the breach response's cancelling of
 * links, the data download, answers saved before migration 059 recorded the
 * organisation, and a database the migration has not reached yet.
 *
 * Every case makes its own uniquely-named rows and removes them again.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #379
 * ============================================================================
 */

declare(strict_types=1);

// $db is the connected mysqli that run_integration.php provides.
if (!isset($db) || !($db instanceof mysqli))
{
    // Without a database there is nothing to test.
    return;
}

// Point the application's own database layer (getDB) at the same server.
// Each constant is guarded so this file works beside its siblings.
$g2mlOc379Settings = [
    'DB_HOST' => ['G2ML_TEST_DB_HOST', '127.0.0.1'], // Server.
    'DB_USER' => ['G2ML_TEST_DB_USER', 'root'], // Account.
    'DB_NAME' => ['G2ML_TEST_DB_NAME', 'mwtools_Go2MyLink'], // Database.
];

// One constant at a time.
foreach ($g2mlOc379Settings as $g2mlOc379Constant => $g2mlOc379Source)
{
    // Only when a sibling has not set it already.
    if (!defined($g2mlOc379Constant))
    {
        // The value from the environment.
        $g2mlOc379Value = getenv($g2mlOc379Source[0]);

        // Unset or empty: the default.
        if ($g2mlOc379Value === false || $g2mlOc379Value === '')
        {
            // Use the default.
            $g2mlOc379Value = $g2mlOc379Source[1];
        }

        // Set it.
        define($g2mlOc379Constant, $g2mlOc379Value);
    }
}

// The port, as a number.
if (!defined('DB_PORT'))
{
    // From the environment.
    $g2mlOc379Port = getenv('G2ML_TEST_DB_PORT');

    // Unset or empty: the usual port.
    if ($g2mlOc379Port === false || $g2mlOc379Port === '')
    {
        // The usual port.
        $g2mlOc379Port = '3306';
    }

    // Set it.
    define('DB_PORT', (int) $g2mlOc379Port);
}

// The password, which may be empty.
if (!defined('DB_PASS'))
{
    // From the environment.
    $g2mlOc379Pass = getenv('G2ML_TEST_DB_PASS');

    // Unset: empty.
    if ($g2mlOc379Pass === false)
    {
        // Empty.
        $g2mlOc379Pass = '';
    }

    // Set it.
    define('DB_PASS', $g2mlOc379Pass);
}

// The character set.
if (!defined('DB_CHARSET'))
{
    // As the site uses.
    define('DB_CHARSET', 'utf8mb4');
}

// Data download files go under G2ML_UPLOADS; the repository is read-only in
// the test container, so the system's temporary folder is used.
if (!defined('G2ML_UPLOADS'))
{
    // A folder of its own.
    $g2mlOc379Uploads = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml_it_uploads';

    // Made once.
    if (!is_dir($g2mlOc379Uploads))
    {
        // With its parents.
        mkdir($g2mlOc379Uploads, 0750, true);
    }

    // Set it.
    define('G2ML_UPLOADS', $g2mlOc379Uploads);
}

// The functions under test and the ones they need.
$g2mlOc379Functions = dirname(__DIR__, 2) . '/web/_functions';

require_once $g2mlOc379Functions . '/db_connect.php'; // getDB().
require_once $g2mlOc379Functions . '/db_query.php'; // dbSelect() and friends.
require_once $g2mlOc379Functions . '/security.php'; // Hashing helpers.
require_once $g2mlOc379Functions . '/settings.php'; // getSetting().
require_once $g2mlOc379Functions . '/activity_logger.php'; // logActivity().
require_once $g2mlOc379Functions . '/error_handler.php'; // g2ml_serverLog().
require_once $g2mlOc379Functions . '/data_rights.php'; // The code under test.
require_once $g2mlOc379Functions . '/session.php'; // Used by the erasure.
require_once $g2mlOc379Functions . '/cron.php'; // The retention job.
require_once $g2mlOc379Functions . '/auth.php'; // getCurrentUser().
require_once $g2mlOc379Functions . '/account_types.php'; // Used when joining.
require_once $g2mlOc379Functions . '/org.php'; // acceptInvitation().

// ----------------------------------------------------------------------------
// Helpers (prepared statements throughout).
// ----------------------------------------------------------------------------

/**
 * Run one prepared statement and return the new row's number.
 *
 * @param  mysqli            $db
 * @param  string            $sql
 * @param  array<int, mixed> $params
 * @return int
 */
function g2ml_oc379_run(mysqli $db, string $sql, array $params = []): int
{
    // Prepare it.
    $statement = mysqli_prepare($db, $sql);

    // Refused.
    if ($statement === false)
    {
        // Stop the case.
        throw new RuntimeException('Prepare failed: ' . mysqli_error($db));
    }

    // Run it with the values.
    if (mysqli_stmt_execute($statement, $params) === false)
    {
        // Stop the case.
        throw new RuntimeException('Execute failed: ' . mysqli_stmt_error($statement));
    }

    // The new row's number, if any.
    $insertID = (int) mysqli_stmt_insert_id($statement);
    // Release it.
    mysqli_stmt_close($statement);

    // Hand it back.
    return $insertID;
}

/**
 * Fetch one row, or null.
 *
 * @param  mysqli            $db
 * @param  string            $sql
 * @param  array<int, mixed> $params
 * @return array<string, mixed>|null
 */
function g2ml_oc379_row(mysqli $db, string $sql, array $params = []): ?array
{
    // Prepare it.
    $statement = mysqli_prepare($db, $sql);

    // Refused, or failed.
    if ($statement === false || mysqli_stmt_execute($statement, $params) === false)
    {
        // Stop the case.
        throw new RuntimeException('Query failed: ' . mysqli_error($db));
    }

    // The first row.
    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($statement));
    // Release it.
    mysqli_stmt_close($statement);

    // Hand it back.
    return $row;
}

/**
 * Insert a row from column => value pairs. Column names come only from this
 * file.
 *
 * @param  mysqli               $db
 * @param  string               $table
 * @param  array<string, mixed> $values
 * @return int
 */
function g2ml_oc379_insert(mysqli $db, string $table, array $values): int
{
    // The quoted column names.
    $columns = [];

    // One at a time.
    foreach (array_keys($values) as $column)
    {
        // Backticked.
        $columns[] = '`' . $column . '`';
    }

    // One placeholder per value.
    $sql = 'INSERT INTO `' . $table . '` (' . implode(', ', $columns) . ') VALUES ('
        . implode(', ', array_fill(0, count($values), '?')) . ')';

    // Run it.
    return g2ml_oc379_run($db, $sql, array_values($values));
}

/**
 * A fresh set of names for one case.
 *
 * @return array{marker: string, users: array<int, int>, orgs: array<int, string>}
 */
function g2ml_oc379_world(): array
{
    // A random marker keeps cases apart.
    return ['marker' => 'oc' . bin2hex(random_bytes(5)), 'users' => [], 'orgs' => []];
}

/**
 * An organisation with details that a removal would clear.
 *
 * @param  mysqli $db
 * @param  array  $world
 * @param  string $name   Its name.
 * @return string         Its handle.
 */
function g2ml_oc379_org(mysqli $db, array &$world, string $name): string
{
    // A handle of its own.
    $orgHandle = $world['marker'] . 'o' . count($world['orgs']);

    // The organisation, with details.
    g2ml_oc379_insert($db, 'tblOrganisations', [
        'orgHandle'      => $orgHandle,
        'orgName'        => $name,
        'orgDescription' => 'About ' . $name,
        'tierID'         => 'free',
        'isActive'       => 1,
    ]);
    // Remembered for clean-up.
    $world['orgs'][] = $orgHandle;

    // Hand it back.
    return $orgHandle;
}

/**
 * An active account in an organisation.
 *
 * @param  mysqli $db
 * @param  array  $world
 * @param  string $suffix     Makes the names unique.
 * @param  string $orgHandle  Its organisation.
 * @return int                Its number.
 */
function g2ml_oc379_user(mysqli $db, array &$world, string $suffix, string $orgHandle = '[default]'): int
{
    // The account.
    $userUID = g2ml_oc379_insert($db, 'tblUsers', [
        'orgHandle'    => $orgHandle,
        'username'     => $world['marker'] . $suffix,
        'email'        => $world['marker'] . $suffix . '@orgchoice379.test',
        'passwordHash' => 'hash-' . $suffix,
        'firstName'    => 'First' . $suffix,
        'lastName'     => 'Last' . $suffix,
        'isActive'     => 1,
    ]);
    // Remembered for clean-up.
    $world['users'][] = $userUID;

    // Hand it back.
    return $userUID;
}

/**
 * A person who is the only member of organisation "First Org", a second
 * organisation "Second Org" with nobody in it, and a staff account to carry
 * out the erasure.
 *
 * @param  mysqli $db
 * @param  array  $world
 * @return array{person: int, actor: int, first: string, second: string}
 */
function g2ml_oc379_setup(mysqli $db, array &$world): array
{
    // The organisation the person starts in.
    $first = g2ml_oc379_org($db, $world, 'First Org');
    // The one they may move to.
    $second = g2ml_oc379_org($db, $world, 'Second Org');
    // The person.
    $person = g2ml_oc379_user($db, $world, 'p', $first);
    // The staff account.
    $actor = g2ml_oc379_user($db, $world, 'a');

    // Hand them back.
    return ['person' => $person, 'actor' => $actor, 'first' => $first, 'second' => $second];
}

/**
 * Move a person into another organisation.
 *
 * @param  mysqli $db
 * @param  int    $userUID
 * @param  string $orgHandle
 * @return void
 */
function g2ml_oc379_move(mysqli $db, int $userUID, string $orgHandle): void
{
    // The person's organisation changes.
    g2ml_oc379_run($db, 'UPDATE `tblUsers` SET `orgHandle` = ? WHERE `userUID` = ?', [$orgHandle, $userUID]);
}

/**
 * An organisation's name now ("[DELETED]" once its details are removed).
 *
 * @param  mysqli $db
 * @param  string $orgHandle
 * @return string
 */
function g2ml_oc379_name(mysqli $db, string $orgHandle): string
{
    // Its row.
    $row = g2ml_oc379_row($db, 'SELECT `orgName` FROM `tblOrganisations` WHERE `orgHandle` = ?', [$orgHandle]);

    // The name.
    return (string) $row['orgName'];
}

/**
 * The organisation columns of a deletion request.
 *
 * @param  mysqli $db
 * @param  int    $requestUID
 * @return array<string, mixed>
 */
function g2ml_oc379_request(mysqli $db, int $requestUID): array
{
    // The row.
    $row = g2ml_oc379_row(
        $db,
        'SELECT `status`, `orgChoice`, `orgChoiceOrgHandle`, `orgChoiceAskedAt`, `orgChoiceAnsweredAt`, `orgChoiceLeftOrgs`, `orgChoiceTokenHash`, `orgChoiceDeadline`, `orgChoiceSendFailedAt`
         FROM `tblDataDeletionRequests` WHERE `requestUID` = ?',
        [$requestUID]
    );

    // A missing row is a fault in the case.
    if ($row === null)
    {
        // Stop the case.
        throw new RuntimeException('No request ' . $requestUID);
    }

    // Hand it back.
    return $row;
}

/**
 * Stand in for the mail system. Every e-mail is kept in
 * $GLOBALS['g2ml_oc379_mail']; $works says whether sending succeeds.
 *
 * @param  bool $works
 * @return void
 */
function g2ml_oc379_mailer(bool $works): void
{
    // Nothing sent yet.
    $GLOBALS['g2ml_oc379_mail'] = [];
    // The stand-in (see g2ml_orgChoiceSendQuestion()).
    $GLOBALS['g2ml_orgChoiceMailer'] = function (string $email, string $subject, array $data) use ($works): bool
    {
        // Kept for the checks.
        $GLOBALS['g2ml_oc379_mail'][] = ['email' => $email, 'data' => $data];

        // Sent, or refused.
        return $works;
    };
}

/**
 * The token in the last e-mailed link.
 *
 * @return string
 */
function g2ml_oc379_mailed_token(): string
{
    // The last e-mail.
    $mail = end($GLOBALS['g2ml_oc379_mail']);
    // The query part of its link.
    parse_str((string) parse_url($mail['data']['answerURL'], PHP_URL_QUERY), $query);

    // The token.
    return (string) $query['token'];
}

/**
 * Put a waiting e-mailed question on a request, with a token the test knows.
 *
 * @param  mysqli      $db
 * @param  int         $requestUID
 * @param  string|null $orgHandle  The organisation it is about; null as before migration 059.
 * @param  int         $days       Days until its deadline (negative: already past).
 * @return string                  The token.
 */
function g2ml_oc379_question(mysqli $db, int $requestUID, ?string $orgHandle, int $days = 30): string
{
    // A token like the real ones.
    $token = bin2hex(random_bytes(32));

    // Only its fingerprint is stored.
    g2ml_oc379_run(
        $db,
        'UPDATE `tblDataDeletionRequests`
         SET `orgChoice` = NULL, `orgChoiceTokenHash` = ?, `orgChoiceDeadline` = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? DAY), `orgChoiceOrgHandle` = ?,
             `orgChoiceAskedAt` = IF(? IS NULL, NULL, DATE_SUB(NOW(), INTERVAL 1 MINUTE))
         WHERE `requestUID` = ?',
        [hash('sha256', $token), $days, $orgHandle, $orgHandle, $requestUID]
    );

    // Hand it back.
    return $token;
}

/**
 * The handles in a request's list of left organisations (D-113).
 *
 * @param  mysqli $db
 * @param  int    $requestUID
 * @return array<int, string>
 */
function g2ml_oc379_left_handles(mysqli $db, int $requestUID): array
{
    // The handles.
    $handles = [];

    // From the stored list.
    foreach (g2ml_orgChoiceLeftList(g2ml_oc379_request($db, $requestUID)['orgChoiceLeftOrgs']) as $entry)
    {
        // Each one.
        $handles[] = $entry['orgHandle'];
    }

    // Hand them back.
    return $handles;
}

/**
 * Sign an account in for this process, as a page would see it.
 *
 * @param  mysqli $db
 * @param  int    $userUID
 * @param  string $email
 * @return void
 */
function g2ml_oc379_sign_in(mysqli $db, int $userUID, string $email): void
{
    // A confirmed address is needed to be signed in.
    g2ml_oc379_run($db, 'UPDATE `tblUsers` SET `emailVerified` = 1 WHERE `userUID` = ?', [$userUID]);
    // A sign-in row, as the sign-in tests make them.
    $token = bin2hex(random_bytes(32));
    g2ml_oc379_run(
        $db,
        "INSERT INTO `tblUserSessions` (`userUID`, `sessionToken`, `expiresAt`, `isActive`, `copyName`, `staysSignedIn`) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR), 1, 'production', 0)",
        [$userUID, hash('sha256', $token)]
    );
    // The session the page would have.
    $_SESSION = ['user_uid' => $userUID, 'session_token' => $token, 'user_role' => 'User', 'user_org_handle' => '[default]', 'user_email' => $email, 'email_verified' => 1];
}

/**
 * An invitation into an organisation, returning its secret.
 *
 * @param  mysqli $db
 * @param  string $orgHandle
 * @param  string $email
 * @param  int    $inviter
 * @return string
 */
function g2ml_oc379_invite(mysqli $db, string $orgHandle, string $email, int $inviter): string
{
    // The secret.
    $token = bin2hex(random_bytes(32));
    // Stored by its fingerprint.
    g2ml_oc379_insert($db, 'tblOrgInvitations', [
        'orgHandle' => $orgHandle, 'email' => $email, 'role' => 'User', 'invitationToken' => hash('sha256', $token),
        'invitedByUserUID' => $inviter, 'status' => 'pending', 'expiresAt' => gmdate('Y-m-d H:i:s', time() + 86400),
    ]);

    // Hand it back.
    return $token;
}

/**
 * How many kept security records say a left organisation was removed for a
 * request (D-113). They are deleted afterwards by the clean-up.
 *
 * @param  mysqli $db
 * @param  int    $requestUID
 * @return int
 */
function g2ml_oc379_left_records(mysqli $db, int $requestUID): int
{
    // Counted by the request number in the record.
    $row = g2ml_oc379_row(
        $db,
        "SELECT COUNT(*) AS `n` FROM `tblActivityLog` WHERE `logAction` = 'org_choice_left_removed' AND JSON_UNQUOTE(JSON_EXTRACT(`logData`, '$.requestUID')) = ?",
        [$requestUID]
    );

    // The number.
    return (int) $row['n'];
}

/**
 * Remove everything a case made.
 *
 * @param  mysqli $db
 * @param  array  $world
 * @return void
 */
function g2ml_oc379_cleanup(mysqli $db, array $world): void
{
    // The mail stand-in goes.
    unset($GLOBALS['g2ml_orgChoiceMailer']);

    // Each account's rows.
    foreach ($world['users'] as $userUID)
    {
        // Their log rows.
        g2ml_oc379_run($db, 'DELETE FROM `tblActivityLog` WHERE `userUID` = ?', [$userUID]);
        // Their sign-ins and account types.
        g2ml_oc379_run($db, 'DELETE FROM `tblUserSessions` WHERE `userUID` = ?', [$userUID]);
        g2ml_oc379_run($db, 'DELETE FROM `tblUserAccountTypes` WHERE `userUID` = ?', [$userUID]);
        // The records written about their requests.
        g2ml_oc379_run(
            $db,
            "DELETE `l` FROM `tblActivityLog` AS `l` INNER JOIN `tblDataDeletionRequests` AS `r` ON `r`.`requestUID` = CAST(JSON_UNQUOTE(JSON_EXTRACT(`l`.`logData`, '$.requestUID')) AS UNSIGNED)
             WHERE `l`.`logAction` IN ('org_choice_left_removed', 'org_choice_unconfirmed', 'org_choice_undelivered') AND `r`.`userUID` = ?",
            [$userUID]
        );
        // Their requests, and those they carried out.
        g2ml_oc379_run($db, 'DELETE FROM `tblDataDeletionRequests` WHERE `userUID` = ? OR `processedByUserUID` = ?', [$userUID, $userUID]);
    }

    // The accounts.
    foreach ($world['users'] as $userUID)
    {
        // One at a time.
        g2ml_oc379_run($db, 'DELETE FROM `tblUsers` WHERE `userUID` = ?', [$userUID]);
    }

    // The organisations.
    foreach ($world['orgs'] as $orgHandle)
    {
        // Their log rows.
        g2ml_oc379_run($db, 'DELETE FROM `tblActivityLog` WHERE `orgHandle` = ?', [$orgHandle]);
        // Invitations into them.
        g2ml_oc379_run($db, 'DELETE FROM `tblOrgInvitations` WHERE `orgHandle` = ?', [$orgHandle]);
        // Then the row.
        g2ml_oc379_run($db, 'DELETE FROM `tblOrganisations` WHERE `orgHandle` = ?', [$orgHandle]);
    }
}

// The plan and the shared organisation the rows need.
g2ml_oc379_run(
    $db,
    "INSERT INTO `tblSubscriptionTiers` (`tierID`, `tierName`) VALUES ('free', 'Free') "
    . "ON DUPLICATE KEY UPDATE `tierName` = VALUES(`tierName`)"
);
g2ml_oc379_run(
    $db,
    "INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `orgFallbackURL`, `tierID`, `isActive`) "
    . "VALUES ('[default]', 'Default Test Org', 'https://go2my.link/fallback', 'free', 1) "
    . "ON DUPLICATE KEY UPDATE `orgFallbackURL` = VALUES(`orgFallbackURL`)"
);

// ============================================================================
// (1) The fault itself, and the stored answer
// ============================================================================

test('org choice #379, D-113: "remove" about one organisation is never used on another the person moved to; the one they left is removed if nobody is in it, and they are asked about the new one', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();

    // Always cleaned up.
    try
    {
        // The only member of First Org.
        $set = g2ml_oc379_setup($db, $world);
        // Asked on the Delete Account page about First Org: remove.
        $request = g2ml_requestDataDeletion($set['person'], null, 'off', 'remove', $set['first']);
        // Accepted.
        assert_true($request['success'], 'The request is accepted');
        // Its number.
        $requestUID = (int) $request['requestUID'];
        // What was stored, checked after the erasure so the fault shows first.
        $stored = g2ml_oc379_request($db, $requestUID);

        // Before the erasure the person moves to Second Org, where they are the only member.
        g2ml_oc379_move($db, $set['person'], $set['second']);

        // The erasure runs, with e-mail working.
        g2ml_oc379_mailer(true);
        assert_true(g2ml_processDataDeletion($requestUID, $set['actor']), 'The account is erased on time (D-040)');

        // Nobody asked to remove Second Org.
        assert_same('Second Org', g2ml_oc379_name($db, $set['second']), 'Second Org keeps its details: the answer was about First Org');
        // D-113: First Org, which they left and asked to remove, has nobody in it, so it goes.
        assert_same('[DELETED]', g2ml_oc379_name($db, $set['first']), 'First Org is removed as asked: nobody is a member of it');
        assert_same(1, g2ml_oc379_left_records($db, $requestUID), 'The removal is recorded as a kept security record');
        assert_same([$set['first']], g2ml_oc379_left_handles($db, $requestUID), 'The left organisation was kept apart from the new question');
        // The answer had been stored with the organisation it is about.
        assert_same('remove', $stored['orgChoice'], 'The answer was stored');
        assert_true($stored['orgChoiceAnsweredAt'] !== null, 'With when it was given (D-115)');
        assert_same($set['first'], $stored['orgChoiceOrgHandle'], 'With the organisation it is about');

        // They are asked about Second Org instead (D-040).
        assert_same(1, count($GLOBALS['g2ml_oc379_mail']), 'One question is e-mailed');
        assert_same('Second Org', $GLOBALS['g2ml_oc379_mail'][0]['data']['orgName'], 'It names Second Org');

        // The request now holds the question about Second Org, and no answer.
        $row = g2ml_oc379_request($db, $requestUID);
        assert_same(null, $row['orgChoice'], 'The old answer is not kept as if it were about Second Org');
        assert_same($set['second'], $row['orgChoiceOrgHandle'], 'The question records Second Org');
        assert_same(64, strlen((string) $row['orgChoiceTokenHash']), 'Its link is waiting');

        // The link names Second Org, and "keep" keeps it.
        $token = g2ml_oc379_mailed_token();
        assert_same('Second Org', g2ml_orgChoiceFind($token)['orgName'], 'The answer page names Second Org');
        assert_same('kept', g2ml_orgChoiceAnswer($token, 'keep'), 'The answer is taken');
        assert_same('Second Org', g2ml_oc379_name($db, $set['second']), 'Kept');
    }
    finally
    {
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

test('org choice #379: "keep" given about one organisation is not used for another either; no answer about the new one removes it at the deadline (D-040)', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();

    // Always cleaned up.
    try
    {
        // The only member of First Org, who chose keep.
        $set = g2ml_oc379_setup($db, $world);
        $requestUID = (int) g2ml_requestDataDeletion($set['person'], null, 'off', 'keep', $set['first'])['requestUID'];

        // They move to Second Org before the erasure.
        g2ml_oc379_move($db, $set['person'], $set['second']);

        // The erasure asks about Second Org.
        g2ml_oc379_mailer(true);
        assert_true(g2ml_processDataDeletion($requestUID, $set['actor']), 'Erased');
        assert_same('Second Org', $GLOBALS['g2ml_oc379_mail'][0]['data']['orgName'], 'Asked about Second Org');
        assert_same('Second Org', g2ml_oc379_name($db, $set['second']), 'Nothing removed yet');

        // No answer by the deadline.
        g2ml_oc379_run($db, 'UPDATE `tblDataDeletionRequests` SET `orgChoiceDeadline` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE `requestUID` = ?', [$requestUID]);
        $result = g2ml_orgChoiceApplyExpired(50, microtime(true) + 10);
        assert_true($result['settled'] >= 1, 'The deadline is settled');

        // As D-040 says: unanswered means removed.
        assert_same('[DELETED]', g2ml_oc379_name($db, $set['second']), 'Second Org\'s details are removed at the deadline');
        assert_same('First Org', g2ml_oc379_name($db, $set['first']), 'First Org is never touched');
        assert_same('remove', g2ml_oc379_request($db, $requestUID)['orgChoice'], 'Stored as remove');
        assert_same($set['second'], g2ml_oc379_request($db, $requestUID)['orgChoiceOrgHandle'], 'About Second Org');
    }
    finally
    {
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

test('org choice #379: an answer about the organisation the person is still the only member of is carried out as before', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();

    // Always cleaned up.
    try
    {
        // The only member of First Org, who chose remove and stays.
        $set = g2ml_oc379_setup($db, $world);
        $requestUID = (int) g2ml_requestDataDeletion($set['person'], null, 'off', 'remove', $set['first'])['requestUID'];

        // The erasure.
        g2ml_oc379_mailer(true);
        assert_true(g2ml_processDataDeletion($requestUID, $set['actor']), 'Erased');

        // Removed, without a question.
        assert_same('[DELETED]', g2ml_oc379_name($db, $set['first']), 'First Org\'s details are removed, as asked');
        assert_same(0, count($GLOBALS['g2ml_oc379_mail']), 'Nothing is e-mailed');
        assert_same('Second Org', g2ml_oc379_name($db, $set['second']), 'Nothing else changes');
    }
    finally
    {
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

test('org choice #379: an answer from a form that showed a different organisation is not stored', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();

    // Always cleaned up.
    try
    {
        // The only member of First Org.
        $set = g2ml_oc379_setup($db, $world);
        // The page asked about Second Org (they were its only member when it was shown).
        $request = g2ml_requestDataDeletion($set['person'], null, 'off', 'remove', $set['second']);
        // The request itself still goes in.
        assert_true($request['success'], 'The request is accepted');
        // And the page is told the answer was not saved.
        assert_true($request['orgChoiceNotStored'], 'The page can say the answer was not saved');
        // But the answer was about another organisation.
        $row = g2ml_oc379_request($db, (int) $request['requestUID']);
        assert_same(null, $row['orgChoice'], 'No answer is stored');
        assert_same(null, $row['orgChoiceOrgHandle'], 'And no organisation');
    }
    finally
    {
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

test('org choice #379: a remove answer from a form that does not say which organisation it asked about is not stored, so it can never be tied to the wrong one', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();

    // Always cleaned up.
    try
    {
        // The only member of First Org.
        $set = g2ml_oc379_setup($db, $world);
        // A form that sent "remove" but not the organisation it showed: a page opened before this
        // change was put in place, or a hand-made request. It may have asked about another organisation.
        $request = g2ml_requestDataDeletion($set['person'], null, 'off', 'remove', null);
        // The request itself still goes in.
        assert_true($request['success'], 'The request is accepted');
        // And the page is told the answer was not saved.
        assert_true($request['orgChoiceNotStored'], 'The page can say the answer was not saved');
        // Nothing ties the answer to First Org.
        $row = g2ml_oc379_request($db, (int) $request['requestUID']);
        assert_same(null, $row['orgChoice'], 'No answer is stored');
        assert_same(null, $row['orgChoiceOrgHandle'], 'And no organisation');
        assert_same(null, $row['orgChoiceAnsweredAt'], 'And no answer time');

        // The erasure asks about First Org by e-mail instead, and removes nothing yet (D-040).
        g2ml_oc379_mailer(true);
        assert_true(g2ml_processDataDeletion((int) $request['requestUID'], $set['actor']), 'Erased');
        assert_same(1, count($GLOBALS['g2ml_oc379_mail']), 'One question is e-mailed');
        assert_same('First Org', $GLOBALS['g2ml_oc379_mail'][0]['data']['orgName'], 'It names First Org');
        assert_same('First Org', g2ml_oc379_name($db, $set['first']), 'Nothing is removed until the person answers');
    }
    finally
    {
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

test('org choice #379 (D-160): a keep answer from a form that does not name the organisation is stored against the current one, so silence cannot remove the details', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();

    // Always cleaned up.
    try
    {
        // The only member of First Org.
        $set = g2ml_oc379_setup($db, $world);
        // A form that sent "keep" but not the organisation it showed.
        $request = g2ml_requestDataDeletion($set['person'], null, 'off', 'keep', null);
        // The request goes in.
        assert_true($request['success'], 'The request is accepted');
        // The answer was stored, so the page has nothing to apologise for.
        assert_false($request['orgChoiceNotStored'], 'The answer was stored');
        // It is tied to the organisation they belong to now.
        $row = g2ml_oc379_request($db, (int) $request['requestUID']);
        assert_same('keep', $row['orgChoice'], 'Keep is stored');
        assert_same('First Org', g2ml_oc379_name($db, $set['first']), 'The organisation is untouched');
        assert_same($set['first'], $row['orgChoiceOrgHandle'], 'Tied to First Org');
        assert_true($row['orgChoiceAnsweredAt'] !== null, 'With an answer time');

        // Erasure asks nothing by e-mail and removes nothing.
        g2ml_oc379_mailer(true);
        assert_true(g2ml_processDataDeletion((int) $request['requestUID'], $set['actor']), 'Erased');
        assert_same(0, count($GLOBALS['g2ml_oc379_mail']), 'No question is e-mailed');
        assert_same('First Org', g2ml_oc379_name($db, $set['first']), 'The details are kept');
    }
    finally
    {
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

// ============================================================================
// (2) The e-mailed question and its link
// ============================================================================

test('org choice #379: a waiting question about one organisation is replaced when the person has moved; the old link does nothing', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();

    // Always cleaned up.
    try
    {
        // The only member of First Org, asked by e-mail about it (the erasure then failed part-way).
        $set = g2ml_oc379_setup($db, $world);
        $requestUID = (int) g2ml_requestDataDeletion($set['person'], null, 'off')['requestUID'];
        $oldToken = g2ml_oc379_question($db, $requestUID, $set['first']);

        // They move to Second Org before the erasure is tried again.
        g2ml_oc379_move($db, $set['person'], $set['second']);

        // The erasure is tried again.
        g2ml_oc379_mailer(true);
        assert_true(g2ml_processDataDeletion($requestUID, $set['actor']), 'Erased');

        // A new question about Second Org.
        assert_same(1, count($GLOBALS['g2ml_oc379_mail']), 'A new question is e-mailed');
        assert_same('Second Org', $GLOBALS['g2ml_oc379_mail'][0]['data']['orgName'], 'About Second Org');
        assert_same($set['second'], g2ml_oc379_request($db, $requestUID)['orgChoiceOrgHandle'], 'Recorded with it');

        // The old link no longer works.
        assert_same(null, g2ml_orgChoiceFind($oldToken), 'The old link finds nothing');
        assert_same('invalid', g2ml_orgChoiceAnswer($oldToken, 'remove'), 'And does nothing');

        // The new one removes Second Org when answered remove.
        assert_same('removed', g2ml_orgChoiceAnswer(g2ml_oc379_mailed_token(), 'remove'), 'The new answer is carried out');
        assert_same('[DELETED]', g2ml_oc379_name($db, $set['second']), 'Second Org\'s details are removed, as asked');
        assert_same('First Org', g2ml_oc379_name($db, $set['first']), 'First Org is never touched');
    }
    finally
    {
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

test('org choice #379, D-113: answering the link after leaving the organisation: "keep" changes nothing, "remove" is carried out at erasure if nobody is in it', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();

    // Always cleaned up.
    try
    {
        // A waiting question about First Org on a request not yet carried out.
        $set = g2ml_oc379_setup($db, $world);
        $requestUID = (int) g2ml_requestDataDeletion($set['person'], null, 'off')['requestUID'];
        $token = g2ml_oc379_question($db, $requestUID, $set['first']);

        // The person moves to Second Org, then answers "keep" on the old link.
        g2ml_oc379_move($db, $set['person'], $set['second']);
        assert_same('First Org', g2ml_orgChoiceFind($token)['orgName'], 'The link still names the organisation it asked about');
        assert_same('moved', g2ml_orgChoiceAnswer($token, 'keep'), 'Keep about a left organisation: nothing to do');

        // Nothing was stored or removed, and the link is used up.
        $row = g2ml_oc379_request($db, $requestUID);
        assert_same(null, $row['orgChoice'], 'No answer is stored');
        assert_same(null, $row['orgChoiceTokenHash'], 'The link is used up');
        assert_same(null, $row['orgChoiceDeadline'], 'And has no deadline left to run out');
        assert_same('First Org', g2ml_oc379_name($db, $set['first']), 'First Org is not removed');

        // A second question about First Org, answered "remove" after leaving it.
        $removeToken = g2ml_oc379_question($db, $requestUID, $set['first']);
        assert_same('left_later', g2ml_orgChoiceAnswer($removeToken, 'remove'), 'Saved for the erasure (D-113)');
        $row = g2ml_oc379_request($db, $requestUID);
        assert_same('remove', $row['orgChoice'], 'Stored');
        assert_same($set['first'], $row['orgChoiceOrgHandle'], 'About First Org');
        assert_same('First Org', g2ml_oc379_name($db, $set['first']), 'Not removed yet: the account is not erased');

        // The erasure removes First Org (nobody is in it) and asks about Second Org.
        g2ml_oc379_mailer(true);
        assert_true(g2ml_processDataDeletion($requestUID, $set['actor']), 'Erased');
        assert_same('[DELETED]', g2ml_oc379_name($db, $set['first']), 'First Org is removed, as answered');
        assert_same(1, g2ml_oc379_left_records($db, $requestUID), 'Recorded as a kept security record');
        assert_same('Second Org', $GLOBALS['g2ml_oc379_mail'][0]['data']['orgName'], 'Asked about Second Org');
        assert_same('Second Org', g2ml_oc379_name($db, $set['second']), 'Second Org waits for its own answer');
    }
    finally
    {
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

test('org choice #379, D-113, D-116: after erasure, "remove" about an organisation the account has left removes it only if nobody is in it; its deadline never does', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();

    // Always cleaned up.
    try
    {
        // Erased while the only member of First Org, with the question e-mailed.
        $set = g2ml_oc379_setup($db, $world);
        $requestUID = (int) g2ml_requestDataDeletion($set['person'], null, 'off')['requestUID'];
        g2ml_oc379_mailer(true);
        assert_true(g2ml_processDataDeletion($requestUID, $set['actor']), 'Erased');
        $token = g2ml_oc379_mailed_token();

        // The erased account is then put in another organisation (by staff, say), and somebody joins First Org.
        g2ml_oc379_move($db, $set['person'], $set['second']);
        $joiner = g2ml_oc379_user($db, $world, 'j', $set['first']);

        // "Remove" about First Org: it has a member, so nothing of it changes.
        assert_same('team', g2ml_orgChoiceAnswer($token, 'remove'), 'First Org has a member');
        assert_same('First Org', g2ml_oc379_name($db, $set['first']), 'First Org is not removed');
        assert_same('Second Org', g2ml_oc379_name($db, $set['second']), 'Second Org is never touched');
        assert_same(0, g2ml_oc379_left_records($db, $requestUID), 'Nothing recorded as removed');

        // An empty organisation another erased person left, answered "remove": removed.
        $third = g2ml_oc379_org($db, $world, 'Third Org');
        $other = g2ml_oc379_user($db, $world, 'q', $set['second']);
        g2ml_oc379_run($db, 'UPDATE `tblUsers` SET `isActive` = 0 WHERE `userUID` = ?', [$other]);
        $otherUID = g2ml_oc379_insert($db, 'tblDataDeletionRequests', ['userUID' => $other, 'requestType' => 'deletion', 'status' => 'completed']);
        $otherToken = g2ml_oc379_question($db, $otherUID, $third);
        assert_same('removed', g2ml_orgChoiceAnswer($otherToken, 'remove'), 'Nobody is in Third Org: removed now');
        assert_same('[DELETED]', g2ml_oc379_name($db, $third), 'Third Org\'s details are removed');
        assert_same(1, g2ml_oc379_left_records($db, $otherUID), 'Recorded as a kept security record');
        assert_same('Second Org', g2ml_oc379_name($db, $set['second']), 'Never the organisation they are in now');

        // The deadline, unanswered: silence never removes an organisation the person has left (D-116).
        $fourth = g2ml_oc379_org($db, $world, 'Fourth Org');
        $late = g2ml_oc379_user($db, $world, 'r', $set['second']);
        g2ml_oc379_run($db, 'UPDATE `tblUsers` SET `isActive` = 0 WHERE `userUID` = ?', [$late]);
        $lateUID = g2ml_oc379_insert($db, 'tblDataDeletionRequests', ['userUID' => $late, 'requestType' => 'deletion', 'status' => 'completed']);
        g2ml_oc379_question($db, $lateUID, $fourth, -1);
        $busy = g2ml_oc379_user($db, $world, 's', $set['second']);
        g2ml_oc379_run($db, 'UPDATE `tblUsers` SET `isActive` = 0 WHERE `userUID` = ?', [$busy]);
        $busyUID = g2ml_oc379_insert($db, 'tblDataDeletionRequests', ['userUID' => $busy, 'requestType' => 'deletion', 'status' => 'completed']);
        g2ml_oc379_question($db, $busyUID, $set['first'], -1);
        $result = g2ml_orgChoiceApplyExpired(50, microtime(true) + 10);
        assert_true($result['settled'] >= 2, 'Both deadlines are dealt with');
        assert_same('Fourth Org', g2ml_oc379_name($db, $fourth), 'Fourth Org, though nobody is in it, is not removed at its deadline (D-116)');
        assert_same(null, g2ml_oc379_request($db, $lateUID)['orgChoice'], 'And no answer is stored for it');
        assert_same('First Org', g2ml_oc379_name($db, $set['first']), 'First Org is not removed either');
        assert_same(null, g2ml_oc379_request($db, $busyUID)['orgChoiceDeadline'], 'Closed, so it is not picked up on every run');
        assert_same('Second Org', g2ml_oc379_name($db, $set['second']), 'Second Org is never touched');
        // The joiner's row goes with the clean-up.
        assert_true($joiner > 0, 'The joiner existed');
    }
    finally
    {
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

test('org choice #379, D-113: a "remove" about an organisation left before the deletion is carried out only if it still has nobody in it then', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();

    // Always cleaned up.
    try
    {
        // Two people, each the only member of their organisation, each asking to remove it.
        $set = g2ml_oc379_setup($db, $world);
        $requestUID = (int) g2ml_requestDataDeletion($set['person'], null, 'off', 'remove', $set['first'])['requestUID'];
        $lone = g2ml_oc379_org($db, $world, 'Lone Org');
        $second = g2ml_oc379_user($db, $world, 'b', $lone);
        $secondUID = (int) g2ml_requestDataDeletion($second, null, 'off', 'remove', $lone)['requestUID'];

        // The shared organisation's name before.
        $defaultName = g2ml_oc379_name($db, '[default]');
        // Both leave for the shared default organisation; somebody joins First Org.
        g2ml_oc379_move($db, $set['person'], '[default]');
        g2ml_oc379_move($db, $second, '[default]');
        g2ml_oc379_user($db, $world, 'j', $set['first']);

        // Both erasures.
        g2ml_oc379_mailer(true);
        assert_true(g2ml_processDataDeletion($requestUID, $set['actor']), 'The first is erased');
        assert_true(g2ml_processDataDeletion($secondUID, $set['actor']), 'The second is erased');

        // First Org gained a member: nothing of it changes.
        assert_same('First Org', g2ml_oc379_name($db, $set['first']), 'First Org has a member, so it stays');
        assert_same(0, g2ml_oc379_left_records($db, $requestUID), 'Nothing recorded');
        // Lone Org is empty: removed.
        assert_same('[DELETED]', g2ml_oc379_name($db, $lone), 'Lone Org, with nobody in it, is removed');
        assert_same(1, g2ml_oc379_left_records($db, $secondUID), 'Recorded as a kept security record');
        // Nobody is asked anything: neither is the only member of an organisation now.
        assert_same(0, count($GLOBALS['g2ml_oc379_mail']), 'No question is e-mailed');
        assert_same($defaultName, g2ml_oc379_name($db, '[default]'), 'The shared organisation is never touched');
    }
    finally
    {
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

test('org choice #379, D-115: an old "remove" about a left organisation is blocked if anybody else has been in it since the answer', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();

    // Always cleaned up.
    try
    {
        // Four people, each the only member of their own organisation, each answering "remove", then leaving it.
        $cases = [];

        // One per situation.
        foreach (['invited', 'erased', 'before', 'nobody'] as $situation)
        {
            // Their organisation.
            $org = g2ml_oc379_org($db, $world, 'Org ' . $situation);
            // An account answered about before the answer, erased long ago, untouched since (for "before").
            if ($situation === 'before')
            {
                // An old, switched-off member.
                $old = g2ml_oc379_user($db, $world, 'old', $org);
                g2ml_oc379_run($db, "UPDATE `tblUsers` SET `isActive` = 0, `createdAt` = '2020-01-01 00:00:00', `updatedAt` = '2020-01-01 00:00:00' WHERE `userUID` = ?", [$old]);
            }
            // The person.
            $person = g2ml_oc379_user($db, $world, 'p' . $situation, $org);
            // Their request with "remove", answered a minute ago.
            $requestUID = (int) g2ml_requestDataDeletion($person, null, 'off', 'remove', $org)['requestUID'];
            g2ml_oc379_run($db, 'UPDATE `tblDataDeletionRequests` SET `orgChoiceAnsweredAt` = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE `requestUID` = ?', [$requestUID]);
            // They leave for the shared organisation.
            g2ml_oc379_move($db, $person, '[default]');
            // Kept for the checks.
            $cases[$situation] = ['org' => $org, 'person' => $person, 'request' => $requestUID];
        }

        // Somebody joined through an invitation after the answer, then left again.
        g2ml_oc379_run($db, 'UPDATE `tblOrganisations` SET `lastJoinedAt` = NOW() WHERE `orgHandle` = ?', [$cases['invited']['org']]);
        // Somebody joined after the answer and has since been erased (still recorded in it, switched off).
        $since = g2ml_oc379_user($db, $world, 'since', $cases['erased']['org']);
        g2ml_oc379_run($db, 'UPDATE `tblUsers` SET `isActive` = 0 WHERE `userUID` = ?', [$since]);

        // Every erasure.
        $actor = g2ml_oc379_user($db, $world, 'a');
        g2ml_oc379_mailer(true);

        // One at a time.
        foreach ($cases as $situation => $case)
        {
            // Erased.
            assert_true(g2ml_processDataDeletion($case['request'], $actor), $situation . ': erased');
        }

        // Somebody has been in it since the answer: nothing removed.
        assert_same('Org invited', g2ml_oc379_name($db, $cases['invited']['org']), 'Joined and left again since the answer: not removed');
        assert_same('Org erased', g2ml_oc379_name($db, $cases['erased']['org']), 'Joined and erased since the answer: not removed');
        // Nobody has: removed.
        assert_same('[DELETED]', g2ml_oc379_name($db, $cases['before']['org']), 'Only an account erased before the answer: removed');
        assert_same('[DELETED]', g2ml_oc379_name($db, $cases['nobody']['org']), 'Nobody at all: removed');
        assert_same(0, g2ml_oc379_left_records($db, $cases['invited']['request']), 'No removal recorded where nothing was removed');
        assert_same(1, g2ml_oc379_left_records($db, $cases['nobody']['request']), 'A removal is recorded');

        // An answer whose time is not known: in doubt, nothing is removed.
        $unknownOrg = g2ml_oc379_org($db, $world, 'Org unknown');
        $unknown = g2ml_oc379_user($db, $world, 'punknown', $unknownOrg);
        $unknownUID = (int) g2ml_requestDataDeletion($unknown, null, 'off', 'remove', $unknownOrg)['requestUID'];
        g2ml_oc379_run($db, 'UPDATE `tblDataDeletionRequests` SET `orgChoiceAnsweredAt` = NULL WHERE `requestUID` = ?', [$unknownUID]);
        g2ml_oc379_move($db, $unknown, '[default]');
        assert_true(g2ml_processDataDeletion($unknownUID, $actor), 'Erased');
        assert_same('Org unknown', g2ml_oc379_name($db, $unknownOrg), 'Unknown answer time: not removed');
    }
    finally
    {
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

test('org choice #379, D-116: no answer by the deadline never removes an organisation the person has left, also through the page', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();

    // Always cleaned up.
    try
    {
        // A question about First Org on a request not yet carried out; the person leaves; the deadline passes.
        $set = g2ml_oc379_setup($db, $world);
        $requestUID = (int) g2ml_requestDataDeletion($set['person'], null, 'off')['requestUID'];
        $token = g2ml_oc379_question($db, $requestUID, $set['first'], -1);
        g2ml_oc379_move($db, $set['person'], '[default]');

        // Opened on the page after the deadline.
        assert_same('moved', g2ml_orgChoiceAnswer($token, 'keep'), 'The page says nothing about it changes');
        $row = g2ml_oc379_request($db, $requestUID);
        assert_same(null, $row['orgChoice'], 'No "remove" is stored from silence');
        assert_same(null, $row['orgChoiceDeadline'], 'The question is closed');

        // The erasure then removes nothing.
        g2ml_oc379_mailer(true);
        assert_true(g2ml_processDataDeletion($requestUID, $set['actor']), 'Erased');
        assert_same('First Org', g2ml_oc379_name($db, $set['first']), 'First Org is not removed');

        // The organisation they are still in: the deadline still counts as remove (D-040).
        $still = g2ml_oc379_org($db, $world, 'Still Org');
        $stayer = g2ml_oc379_user($db, $world, 'st', $still);
        g2ml_oc379_run($db, 'UPDATE `tblUsers` SET `isActive` = 0 WHERE `userUID` = ?', [$stayer]);
        $stayerUID = g2ml_oc379_insert($db, 'tblDataDeletionRequests', ['userUID' => $stayer, 'requestType' => 'deletion', 'status' => 'completed']);
        g2ml_oc379_question($db, $stayerUID, $still, -1);
        g2ml_orgChoiceApplyExpired(50, microtime(true) + 10);
        assert_same('[DELETED]', g2ml_oc379_name($db, $still), 'Still in it: removed at the deadline as before');
    }
    finally
    {
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

test('org choice #379: an answer that arrives once the account is erased but before the request is marked done is carried out', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();

    // Always cleaned up.
    try
    {
        // Asked, then erased by the erasure itself, with the request not yet marked completed.
        $set = g2ml_oc379_setup($db, $world);
        $requestUID = (int) g2ml_requestDataDeletion($set['person'], null, 'off')['requestUID'];
        g2ml_oc379_mailer(true);
        assert_true(g2ml_anonymiseUserData($set['person'], 'off', null, $requestUID), 'The account is erased');
        assert_same('pending', g2ml_oc379_request($db, $requestUID)['status'], 'The request still reads pending');

        // The answer arrives now.
        assert_same('removed', g2ml_orgChoiceAnswer(g2ml_oc379_mailed_token(), 'remove'), 'Carried out now, not saved for an erasure that has happened');
        assert_same('[DELETED]', g2ml_oc379_name($db, $set['first']), 'First Org\'s details are removed');
    }
    finally
    {
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

test('org choice #379: a newer answer about an organisation replaces an earlier "remove" about it, and others in the list are kept', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();

    // Always cleaned up.
    try
    {
        // Two organisations listed as left with "remove".
        $set = g2ml_oc379_setup($db, $world);
        $requestUID = (int) g2ml_requestDataDeletion($set['person'], null, 'off')['requestUID'];
        $list = g2ml_orgChoiceLeftListText([
            ['orgHandle' => strtoupper($set['first']), 'since' => gmdate('Y-m-d H:i:s', time() - 60)],
            ['orgHandle' => $set['second'], 'since' => gmdate('Y-m-d H:i:s', time() - 60)],
        ]);
        g2ml_oc379_run($db, 'UPDATE `tblDataDeletionRequests` SET `orgChoiceLeftOrgs` = ? WHERE `requestUID` = ?', [$list, $requestUID]);

        // They are back in First Org and answer "keep" about it on a link.
        $token = g2ml_oc379_question($db, $requestUID, $set['first']);
        assert_same('kept', g2ml_orgChoiceAnswer($token, 'keep'), 'Kept');

        // First Org is off the list (its handle matched whatever its capital letters); Second Org stays on it.
        assert_same([$set['second']], g2ml_oc379_left_handles($db, $requestUID), 'Only Second Org is still listed');

        // The erasure: First Org kept, Second Org (nobody in it) removed.
        assert_true(g2ml_processDataDeletion($requestUID, $set['actor']), 'Erased');
        assert_same('First Org', g2ml_oc379_name($db, $set['first']), 'The newer "keep" wins');
        assert_same('[DELETED]', g2ml_oc379_name($db, $set['second']), 'The earlier left organisation is not dropped');
    }
    finally
    {
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

test('org choice #379: joining by invitation is refused for a removed organisation, and is stamped on the organisation', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();
    // The run's own session values.
    $saved = $_SESSION;

    // Always cleaned up.
    try
    {
        // An organisation, its founder, and somebody invited into it.
        $set = g2ml_oc379_setup($db, $world);
        $guest = g2ml_oc379_user($db, $world, 'g');
        $guestEmail = $world['marker'] . 'g@orgchoice379.test';
        $token = g2ml_oc379_invite($db, $set['first'], $guestEmail, $set['person']);

        // The organisation is removed before the invitation is used.
        g2ml_oc379_run($db, 'UPDATE `tblOrganisations` SET `removedAt` = NOW() WHERE `orgHandle` = ?', [$set['first']]);
        g2ml_oc379_sign_in($db, $guest, $guestEmail);
        $refused = acceptInvitation($token);
        assert_false($refused['success'], 'Nobody joins a removed organisation');
        assert_same('[default]', (string) g2ml_oc379_row($db, 'SELECT `orgHandle` FROM `tblUsers` WHERE `userUID` = ?', [$guest])['orgHandle'], 'The account stays where it was');

        // An ordinary organisation: the join works and is stamped (D-115).
        $other = g2ml_oc379_org($db, $world, 'Open Org');
        $openToken = g2ml_oc379_invite($db, $other, $guestEmail, $set['person']);
        $joined = acceptInvitation($openToken);
        $joinedErrorText = ''; // Read the error text for the failure message, or use an empty text.
        if (isset($joined['error']))
        {
            $joinedErrorText = $joined['error']; // The error the join gave.
        }

        assert_true($joined['success'], (string) $joinedErrorText);
        assert_same($other, (string) g2ml_oc379_row($db, 'SELECT `orgHandle` FROM `tblUsers` WHERE `userUID` = ?', [$guest])['orgHandle'], 'Joined');
        assert_true(g2ml_oc379_row($db, 'SELECT `lastJoinedAt` FROM `tblOrganisations` WHERE `orgHandle` = ?', [$other])['lastJoinedAt'] !== null, 'The join is stamped on the organisation');
    }
    finally
    {
        // As it was.
        $_SESSION = $saved;
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

test('org choice #379, D-119: silence, or a stored "remove", about the organisation the person is still in removes nothing if anybody else has been in it since they were asked', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();

    // Always cleaned up.
    try
    {
        // Three erased people, each still in their own organisation, each asked a minute ago; the deadlines have passed.
        $cases = [];

        // One per situation.
        foreach (['joined', 'erased', 'before'] as $situation)
        {
            // The organisation.
            $org = g2ml_oc379_org($db, $world, 'Org ' . $situation);

            // An account there long before the question, switched off and untouched since.
            if ($situation === 'before')
            {
                // Old.
                $old = g2ml_oc379_user($db, $world, 'old', $org);
                g2ml_oc379_run($db, "UPDATE `tblUsers` SET `isActive` = 0, `createdAt` = '2020-01-01 00:00:00', `updatedAt` = '2020-01-01 00:00:00' WHERE `userUID` = ?", [$old]);
            }

            // The person, erased, still in it.
            $person = g2ml_oc379_user($db, $world, 'p' . $situation, $org);
            g2ml_oc379_run($db, 'UPDATE `tblUsers` SET `isActive` = 0 WHERE `userUID` = ?', [$person]);
            $requestUID = g2ml_oc379_insert($db, 'tblDataDeletionRequests', ['userUID' => $person, 'requestType' => 'deletion', 'status' => 'completed']);
            // Asked a minute ago; the deadline already passed.
            g2ml_oc379_question($db, $requestUID, $org, -1);
            // Kept.
            $cases[$situation] = ['org' => $org, 'request' => $requestUID];
        }

        // Somebody joined by invitation since the question, then left.
        g2ml_oc379_run($db, 'UPDATE `tblOrganisations` SET `lastJoinedAt` = NOW() WHERE `orgHandle` = ?', [$cases['joined']['org']]);
        // Somebody joined since and was erased.
        $since = g2ml_oc379_user($db, $world, 'since', $cases['erased']['org']);
        g2ml_oc379_run($db, 'UPDATE `tblUsers` SET `isActive` = 0 WHERE `userUID` = ?', [$since]);

        // The deadline job.
        g2ml_orgChoiceApplyExpired(50, microtime(true) + 10);
        assert_same('Org joined', g2ml_oc379_name($db, $cases['joined']['org']), 'Joined and left since the question: silence removes nothing');
        assert_same('Org erased', g2ml_oc379_name($db, $cases['erased']['org']), 'Joined and erased since: nothing removed');
        assert_same('[DELETED]', g2ml_oc379_name($db, $cases['before']['org']), 'Nobody since: removed at the deadline (D-040)');

        // A stored "remove" from the form, about the organisation the person stays in.
        $formOrg = g2ml_oc379_org($db, $world, 'Org form');
        $formPerson = g2ml_oc379_user($db, $world, 'pform', $formOrg);
        $formUID = (int) g2ml_requestDataDeletion($formPerson, null, 'off', 'remove', $formOrg)['requestUID'];
        g2ml_oc379_run($db, 'UPDATE `tblDataDeletionRequests` SET `orgChoiceAnsweredAt` = DATE_SUB(NOW(), INTERVAL 1 MINUTE) WHERE `requestUID` = ?', [$formUID]);
        // Somebody joined after the answer and was erased before the deletion.
        $between = g2ml_oc379_user($db, $world, 'between', $formOrg);
        g2ml_oc379_run($db, 'UPDATE `tblUsers` SET `isActive` = 0 WHERE `userUID` = ?', [$between]);
        $actor = g2ml_oc379_user($db, $world, 'a');
        g2ml_oc379_mailer(true);
        assert_true(g2ml_processDataDeletion($formUID, $actor), 'Erased');
        assert_same('Org form', g2ml_oc379_name($db, $formOrg), 'A stored "remove" is not carried out after somebody else has been in it');
    }
    finally
    {
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

test('org choice #379: an answer given after leaving is measured from when the question was asked, not when it was answered', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();

    // Always cleaned up.
    try
    {
        // Erased; a question about First Org asked ten minutes ago; the account is now elsewhere.
        $set = g2ml_oc379_setup($db, $world);
        g2ml_oc379_run($db, 'UPDATE `tblUsers` SET `isActive` = 0, `orgHandle` = ? WHERE `userUID` = ?', [$set['second'], $set['person']]);
        $requestUID = g2ml_oc379_insert($db, 'tblDataDeletionRequests', ['userUID' => $set['person'], 'requestType' => 'deletion', 'status' => 'completed']);
        $token = g2ml_oc379_question($db, $requestUID, $set['first']);
        g2ml_oc379_run($db, 'UPDATE `tblDataDeletionRequests` SET `orgChoiceAskedAt` = DATE_SUB(NOW(), INTERVAL 10 MINUTE) WHERE `requestUID` = ?', [$requestUID]);
        // Somebody joined First Org by invitation five minutes ago, and has left.
        g2ml_oc379_run($db, 'UPDATE `tblOrganisations` SET `lastJoinedAt` = DATE_SUB(NOW(), INTERVAL 5 MINUTE) WHERE `orgHandle` = ?', [$set['first']]);

        // Answered "remove" now: measured from the question, so it is blocked.
        assert_same('blocked', g2ml_orgChoiceAnswer($token, 'remove'), 'Somebody has been in it since the question');
        assert_same('First Org', g2ml_oc379_name($db, $set['first']), 'Not removed');
    }
    finally
    {
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

test('org choice #379: an answer waits for the account lock an erasure holds, and a lock that times out asks to try again', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();
    // The application's own connection (a different one from the test's).
    $app = getDB();

    // Always cleaned up.
    try
    {
        // A waiting question.
        $set = g2ml_oc379_setup($db, $world);
        $requestUID = (int) g2ml_requestDataDeletion($set['person'], null, 'off')['requestUID'];
        $token = g2ml_oc379_question($db, $requestUID, $set['first']);

        // Another session holds the account row, as a running erasure does.
        mysqli_begin_transaction($db);
        g2ml_oc379_row($db, 'SELECT `userUID` FROM `tblUsers` WHERE `userUID` = ? FOR UPDATE', [$set['person']]);
        // The application waits only one second.
        $app->query('SET SESSION innodb_lock_wait_timeout = 1');

        // The answer waits on the account row first, and gives up.
        assert_same('try_again', g2ml_orgChoiceAnswer($token, 'remove'), 'A fault asks the person to try again, not "invalid link"');
        mysqli_rollback($db);

        // Nothing changed: the same link still works.
        $row = g2ml_oc379_request($db, $requestUID);
        assert_same(null, $row['orgChoice'], 'No answer stored');
        assert_same(hash('sha256', $token), $row['orgChoiceTokenHash'], 'The link still works');

        // The request row held instead: the answer, which takes the account row first, waits on it too.
        mysqli_begin_transaction($db);
        g2ml_oc379_row($db, 'SELECT `requestUID` FROM `tblDataDeletionRequests` WHERE `requestUID` = ? FOR UPDATE', [$requestUID]);
        assert_same('try_again', g2ml_orgChoiceAnswer($token, 'remove'), 'Still try again');
        mysqli_rollback($db);

        // Free again: the answer is taken.
        assert_same('removed_later', g2ml_orgChoiceAnswer($token, 'remove'), 'Taken once nothing holds the rows');
    }
    finally
    {
        // Whatever the test session held.
        mysqli_rollback($db);
        // The usual wait.
        $app->query('SET SESSION innodb_lock_wait_timeout = 50');
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

test('org choice #379: joining waits for an organisation being removed, and a lock that times out asks to try again and changes nothing', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();
    // The run's own session values.
    $saved = $_SESSION;
    // The application's own connection.
    $app = getDB();

    // Always cleaned up.
    try
    {
        // An organisation, and somebody invited into it.
        $set = g2ml_oc379_setup($db, $world);
        $guest = g2ml_oc379_user($db, $world, 'g');
        $guestEmail = $world['marker'] . 'g@orgchoice379.test';
        $token = g2ml_oc379_invite($db, $set['first'], $guestEmail, $set['person']);
        g2ml_oc379_sign_in($db, $guest, $guestEmail);

        // Another session holds the organisation's row, as a removal does.
        mysqli_begin_transaction($db);
        g2ml_oc379_row($db, 'SELECT `orgHandle` FROM `tblOrganisations` WHERE `orgHandle` = ? FOR UPDATE', [$set['first']]);
        $app->query('SET SESSION innodb_lock_wait_timeout = 1');

        // The join waits, gives up, and says to try again.
        $result = acceptInvitation($token);
        mysqli_rollback($db);
        assert_false($result['success'], 'Not joined');
        assert_contains('try again', strtolower((string) $result['error']), 'The person is asked to try again');
        assert_same('[default]', (string) g2ml_oc379_row($db, 'SELECT `orgHandle` FROM `tblUsers` WHERE `userUID` = ?', [$guest])['orgHandle'], 'Nothing changed');
        assert_same('pending', (string) g2ml_oc379_row($db, 'SELECT `status` FROM `tblOrgInvitations` WHERE `orgHandle` = ?', [$set['first']])['status'], 'The invitation is still pending');

        // Free again: the join works.
        $app->query('SET SESSION innodb_lock_wait_timeout = 50');
        assert_true(acceptInvitation($token)['success'], 'Joined');
    }
    finally
    {
        // Whatever the test session held.
        mysqli_rollback($db);
        // The usual wait.
        $app->query('SET SESSION innodb_lock_wait_timeout = 50');
        // As it was.
        $_SESSION = $saved;
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

test('org choice #379, D-116: a "remove" from the deadline is silence: if the person then leaves before the erasure, nothing is removed', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();

    // Always cleaned up.
    try
    {
        // Two people, each the only member of their organisation, not yet erased, whose questions ran out.
        $set = g2ml_oc379_setup($db, $world);
        $requestUID = (int) g2ml_requestDataDeletion($set['person'], null, 'off')['requestUID'];
        g2ml_oc379_question($db, $requestUID, $set['first'], -1);
        $third = g2ml_oc379_org($db, $world, 'Third Org');
        $other = g2ml_oc379_user($db, $world, 'b', $third);
        $otherUID = (int) g2ml_requestDataDeletion($other, null, 'off')['requestUID'];
        g2ml_oc379_question($db, $otherUID, $third, -1);

        // The deadline job settles both as "remove", with no answer time.
        g2ml_orgChoiceApplyExpired(50, microtime(true) + 10);
        $row = g2ml_oc379_request($db, $requestUID);
        assert_same('remove', $row['orgChoice'], 'Stored as remove');
        assert_same(null, $row['orgChoiceAnsweredAt'], 'But marked as silence: no answer time');

        // The first moves to the shared organisation; the page does not say they asked for anything.
        g2ml_oc379_move($db, $set['person'], '[default]');
        $waiting = null;

        // Their waiting request.
        foreach (g2ml_getUserDataRequests($set['person']) as $candidate)
        {
            // The deletion request.
            if ($candidate['requestType'] === 'deletion')
            {
                // This one.
                $waiting = $candidate;
            }
        }

        // What the page says.
        $sentences = g2ml_orgChoicePendingSummary($waiting, '[default]');
        assert_same(1, count($sentences), 'One sentence');
        assert_false(str_contains($sentences[0], 'You asked'), 'It does not say they asked for it');

        // The second moves to Second Org, where they are the only member.
        g2ml_oc379_move($db, $other, $set['second']);

        // Both erasures.
        g2ml_oc379_mailer(true);
        assert_true(g2ml_processDataDeletion($requestUID, $set['actor']), 'Erased');
        assert_true(g2ml_processDataDeletion($otherUID, $set['actor']), 'Erased');

        // Silence never removes an organisation the person has left.
        assert_same('First Org', g2ml_oc379_name($db, $set['first']), 'First Org is not removed');
        assert_same('Third Org', g2ml_oc379_name($db, $third), 'Third Org is not removed');
        assert_same([], g2ml_oc379_left_handles($db, $otherUID), 'It was not put on the list of left organisations');
        assert_same(0, g2ml_oc379_left_records($db, $requestUID) + g2ml_oc379_left_records($db, $otherUID), 'No removal recorded');
        assert_same('Second Org', $GLOBALS['g2ml_oc379_mail'][0]['data']['orgName'], 'The second is asked about Second Org');
    }
    finally
    {
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

test('org choice #379, D-119: asking again about the same organisation keeps the first ask time; the deadline is checked again under the lock', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();

    // Always cleaned up.
    try
    {
        // The question cannot be sent at first.
        $set = g2ml_oc379_setup($db, $world);
        $requestUID = (int) g2ml_requestDataDeletion($set['person'], null, 'off')['requestUID'];
        g2ml_oc379_mailer(false);
        assert_false(g2ml_processDataDeletion($requestUID, $set['actor']), 'The erasure waits (D-047)');
        // The first try was ten minutes ago.
        g2ml_oc379_run($db, 'UPDATE `tblDataDeletionRequests` SET `orgChoiceAskedAt` = DATE_SUB(NOW(), INTERVAL 10 MINUTE) WHERE `requestUID` = ?', [$requestUID]);
        $first = g2ml_oc379_request($db, $requestUID)['orgChoiceAskedAt'];

        // The next try works.
        g2ml_oc379_mailer(true);
        assert_true(g2ml_processDataDeletion($requestUID, $set['actor']), 'Erased');
        assert_same($first, g2ml_oc379_request($db, $requestUID)['orgChoiceAskedAt'], 'The first ask time is kept: measuring from it removes less');

        // The deadline's outcome for a question whose deadline has not passed: refused under the lock.
        assert_same('failed', g2ml_orgChoiceSettle($requestUID, 'remove', null, true), 'The deadline has not passed');
        assert_same(null, g2ml_oc379_request($db, $requestUID)['orgChoice'], 'Nothing stored');
        assert_same('First Org', g2ml_oc379_name($db, $set['first']), 'Nothing removed');
    }
    finally
    {
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

test('org choice #379: an answer from the page is taken only for the same link and the same organisation it showed', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();

    // Always cleaned up.
    try
    {
        // A waiting question about First Org, found by the page.
        $set = g2ml_oc379_setup($db, $world);
        $requestUID = (int) g2ml_requestDataDeletion($set['person'], null, 'off')['requestUID'];
        $token = g2ml_oc379_question($db, $requestUID, $set['first']);
        $found = g2ml_orgChoiceFind($token);
        assert_same(hash('sha256', $token), $found['tokenHash'], 'The page knows the link\'s fingerprint');
        assert_same($set['first'], $found['orgHandle'], 'And the organisation it showed');
        $fromLink = ['tokenHash' => $found['tokenHash'], 'orgHandle' => $found['orgHandle']];

        // The breach response cancels the link before the answer arrives.
        assert_true(is_array(g2ml_orgChoiceCancelLinks()), 'Links cancelled');
        assert_same('failed', g2ml_orgChoiceSettle($requestUID, 'remove', $fromLink, false), 'The answer is not taken');
        assert_same('failed', g2ml_orgChoiceSettle($requestUID, 'remove', $fromLink, true), 'Nor the deadline\'s outcome from the page');
        assert_same(null, g2ml_oc379_request($db, $requestUID)['orgChoice'], 'Nothing stored');

        // A new link replaced the old one before the answer arrives.
        $newToken = g2ml_oc379_question($db, $requestUID, $set['first']);
        assert_same('failed', g2ml_orgChoiceSettle($requestUID, 'remove', $fromLink, false), 'The old link\'s answer is not taken');
        assert_same(hash('sha256', $newToken), g2ml_oc379_request($db, $requestUID)['orgChoiceTokenHash'], 'The new link still waits');

        // An old question (no organisation recorded) shows the person's organisation; they move before answering.
        $oldToken = g2ml_oc379_question($db, $requestUID, null);
        $oldFound = g2ml_orgChoiceFind($oldToken);
        assert_same('First Org', $oldFound['orgName'], 'It shows First Org');
        g2ml_oc379_move($db, $set['person'], $set['second']);
        assert_same('failed', g2ml_orgChoiceSettle($requestUID, 'remove', ['tokenHash' => $oldFound['tokenHash'], 'orgHandle' => $oldFound['orgHandle']], false), 'Not taken: it would now be about Second Org');
        assert_same(null, g2ml_oc379_request($db, $requestUID)['orgChoice'], 'Nothing stored');
        assert_same('First Org', g2ml_oc379_name($db, $set['first']), 'Nothing removed');
        assert_same('Second Org', g2ml_oc379_name($db, $set['second']), 'Nothing removed');
    }
    finally
    {
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

test('org choice #379: after the breach response cancels a link, the new question is about the organisation the person is in now', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();

    // Always cleaned up.
    try
    {
        // A waiting question about First Org on a request not yet carried out.
        $set = g2ml_oc379_setup($db, $world);
        $requestUID = (int) g2ml_requestDataDeletion($set['person'], null, 'off')['requestUID'];
        g2ml_oc379_question($db, $requestUID, $set['first']);

        // They move, then the breach response cancels every link.
        g2ml_oc379_move($db, $set['person'], $set['second']);
        assert_true(is_array(g2ml_orgChoiceCancelLinks()), 'The links are cancelled');

        // The erasure asks again, about Second Org.
        g2ml_oc379_mailer(true);
        assert_true(g2ml_processDataDeletion($requestUID, $set['actor']), 'Erased');
        assert_same('Second Org', $GLOBALS['g2ml_oc379_mail'][0]['data']['orgName'], 'About Second Org');
        assert_same($set['second'], g2ml_oc379_request($db, $requestUID)['orgChoiceOrgHandle'], 'Recorded with it');
        assert_same('First Org', g2ml_oc379_name($db, $set['first']), 'First Org is not touched');
    }
    finally
    {
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

// ============================================================================
// (3) Answers and questions saved before the organisation was recorded
// ============================================================================

test('org choice #379: an old "remove" with no organisation recorded is not used; the person is asked by e-mail instead', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();

    // Always cleaned up.
    try
    {
        // A "remove" saved before migration 059.
        $set = g2ml_oc379_setup($db, $world);
        $requestUID = (int) g2ml_requestDataDeletion($set['person'], null, 'off', 'remove', $set['first'])['requestUID'];
        g2ml_oc379_run($db, 'UPDATE `tblDataDeletionRequests` SET `orgChoiceOrgHandle` = NULL WHERE `requestUID` = ?', [$requestUID]);

        // The erasure.
        g2ml_oc379_mailer(true);
        assert_true(g2ml_processDataDeletion($requestUID, $set['actor']), 'Erased');

        // Not removed on the strength of an answer that may be about another organisation.
        assert_same('First Org', g2ml_oc379_name($db, $set['first']), 'Not removed');
        assert_same('First Org', $GLOBALS['g2ml_oc379_mail'][0]['data']['orgName'], 'Asked again, naming the organisation');
        assert_same($set['first'], g2ml_oc379_request($db, $requestUID)['orgChoiceOrgHandle'], 'This time it is recorded');
    }
    finally
    {
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

test('org choice #379: an old "keep" with no organisation recorded is kept: keeping removes nothing', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();

    // Always cleaned up.
    try
    {
        // A "keep" saved before migration 059.
        $set = g2ml_oc379_setup($db, $world);
        $requestUID = (int) g2ml_requestDataDeletion($set['person'], null, 'off', 'keep', $set['first'])['requestUID'];
        g2ml_oc379_run($db, 'UPDATE `tblDataDeletionRequests` SET `orgChoiceOrgHandle` = NULL WHERE `requestUID` = ?', [$requestUID]);

        // The erasure.
        g2ml_oc379_mailer(true);
        assert_true(g2ml_processDataDeletion($requestUID, $set['actor']), 'Erased');
        assert_same('First Org', g2ml_oc379_name($db, $set['first']), 'Kept');
        assert_same(0, count($GLOBALS['g2ml_oc379_mail']), 'Nobody is asked again');
    }
    finally
    {
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

test('org choice #379: an old waiting question with no organisation recorded is replaced before the erasure', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();

    // Always cleaned up.
    try
    {
        // A question e-mailed before migration 059, on a request not yet carried out.
        $set = g2ml_oc379_setup($db, $world);
        $requestUID = (int) g2ml_requestDataDeletion($set['person'], null, 'off')['requestUID'];
        $oldToken = g2ml_oc379_question($db, $requestUID, null);

        // The erasure.
        g2ml_oc379_mailer(true);
        assert_true(g2ml_processDataDeletion($requestUID, $set['actor']), 'Erased');
        assert_same(1, count($GLOBALS['g2ml_oc379_mail']), 'A new question is sent');
        assert_same($set['first'], g2ml_oc379_request($db, $requestUID)['orgChoiceOrgHandle'], 'Recording the organisation');
        assert_same(null, g2ml_orgChoiceFind($oldToken), 'The old link no longer works');
        assert_same('First Org', g2ml_oc379_name($db, $set['first']), 'Nothing removed yet');
    }
    finally
    {
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

test('org choice #379: after erasure, an old question answered from the page is carried out for the organisation it showed; one left to its deadline removes nothing', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();

    // Always cleaned up.
    try
    {
        // Erased with the question e-mailed, as code before #379 left it (no organisation recorded).
        $set = g2ml_oc379_setup($db, $world);
        $requestUID = (int) g2ml_requestDataDeletion($set['person'], null, 'off')['requestUID'];
        g2ml_oc379_mailer(true);
        assert_true(g2ml_processDataDeletion($requestUID, $set['actor']), 'Erased');
        $token = g2ml_oc379_mailed_token();
        g2ml_oc379_run($db, 'UPDATE `tblDataDeletionRequests` SET `orgChoiceOrgHandle` = NULL WHERE `requestUID` = ?', [$requestUID]);

        // Answered remove on the page, which named First Org: saved with it, and carried out.
        assert_same('First Org', g2ml_orgChoiceFind($token)['orgName'], 'The page names First Org');
        assert_same('removed', g2ml_orgChoiceAnswer($token, 'remove'), 'Carried out');
        assert_same('[DELETED]', g2ml_oc379_name($db, $set['first']), 'First Org\'s details are removed');
        $row = g2ml_oc379_request($db, $requestUID);
        assert_same('remove', $row['orgChoice'], 'The answer is saved');
        assert_same($set['first'], $row['orgChoiceOrgHandle'], 'With the organisation the page showed');

        // An old question left to its deadline: nothing records its organisation, so nothing is removed.
        $other = g2ml_oc379_org($db, $world, 'Other Org');
        $second = g2ml_oc379_user($db, $world, 'q', $other);
        g2ml_oc379_run($db, 'UPDATE `tblUsers` SET `isActive` = 0 WHERE `userUID` = ?', [$second]);
        $secondUID = g2ml_oc379_insert($db, 'tblDataDeletionRequests', ['userUID' => $second, 'requestType' => 'deletion', 'status' => 'completed']);
        g2ml_oc379_question($db, $secondUID, null, -1);
        g2ml_orgChoiceApplyExpired(50, microtime(true) + 10);
        assert_same('Other Org', g2ml_oc379_name($db, $other), 'Not removed at the deadline');
        assert_same(null, g2ml_oc379_request($db, $secondUID)['orgChoiceDeadline'], 'Closed');
        $notice = g2ml_oc379_row($db, "SELECT COUNT(*) AS `n` FROM `tblActivityLog` WHERE `logAction` = 'org_choice_unconfirmed' AND JSON_UNQUOTE(JSON_EXTRACT(`logData`, '$.requestUID')) = ?", [$secondUID]);
        assert_same(1, (int) $notice['n'], 'Recorded in the activity log (D-114: the logs are enough)');

        // The same reached through the page after its deadline: the page says nothing was removed.
        $third = g2ml_oc379_user($db, $world, 'r', $other);
        g2ml_oc379_run($db, 'UPDATE `tblUsers` SET `isActive` = 0 WHERE `userUID` = ?', [$third]);
        $thirdUID = g2ml_oc379_insert($db, 'tblDataDeletionRequests', ['userUID' => $third, 'requestType' => 'deletion', 'status' => 'completed']);
        $lateToken = g2ml_oc379_question($db, $thirdUID, null, -1);
        assert_same('expired_unconfirmed', g2ml_orgChoiceAnswer($lateToken, 'keep'), 'The page is told nothing could be removed');
        assert_same('Other Org', g2ml_oc379_name($db, $other), 'Still not removed');

        // "Keep" on an old question is simply kept.
        $fourth = g2ml_oc379_user($db, $world, 's', $other);
        g2ml_oc379_run($db, 'UPDATE `tblUsers` SET `isActive` = 0 WHERE `userUID` = ?', [$fourth]);
        $fourthUID = g2ml_oc379_insert($db, 'tblDataDeletionRequests', ['userUID' => $fourth, 'requestType' => 'deletion', 'status' => 'completed']);
        $keepToken = g2ml_oc379_question($db, $fourthUID, null);
        assert_same('kept', g2ml_orgChoiceAnswer($keepToken, 'keep'), 'Kept');
    }
    finally
    {
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

// ============================================================================
// (4) The data download, and a database the migration has not reached
// ============================================================================

test('org choice #379: the data download says which organisation the answer was about', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();

    // Always cleaned up.
    try
    {
        // An answer about First Org.
        $set = g2ml_oc379_setup($db, $world);
        g2ml_requestDataDeletion($set['person'], null, 'off', 'remove', $set['first']);

        // The rows the download holds.
        $rows = g2ml_exportRightsRequests($db, $set['person']);
        assert_same(1, count($rows), 'One request');
        assert_same('remove', $rows[0]['orgChoice'], 'The answer');
        assert_same($set['first'], $rows[0]['orgChoiceOrgHandle'], 'And the organisation it was about');
        assert_true(array_key_exists('orgChoiceLeftOrgs', $rows[0]), 'And any organisations left but asked to be removed');
        assert_true($rows[0]['orgChoiceAnsweredAt'] !== null, 'And when the answer was given');
    }
    finally
    {
        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});

test('org choice #379: before migration 059 runs, nothing fails and an answer that cannot be tied to an organisation removes nothing', function () use ($db): void
{
    // Fresh names.
    $world = g2ml_oc379_world();
    // Whether the column was taken away here.
    $dropped = false;

    // Always cleaned up, and the column always put back.
    try
    {
        // The person, made while the column is there.
        $set = g2ml_oc379_setup($db, $world);

        // The database as it is before the migration.
        g2ml_oc379_run($db, 'ALTER TABLE `tblDataDeletionRequests` DROP COLUMN `orgChoiceLeftOrgs`, DROP COLUMN `orgChoiceAnsweredAt`, DROP COLUMN `orgChoiceAskedAt`, DROP COLUMN `orgChoiceOrgHandle`');
        g2ml_oc379_run($db, 'ALTER TABLE `tblOrganisations` DROP COLUMN `lastJoinedAt`');
        $dropped = true;

        // The request still goes in, with the answer.
        $request = g2ml_requestDataDeletion($set['person'], null, 'off', 'remove', $set['first']);
        assert_true($request['success'], 'The request is accepted');
        $requestUID = (int) $request['requestUID'];

        // The download still works.
        $rows = g2ml_exportRightsRequests($db, $set['person']);
        assert_same('remove', $rows[0]['orgChoice'], 'The download lists the answer');

        // The erasure works, asks by e-mail, and removes nothing yet.
        g2ml_oc379_mailer(true);
        assert_true(g2ml_processDataDeletion($requestUID, $set['actor']), 'Erased');
        assert_same('First Org', g2ml_oc379_name($db, $set['first']), 'Not removed on an answer that cannot be tied to the organisation');
        assert_same(1, count($GLOBALS['g2ml_oc379_mail']), 'Asked by e-mail');

        // The answer page works, and removes nothing it cannot tie to the organisation.
        $token = g2ml_oc379_mailed_token();
        assert_same('First Org', g2ml_orgChoiceFind($token)['orgName'], 'The link finds the question');
        assert_same('unconfirmed', g2ml_orgChoiceAnswer($token, 'remove'), 'Saved, not carried out');
        assert_same('First Org', g2ml_oc379_name($db, $set['first']), 'Still not removed');
        g2ml_oc379_run($db, "DELETE FROM `tblActivityLog` WHERE `logAction` = 'org_choice_unconfirmed' AND JSON_UNQUOTE(JSON_EXTRACT(`logData`, '$.requestUID')) = ?", [$requestUID]);
    }
    finally
    {
        // The columns back, exactly as migration 059 adds them.
        if ($dropped)
        {
            // Put the first back.
            g2ml_oc379_run(
                $db,
                "ALTER TABLE `tblDataDeletionRequests` ADD COLUMN `orgChoiceOrgHandle` VARCHAR(50) DEFAULT NULL
                 COMMENT 'Deletion requests only (#379): the organisation the answer in orgChoice, or the waiting e-mailed question, is about. NULL = not recorded (saved before migration 059)'
                 AFTER `orgChoice`"
            );
            // The question time.
            g2ml_oc379_run(
                $db,
                "ALTER TABLE `tblDataDeletionRequests` ADD COLUMN `orgChoiceAskedAt` DATETIME DEFAULT NULL
                 COMMENT 'Deletion requests only (#379, D-119): when the e-mailed question in orgChoiceTokenHash or orgChoiceDeadline was asked. NULL = no question, or asked before migration 059'
                 AFTER `orgChoiceOrgHandle`"
            );
            // The answer time.
            g2ml_oc379_run(
                $db,
                "ALTER TABLE `tblDataDeletionRequests` ADD COLUMN `orgChoiceAnsweredAt` DATETIME DEFAULT NULL
                 COMMENT 'Deletion requests only (#379, D-115): when the answer in orgChoice was given. NULL = no answer, or saved before migration 059'
                 AFTER `orgChoiceAskedAt`"
            );
            // The list of left organisations.
            g2ml_oc379_run(
                $db,
                "ALTER TABLE `tblDataDeletionRequests` ADD COLUMN `orgChoiceLeftOrgs` TEXT DEFAULT NULL
                 COMMENT 'Deletion requests only (#379, D-113, D-115): JSON list of organisations the person has left whose details they asked to remove, each with when they answered. Each is carried out at erasure only if nobody else has been in it since; never applied to another organisation'
                 AFTER `orgChoiceAnsweredAt`"
            );
            // When somebody last joined an organisation.
            g2ml_oc379_run(
                $db,
                "ALTER TABLE `tblOrganisations` ADD COLUMN `lastJoinedAt` DATETIME DEFAULT NULL
                 COMMENT 'When somebody last joined this organisation through an invitation (#379, D-115). A \"remove\" answer given before this by a person who has since left is not carried out. NULL = nobody since migration 059'
                 AFTER `removedAt`"
            );
        }

        // Remove the rows.
        g2ml_oc379_cleanup($db, $world);
    }
});
