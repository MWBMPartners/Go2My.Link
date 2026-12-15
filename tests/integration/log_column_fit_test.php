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
 * 🧪 Integration tests — request text can never make a log row fail (#331)
 * ============================================================================
 *
 * The database refuses a whole INSERT when a value is too long for its column
 * or is not valid UTF-8. A visitor controls the browser name, host name,
 * address and referring page, so before #331 they could stop a row being
 * written. Rows in these tables are what the API's failed-sign-in backoff, the
 * failed-login CAPTCHA and the anonymous link limit count.
 *
 * These tests call the real functions against the real schema.
 *
 * @package    Go2My.Link
 * @subpackage Tests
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
// constant is guarded individually so this file composes with any sibling
// integration file that already defined them.
// ----------------------------------------------------------------------------
if (!defined('DB_HOST'))
{
    $g2mlLogFitTestHost = getenv('G2ML_TEST_DB_HOST');

    // Use the local machine when no database host is given.
    if ($g2mlLogFitTestHost === false || $g2mlLogFitTestHost === '')
    {
        $g2mlLogFitTestHost = '127.0.0.1';
    }

    // Tell the application the database host.
    define('DB_HOST', $g2mlLogFitTestHost);
}

// Take the database port from the environment when the application has none yet.
if (!defined('DB_PORT'))
{
    $g2mlLogFitTestPortRaw = getenv('G2ML_TEST_DB_PORT');

    // Use the standard MySQL port when none is given.
    if ($g2mlLogFitTestPortRaw === false || $g2mlLogFitTestPortRaw === '')
    {
        $g2mlLogFitTestPortRaw = '3306';
    }

    // Tell the application the database port, as a number.
    define('DB_PORT', (int) $g2mlLogFitTestPortRaw);
}

// Take the database user from the environment when the application has none yet.
if (!defined('DB_USER'))
{
    $g2mlLogFitTestUser = getenv('G2ML_TEST_DB_USER');

    // Use the administrator account when none is given.
    if ($g2mlLogFitTestUser === false || $g2mlLogFitTestUser === '')
    {
        $g2mlLogFitTestUser = 'root';
    }

    // Tell the application the database user.
    define('DB_USER', $g2mlLogFitTestUser);
}

// Take the database password from the environment when the application has none yet.
if (!defined('DB_PASS'))
{
    $g2mlLogFitTestPass = getenv('G2ML_TEST_DB_PASS');

    // An unset password means an empty password.
    if ($g2mlLogFitTestPass === false)
    {
        $g2mlLogFitTestPass = '';
    }

    // Tell the application the database password.
    define('DB_PASS', $g2mlLogFitTestPass);
}

// Take the database name from the environment when the application has none yet.
if (!defined('DB_NAME'))
{
    $g2mlLogFitTestName = getenv('G2ML_TEST_DB_NAME');

    // Use the project's usual development database name when none is given.
    if ($g2mlLogFitTestName === false || $g2mlLogFitTestName === '')
    {
        $g2mlLogFitTestName = 'mwtools_Go2MyLink';
    }

    // Tell the application the database name.
    define('DB_NAME', $g2mlLogFitTestName);
}

// Use the four-byte Unicode character set when the application has no setting yet.
if (!defined('DB_CHARSET'))
{
    define('DB_CHARSET', 'utf8mb4');
}

// ----------------------------------------------------------------------------
// Load the real application code under test and its dependencies.
// ----------------------------------------------------------------------------
$g2mlLogFitFunctionsDir = dirname(__DIR__, 2) . '/web/_functions';

require_once $g2mlLogFitFunctionsDir . '/db_connect.php';
require_once $g2mlLogFitFunctionsDir . '/db_query.php';
require_once $g2mlLogFitFunctionsDir . '/security.php';
require_once $g2mlLogFitFunctionsDir . '/settings.php';
require_once $g2mlLogFitFunctionsDir . '/api_ratelimit.php';
require_once $g2mlLogFitFunctionsDir . '/activity_logger.php';
require_once $g2mlLogFitFunctionsDir . '/cookie_consent.php';
require_once $g2mlLogFitFunctionsDir . '/session.php';
require_once $g2mlLogFitFunctionsDir . '/error_handler.php';

// ----------------------------------------------------------------------------
// Helpers
// ----------------------------------------------------------------------------

/**
 * Run a callback with the given request values in $_SERVER, then put $_SERVER
 * back. PHP's error log is sent to a temporary file meanwhile.
 *
 * @param  array<string, string> $server
 * @param  callable              $callback
 * @return mixed  Whatever the callback returns
 */
function g2ml_logfit_test_request(array $server, callable $callback): mixed
{
    $savedServer = $_SERVER;
    $savedLog    = (string) ini_get('error_log');
    $logFile     = (string) tempnam(sys_get_temp_dir(), 'g2ml_logfit_');

    // Copy the wanted values into the request the code under test will see.
    foreach ($server as $key => $value)
    {
        $_SERVER[$key] = $value;
    }

    // Send the PHP error log to a temporary file for the moment, so the test does not fill the real one.
    ini_set('error_log', $logFile);

    // Run the callback, then always put the request values and the log setting back and delete the temporary log.
    try
    {
        return $callback();
    }
    finally
    {
        $_SERVER = $savedServer;
        ini_set('error_log', $savedLog);
        @unlink($logFile);
    }
}

/**
 * Read every row of one log table for an IP address, oldest first.
 *
 * @param  mysqli $db
 * @param  string $table      One of the fixed table names used below
 * @param  string $ipAddress
 * @return array<int, array<string, mixed>>
 */
function g2ml_logfit_test_rows(mysqli $db, string $table, string $ipAddress): array
{
    $statement = $db->prepare('SELECT * FROM `' . $table . '` WHERE `ipAddress` = ?');
    $statement->bind_param('s', $ipAddress);
    $statement->execute();
    $rows = $statement->get_result()->fetch_all(MYSQLI_ASSOC);
    $statement->close();

    return $rows;
}

/**
 * Delete every row of one log table for an IP address.
 */
function g2ml_logfit_test_clear(mysqli $db, string $table, string $ipAddress): void
{
    $statement = $db->prepare('DELETE FROM `' . $table . '` WHERE `ipAddress` = ?');
    $statement->bind_param('s', $ipAddress);
    $statement->execute();
    $statement->close();
}

/**
 * Browser names that made the old code's INSERT fail: stray bytes, and a
 * two-byte letter lying across the 500th byte.
 *
 * @return array<string, string>
 */
function g2ml_logfit_test_agents(): array
{
    return [
        'stray bytes'              => "agent \xFF\xC3 end",
        'letter across the cut'    => str_repeat('a', 499) . str_repeat('é', 20),
        'four-byte letters'        => str_repeat('🔒', 700),
    ];
}

// ============================================================================
// API request log
// ============================================================================

// A bad browser name or route must still write the row, and the failed-sign-in backoff must count it.
test('API log (#331): a bad browser name or route still writes the row, and the failed-sign-in backoff counts it', function () use ($db): void
{
    $ip = '198.51.100.31';
    g2ml_logfit_test_clear($db, 'tblAPIRequestLog', $ip);
    mysqli_query($db, "UPDATE `tblSettings` SET `settingValue` = '5' WHERE `settingID` = 'api.preauth_fail_per_minute'");
    loadSettingsCache();

    // Build the attempts: each odd browser name on a normal route, then two odd routes.
    try
    {
        $attempts = [];

        // One attempt for each odd browser name.
        foreach (g2ml_logfit_test_agents() as $agent)
        {
            $attempts[] = ['/api/v1/urls', 'GET', $agent];
        }

        // Stray bytes in the route, and a route cut part way through a letter
        $attempts[] = ["/api/v1/\xFF\xFE", 'GET', 'ua'];
        $attempts[] = ['/api/v1/' . str_repeat('é', 400), "G\xFF", 'ua'];

        // Log each attempt as a failed sign-in with no key.
        foreach ($attempts as $index => $attempt)
        {
            g2ml_logfit_test_request([], function () use ($attempt, $ip): void
            {
                g2ml_apiLogRequest(null, $attempt[0], $attempt[1], 401, 3, $ip, $attempt[2], null);
            });

            // After each attempt there must be one more stored row.
            assert_same($index + 1, count(g2ml_logfit_test_rows($db, 'tblAPIRequestLog', $ip)), 'Attempt ' . $index . ' must write its row');
        }

        // Read all the stored rows and start counting routes that were cut.
        $rows = g2ml_logfit_test_rows($db, 'tblAPIRequestLog', $ip);
        $longRoutes = 0;

        // Each stored browser name must be valid text and no longer than its column.
        foreach ($rows as $row)
        {
            assert_true(mb_check_encoding((string) $row['userAgent'], 'UTF-8'));
            assert_true(mb_strlen((string) $row['userAgent'], 'UTF-8') <= 500);

            // Count the routes that were cut to exactly 255 characters.
            if (mb_strlen((string) $row['endpoint'], 'UTF-8') === 255)
            {
                $longRoutes++;
            }
        }

        // Exactly one route was cut, and all five failed attempts count toward the backoff.
        assert_same(1, $longRoutes, 'The long route is cut to 255 characters');
        assert_false(g2ml_apiCheckPreAuthBackoff($ip)['allowed'], 'All five failed sign-ins must count');
    }
    finally
    {
        mysqli_query($db, "UPDATE `tblSettings` SET `settingValue` = '20' WHERE `settingID` = 'api.preauth_fail_per_minute'");
        loadSettingsCache();
        g2ml_logfit_test_clear($db, 'tblAPIRequestLog', $ip);
    }
});

// ============================================================================
// Activity log
// ============================================================================

// Over-long or badly encoded request values must still write the activity row.
test('activity log (#331): over-long or badly encoded request values still write the row', function () use ($db): void
{
    $ip = '198.51.100.32';
    g2ml_logfit_test_clear($db, 'tblActivityLog', $ip);
    loadSettingsCache();

    // The request values to try, each one too long or badly encoded.
    $cases = [
        'long host name'        => ['HTTP_HOST' => str_repeat('h', 600)],
        'bad host name'         => ['HTTP_HOST' => "host\xFF.test"],
        'long method'           => ['REQUEST_METHOD' => str_repeat('M', 60)],
        'bad address'           => ['REQUEST_URI' => "/\xFF/" . str_repeat('é', 600)],
        'bad referring page'    => ['HTTP_REFERER' => "https://example.test/\xC3" . str_repeat('é', 600)],
        'long browser version'  => ['HTTP_USER_AGENT' => 'Mozilla/5.0 (Windows NT ' . str_repeat('9', 90) . ') Chrome/' . str_repeat('1', 90) . ' Safari/1'],
    ];

    // Add each odd browser name as a case too.
    foreach (g2ml_logfit_test_agents() as $name => $agent)
    {
        $cases[$name] = ['HTTP_USER_AGENT' => $agent];
    }

    // Count how many rows should be saved.
    try
    {
        $expected = 0;

        // Run each case as two events with that case's request values.
        foreach ($cases as $name => $server)
        {
            $server['REMOTE_ADDR'] = $ip;

            // The two actions that security controls count
            foreach ([['login', 'wrong_password'], ['create_link', 'success']] as $event)
            {
                $saved = g2ml_logfit_test_request($server, function () use ($event): bool
                {
                    return logActivity($event[0], $event[1], 401);
                });

                // Each event must be saved, and one more row is expected.
                $expected++;
                assert_true($saved, $name . ': ' . $event[0] . ' must be saved');
            }
        }

        // Every event must have written one row.
        assert_same($expected, count(g2ml_logfit_test_rows($db, 'tblActivityLog', $ip)));
    }
    finally
    {
        g2ml_logfit_test_clear($db, 'tblActivityLog', $ip);
    }
});

// Over-long or badly encoded values given with the event must be cut to their columns.
test('activity log (#331): over-long or badly encoded context values are cut to their columns', function () use ($db): void
{
    $ip = '198.51.100.33';
    g2ml_logfit_test_clear($db, 'tblActivityLog', $ip);
    loadSettingsCache();

    // Log one event whose values are too long or badly encoded.
    try
    {
        $saved = g2ml_logfit_test_request(['REMOTE_ADDR' => $ip], function (): bool
        {
            return logActivity(str_repeat('é', 150), str_repeat('é', 80), 404, [
                'orgHandle'      => str_repeat('é', 80),
                'shortCode'      => "\xFF" . str_repeat('é', 80),
                'destinationURL' => "https://example.test/\xFF" . str_repeat('é', 40000),
                'scanSource'     => str_repeat('é', 80),
                'countryCode'    => 'ééé',
                'regionCode'     => str_repeat('é', 20),
                'cityName'       => str_repeat('é', 300),
            ]);
        });

        // The event must be saved.
        assert_true($saved);

        // Read the stored row; there must be exactly one.
        $rows = g2ml_logfit_test_rows($db, 'tblActivityLog', $ip);
        assert_same(1, count($rows));

        // The longest each column holds, in characters.
        $limits = [
            'logAction' => 100, 'logStatus' => 50, 'orgHandle' => 50, 'shortCode' => 50,
            'scanSource' => 50, 'countryCode' => 2, 'regionCode' => 10, 'cityName' => 255,
        ];

        // Each value must be cut to exactly its column's limit.
        foreach ($limits as $column => $limit)
        {
            assert_same($limit, mb_strlen((string) $rows[0][$column], 'UTF-8'), $column);
        }

        // The long address must fit its column and still be valid text.
        assert_true(strlen((string) $rows[0]['destinationURL']) <= 65535);
        assert_true(mb_check_encoding((string) $rows[0]['destinationURL'], 'UTF-8'));
    }
    finally
    {
        g2ml_logfit_test_clear($db, 'tblActivityLog', $ip);
    }
});

// Details nested too deeply or too large are replaced by a note, and the row is kept.
test('activity log (#331): details nested too deeply or too large are replaced by a note, and the row is kept', function () use ($db): void
{
    $ip = '198.51.100.34';
    g2ml_logfit_test_clear($db, 'tblActivityLog', $ip);
    loadSettingsCache();

    // Build a value nested a given number of levels deep.
    $nested = function (int $levels): array
    {
        $data = ['a' => 'end'];

        // Wrap the value in one more level each time round.
        for ($level = 1; $level < $levels; $level++)
        {
            $data = ['a' => $data];
        }

        return $data;
    };

    // The notes the log keeps in place of details that are too deep or too large, and the four cases to try.
    $deepNote  = ['_note' => 'log data omitted from activity log (nested too deeply)'];
    $largeNote = ['_note' => 'log data omitted from activity log (too large)'];
    $cases     = [
        [$nested(31), $nested(31)],
        [$nested(32), $deepNote],
        [$nested(120), $deepNote],
        [['big' => str_repeat('a', 70000)], $largeNote],
    ];

    // Try each case in turn.
    try
    {
        foreach ($cases as $index => $case)
        {
            g2ml_logfit_test_clear($db, 'tblActivityLog', $ip);

            // Log the case's details in a sign-in event.
            $saved = g2ml_logfit_test_request(['REMOTE_ADDR' => $ip], function () use ($case): bool
            {
                return logActivity('login', 'wrong_password', 401, ['logData' => $case[0]]);
            });

            // The event must be saved, once, with the expected details.
            assert_true($saved, 'Case ' . $index . ' must be saved');
            $rows = g2ml_logfit_test_rows($db, 'tblActivityLog', $ip);
            assert_same(1, count($rows));
            assert_json_same($case[1], $rows[0]['logData'], 'Case ' . $index);
        }
    }
    finally
    {
        g2ml_logfit_test_clear($db, 'tblActivityLog', $ip);
    }
});

// ============================================================================
// Consent records and sessions
// ============================================================================

// A bad browser name must still record the consent choice.
test('consent record (#331): a bad browser name still records the choice', function () use ($db): void
{
    $ip = '198.51.100.35';
    g2ml_logfit_test_clear($db, 'tblConsentRecords', $ip);
    loadSettingsCache();
    $savedSession = $_SESSION;
    $_SESSION     = [];

    // Count how many choices should be recorded.
    try
    {
        $expected = 0;

        // Record a consent choice with each odd browser name.
        foreach (g2ml_logfit_test_agents() as $name => $agent)
        {
            $saved = g2ml_logfit_test_request(['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => $agent], function (): bool
            {
                return g2ml_recordConsent('analytics', false, 'banner');
            });

            // One more row is expected, and the choice must have been saved.
            $expected++;
            assert_true($saved, $name);
        }

        // Every choice must have written one row.
        assert_same($expected, count(g2ml_logfit_test_rows($db, 'tblConsentRecords', $ip)));
    }
    finally
    {
        $_SESSION = $savedSession;
        g2ml_logfit_test_clear($db, 'tblConsentRecords', $ip);
        g2ml_logfit_test_clear($db, 'tblActivityLog', $ip);
    }
});

// A bad browser name must still create the signed-in session.
test('session (#331): a bad browser name still creates the signed-in session', function () use ($db): void
{
    $ip     = '198.51.100.36';
    $marker = 'logfit331_' . bin2hex(random_bytes(6));
    $email  = $marker . '@example.test';

    // Make sure the Free plan and the default organisation exist.
    mysqli_query($db, "INSERT IGNORE INTO `tblSubscriptionTiers` (`tierID`, `tierName`) VALUES ('free', 'Free')");
    mysqli_query($db, "INSERT IGNORE INTO `tblOrganisations` (`orgHandle`, `orgName`, `tierID`, `isActive`) VALUES ('[default]', 'Default Test Org', 'free', 1)");

    // Add a test user to sign in.
    $insert = $db->prepare("INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `emailVerified`) VALUES ('[default]', ?, ?, 'x', 1)");
    $insert->bind_param('ss', $marker, $email);
    $insert->execute();
    $userUID = (int) $insert->insert_id;
    $insert->close();

    // Keep the session so it can be put back.
    $savedSession = $_SESSION;

    // Create a session for the user with each odd browser name.
    try
    {
        foreach (g2ml_logfit_test_agents() as $name => $agent)
        {
            $token = g2ml_logfit_test_request(['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => $agent], function () use ($userUID): string|false
            {
                return createUserSession($userUID);
            });

            // Each session must be created and return its token.
            assert_true(is_string($token), $name);
        }

        // Three sessions must be stored for this address.
        assert_same(3, count(g2ml_logfit_test_rows($db, 'tblUserSessions', $ip)));
    }
    finally
    {
        $_SESSION = $savedSession;
        g2ml_logfit_test_clear($db, 'tblUserSessions', $ip);
        mysqli_query($db, 'DELETE FROM `tblUsers` WHERE `userUID` = ' . $userUID);
    }
});

// ============================================================================
// Error log
// ============================================================================

// Very long or badly encoded headers must each be cut, and none lost.
test('error log (#331): very long or badly encoded headers are each cut, and none is lost', function () use ($db): void
{
    $ip    = '198.51.100.37';
    $names = [
        'HTTP_HOST', 'HTTP_USER_AGENT', 'HTTP_REFERER', 'HTTP_ACCEPT',
        'HTTP_ACCEPT_LANGUAGE', 'CONTENT_TYPE', 'CONTENT_LENGTH',
    ];

    // Stray bytes, and control characters (six characters each in JSON)
    foreach (["\xFF", "\x01"] as $filler)
    {
        g2ml_logfit_test_clear($db, 'tblErrorLog', $ip);
        $server = ['REMOTE_ADDR' => $ip];

        // Give every header name a very long value.
        foreach ($names as $name)
        {
            $server[$name] = $name . str_repeat($filler, 12000);
        }

        // Log a warning under those headers.
        g2ml_logfit_test_request($server, function (): void
        {
            g2ml_logError('warning', 1, 'g2ml331 headers');
        });

        // Read the stored row; there must be exactly one.
        $rows = g2ml_logfit_test_rows($db, 'tblErrorLog', $ip);
        assert_same(1, count($rows), 'The row must be saved');

        // The stored headers must decode into an array.
        $headers = json_decode((string) $rows[0]['requestHeaders'], true);
        assert_true(is_array($headers));

        // Each header must be kept, start with its own name and be cut to 1,000 characters.
        foreach ($names as $name)
        {
            assert_true(isset($headers[$name]), $name . ' must be kept');
            assert_true(strpos($headers[$name], $name) === 0, $name . ' keeps its start');
            assert_true(strlen($headers[$name]) <= 1000, $name . ' is cut');
        }
    }

    // Remove the test rows.
    g2ml_logfit_test_clear($db, 'tblErrorLog', $ip);
});
