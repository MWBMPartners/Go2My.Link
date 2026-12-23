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
 * 🧪 Integration tests — the cache headers real requests are sent (#213)
 * ============================================================================
 *
 * Asks for real pages and downloads over HTTP and reads the headers back,
 * because PHP's session_start() and the download functions send cache headers
 * of their own that can replace ours.
 *
 * Uses the copy of the site, the web servers and the signed-in visitors made by
 * debug_access_test.php (the g2mlDebugTest_* helpers). The runner loads every
 * test file before running any test, so they are available here.
 *
 * Not covered: the .htaccess files (the built-in server does not read them),
 * so static files and Apache's own redirects are not exercised.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.0.0 — Launch Hardening (#213)
 * ============================================================================
 */

declare(strict_types=1);

// Do nothing when there is no database connection.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

/**
 * Every value a response gave for one header.
 *
 * @return array<int, string>
 */
function g2mlCacheHttpTest_values(array $response, string $name): array
{
    $values = array();

    // Collect the value of every header line with this name.
    foreach (explode("\n", $response['headers']) as $line)
    {
        if (stripos($line, $name . ':') === 0)
        {
            $values[] = trim(substr($line, strlen($name) + 1));
        }
    }

    return $values;
}

/**
 * Fail unless the response says it must not be stored.
 */
function g2mlCacheHttpTest_assertPrivate(array $response, string $label): void
{
    assert_same(array('no-store, private'), g2mlCacheHttpTest_values($response, 'Cache-Control'), $label);
    assert_same(array('no-cache'), g2mlCacheHttpTest_values($response, 'Pragma'), $label);
}

/**
 * The user number behind a session made by g2mlDebugTest_signIn().
 */
function g2mlCacheHttpTest_userUID(mysqli $db, string $marker): int
{
    $statement = $db->prepare('SELECT `userUID` FROM `tblUsers` WHERE `username` = ?');
    $statement->bind_param('s', $marker);
    $statement->execute();
    $row = $statement->get_result()->fetch_assoc();
    $statement->close();

    return (int) $row['userUID'];
}

// Test: cache headers (#213): signed-in pages on the main site and the dashboard are not stored
test('cache headers (#213): signed-in pages on the main site and the dashboard are not stored', function () use ($db): void
{
    $sessionID = g2mlDebugTest_signIn($db, 'User', 'User');

    // Check each public page is marked private.
    foreach (array('about', 'pricing', 'login', 'no-such-page') as $route)
    {
        $response = g2mlDebugTest_get('main', 'go2my.link', '/index.php?route=' . $route, $sessionID);
        g2mlCacheHttpTest_assertPrivate($response, 'main ' . $route);
    }

    // Check each dashboard page is marked private.
    foreach (array('', 'links', 'api-keys', 'analytics', 'profile', 'profile/sessions', 'privacy/export', 'no-such-page') as $route)
    {
        $response = g2mlDebugTest_get('admin', 'admin.go2my.link', '/index.php?route=' . $route, $sessionID);
        g2mlCacheHttpTest_assertPrivate($response, 'dashboard ' . $route);
    }

    // Check the create endpoint is marked private.
    $response = g2mlDebugTest_get('main', 'go2my.link', '/api/create/index.php', $sessionID);
    g2mlCacheHttpTest_assertPrivate($response, 'api/create');

    // Check the version 1 API endpoint is marked private.
    $response = g2mlDebugTest_get('main', 'go2my.link', '/api/v1/index.php', $sessionID);
    g2mlCacheHttpTest_assertPrivate($response, 'api/v1');
});

// Test: cache headers (#213): the security page and an access refusal are not stored
test('cache headers (#213): the security page and an access refusal are not stored', function () use ($db): void
{
    $admin = g2mlDebugTest_signIn($db, 'GlobalAdmin', 'GlobalAdmin');
    $user  = g2mlDebugTest_signIn($db, 'User', 'User');

    // Check the breach response page is marked private for both people.
    foreach (array($admin, $user) as $sessionID)
    {
        $response = g2mlDebugTest_get('admin', 'admin.go2my.link', '/index.php?route=security/breach-response', $sessionID);
        g2mlCacheHttpTest_assertPrivate($response, 'breach response');
    }
});

// Test: cache headers (#213): dashboard answers to a signed-out visitor are not stored
test('cache headers (#213): dashboard answers to a signed-out visitor are not stored', function (): void
{
    $addresses = array(
        '/index.php',
        '/index.php?route=api-keys',
        '/analytics-export.php?type=totals',
        '/cron.php',
        '/offline.php',
        '/api/consent/index.php',
    );

    // Check each dashboard address is marked private.
    foreach ($addresses as $address)
    {
        $response = g2mlDebugTest_get('admin', 'admin.go2my.link', $address);
        g2mlCacheHttpTest_assertPrivate($response, $address);
    }
});

// Test: cache headers (#213): the analytics CSV download is not stored
test('cache headers (#213): the analytics CSV download is not stored', function () use ($db): void
{
    $sessionID = g2mlDebugTest_signIn($db, 'User', 'User');
    $response  = g2mlDebugTest_get('admin', 'admin.go2my.link', '/analytics-export.php?type=totals', $sessionID);

    // Check the CSV answer is a 200 text/csv response that is marked private.
    assert_contains('200', $response['status']);
    assert_contains('text/csv', $response['headers']);
    g2mlCacheHttpTest_assertPrivate($response, 'analytics CSV');

    // Ask for an export type that does not exist.
    $response = g2mlDebugTest_get('admin', 'admin.go2my.link', '/analytics-export.php?type=nonsense', $sessionID);

    // Check the refusal is a 400 and is marked private too.
    assert_contains('400', $response['status']);
    g2mlCacheHttpTest_assertPrivate($response, 'analytics CSV refusal');
});

// Test: cache headers (#213): the data export download is not stored
test('cache headers (#213): the data export download is not stored', function () use ($db): void
{
    $sessionID = g2mlDebugTest_signIn($db, 'User', 'User');
    $userUID   = g2mlCacheHttpTest_userUID($db, $sessionID);
    $site      = g2mlDebugTest_site();
    $folder    = $site['web'] . '/_uploads/exports';

    // Make the export folder when it is not there.
    if (!is_dir($folder))
    {
        mkdir($folder, 0700, true);
    }

    // Write a small export file with a known marker.
    $path = $folder . '/cache213.json';
    file_put_contents($path, '{"marker":"EXPORT-213"}');

    // Add a finished export request that points to the file.
    $statement = $db->prepare(
        'INSERT INTO `tblDataDeletionRequests` (`userUID`, `requestType`, `status`, `exportFilePath`, `exportExpiresAt`) '
        . "VALUES (?, 'export', 'completed', ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY))"
    );
    $statement->bind_param('is', $userUID, $path);

    // Stop with an error when the request could not be added.
    if ($statement->execute() === false)
    {
        throw new RuntimeException('Could not create an export request: ' . $statement->error);
    }

    // Take the request's number and close the statement.
    $requestUID = (int) $statement->insert_id;
    $statement->close();

    // Download the export, and always tidy up afterwards.
    try
    {
        $response = g2mlDebugTest_get('admin', 'admin.go2my.link', '/index.php?route=privacy/export&download=' . $requestUID, $sessionID);

        // Check the download is a 200 holding the marker and marked private.
        assert_contains('200', $response['status']);
        assert_contains('EXPORT-213', $response['body']);
        g2mlCacheHttpTest_assertPrivate($response, 'data export');
    }
    finally
    {
        $delete = $db->prepare('DELETE FROM `tblDataDeletionRequests` WHERE `requestUID` = ?');
        $delete->bind_param('i', $requestUID);
        $delete->execute();
        $delete->close();
        unlink($path);
    }
});

// Test: cache headers (#213): pages opened with a one-time token are not stored
test('cache headers (#213): pages opened with a one-time token are not stored', function (): void
{
    $addresses = array(
        '/index.php?route=reset-password&token=abc213',
        '/index.php?route=reset-password&forced=1',
        '/index.php?route=verify-email&token=abc213',
        '/index.php?route=invite&token=abc213',
        '/index.php?route=login&redirect=' . urlencode('/invite?token=abc213'),
    );

    // Check each public address is marked private.
    foreach ($addresses as $address)
    {
        $response = g2mlDebugTest_get('main', 'go2my.link', $address);
        g2mlCacheHttpTest_assertPrivate($response, $address);
    }
});

// Test: cache headers (#213): public pages are sent as before
test('cache headers (#213): public pages are sent as before', function (): void
{
    foreach (array('about', 'pricing', 'login') as $route)
    {
        $response = g2mlDebugTest_get('main', 'go2my.link', '/index.php?route=' . $route);

        // What PHP's session cache limiter sends by default.
        assert_same(array('no-store, no-cache, must-revalidate'), g2mlCacheHttpTest_values($response, 'Cache-Control'), $route);
    }
});

// Test: cache headers (#213): a server set to let pages be cached cannot make a private page storable
test('cache headers (#213): a server set to let pages be cached cannot make a private page storable', function () use ($db): void
{
    $sessionID = g2mlDebugTest_signIn($db, 'User', 'User');
    $site      = g2mlDebugTest_site();
    $database  = getenv('G2ML_TEST_DB_HOST');

    // Use a local address when no database host is given.
    if ($database === false || $database === '')
    {
        $database = '127.0.0.1';
    }

    // Switch the site's setting to public caching, and always put it back afterwards.
    try
    {
        g2mlDebugTest_credentials($site['web'], $database, "ini_set('session.cache_limiter', 'public');\n");

        // Check the setting does change the answer for a visitor with no session.
        $public = g2mlDebugTest_get('main', 'go2my.link', '/index.php?route=about');
        assert_contains('public', implode(',', g2mlCacheHttpTest_values($public, 'Cache-Control')), 'The setting did not take effect');

        // Check a signed-in visitor still gets a private answer.
        $response = g2mlDebugTest_get('main', 'go2my.link', '/index.php?route=about', $sessionID);
        g2mlCacheHttpTest_assertPrivate($response, 'signed in');

        // Check the token page is private.
        $response = g2mlDebugTest_get('main', 'go2my.link', '/index.php?route=reset-password&token=abc213');
        g2mlCacheHttpTest_assertPrivate($response, 'token page');

        // Check the dashboard is private.
        $response = g2mlDebugTest_get('admin', 'admin.go2my.link', '/index.php');
        g2mlCacheHttpTest_assertPrivate($response, 'dashboard');
    }
    finally
    {
        g2mlDebugTest_credentials($site['web'], $database);
    }
});
