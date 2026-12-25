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
 * 🧪 Integration tests — the API when the database cannot be read (#434)
 * ============================================================================
 *
 * A failed read must be answered "503, try again", never as an empty list,
 * "not found" or zero clicks.
 *
 * A read is made to fail by renaming a table for the length of one check, and
 * putting it back afterwards. For the link table there is also a view without
 * the urlUID column: a write that does not use it still works, so the read
 * after it is the one that fails.
 *
 * The routes are called over HTTP, against the copy of the site that
 * debug_access_test.php makes, so the real front controller answers. This file
 * sorts after those it borrows helpers from.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.1.0 (#434)
 * ============================================================================
 */

declare(strict_types=1);

// Do nothing when the test runner has not given a database connection.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

/**
 * Run $callback while something is renamed, and always put it back.
 *
 * @param  mysqli   $db
 * @param  string   $hide     SQL that takes it away.
 * @param  string   $restore  SQL that puts it back.
 * @param  callable $callback The checks to run meanwhile.
 * @return void
 */
function g2mlUnreadable_while(mysqli $db, string $hide, string $restore, callable $callback): void
{
    // Stop when the rename itself did not work, or the checks would prove nothing.
    if (mysqli_query($db, $hide) === false)
    {
        throw new RuntimeException('Could not hide: ' . mysqli_error($db));
    }

    try
    {
        $callback();
    }
    finally
    {
        // A table left renamed would break every later test, so say so loudly.
        if (mysqli_query($db, $restore) === false)
        {
            throw new RuntimeException('Could not restore: ' . mysqli_error($db));
        }
    }
}

/**
 * Run $callback while a whole table cannot be found.
 */
function g2mlUnreadable_withoutTable(mysqli $db, string $table, callable $callback): void
{
    g2mlUnreadable_while($db, "RENAME TABLE `$table` TO `g2ml_hidden_434`", "RENAME TABLE `g2ml_hidden_434` TO `$table`", $callback);
}

/**
 * Run $callback while the link table answers writes but not a read of urlUID:
 * the table is swapped for a view of it that leaves that column out.
 */
function g2mlUnreadable_withoutLinkID(mysqli $db, callable $callback): void
{
    $listed  = mysqli_query($db, 'SHOW COLUMNS FROM `tblShortURLs`'); // Every column.
    $columns = array();

    while ($column = mysqli_fetch_assoc($listed))
    {
        if ($column['Field'] !== 'urlUID') // All but the one to hide.
        {
            $columns[] = '`' . $column['Field'] . '`';
        }
    }

    // Swap the real table out, put the view in its place, and undo both afterwards.
    g2mlUnreadable_while($db, 'RENAME TABLE `tblShortURLs` TO `g2ml_hidden_434`', 'RENAME TABLE `g2ml_hidden_434` TO `tblShortURLs`', function () use ($db, $columns, $callback): void
    {
        g2mlUnreadable_while($db, 'CREATE VIEW `tblShortURLs` AS SELECT ' . implode(', ', $columns) . ' FROM `g2ml_hidden_434`', 'DROP VIEW `tblShortURLs`', $callback);
    });
}

/**
 * Call one API route on the copy of the site.
 *
 * @return array{status: int, headers: string, body: array<string, mixed>}
 */
function g2mlUnreadable_call(string $key, string $method, string $route, string $query = '', ?array $body = null): array
{
    $site    = g2mlDebugTest_site(); // The running copy.
    $headers = "Host: localhost\r\nX-API-Key: " . $key . "\r\nContent-Type: application/json\r\n";
    $http    = array('method' => $method, 'header' => $headers, 'ignore_errors' => true, 'timeout' => 30);

    if ($body !== null) // A request with a body.
    {
        $http['content'] = json_encode($body);
    }

    $address = 'http://127.0.0.1:' . $site['ports']['main'] . '/api/v1/index.php?_apiroute=' . $route . $query;
    $stream  = fopen($address, 'r', false, stream_context_create(array('http' => $http)));
    $meta    = stream_get_meta_data($stream); // Status line and headers.
    $answer  = (string) stream_get_contents($stream); // The JSON.
    fclose($stream);

    return array(
        'status'  => (int) substr((string) $meta['wrapper_data'][0], 9, 3),
        'headers' => implode("\n", $meta['wrapper_data']),
        'body'    => (array) json_decode($answer, true),
    );
}

/**
 * Fail unless the answer is "503, try again".
 */
function g2mlUnreadable_assert503(array $response, string $label): void
{
    assert_same(503, $response['status'], $label);
    assert_contains('Retry-After: 60', $response['headers'], $label);
    assert_same('service_unavailable', $response['body']['error']['error_code'], $label);
}

/**
 * One owner (a global administrator, so no plan gets in the way), one key and
 * one link. Made when first asked for, because tests in other files run after
 * this file is read and may tidy rows away.
 *
 * @return array{user: int, key: string, code: string}
 */
function g2mlUnreadable_fixture(mysqli $db): array
{
    static $fixture = null; // Made once.

    // Hand back the one already made.
    if ($fixture !== null)
    {
        return $fixture;
    }

    // A new account for this file.
    $marker = 'u434_' . substr(hash('sha256', (string) microtime(true)), 0, 10);
    $user   = g2ml_apiurls_test_insert_user($db, '[default]', $marker);
    $made   = g2ml_apiGenerateKey($user, '[default]', '#434', array('account:read', 'org:read', 'urls:read', 'urls:write', 'urls:delete', 'analytics:read'), null);
    $code   = 'u434' . substr(hash('sha256', $marker), 0, 8);
    g2ml_apiurls_test_exec($db, "INSERT INTO `tblShortURLs` (`orgHandle`, `shortCode`, `destinationURL`, `createdByUserUID`) VALUES ('[default]', '" . $code . "', 'https://example.com/434', " . $user . ')');

    // Keep it for the later tests.
    $fixture = array('user' => $user, 'key' => (string) $made['plaintextKey'], 'code' => $code);

    return $fixture;
}

// Test: with the database readable, the answers are the ordinary ones
test('#434: with the database readable, every read route answers 200 and a missing link 404', function () use ($db): void
{
    $fixture            = g2mlUnreadable_fixture($db); // Owner, key and link.
    $g2mlUnreadableKey  = $fixture['key'];
    $g2mlUnreadableCode = $fixture['code'];

    // Every route that only reads.
    foreach (array('ping', 'account', 'org', 'urls', 'urls/' . $g2mlUnreadableCode, 'analytics', 'analytics/' . $g2mlUnreadableCode) as $route)
    {
        assert_same(200, g2mlUnreadable_call($g2mlUnreadableKey, 'GET', $route)['status'], $route);
    }

    // A link that really does not exist is still 404.
    assert_same(404, g2mlUnreadable_call($g2mlUnreadableKey, 'GET', 'urls/nothing434')['status']);
});

// Test: a key that cannot be checked is not called invalid
test('#434: a key that cannot be checked gets 503, not 401, on every route', function () use ($db): void
{
    $fixture            = g2mlUnreadable_fixture($db); // Owner, key and link.
    $g2mlUnreadableKey  = $fixture['key'];
    $g2mlUnreadableCode = $fixture['code'];

    // The key table stops the key check; the log table stops the counting.
    foreach (array('tblAPIKeys', 'tblAPIRequestLog') as $table)
    {
        g2mlUnreadable_withoutTable($db, $table, function () use ($g2mlUnreadableKey, $g2mlUnreadableCode, $table): void
        {
            $routes = array(
                array('GET', 'ping'), array('GET', 'account'), array('GET', 'org'), array('GET', 'urls'), array('POST', 'urls'),
                array('POST', 'urls/bulk'), array('GET', 'urls/' . $g2mlUnreadableCode), array('PUT', 'urls/' . $g2mlUnreadableCode),
                array('DELETE', 'urls/' . $g2mlUnreadableCode), array('GET', 'analytics'), array('GET', 'analytics/' . $g2mlUnreadableCode),
            );

            // Every route of the API.
            foreach ($routes as $route)
            {
                g2mlUnreadable_assert503(g2mlUnreadable_call($g2mlUnreadableKey, $route[0], $route[1]), $table . ' ' . $route[0] . ' ' . $route[1]);
            }
        });
    }

    foreach (array('tblAPIKeys', 'tblUsers', 'tblOrganisations') as $table) // Each of the three reads behind a key check.
    {
        g2mlUnreadable_withoutTable($db, $table, function () use ($g2mlUnreadableKey, $table): void
        {
            $reason = null; // Filled in by the check.
            assert_same(null, g2ml_apiVerifyKey($g2mlUnreadableKey, $reason), $table);
            assert_same('check_failed', $reason, $table);
        });
    }
});

// Test: a link that cannot be looked up is not "not found", and a list is not empty
test('#434: an unreadable link table gives 503 on the link and per-link routes', function () use ($db): void
{
    $fixture            = g2mlUnreadable_fixture($db); // Owner, key and link.
    $g2mlUnreadableKey  = $fixture['key'];
    $g2mlUnreadableCode = $fixture['code'];

    g2mlUnreadable_withoutLinkID($db, function () use ($g2mlUnreadableKey, $g2mlUnreadableCode): void
    {
        $routes = array(
            array('GET', 'urls', null),
            array('GET', 'urls/' . $g2mlUnreadableCode, null),
            array('PUT', 'urls/' . $g2mlUnreadableCode, array('title' => 'x')),
            array('DELETE', 'urls/nothing434', null), // Nothing to change, so the look-up after the write is what fails.
            array('GET', 'analytics/' . $g2mlUnreadableCode, null),
        );

        // Each route that looks a link up.
        foreach ($routes as $route)
        {
            g2mlUnreadable_assert503(g2mlUnreadable_call($g2mlUnreadableKey, $route[0], $route[1], '', $route[2]), $route[0] . ' ' . $route[1]);
        }
    });
});

// Test: a create that fails because of a read says "try again"
test('#434: a create that cannot read the link table gives 503, and a bulk row says to try again', function () use ($db): void
{
    // An ordinary account, so that the link limit counts (and so reads) the link table.
    $user = g2ml_apiurls_test_insert_user($db, '[default]', 'u434c_' . substr(hash('sha256', (string) microtime(true)), 0, 10));
    g2ml_apiurls_test_exec($db, "UPDATE `tblUsers` SET `role` = 'User' WHERE `userUID` = " . $user);
    $keyRow = array('userUID' => $user, 'orgHandle' => '[default]', 'apiKeyUID' => 0, 'permissions' => array('urls:write'));

    // The hourly limit on links (D-174) reads the table first. It is off here,
    // so that what is tested is still the create itself.
    $savedSettings = $GLOBALS['_g2ml_settings_cache']; // As loaded.
    $GLOBALS['_g2ml_settings_cache']['System']['api.link_creates_per_hour'] = 0; // Off.

    g2mlUnreadable_withoutTable($db, 'tblShortURLs', function () use ($keyRow): void
    {
        $threw = 0; // The status that was thrown.

        // Call the handler and note what it throws.
        try
        {
            g2ml_apiHandleUrlsCreate($keyRow, g2ml_apiurls_test_context(array('destination_url' => 'https://example.com/a', 'custom_code' => 'c434new')));
        }
        catch (G2mlApiHandlerException $unreadable)
        {
            $threw = $unreadable->getHttpStatusCode();
        }

        // The create was refused as "try again".
        assert_same(503, $threw, 'POST urls');

        // The same for a row of a bulk create.
        $bulk = g2ml_apiHandleUrlsBulkCreate($keyRow, g2ml_apiurls_test_context(array('items' => array(array('destination_url' => 'https://example.com/b', 'custom_code' => 'c434bulk')))));
        assert_same('service_unavailable', $bulk['results'][0]['error_code']);
    });
    $GLOBALS['_g2ml_settings_cache'] = $savedSettings; // On again.
});

// Test: unreadable clicks are never reported as none
test('#434: unreadable click figures give 503, never zero, while the dashboard still gets its zeros', function () use ($db): void
{
    $fixture            = g2mlUnreadable_fixture($db); // Owner, key and link.
    $g2mlUnreadableKey  = $fixture['key'];
    $g2mlUnreadableCode = $fixture['code'];

    // Hide the table the clicks are read from.
    g2mlUnreadable_withoutTable($db, 'tblActivityLog', function () use ($g2mlUnreadableKey, $g2mlUnreadableCode): void
    {
        foreach (array('analytics' => '', 'analytics/' . $g2mlUnreadableCode => '&dimension=browserName') as $route => $query)
        {
            g2mlUnreadable_assert503(g2mlUnreadable_call($g2mlUnreadableKey, 'GET', $route, $query), $route);
        }

        // The data layer the dashboard uses answers as it always has.
        assert_same(0, g2ml_analyticsTotals('[default]', null, '2026-01-01 00:00:00', '2026-01-02 00:00:00')['totalClicks']);
        assert_same(array(), g2ml_analyticsTopLinks('[default]', '2026-01-01 00:00:00', '2026-01-02 00:00:00'));

        // A link's click count, on a key whose plan shows a window of days.
        $threw = 0; // The status that was thrown.

        // Ask for the windowed counts directly.
        try
        {
            _g2ml_apiUrlsApplyStatisticsWindow(array(array('urlUID' => 1, 'clickCount' => 5)), array('orgHandle' => '[default]', 'userUID' => 0));
        }
        catch (G2mlApiHandlerException $unreadable)
        {
            $threw = $unreadable->getHttpStatusCode();
        }

        // The count was refused, not zeroed.
        assert_same(503, $threw, 'A windowed click count must not become zero');
    });
});

// Test: an unreadable short domain must not give a wrong or missing address
test('#434: an unreadable short domain gives 503 rather than a wrong short address', function () use ($db): void
{
    $fixture            = g2mlUnreadable_fixture($db); // Owner, key and link.
    $g2mlUnreadableKey  = $fixture['key'];
    $g2mlUnreadableCode = $fixture['code'];

    // Hide the table the short address comes from.
    g2mlUnreadable_withoutTable($db, 'tblOrgShortDomains', function () use ($g2mlUnreadableKey, $g2mlUnreadableCode): void
    {
        foreach (array('urls', 'urls/' . $g2mlUnreadableCode) as $route)
        {
            g2mlUnreadable_assert503(g2mlUnreadable_call($g2mlUnreadableKey, 'GET', $route), $route);
        }
    });
});

// Test: the handlers that read a person or an organisation
test('#434: the account and organisation handlers answer 503 when their own read fails', function () use ($db): void
{
    $fixture            = g2mlUnreadable_fixture($db); // Owner, key and link.
    $g2mlUnreadableKey  = $fixture['key'];
    $g2mlUnreadableCode = $fixture['code'];

    // The key row the handlers would be given.
    $keyRow = array('userUID' => $fixture['user'], 'orgHandle' => '[default]', 'keyName' => '#434', 'permissions' => array());
    require_once dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/api/v1/handlers/account.php';

    foreach (array('tblUsers' => 'g2ml_apiHandleAccount', 'tblOrganisations' => 'g2ml_apiHandleOrgRead') as $table => $handler)
    {
        g2mlUnreadable_withoutTable($db, $table, function () use ($handler, $keyRow): void
        {
            $threw = 0; // The status that was thrown.

            // Call the handler and note what it throws.
            try
            {
                $handler($keyRow, array());
            }
            catch (G2mlApiHandlerException $unreadable)
            {
                $threw = $unreadable->getHttpStatusCode();
            }

            // It asked the caller to try again.
            assert_same(503, $threw, $handler);
        });
    }
});
