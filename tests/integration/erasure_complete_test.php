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
 * 🧪 Integration tests — #247 account erasure leaves no personal data behind
 * ============================================================================
 *
 * Builds one person with personal data in every place issue #247 lists (the
 * account row, sessions, social sign-ins, passkeys, the activity log including
 * rows with no userUID, the error log, consent records, API keys and their
 * request log, invitations, the deletion request's reason and an export file),
 * plus other people whose data must NOT change, then erases the person through
 * the real g2ml_requestDataDeletion() and g2ml_processDataDeletion()
 * (web/_functions/data_rights.php) against a real database.
 *
 * Also checks that a failure part-way rolls everything back, that a second run
 * is harmless, and that the retention sweep no longer skips a row that has
 * '0.0.0.0' as its IP address but still holds a browser string.
 *
 * Every case creates its own uniquely-marked rows and removes them again.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.2.0 — Phase 8 (#247)
 * ============================================================================
 */

declare(strict_types=1);

// ----------------------------------------------------------------------------
// $db is provided by run_integration.php's script scope (a connected mysqli).
// ----------------------------------------------------------------------------
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

// ----------------------------------------------------------------------------
// Point the application DB layer (getDB) at the same throwaway server. Each
// constant is guarded so this file composes with its siblings.
// ----------------------------------------------------------------------------
$g2mlErase247Settings = [
    'DB_HOST' => ['G2ML_TEST_DB_HOST', '127.0.0.1'],
    'DB_USER' => ['G2ML_TEST_DB_USER', 'root'],
    'DB_NAME' => ['G2ML_TEST_DB_NAME', 'mwtools_Go2MyLink'],
];

foreach ($g2mlErase247Settings as $g2mlErase247Constant => $g2mlErase247Source)
{
    if (!defined($g2mlErase247Constant))
    {
        $g2mlErase247Value = getenv($g2mlErase247Source[0]);

        if ($g2mlErase247Value === false || $g2mlErase247Value === '')
        {
            $g2mlErase247Value = $g2mlErase247Source[1];
        }

        define($g2mlErase247Constant, $g2mlErase247Value);
    }
}

if (!defined('DB_PORT'))
{
    $g2mlErase247Port = getenv('G2ML_TEST_DB_PORT');

    if ($g2mlErase247Port === false || $g2mlErase247Port === '')
    {
        $g2mlErase247Port = '3306';
    }

    define('DB_PORT', (int) $g2mlErase247Port);
}

if (!defined('DB_PASS'))
{
    $g2mlErase247Pass = getenv('G2ML_TEST_DB_PASS');

    if ($g2mlErase247Pass === false)
    {
        $g2mlErase247Pass = '';
    }

    define('DB_PASS', $g2mlErase247Pass);
}

if (!defined('DB_CHARSET'))
{
    define('DB_CHARSET', 'utf8mb4');
}

// Export files live under G2ML_UPLOADS/exports; the repository is mounted
// read-only in the test container, so use the system temporary folder.
if (!defined('G2ML_UPLOADS'))
{
    $g2mlErase247Uploads = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml_it_uploads';

    if (!is_dir($g2mlErase247Uploads))
    {
        mkdir($g2mlErase247Uploads, 0750, true);
    }

    define('G2ML_UPLOADS', $g2mlErase247Uploads);
}

if (!is_dir(G2ML_UPLOADS . DIRECTORY_SEPARATOR . 'exports'))
{
    mkdir(G2ML_UPLOADS . DIRECTORY_SEPARATOR . 'exports', 0750, true);
}

$g2mlErase247FunctionsDir = dirname(__DIR__, 2) . '/web/_functions';

require_once $g2mlErase247FunctionsDir . '/db_connect.php';
require_once $g2mlErase247FunctionsDir . '/db_query.php';
require_once $g2mlErase247FunctionsDir . '/security.php';
require_once $g2mlErase247FunctionsDir . '/settings.php';
require_once $g2mlErase247FunctionsDir . '/activity_logger.php';
require_once $g2mlErase247FunctionsDir . '/error_handler.php';
require_once $g2mlErase247FunctionsDir . '/data_rights.php';
require_once $g2mlErase247FunctionsDir . '/session.php';
require_once $g2mlErase247FunctionsDir . '/cron.php';

// ----------------------------------------------------------------------------
// Helpers (prepared statements throughout).
// ----------------------------------------------------------------------------

/**
 * Run one prepared statement and return the insert ID.
 *
 * @param  mysqli            $db
 * @param  string            $sql
 * @param  array<int, mixed> $params
 * @return int
 */
function g2ml_erase247_run(mysqli $db, string $sql, array $params = []): int
{
    $statement = mysqli_prepare($db, $sql);

    if ($statement === false)
    {
        throw new RuntimeException('Prepare failed: ' . mysqli_error($db));
    }

    if (mysqli_stmt_execute($statement, $params) === false)
    {
        throw new RuntimeException('Execute failed: ' . mysqli_stmt_error($statement));
    }

    $insertID = (int) mysqli_stmt_insert_id($statement);
    mysqli_stmt_close($statement);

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
function g2ml_erase247_row(mysqli $db, string $sql, array $params = []): ?array
{
    $statement = mysqli_prepare($db, $sql);

    if ($statement === false || mysqli_stmt_execute($statement, $params) === false)
    {
        throw new RuntimeException('Query failed: ' . mysqli_error($db));
    }

    $row = mysqli_fetch_assoc(mysqli_stmt_get_result($statement));
    mysqli_stmt_close($statement);

    return $row;
}

/**
 * Count rows.
 */
function g2ml_erase247_count(mysqli $db, string $sql, array $params = []): int
{
    $row = g2ml_erase247_row($db, $sql, $params);

    return (int) $row['n'];
}

/**
 * Insert a row into a table from column => value pairs. Column names come
 * only from this test file.
 *
 * @param  mysqli               $db
 * @param  string               $table
 * @param  array<string, mixed> $values
 * @return int
 */
function g2ml_erase247_insert(mysqli $db, string $table, array $values): int
{
    $columns = [];

    foreach (array_keys($values) as $column)
    {
        $columns[] = '`' . $column . '`';
    }

    $sql = 'INSERT INTO `' . $table . '` (' . implode(', ', $columns) . ') VALUES ('
        . implode(', ', array_fill(0, count($values), '?')) . ')';

    return g2ml_erase247_run($db, $sql, array_values($values));
}

function g2ml_erase247_world(): array
{
    return ['marker' => 'er' . bin2hex(random_bytes(5)), 'users' => [], 'orgs' => [], 'files' => [], 'triggers' => []];
}

function g2ml_erase247_user(mysqli $db, array &$world, string $suffix, string $orgHandle = '[default]'): int
{
    $userUID = g2ml_erase247_insert($db, 'tblUsers', [
        'orgHandle'    => $orgHandle,
        'username'     => $world['marker'] . $suffix,
        'email'        => $world['marker'] . $suffix . '@erasure247.test',
        'passwordHash' => 'hash-' . $suffix,
        'firstName'    => 'First' . $suffix,
        'lastName'     => 'Last' . $suffix,
        'displayName'  => 'Display' . $suffix,
        'isActive'     => 1,
    ]);
    $world['users'][] = $userUID;

    return $userUID;
}

function g2ml_erase247_email(array $world, string $suffix): string
{
    return $world['marker'] . $suffix . '@erasure247.test';
}

function g2ml_erase247_org(mysqli $db, array &$world): string
{
    $orgHandle = $world['marker'] . 'o' . count($world['orgs']);
    g2ml_erase247_insert($db, 'tblOrganisations', [
        'orgHandle' => $orgHandle,
        'orgName'   => 'Team',
        'tierID'    => 'free',
        'isActive'  => 1,
    ]);
    $world['orgs'][] = $orgHandle;

    return $orgHandle;
}

/**
 * Insert an activity-log row. Defaults give it personal values everywhere.
 */
function g2ml_erase247_log(mysqli $db, array $overrides): int
{
    $values = array_merge([
        'logAction'        => 'login',
        'logStatus'        => 'success',
        'userUID'          => null,
        'requestPath'      => '/login',
        'requestReferer'   => 'https://mail.example.com/inbox',
        'requestUserAgent' => 'Mozilla/5.0 (Person) Browser/1.2',
        'browserName'      => 'Browser',
        'browserVersion'   => '1.2',
        'osName'           => 'System',
        'osVersion'        => '9.9',
        'deviceType'       => 'desktop',
        'ipAddress'        => '203.0.113.47',
        'countryCode'      => 'GB',
        'cityName'         => 'Town',
        'logData'          => null,
    ], $overrides);

    $logUID = g2ml_erase247_insert($db, 'tblActivityLog', $values);

    // Remembered for clean-up: after erasure many rows carry nothing that
    // would find them again.
    $GLOBALS['g2ml_erase247_logUIDs'][] = $logUID;

    return $logUID;
}

function g2ml_erase247_fetch_log(mysqli $db, int $logUID): array
{
    $row = g2ml_erase247_row($db, 'SELECT * FROM `tblActivityLog` WHERE `logUID` = ?', [$logUID]);

    if ($row === null)
    {
        throw new RuntimeException('Activity row missing: ' . $logUID);
    }

    return $row;
}

/**
 * Decode a row's logData into an array.
 */
function g2ml_erase247_data(array $row): array
{
    if ($row['logData'] === null)
    {
        return [];
    }

    $decoded = json_decode((string) $row['logData'], true);

    if (!is_array($decoded))
    {
        return [];
    }

    return $decoded;
}

/**
 * An array with its keys sorted, because MySQL stores JSON object keys in
 * its own order.
 */
function g2ml_erase247_sorted(array $values): array
{
    ksort($values);

    return $values;
}

/**
 * Request deletion (with a reason) and carry it out.
 */
function g2ml_erase247_erase(int $userUID, int $actorUID, string $linkChoice = 'off', ?string $orgChoice = null): bool
{
    // Like the Delete Account page, the answer is sent with the organisation it
    // is about: one without it is not stored (#379).
    $shown = g2ml_erase247_row(getDB(), 'SELECT `orgHandle` FROM `tblUsers` WHERE `userUID` = ?', [$userUID]);
    // The person's organisation, as the page would show it.
    $shownOrgHandle = null;

    // The account is there.
    if ($shown !== null)
    {
        // Its organisation.
        $shownOrgHandle = (string) $shown['orgHandle'];
    }

    $result = g2ml_requestDataDeletion($userUID, 'I am Salem874 and I am leaving', $linkChoice, $orgChoice, $shownOrgHandle);
    assert_true($result['success'], 'The deletion request is accepted');

    return g2ml_processDataDeletion((int) $result['requestUID'], $actorUID);
}

function g2ml_erase247_cleanup(mysqli $db, array $world): void
{
    unset($GLOBALS['g2ml_orgChoiceMailer']);

    $like = '%' . $world['marker'] . '%';

    foreach ($world['triggers'] ?? [] as $trigger)
    {
        mysqli_query($db, 'DROP TRIGGER IF EXISTS `' . $trigger . '`');
    }

    g2ml_erase247_run($db, 'DELETE FROM `tblShortURLs` WHERE `shortCode` LIKE ?', [$like]);
    g2ml_erase247_run($db, 'DELETE FROM `tblErrorLog` WHERE `errorTitle` LIKE ?', ['%' . $world['marker'] . '%']);
    g2ml_erase247_run($db, 'DELETE FROM `tblActivityLog` WHERE `logAction` LIKE ? OR `shortCode` LIKE ?', [$world['marker'] . '%', $like]);

    foreach ($GLOBALS['g2ml_erase247_logUIDs'] ?? [] as $logUID)
    {
        g2ml_erase247_run($db, 'DELETE FROM `tblActivityLog` WHERE `logUID` = ?', [$logUID]);
    }

    $GLOBALS['g2ml_erase247_logUIDs'] = [];

    foreach ($world['users'] as $userUID)
    {
        g2ml_erase247_run($db, 'DELETE FROM `tblActivityLog` WHERE `userUID` = ?', [$userUID]);
        g2ml_erase247_run($db, 'DELETE FROM `tblAPIRequestLog` WHERE `apiKeyUID` IN (SELECT `apiKeyUID` FROM `tblAPIKeys` WHERE `userUID` = ?)', [$userUID]);
        g2ml_erase247_run($db, 'DELETE FROM `tblAPIKeys` WHERE `userUID` = ?', [$userUID]);
        g2ml_erase247_run($db, 'DELETE FROM `tblOrgInvitations` WHERE `invitedByUserUID` = ?', [$userUID]);
        g2ml_erase247_run($db, 'DELETE FROM `tblDataDeletionRequests` WHERE `userUID` = ? OR `processedByUserUID` = ?', [$userUID, $userUID]);
        g2ml_erase247_run($db, 'DELETE FROM `tblLinksPages` WHERE `userUID` = ?', [$userUID]);
        g2ml_erase247_run($db, 'DELETE FROM `tblErrorLog` WHERE `userUID` = ?', [$userUID]);
    }

    g2ml_erase247_run($db, 'DELETE FROM `tblAPIRequestLog` WHERE `endpoint` LIKE ?', [$world['marker'] . '%']);

    foreach ($world['users'] as $userUID)
    {
        g2ml_erase247_run($db, 'DELETE FROM `tblUsers` WHERE `userUID` = ?', [$userUID]);
    }

    foreach ($world['orgs'] as $orgHandle)
    {
        g2ml_erase247_run($db, 'DELETE FROM `tblOrgInvitations` WHERE `orgHandle` = ?', [$orgHandle]);
        g2ml_erase247_run($db, 'DELETE FROM `tblOrgShortDomains` WHERE `orgHandle` = ?', [$orgHandle]);
        g2ml_erase247_run($db, 'DELETE FROM `tblOrgDomains` WHERE `orgHandle` = ?', [$orgHandle]);
        g2ml_erase247_run($db, 'DELETE FROM `tblOrganisations` WHERE `orgHandle` = ?', [$orgHandle]);
    }

    foreach ($world['files'] as $file)
    {
        if (is_file($file))
        {
            unlink($file);
        }
    }
}

/**
 * Build the person ("p") with personal data everywhere, a team-mate ("t") in
 * a shared organisation, and an unrelated person ("x"). Returns the IDs the
 * cases check.
 */
function g2ml_erase247_build(mysqli $db, array &$world): array
{
    $marker = $world['marker'];
    $team   = g2ml_erase247_org($db, $world);
    $person = g2ml_erase247_user($db, $world, 'p', $team);
    $mate   = g2ml_erase247_user($db, $world, 't', $team);
    $other  = g2ml_erase247_user($db, $world, 'x');
    $actor  = g2ml_erase247_user($db, $world, 'a');
    $email  = g2ml_erase247_email($world, 'p');

    g2ml_erase247_run(
        $db,
        'UPDATE `tblUsers` SET `lastLoginIP` = \'203.0.113.47\', `lastLoginAt` = NOW(), `userNotes` = \'Called Salem874 about a refund\', '
        . '`suspendedReason` = \'Spoke to Salem874\', `timezone` = \'Europe/London\', `locale` = \'fr-FR\', `twoFactorEnabled` = 1, '
        . '`twoFactorSecret` = \'secret\', `twoFactorRecoveryCodes` = \'["a"]\', `emailVerifyToken` = \'tok1\', '
        . '`passwordResetToken` = \'tok2\', `emailVerified` = 1, `emailVerifiedAt` = NOW() WHERE `userUID` = ?',
        [$person]
    );

    // Sign-in records.
    foreach ([$person, $mate] as $owner)
    {
        g2ml_erase247_insert($db, 'tblUserSessions', [
            'userUID' => $owner, 'sessionToken' => $marker . 's' . $owner, 'ipAddress' => '203.0.113.47',
            'userAgent' => 'Agent', 'deviceInfo' => 'Phone', 'expiresAt' => '2099-01-01 00:00:00',
        ]);
    }

    g2ml_erase247_insert($db, 'tblUserSocialLogins', [
        'userUID' => $person, 'provider' => 'google', 'providerUserID' => $marker, 'providerEmail' => $email,
    ]);
    g2ml_erase247_insert($db, 'tblUserPassKeys', [
        'userUID' => $person, 'credentialID' => $marker, 'publicKey' => 'key', 'deviceName' => 'Salem874 phone',
    ]);

    // Links: one of their own, one in the team.
    g2ml_erase247_insert($db, 'tblShortURLs', [
        'orgHandle' => '[default]', 'shortCode' => $marker . 'own', 'destinationURL' => 'https://example.com/own',
        'createdByUserUID' => $person, 'isActive' => 1,
    ]);
    g2ml_erase247_insert($db, 'tblShortURLs', [
        'orgHandle' => $team, 'shortCode' => $marker . 'team', 'destinationURL' => 'https://example.com/team',
        'createdByUserUID' => $person, 'isActive' => 1,
    ]);

    // Their LinksPage, and somebody else's.
    $page      = g2ml_erase247_insert($db, 'tblLinksPages', ['userUID' => $person, 'orgHandle' => $team, 'slug' => $marker . 'page', 'pageTitle' => 'Salem874']);
    $otherPage = g2ml_erase247_insert($db, 'tblLinksPages', ['userUID' => $other, 'orgHandle' => '[default]', 'slug' => $marker . 'other', 'pageTitle' => 'Other']);

    $logs = [];

    // The person's own rows.
    $logs['ownLogin'] = g2ml_erase247_log($db, ['userUID' => $person, 'logData' => json_encode(['email' => $email, 'attempts' => 2])]);
    $logs['ownCreate'] = g2ml_erase247_log($db, [
        'userUID' => $person, 'logAction' => 'create_linkspage', 'destinationURL' => 'https://example.com/private',
        'logData' => json_encode(['pageUID' => $page, 'slug' => $marker . 'page']),
    ]);
    $logs['ownClick'] = g2ml_erase247_log($db, [
        'userUID' => $person, 'logAction' => 'redirect', 'shortCode' => $marker . 'theirs',
        'requestPath' => '/' . $marker . 'theirs', 'logData' => json_encode(['trackingParams' => ['utm_source' => 'news']]),
    ]);
    $logs['ownTeamEdit'] = g2ml_erase247_log($db, [
        'userUID' => $person, 'logAction' => 'edit_link', 'orgHandle' => $team, 'shortCode' => $marker . 'team',
        'destinationURL' => 'https://example.com/team',
    ]);
    // What they did to somebody else: kept as a record (#325, review).
    $logs['ownAudit'] = g2ml_erase247_log($db, [
        'userUID' => $person, 'logAction' => 'change_org_member_role', 'orgHandle' => $team,
        'logData' => json_encode(['orgHandle' => $team, 'targetUserUID' => $mate, 'newRole' => 'Admin']),
    ]);
    $logs['ownStaff'] = g2ml_erase247_log($db, [
        'userUID' => $person, 'logAction' => 'staff_link_disabled', 'shortCode' => $marker . 'theirs',
        'logData' => json_encode(['reason' => 'Phishing']),
    ]);

    // Rows without the person's userUID that still name them.
    $logs['reset'] = g2ml_erase247_log($db, ['logAction' => 'password_reset_request', 'logData' => json_encode(['email' => $email])]);
    $logs['sent'] = g2ml_erase247_log($db, ['logAction' => 'send_email', 'logData' => json_encode(['recipient' => strtoupper($email), 'template' => 'verify_email', 'subject' => 'Verify'])]);
    $logs['invite'] = g2ml_erase247_log($db, [
        'userUID' => $mate, 'logAction' => 'invite_org_member', 'ipAddress' => '198.51.100.9',
        'logData' => json_encode(['orgHandle' => $team, 'email' => $email, 'role' => 'User']),
    ]);
    $logs['path'] = g2ml_erase247_log($db, ['logAction' => 'page_view', 'requestPath' => '/login?email=' . rawurlencode($email) . '&x=1']);
    $logs['apiCreate'] = g2ml_erase247_log($db, [
        'logAction' => 'create_link', 'orgHandle' => '[default]', 'shortCode' => $marker . 'own',
        'destinationURL' => 'https://example.com/own',
    ]);
    $logs['teamCreate'] = g2ml_erase247_log($db, [
        'logAction' => 'create_link', 'orgHandle' => $team, 'shortCode' => $marker . 'team',
        'destinationURL' => 'https://example.com/team',
    ]);
    // Real lnks.page paths: the page is served at /<slug>.
    $logs['pageView'] = g2ml_erase247_log($db, [
        'logAction' => 'linkspage_view', 'requestDomain' => 'lnks.page', 'requestPath' => '/' . $marker . 'page',
        'logData' => json_encode(['slug' => $marker . 'page', 'pageUID' => $page]),
    ]);
    $logs['pageRefused'] = g2ml_erase247_log($db, [
        'logAction' => 'linkspage_agegate', 'logStatus' => 'invalid_csrf', 'requestDomain' => 'lnks.page',
        'requestPath' => '/' . strtoupper($marker) . 'PAGE?utm_source=bio',
        'logData' => json_encode(['slug' => $marker . 'page']),
    ]);

    // A page they deleted earlier (review round 2, finding 3): its own
    // management row and a view of it keep its old address in logData.
    $oldPageUID = $page + 100000;
    $logs['oldPageCreate'] = g2ml_erase247_log($db, [
        'userUID' => $person, 'logAction' => 'create_linkspage',
        'logData' => json_encode(['pageUID' => $oldPageUID, 'slug' => $marker . 'gone']),
    ]);
    $logs['oldPageView'] = g2ml_erase247_log($db, [
        'logAction' => 'linkspage_view', 'requestDomain' => 'lnks.page', 'requestPath' => '/' . $marker . 'gone',
        'logData' => json_encode(['slug' => $marker . 'gone', 'pageUID' => $oldPageUID]),
    ]);
    // The same old address with no page number: it may be somebody else's
    // page now, so it stays.
    $logs['oldSlugOnly'] = g2ml_erase247_log($db, [
        'logAction' => 'linkspage_view', 'logStatus' => 'not_found', 'requestDomain' => 'lnks.page',
        'requestPath' => '/' . $marker . 'gone', 'logData' => json_encode(['slug' => $marker . 'gone']),
    ]);

    // Old history moved from the previous system (#317, D-038).
    $logs['moved'] = g2ml_erase247_log($db, [
        'userUID' => $person, 'logAction' => 'old_action',
        'logData' => json_encode(['legacy_logUID' => 77, 'logUser' => $marker . 'p', 'custAPIKey' => 'OLDKEY123', 'toolID' => '4',
            'logReqIPHex' => 'C6336407', 'logReqData' => 'user=' . $marker . 'p&key=OLDKEY123']),
    ]);

    // A click on somebody's link carrying their address as a parameter
    // (review round 2, finding 2): the link owner's statistics stay.
    $logs['clickParam'] = g2ml_erase247_log($db, [
        'logAction' => 'redirect', 'shortCode' => $marker . 'else', 'requestPath' => '/' . $marker . 'else?ref=' . rawurlencode($email),
    ]);

    // Rows that must NOT change.
    $logs['nearLeft'] = g2ml_erase247_log($db, ['logAction' => 'login', 'logData' => json_encode(['email' => 'jim' . $email])]);
    $logs['nearRight'] = g2ml_erase247_log($db, ['logAction' => 'login', 'logData' => json_encode(['email' => $email . '.au'])]);
    $logs['mate'] = g2ml_erase247_log($db, ['userUID' => $mate, 'logData' => json_encode(['email' => g2ml_erase247_email($world, 't')])]);
    $logs['otherView'] = g2ml_erase247_log($db, [
        'logAction' => 'linkspage_view', 'requestDomain' => 'lnks.page', 'requestPath' => '/' . $marker . 'other',
        'logData' => json_encode(['slug' => $marker . 'other', 'pageUID' => $otherPage]),
    ]);
    // Somebody else's address beginning with theirs.
    $logs['longerSlug'] = g2ml_erase247_log($db, [
        'logAction' => 'linkspage_view', 'logStatus' => 'not_found', 'requestDomain' => 'lnks.page',
        'requestPath' => '/' . $marker . 'pages', 'logData' => json_encode(['slug' => $marker . 'pages']),
    ]);
    // Somebody else's address that only differs by an apostrophe (#247 review).
    $logs['apostrophe'] = g2ml_erase247_log($db, ['logAction' => 'login', 'logData' => json_encode(['email' => "o'" . $email])]);

    // Error log.
    $errors = [];
    $errors['own'] = g2ml_erase247_insert($db, 'tblErrorLog', [
        'errorSeverity' => 'error', 'errorTitle' => $marker . ' failed for ' . $email, 'errorDetail' => 'User ' . $marker . 'p did a thing',
        'requestURL' => '/profile', 'requestHeaders' => json_encode(['User-Agent' => 'Agent']), 'ipAddress' => '203.0.113.47', 'userUID' => $person,
    ]);
    $errors['duplicate'] = g2ml_erase247_insert($db, 'tblErrorLog', [
        'errorSeverity' => 'error', 'errorTitle' => $marker . ' duplicate', 'errorDetail' => "Duplicate entry '" . $email . "' for key 'UQ_email'",
        'ipAddress' => '198.51.100.20', 'requestHeaders' => json_encode(['User-Agent' => 'Agent']), 'requestURL' => '/register',
    ]);
    $errors['elsewhere'] = g2ml_erase247_insert($db, 'tblErrorLog', [
        'errorSeverity' => 'error', 'errorTitle' => $marker . ' elsewhere', 'errorDetail' => 'Bad value ' . $email,
        'ipAddress' => '198.51.100.21', 'requestURL' => '/api/v1/urls',
    ]);
    $errors['mateMention'] = g2ml_erase247_insert($db, 'tblErrorLog', [
        'errorSeverity' => 'error', 'errorTitle' => $marker . ' mate', 'errorDetail' => 'Could not invite ' . $email,
        'ipAddress' => '198.51.100.9', 'userUID' => $mate,
    ]);
    $errors['near'] = g2ml_erase247_insert($db, 'tblErrorLog', [
        'errorSeverity' => 'error', 'errorTitle' => $marker . ' near', 'errorDetail' => "Duplicate entry 'jim" . $email . "'",
    ]);

    // Consent.
    $consent = g2ml_erase247_insert($db, 'tblConsentRecords', [
        'userUID' => $person, 'sessionID' => $marker . 'sess', 'consentType' => 'analytics', 'consentGiven' => 1,
        'consentMethod' => 'banner', 'ipAddress' => '203.0.113.47', 'userAgent' => 'Agent', 'jurisdiction' => 'UK', 'consentVersion' => '2.0',
    ]);

    // API keys and their request log: their own key, a key they made for the
    // team, and the team-mate's key.
    $prefix   = substr($marker, 0, 9);
    $key      = g2ml_erase247_insert($db, 'tblAPIKeys', ['userUID' => $person, 'apiKey' => $marker . 'k1', 'apiKeyPrefix' => $prefix . '1', 'keyName' => 'Salem874 key']);
    $teamKey  = g2ml_erase247_insert($db, 'tblAPIKeys', ['userUID' => $person, 'orgHandle' => $team, 'apiKey' => $marker . 'k3', 'apiKeyPrefix' => $prefix . '3', 'keyName' => 'Salem874 team key']);
    $mateKey  = g2ml_erase247_insert($db, 'tblAPIKeys', ['userUID' => $mate, 'orgHandle' => $team, 'apiKey' => $marker . 'k2', 'apiKeyPrefix' => $prefix . '2']);
    $apiLog   = g2ml_erase247_insert($db, 'tblAPIRequestLog', ['apiKeyUID' => $key, 'endpoint' => $marker . '/urls', 'httpMethod' => 'POST', 'responseCode' => 201, 'ipAddress' => '203.0.113.47', 'userAgent' => 'Agent', 'requestBody' => json_encode(['title' => 'Salem874'])]);
    $teamLog  = g2ml_erase247_insert($db, 'tblAPIRequestLog', ['apiKeyUID' => $teamKey, 'endpoint' => $marker . '/urls', 'httpMethod' => 'POST', 'responseCode' => 201, 'ipAddress' => '203.0.113.47', 'userAgent' => 'Agent', 'requestBody' => json_encode(['url' => 'https://example.com/team'])]);
    $mateLog  = g2ml_erase247_insert($db, 'tblAPIRequestLog', ['apiKeyUID' => $mateKey, 'endpoint' => $marker . '/urls', 'httpMethod' => 'POST', 'responseCode' => 201, 'ipAddress' => '198.51.100.9', 'userAgent' => 'Agent']);

    // Invitations: to the person, by the person, and unrelated.
    $inviteTo = g2ml_erase247_insert($db, 'tblOrgInvitations', [
        'orgHandle' => $team, 'email' => $email, 'invitationToken' => $marker . 'i1', 'invitedByUserUID' => $mate, 'expiresAt' => '2099-01-01 00:00:00',
    ]);
    $inviteBy = g2ml_erase247_insert($db, 'tblOrgInvitations', [
        'orgHandle' => $team, 'email' => $marker . 'friend@erasure247.test', 'invitationToken' => $marker . 'i2', 'invitedByUserUID' => $person, 'expiresAt' => '2099-01-01 00:00:00',
    ]);

    // An export file of the person's, with its request row, and a leftover file.
    $exportPath = G2ML_UPLOADS . DIRECTORY_SEPARATOR . 'exports' . DIRECTORY_SEPARATOR . 'export_' . $person . '_20990101_000000.json';
    file_put_contents($exportPath, json_encode(['email' => $email]));
    $leftover = G2ML_UPLOADS . DIRECTORY_SEPARATOR . 'exports' . DIRECTORY_SEPARATOR . 'export_' . $person . '_20980101_000000.json';
    file_put_contents($leftover, json_encode(['email' => $email]));
    $world['files'][] = $exportPath;
    $world['files'][] = $leftover;
    // A half-written file a stopped request left (#366).
    $leftoverPart = G2ML_UPLOADS . DIRECTORY_SEPARATOR . 'exports' . DIRECTORY_SEPARATOR . 'export_' . $person . '_20970101_000000_0a1b.json.part';
    file_put_contents($leftoverPart, $email); // Their details.
    $world['files'][] = $leftoverPart; // Tidied up afterwards.
    $export = g2ml_erase247_insert($db, 'tblDataDeletionRequests', [
        'userUID' => $person, 'requestType' => 'export', 'status' => 'completed', 'exportFilePath' => $exportPath, 'exportExpiresAt' => '2099-01-01 00:00:00',
    ]);

    return [
        'team' => $team, 'person' => $person, 'mate' => $mate, 'other' => $other, 'actor' => $actor, 'email' => $email,
        'page' => $page, 'otherPage' => $otherPage, 'logs' => $logs, 'errors' => $errors, 'consent' => $consent,
        'key' => $key, 'teamKey' => $teamKey, 'mateKey' => $mateKey, 'apiLog' => $apiLog, 'teamLog' => $teamLog, 'mateLog' => $mateLog,
        'inviteTo' => $inviteTo, 'inviteBy' => $inviteBy, 'exportPath' => $exportPath, 'leftover' => $leftover, 'leftoverPart' => $leftoverPart, 'export' => $export,
    ];
}

/**
 * The connection details (IP, browser, system, device, referring page,
 * location) must be gone from an activity row.
 */
function g2ml_erase247_assert_no_connection(array $row, string $label): void
{
    assert_same('0.0.0.0', $row['ipAddress'], $label . ': no IP address');

    foreach (['requestUserAgent', 'browserName', 'browserVersion', 'osName', 'osVersion', 'deviceType', 'requestReferer', 'countryCode', 'regionCode', 'cityName'] as $column)
    {
        assert_same(null, $row[$column], $label . ': ' . $column . ' cleared');
    }
}

/**
 * A user whose email address and username are short, so that the longer
 * placeholder makes values grow.
 */
function g2ml_erase247_short_user(mysqli $db, array &$world): array
{
    for ($attempt = 0; $attempt < 50; $attempt++)
    {
        $letters  = chr(97 + random_int(0, 25)) . chr(97 + random_int(0, 25));
        $email    = $letters . '@q.io';
        $username = $letters . chr(97 + random_int(0, 25));

        $taken = g2ml_erase247_count($db, 'SELECT COUNT(*) AS `n` FROM `tblUsers` WHERE `email` = ? OR `username` = ?', [$email, $username]);

        if ($taken === 0)
        {
            $userUID = g2ml_erase247_insert($db, 'tblUsers', [
                'orgHandle' => '[default]', 'username' => $username, 'email' => $email,
                'passwordHash' => 'x', 'firstName' => 'S', 'lastName' => 'S', 'isActive' => 1,
            ]);
            $world['users'][] = $userUID;

            return ['userUID' => $userUID, 'email' => $email, 'username' => $username];
        }
    }

    throw new RuntimeException('No free short address');
}

/**
 * Add a trigger that makes the next update of one consent row fail, so the
 * erasure stops part-way (after the logs and the account are done).
 */
function g2ml_erase247_block_consent(mysqli $db, array &$world, int $consentUID): void
{
    $trigger = $world['marker'] . '_block';

    $created = mysqli_query(
        $db,
        'CREATE TRIGGER `' . $trigger . '` BEFORE UPDATE ON `tblConsentRecords` FOR EACH ROW '
        . 'BEGIN IF OLD.`consentUID` = ' . (int) $consentUID . ' THEN '
        . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Blocked by test'; END IF; END"
    );

    if ($created === false)
    {
        throw new RuntimeException('Could not create the test trigger: ' . mysqli_error($db));
    }

    $world['triggers'][] = $trigger;
}

g2ml_erase247_run(
    $db,
    "INSERT INTO `tblSubscriptionTiers` (`tierID`, `tierName`) VALUES ('free', 'Free') "
    . "ON DUPLICATE KEY UPDATE `tierName` = VALUES(`tierName`)"
);
g2ml_erase247_run(
    $db,
    "INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `orgFallbackURL`, `tierID`, `isActive`) "
    . "VALUES ('[default]', 'Default Test Org', 'https://go2my.link/fallback', 'free', 1) "
    . "ON DUPLICATE KEY UPDATE `orgFallbackURL` = VALUES(`orgFallbackURL`)"
);

// ============================================================================
// (0) Rows written masked (#347): the real writers, then erasure.
// ============================================================================
test('erasure (#347): rows written with a masked address are found and cleaned, and a look-alike address is not', function () use ($db): void
{
    $world = g2ml_erase247_world(); // Fresh names.

    try
    {
        $person = g2ml_erase247_user($db, $world, 'p'); // The person erased.
        $actor  = g2ml_erase247_user($db, $world, 'a'); // Who carries it out.
        $email  = g2ml_erase247_email($world, 'p'); // Their address.
        $marker = $world['marker']; // For finding and cleaning rows.

        unset($_SESSION['user_uid'], $_SERVER['HTTP_DNT'], $_SERVER['HTTP_SEC_GPC']); // Signed out, tracking allowed.
        $_SERVER['REMOTE_ADDR']     = '203.0.113.47'; // Their connection.
        $_SERVER['HTTP_USER_AGENT'] = 'Agent'; // Their browser.
        $_SERVER['REQUEST_METHOD']  = 'POST'; // A form.
        $_SERVER['REQUEST_URI']     = '/login?email=' . rawurlencode($email); // The address in the page address.
        $_SERVER['HTTP_REFERER']    = 'https://example.com/u/' . $email; // And in the referring page.

        // Write the rows the way the application does.
        $cases = ['own' => ['login', ['email' => $email]], 'sent' => ['send_email', ['recipient' => $email]], 'near' => ['login', ['email' => 'jim' . $email]]];
        $logs  = []; // Row numbers.

        foreach ($cases as $name => $case) // Each row.
        {
            if ($name === 'near') // Somebody else's page addresses name nobody.
            {
                $_SERVER['REQUEST_URI']  = '/login'; // Plain.
                $_SERVER['HTTP_REFERER'] = 'https://example.com/'; // Plain.
            }

            assert_true(logActivity($case[0], 'failure', 401, ['shortCode' => $marker . $name, 'logData' => $case[1]]), 'Written'); // Real writer.
            $row = g2ml_erase247_row($db, 'SELECT `logUID`, CONCAT_WS(\' \', CAST(`logData` AS CHAR), `requestPath`, `requestReferer`) AS `all` FROM `tblActivityLog` WHERE `shortCode` = ?', [$marker . $name]); // Read back.
            assert_false(str_contains((string) $row['all'], '@erasure247.test'), 'Activity row holds no address: ' . $row['all']); // Masked.
            assert_false(str_contains((string) $row['all'], '%40erasure247.test'), 'Nor the encoded form'); // Masked.
            $logs[$name] = (int) $row['logUID']; // Keep.
            $GLOBALS['g2ml_erase247_logUIDs'][] = (int) $row['logUID']; // Clean up later.
        }

        $_SERVER['REQUEST_URI'] = '/register'; // Their own signed-out page.
        g2ml_logError('error', 1, $marker . ' duplicate', "Duplicate entry '" . $email . "' for key 'UQ_email'"); // Real writer.
        $error = g2ml_erase247_row($db, 'SELECT * FROM `tblErrorLog` WHERE `errorTitle` = ?', [$marker . ' duplicate']); // Read back.
        assert_false(str_contains((string) $error['errorDetail'], $email), 'Error row holds no address'); // Masked.
        assert_true(str_contains((string) $error['errorDetail'], g2ml_maskedEmailToken($email)), 'It holds the stand-in'); // Findable.

        assert_true(g2ml_erase247_erase($person, $actor), 'The erasure succeeds'); // Erase.

        $own = g2ml_erase247_fetch_log($db, $logs['own']); // Their sign-in.
        assert_same(['email' => '[erased]'], g2ml_erase247_data($own), 'Stand-in removed'); // Gone.
        assert_same('0.0.0.0', $own['ipAddress'], 'Their connection removed'); // Their own action.
        assert_false(str_contains((string) $own['requestPath'], '[email:'), 'Removed from the page address'); // Gone.
        $sent = g2ml_erase247_fetch_log($db, $logs['sent']); // An e-mail to them.
        assert_same(['recipient' => '[erased]'], g2ml_erase247_data($sent), 'Recipient removed'); // Gone.
        assert_same('0.0.0.0', $sent['ipAddress'], 'Connection removed'); // Their own.
        $near = g2ml_erase247_fetch_log($db, $logs['near']); // The look-alike.
        assert_same(['email' => g2ml_maskedEmailToken('jim' . $email)], g2ml_erase247_data($near), 'Somebody else is untouched'); // Same.
        assert_same('203.0.113.47', $near['ipAddress'], 'And keeps their connection'); // Same.

        $after = g2ml_erase247_row($db, 'SELECT * FROM `tblErrorLog` WHERE `errorUID` = ?', [(int) $error['errorUID']]); // Error row.
        assert_true(str_contains((string) $after['errorDetail'], "'[erased]'"), 'Stand-in removed from the error: ' . $after['errorDetail']); // Gone.
        assert_same(null, $after['ipAddress'], 'Their signed-out page: connection removed'); // Cleared.
    }
    finally
    {
        g2ml_erase247_cleanup($db, $world);
    }
});

// ============================================================================
// (1) The account row.
// ============================================================================
test('erasure (#247): the account row keeps nothing personal', function () use ($db): void
{
    $world = g2ml_erase247_world();

    try
    {
        $ids = g2ml_erase247_build($db, $world);
        assert_true(g2ml_erase247_erase($ids['person'], $ids['actor']), 'The erasure succeeds');

        $user = g2ml_erase247_row($db, 'SELECT * FROM `tblUsers` WHERE `userUID` = ?', [$ids['person']]);
        assert_same('deleted_' . $ids['person'] . '@anonymised.go2my.link', $user['email'], 'Stand-in email');
        assert_same('[erased-' . $ids['person'] . ']', $user['username'], 'Username no longer built from the email');
        assert_same('[DELETED]', $user['firstName'], 'First name');
        assert_same('[DELETED]', $user['displayName'], 'Display name');
        assert_same('', $user['passwordHash'], 'Password hash');

        foreach (['lastLoginIP', 'lastLoginAt', 'userNotes', 'suspendedReason', 'twoFactorSecret', 'twoFactorRecoveryCodes', 'emailVerifyToken', 'passwordResetToken', 'emailVerifiedAt', 'avatarPath'] as $column)
        {
            assert_same(null, $user[$column], $column . ' cleared');
        }

        assert_same('UTC', $user['timezone'], 'Time zone back to the default');
        assert_same('en-GB', $user['locale'], 'Language back to the default');
        assert_same(0, (int) $user['twoFactorEnabled'], 'Two-factor off');
        assert_same(0, (int) $user['isActive'], 'Account off');

        $mate = g2ml_erase247_row($db, 'SELECT * FROM `tblUsers` WHERE `userUID` = ?', [$ids['mate']]);
        assert_same(g2ml_erase247_email($world, 't'), $mate['email'], 'The team-mate is untouched');
        assert_same(1, (int) $mate['isActive'], 'The team-mate stays active');
    }
    finally
    {
        g2ml_erase247_cleanup($db, $world);
    }
});

// ============================================================================
// (2) Sign-in records, API keys, consent, invitations, the request reason.
// ============================================================================
test('erasure (#247): sessions, sign-in methods and own API keys go; a team key stays switched off; consent keeps only proof', function () use ($db): void
{
    $world = g2ml_erase247_world();

    try
    {
        $ids = g2ml_erase247_build($db, $world);
        assert_true(g2ml_erase247_erase($ids['person'], $ids['actor']), 'The erasure succeeds');

        $person = $ids['person'];
        assert_same(0, g2ml_erase247_count($db, 'SELECT COUNT(*) AS `n` FROM `tblUserSessions` WHERE `userUID` = ?', [$person]), 'Their sessions are deleted');
        assert_same(1, g2ml_erase247_count($db, 'SELECT COUNT(*) AS `n` FROM `tblUserSessions` WHERE `userUID` = ?', [$ids['mate']]), 'The team-mate keeps their session');
        assert_same(0, g2ml_erase247_count($db, 'SELECT COUNT(*) AS `n` FROM `tblUserSocialLogins` WHERE `userUID` = ?', [$person]), 'Social sign-ins deleted');
        assert_same(0, g2ml_erase247_count($db, 'SELECT COUNT(*) AS `n` FROM `tblUserPassKeys` WHERE `userUID` = ?', [$person]), 'Passkeys deleted');

        assert_same(0, g2ml_erase247_count($db, 'SELECT COUNT(*) AS `n` FROM `tblAPIKeys` WHERE `apiKeyUID` = ?', [$ids['key']]), 'Their own API key is deleted');

        $teamKey = g2ml_erase247_row($db, 'SELECT * FROM `tblAPIKeys` WHERE `apiKeyUID` = ?', [$ids['teamKey']]);
        assert_true($teamKey !== null, 'The key they made for the team stays, so the team keeps its history');
        assert_same(0, (int) $teamKey['isActive'], 'It is switched off');
        assert_same('[erased]', $teamKey['keyName'], 'Its name (which may be theirs) is replaced');
        assert_same(1, g2ml_erase247_count($db, 'SELECT COUNT(*) AS `n` FROM `tblAPIKeys` WHERE `apiKeyUID` = ?', [$ids['mateKey']]), 'The team-mate keeps their key');

        $apiLog = g2ml_erase247_row($db, 'SELECT * FROM `tblAPIRequestLog` WHERE `requestUID` = ?', [$ids['apiLog']]);
        assert_same(null, $apiLog['apiKeyUID'], 'Their API log row is no longer tied to a key');
        assert_same('0.0.0.0', $apiLog['ipAddress'], 'API log IP removed');
        assert_same(null, $apiLog['userAgent'], 'API log browser string removed');
        assert_same(null, $apiLog['requestBody'], 'API log request body removed');
        assert_same(201, (int) $apiLog['responseCode'], 'The count of what happened survives');

        $teamLog = g2ml_erase247_row($db, 'SELECT * FROM `tblAPIRequestLog` WHERE `requestUID` = ?', [$ids['teamLog']]);
        assert_same($ids['teamKey'], (int) $teamLog['apiKeyUID'], 'The team key\'s history stays tied to it');
        assert_same('0.0.0.0', $teamLog['ipAddress'], 'Team key log: IP removed');
        assert_same(null, $teamLog['userAgent'], 'Team key log: browser string removed');
        assert_true($teamLog['requestBody'] !== null, 'Team key log: what was asked for stays with the team');

        $mateLog = g2ml_erase247_row($db, 'SELECT * FROM `tblAPIRequestLog` WHERE `requestUID` = ?', [$ids['mateLog']]);
        assert_same('198.51.100.9', $mateLog['ipAddress'], 'The team-mate\'s API log is untouched');

        $consent = g2ml_erase247_row($db, 'SELECT * FROM `tblConsentRecords` WHERE `consentUID` = ?', [$ids['consent']]);
        assert_same(null, $consent['ipAddress'], 'Consent IP removed');
        assert_same(null, $consent['userAgent'], 'Consent browser string removed');
        assert_same(null, $consent['sessionID'], 'Consent session ID removed');
        assert_same('analytics', $consent['consentType'], 'Which consent is kept');
        assert_same(1, (int) $consent['consentGiven'], 'Whether it was given is kept');
        assert_same('2.0', $consent['consentVersion'], 'Which notice version is kept');
        assert_same('UK', $consent['jurisdiction'], 'Which rules applied is kept');

        assert_same(0, g2ml_erase247_count($db, 'SELECT COUNT(*) AS `n` FROM `tblOrgInvitations` WHERE `invitationUID` = ?', [$ids['inviteTo']]), 'The invitation to them is deleted');
        assert_same(1, g2ml_erase247_count($db, 'SELECT COUNT(*) AS `n` FROM `tblOrgInvitations` WHERE `invitationUID` = ? AND `status` = \'pending\'', [$ids['inviteBy']]), 'An invitation they sent to someone else stays with the team');

        assert_same(0, g2ml_erase247_count($db, 'SELECT COUNT(*) AS `n` FROM `tblDataDeletionRequests` WHERE `userUID` = ? AND `requestReason` IS NOT NULL', [$person]), 'The reason they gave is removed');

        $export = g2ml_erase247_row($db, 'SELECT `exportFilePath` FROM `tblDataDeletionRequests` WHERE `requestUID` = ?', [$ids['export']]);
        assert_same(null, $export['exportFilePath'], 'The export path is cleared');
        assert_false(is_file($ids['exportPath']), 'The export file is deleted');
        assert_false(is_file($ids['leftover']), 'A leftover export file of theirs is deleted');
        assert_false(is_file($ids['leftoverPart']), 'So is a half-written one (#366)'); // The part file.

        $team = g2ml_erase247_row($db, 'SELECT `orgName` FROM `tblOrganisations` WHERE `orgHandle` = ?', [$ids['team']]);
        assert_same('Team', $team['orgName'], 'A team with another active member is not touched (D-022)');
    }
    finally
    {
        g2ml_erase247_cleanup($db, $world);
    }
});

// ============================================================================
// (3) The activity log.
// ============================================================================
test('erasure (#247): the activity log keeps no trace of the person, keeps records about others, and nobody else\'s rows change', function () use ($db): void
{
    $world = g2ml_erase247_world();

    try
    {
        $ids = g2ml_erase247_build($db, $world);
        $logs = $ids['logs'];

        $before = [];

        foreach (['mate', 'nearLeft', 'nearRight', 'otherView', 'longerSlug', 'apostrophe'] as $name)
        {
            $before[$name] = g2ml_erase247_fetch_log($db, $logs[$name]);
        }

        assert_true(g2ml_erase247_erase($ids['person'], $ids['actor']), 'The erasure succeeds');

        $person = $ids['person'];

        assert_same(0, g2ml_erase247_count(
            $db,
            'SELECT COUNT(*) AS `n` FROM `tblActivityLog` WHERE `userUID` = ? AND `logUID` <= ? AND `logAction` NOT IN (\'change_org_member_role\', \'staff_link_disabled\')',
            [$person, max($logs)]
        ), 'No ordinary row from before the erasure still carries their userUID');

        $ownLogin = g2ml_erase247_fetch_log($db, $logs['ownLogin']);
        g2ml_erase247_assert_no_connection($ownLogin, 'Their sign-in row');
        assert_same(null, $ownLogin['userUID'], 'Their sign-in row: not tied to them');
        assert_same(null, $ownLogin['requestPath'], 'Their sign-in row: web address cleared');
        assert_same(g2ml_erase247_sorted(['email' => '[erased]', 'attempts' => 2]), g2ml_erase247_sorted(g2ml_erase247_data($ownLogin)), 'Their sign-in row: the address goes, the rest of the record stays');

        $ownCreate = g2ml_erase247_fetch_log($db, $logs['ownCreate']);
        g2ml_erase247_assert_no_connection($ownCreate, 'Their page-creation row');
        assert_same(null, $ownCreate['destinationURL'], 'Their page-creation row: address cleared');
        assert_same('[erased]', g2ml_erase247_data($ownCreate)['slug'], 'Their page-creation row: page address replaced');

        $apiCreate = g2ml_erase247_fetch_log($db, $logs['apiCreate']);
        g2ml_erase247_assert_no_connection($apiCreate, 'The API creation of their own link (no userUID)');
        assert_same(null, $apiCreate['destinationURL'], 'The address of their own link is cleared from its record');

        $teamCreate = g2ml_erase247_fetch_log($db, $logs['teamCreate']);
        g2ml_erase247_assert_no_connection($teamCreate, 'The API creation of a team link (no userUID)');
        assert_same('https://example.com/team', $teamCreate['destinationURL'], 'The team link\'s address stays with the team (D-022)');

        $teamEdit = g2ml_erase247_fetch_log($db, $logs['ownTeamEdit']);
        g2ml_erase247_assert_no_connection($teamEdit, 'Their edit of a team link');
        assert_same(null, $teamEdit['userUID'], 'Their edit of a team link: not tied to them');
        assert_same('https://example.com/team', $teamEdit['destinationURL'], 'Their edit of a team link: the team keeps the address');

        $audit = g2ml_erase247_fetch_log($db, $logs['ownAudit']);
        g2ml_erase247_assert_no_connection($audit, 'Their change to a team-mate\'s role');
        assert_same($person, (int) $audit['userUID'], 'Who did it stays recorded, as the emptied account');
        assert_same(g2ml_erase247_sorted(['orgHandle' => $ids['team'], 'targetUserUID' => $ids['mate'], 'newRole' => 'Admin']), g2ml_erase247_sorted(g2ml_erase247_data($audit)), 'What was done to the team-mate is kept');

        $staff = g2ml_erase247_fetch_log($db, $logs['ownStaff']);
        g2ml_erase247_assert_no_connection($staff, 'Their staff action');
        assert_same($person, (int) $staff['userUID'], 'Who switched the link off stays recorded (#325)');
        assert_same(['reason' => 'Phishing'], g2ml_erase247_data($staff), 'Why stays recorded');

        $click = g2ml_erase247_fetch_log($db, $logs['ownClick']);
        assert_same(null, $click['userUID'], 'Click: not tied to them');
        assert_same('0.0.0.0', $click['ipAddress'], 'Click: IP removed');
        assert_same(null, $click['requestUserAgent'], 'Click: browser string removed');
        assert_same(null, $click['browserVersion'], 'Click: exact browser version removed');
        assert_same('Browser', $click['browserName'], 'Click: browser name kept for the link owner\'s statistics');
        assert_same('GB', $click['countryCode'], 'Click: country kept (owner decision 7)');
        assert_same('https://mail.example.com/inbox', $click['requestReferer'], 'Click: referring page kept for the link owner\'s statistics');
        assert_same('news', g2ml_erase247_data($click)['trackingParams']['utm_source'], 'Click: tracking tags kept');

        $reset = g2ml_erase247_fetch_log($db, $logs['reset']);
        assert_same('[erased]', g2ml_erase247_data($reset)['email'], 'Password-reset row: address replaced');
        g2ml_erase247_assert_no_connection($reset, 'Password-reset row, made while signed out');

        $sent = g2ml_erase247_fetch_log($db, $logs['sent']);
        assert_same('[erased]', g2ml_erase247_data($sent)['recipient'], 'Registration email row: address replaced, whatever its capitals');
        assert_same('verify_email', g2ml_erase247_data($sent)['template'], 'Registration email row: the rest of the record stays');
        g2ml_erase247_assert_no_connection($sent, 'Registration email row, made while signed out (review)');

        $invite = g2ml_erase247_fetch_log($db, $logs['invite']);
        assert_same('[erased]', g2ml_erase247_data($invite)['email'], 'The team admin\'s invitation record: address replaced');
        assert_same($ids['mate'], (int) $invite['userUID'], 'The team admin\'s row stays theirs');
        assert_same('198.51.100.9', $invite['ipAddress'], 'The team admin\'s IP address is not touched');

        $path = g2ml_erase247_fetch_log($db, $logs['path']);
        assert_same('/login?email=[erased]&x=1', $path['requestPath'], 'An address written into a web address is replaced');
        assert_same('203.0.113.47', $path['ipAddress'], 'A page view that only carries the address is not their own action, so its details stay (review round 2)');

        $clickParam = g2ml_erase247_fetch_log($db, $logs['clickParam']);
        assert_same('/' . $world['marker'] . 'else?ref=[erased]', $clickParam['requestPath'], 'A click carrying the address: only the address goes');
        assert_same('203.0.113.47', $clickParam['ipAddress'], 'The link owner\'s click keeps its details (owner decision 7)');
        assert_same('GB', $clickParam['countryCode'], 'And its country');

        $oldCreate = g2ml_erase247_fetch_log($db, $logs['oldPageCreate']);
        assert_same('[erased]', g2ml_erase247_data($oldCreate)['slug'], 'A page they deleted earlier loses its address in their own row (review round 2)');
        $oldView = g2ml_erase247_fetch_log($db, $logs['oldPageView']);
        assert_same('[erased]', g2ml_erase247_data($oldView)['slug'], 'And in a view of it');
        assert_same('/[erased]', $oldView['requestPath'], 'And in that view\'s web address');
        assert_same($world['marker'] . 'gone', g2ml_erase247_data(g2ml_erase247_fetch_log($db, $logs['oldSlugOnly']))['slug'], 'An old address with no page number may be somebody else\'s now, so it stays');

        $moved = g2ml_erase247_fetch_log($db, $logs['moved']);
        $movedData = g2ml_erase247_data($moved);
        assert_same('[erased]', $movedData['logUser'], 'Moved history: the old username goes (D-038)');
        assert_same('[erased]', $movedData['custAPIKey'], 'Moved history: the old key goes (D-038)');
        assert_same('[erased]', $movedData['logReqIPHex'], 'Moved history: the old IP address in hex form goes (D-038)');
        assert_same('[erased]', $movedData['logReqData'], 'Moved history: the old request data, which repeats the key and username, goes (D-038)');
        assert_same('4', $movedData['toolID'], 'Moved history: the rest is copied as it was (D-018)');
        g2ml_erase247_assert_no_connection($moved, 'Moved history row');

        $pageView = g2ml_erase247_fetch_log($db, $logs['pageView']);
        assert_same('[erased]', g2ml_erase247_data($pageView)['slug'], 'A view of their page no longer names its address');
        assert_same('/[erased]', $pageView['requestPath'], 'The logged web address no longer names it either');
        $pageRefused = g2ml_erase247_fetch_log($db, $logs['pageRefused']);
        assert_same('[erased]', g2ml_erase247_data($pageRefused)['slug'], 'A refused view of their page address is cleaned too');
        assert_same('/[erased]?utm_source=bio', $pageRefused['requestPath'], 'Its web address is cleaned, whatever its capitals, and the rest kept');

        assert_same($before['mate'], g2ml_erase247_fetch_log($db, $logs['mate']), 'The team-mate\'s row is unchanged');
        assert_same($before['nearLeft'], g2ml_erase247_fetch_log($db, $logs['nearLeft']), 'jim<their address> is a different person and is unchanged');
        assert_same($before['nearRight'], g2ml_erase247_fetch_log($db, $logs['nearRight']), '<their address>.au is a different person and is unchanged');
        assert_same($before['otherView'], g2ml_erase247_fetch_log($db, $logs['otherView']), 'A view of somebody else\'s page is unchanged');
        assert_same($before['longerSlug'], g2ml_erase247_fetch_log($db, $logs['longerSlug']), 'A longer address that begins with theirs is unchanged');
        assert_same($before['apostrophe'], g2ml_erase247_fetch_log($db, $logs['apostrophe']), 'o\'<their address> is a different person and is unchanged');
    }
    finally
    {
        g2ml_erase247_cleanup($db, $world);
    }
});

// ============================================================================
// (4) The error log.
// ============================================================================
test('erasure (#247): the error log keeps the fault but not the person', function () use ($db): void
{
    $world = g2ml_erase247_world();

    try
    {
        $ids = g2ml_erase247_build($db, $world);
        $nearBefore = g2ml_erase247_row($db, 'SELECT * FROM `tblErrorLog` WHERE `errorUID` = ?', [$ids['errors']['near']]);

        assert_true(g2ml_erase247_erase($ids['person'], $ids['actor']), 'The erasure succeeds');

        $own = g2ml_erase247_row($db, 'SELECT * FROM `tblErrorLog` WHERE `errorUID` = ?', [$ids['errors']['own']]);
        assert_same(null, $own['userUID'], 'Their error is no longer tied to them');
        assert_same(null, $own['ipAddress'], 'IP removed');
        assert_same(null, $own['requestURL'], 'Web address removed');
        assert_same(null, $own['requestHeaders'], 'Request headers removed');
        assert_same($world['marker'] . ' failed for [erased]', $own['errorTitle'], 'Their address is replaced in the error title');
        assert_same('User [erased] did a thing', $own['errorDetail'], 'Their username is replaced in their own error');

        $duplicate = g2ml_erase247_row($db, 'SELECT * FROM `tblErrorLog` WHERE `errorUID` = ?', [$ids['errors']['duplicate']]);
        assert_same("Duplicate entry '[erased]' for key 'UQ_email'", $duplicate['errorDetail'], 'A database error repeating their address is cleaned');
        assert_same(null, $duplicate['ipAddress'], 'Recorded on the registration page while signed out: the IP address is theirs and goes');
        assert_same(null, $duplicate['requestHeaders'], 'And the headers go');

        $elsewhere = g2ml_erase247_row($db, 'SELECT * FROM `tblErrorLog` WHERE `errorUID` = ?', [$ids['errors']['elsewhere']]);
        assert_same('Bad value [erased]', $elsewhere['errorDetail'], 'Another signed-out error naming them is cleaned');
        assert_same('198.51.100.21', $elsewhere['ipAddress'], 'But it is not clearly theirs, so its IP address stays (review round 2)');

        $mateMention = g2ml_erase247_row($db, 'SELECT * FROM `tblErrorLog` WHERE `errorUID` = ?', [$ids['errors']['mateMention']]);
        assert_same('Could not invite [erased]', $mateMention['errorDetail'], 'A team-mate\'s error naming them is cleaned');
        assert_same('198.51.100.9', $mateMention['ipAddress'], 'The team-mate\'s IP address is not touched');

        assert_same($nearBefore, g2ml_erase247_row($db, 'SELECT * FROM `tblErrorLog` WHERE `errorUID` = ?', [$ids['errors']['near']]), 'An error about jim<their address> is unchanged');
    }
    finally
    {
        g2ml_erase247_cleanup($db, $world);
    }
});

// ============================================================================
// (5) A failure part-way rolls everything back and leaves the request waiting;
//     a later run completes it; a second run is harmless.
// ============================================================================
test('erasure (#247): a failure part-way changes nothing and stays retryable; a later run completes it', function () use ($db): void
{
    $world = g2ml_erase247_world();

    try
    {
        $ids    = g2ml_erase247_build($db, $world);
        $person = $ids['person'];

        g2ml_erase247_block_consent($db, $world, $ids['consent']);

        $request = g2ml_requestDataDeletion($person, null, 'off');
        assert_true($request['success'], 'The request is accepted');
        assert_false(g2ml_processDataDeletion((int) $request['requestUID'], $ids['actor']), 'The erasure reports failure');

        $status = g2ml_erase247_row($db, 'SELECT `status` FROM `tblDataDeletionRequests` WHERE `requestUID` = ?', [(int) $request['requestUID']]);
        assert_same('pending', $status['status'], 'The request stays pending, so it is tried again (review)');

        assert_same($ids['email'], g2ml_erase247_data(g2ml_erase247_fetch_log($db, $ids['logs']['ownLogin']))['email'], 'The activity log was rolled back');
        assert_same($ids['email'], g2ml_erase247_data(g2ml_erase247_fetch_log($db, $ids['logs']['reset']))['email'], 'The address search was rolled back');
        assert_same($ids['email'], g2ml_erase247_row($db, 'SELECT `email` FROM `tblUsers` WHERE `userUID` = ?', [$person])['email'], 'The account was rolled back');
        assert_same(1, g2ml_erase247_count($db, 'SELECT COUNT(*) AS `n` FROM `tblUserSessions` WHERE `userUID` = ?', [$person]), 'The session was not deleted');

        mysqli_query($db, 'DROP TRIGGER IF EXISTS `' . $world['marker'] . '_block`');

        assert_true(g2ml_processDataDeletion((int) $request['requestUID'], $ids['actor']), 'The next run succeeds');
        $status = g2ml_erase247_row($db, 'SELECT `status` FROM `tblDataDeletionRequests` WHERE `requestUID` = ?', [(int) $request['requestUID']]);
        assert_same('completed', $status['status'], 'Then it is completed');

        $after = g2ml_erase247_fetch_log($db, $ids['logs']['reset']);
        assert_true(g2ml_anonymiseUserData($person), 'A repeat run succeeds');
        assert_same($after, g2ml_erase247_fetch_log($db, $ids['logs']['reset']), 'A repeat run changes nothing more');
        assert_same('[erased-' . $person . ']', g2ml_erase247_row($db, 'SELECT `username` FROM `tblUsers` WHERE `userUID` = ?', [$person])['username'], 'Still erased');
    }
    finally
    {
        g2ml_erase247_cleanup($db, $world);
    }
});

// ============================================================================
// (6) Nothing a person typed can block an erasure (review).
// ============================================================================
test('erasure (#247): values that grow are shortened, and a taken stand-in address does not block it', function () use ($db): void
{
    $world = g2ml_erase247_world();

    try
    {
        $short  = g2ml_erase247_short_user($db, $world);
        $person = $short['userUID'];
        $email  = $short['email'];

        // Somebody registered the stand-in address this account will get.
        $squatter = g2ml_erase247_insert($db, 'tblUsers', [
            'orgHandle' => '[default]', 'username' => $world['marker'] . 'sq', 'email' => 'deleted_' . $person . '@anonymised.go2my.link',
            'passwordHash' => 'x', 'isActive' => 1,
        ]);
        $world['users'][] = $squatter;

        // A 500-character web address (the column's size) ending with their
        // short address, so the placeholder makes it longer.
        $longPath = '/' . str_repeat('p', 500 - 1 - strlen('#' . $email)) . '#' . $email;
        $pathLog  = g2ml_erase247_log($db, ['logAction' => $world['marker'] . 'path', 'requestPath' => $longPath, 'requestReferer' => $longPath]);

        $titleError = g2ml_erase247_insert($db, 'tblErrorLog', [
            'errorSeverity' => 'error', 'errorTitle' => $world['marker'] . str_repeat('t', 500 - strlen($world['marker']) - strlen(' ' . $email)) . ' ' . $email,
        ]);
        $detailError = g2ml_erase247_insert($db, 'tblErrorLog', [
            'errorSeverity' => 'error', 'errorTitle' => $world['marker'] . ' detail', 'userUID' => $person,
            'errorDetail' => str_repeat($short['username'] . ' ', intdiv(65535, strlen($short['username']) + 1)),
        ]);

        assert_true(g2ml_anonymiseUserData($person), 'The erasure succeeds');

        $user = g2ml_erase247_row($db, 'SELECT `email`, `username` FROM `tblUsers` WHERE `userUID` = ?', [$person]);
        assert_true(str_starts_with($user['email'], 'deleted_' . $person . '-') && str_ends_with($user['email'], '@anonymised.go2my.link'), 'A different stand-in address is used: ' . $user['email']);

        $row = g2ml_erase247_fetch_log($db, $pathLog);
        assert_true(mb_strlen($row['requestPath']) <= 500 && strpos($row['requestPath'], $email) === false, 'The web address fits and no longer holds the address');
        assert_true(mb_strlen($row['requestReferer']) <= 500 && strpos($row['requestReferer'], $email) === false, 'The referring page fits and no longer holds the address');

        $title = g2ml_erase247_row($db, 'SELECT `errorTitle` FROM `tblErrorLog` WHERE `errorUID` = ?', [$titleError])['errorTitle'];
        assert_true(mb_strlen($title) <= 500 && strpos($title, $email) === false, 'The error title fits and no longer holds the address');

        $detail = g2ml_erase247_row($db, 'SELECT `errorDetail` FROM `tblErrorLog` WHERE `errorUID` = ?', [$detailError])['errorDetail'];
        assert_true(strlen($detail) <= 65535 && strpos($detail, $short['username'] . ' ') === false, 'The error detail fits and no longer holds the username');
    }
    finally
    {
        g2ml_erase247_cleanup($db, $world);
    }
});

// ============================================================================
// (7) Organisations whose only member leaves (D-031, D-039, D-040, D-041).
// ============================================================================

/**
 * An organisation whose only member is a new person, with details, a custom
 * short domain, an old domain record, a pending invitation and a link with a
 * QR code connection.
 */
function g2ml_erase247_solo(mysqli $db, array &$world, int $linkIsActive = 1): array
{
    $orgHandle = g2ml_erase247_org($db, $world);
    g2ml_erase247_run(
        $db,
        'UPDATE `tblOrganisations` SET `orgName` = ?, `orgURL` = ?, `orgDomain` = ?, `orgFallbackURL` = ?, `orgDescription` = ?, `orgNotes` = ?, `orgLogoPath` = ? WHERE `orgHandle` = ?',
        ['Salem874 Studio', 'https://salem874.example', 'salem874.example', 'https://salem874.example/home', 'My studio', 'Staff note', '/logo.png', $orgHandle]
    );
    $number = count($world['orgs']);
    $person = g2ml_erase247_user($db, $world, 's' . $number, $orgHandle);
    $actor  = g2ml_erase247_user($db, $world, 'a' . $number);
    $domain = $world['marker'] . $number . '.example';
    $code   = $world['marker'] . 'solo' . $number;

    g2ml_erase247_insert($db, 'tblOrgShortDomains', ['orgHandle' => $orgHandle, 'shortDomain' => 'go.' . $domain, 'verificationStatus' => 'verified', 'isActive' => 1]);
    g2ml_erase247_insert($db, 'tblOrgDomains', ['orgHandle' => $orgHandle, 'domainName' => $domain]);
    $invite = g2ml_erase247_insert($db, 'tblOrgInvitations', [
        'orgHandle' => $orgHandle, 'email' => $world['marker'] . 'new@erasure247.test', 'invitationToken' => $world['marker'] . 'si' . $number,
        'invitedByUserUID' => $person, 'expiresAt' => '2099-01-01 00:00:00',
    ]);
    g2ml_erase247_insert($db, 'tblShortURLs', [
        'orgHandle' => $orgHandle, 'shortCode' => $code, 'destinationURL' => 'https://example.com/solo',
        'createdByUserUID' => $person, 'isActive' => $linkIsActive, 'qrCodeExternalID' => 4242, 'qrCodeLinkedAt' => '2026-01-01 00:00:00',
    ]);
    $log = g2ml_erase247_log($db, [
        'userUID' => $person, 'logAction' => 'create_org', 'orgHandle' => $orgHandle,
        'logData' => json_encode(['orgHandle' => $orgHandle, 'orgName' => 'Salem874 Studio']),
    ]);

    return ['org' => $orgHandle, 'person' => $person, 'actor' => $actor, 'domain' => 'go.' . $domain, 'invite' => $invite, 'log' => $log, 'code' => $code];
}

function g2ml_erase247_org_state(mysqli $db, array $solo): array
{
    $org  = g2ml_erase247_row($db, 'SELECT * FROM `tblOrganisations` WHERE `orgHandle` = ?', [$solo['org']]);
    $link = g2ml_erase247_row($db, 'SELECT `isActive`, `qrCodeExternalID`, `qrCodeLinkedAt`, `endDate` FROM `tblShortURLs` WHERE `shortCode` = ?', [$solo['code']]);

    return [
        'org'      => $org,
        'link'     => $link,
        'open'     => g2ml_erase247_count($db, 'SELECT COUNT(*) AS `n` FROM `tblOrgShortDomains` WHERE `orgHandle` = ? AND `blockedAt` IS NULL', [$solo['org']]),
        'blocked'  => g2ml_erase247_count($db, 'SELECT COUNT(*) AS `n` FROM `tblOrgShortDomains` WHERE `orgHandle` = ? AND `blockedAt` IS NOT NULL AND `isActive` = 0', [$solo['org']]),
        'domains'  => g2ml_erase247_count($db, 'SELECT COUNT(*) AS `n` FROM `tblOrgDomains` WHERE `orgHandle` = ?', [$solo['org']]),
        'invite'   => g2ml_erase247_row($db, 'SELECT `status` FROM `tblOrgInvitations` WHERE `invitationUID` = ?', [$solo['invite']])['status'],
    ];
}

/**
 * What a visitor to a code on a custom domain gets, from the real procedure.
 */
function g2ml_erase247_lookup(mysqli $db, string $domain, string $shortCode): string
{
    g2ml_erase247_run(
        $db,
        'CALL `sp_lookupShortURL`(?, ?, @erDest, @erStatus, @erOrg, @erS, @erM, @erC, @erT, @erN)',
        [$domain, $shortCode]
    );

    return (string) g2ml_erase247_row($db, 'SELECT @erStatus AS `status`')['status'];
}

/**
 * Stand in for the mail system (see g2ml_orgChoiceSendQuestion()). Every
 * e-mail is recorded in $GLOBALS['g2ml_erase247_mail']; $works says whether
 * sending succeeds.
 */
function g2ml_erase247_mailer(bool $works): void
{
    $GLOBALS['g2ml_erase247_mail'] = [];
    $GLOBALS['g2ml_orgChoiceMailer'] = function (string $email, string $subject, array $data) use ($works): bool
    {
        $GLOBALS['g2ml_erase247_mail'][] = ['email' => $email, 'subject' => $subject, 'data' => $data];

        return $works;
    };
}

/**
 * The token in the last e-mailed link.
 */
function g2ml_erase247_mailed_token(): string
{
    $mail = end($GLOBALS['g2ml_erase247_mail']);
    parse_str((string) parse_url($mail['data']['answerURL'], PHP_URL_QUERY), $query);

    return (string) $query['token'];
}

/**
 * Give a waiting question a token the test knows, so it can answer it.
 */
function g2ml_erase247_known_token(mysqli $db, int $person): string
{
    $token = bin2hex(random_bytes(32));
    g2ml_erase247_run(
        $db,
        'UPDATE `tblDataDeletionRequests` SET `orgChoiceTokenHash` = ? WHERE `userUID` = ? AND `orgChoiceTokenHash` IS NOT NULL',
        [hash('sha256', $token), $person]
    );

    return $token;
}

test('organisation choice (#247, D-031/D-039/D-041): "remove" with links off clears details, keeps the link and its QR code switched off, blocks the domain', function () use ($db): void
{
    $world = g2ml_erase247_world();

    try
    {
        $solo = g2ml_erase247_solo($db, $world);
        assert_true(g2ml_erase247_erase($solo['person'], $solo['actor'], 'off', 'remove'), 'The erasure succeeds');

        $request = g2ml_erase247_row($db, 'SELECT `orgChoice` FROM `tblDataDeletionRequests` WHERE `userUID` = ? AND `requestType` = \'deletion\'', [$solo['person']]);
        assert_same('remove', $request['orgChoice'], 'The choice was stored with the request');

        $state = g2ml_erase247_org_state($db, $solo);
        assert_same('[DELETED]', $state['org']['orgName'], 'Name removed');
        assert_true($state['org']['removedAt'] !== null, 'The removal marker is set');

        foreach (['orgURL', 'orgDomain', 'orgFallbackURL', 'orgDescription', 'orgNotes', 'orgLogoPath'] as $column)
        {
            assert_same(null, $state['org'][$column], $column . ' removed');
        }

        assert_true($state['link'] !== null, 'The link is kept, not deleted (D-041)');
        assert_same(0, (int) $state['link']['isActive'], 'It is switched off');
        assert_same(4242, (int) $state['link']['qrCodeExternalID'], 'Its QR code connection is kept (D-041)');
        assert_same('2026-01-01 00:00:00', $state['link']['qrCodeLinkedAt'], 'And when it was connected');
        assert_same(0, (int) $state['org']['isActive'], 'No link works, so the organisation is switched off (D-041)');
        assert_same(0, $state['open'], 'Its custom domain is no longer open');
        assert_same(1, $state['blocked'], 'It is kept as a blocked entry (D-039)');
        assert_same(0, $state['domains'], 'Its old domain record is removed');
        assert_same('cancelled', $state['invite'], 'A pending invitation into it is cancelled');
        assert_same('[erased]', g2ml_erase247_data(g2ml_erase247_fetch_log($db, $solo['log']))['orgName'], 'Its name is removed from the log');

        assert_same('domain_not_configured', g2ml_erase247_lookup($db, $solo['domain'], $solo['code']), 'A visit to the blocked domain never falls back to g2my.link codes (the page shows "not found")');

        $claim = g2ml_erase247_count($db, 'SELECT COUNT(*) AS `n` FROM `tblOrgShortDomains` WHERE `shortDomain` = ?', [$solo['domain']]);
        assert_same(1, $claim, 'The entry stays, so the unique key stops anybody else adding it');
    }
    finally
    {
        g2ml_erase247_cleanup($db, $world);
    }
});

test('organisation choice (#247, D-041/D-039): "remove" with links kept for a period: they work until then, then the domain is blocked and all is switched off', function () use ($db): void
{
    $world = g2ml_erase247_world();

    try
    {
        $solo = g2ml_erase247_solo($db, $world);

        // A member erased earlier, who chose to keep their link for ever.
        $earlier = g2ml_erase247_user($db, $world, 'e', $solo['org']);
        // Erased before the request, so dated then: a change at or after the answer would block the removal (#379, D-119).
        g2ml_erase247_run($db, "UPDATE `tblUsers` SET `isActive` = 0, `createdAt` = '2020-01-01 00:00:00', `updatedAt` = '2020-01-01 00:00:00' WHERE `userUID` = ?", [$earlier]);
        g2ml_erase247_insert($db, 'tblShortURLs', [
            'orgHandle' => $solo['org'], 'shortCode' => $world['marker'] . 'earlier', 'destinationURL' => 'https://example.com/earlier',
            'createdByUserUID' => null, 'isActive' => 1, 'keptByDeletionRequestUID' => 999999999, 'qrCodeExternalID' => 77,
        ]);

        assert_true(g2ml_erase247_erase($solo['person'], $solo['actor'], '30_days', 'remove'), 'The erasure succeeds');

        $earlierLink = g2ml_erase247_row($db, 'SELECT `isActive`, `qrCodeExternalID` FROM `tblShortURLs` WHERE `shortCode` = ?', [$world['marker'] . 'earlier']);
        assert_same(0, (int) $earlierLink['isActive'], 'A link left by a member erased earlier is switched off when the organisation is removed (review round 3)');
        assert_same(77, (int) $earlierLink['qrCodeExternalID'], 'It is kept, with its QR code connection');

        $state = g2ml_erase247_org_state($db, $solo);
        assert_same('[DELETED]', $state['org']['orgName'], 'Name removed');
        assert_same(1, (int) $state['link']['isActive'], 'The link is still on: removal does not override the 30 days (D-041)');
        assert_same(1, (int) $state['org']['isActive'], 'The organisation stays on while a link works');
        assert_same(1, $state['open'], 'The custom domain stays open, so the link keeps working on it');

        // A job run before the 30 days are up changes nothing.
        g2ml_blockFreedDomains(50, microtime(true) + 10);
        assert_same(1, g2ml_erase247_org_state($db, $solo)['open'], 'Still open while the link works');

        // The 30 days pass.
        g2ml_erase247_run($db, 'UPDATE `tblShortURLs` SET `endDate` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE `shortCode` = ?', [$solo['code']]);
        $report = g2ml_cronRunRetentionJob(30, 500);
        assert_true($report['erasure']['domains']['blocked'] >= 1, 'The retention job blocks it now, whatever the retention switch says');

        $state = g2ml_erase247_org_state($db, $solo);
        assert_same(1, $state['blocked'], 'The domain is now a blocked entry');
        assert_same(0, (int) $state['link']['isActive'], 'The link is switched off, not deleted');
        assert_same(4242, (int) $state['link']['qrCodeExternalID'], 'Its QR code connection is kept');
        assert_same(0, (int) $state['org']['isActive'], 'And the organisation is switched off');
    }
    finally
    {
        g2ml_erase247_cleanup($db, $world);
    }
});

test('organisation choice (#247, D-031): "keep" changes nothing about the organisation', function () use ($db): void
{
    $world = g2ml_erase247_world();

    try
    {
        $kept = g2ml_erase247_solo($db, $world);
        $before = g2ml_erase247_org_state($db, $kept);
        assert_true(g2ml_erase247_erase($kept['person'], $kept['actor'], 'off', 'keep'), 'The erasure succeeds');
        $after = g2ml_erase247_org_state($db, $kept);
        assert_same($before['org']['orgName'], $after['org']['orgName'], 'Name kept');
        assert_same($before['org']['orgDescription'], $after['org']['orgDescription'], 'Description kept');
        assert_same(1, $after['open'], 'Domain kept');
        assert_same('pending', $after['invite'], 'Invitation left alone');
    }
    finally
    {
        g2ml_erase247_cleanup($db, $world);
    }
});

test('organisation choice (#247, D-040): never asked means the account is erased on time and the details wait for an e-mailed answer', function () use ($db): void
{
    $world = g2ml_erase247_world();

    try
    {
        $solo = g2ml_erase247_solo($db, $world);
        $mate = g2ml_erase247_user($db, $world, 'm', $solo['org']);

        // Asked while somebody else was a member, so not asked about it.
        $request = g2ml_requestDataDeletion($solo['person'], null, 'off');
        assert_true($request['success'], 'The request is accepted');

        // The other member leaves before the erasure.
        g2ml_erase247_run($db, 'UPDATE `tblUsers` SET `isActive` = 0 WHERE `userUID` = ?', [$mate]);

        g2ml_erase247_mailer(true);
        assert_true(g2ml_processDataDeletion((int) $request['requestUID'], $solo['actor']), 'The account is erased on time');

        $mail = $GLOBALS['g2ml_erase247_mail'];
        assert_same(1, count($mail), 'One e-mail is sent');
        assert_same(g2ml_erase247_email($world, 's' . (count($world['orgs']))), $mail[0]['email'], 'To the person\'s own address, read before it was erased');
        assert_true(str_starts_with($mail[0]['data']['answerURL'], 'https://go2my.link/organisation-choice?token='), 'The link uses the main site\'s address for this environment');
        assert_same('Salem874 Studio', $mail[0]['data']['orgName'], 'It names the organisation');

        $row = g2ml_erase247_row($db, 'SELECT `status`, `orgChoice`, `orgChoiceTokenHash`, TIMESTAMPDIFF(DAY, UTC_TIMESTAMP(), `orgChoiceDeadline`) AS `daysLeft` FROM `tblDataDeletionRequests` WHERE `requestUID` = ?', [(int) $request['requestUID']]);
        assert_same('completed', $row['status'], 'The erasure is complete');
        assert_same(null, $row['orgChoice'], 'No answer yet');
        assert_same(64, strlen((string) $row['orgChoiceTokenHash']), 'Only a token hash is stored');
        assert_true((int) $row['daysLeft'] >= 29 && (int) $row['daysLeft'] <= 30, 'The deadline is the 30-day default');
        assert_same('Salem874 Studio', g2ml_erase247_org_state($db, $solo)['org']['orgName'], 'The details wait');
        assert_same('deleted_' . $solo['person'] . '@anonymised.go2my.link', g2ml_erase247_row($db, 'SELECT `email` FROM `tblUsers` WHERE `userUID` = ?', [$solo['person']])['email'], 'No e-mail address is kept for the question');

        // A repeat run does not make a second question.
        $hashBefore = $row['orgChoiceTokenHash'];
        assert_true(g2ml_anonymiseUserData($solo['person'], 'off', null, (int) $request['requestUID']), 'A repeat run succeeds');
        assert_same($hashBefore, g2ml_erase247_row($db, 'SELECT `orgChoiceTokenHash` FROM `tblDataDeletionRequests` WHERE `requestUID` = ?', [(int) $request['requestUID']])['orgChoiceTokenHash'], 'The first link stays the one that works');

        assert_same(1, count($GLOBALS['g2ml_erase247_mail']), 'The repeat run sends no second e-mail');

        // The person answers "keep" from the e-mailed link.
        $token = g2ml_erase247_mailed_token();
        $found = g2ml_orgChoiceFind($token);
        assert_same('Salem874 Studio', $found['orgName'], 'The link finds the question');
        assert_same('kept', g2ml_orgChoiceAnswer($token, 'keep'), 'The answer is taken, and says what it did');
        assert_same('keep', g2ml_erase247_row($db, 'SELECT `orgChoice` FROM `tblDataDeletionRequests` WHERE `requestUID` = ?', [(int) $request['requestUID']])['orgChoice'], 'And stored');
        assert_same('Salem874 Studio', g2ml_erase247_org_state($db, $solo)['org']['orgName'], 'Kept');
        assert_same('invalid', g2ml_orgChoiceAnswer($token, 'remove'), 'The link works only once');
        assert_same('invalid', g2ml_orgChoiceAnswer(str_repeat('0', 64), 'remove'), 'A made-up link does nothing');
    }
    finally
    {
        g2ml_erase247_cleanup($db, $world);
    }
});

test('organisation choice (#247, D-040): an e-mailed "remove", or no answer by the deadline, removes with the same rules', function () use ($db): void
{
    $world = g2ml_erase247_world();

    try
    {
        // Answered "remove" by e-mail.
        g2ml_erase247_mailer(true);

        $first = g2ml_erase247_solo($db, $world);
        $firstRequest = g2ml_requestDataDeletion($first['person'], null, 'forever');
        g2ml_erase247_run($db, 'UPDATE `tblDataDeletionRequests` SET `orgChoice` = NULL WHERE `requestUID` = ?', [(int) $firstRequest['requestUID']]);
        assert_true(g2ml_processDataDeletion((int) $firstRequest['requestUID'], $first['actor']), 'Erased');
        $token = g2ml_erase247_mailed_token();
        assert_same('removed', g2ml_orgChoiceAnswer($token, 'remove'), 'Answered remove after erasure: removed now');
        $state = g2ml_erase247_org_state($db, $first);
        assert_same('[DELETED]', $state['org']['orgName'], 'Details removed');
        assert_same(1, (int) $state['link']['isActive'], 'The link kept for ever still works (D-041)');
        assert_same(1, $state['open'], 'So its domain stays open');

        // No answer by the deadline.
        $second = g2ml_erase247_solo($db, $world);
        $secondRequest = g2ml_requestDataDeletion($second['person'], null, 'off');
        g2ml_erase247_run($db, 'UPDATE `tblDataDeletionRequests` SET `orgChoice` = NULL WHERE `requestUID` = ?', [(int) $secondRequest['requestUID']]);
        assert_true(g2ml_processDataDeletion((int) $secondRequest['requestUID'], $second['actor']), 'Erased');
        $late = g2ml_erase247_mailed_token();
        g2ml_erase247_run($db, 'UPDATE `tblDataDeletionRequests` SET `orgChoiceDeadline` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE `requestUID` = ?', [(int) $secondRequest['requestUID']]);

        $report = g2ml_cronRunRetentionJob(30, 500);
        assert_true($report['erasure']['orgChoices']['settled'] >= 1, 'The retention job settles it as remove');

        $request = g2ml_erase247_row($db, 'SELECT `orgChoice`, `orgChoiceTokenHash`, `orgChoiceDeadline` FROM `tblDataDeletionRequests` WHERE `requestUID` = ?', [(int) $secondRequest['requestUID']]);
        assert_same('remove', $request['orgChoice'], 'Stored as remove');
        assert_same(null, $request['orgChoiceTokenHash'], 'The token is forgotten');
        $state = g2ml_erase247_org_state($db, $second);
        assert_same('[DELETED]', $state['org']['orgName'], 'Details removed');
        assert_same(1, $state['blocked'], 'Its link is off, so the domain is blocked');
        assert_same(0, (int) $state['org']['isActive'], 'And the organisation switched off');
        assert_same('invalid', g2ml_orgChoiceAnswer($late, 'keep'), 'A late answer is not taken');
    }
    finally
    {
        g2ml_erase247_cleanup($db, $world);
    }
});

test('organisation choice (#247, D-031): if somebody joined before erasure, the organisation is left alone', function () use ($db): void
{
    $world = g2ml_erase247_world();

    try
    {
        $solo = g2ml_erase247_solo($db, $world);

        // "Remove", sent with the organisation the page asked about, as the Delete Account page does (#379).
        $request = g2ml_requestDataDeletion($solo['person'], null, 'off', 'remove', $solo['org']);
        assert_true($request['success'], 'The request is accepted');

        g2ml_erase247_user($db, $world, 'j', $solo['org']);

        assert_true(g2ml_processDataDeletion((int) $request['requestUID'], $solo['actor']), 'The erasure succeeds');

        $state = g2ml_erase247_org_state($db, $solo);
        assert_same('Salem874 Studio', $state['org']['orgName'], 'The organisation now has another member, so its name stays');
        assert_same(1, $state['open'], 'And its domain');
        assert_same(1, (int) $state['link']['isActive'], 'And its link stays on (D-022)');
    }
    finally
    {
        g2ml_erase247_cleanup($db, $world);
    }
});

test('organisation choice (#247, D-031): only asked of an only member; a wrong answer is refused', function () use ($db): void
{
    $world = g2ml_erase247_world();

    try
    {
        $solo = g2ml_erase247_solo($db, $world);
        assert_same(['orgHandle' => $solo['org'], 'orgName' => 'Salem874 Studio'], g2ml_soleOrganisationFor(getDB(), $solo['person']), 'The only member is asked');
        assert_false(g2ml_requestDataDeletion($solo['person'], null, 'off', 'Remove')['success'], 'An unknown answer is refused');
        assert_same(0, g2ml_erase247_count($db, 'SELECT COUNT(*) AS `n` FROM `tblDataDeletionRequests` WHERE `userUID` = ?', [$solo['person']]), 'Nothing is recorded');

        $loner = g2ml_erase247_user($db, $world, 'l');
        assert_same(null, g2ml_soleOrganisationFor(getDB(), $loner), 'Somebody in the shared default organisation is not asked');
        assert_true(g2ml_requestDataDeletion($loner, null, 'off', 'keep')['success'], 'Their request is accepted');
        $request = g2ml_erase247_row($db, 'SELECT `orgChoice` FROM `tblDataDeletionRequests` WHERE `userUID` = ?', [$loner]);
        assert_same(null, $request['orgChoice'], 'And no organisation answer is stored for them');
    }
    finally
    {
        g2ml_erase247_cleanup($db, $world);
    }
});

test('organisation choice (#247, D-047): while the question cannot be e-mailed the erasure waits; once it can, it completes', function () use ($db): void
{
    $world = g2ml_erase247_world();

    try
    {
        $solo = g2ml_erase247_solo($db, $world);
        $request = g2ml_requestDataDeletion($solo['person'], null, 'off');
        assert_true($request['success'], 'The request is accepted');

        g2ml_erase247_mailer(false);
        assert_false(g2ml_processDataDeletion((int) $request['requestUID'], $solo['actor']), 'The erasure waits');

        $row = g2ml_erase247_row($db, 'SELECT `status`, `orgChoiceTokenHash`, `orgChoiceDeadline`, `orgChoiceSendFailedAt`, `lastAttemptAt` FROM `tblDataDeletionRequests` WHERE `requestUID` = ?', [(int) $request['requestUID']]);
        assert_same('pending', $row['status'], 'The request stays pending');
        assert_same(null, $row['orgChoiceTokenHash'], 'No link is waiting, so none can run out and remove anything');
        assert_same(null, $row['orgChoiceDeadline'], 'And no deadline');
        assert_true($row['orgChoiceSendFailedAt'] !== null, 'The first failure is recorded');
        assert_true($row['lastAttemptAt'] !== null, 'The failed attempt is recorded, so the job tries others first');
        $user = g2ml_erase247_row($db, 'SELECT `email`, `isActive` FROM `tblUsers` WHERE `userUID` = ?', [$solo['person']]);
        assert_same(1, (int) $user['isActive'], 'The account is not erased yet');
        assert_false(str_ends_with($user['email'], '@anonymised.go2my.link'), 'Its address is still there for the next try');

        g2ml_erase247_mailer(true);
        assert_true(g2ml_processDataDeletion((int) $request['requestUID'], $solo['actor']), 'The next run succeeds once e-mail works');
        assert_same('completed', g2ml_erase247_row($db, 'SELECT `status` FROM `tblDataDeletionRequests` WHERE `requestUID` = ?', [(int) $request['requestUID']])['status'], 'Completed');
        assert_same(1, count($GLOBALS['g2ml_erase247_mail']), 'And the question went out once');
    }
    finally
    {
        g2ml_erase247_cleanup($db, $world);
    }
});

test('organisation choice (#247, D-047): after the retry days the account is erased anyway, the question counts as unanswered, and the administrator is told', function () use ($db): void
{
    $world = g2ml_erase247_world();

    try
    {
        $solo = g2ml_erase247_solo($db, $world);
        $request = g2ml_requestDataDeletion($solo['person'], null, 'off');
        $requestUID = (int) $request['requestUID'];

        g2ml_erase247_mailer(false);
        assert_false(g2ml_processDataDeletion($requestUID, $solo['actor']), 'The first try waits');
        g2ml_erase247_run($db, 'UPDATE `tblDataDeletionRequests` SET `orgChoiceSendFailedAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 8 DAY) WHERE `requestUID` = ?', [$requestUID]);

        assert_true(g2ml_processDataDeletion($requestUID, $solo['actor']), 'After 7 days of failures the account is erased anyway');

        $row = g2ml_erase247_row($db, 'SELECT `status`, `orgChoice`, `orgChoiceTokenHash`, TIMESTAMPDIFF(DAY, UTC_TIMESTAMP(), `orgChoiceDeadline`) AS `daysLeft` FROM `tblDataDeletionRequests` WHERE `requestUID` = ?', [$requestUID]);
        assert_same('completed', $row['status'], 'Completed');
        assert_same(null, $row['orgChoice'], 'Unanswered');
        assert_same(null, $row['orgChoiceTokenHash'], 'With no link');
        assert_true((int) $row['daysLeft'] >= 29, 'Its details wait for the usual 30 days');
        assert_same('Salem874 Studio', g2ml_erase247_org_state($db, $solo)['org']['orgName'], 'Not removed yet');

        $notice = g2ml_erase247_row($db, "SELECT `logUID`, CAST(`logData` AS CHAR) AS `d` FROM `tblActivityLog` WHERE `logAction` = 'org_choice_undelivered' ORDER BY `logUID` DESC LIMIT 1");
        assert_true($notice !== null, 'The administrator is told in the activity log');
        $GLOBALS['g2ml_erase247_logUIDs'][] = (int) $notice['logUID'];
        assert_same($requestUID, (int) json_decode($notice['d'], true)['requestUID'], 'Naming the request');
        assert_false(strpos($notice['d'], '@') !== false, 'Without any address');

        g2ml_erase247_run($db, 'UPDATE `tblDataDeletionRequests` SET `orgChoiceDeadline` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE `requestUID` = ?', [$requestUID]);
        g2ml_orgChoiceApplyExpired(50, microtime(true) + 10);
        assert_same('[DELETED]', g2ml_erase247_org_state($db, $solo)['org']['orgName'], 'Then the details are removed like any unanswered question');
        assert_same(2, count($GLOBALS['g2ml_erase247_mail']), 'Each run tried to send, and the mail system refused both; the second run then gave up');
    }
    finally
    {
        g2ml_erase247_cleanup($db, $world);
    }
});

test('organisation choice (#247, D-047): an address that can never be sent to is not handed to the mail system, and is retried like any other failure', function () use ($db): void
{
    $world = g2ml_erase247_world();

    try
    {
        $solo = g2ml_erase247_solo($db, $world);
        g2ml_erase247_run($db, 'UPDATE `tblUsers` SET `email` = ? WHERE `userUID` = ?', ['s' . "\u{00e4}" . $world['marker'] . '@erasure247.test', $solo['person']]);
        $request = g2ml_requestDataDeletion($solo['person'], null, 'off');

        g2ml_erase247_mailer(true);
        assert_false(g2ml_processDataDeletion((int) $request['requestUID'], $solo['actor']), 'It waits');
        assert_same(0, count($GLOBALS['g2ml_erase247_mail']), 'Nothing is sent to an address that fails the check');
    }
    finally
    {
        g2ml_erase247_cleanup($db, $world);
    }
});

test('organisation choice (#247, round 4): once sent, a failure later in the erasure keeps the link and sends no second e-mail', function () use ($db): void
{
    $world = g2ml_erase247_world();

    try
    {
        $solo = g2ml_erase247_solo($db, $world);
        $consent = g2ml_erase247_insert($db, 'tblConsentRecords', ['userUID' => $solo['person'], 'consentType' => 'analytics', 'consentGiven' => 1]);
        $request = g2ml_requestDataDeletion($solo['person'], null, 'off');

        g2ml_erase247_mailer(true);
        g2ml_erase247_block_consent($db, $world, $consent);
        assert_false(g2ml_processDataDeletion((int) $request['requestUID'], $solo['actor']), 'The erasure fails after the e-mail went out');
        assert_same(1, count($GLOBALS['g2ml_erase247_mail']), 'One e-mail');
        $token = g2ml_erase247_mailed_token();
        assert_true(g2ml_orgChoiceFind($token) !== null, 'Its link still works');

        mysqli_query($db, 'DROP TRIGGER IF EXISTS `' . $world['marker'] . '_block`');
        assert_true(g2ml_processDataDeletion((int) $request['requestUID'], $solo['actor']), 'The next run completes the erasure');
        assert_same(1, count($GLOBALS['g2ml_erase247_mail']), 'Without a second e-mail');
        assert_true(g2ml_orgChoiceFind($token) !== null, 'The first link still works');

        assert_true(g2ml_anonymiseUserData($solo['person'], 'off', null, (int) $request['requestUID']), 'A re-run on the erased account succeeds');
        assert_same(1, count($GLOBALS['g2ml_erase247_mail']), 'And never sends to the stand-in address');
    }
    finally
    {
        g2ml_erase247_cleanup($db, $world);
    }
});

test('organisation choice (#247, round 5): the answer page is told what really happened; a cancelled request\'s link does nothing', function () use ($db): void
{
    $world = g2ml_erase247_world();

    try
    {
        g2ml_erase247_mailer(true);

        // Answered while the erasure is still waiting (it failed after the
        // e-mail went out): stored, and carried out by the erasure.
        $waiting = g2ml_erase247_solo($db, $world);
        $consent = g2ml_erase247_insert($db, 'tblConsentRecords', ['userUID' => $waiting['person'], 'consentType' => 'analytics', 'consentGiven' => 1]);
        $waitingRequest = g2ml_requestDataDeletion($waiting['person'], null, 'off');
        g2ml_erase247_block_consent($db, $world, $consent);
        assert_false(g2ml_processDataDeletion((int) $waitingRequest['requestUID'], $waiting['actor']), 'The erasure fails after the e-mail went out');
        assert_same('removed_later', g2ml_orgChoiceAnswer(g2ml_erase247_mailed_token(), 'remove'), 'Not erased yet: the answer is saved for the erasure');
        assert_same('Salem874 Studio', g2ml_erase247_org_state($db, $waiting)['org']['orgName'], 'Nothing is removed yet');
        mysqli_query($db, 'DROP TRIGGER IF EXISTS `' . $world['marker'] . '_block`');
        assert_true(g2ml_processDataDeletion((int) $waitingRequest['requestUID'], $waiting['actor']), 'The erasure completes');
        assert_same('[DELETED]', g2ml_erase247_org_state($db, $waiting)['org']['orgName'], 'And carries out the saved answer');

        // Somebody joined after the erasure: nothing is removed.
        $joined = g2ml_erase247_solo($db, $world);
        $joinedRequest = g2ml_requestDataDeletion($joined['person'], null, 'off');
        assert_true(g2ml_processDataDeletion((int) $joinedRequest['requestUID'], $joined['actor']), 'Erased');
        $joinedToken = g2ml_erase247_mailed_token();
        g2ml_erase247_user($db, $world, 'n', $joined['org']);
        assert_same('team', g2ml_orgChoiceAnswer($joinedToken, 'remove'), 'The organisation has an active member now');
        assert_same('Salem874 Studio', g2ml_erase247_org_state($db, $joined)['org']['orgName'], 'So nothing is removed');

        // A cancelled request: its link finds nothing and does nothing.
        $cancelled = g2ml_erase247_solo($db, $world);
        $cancelledRequest = g2ml_requestDataDeletion($cancelled['person'], null, 'off');
        $cancelledToken = bin2hex(random_bytes(32));
        g2ml_erase247_run($db, 'UPDATE `tblDataDeletionRequests` SET `status` = \'rejected\', `orgChoiceTokenHash` = ?, `orgChoiceDeadline` = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 DAY) WHERE `requestUID` = ?', [hash('sha256', $cancelledToken), (int) $cancelledRequest['requestUID']]);
        assert_same(null, g2ml_orgChoiceFind($cancelledToken), 'The link of a cancelled request finds nothing');
        assert_same('invalid', g2ml_orgChoiceAnswer($cancelledToken, 'remove'), 'And does nothing');
        g2ml_erase247_run($db, 'UPDATE `tblDataDeletionRequests` SET `orgChoiceDeadline` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE `requestUID` = ?', [(int) $cancelledRequest['requestUID']]);
        g2ml_orgChoiceApplyExpired(50, microtime(true) + 10);
        assert_same('Salem874 Studio', g2ml_erase247_org_state($db, $cancelled)['org']['orgName'], 'Nor does its deadline');
        assert_same(null, g2ml_erase247_row($db, 'SELECT `orgChoice` FROM `tblDataDeletionRequests` WHERE `requestUID` = ?', [(int) $cancelledRequest['requestUID']])['orgChoice'], 'No answer is stored on it');
    }
    finally
    {
        g2ml_erase247_cleanup($db, $world);
    }
});

test('erasure job (#247, round 4): a request that keeps failing goes behind the others', function () use ($db): void
{
    $world = g2ml_erase247_world();

    try
    {
        $stuck = g2ml_erase247_user($db, $world, 'k');
        $fresh = g2ml_erase247_user($db, $world, 'f');
        $stuckUID = g2ml_erase247_insert($db, 'tblDataDeletionRequests', ['userUID' => $stuck, 'requestType' => 'deletion', 'status' => 'pending', 'createdAt' => '2000-01-01 00:00:00', 'lastAttemptAt' => gmdate('Y-m-d H:i:s')]);
        $freshUID = g2ml_erase247_insert($db, 'tblDataDeletionRequests', ['userUID' => $fresh, 'requestType' => 'deletion', 'status' => 'pending', 'createdAt' => '2000-01-02 00:00:00']);

        $due = g2ml_cronFindDueDeletionRequests(30, 1000);
        $order = [];

        foreach ($due as $dueRow)
        {
            $order[] = (int) $dueRow['requestUID'];
        }

        assert_true(array_search($freshUID, $order, true) < array_search($stuckUID, $order, true), 'The fresh request comes before the one that failed, though it is newer');
    }
    finally
    {
        g2ml_erase247_cleanup($db, $world);
    }
});

test('erasure follow-up (#247, round 4): removed organisations whose links still work never hold back one that is ready', function () use ($db): void
{
    $world = g2ml_erase247_world();

    try
    {
        $busy  = g2ml_erase247_org($db, $world);
        $ready = g2ml_erase247_org($db, $world);
        g2ml_erase247_run($db, 'UPDATE `tblOrganisations` SET `removedAt` = \'2000-01-01 00:00:00\' WHERE `orgHandle` = ?', [$busy]);
        g2ml_erase247_run($db, 'UPDATE `tblOrganisations` SET `removedAt` = UTC_TIMESTAMP() WHERE `orgHandle` = ?', [$ready]);
        g2ml_erase247_insert($db, 'tblShortURLs', ['orgHandle' => $busy, 'shortCode' => $world['marker'] . 'busy', 'destinationURL' => 'https://example.com/b', 'isActive' => 1]);
        g2ml_erase247_insert($db, 'tblOrgShortDomains', ['orgHandle' => $busy, 'shortDomain' => 'go.' . $world['marker'] . 'busy.example', 'verificationStatus' => 'verified', 'isActive' => 1]);
        g2ml_erase247_insert($db, 'tblOrgShortDomains', ['orgHandle' => $ready, 'shortDomain' => 'go.' . $world['marker'] . 'ready.example', 'verificationStatus' => 'verified', 'isActive' => 1]);

        g2ml_blockFreedDomains(1, microtime(true) + 10);

        assert_same(1, g2ml_erase247_count($db, 'SELECT COUNT(*) AS `n` FROM `tblOrgShortDomains` WHERE `orgHandle` = ? AND `blockedAt` IS NOT NULL', [$ready]), 'The ready one is finished, even with a batch of one');
        assert_same(0, g2ml_erase247_count($db, 'SELECT COUNT(*) AS `n` FROM `tblOrgShortDomains` WHERE `orgHandle` = ? AND `blockedAt` IS NOT NULL', [$busy]), 'The busy one waits while its link works');
    }
    finally
    {
        g2ml_erase247_cleanup($db, $world);
    }
});

test('organisation choice (#247, review round 3): an organisation merely named [DELETED] is not treated as removed', function () use ($db): void
{
    $world = g2ml_erase247_world();

    try
    {
        $orgHandle = g2ml_erase247_org($db, $world);
        g2ml_erase247_run($db, 'UPDATE `tblOrganisations` SET `orgName` = \'[DELETED]\' WHERE `orgHandle` = ?', [$orgHandle]);
        g2ml_erase247_insert($db, 'tblOrgShortDomains', ['orgHandle' => $orgHandle, 'shortDomain' => 'go.' . $world['marker'] . 'named.example', 'verificationStatus' => 'verified', 'isActive' => 1]);

        g2ml_blockFreedDomains(50, microtime(true) + 10);

        assert_same(1, (int) g2ml_erase247_row($db, 'SELECT `isActive` FROM `tblOrganisations` WHERE `orgHandle` = ?', [$orgHandle])['isActive'], 'It stays switched on');
        assert_same(0, g2ml_erase247_count($db, 'SELECT COUNT(*) AS `n` FROM `tblOrgShortDomains` WHERE `orgHandle` = ? AND `blockedAt` IS NOT NULL', [$orgHandle]), 'Its address is not blocked');
    }
    finally
    {
        g2ml_erase247_cleanup($db, $world);
    }
});

// ============================================================================
// (8) The retention sweep no longer skips '0.0.0.0' rows with a browser string.
// ============================================================================
test('retention sweep (#247): a row already at 0.0.0.0 still loses its browser string', function () use ($db): void
{
    $world = g2ml_erase247_world();

    try
    {
        $old = g2ml_erase247_log($db, [
            'logAction' => $world['marker'] . 'old', 'ipAddress' => '0.0.0.0',
            'createdAt' => gmdate('Y-m-d H:i:s', time() - (120 * 86400)),
        ]);
        $recent = g2ml_erase247_log($db, [
            'logAction' => $world['marker'] . 'new', 'ipAddress' => '0.0.0.0',
            'createdAt' => gmdate('Y-m-d H:i:s', time() - (10 * 86400)),
        ]);

        setSetting('retention.enforcement_enabled', true, 'System');
        setSetting('retention.activity_log_anonymise_days', 90, 'System');
        setSetting('retention.activity_log_purge_days', 0, 'System');

        g2ml_cronRunRetentionJob(30, 500);

        assert_same(null, g2ml_erase247_fetch_log($db, $old)['requestUserAgent'], 'The old row loses its browser string');
        assert_same('Mozilla/5.0 (Person) Browser/1.2', g2ml_erase247_fetch_log($db, $recent)['requestUserAgent'], 'A recent row keeps it');

        $second = g2ml_cronRunRetentionJob(30, 500);
        assert_same(0, $second['anonymise']['swept'], 'A second run finds nothing left to do');
    }
    finally
    {
        setSetting('retention.enforcement_enabled', false, 'System');
        g2ml_erase247_cleanup($db, $world);
    }
});
