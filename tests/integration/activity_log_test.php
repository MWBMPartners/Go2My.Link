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
 * 🧪 Integration test — logActivity() writes a row to tblActivityLog (B-042)
 * ============================================================================
 *
 * Regression coverage for bug B-042: the INSERT in logActivity() bound 21
 * variables against a 20-character type-definition string, so every call threw
 * mysqli_sql_exception ("number of elements in the type definition string must
 * match the number of bind variables"). The exception was swallowed, so audit
 * rows were silently never written AND the IP rate-limiter — which counts
 * 'create_link' rows in tblActivityLog — could never trip.
 *
 * The test:
 *   1. calls the REAL logActivity() from web/_functions/activity_logger.php
 *      against a freshly imported test database;
 *   2. asserts it returns true and that exactly one row was inserted for a
 *      unique short-code marker;
 *   3. asserts the stored column values match the context that was logged
 *      (proving the bind order, not merely that a row exists);
 *   4. logs the same 'create_link' action N times and asserts the COUNT(*)
 *      the rate-limiter uses now equals N (the abuse-prevention gap is closed);
 *   5. (#145) asserts the extended 23-column INSERT (scanSource,
 *      qrCodeExternalID added as two new trailing columns) still round-trips
 *      correctly: NULL when the caller omits them (every pre-#145 call, and
 *      the two cases above), and the supplied value when a caller — the
 *      Component B redirect hot path — passes them.
 *   6. (#43) asserts the further-extended 26-column INSERT (countryCode,
 *      regionCode, cityName added as three new trailing columns) still
 *      round-trips correctly: NULL when the caller omits them (every pre-#43
 *      call), and the supplied value when a caller — the Component B
 *      redirect hot path, gated on g2ml_geolocationAvailable() — passes them.
 *
 * Registration model: like session_rebind_test.php (and unlike
 * shorturl_lookup_test.php, which owns the g2ml_register_integration_tests()
 * hook), this file registers its cases at include time. run_integration.php
 * require_once's every test file in the script scope BEFORE g2ml_test_run_all()
 * runs, so the connected $db handle is in scope here. This avoids a fatal
 * redeclaration of g2ml_register_integration_tests().
 *
 * With no reachable test DB the runner skips before this file is ever included.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * ============================================================================
 */

declare(strict_types=1);

// ----------------------------------------------------------------------------
// $db is provided by run_integration.php's script scope (a connected mysqli).
// If it is somehow unavailable, register nothing rather than fataling.
// ----------------------------------------------------------------------------
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

/**
 * Count tblActivityLog rows for a given short-code marker via a prepared
 * statement.
 *
 * @param  mysqli $db
 * @param  string $shortCode
 * @return int
 */
function g2ml_activitylog_test_count(mysqli $db, string $shortCode): int
{
    $statement = mysqli_prepare($db, 'SELECT COUNT(*) AS cnt FROM `tblActivityLog` WHERE `shortCode` = ?');

    // Stop with a clear message if the count query could not be prepared.
    if ($statement === false)
    {
        throw new RuntimeException('Prepare (count) failed: ' . mysqli_error($db));
    }

    // Run the count for this marker.
    mysqli_stmt_bind_param($statement, 's', $shortCode);
    mysqli_stmt_execute($statement);

    // Read the single count row and release the query.
    $result = mysqli_stmt_get_result($statement);
    $row    = mysqli_fetch_assoc($result);
    mysqli_free_result($result);
    mysqli_stmt_close($statement);

    return (int) $row['cnt'];
}

/**
 * Fetch the single most recent tblActivityLog row for a short-code marker.
 *
 * @param  mysqli $db
 * @param  string $shortCode
 * @return array<string, string|null>
 */
function g2ml_activitylog_test_fetch(mysqli $db, string $shortCode): array
{
    $statement = mysqli_prepare(
        $db,
        'SELECT `logAction`, `logStatus`, `statusCode`, `orgHandle`, `shortCode`, '
        . '`destinationURL`, `requestDomain`, `requestMethod`, `ipAddress`, `logData`, '
        . '`scanSource`, `qrCodeExternalID`, '
        . '`countryCode`, `regionCode`, `cityName` '
        . 'FROM `tblActivityLog` WHERE `shortCode` = ? ORDER BY `logUID` DESC LIMIT 1'
    );

    // Stop with a clear message if the fetch query could not be prepared.
    if ($statement === false)
    {
        throw new RuntimeException('Prepare (fetch) failed: ' . mysqli_error($db));
    }

    // Run the fetch for this marker.
    mysqli_stmt_bind_param($statement, 's', $shortCode);
    mysqli_stmt_execute($statement);

    // Read the row and release the query.
    $result = mysqli_stmt_get_result($statement);
    $row    = mysqli_fetch_assoc($result);
    mysqli_free_result($result);
    mysqli_stmt_close($statement);

    // A missing row is a failure of the test, not an empty answer.
    if ($row === null)
    {
        throw new RuntimeException('Expected an activity-log row for shortCode ' . $shortCode . ' but found none');
    }

    return $row;
}

// ----------------------------------------------------------------------------
// Bind the application's getDB() to the SAME test database the runner uses, by
// defining the DB_* constants from the same environment variables. logActivity()
// runs its INSERT through getDB() (db_connect.php).
// ----------------------------------------------------------------------------
if (!defined('DB_HOST'))
{
    $g2mlActivityTestHost = getenv('G2ML_TEST_DB_HOST');

    // Use the test host, or a local one when none is set.
    if ($g2mlActivityTestHost === false || $g2mlActivityTestHost === '')
    {
        $g2mlActivityTestHost = '127.0.0.1';
    }

    // Use the test port, or the usual MySQL port when none is set.
    $g2mlActivityTestPortRaw = getenv('G2ML_TEST_DB_PORT');

    // Fall back to the usual MySQL port when none is given.
    if ($g2mlActivityTestPortRaw === false || $g2mlActivityTestPortRaw === '')
    {
        $g2mlActivityTestPortRaw = '3306';
    }

    // Use the test database name, or the default one.
    $g2mlActivityTestName = getenv('G2ML_TEST_DB_NAME');

    // Fall back to the default database name.
    if ($g2mlActivityTestName === false || $g2mlActivityTestName === '')
    {
        $g2mlActivityTestName = 'mwtools_Go2MyLink';
    }

    // Use the test user, or root.
    $g2mlActivityTestUser = getenv('G2ML_TEST_DB_USER');

    // Fall back to root.
    if ($g2mlActivityTestUser === false || $g2mlActivityTestUser === '')
    {
        $g2mlActivityTestUser = 'root';
    }

    // Use the test password, or an empty one.
    $g2mlActivityTestPass = getenv('G2ML_TEST_DB_PASS');

    // Fall back to an empty password.
    if ($g2mlActivityTestPass === false)
    {
        $g2mlActivityTestPass = '';
    }

    // Define the constants the application's database code reads.
    define('DB_HOST', $g2mlActivityTestHost);
    define('DB_PORT', (int) $g2mlActivityTestPortRaw);
    define('DB_NAME', $g2mlActivityTestName);
    define('DB_USER', $g2mlActivityTestUser);
    define('DB_PASS', $g2mlActivityTestPass);
    define('DB_CHARSET', 'utf8mb4');
}

// ----------------------------------------------------------------------------
// Load the application code under test and its DB layer.
// ----------------------------------------------------------------------------
$g2mlActivityFunctionsDir = dirname(__DIR__, 2) . '/web/_functions';

require_once $g2mlActivityFunctionsDir . '/db_connect.php';
require_once $g2mlActivityFunctionsDir . '/db_query.php';
require_once $g2mlActivityFunctionsDir . '/security.php';
require_once $g2mlActivityFunctionsDir . '/activity_logger.php';

// ----------------------------------------------------------------------------
// (a) A single logActivity() call inserts exactly one row whose stored values
//     match the logged context (proves the 21-variable bind order and types).
// ----------------------------------------------------------------------------
test('logActivity: a create_link event writes exactly one row with matching column values', function () use ($db): void
{
    // A deterministic request context. No DNT/GPC headers so tracking is on.
    unset($_SERVER['HTTP_DNT']);
    unset($_SERVER['HTTP_SEC_GPC']);
    $_SERVER['REMOTE_ADDR']     = '198.51.100.77';
    $_SERVER['HTTP_HOST']       = 'go2my.link';
    $_SERVER['REQUEST_URI']     = '/create';
    $_SERVER['REQUEST_METHOD']  = 'POST';
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36';

    // Unique marker so the suite is repeatable and isolated from other rows.
    $marker         = 'itlog_' . substr(hash('sha256', (string) microtime(true)), 0, 12);
    $destinationURL = 'https://example.com/' . $marker;

    // No rows may exist yet for this marker.
    $countBefore = g2ml_activitylog_test_count($db, $marker);
    assert_same(0, $countBefore, 'No pre-existing rows for the unique marker');

    // Log one create_link event with a context.
    $written = logActivity('create_link', 'success', 200, array(
        'orgHandle'      => '[default]',
        'shortCode'      => $marker,
        'destinationURL' => $destinationURL,
        'logData'        => array('source' => 'integration_test'),
    ));

    // The call must report that the row was written.
    assert_same(true, $written, 'logActivity returns true when the row is written (no swallowed bind error)');

    // Exactly one row must now exist.
    $countAfter = g2ml_activitylog_test_count($db, $marker);
    assert_same(1, $countAfter, 'Exactly one activity-log row was inserted');

    // Read that row back.
    $row = g2ml_activitylog_test_fetch($db, $marker);

    assert_same('create_link', $row['logAction'], 'logAction stored verbatim');
    assert_same('success', $row['logStatus'], 'logStatus stored verbatim');
    assert_same(200, (int) $row['statusCode'], 'statusCode stored as the integer 200');
    assert_same('[default]', $row['orgHandle'], 'orgHandle stored verbatim');
    assert_same($marker, $row['shortCode'], 'shortCode stored verbatim');
    assert_same($destinationURL, $row['destinationURL'], 'destinationURL stored verbatim');
    assert_same('go2my.link', $row['requestDomain'], 'requestDomain captured from HTTP_HOST');
    assert_same('POST', $row['requestMethod'], 'requestMethod captured from REQUEST_METHOD');
    assert_same('198.51.100.77', $row['ipAddress'], 'ipAddress captured');
    // Compared as data, not as text: MySQL rewrites stored JSON into its own
    // form and MariaDB keeps it as written (#330; see assert_json_same()).
    assert_json_same(array('source' => 'integration_test'), $row['logData'], 'logData holds exactly the logged data');
    assert_same(null, $row['scanSource'], '(#145) scanSource must be NULL when the caller never supplies it');
    assert_same(null, $row['qrCodeExternalID'], '(#145) qrCodeExternalID must be NULL when the caller never supplies it');
    assert_same(null, $row['countryCode'], '(#43) countryCode must be NULL when the caller never supplies it');
    assert_same(null, $row['regionCode'], '(#43) regionCode must be NULL when the caller never supplies it');
    assert_same(null, $row['cityName'], '(#43) cityName must be NULL when the caller never supplies it');

    // Cleanup so the suite is repeatable.
    $cleanup = mysqli_prepare($db, 'DELETE FROM `tblActivityLog` WHERE `shortCode` = ?');
    mysqli_stmt_bind_param($cleanup, 's', $marker);
    mysqli_stmt_execute($cleanup);
    mysqli_stmt_close($cleanup);
});

// ----------------------------------------------------------------------------
// (b) N create_link events produce N countable rows, so the rate-limiter's
//     COUNT(*) is accurate (B-042's abuse-prevention impact is resolved).
// ----------------------------------------------------------------------------
test('logActivity: N create_link events produce N rows the rate-limiter can count', function () use ($db): void
{
    unset($_SERVER['HTTP_DNT']);
    unset($_SERVER['HTTP_SEC_GPC']);
    $_SERVER['REMOTE_ADDR']     = '198.51.100.78';
    $_SERVER['HTTP_HOST']       = 'go2my.link';
    $_SERVER['REQUEST_METHOD']  = 'POST';
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';

    // A unique marker for this test, and how many events to log.
    $marker      = 'itrl_' . substr(hash('sha256', (string) microtime(true)), 0, 12);
    $eventCount  = 4;

    // Log the same event several times.
    for ($index = 0; $index < $eventCount; $index++)
    {
        $written = logActivity('create_link', 'success', 200, array(
            'orgHandle' => '[default]',
            'shortCode' => $marker,
        ));

        // Each call must report that the row was written.
        assert_same(true, $written, 'Each create_link event is logged');
    }

    // The count the rate-limiter uses must equal the number of events.
    $counted = g2ml_activitylog_test_count($db, $marker);
    assert_same($eventCount, $counted, 'The rate-limiter COUNT(*) sees one row per event — no undercount');

    // Cleanup.
    $cleanup = mysqli_prepare($db, 'DELETE FROM `tblActivityLog` WHERE `shortCode` = ?');
    mysqli_stmt_bind_param($cleanup, 's', $marker);
    mysqli_stmt_execute($cleanup);
    mysqli_stmt_close($cleanup);
});

// ----------------------------------------------------------------------------
// (c) #145 — scanSource/qrCodeExternalID (the two new trailing columns) round
//     -trip correctly when a caller (the Component B redirect hot path)
//     supplies them, proving the extended 23-variable bind order/types.
// ----------------------------------------------------------------------------
test('logActivity: (#145) scanSource and qrCodeExternalID persist when supplied', function () use ($db): void
{
    unset($_SERVER['HTTP_DNT']);
    unset($_SERVER['HTTP_SEC_GPC']);
    $_SERVER['REMOTE_ADDR']     = '198.51.100.79';
    $_SERVER['HTTP_HOST']       = 'g2my.link';
    $_SERVER['REQUEST_URI']     = '/qrscan?src=qr';
    $_SERVER['REQUEST_METHOD']  = 'GET';
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';

    // A unique marker for this test.
    $marker = 'itqr_' . substr(hash('sha256', (string) microtime(true)), 0, 12);

    // Log a redirect that carries scan details.
    $written = logActivity('redirect', 'success', 302, array(
        'orgHandle'        => '[default]',
        'shortCode'        => $marker,
        'destinationURL'   => 'https://example.com/' . $marker,
        'scanSource'       => 'qr',
        'qrCodeExternalID' => 4242,
    ));

    // The call must report that the row was written.
    assert_same(true, $written, 'logActivity returns true for the extended 23-column INSERT');

    // Read the row back.
    $row = g2ml_activitylog_test_fetch($db, $marker);

    // Both scan details must have been stored.
    assert_same('qr', $row['scanSource'], 'scanSource must persist verbatim as the 22nd bound column');
    assert_same(4242, (int) $row['qrCodeExternalID'], 'qrCodeExternalID must persist verbatim as the 23rd bound column');

    // Cleanup.
    $cleanup = mysqli_prepare($db, 'DELETE FROM `tblActivityLog` WHERE `shortCode` = ?');
    mysqli_stmt_bind_param($cleanup, 's', $marker);
    mysqli_stmt_execute($cleanup);
    mysqli_stmt_close($cleanup);
});

// ----------------------------------------------------------------------------
// (d) #145 — a normal redirect (no scanSource/qrCodeExternalID in context)
//     logs neither, i.e. both remain NULL exactly as before this change.
// ----------------------------------------------------------------------------
test('logActivity: (#145) a normal redirect (no scan context) logs scanSource/qrCodeExternalID as NULL', function () use ($db): void
{
    unset($_SERVER['HTTP_DNT']);
    unset($_SERVER['HTTP_SEC_GPC']);
    $_SERVER['REMOTE_ADDR']     = '198.51.100.80';
    $_SERVER['HTTP_HOST']       = 'g2my.link';
    $_SERVER['REQUEST_URI']     = '/normal';
    $_SERVER['REQUEST_METHOD']  = 'GET';
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';

    // A unique marker for this test.
    $marker = 'itnoqr_' . substr(hash('sha256', (string) microtime(true)), 0, 12);

    // Log a redirect that carries no scan details.
    $written = logActivity('redirect', 'success', 302, array(
        'orgHandle'      => '[default]',
        'shortCode'      => $marker,
        'destinationURL' => 'https://example.com/' . $marker,
    ));

    // The call must report that the row was written.
    assert_same(true, $written, 'logActivity returns true for an ordinary (non-QR) redirect');

    // Read the row back.
    $row = g2ml_activitylog_test_fetch($db, $marker);

    // Both scan details must be empty.
    assert_same(null, $row['scanSource'], 'A normal redirect must log scanSource as NULL — unchanged behaviour');
    assert_same(null, $row['qrCodeExternalID'], 'A normal redirect must log qrCodeExternalID as NULL — unchanged behaviour');

    // Cleanup.
    $cleanup = mysqli_prepare($db, 'DELETE FROM `tblActivityLog` WHERE `shortCode` = ?');
    mysqli_stmt_bind_param($cleanup, 's', $marker);
    mysqli_stmt_execute($cleanup);
    mysqli_stmt_close($cleanup);
});

// ----------------------------------------------------------------------------
// (e) #43 — countryCode/regionCode/cityName (the three newest trailing
//     columns) round-trip correctly when a caller (the Component B redirect
//     hot path, after g2ml_geolocationAvailable() + g2ml_geolocateIP()) supplies
//     them, proving the extended 26-variable bind order/types.
// ----------------------------------------------------------------------------
test('logActivity: (#43) countryCode/regionCode/cityName persist when supplied', function () use ($db): void
{
    unset($_SERVER['HTTP_DNT']);
    unset($_SERVER['HTTP_SEC_GPC']);
    $_SERVER['REMOTE_ADDR']     = '198.51.100.81';
    $_SERVER['HTTP_HOST']       = 'g2my.link';
    $_SERVER['REQUEST_URI']     = '/geoscan';
    $_SERVER['REQUEST_METHOD']  = 'GET';
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';

    // A unique marker for this test.
    $marker = 'itgeo_' . substr(hash('sha256', (string) microtime(true)), 0, 12);

    // Log a redirect that carries place details.
    $written = logActivity('redirect', 'success', 302, array(
        'orgHandle'      => '[default]',
        'shortCode'      => $marker,
        'destinationURL' => 'https://example.com/' . $marker,
        'countryCode'    => 'US',
        'regionCode'     => 'CA',
        'cityName'       => 'Mountain View',
    ));

    // The call must report that the row was written.
    assert_same(true, $written, 'logActivity returns true for the extended 26-column INSERT');

    // Read the row back.
    $row = g2ml_activitylog_test_fetch($db, $marker);

    // All three place details must have been stored.
    assert_same('US', $row['countryCode'], 'countryCode must persist verbatim as the 24th bound column');
    assert_same('CA', $row['regionCode'], 'regionCode must persist verbatim as the 25th bound column');
    assert_same('Mountain View', $row['cityName'], 'cityName must persist verbatim as the 26th bound column');

    // Cleanup.
    $cleanup = mysqli_prepare($db, 'DELETE FROM `tblActivityLog` WHERE `shortCode` = ?');
    mysqli_stmt_bind_param($cleanup, 's', $marker);
    mysqli_stmt_execute($cleanup);
    mysqli_stmt_close($cleanup);
});

// ----------------------------------------------------------------------------
// (f) #43 — a normal redirect (no countryCode/regionCode/cityName in context —
//     i.e. geolocation disabled or unavailable) logs all three as NULL, i.e.
//     byte-for-byte the same as before this feature existed.
// ----------------------------------------------------------------------------
test('logActivity: (#43) a normal redirect (no geo context) logs countryCode/regionCode/cityName as NULL', function () use ($db): void
{
    unset($_SERVER['HTTP_DNT']);
    unset($_SERVER['HTTP_SEC_GPC']);
    $_SERVER['REMOTE_ADDR']     = '198.51.100.82';
    $_SERVER['HTTP_HOST']       = 'g2my.link';
    $_SERVER['REQUEST_URI']     = '/nogeo';
    $_SERVER['REQUEST_METHOD']  = 'GET';
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';

    // A unique marker for this test.
    $marker = 'itnogeo_' . substr(hash('sha256', (string) microtime(true)), 0, 12);

    // Log a redirect that carries no place details.
    $written = logActivity('redirect', 'success', 302, array(
        'orgHandle'      => '[default]',
        'shortCode'      => $marker,
        'destinationURL' => 'https://example.com/' . $marker,
    ));

    // The call must report that the row was written.
    assert_same(true, $written, 'logActivity returns true for an ordinary (geolocation-off) redirect');

    // Read the row back.
    $row = g2ml_activitylog_test_fetch($db, $marker);

    // All three place details must be empty.
    assert_same(null, $row['countryCode'], 'A normal redirect must log countryCode as NULL — unchanged behaviour');
    assert_same(null, $row['regionCode'], 'A normal redirect must log regionCode as NULL — unchanged behaviour');
    assert_same(null, $row['cityName'], 'A normal redirect must log cityName as NULL — unchanged behaviour');

    // Cleanup.
    $cleanup = mysqli_prepare($db, 'DELETE FROM `tblActivityLog` WHERE `shortCode` = ?');
    mysqli_stmt_bind_param($cleanup, 's', $marker);
    mysqli_stmt_execute($cleanup);
    mysqli_stmt_close($cleanup);
});

// ----------------------------------------------------------------------------
// (g) #330 — text that is not valid UTF-8 in logData must not lose the row.
//     logData is a JSON column; plain json_encode() gives false for bad bytes,
//     false was sent as an empty string, and both MySQL and MariaDB refuse
//     that for a JSON column, so the row was never written.
// ----------------------------------------------------------------------------
test('logActivity: (#330) logData holding bytes that are not valid UTF-8 still writes the row', function () use ($db): void
{
    unset($_SERVER['HTTP_DNT']);
    unset($_SERVER['HTTP_SEC_GPC']);
    $_SERVER['REMOTE_ADDR']     = '198.51.100.83';
    $_SERVER['HTTP_HOST']       = 'go2my.link';
    $_SERVER['REQUEST_URI']     = '/login';
    $_SERVER['REQUEST_METHOD']  = 'POST';
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';

    // A unique marker for this test.
    $marker = 'itutf_' . substr(hash('sha256', (string) microtime(true)), 0, 12);

    // Log an event whose data holds bytes that are not valid UTF-8.
    $written = logActivity('login_failed', 'failure', 401, array(
        'orgHandle' => '[default]',
        'shortCode' => $marker,
        'logData'   => array('email' => "bad\xFF@example.com", 'note' => "bad\xFF"),
    ));

    // The row must have been written, and exactly once.
    assert_same(true, $written, 'logActivity returns true: the row is written');
    assert_same(1, g2ml_activitylog_test_count($db, $marker), 'Exactly one row was written');

    // Read the row back.
    $row = g2ml_activitylog_test_fetch($db, $marker);

    // The bad byte becomes U+FFFD, the Unicode replacement character.
    // That is not a valid address, so none of it is kept (#348); the row is still written.
    assert_json_same(array('email' => '[not an email address]', 'note' => "bad\u{FFFD}"), $row['logData'], 'logData holds the marker and the repaired text');

    // Delete the test row so the suite can be run again.
    $cleanup = mysqli_prepare($db, 'DELETE FROM `tblActivityLog` WHERE `shortCode` = ?');
    mysqli_stmt_bind_param($cleanup, 's', $marker);
    mysqli_stmt_execute($cleanup);
    mysqli_stmt_close($cleanup);
});

// ----------------------------------------------------------------------------
// (g) #343 — a visitor who asks not to be tracked still leaves security
//     records, holding no more than they need; ordinary activity leaves none.
// ----------------------------------------------------------------------------
test('logActivity: (#343) security records survive Do Not Track and Global Privacy Control, cut down', function () use ($db): void
{
    $_SERVER['REMOTE_ADDR']     = '198.51.100.83'; // A documentation address.
    $_SERVER['HTTP_HOST']       = 'go2my.link'; // The main site.
    $_SERVER['REQUEST_URI']     = '/login?utm_source=news'; // With a campaign tag.
    $_SERVER['REQUEST_METHOD']  = 'POST'; // A form.
    $_SERVER['HTTP_REFERER']    = 'https://example.com/from'; // Must not be kept.
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0) Chrome/120.0'; // Must not be kept.

    $kept = [ // The security events named in the issue, as the code records them.
        ['login', 'wrong_password'],
        ['login', 'account_locked'],
        ['login', 'locked_out'],
        ['login', 'suspended'],
        ['login', 'force_password_reset'],
        ['password_reset_request', 'success'],
    ];

    foreach (['HTTP_DNT', 'HTTP_SEC_GPC'] as $header) // Each signal on its own.
    {
        unset($_SERVER['HTTP_DNT'], $_SERVER['HTTP_SEC_GPC']); // Start clean.
        $_SERVER[$header] = '1'; // Ask not to be tracked.

        foreach (array_merge($kept, [['login', 'success'], ['logout', 'success']]) as $index => $event) // Kept and dropped.
        {
            $marker = 'itdnt_' . substr(hash('sha256', $header . $index . microtime(true)), 0, 12); // Finds this row.

            logActivity($event[0], $event[1], 401, [ // As the real calls do, with extras added.
                'shortCode'      => $marker,
                'destinationURL' => 'https://example.com/secret',
                'countryCode'    => 'GB',
                'logData'        => ['email' => 'person@example.com', 'attempts' => 2],
            ]);

            $expected = 0; // Ordinary activity.

            if ($index < count($kept)) // One of the security events.
            {
                $expected = 1; // Must be written.
            }

            // The row must exist only for the security events.
            assert_same($expected, g2ml_activitylog_test_count($db, $marker), $header . ' ' . $event[0] . ' / ' . $event[1]);

            if ($expected === 0) // Nothing to inspect.
            {
                continue; // Next event.
            }

            $result = mysqli_query($db, "SELECT * FROM `tblActivityLog` WHERE `shortCode` = '" . $marker . "'"); // Marker is hex.
            $row    = mysqli_fetch_assoc($result); // The whole row.
            mysqli_free_result($result); // Done reading.

            foreach (['requestReferer', 'requestUserAgent', 'browserName', 'browserVersion', 'osName', 'osVersion', 'deviceType', 'isBot', 'destinationURL', 'countryCode'] as $column) // Not needed.
            {
                assert_same(null, $row[$column], $column . ' must be empty');
            }

            // Only the path, without its query, and the address are kept, and the e-mail is removed from the data.
            assert_same('/login', $row['requestPath'], 'No query part');
            assert_same('198.51.100.83', $row['ipAddress'], 'The address is kept');
            assert_json_same(['attempts' => 2], $row['logData'], 'No e-mail address');

            mysqli_query($db, "DELETE FROM `tblActivityLog` WHERE `shortCode` = '" . $marker . "'"); // Tidy up.
        }
    }

    unset($_SERVER['HTTP_DNT'], $_SERVER['HTTP_SEC_GPC'], $_SERVER['HTTP_REFERER']); // Leave no trace for later tests.
    unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_HOST'], $_SERVER['REQUEST_URI'], $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_USER_AGENT']); // Nor the rest of the made-up request.
});
