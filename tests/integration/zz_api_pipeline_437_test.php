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
 * 🧪 Integration tests — how the API handles each call (#437, #439)
 * ============================================================================
 *
 * One request id in the header, the reply and the request log; the
 * "WWW-Authenticate" header on a 401; the 1 MB limit on a request body; and
 * the limit on how many links one key may make in an hour (D-174).
 *
 * The routes are called over HTTP, on the copy of the site that
 * debug_access_test.php makes. It borrows helpers from api_v1_urls_test.php,
 * debug_access_test.php and zz_api_unreadable_review_434_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #437
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

// Do nothing when the test runner has not given a database connection.
if (!isset($db) || !($db instanceof mysqli)) // Nothing to test against.
{
    return; // Stop reading this file.
}

/**
 * Send one API request to the copy of the site.
 *
 * @param  string      $key      The API key, or '' for none.
 * @param  string      $method   GET, POST, PUT or DELETE.
 * @param  string      $route    The path after /api/v1/.
 * @param  string|null $body     The raw request body.
 * @param  string      $headers  Extra header lines, each ending in "\r\n".
 * @return array{status: int, headers: string, body: array<string, mixed>}
 */
function g2mlPipe_call(string $key, string $method, string $route, ?string $body = null, string $headers = ''): array // A helper for this test.
{
    $site = g2mlDebugTest_site(); // The running copy.
    $all  = "Host: localhost\r\nContent-Type: application/json\r\n" . $headers; // The local name, so plain HTTP is allowed.

    if ($key !== '') // A key to send.
    {
        $all .= 'X-API-Key: ' . $key . "\r\n"; // As a header.
    }

    $http = ['method' => $method, 'header' => $all, 'ignore_errors' => true, 'timeout' => 60]; // Keep error replies.

    if ($body !== null) // A request with a body.
    {
        $http['content'] = $body; // As given.
    }

    $address = 'http://127.0.0.1:' . $site['ports']['main'] . '/api/v1/index.php?_apiroute=' . $route; // What the rewrite rule would ask for.
    $stream  = fopen($address, 'r', false, stream_context_create(['http' => $http])); // Send it.
    $meta    = stream_get_meta_data($stream); // Status line and headers.
    $text    = (string) stream_get_contents($stream); // The body.
    fclose($stream); // Finished.

    return ['status' => (int) substr((string) $meta['wrapper_data'][0], 9, 3), 'headers' => implode("\n", $meta['wrapper_data']), 'body' => (array) json_decode($text, true)]; // Status, headers, body.
}

/**
 * The value of one reply header, or '' when it was not sent.
 */
function g2mlPipe_header(string $headers, string $name): string // A helper for this test.
{
    if (preg_match('/^' . preg_quote($name, '/') . ': (.*)$/mi', $headers, $found) !== 1) // Not there.
    {
        return ''; // None.
    }

    return trim($found[1]); // Its value.
}

/**
 * A new global administrator of the shared organisation (no plan limits) and a
 * key with no per-minute limit worth speaking of.
 *
 * @param  mysqli $db
 * @return array{key: string, uid: int, user: int, keyRow: array<string, mixed>}
 */
function g2mlPipe_key(mysqli $db): array // A helper for this test.
{
    static $number = 0; // Keeps names apart within one run.
    $number++; // What this step gave.

    $mark   = 'u437_' . $number . '_' . substr(hash('sha256', (string) microtime(true)), 0, 8); // A new owner each time.
    $user   = g2ml_apiurls_test_insert_user($db, '[default]', $mark); // A global administrator.
    $scopes = ['urls:read', 'urls:write', 'urls:delete']; // What the calls need.
    $made   = g2ml_apiGenerateKey($user, '[default]', '#437', $scopes, null); // The key.
    $uid    = (int) $made['apiKeyUID']; // Its number.

    g2ml_apiurls_test_exec($db, 'UPDATE `tblAPIKeys` SET `perMinuteLimitOverride` = 100000 WHERE `apiKeyUID` = ' . $uid); // Many calls are made.
    g2ml_apiurls_test_exec($db, "DELETE FROM `tblAPIRequestLog` WHERE `responseCode` = 401 AND `ipAddress` = '127.0.0.1'"); // No refused sign-ins held over.

    $keyRow = ['userUID' => $user, 'orgHandle' => '[default]', 'apiKeyUID' => $uid, 'permissions' => $scopes]; // For direct calls.

    return ['key' => (string) $made['plaintextKey'], 'uid' => $uid, 'user' => $user, 'keyRow' => $keyRow]; // For the tests.
}

/**
 * Put links into the database as if this key had made them.
 *
 * @param  mysqli $db
 * @param  int    $keyUID
 * @param  int    $howMany
 * @param  int    $secondsAgo  When they were made.
 */
function g2mlPipe_links(mysqli $db, int $keyUID, int $howMany, int $secondsAgo): void // A helper for this test.
{
    static $next = 0; // Keeps codes apart.
    $rows        = []; // The rows to insert.

    for ($i = 0; $i < $howMany; $i++) // One each.
    {
        $next++; // A new code.
        $rows[] = "('[default]', 'p437-" . $next . "', 'https://example.com/p', " . $keyUID . ', DATE_SUB(NOW(), INTERVAL ' . $secondsAgo . ' SECOND))'; // The row.
    }

    g2ml_apiurls_test_exec($db, 'INSERT INTO `tblShortURLs` (`orgHandle`, `shortCode`, `destinationURL`, `createdViaAPIKeyUID`, `createdAt`) VALUES ' . implode(', ', $rows)); // All at once.
}

/**
 * How many links a key has made.
 */
function g2mlPipe_count(mysqli $db, int $keyUID): int // A helper for this test.
{
    return (int) g2mlReview_value($db, 'SELECT COUNT(*) FROM `tblShortURLs` WHERE `createdViaAPIKeyUID` = ' . $keyUID); // Counted.
}

/**
 * The log row for a request id, or null.
 */
function g2mlPipe_logged(mysqli $db, string $requestID): ?array // A helper for this test.
{
    $found = mysqli_query($db, "SELECT `responseCode`, `requestBody` FROM `tblAPIRequestLog` WHERE `requestId` = '" . mysqli_real_escape_string($db, $requestID) . "'"); // Look it up.

    if ($found === false) // No column yet.
    {
        return null; // Nothing found.
    }

    return mysqli_fetch_assoc($found); // The row, or null.
}

/**
 * Fail unless one id is in the header, the body and the log row.
 */
function g2mlPipe_assertOneID(mysqli $db, array $reply, int $status, string $label): void // A helper for this test.
{
    assert_same($status, $reply['status'], $label); // The status expected.

    $id = g2mlPipe_header($reply['headers'], 'X-Request-Id'); // The header.

    assert_same(1, preg_match('/^[0-9a-f]{16}$/', $id), $label . ': X-Request-Id "' . $id . '"'); // Sixteen hexadecimal characters.
    assert_true(isset($reply['body']['meta']['requestId']), $label . ': no meta.requestId'); // In the body.
    assert_same($id, $reply['body']['meta']['requestId'], $label . ': body'); // The same one.
    assert_true(isset($reply['body']['meta']['timestamp']), $label . ': no meta.timestamp'); // And the time.

    $row = g2mlPipe_logged($db, $id); // The log row.

    assert_true(is_array($row), $label . ': no log row with this id'); // Written.
    assert_same($status, (int) $row['responseCode'], $label . ': the logged status'); // For this call.
}

test('#437: one request id is in the header, the reply and the log, for successes and refusals', function () use ($db): void // One case.
{
    $f = g2mlPipe_key($db); // Owner and key.

    g2mlPipe_assertOneID($db, g2mlPipe_call($f['key'], 'GET', 'ping'), 200, '200'); // Same id in all three places.
    g2mlPipe_assertOneID($db, g2mlPipe_call('', 'GET', 'ping'), 401, '401'); // Same id in all three places.
    g2mlPipe_assertOneID($db, g2mlPipe_call($f['key'], 'GET', 'urls/nothing437'), 404, '404 from a handler'); // Same id in all three places.
    g2mlPipe_assertOneID($db, g2mlPipe_call($f['key'], 'GET', 'nowhere'), 404, '404 from the router'); // Same id in all three places.
    g2mlPipe_assertOneID($db, g2mlPipe_call($f['key'], 'POST', 'urls', '{}'), 422, '422'); // Same id in all three places.

    g2ml_apiurls_test_exec($db, 'UPDATE `tblAPIKeys` SET `perMinuteLimitOverride` = 1 WHERE `apiKeyUID` = ' . $f['uid']); // Over the limit now.
    g2mlPipe_assertOneID($db, g2mlPipe_call($f['key'], 'GET', 'ping'), 429, '429'); // Same id in all three places.

    g2ml_apiurls_test_exec($db, "UPDATE `tblSettings` SET `settingValue` = '0' WHERE `settingID` = 'api.public_enabled' AND `settingScope` = 'System'"); // API off.

    try // Put it back whatever happens.
    {
        g2mlPipe_assertOneID($db, g2mlPipe_call($f['key'], 'GET', 'ping'), 503, '503'); // Same id in all three places.
    }
    finally // Always.
    {
        g2ml_apiurls_test_exec($db, "UPDATE `tblSettings` SET `settingValue` = '1' WHERE `settingID` = 'api.public_enabled' AND `settingScope` = 'System'"); // On again.
    }

    // An id the caller sends is never used.
    $reply = g2mlPipe_call($f['key'], 'GET', 'nowhere', null, "X-Request-Id: aaaaaaaaaaaaaaaa\r\n"); // Sent by the caller.
    assert_false(g2mlPipe_header($reply['headers'], 'X-Request-Id') === 'aaaaaaaaaaaaaaaa', 'the caller chose the id'); // As expected.
});

test('#437: the request is still logged when the log has no requestId column (migration 065 not run)', function () use ($db): void // One case.
{
    $f     = g2mlPipe_key($db); // Owner and key.
    $count = 'SELECT COUNT(*) FROM `tblAPIRequestLog` WHERE `apiKeyUID` = ' . $f['uid']; // This key's rows.

    g2mlReview_withoutColumn($db, 'tblAPIRequestLog', 'requestId', function () use ($db, $f, $count): void // With part of the database hidden.
    {
        assert_same(200, g2mlPipe_call($f['key'], 'GET', 'ping')['status']); // The call works.
        assert_same('1', g2mlReview_value($db, $count), 'the row was lost'); // And is counted.
    });
});

test('#439: a 401 says how to sign in, and says when the key sent was not accepted', function () use ($db): void // One case.
{
    $f = g2mlPipe_key($db); // Also clears refused sign-ins.

    $missing = g2mlPipe_call('', 'GET', 'ping'); // No key.
    assert_same(401, $missing['status']); // As expected.
    assert_same('Bearer realm="Go2My.Link API"', g2mlPipe_header($missing['headers'], 'WWW-Authenticate')); // As expected.

    $wrong = g2mlPipe_call('g2ml_AAAAAAAA_' . str_repeat('A', 43), 'GET', 'ping'); // A wrong key.
    assert_same(401, $wrong['status']); // As expected.
    assert_same('Bearer realm="Go2My.Link API", error="invalid_token"', g2mlPipe_header($wrong['headers'], 'WWW-Authenticate')); // As expected.

    assert_same('', g2mlPipe_header(g2mlPipe_call($f['key'], 'GET', 'ping')['headers'], 'WWW-Authenticate')); // Not on a success.
});

test('#439: a body over 1 MB is refused with 413, by its declared size and by its real size', function () use ($db): void // One case.
{
    $f     = g2mlPipe_key($db); // Owner and key.
    $limit = 1048576; // One megabyte.

    foreach (['POST' => 'urls', 'PUT' => 'urls/nothing437'] as $method => $route) // Both kinds that carry a body.
    {
        $big = g2mlPipe_call($f['key'], $method, $route, '{"x":"' . str_repeat('a', $limit) . '"}'); // Too big.
        assert_same(413, $big['status'], $method); // As expected.
        assert_same('body_too_large', $big['body']['error']['error_code'], $method); // As expected.
        $row = g2mlPipe_logged($db, (string) $big['body']['meta']['requestId']); // Its log row.
        assert_true(is_array($row) && $row['requestBody'] === null, $method . ': the body was logged'); // As expected.
    }

    // Exactly the limit is read as usual (and refused only for what is in it).
    $exact = g2mlPipe_call($f['key'], 'POST', 'urls', '{"x":"' . str_repeat('a', $limit - 8) . '"}'); // Call over HTTP.
    assert_same(422, $exact['status'], 'exactly 1 MB'); // As expected.

    // No declared size at all: the body is sent in pieces ("chunked"), so only reading it can tell.
    $site   = g2mlDebugTest_site(); // The running copy.
    $socket = fsockopen('127.0.0.1', $site['ports']['main'], $errorNumber, $errorText, 10); // A raw connection.
    $body   = '{"x":"' . str_repeat('a', $limit) . '"}'; // Too big.
    fwrite($socket, "POST /api/v1/index.php?_apiroute=urls HTTP/1.1\r\nHost: localhost\r\nX-API-Key: " . $f['key'] . "\r\nContent-Type: application/json\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n"); // Send it.

    foreach (str_split($body, 65536) as $piece) // Each piece.
    {
        fwrite($socket, dechex(strlen($piece)) . "\r\n" . $piece . "\r\n"); // Its size, then itself.
    }

    fwrite($socket, "0\r\n\r\n"); // The end.
    $answer = (string) stream_get_contents($socket); // The reply.
    fclose($socket); // Finished.

    assert_contains(' 413 ', (string) strtok($answer, "\r\n"), 'a body with no declared size'); // As expected.

    // A declared size over the limit is refused before anything is read.
    $stated = g2mlPipe_declared($f['key'], $limit + 1); // What this step gave.
    assert_contains(' 413 ', (string) strtok($stated, "\r\n"), 'a declared size'); // As expected.
});

/**
 * Send a POST that states a size and then sends only that many bytes of blanks.
 */
function g2mlPipe_declared(string $key, int $size): string // A helper for this test.
{
    $site   = g2mlDebugTest_site(); // The running copy.
    $socket = fsockopen('127.0.0.1', $site['ports']['main'], $errorNumber, $errorText, 10); // A raw connection.
    fwrite($socket, "POST /api/v1/index.php?_apiroute=urls HTTP/1.1\r\nHost: localhost\r\nX-API-Key: " . $key . "\r\nContent-Type: application/json\r\nContent-Length: " . $size . "\r\nConnection: close\r\n\r\n" . str_repeat(' ', $size)); // Send it.
    $answer = (string) stream_get_contents($socket); // The reply.
    fclose($socket); // Finished.

    return $answer; // As sent.
}

test('D-174: a key may make 1,000 links an hour, and a call over that makes nothing', function () use ($db): void // One case.
{
    $f = g2mlPipe_key($db); // Owner and key.
    g2mlPipe_links($db, $f['uid'], 999, 600); // Made ten minutes ago.

    $bulk = (string) json_encode(['items' => [['destination_url' => 'https://example.com/a'], ['destination_url' => 'https://example.com/b']]]); // Two links.
    $over = g2mlPipe_call($f['key'], 'POST', 'urls/bulk', $bulk); // Call over HTTP.
    assert_same(429, $over['status'], 'two more than the limit allows'); // As expected.
    assert_same('create_limit_hourly', $over['body']['error']['error_code']); // As expected.
    $wait = (int) g2mlPipe_header($over['headers'], 'Retry-After'); // What this step gave.
    assert_true($wait >= 2990 && $wait <= 3001, 'Expected about 50 minutes, got ' . $wait); // As expected.
    assert_same(999, g2mlPipe_count($db, $f['uid']), 'something was made'); // As expected.

    $single = '{"destination_url":"https://example.com/c"}'; // The test's values.
    assert_same(201, g2mlPipe_call($f['key'], 'POST', 'urls', $single)['status'], 'the thousandth'); // As expected.
    $refused = g2mlPipe_call($f['key'], 'POST', 'urls', $single); // Call over HTTP.
    assert_same(429, $refused['status']); // As expected.
    assert_same(1000, g2mlPipe_count($db, $f['uid'])); // As expected.

    // Another key is not affected.
    $other = g2mlPipe_key($db); // A new owner and key.
    assert_same(201, g2mlPipe_call($other['key'], 'POST', 'urls', $single)['status']); // As expected.
});

test('D-174: links more than an hour old do not count, and the wait ends when one turns an hour old', function () use ($db): void // One case.
{
    $f = g2mlPipe_key($db); // Owner and key.
    g2mlPipe_links($db, $f['uid'], 1000, 3590); // Ten seconds short of an hour.

    $refused = g2mlPipe_call($f['key'], 'POST', 'urls', '{"destination_url":"https://example.com/w"}'); // Call over HTTP.
    assert_same(429, $refused['status']); // As expected.
    $wait = (int) g2mlPipe_header($refused['headers'], 'Retry-After'); // What this step gave.
    assert_true($wait >= 1 && $wait <= 11, 'Expected about ten seconds, got ' . $wait); // As expected.

    $old = g2mlPipe_key($db); // A new owner and key.
    g2mlPipe_links($db, $old['uid'], 1000, 3601); // Just over an hour.
    assert_same(201, g2mlPipe_call($old['key'], 'POST', 'urls', '{"destination_url":"https://example.com/w"}')['status']); // As expected.
});

test('D-174: the number can be changed, is never below 100, and 0 switches it off', function () use ($db): void // One case.
{
    $f   = g2mlPipe_key($db); // Owner and key.
    $set = function (string $value) use ($db): void // Change the setting.
    {
        g2ml_apiurls_test_exec($db, "UPDATE `tblSettings` SET `settingValue` = '" . $value . "' WHERE `settingID` = 'api.link_creates_per_hour' AND `settingScope` = 'System'"); // Set up or put back the data.
    };

    assert_same('1000', g2mlReview_value($db, "SELECT `settingValue` FROM `tblSettings` WHERE `settingID` = 'api.link_creates_per_hour' AND `settingScope` = 'System'"), 'seed 143'); // As expected.

    g2mlPipe_links($db, $f['uid'], 99, 60); // Links as if the key had made them.
    $single = '{"destination_url":"https://example.com/n"}'; // The test's values.

    try // Put the setting back whatever happens.
    {
        $set('5'); // Below 100, so 100.
        assert_same(201, g2mlPipe_call($f['key'], 'POST', 'urls', $single)['status'], 'the hundredth'); // As expected.
        assert_same(429, g2mlPipe_call($f['key'], 'POST', 'urls', $single)['status'], 'the hundred and first'); // As expected.

        $set('101'); // Its own number.
        assert_same(201, g2mlPipe_call($f['key'], 'POST', 'urls', $single)['status']); // As expected.
        assert_same(429, g2mlPipe_call($f['key'], 'POST', 'urls', $single)['status']); // As expected.

        $set('0'); // Off.
        assert_same(201, g2mlPipe_call($f['key'], 'POST', 'urls', $single)['status'], 'switched off'); // As expected.
    }
    finally // Always.
    {
        $set('1000'); // Change the setting.
    }
});

test('D-174: a limit that cannot be checked refuses with 503 and makes nothing', function () use ($db): void // One case.
{
    $f = g2mlPipe_key($db); // Owner and key.
    g2mlPipe_links($db, $f['uid'], 1, 60); // Links as if the key had made them.

    // The check reads createdViaAPIKeyUID and createdAt; without createdAt it cannot answer.
    g2mlReview_withoutColumn($db, 'tblShortURLs', 'createdAt', function () use ($f): void // With part of the database hidden.
    {
        assert_same(null, g2ml_apiCreateLimitWait($f['uid'], 100)); // Unreadable.
        $answer = g2mlReview_handle(function () use ($f) { return g2ml_apiHandleUrlsCreate($f['keyRow'], g2ml_apiurls_test_context(['destination_url' => 'https://example.com/u'])); }); // Ask the code.
        assert_same(503, $answer['status']); // As expected.
    });

    assert_same(1, g2mlPipe_count($db, $f['uid']), 'something was made'); // As expected.
});
