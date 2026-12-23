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
 * Go2My.Link — Integration tests: what CueRCode needs, over real requests
 * ============================================================================
 *
 * Starts PHP's own web server on a copy of the API and asks it real questions,
 * so that what a caller actually receives is checked: the stable error names
 * (#360). All data is invented; every row this file adds is removed again.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #358 to #362
 * ============================================================================
 */

declare(strict_types=1);

// $db and the connection settings come from tests/run_integration.php.
if (!isset($db) || !($db instanceof mysqli))
{
    return; // No database.
}

// The connection details, kept for the web server, and the server once started.
$GLOBALS['g2ml_cqr'] = [
    'settings' => ['socket' => (string) $socket, 'host' => $host, 'port' => $port, 'database' => $database, 'user' => $user, 'password' => $password], // Where the database is.
    'server'   => '',      // host:port, once started.
    'process'  => null,    // The running server.
    'folder'   => '',      // Its copy of the site.
];

// Stop the server and remove its folder when the run ends.
register_shutdown_function(function (): void
{
    if (is_resource($GLOBALS['g2ml_cqr']['process'])) // Started by this file.
    {
        proc_terminate($GLOBALS['g2ml_cqr']['process']); // Stop it.
        proc_close($GLOBALS['g2ml_cqr']['process']); // Release it.
    }

    if ($GLOBALS['g2ml_cqr']['folder'] !== '') // A copy was made.
    {
        exec('rm -rf ' . escapeshellarg($GLOBALS['g2ml_cqr']['folder'])); // Only this run's own temporary folder.
    }
});

/**
 * Run one prepared statement. Every value is bound as text.
 *
 * @param  mysqli $db
 * @param  string $sql
 * @param  array  $params
 * @return void
 */
function g2ml_cqr_run(mysqli $db, string $sql, array $params = []): void
{
    $statement = mysqli_prepare($db, $sql); // Prepared.

    if ($statement === false) // A broken statement.
    {
        throw new RuntimeException('Prepare failed: ' . mysqli_error($db) . ' — ' . $sql); // Say which.
    }

    if (count($params) > 0) // There are values.
    {
        mysqli_stmt_bind_param($statement, str_repeat('s', count($params)), ...$params); // Bound.
    }

    if (mysqli_stmt_execute($statement) === false) // It did not run.
    {
        throw new RuntimeException('Execute failed: ' . mysqli_stmt_error($statement) . ' — ' . $sql); // Say which.
    }

    mysqli_stmt_close($statement); // Release.
}

/**
 * Remove everything this file adds.
 *
 * @param  mysqli $db
 * @return void
 */
function g2ml_cqr_clean(mysqli $db): void
{
    g2ml_cqr_run($db, "DELETE `l` FROM `tblAPIRequestLog` AS `l` INNER JOIN `tblAPIKeys` AS `k` ON `k`.`apiKeyUID` = `l`.`apiKeyUID` WHERE `k`.`orgHandle` = 'cqrorg'"); // Its requests.
    g2ml_cqr_run($db, "DELETE FROM `tblAPIRequestLog` WHERE `ipAddress` = '127.0.0.1'"); // Refused requests from this machine.
    g2ml_cqr_run($db, "DELETE FROM `tblAPIKeys` WHERE `orgHandle` = 'cqrorg'"); // Its keys.
    g2ml_cqr_run($db, "DELETE FROM `tblShortURLs` WHERE `orgHandle` = 'cqrorg'"); // Its links.
    g2ml_cqr_run($db, "DELETE FROM `tblOrgShortDomains` WHERE `orgHandle` = 'cqrorg'"); // Its domains.
    g2ml_cqr_run($db, "DELETE FROM `tblUsers` WHERE `username` = 'cqr-owner'"); // Its owner.
    g2ml_cqr_run($db, "DELETE FROM `tblOrganisations` WHERE `orgHandle` = 'cqrorg'"); // Itself.
}

/**
 * A new organisation on a plan with API access, its owner, and one key.
 *
 * @param  mysqli   $db
 * @param  string[] $scopes
 * @return array{key: string, uid: int}
 */
function g2ml_cqr_seed(mysqli $db, array $scopes): array
{
    g2ml_cqr_clean($db); // Start from nothing.
    g2ml_cqr_run($db, "INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `tierID`, `isActive`) VALUES ('cqrorg', 'Invented QR org', 'enterprise', 1)"); // The organisation, on a plan with API access.
    g2ml_cqr_run($db, "INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `isActive`, `isSuspended`, `role`, `emailVerified`, `termsAcceptedAt`) VALUES ('cqrorg', 'cqr-owner', 'cqr-owner@example.invalid', 'x', 1, 0, 'Admin', 1, NOW())"); // Its owner.
    $userUID = (int) mysqli_insert_id($db); // The owner's number.
    $created = g2ml_apiGenerateKey($userUID, 'cqrorg', 'cqr key', $scopes, null); // A real key.

    if ($created['success'] !== true) // No key.
    {
        throw new RuntimeException('Test key generation failed: ' . json_encode($created)); // Stop.
    }

    loadSettingsCache(); // Settings as stored now.

    return ['key' => (string) $created['plaintextKey'], 'uid' => (int) $created['apiKeyUID']]; // The key.
}

/**
 * Start (once) a web server on a copy of the site, and return its address.
 *
 * @return string  host:port
 */
function g2ml_cqr_server(): string
{
    if ($GLOBALS['g2ml_cqr']['server'] !== '') // Already running.
    {
        return $GLOBALS['g2ml_cqr']['server']; // Reuse it.
    }

    $settings = $GLOBALS['g2ml_cqr']['settings']; // The database.
    $root     = sys_get_temp_dir() . '/g2ml-cqr-' . bin2hex(random_bytes(6)); // This run's own folder.
    $web      = dirname(__DIR__, 2) . '/web'; // The site.
    $GLOBALS['g2ml_cqr']['folder'] = $root; // Removed at the end.

    foreach (['_functions', '_includes', 'Go2My.Link/_functions', 'Go2My.Link/public_html/api'] as $folder) // What the API needs.
    {
        g2ml_dlp_copy($web . '/' . $folder, $root . '/web/' . $folder); // From dead_link_pages_test.php.
    }

    $dbHost  = $settings['host']; // Host name.
    $options = []; // Extra PHP words.

    if ($settings['socket'] !== '') // A socket connection.
    {
        $dbHost  = 'localhost'; // Use the socket.
        $options = ['-d', 'mysqli.default_socket=' . $settings['socket']]; // Name it.
    }

    $constants = [
        'DB_HOST' => $dbHost, 'DB_PORT' => $settings['port'], 'DB_USER' => $settings['user'], 'DB_PASS' => $settings['password'], 'DB_NAME' => $settings['database'], 'DB_CHARSET' => 'utf8mb4', // The database.
        'ENCRYPTION_SALT' => str_repeat('a1b2c3d4', 8), 'ENCRYPTION_KEY_SECONDARY' => str_repeat('9f8e7d6c', 8), // Invented.
    ];
    $credentials = "<?php\n"; // The file's start.

    foreach ($constants as $constant => $value) // Each constant.
    {
        $credentials .= 'define(' . var_export($constant, true) . ', ' . var_export($value, true) . ");\n"; // One line.
    }

    mkdir($root . '/web/_auth_keys', 0700, true); // The folder the API reads.
    file_put_contents($root . '/web/_auth_keys/auth_creds.php', $credentials); // The throwaway details.

    $probe   = stream_socket_server('tcp://127.0.0.1:0'); // Ask for a free port.
    $address = (string) stream_socket_get_name($probe, false); // Which one.
    fclose($probe); // Hand it over.

    $pipes   = []; // Not used.
    $command = array_merge([PHP_BINARY], $options, ['-S', $address, '-t', $root . '/web/Go2My.Link/public_html']); // The server.
    $process = proc_open($command, [1 => ['file', $root . '/server.log', 'a'], 2 => ['file', $root . '/server.log', 'a']], $pipes); // Start it.

    if (!is_resource($process)) // It did not start.
    {
        throw new RuntimeException('Could not start the web server.'); // Stop.
    }

    $GLOBALS['g2ml_cqr']['process'] = $process; // Stopped at the end.

    for ($attempt = 0; $attempt < 100; $attempt++) // Wait up to ten seconds.
    {
        $connection = @fsockopen('tcp://' . $address); // Listening yet?

        if ($connection !== false) // Yes.
        {
            fclose($connection); // Close the probe.
            $GLOBALS['g2ml_cqr']['server'] = $address; // Remember it.

            return $address; // Ready.
        }

        usleep(100000); // A tenth of a second.
    }

    throw new RuntimeException('The web server did not start.'); // Gave up.
}

/**
 * One API request.
 *
 * @param  string     $method
 * @param  string     $route  For example 'urls' or 'urls/abc'.
 * @param  string     $key    The API key, or '' for none.
 * @param  array|null $body
 * @return array{status: int, body: array}
 */
function g2ml_cqr_call(string $method, string $route, string $key, ?array $body = null): array
{
    $header = "Host: localhost\r\nContent-Type: application/json\r\n"; // A local request.

    if ($key !== '') // With a key.
    {
        $header .= 'X-API-Key: ' . $key . "\r\n"; // The key.
    }

    $http = ['method' => $method, 'header' => $header, 'ignore_errors' => true, 'timeout' => 30]; // The request.

    if ($body !== null) // With a body.
    {
        $http['content'] = json_encode($body); // As JSON.
    }

    $text = file_get_contents('http://' . g2ml_cqr_server() . '/api/v1/index.php?_apiroute=' . rawurlencode($route), false, stream_context_create(['http' => $http])); // Send it.

    if ($text === false) // No answer.
    {
        throw new RuntimeException('The request failed: ' . $route); // Stop.
    }

    $status = 0; // Until read.

    if (preg_match('#^HTTP/\S+ (\d{3})#', http_get_last_response_headers()[0], $matches) === 1) // The first line.
    {
        $status = (int) $matches[1]; // The status.
    }

    $decoded = json_decode($text, true); // The reply.

    if (!is_array($decoded)) // Not JSON.
    {
        throw new RuntimeException('Not JSON (' . $status . '): ' . substr($text, 0, 300)); // Show it.
    }

    return ['status' => $status, 'body' => $decoded]; // The answer.
}

/**
 * Check a refusal's status and stable name.
 *
 * @param  array  $answer From g2ml_cqr_call().
 * @param  int    $status
 * @param  string $code
 * @return void
 */
function g2ml_cqr_refused(array $answer, int $status, string $code): void
{
    assert_same($status, $answer['status'], $code . ': status'); // The status.
    assert_same($status, $answer['body']['error']['code'], $code . ': error.code is still the status'); // Unchanged field.
    assert_same($code, $answer['body']['error']['error_code'], $code . ': error_code'); // The stable name.
}

test('over HTTP (#360): each refusal carries its stable name', function () use ($db): void
{
    try
    {
        $reader = g2ml_cqr_seed($db, ['urls:read']); // A key that may only read.

        g2ml_cqr_refused(g2ml_cqr_call('GET', 'ping', ''), 401, 'key_missing'); // No key.
        g2ml_cqr_refused(g2ml_cqr_call('GET', 'ping', 'g2ml_AAAAAAAA_' . str_repeat('b', 43)), 401, 'key_invalid'); // A wrong key.
        g2ml_cqr_refused(g2ml_cqr_call('GET', 'nothing', $reader['key']), 404, 'unknown_endpoint'); // No such path.
        g2ml_cqr_refused(g2ml_cqr_call('GET', 'urls/cqrnone', $reader['key']), 404, 'link_not_found'); // No such link.
        g2ml_cqr_refused(g2ml_cqr_call('POST', 'urls', $reader['key'], ['destination_url' => 'https://example.com/x']), 403, 'scope_missing'); // May not write.

        $writer = g2ml_cqr_seed($db, ['urls:write']); // A key that may write.

        g2ml_cqr_refused(g2ml_cqr_call('POST', 'urls', $writer['key'], []), 422, 'validation_failed'); // Nothing sent.
        g2ml_cqr_refused(g2ml_cqr_call('POST', 'urls', $writer['key'], ['destination_url' => 'http://127.0.0.1/']), 422, 'destination_blocked'); // Not public.
        g2ml_cqr_refused(g2ml_cqr_call('POST', 'urls', $writer['key'], ['destination_url' => 'https://example.com/x', 'custom_code' => 'a']), 422, 'alias_invalid'); // Too short.

        $free = g2ml_cqr_seed($db, ['urls:read']); // A key made while the plan allowed it.
        g2ml_cqr_run($db, "UPDATE `tblOrganisations` SET `tierID` = 'free' WHERE `orgHandle` = 'cqrorg'"); // Moved to a plan with no API access.

        g2ml_cqr_refused(g2ml_cqr_call('GET', 'ping', $free['key']), 403, 'plan_no_api_access'); // Refused.
    }
    finally
    {
        g2ml_cqr_clean($db); // Leave nothing.
    }
});

test('over HTTP (#358): a look-up gives the short address and QR id, and the 409 names the link we own', function () use ($db): void
{
    try
    {
        $key  = g2ml_cqr_seed($db, ['urls:read', 'urls:write', 'qr:link']); // As CueRCode's key.
        $uuid = '00000000-0000-4000-8000-000000000358'; // Invented.
        g2ml_cqr_run($db, "DELETE FROM `tblShortURLs` WHERE `qrCodeExternalUUID` = ?", [$uuid]); // None left over.
        g2ml_cqr_run($db, "UPDATE `tblSettings` SET `settingValue` = '1' WHERE `settingID` = 'cuercode.integration_enabled'"); // Switched on for this test.
        $body = ['destination_url' => 'https://example.com/cqr', 'qr_external_id' => 7, 'qr_external_uuid' => $uuid]; // The create.

        $made = g2ml_cqr_call('POST', 'urls', $key['key'], $body); // Made.
        assert_same(201, $made['status'], 'created'); // It worked.
        $code = $made['body']['data']['short_code']; // Its code.

        $read = g2ml_cqr_call('GET', 'urls/' . $code, $key['key'])['body']['data']; // Looked up.
        assert_same($made['body']['data']['short_url'], $read['short_url'], 'the same short address as the create reply'); // Proof.
        assert_same($uuid, $read['qr_code_external_uuid'], 'the QR id'); // Proof.

        $item = g2ml_cqr_call('GET', 'urls', $key['key'])['body']['data']['items'][0]; // In the list too.
        assert_same($read['short_url'], $item['short_url'], 'list: short address'); // Same.
        assert_same($uuid, $item['qr_code_external_uuid'], 'list: QR id'); // Same.

        $again = g2ml_cqr_call('POST', 'urls', $key['key'], $body); // A retry.
        g2ml_cqr_refused($again, 409, 'qr_uuid_already_linked'); // Refused.
        assert_same($code, $again['body']['error']['existing_short_code'], 'names the link'); // Which.
        assert_same($read['short_url'], $again['body']['error']['existing_short_url'], 'and its address'); // Where.

        g2ml_cqr_run($db, "UPDATE `tblShortURLs` SET `orgHandle` = '[default]', `sharedShortCode` = NULL WHERE `qrCodeExternalUUID` = ?", [$uuid]); // Now somebody else's.
        $other = g2ml_cqr_call('POST', 'urls', $key['key'], $body); // The same again.
        g2ml_cqr_refused($other, 409, 'qr_uuid_already_linked'); // Still refused.
        assert_false(isset($other['body']['error']['existing_short_code']), 'another organisation\'s link is never named'); // Not leaked.
    }
    finally
    {
        g2ml_cqr_run($db, "DELETE FROM `tblShortURLs` WHERE `qrCodeExternalUUID` = '00000000-0000-4000-8000-000000000358'"); // Gone.
        g2ml_cqr_run($db, "UPDATE `tblSettings` SET `settingValue` = '0' WHERE `settingID` = 'cuercode.integration_enabled'"); // Back off.
        g2ml_cqr_clean($db); // Leave nothing.
    }
});

test('over HTTP (#359): one key is given its own per-minute limit and no other key changes', function () use ($db): void
{
    try
    {
        $first = g2ml_cqr_seed($db, ['urls:read']); // The key to raise.
        $owner = (int) mysqli_fetch_row(mysqli_query($db, "SELECT `userUID` FROM `tblUsers` WHERE `username` = 'cqr-owner'"))[0]; // Its owner.
        $other = g2ml_apiGenerateKey($owner, 'cqrorg', 'cqr other key', ['urls:read'], null); // A second key.
        g2ml_cqr_run($db, "UPDATE `tblSettings` SET `settingValue` = '2' WHERE `settingID` = 'api.default_per_minute'"); // A small shared limit.
        g2ml_cqr_run($db, "UPDATE `tblAPIKeys` SET `perMinuteLimitOverride` = 4 WHERE `apiKeyUID` = ?", [$first['uid']]); // The first key gets more.

        for ($i = 0; $i < 4; $i++) // Four are allowed.
        {
            assert_same(200, g2ml_cqr_call('GET', 'ping', $first['key'])['status'], 'raised key, request ' . ($i + 1)); // Allowed.
        }

        g2ml_cqr_refused(g2ml_cqr_call('GET', 'ping', $first['key']), 429, 'rate_limit_minute'); // The fifth is not.

        assert_same(200, g2ml_cqr_call('GET', 'ping', $other['plaintextKey'])['status'], 'other key, 1'); // Shared limit.
        assert_same(200, g2ml_cqr_call('GET', 'ping', $other['plaintextKey'])['status'], 'other key, 2'); // Shared limit.
        g2ml_cqr_refused(g2ml_cqr_call('GET', 'ping', $other['plaintextKey']), 429, 'rate_limit_minute'); // Still two.
    }
    finally
    {
        g2ml_cqr_run($db, "UPDATE `tblSettings` SET `settingValue` = `settingDefault` WHERE `settingID` = 'api.default_per_minute'"); // Back.
        g2ml_cqr_clean($db); // Leave nothing.
    }
});

test('staff page (#359): only a global administrator on the live copy sets and clears a key\'s limit', function () use ($db): void
{
    $person  = g2mlSignInIt_user($db, 'User'); // Not staff (helpers of signin_length_test.php).
    $userSid = g2mlSignInIt_session(g2mlSignInIt_row($db, $person['uid'], ['ticked' => 0, 'expires' => 3600]), $person['uid'], 'User'); // Signed in.
    $admin   = g2mlSignInIt_user($db, 'GlobalAdmin'); // Staff.
    $sid     = g2mlSignInIt_session(g2mlSignInIt_row($db, $admin['uid'], ['ticked' => 0, 'expires' => 3600]), $admin['uid'], 'GlobalAdmin'); // Signed in.

    try
    {
        $key    = g2ml_cqr_seed($db, ['urls:read']); // The key to change.
        $start  = substr($key['key'], 5, 8); // The characters after "g2ml_".
        $page   = '/index.php?route=staff/api-key-limits'; // The page.
        $stored = function () use ($db, $key): ?string // What is saved.
        {
            return mysqli_fetch_row(mysqli_query($db, 'SELECT `perMinuteLimitOverride` FROM `tblAPIKeys` WHERE `apiKeyUID` = ' . $key['uid']))[0]; // The stored number.
        };

        g2mlGateTest_mark('live'); // Only the live copy may change.

        $refused = g2mlSignInIt_request('admin', 'admin.go2my.link', $page . '&key=' . $start, [], 'G2ML_SESSION=' . $userSid); // Not staff.
        assert_same(403, $refused['status']); // Refused.
        assert_false(str_contains($refused['body'], 'cqr key'), 'the key was shown to someone who is not staff'); // Nothing shown.

        $whole = g2mlSignInIt_request('admin', 'admin.go2my.link', $page . '&key=' . $key['key'], [], 'G2ML_SESSION=' . $sid); // A whole key pasted.
        assert_contains('and nothing else', $whole['body']); // Refused.
        assert_false(str_contains($whole['body'], substr($key['key'], 14)), 'the pasted secret was printed back'); // Never repeated.

        $found = g2mlSignInIt_request('admin', 'admin.go2my.link', $page . '&key=' . $start, [], 'G2ML_SESSION=' . $sid); // Found.
        assert_same(200, $found['status']); // Shown.
        assert_contains('cqr key', $found['body']); // Its name.
        $token = g2mlSignInIt_token($found['body'], 'name="minute_limit"'); // The form token.

        $bad = g2mlSignInIt_request('admin', 'admin.go2my.link', $page . '&key=' . $start, ['_csrf_token' => $token, 'key_start' => $start, 'minute_limit' => '0'], 'G2ML_SESSION=' . $sid); // Out of range.
        assert_contains('from 1 to 10000', $bad['body']); // Said.
        assert_same(null, $stored()); // Unchanged.

        $token = g2mlSignInIt_token($bad['body'], 'name="minute_limit"'); // A fresh token.
        $saved = g2mlSignInIt_request('admin', 'admin.go2my.link', $page . '&key=' . $start, ['_csrf_token' => $token, 'key_start' => $start, 'minute_limit' => '300'], 'G2ML_SESSION=' . $sid); // Saved.
        assert_same(303, $saved['status'], $saved['body']); // Sent back to the page.
        assert_same('300', $stored()); // Stored.

        $after = g2mlSignInIt_request('admin', 'admin.go2my.link', $page . '&key=' . $start, [], 'G2ML_SESSION=' . $sid); // Looked at again.
        $token = g2mlSignInIt_token($after['body'], 'name="minute_limit"'); // A token.
        g2mlSignInIt_request('admin', 'admin.go2my.link', $page . '&key=' . $start, ['_csrf_token' => $token, 'key_start' => $start, 'minute_limit' => ''], 'G2ML_SESSION=' . $sid); // Cleared.
        assert_same(null, $stored()); // The ordinary limit again.

        g2mlGateTest_mark(''); // Unmarked: alpha.* addresses are the alpha test copy.
        $alphaSid  = g2mlSignInIt_session(g2mlSignInIt_row($db, $admin['uid'], ['ticked' => 0, 'expires' => 3600, 'copy' => 'alpha']), $admin['uid'], 'GlobalAdmin'); // On alpha.
        $alphaPost = g2mlSignInIt_request('admin', 'alpha.admin.go2my.link', $page, ['_csrf_token' => 'x', 'key_start' => $start, 'minute_limit' => '50'], 'G2ML_SESSION_ALPHA=' . $alphaSid); // Tried on a test copy.
        assert_same(403, $alphaPost['status']); // Refused.
        assert_same(null, $stored()); // Unchanged.
    }
    finally
    {
        g2mlGateTest_mark(''); // Back to unmarked.
        g2ml_cqr_clean($db); // Leave nothing.
    }
});

test('staff search (#362): a QR code id finds its link', function () use ($db): void
{
    require_once dirname(__DIR__, 2) . '/web/Go2My.Link/_functions/staff_links.php'; // The staff look-up.

    try
    {
        g2ml_cqr_seed($db, ['urls:read']); // The organisation.
        $uuid = '00000000-0000-4000-8000-000000000362'; // Invented.
        g2ml_cqr_run($db, "INSERT INTO `tblShortURLs` (`orgHandle`, `shortCode`, `destinationURL`, `qrCodeExternalUUID`) VALUES ('cqrorg', 'cqrstaff', 'https://example.com/staff', ?)", [$uuid]); // A QR link.

        $found = g2ml_staffFindLinks($uuid); // By QR id.
        assert_same(1, count($found['links']), 'one link'); // Found.
        assert_same('cqrstaff', $found['links'][0]['shortCode'], 'the right one'); // Which.
        assert_same($uuid, $found['links'][0]['qrCodeExternalUUID'], 'the id is shown'); // Returned.

        assert_same(1, count(g2ml_staffFindLinks('cqrstaff')['links']), 'the short code still works'); // As before.
        assert_same(0, count(g2ml_staffFindLinks('00000000-0000-4000-8000-000000000999')['links']), 'an unknown id finds nothing'); // Nothing.
    }
    finally
    {
        g2ml_cqr_clean($db); // Leave nothing.
    }
});
