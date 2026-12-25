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
 * 🧪 Integration tests — the API's real replies match its description (#429)
 * ============================================================================
 *
 * Calls the real front controller over HTTP (the copy of the site that
 * debug_access_test.php makes), and checks each reply against openapi.yaml:
 * the status must be listed for that operation, and the body must fit the
 * schema, with no field the schema leaves out.
 *
 * What it does NOT cover:
 *   - XML replies: only that XML comes back when asked, not its contents.
 *   - 500 replies, and most 503 causes (only "API switched off" and one
 *     unreadable table; zz_api_unreadable_434_test.php covers more).
 *   - The daily limit, paused keys, the link limit and maintenance mode.
 *   - Reply headers, apart from Content-Type and Retry-After.
 *   - Written explanations in the description. Only schemas are compared here
 *     (openapi_contract_test.php checks a few sentences).
 *
 * It borrows helpers from api_v1_urls_test.php and debug_access_test.php,
 * which sort before it.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #429
 * ============================================================================
 */

declare(strict_types=1);

// Do nothing when the test runner has not given a database connection.
if (!isset($db) || !($db instanceof mysqli)) // Nothing to test against.
{
    return; // Stop reading this file.
}

require_once dirname(__DIR__) . '/openapi_helpers.php'; // Reading and checking the description.

/**
 * Send one request to the copy of the site.
 *
 * @param  string      $key     The API key, or '' for none.
 * @param  string      $method  GET, POST, PUT or DELETE.
 * @param  string      $route   The path after /api/v1/.
 * @param  string      $query   Extra query text, starting with "&".
 * @param  string|null $body    The raw request body.
 * @return array{status: int, headers: string, text: string}
 */
function g2mlOpenapi_send(string $key, string $method, string $route, string $query = '', ?string $body = null, string $extraHeaders = ''): array
{
    $site    = g2mlDebugTest_site(); // The running copy.
    $headers = "Host: localhost\r\nContent-Type: application/json\r\n"; // The local name, so plain HTTP is allowed.

    if ($key !== '') // A key to send.
    {
        $headers .= 'X-API-Key: ' . $key . "\r\n"; // As a header.
    }

    $headers .= $extraHeaders; // Any others, each ending in a new line.

    $http = ['method' => $method, 'header' => $headers, 'ignore_errors' => true, 'timeout' => 30]; // Keep error replies.

    if ($body !== null) // A request with a body.
    {
        $http['content'] = $body; // As given.
    }

    $address = 'http://127.0.0.1:' . $site['ports']['main'] . '/api/v1/index.php?_apiroute=' . $route . $query; // What the rewrite rule would ask for.
    $stream  = fopen($address, 'r', false, stream_context_create(['http' => $http])); // Send it.
    $meta    = stream_get_meta_data($stream); // Status line and headers.
    $text    = (string) stream_get_contents($stream); // The body.
    fclose($stream); // Finished.

    return ['status' => (int) substr((string) $meta['wrapper_data'][0], 9, 3), 'headers' => implode("\n", $meta['wrapper_data']), 'text' => $text]; // Only the status number, the headers and the body.
}

/**
 * Call one operation and hold the reply to the description.
 *
 * @param  string                     $operation  "METHOD path" as the description has it.
 * @param  int                        $status     The status expected.
 * @param  string                     $key        The API key.
 * @param  array<string, mixed>       $options    'code', 'query' (array), 'body' (array or raw text), 'headers' (text).
 * @return object                                 The decoded reply.
 */
function g2mlOpenapi_call(string $operation, int $status, string $key, array $options = []): object
{
    [$method, $route] = explode(' ', $operation); // Its two parts.

    if (isset($options['code'])) // A path with a short code.
    {
        $route = str_replace('{code}', (string) $options['code'], $route); // Put it in.
    }

    $query = ''; // None.

    if (isset($options['query'])) // Query values.
    {
        $query = '&' . http_build_query($options['query']); // As the browser would send them.
    }

    $body = null; // No body.

    if (isset($options['body'])) // A body.
    {
        $body = $options['body']; // Raw text.

        if (is_array($body)) // Or a value to encode.
        {
            $body = (string) json_encode($body); // As JSON.
        }
    }

    $extra = ''; // No extra headers.

    if (isset($options['headers'])) // Some were asked for.
    {
        $extra = (string) $options['headers']; // As given.
    }

    $reply = g2mlOpenapi_send($key, $method, $route, $query, $body, $extra); // The real answer.
    $label = $operation . ' ' . $query . ' -> ' . $reply['status']; // For messages.

    assert_same($status, $reply['status'], $label . ' ' . $reply['text']); // The status expected.

    $described = g2mlOas_operations()[$operation]; // What the description says.

    assert_true(isset($described['responses'][(string) $status]), $operation . ': status ' . $status . ' happens but is not described'); // The status must be listed.

    $response = g2mlOas_resolve($described['responses'][(string) $status]); // Its entry.
    $decoded  = json_decode($reply['text']); // Objects stay objects.

    assert_true(is_object($decoded), $label . ': not a JSON object'); // Every reply is one.

    $seen   = []; // Fields met in this reply.
    $errors = g2mlOas_check($decoded, $response['content']['application/json']['schema'], $label . ' body', $seen, g2mlOpenapi_schemaPath($operation, $status)); // Compare.

    assert_same('', implode("\n", array_slice($errors, 0, 12)), $label); // Nothing may differ.

    g2mlOpenapi_seen($seen); // Remember which described fields have been sent.

    if ($status < 300) // It worked.
    {
        g2mlOpenapi_seen(['succeeded ' . $operation => true]); // Remember which operations have.
    }

    if (($status === 429 || $status === 503) && $decoded->error->error_code !== 'api_disabled') // These say how long to wait.
    {
        assert_contains('Retry-After:', $reply['headers'], $label); // The header is there.
        assert_true(isset($response['headers']['Retry-After']), $label . ': Retry-After is not described'); // And described.
    }

    foreach (['Retry-After', 'Idempotency-Replayed'] as $header) // Headers that must be described when sent (#440).
    {
        if (str_contains($reply['headers'], $header . ':') && !($status === 503 && $decoded->error->error_code === 'api_disabled')) // It was sent.
        {
            assert_true(isset($response['headers'][$header]), $label . ': ' . $header . ' is not described'); // So it is described.
        }
    }

    if (isset($options['query']) && $status < 300) // Values the server accepted.
    {
        foreach ($options['query'] as $name => $sent) // Each one.
        {
            assert_true(isset($described['parameters'][$name]), $operation . ': query parameter ' . $name . ' is not described'); // The server accepted it, so it must be described.

            $schema = g2mlOas_resolve($described['parameters'][$name]['schema']); // Its rules.
            $value  = (string) $sent; // As text.

            if ($schema['type'] === 'integer') // A number in the description.
            {
                $value = (int) $sent; // Compare as a number.
            }

            $errors = g2mlOas_check($value, $schema, $operation . ' ?' . $name); // The server accepted it, so the description must too.

            assert_same('', implode("\n", $errors), $label); // Nothing may differ.
        }
    }

    return $decoded; // For further checks.
}

/**
 * A name for the place a reply's schema is written, for schemas given in line.
 *
 * @param  string $operation
 * @param  int    $status
 * @return string
 */
function g2mlOpenapi_schemaPath(string $operation, int $status): string
{
    return $operation . ' ' . $status; // Only used when the schema is not a pointer.
}

/**
 * Keep, or give back, every described field that a reply has carried.
 *
 * @param  array<string, bool> $add  Fields to remember.
 * @return array<string, bool>       All so far.
 */
function g2mlOpenapi_seen(array $add = []): array
{
    static $seen = []; // Across the whole file.

    $seen += $add; // Add the new ones.

    return $seen; // All of them.
}

/**
 * Make, once, the organisation, owners, keys and clicks these checks use.
 *
 * @param  mysqli $db
 * @return array<string, mixed>
 */
function g2mlOpenapi_fixture(mysqli $db): array
{
    static $fixture = null; // Made once.

    if ($fixture !== null) // Already there.
    {
        return $fixture; // Hand it back.
    }

    $mark = substr(bin2hex(random_bytes(6)), 0, 10); // Keeps reruns apart.
    $org  = 'oa' . $mark; // An organisation of our own.

    g2ml_apiurls_test_exec($db, "INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `tierID`, `isActive`) VALUES ('" . $org . "', 'Contract test', 'premium', 1)"); // A plan that includes the API.

    // An ordinary administrator, so the plan's statistics window applies.
    $owner = g2ml_apiurls_test_insert_user($db, $org, 'oapi_admin_' . $mark); // The administrator, made a global one by the helper.
    g2ml_apiurls_test_exec($db, "UPDATE `tblUsers` SET `role` = 'Admin', `displayName` = 'Contract Tester' WHERE `userUID` = " . $owner); // Ordinary administrator of the organisation.

    // A global administrator, who has no window.
    $staff = g2ml_apiurls_test_insert_user($db, $org, 'oapi_staff_' . $mark); // The global administrator.

    $scopes = ['account:read', 'org:read', 'urls:read', 'urls:write', 'urls:delete', 'analytics:read', 'qr:link', 'urls:erase']; // Everything.
    $keys   = [ // The keys and who owns them.
        'all'      => g2ml_apiGenerateKey($owner, $org, '#429 all', $scopes, null), // Full access, window applies.
        'staff'    => g2ml_apiGenerateKey($staff, $org, '#429 staff', $scopes, null), // Full access, no window.
        'none'     => g2ml_apiGenerateKey($owner, $org, '#429 none', ['qr:link'], null), // Only a scope no route asks for.
        'throttle' => g2ml_apiGenerateKey($owner, $org, '#429 throttle', $scopes, null), // Limited to one call a minute below.
    ];

    $fixture = ['org' => $org, 'mark' => $mark]; // What the tests need.

    foreach ($keys as $name => $made) // Each key.
    {
        assert_true($made['success'] === true, 'making key ' . $name); // It was made.
        $fixture[$name] = (string) $made['plaintextKey']; // Keep the key itself.

        $perMinute = 100000; // These checks make many calls.

        if ($name === 'throttle') // Except the one that must be limited.
        {
            $perMinute = 1; // One call a minute.
        }

        g2ml_apiurls_test_exec($db, 'UPDATE `tblAPIKeys` SET `perMinuteLimitOverride` = ' . $perMinute . " WHERE `keyName` = '#429 " . $name . "' AND `orgHandle` = '" . $org . "'"); // Set this key's per-minute limit.
    }

    // Earlier test files leave refused sign-ins from this address; they must not count here.
    g2ml_apiurls_test_exec($db, "DELETE FROM `tblAPIRequestLog` WHERE `responseCode` = 401 AND `ipAddress` = '127.0.0.1'"); // Start with no refused sign-ins.

    return $fixture; // Ready.
}

/**
 * Set one system setting and give back what it was.
 *
 * @param  mysqli $db
 * @param  string $settingID
 * @param  string $value
 * @return string
 */
function g2mlOpenapi_setting(mysqli $db, string $settingID, string $value): string
{
    $found = mysqli_query($db, "SELECT `settingValue` FROM `tblSettings` WHERE `settingID` = '" . $settingID . "' AND `settingScope` = 'System'"); // The old value.
    $row   = mysqli_fetch_assoc($found); // One row.

    assert_true(is_array($row), 'setting ' . $settingID . ' is missing'); // It must exist.

    g2ml_apiurls_test_exec($db, "UPDATE `tblSettings` SET `settingValue` = '" . $value . "' WHERE `settingID` = '" . $settingID . "' AND `settingScope` = 'System'"); // The new one.

    return (string) $row['settingValue']; // To put back.
}

test('#429: ping, account and org reply as described', function () use ($db): void // The test runner's case.
{
    $f = g2mlOpenapi_fixture($db); // Keys.

    foreach (['GET ping', 'GET account', 'GET org'] as $operation) // The three reads with no settings.
    {
        $reply = g2mlOpenapi_call($operation, 200, $f['all'], ['query' => ['format' => 'json']]); // Ask for JSON by name too.

        // The request id: the description must give its shape, and the real one must have it.
        $rules = g2mlOas_spec()['components']['schemas']['ResponseMeta']['properties']['requestId']; // What is described.

        assert_true(isset($rules['pattern']), 'ResponseMeta.requestId has no pattern'); // The description gives a shape.

        $pattern = $rules['pattern']; // The described shape.
        assert_same(1, preg_match('/' . $pattern . '/', (string) $reply->meta->requestId), 'meta.requestId shape'); // The real value has it.
    }
});

test('#429: creating, reading, changing, listing and removing links reply as described', function () use ($db): void // The test runner's case.
{
    $f        = g2mlOpenapi_fixture($db); // Keys.
    $examples = g2mlOas_operations()['POST urls']['requestBody']['content']['application/json']['examples']; // The documented bodies.

    // The description's own example must work (with a code nobody has).
    $standard                = $examples['standard']['value']; // As written.
    $standard['custom_code'] = 'oa-' . $f['mark']; // Unused.
    $code                    = g2mlOpenapi_call('POST urls', 201, $f['all'], ['body' => $standard])->data->short_code; // The new link's code.

    g2mlOpenapi_call('POST urls', 409, $f['all'], ['body' => $standard]); // The same code again.
    g2mlOpenapi_call('POST urls', 422, $f['all'], ['body' => []]); // No destination.
    g2mlOpenapi_call('POST urls', 422, $f['all'], ['body' => ['destination_url' => 'ftp://example.com/']]); // Not a web address.
    g2mlOpenapi_call('POST urls', 422, $f['all'], ['body' => ['destination_url' => 'https://example.com/', 'title' => str_repeat('t', 256)]]); // One character too long.
    g2mlOpenapi_call('POST urls', 400, $f['all'], ['body' => '{not json']); // Unreadable body.

    $named = ['body' => ['destination_url' => 'https://example.com/named'], 'headers' => "Idempotency-Key: contract-440\r\n"]; // A create with a name (#440).
    g2mlOpenapi_call('POST urls', 201, $f['all'], $named); // Made.
    g2mlOpenapi_call('POST urls', 201, $f['all'], $named); // Replayed.
    g2mlOpenapi_call('POST urls', 409, $f['all'], ['body' => ['destination_url' => 'https://example.com/other'], 'headers' => $named['headers']]); // The name again, for something else.
    g2mlOpenapi_call('POST urls', 400, $f['all'], ['body' => $named['body'], 'headers' => "Idempotency-Key: two words\r\n"]); // Not a usable name.

    // The CueRCode example, with the integration off and then on.
    $qr                     = $examples['cuercodeQrLink']['value']; // As written.
    $qr['qr_external_uuid'] = sprintf('%s-0000-4000-8000-%012d', substr(md5($f['mark']), 0, 8), 1); // Unused.
    $before                 = g2mlOpenapi_setting($db, 'cuercode.integration_enabled', '0'); // Off.

    try // Put the setting back whatever happens.
    {
        g2mlOpenapi_call('POST urls', 403, $f['all'], ['body' => $qr]); // Refused.
        g2mlOpenapi_setting($db, 'cuercode.integration_enabled', '1'); // On.
        g2mlOpenapi_call('POST urls', 201, $f['all'], ['body' => $qr]); // Made.
        g2mlOpenapi_call('POST urls', 409, $f['all'], ['body' => $qr]); // Already linked: names the link.
    }
    finally // Always runs.
    {
        g2mlOpenapi_setting($db, 'cuercode.integration_enabled', $before); // As it was.
    }

    // Dates on the link, so the replies carry them.
    g2ml_apiurls_test_exec($db, "UPDATE `tblShortURLs` SET `startDate` = '2026-01-01 00:00:00', `endDate` = '2030-01-01 00:00:00' WHERE `shortCode` = '" . $code . "'"); // Set both dates.

    g2mlOpenapi_call('GET urls/{code}', 200, $f['all'], ['code' => $code]); // With a window.
    g2mlOpenapi_call('GET urls/{code}', 200, $f['staff'], ['code' => $code]); // Without one.
    g2mlOpenapi_call('GET urls/{code}', 404, $f['all'], ['code' => 'missing429']); // No such link.

    $update = g2mlOas_operations()['PUT urls/{code}']['requestBody']['content']['application/json']['examples']['default']['value']; // Documented body.
    g2mlOpenapi_call('PUT urls/{code}', 200, $f['all'], ['code' => $code, 'body' => $update]); // The documented change.
    g2mlOpenapi_call('PUT urls/{code}', 400, $f['all'], ['code' => $code, 'body' => '"text"']); // Valid JSON, but not an object.
    g2mlOpenapi_call('PUT urls/{code}', 422, $f['all'], ['code' => $code, 'body' => []]); // Nothing to change.
    g2mlOpenapi_call('PUT urls/{code}', 404, $f['all'], ['code' => 'missing429', 'body' => $update]); // No such link.

    // The list, with every filter, and the edges of "limit".
    g2mlOpenapi_call('GET urls', 200, $f['all'], ['query' => ['limit' => '1']]); // Gives a next page.
    g2mlOpenapi_call('GET urls', 200, $f['all'], ['query' => ['limit' => '0']]); // Means the usual 50.
    g2mlOpenapi_call('GET urls', 200, $f['all'], ['query' => ['limit' => '1000']]); // Cut to 100.
    g2mlOpenapi_call('GET urls', 200, $f['all'], ['query' => ['active' => '1', 'after' => '0', 'tag' => 'campaign-2026']]); // Both filters and a cursor.
    g2mlOpenapi_call('GET urls', 200, $f['all'], ['query' => ['updated_since' => '2020-01-01T00:00:00Z']]); // What changed (#441).
    g2mlOpenapi_call('GET urls', 200, $f['all'], ['query' => ['qr_external_uuid' => '3fa85f64-5717-4562-b3fc-2c963f66afa6']]); // By QR id.
    g2mlOpenapi_call('GET urls', 200, $f['all'], ['query' => ['qr_external_id' => '48213']]); // By QR number.
    g2mlOpenapi_call('GET urls', 422, $f['all'], ['query' => ['updated_since' => 'soon']]); // Not a date.
    g2mlOpenapi_call('PUT urls/{code}', 200, $f['all'], ['code' => $code, 'body' => ['is_active' => true, 'start_date' => '2030-01-01', 'end_date' => null]]); // Switched on, with a date.
    g2ml_apiurls_test_exec($db, "UPDATE `tblShortURLs` SET `isActive` = 0, `staffDisabledAt` = UTC_TIMESTAMP() WHERE `shortCode` = '" . $code . "'"); // Staff block it.
    g2mlOpenapi_call('PUT urls/{code}', 409, $f['all'], ['code' => $code, 'body' => ['is_active' => true]]); // Refused.
    g2ml_apiurls_test_exec($db, "UPDATE `tblShortURLs` SET `staffDisabledAt` = NULL, `isActive` = 1 WHERE `shortCode` = '" . $code . "'"); // As it was.
    g2mlOpenapi_call('GET urls', 422, $f['all'], ['query' => ['limit' => '-1']]); // Below zero is refused.

    g2mlOpenapi_call('DELETE urls/{code}', 200, $f['all'], ['code' => $code]); // Deactivate it.
    g2mlOpenapi_call('DELETE urls/{code}', 404, $f['all'], ['code' => 'missing429']); // No such link.
});

test('#429: a bulk create replies as described', function () use ($db): void // The test runner's case.
{
    $f    = g2mlOpenapi_fixture($db); // Keys.
    $body = g2mlOas_operations()['POST urls/bulk']['requestBody']['content']['application/json']['examples']['default']['value']; // Documented body.

    $body['items'][1]['custom_code'] = 'ob-' . $f['mark']; // Unused.
    $body['items'][]                 = ['destination_url' => '']; // A row that fails.

    $reply = g2mlOpenapi_call('POST urls/bulk', 201, $f['all'], ['body' => $body]); // Send the three rows.

    assert_true($reply->data->results[0]->success === true, 'the documented row works'); // The first row was made.
    assert_true($reply->data->results[2]->success === false, 'the empty row fails'); // The third row was refused.

    // A title one character over the limit: the row fails, the call does not.
    $long = g2mlOpenapi_call('POST urls/bulk', 201, $f['all'], ['body' => ['items' => [['destination_url' => 'https://example.com/', 'title' => str_repeat('t', 256)]]]]); // One row with an over-long title.
    $item = g2mlOas_spec()['components']['schemas']['ShortUrlBulkCreateItem']['properties']['title']; // What is described.

    assert_same('validation_failed', $long->data->results[0]->error_code, 'a 256-character bulk title'); // The name the row carries (#454).
    assert_true(isset($item['maxLength']), 'the bulk item title limit is not described'); // A limit is described.
    assert_same(255, $item['maxLength'], 'the bulk item title limit'); // And it is the column's width.

    g2mlOpenapi_call('POST urls/bulk', 422, $f['all'], ['body' => ['items' => []]]); // An empty list is refused.
    g2mlOpenapi_call('POST urls/bulk', 400, $f['all'], ['body' => '{']); // Unreadable body.

    $named = ['body' => ['items' => [['destination_url' => 'https://example.com/named-bulk']]], 'headers' => "Idempotency-Key: contract-440-bulk\r\n"]; // A bulk create with a name (#440).
    g2mlOpenapi_call('POST urls/bulk', 201, $f['all'], $named); // Made.
    g2mlOpenapi_call('POST urls/bulk', 201, $f['all'], $named); // Replayed.
    g2mlOpenapi_call('POST urls/bulk', 409, $f['all'], ['body' => ['items' => [['destination_url' => 'https://example.com/other']]], 'headers' => $named['headers']]); // The name again, for something else.
});

test('#429: the two analytics routes reply as described', function () use ($db): void // The test runner's case.
{
    $f    = g2mlOpenapi_fixture($db); // Keys.
    $code = 'oc-' . $f['mark']; // A link with clicks.

    g2mlOpenapi_call('POST urls', 201, $f['all'], ['body' => ['destination_url' => 'https://example.com/clicks', 'custom_code' => $code]]); // The link to measure.

    // One click with every dimension filled in, and one day's total.
    g2ml_apiurls_test_exec($db, "INSERT INTO `tblActivityLog` (`logAction`, `logStatus`, `orgHandle`, `shortCode`, `ipAddress`, `browserName`, `osName`, `deviceType`, `scanSource`, `requestReferer`, `countryCode`, `isBot`) " // One logged click.
        . "VALUES ('redirect', 'success', '" . $f['org'] . "', '" . $code . "', '192.0.2.1', 'Firefox', 'Linux', 'desktop', 'qr', 'https://example.org/', 'GB', 0)"); // Its values.

    foreach (['all', 'staff'] as $who) // With a statistics window and without one.
    {
        g2mlOpenapi_call('GET analytics', 200, $f[$who], ['query' => ['limit' => '0']]); // The default limit.
        g2mlOpenapi_call('GET analytics', 200, $f[$who], ['query' => ['from' => '2026-02-28', 'to' => gmdate('Y-m-d\TH:i:s'), 'limit' => '1000']]); // A "T" and a huge limit are accepted.

        foreach (g2ml_analyticsValidDimensions() as $dimension) // Every breakdown.
        {
            g2mlOpenapi_call('GET analytics/{code}', 200, $f[$who], ['code' => $code, 'query' => ['dimension' => $dimension, 'limit' => '0']]); // Zero means the default limit.
        }

        foreach (['week', 'month'] as $bucket) // The other bucket sizes.
        {
            g2mlOpenapi_call('GET analytics/{code}', 200, $f[$who], ['code' => $code, 'query' => ['bucket' => $bucket]]); // This bucket size.
        }

        g2mlOpenapi_call('GET analytics/{code}', 422, $f[$who], ['code' => $code, 'query' => ['from' => '2026-13-45', 'to' => '2030-01-01 00:00:00']]); // No real date (#454).
        g2mlOpenapi_call('GET analytics', 422, $f[$who], ['query' => ['from' => 'yesterday']]); // Not a date at all.
        g2mlOpenapi_call('GET analytics/{code}', 422, $f[$who], ['code' => $code, 'query' => ['bucket' => 'year']]); // Not a bucket size.
    }

    g2mlOpenapi_call('GET analytics/{code}', 404, $f['all'], ['code' => 'missing429']); // No such link.
});

test('#429: erasing a link replies as described (#447)', function () use ($db): void // The test runner's case.
{
    $f    = g2mlOpenapi_fixture($db); // Keys.
    $code = 'od-' . $f['mark']; // A link to erase.
    $body = g2mlOas_operations()['POST erasures/{code}']['requestBody']['content']['application/json']['examples']['default']['value']; // Documented body.

    g2mlOpenapi_call('POST urls', 201, $f['all'], ['body' => ['destination_url' => 'https://example.com/erase', 'custom_code' => $code]]); // The link.
    g2mlOpenapi_call('POST erasures/{code}', 422, $f['all'], ['code' => $code, 'body' => []]); // Not confirmed.
    g2mlOpenapi_call('POST erasures/{code}', 400, $f['all'], ['code' => $code, 'body' => '{']); // Unreadable body.
    g2mlOpenapi_call('POST erasures/{code}', 404, $f['all'], ['code' => 'missing429', 'body' => $body]); // No such link.

    g2ml_apiurls_test_exec($db, "UPDATE `tblShortURLs` SET `isActive` = 0, `staffDisabledAt` = NOW() WHERE `shortCode` = '" . $code . "'"); // Staff block it.
    g2mlOpenapi_call('POST erasures/{code}', 409, $f['all'], ['code' => $code, 'body' => $body]); // Refused.
    g2ml_apiurls_test_exec($db, "UPDATE `tblShortURLs` SET `staffDisabledAt` = NULL, `createdVia` = 'web' WHERE `shortCode` = '" . $code . "'"); // As if made by hand.
    g2mlOpenapi_call('POST erasures/{code}', 403, $f['all'], ['code' => $code, 'body' => $body]); // Refused.
    g2ml_apiurls_test_exec($db, "UPDATE `tblShortURLs` SET `createdVia` = 'api' WHERE `shortCode` = '" . $code . "'"); // As it was.

    $before = g2mlOpenapi_setting($db, 'api.link_erasures_per_day', '0'); // Off.

    try // Put it back whatever happens.
    {
        g2mlOpenapi_call('POST erasures/{code}', 403, $f['all'], ['code' => $code, 'body' => $body]); // Refused.
    }
    finally // Always runs.
    {
        g2mlOpenapi_setting($db, 'api.link_erasures_per_day', $before); // As it was.
    }

    g2mlOpenapi_call('POST erasures/{code}', 200, $f['all'], ['code' => $code, 'body' => $body]); // Erased.
});

test('#429: refusals reply as described, on every operation', function () use ($db): void // The test runner's case.
{
    $f = g2mlOpenapi_fixture($db); // Keys.

    foreach (g2mlOas_operations() as $operation => $described) // Every operation.
    {
        $options = ['code' => 'missing429']; // Only used by paths with a code.

        // Refused sign-ins are counted by address; clear them so this stays 401, not 429.
        g2ml_apiurls_test_exec($db, "DELETE FROM `tblAPIRequestLog` WHERE `responseCode` = 401 AND `ipAddress` = '127.0.0.1'"); // Clear the count of refused sign-ins.

        g2mlOpenapi_call($operation, 401, '', $options); // No key.
        g2mlOpenapi_call($operation, 401, 'g2ml_AAAAAAAA_' . str_repeat('A', 43), $options); // A wrong key.

        if ($described['x-required-scope'] !== null) // A route that needs a permission.
        {
            g2mlOpenapi_call($operation, 403, $f['none'], $options); // A key without it.
        }

        // XML is given when asked for.
        $xml = g2mlOpenapi_send('', explode(' ', $operation)[0], str_replace('{code}', 'x', explode(' ', $operation)[1]), '&format=xml'); // Ask for XML, with no key.

        assert_contains('application/xml', $xml['headers'], $operation . ' ?format=xml'); // XML came back.
    }

    // Clear the refused sign-ins made just above, so nothing is held back.
    g2ml_apiurls_test_exec($db, "DELETE FROM `tblAPIRequestLog` WHERE `responseCode` = 401 AND `ipAddress` = '127.0.0.1'"); // Start the next check clean.

    // Over the per-minute limit.
    g2mlOpenapi_send($f['throttle'], 'GET', 'ping'); // Uses up the one call.

    foreach (array_keys(g2mlOas_operations()) as $operation) // The limit is checked before the route.
    {
        g2mlOpenapi_call($operation, 429, $f['throttle'], ['code' => 'missing429']); // Refused before the route is looked at.
    }

    // The API switched off.
    $before = g2mlOpenapi_setting($db, 'api.public_enabled', '0'); // Switch it off, keeping the old value.

    try // Put it back whatever happens.
    {
        foreach (array_keys(g2mlOas_operations()) as $operation) // Every operation.
        {
            g2mlOpenapi_call($operation, 503, $f['all'], ['code' => 'missing429']); // Refused while off.
        }
    }
    finally // Always runs.
    {
        g2mlOpenapi_setting($db, 'api.public_enabled', $before); // As it was.
    }
});

test('#429: every operation succeeded above, and every described reply field was sent at least once', function (): void // The test runner's case.
{
    $seen      = g2mlOpenapi_seen(); // What the replies carried.
    $described = []; // Every field any reply schema describes.
    $failed    = []; // Operations with no successful call.

    foreach (g2mlOas_operations() as $operation => $rules) // Every operation.
    {
        if (!isset($seen['succeeded ' . $operation])) // Never worked here.
        {
            $failed[] = $operation; // List it.
        }

        foreach ($rules['responses'] as $status => $response) // Each reply it describes.
        {
            $schema     = g2mlOas_resolve($response)['content']['application/json']['schema']; // Its shape.
            $described += g2mlOas_fields($schema, g2mlOpenapi_schemaPath($operation, (int) $status)); // Its fields, however deep.
        }
    }

    assert_same('', implode(', ', $failed), 'operations that never succeeded'); // All of them worked.
    assert_same('', implode(', ', array_keys(array_diff_key($described, $seen))), 'described fields no reply carried'); // Nothing is described and never sent.
});

test('#429: the plan limits in the description and docs/API.md are the ones in the database', function () use ($db): void // The test runner's case.
{
    $yaml  = (string) file_get_contents(g2mlOas_path()); // The description.
    $guide = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/API.md'); // The overview.
    $found = mysqli_query($db, "SELECT `tierName`, `maxAPIRequestsPerDay` FROM `tblSubscriptionTiers` WHERE `tierID` IN ('basic', 'premium', 'enterprise')"); // The shipped plans.
    $count = 0; // Plans checked.

    while ($tier = mysqli_fetch_assoc($found)) // Each plan.
    {
        $row = '| ' . $tier['tierName'] . ' | ' . number_format((int) $tier['maxAPIRequestsPerDay']) . ' |'; // The table row.

        assert_contains($row, $yaml, 'openapi.yaml: ' . $row); // The description has the row.
        assert_contains($row, $guide, 'docs/API.md: ' . $row); // So does the overview.
        $count++; // One more.
    }

    assert_same(3, $count, 'three paid plans'); // All three were found.
});
