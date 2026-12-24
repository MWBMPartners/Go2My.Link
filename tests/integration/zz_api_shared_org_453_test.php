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
 * 🧪 Integration tests — a shared-organisation key sees only its owner's links (#453)
 * ============================================================================
 *
 * Everybody without an organisation sits in the shared "[default]" one, so a
 * key of that organisation must be limited to the links its owner made. Real
 * requests are sent to the copy of the site that debug_access_test.php makes.
 *
 * It borrows helpers from api_v1_urls_test.php and debug_access_test.php,
 * which sort before it.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #453
 * ============================================================================
 */

declare(strict_types=1);

// Do nothing when the test runner has not given a database connection.
if (!isset($db) || !($db instanceof mysqli)) // No database connection.
{
    return; // Nothing to test against.
}

/**
 * Send one request and give back the status and the decoded reply.
 *
 * @param  string     $key
 * @param  string     $method
 * @param  string     $route  The path after /api/v1/.
 * @param  array|null $body   Sent as JSON.
 * @param  string     $query  Extra query text, starting with "&".
 * @return array{status: int, body: array<string, mixed>}
 */
function g2mlShared453_call(string $key, string $method, string $route, ?array $body = null, string $query = ''): array
{
    $site = g2mlDebugTest_site(); // The running copy.
    $http = ['method' => $method, 'header' => "Host: localhost\r\nContent-Type: application/json\r\nX-API-Key: " . $key . "\r\n", 'ignore_errors' => true, 'timeout' => 30]; // Keep error replies.

    if ($body !== null) // A request with a body.
    {
        $http['content'] = (string) json_encode($body); // As JSON.
    }

    $stream = fopen('http://127.0.0.1:' . $site['ports']['main'] . '/api/v1/index.php?_apiroute=' . $route . $query, 'r', false, stream_context_create(['http' => $http])); // Send it.
    $meta   = stream_get_meta_data($stream); // The status line.
    $text   = (string) stream_get_contents($stream); // The body.
    fclose($stream); // Finished.

    return ['status' => (int) substr((string) $meta['wrapper_data'][0], 9, 3), 'body' => (array) json_decode($text, true)]; // Both.
}

/**
 * Make, once, two people of the shared organisation, a key and a link each.
 *
 * @param  mysqli $db
 * @return array<string, mixed>
 */
function g2mlShared453_fixture(mysqli $db): array
{
    static $fixture = null; // Made once.

    if ($fixture !== null) // Already there.
    {
        return $fixture; // Hand it back.
    }

    $mark   = substr(bin2hex(random_bytes(6)), 0, 10); // Keeps reruns apart.
    $scopes = ['urls:read', 'urls:write', 'urls:delete', 'analytics:read', 'qr:link']; // What these calls need.
    $made   = ['mark' => $mark]; // What the tests need.

    foreach (['a', 'b'] as $who) // Two people.
    {
        // A global administrator: the only kind the shared organisation can give a working key to.
        $userUID = g2ml_apiurls_test_insert_user($db, '[default]', 's453' . $who . '_' . $mark); // The person.
        $key     = g2ml_apiGenerateKey($userUID, '[default]', '#453 ' . $who . ' ' . $mark, $scopes, null); // Their key.

        assert_true($key['success'] === true, 'making a key for ' . $who); // It was made.

        $made[$who]           = (string) $key['plaintextKey']; // The key.
        $made[$who . 'Code']  = 's453' . $who . $mark; // Their link.
        $made[$who . 'UID']   = $userUID; // Who they are.

        $created = g2mlShared453_call($made[$who], 'POST', 'urls', ['destination_url' => 'https://example.com/' . $who, 'custom_code' => $made[$who . 'Code'], 'tags' => 's453-' . $mark]); // Make it.

        assert_same(201, $created['status'], 'making the link of ' . $who); // It was made.
    }

    g2ml_apiurls_test_exec($db, "DELETE FROM `tblAPIRequestLog` WHERE `responseCode` = 401 AND `ipAddress` = '127.0.0.1'"); // No refused sign-ins from earlier files.

    $fixture = $made; // Keep it.

    return $fixture; // Ready.
}

test('#453: a shared-organisation key lists only its own links, with or without a tag filter', function () use ($db): void // The test runner's case.
{
    $f = g2mlShared453_fixture($db); // Two people.

    // A link nobody owns, in the shared organisation: it is not this key's either.
    g2ml_apiurls_test_exec($db, "INSERT IGNORE INTO `tblShortURLs` (`orgHandle`, `shortCode`, `destinationURL`) VALUES ('[default]', 's453n" . $f['mark'] . "', 'https://example.com/nobody')"); // No owner.

    foreach (['', '&tag=s453-' . $f['mark']] as $query) // Both ways of listing.
    {
        $reply = g2mlShared453_call($f['a'], 'GET', 'urls', null, $query . '&limit=100'); // The first person's list.

        assert_same(200, $reply['status']); // It answers.
        $codes = array_column($reply['body']['data']['items'], 'short_code'); // What was listed.

        assert_true(in_array($f['aCode'], $codes, true), 'their own link is missing ' . $query); // Theirs is there.

        assert_true(!in_array('s453n' . $f['mark'], $codes, true), 'an ownerless link was listed ' . $query); // Not theirs.

        $others = mysqli_query($db, 'SELECT COUNT(*) AS `n` FROM `tblShortURLs` WHERE (`createdByUserUID` IS NULL OR `createdByUserUID` <> ' . (int) $f['aUID'] . ") AND `orgHandle` = '[default]' AND `shortCode` IN ('" . implode("','", $codes) . "')"); // Any that are not theirs, ownerless ones included.

        assert_same(0, (int) mysqli_fetch_assoc($others)['n'], 'somebody else\'s link was listed ' . $query); // None.
    }
});

test('#453: somebody else\'s link cannot be read, changed or removed with a shared-organisation key', function () use ($db): void // The test runner's case.
{
    $f = g2mlShared453_fixture($db); // Two people.

    foreach ([['GET', null], ['PUT', ['title' => 'taken over']], ['DELETE', null]] as [$method, $body]) // Each way in.
    {
        $reply = g2mlShared453_call($f['a'], $method, 'urls/' . $f['bCode'], $body); // Aimed at the other person's link.

        assert_same(404, $reply['status'], $method . ' of another person\'s link'); // As if it did not exist.
        assert_same('link_not_found', $reply['body']['error']['error_code'], $method); // The same name.
    }

    $row = mysqli_fetch_assoc(mysqli_query($db, "SELECT `title`, `isActive` FROM `tblShortURLs` WHERE `shortCode` = '" . $f['bCode'] . "'")); // The other person's row.

    assert_same(null, $row['title'], 'the title was not changed'); // Untouched.
    assert_same(1, (int) $row['isActive'], 'the link was not switched off'); // Still on.

    foreach ([['GET', null], ['PUT', ['title' => 'mine']], ['DELETE', null]] as [$method, $body]) // Their own link still works.
    {
        assert_same(200, g2mlShared453_call($f['a'], $method, 'urls/' . $f['aCode'], $body)['status'], $method . ' of their own link'); // As before.
    }
});

test('#453: a QR code already used on somebody else\'s link does not name that link', function () use ($db): void // The test runner's case.
{
    $f    = g2mlShared453_fixture($db); // Two people.
    $uuid = sprintf('%s-0000-4000-8000-000000000453', substr(md5($f['mark']), 0, 8)); // Unused until now.

    g2ml_apiurls_test_exec($db, "UPDATE `tblShortURLs` SET `qrCodeExternalUUID` = '" . $uuid . "' WHERE `shortCode` = '" . $f['bCode'] . "'"); // On the other person's link.

    $found = mysqli_query($db, "SELECT `settingValue` FROM `tblSettings` WHERE `settingID` = 'cuercode.integration_enabled' AND `settingScope` = 'System'"); // The switch.
    $was   = (string) mysqli_fetch_assoc($found)['settingValue']; // To put back.

    g2ml_apiurls_test_exec($db, "UPDATE `tblSettings` SET `settingValue` = '1' WHERE `settingID` = 'cuercode.integration_enabled' AND `settingScope` = 'System'"); // On.

    try // Put the switch back whatever happens.
    {
        $reply = g2mlShared453_call($f['a'], 'POST', 'urls', ['destination_url' => 'https://example.com/qr', 'qr_external_id' => 453, 'qr_external_uuid' => $uuid]); // Try the same QR code.

        assert_same(409, $reply['status']); // Still refused.
        assert_true(!isset($reply['body']['error']['existing_short_code']) && !isset($reply['body']['error']['existing_short_url']), 'the other person\'s link was named'); // But not named.
    }
    finally // Always runs.
    {
        g2ml_apiurls_test_exec($db, "UPDATE `tblSettings` SET `settingValue` = '" . $was . "' WHERE `settingID` = 'cuercode.integration_enabled' AND `settingScope` = 'System'"); // As it was.
    }
});

test('#453: a key stored under another spelling of the shared organisation is still limited to its owner\'s links', function () use ($db): void // The test runner's case.
{
    $f = g2mlShared453_fixture($db); // Two people.

    try // Put it back whatever happens.
    {
        foreach (['[DEFAULT]', '[défault]', '[DÉFAULT] '] as $handle) // Capitals, accents and a trailing space: the database ignores all three.
        {
            g2ml_apiurls_test_exec($db, "UPDATE `tblAPIKeys` SET `orgHandle` = '" . $handle . "' WHERE `userUID` = " . (int) $f['aUID']); // Stored this way.

            $row = g2ml_apiVerifyKey($f['a']); // The key, checked as a request would check it.

            assert_true(is_array($row), 'the key was refused as ' . $handle); // It still works.
            assert_same('[default]', $row['orgHandle'], 'not handed on under the usual spelling: ' . $handle); // Every later check sees the shared one.

            foreach (['urls/' . $f['bCode'], 'analytics/' . $f['bCode']] as $route) // The other person's link.
            {
                assert_same(404, g2mlShared453_call($f['a'], 'GET', $route)['status'], $route . ' as ' . $handle); // As if it did not exist.
            }

            $reply = g2mlShared453_call($f['a'], 'GET', 'urls', null, '&limit=100'); // Their list.

            assert_same(200, $reply['status']); // It answers.
            assert_true(!in_array($f['bCode'], array_column($reply['body']['data']['items'], 'short_code'), true), 'the other person\'s link was listed as ' . $handle); // Not there.
        }
    }
    finally // Always runs.
    {
        g2ml_apiurls_test_exec($db, "UPDATE `tblAPIKeys` SET `orgHandle` = '[default]' WHERE `userUID` = " . (int) $f['aUID']); // As it was.
    }
});

test('#453: statistics for a shared-organisation key with no owner count nothing', function () use ($db): void // The test runner's case.
{
    $f = g2mlShared453_fixture($db); // Two people, so there are links to count.

    g2ml_apiurls_test_exec($db, "REPLACE INTO `tblDailyClickCounts` (`orgHandle`, `shortCode`, `statDate`, `unloggedClicks`) VALUES ('[default]', '" . $f['bCode'] . "', UTC_DATE(), 3)"); // Clicks somebody could see.

    require_once dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/api/v1/handlers/analytics.php'; // The handler itself: no real key can lack an owner.

    $saved = $_GET; // To put back.
    $_GET  = []; // The default range.

    try // Put the query back whatever happens.
    {
        $result = g2ml_apiHandleAnalyticsSummary(['orgHandle' => '[default]', 'userUID' => 0], []); // No owner.
    }
    finally // Always runs.
    {
        $_GET = $saved; // As it was.
    }

    assert_same(0, $result['totals']['total_clicks']); // Nobody's figures.
    assert_same([], $result['top_links']); // And no links.
});
