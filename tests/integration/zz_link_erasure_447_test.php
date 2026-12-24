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
 * 🧪 Integration tests — erasing a short link through the API (#447, D-170)
 * ============================================================================
 *
 * Real requests are sent to the copy of the site that debug_access_test.php
 * makes. Where a test needs a fault, a limit or two calls at once, the erasure
 * functions are called directly, in this process or in separate ones.
 *
 * The last test removes what migration 064 adds, checks the site still works
 * without it, and puts it back.
 *
 * It borrows helpers from api_v1_urls_test.php, debug_access_test.php and
 * shorturl_lookup_test.php, which sort before it.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #447
 * ============================================================================
 */

declare(strict_types=1);

// Do nothing when the test runner has not given a database connection.
if (!isset($db) || !($db instanceof mysqli)) // No database connection.
{
    return; // Nothing to test against.
}

require_once dirname(__DIR__, 2) . '/web/_functions/data_rights.php'; // What the erasure reuses.
require_once dirname(__DIR__, 2) . '/web/_functions/cron.php'; // The timed job that finishes it.
require_once dirname(__DIR__) . '/install_support.php'; // Splits a SQL file into statements.

/**
 * Send one request to the copy of the site.
 *
 * @param  string     $key
 * @param  string     $method
 * @param  string     $route  The path after /api/v1/.
 * @param  array|null $body   Sent as JSON.
 * @return array{status: int, headers: string, body: array<string, mixed>}
 */
function g2mlErase447_call(string $key, string $method, string $route, ?array $body = null): array
{
    $site = g2mlDebugTest_site(); // The running copy.
    $http = ['method' => $method, 'header' => "Host: localhost\r\nContent-Type: application/json\r\nX-API-Key: " . $key . "\r\n", 'ignore_errors' => true, 'timeout' => 30]; // Keep error replies.

    if ($body !== null) // A request with a body.
    {
        $http['content'] = (string) json_encode($body); // As JSON.
    }

    $stream = fopen('http://127.0.0.1:' . $site['ports']['main'] . '/api/v1/index.php?_apiroute=' . $route, 'r', false, stream_context_create(['http' => $http])); // Send it.
    $meta   = stream_get_meta_data($stream); // The status line and headers.
    $text   = (string) stream_get_contents($stream); // The body.
    fclose($stream); // Finished.

    return ['status' => (int) substr((string) $meta['wrapper_data'][0], 9, 3), 'headers' => implode("\n", $meta['wrapper_data']), 'body' => (array) json_decode($text, true)]; // All three.
}

/**
 * The first row of a query, or null.
 *
 * @param  mysqli $db
 * @param  string $sql
 * @return array<string, mixed>|null
 */
function g2mlErase447_row(mysqli $db, string $sql): ?array
{
    $result = mysqli_query($db, $sql); // Run it.

    assert_true($result instanceof mysqli_result, mysqli_error($db) . ' — ' . $sql); // It worked.

    $row = mysqli_fetch_assoc($result); // One row.

    return $row; // Null when there is none.
}

/**
 * The first value of the first row, as a whole number.
 *
 * @param  mysqli $db
 * @param  string $sql
 * @return int
 */
function g2mlErase447_count(mysqli $db, string $sql): int
{
    $row = g2mlErase447_row($db, $sql); // One row.

    return (int) reset($row); // Its first value.
}

/**
 * Did the database refuse this statement?
 *
 * @param  mysqli $db
 * @param  string $sql
 * @return bool
 */
function g2mlErase447_refused(mysqli $db, string $sql): bool
{
    try // Refusals arrive as exceptions or as false, as the connection is set.
    {
        return mysqli_query($db, $sql) === false; // Refused.
    }
    catch (mysqli_sql_exception $refusal) // Refused.
    {
        return true; // Yes.
    }
}

/**
 * Make, once, two organisations, their keys, and two people of the shared one.
 *
 * @param  mysqli $db
 * @return array<string, mixed>
 */
function g2mlErase447_fixture(mysqli $db): array
{
    static $fixture = null; // Made once.

    if ($fixture !== null) // Already there.
    {
        return $fixture; // Hand it back.
    }

    mysqli_query($db, "SET time_zone = '+00:00'"); // As the application reads and writes times.

    $mark   = substr(bin2hex(random_bytes(6)), 0, 8); // Keeps reruns apart.
    $org    = 'er' . $mark; // The organisation that erases.
    $other  = 'ex' . $mark; // Another one.
    $scopes = ['urls:read', 'urls:write', 'urls:delete', 'analytics:read', 'qr:link', 'urls:erase']; // Everything these calls need.
    $made   = ['mark' => $mark, 'org' => $org, 'otherOrg' => $other]; // What the tests need.

    foreach ([$org, $other] as $handle) // Both organisations.
    {
        g2ml_apiurls_test_exec($db, "INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `tierID`, `isActive`) VALUES ('" . $handle . "', 'Erase test', 'free', 1)"); // Made.
    }

    // Who owns which key: name => [organisation, scopes].
    $owners = [
        'key'      => [$org, $scopes], // May erase.
        'delete'   => [$org, ['urls:delete']], // May only switch off.
        'other'    => [$other, $scopes], // Another organisation's.
        'shared'   => ['[default]', $scopes], // A person with no organisation.
        'sharedB'  => ['[default]', $scopes], // Another such person.
    ];

    foreach ($owners as $name => [$handle, $wanted]) // Each key.
    {
        $userUID = g2ml_apiurls_test_insert_user($db, $handle, 'e447' . $name . '_' . $mark); // Its owner, a global administrator.
        $key     = g2ml_apiGenerateKey($userUID, $handle, '#447 ' . $name . ' ' . $mark, $wanted, null); // The key.

        assert_true($key['success'] === true, 'making key ' . $name . ': ' . json_encode($key)); // It was made.

        $made[$name]          = (string) $key['plaintextKey']; // The key.
        $made[$name . 'UID']  = $userUID; // Who owns it.
        $row                  = g2mlErase447_row($db, "SELECT `apiKeyUID` FROM `tblAPIKeys` WHERE `keyName` = '#447 " . $name . ' ' . $mark . "'"); // Its number.
        $made[$name . 'KeyUID'] = (int) $row['apiKeyUID']; // Kept.

        g2ml_apiurls_test_exec($db, 'UPDATE `tblAPIKeys` SET `perMinuteLimitOverride` = 100000 WHERE `apiKeyUID` = ' . (int) $row['apiKeyUID']); // These tests make many calls.
    }

    g2ml_apiurls_test_exec($db, "DELETE FROM `tblAPIRequestLog` WHERE `responseCode` = 401 AND `ipAddress` = '127.0.0.1'"); // No refused sign-ins from earlier files.

    $fixture = $made; // Keep it.

    return $fixture; // Ready.
}

/**
 * Make a link through the API and give back its code.
 *
 * @param  string               $key
 * @param  string               $code   The custom code to ask for.
 * @param  array<string, mixed> $extra  More body fields.
 * @return string
 */
function g2mlErase447_link(string $key, string $code, array $extra = []): string
{
    $body  = array_merge(['destination_url' => 'https://example.com/secret-' . $code, 'custom_code' => $code, 'title' => 'Title ' . $code], $extra); // What to send.
    $reply = g2mlErase447_call($key, 'POST', 'urls', $body); // Make it.

    assert_same(201, $reply['status'], 'making ' . $code . ' ' . json_encode($reply['body'])); // It was made.

    return (string) $reply['body']['data']['short_code']; // Its code.
}

/**
 * Ask for a link to be erased.
 *
 * @param  string               $key
 * @param  string               $code
 * @param  array<string, mixed> $extra  Body fields besides "confirm".
 * @return array{status: int, headers: string, body: array<string, mixed>}
 */
function g2mlErase447_erase(string $key, string $code, array $extra = []): array
{
    return g2mlErase447_call($key, 'POST', 'erasures/' . $code, array_merge(['confirm' => 'erase'], $extra)); // The call.
}

/**
 * The link's row.
 *
 * @param  mysqli $db
 * @param  string $org
 * @param  string $code
 * @return array<string, mixed>
 */
function g2mlErase447_stored(mysqli $db, string $org, string $code): array
{
    $row = g2mlErase447_row($db, "SELECT * FROM `tblShortURLs` WHERE `orgHandle` = '" . $org . "' AND `shortCode` = '" . $code . "'"); // One link.

    assert_true(is_array($row), 'no row for ' . $code); // It is there.

    return $row; // The row.
}

/**
 * The audit row of an erasure, or null.
 *
 * @param  mysqli $db
 * @param  string $org
 * @param  string $code
 * @return array<string, mixed>|null
 */
function g2mlErase447_audit(mysqli $db, string $org, string $code): ?array
{
    return g2mlErase447_row($db, "SELECT * FROM `tblLinkErasures` WHERE `orgHandle` = '" . $org . "' AND `shortCode` = '" . $code . "'"); // One row or none.
}

/**
 * Write one click row into the activity log, with every detail filled in.
 *
 * @param  mysqli $db
 * @param  string $org
 * @param  string $code
 * @param  int    $howMany
 * @return void
 */
function g2mlErase447_click(mysqli $db, string $org, string $code, int $howMany = 1): void
{
    $values = "('redirect', 'success', '" . $org . "', '" . $code . "', 'https://example.com/secret-" . $code . "', '/" . $code . "?who=me', 'https://ref.example/', '192.0.2.7', 'Agent/1', 'Firefox', '1', 'Linux', '6', 'desktop', 'GB', 'ENG', 'Leeds', 'qr', 447, '{\"a\":\"b\"}')"; // One click.

    g2ml_apiurls_test_exec($db, 'INSERT INTO `tblActivityLog` (`logAction`, `logStatus`, `orgHandle`, `shortCode`, `destinationURL`, `requestPath`, `requestReferer`, `ipAddress`, `requestUserAgent`, `browserName`, `browserVersion`, `osName`, `osVersion`, `deviceType`, `countryCode`, `regionCode`, `cityName`, `scanSource`, `qrCodeExternalID`, `logData`) VALUES ' . implode(', ', array_fill(0, $howMany, $values))); // Written.
}

/**
 * How many activity rows of a link still hold the destination or the visitor.
 *
 * @param  mysqli $db
 * @param  string $org
 * @param  string $code
 * @return int
 */
function g2mlErase447_dirty(mysqli $db, string $org, string $code): int
{
    return g2mlErase447_count($db, "SELECT COUNT(*) FROM `tblActivityLog` WHERE `orgHandle` = '" . $org . "' AND `shortCode` = '" . $code . "' AND `logAction` <> 'link_erased' AND (`destinationURL` IS NOT NULL OR `requestPath` IS NOT NULL OR `requestReferer` IS NOT NULL OR `ipAddress` <> '0.0.0.0' OR `requestUserAgent` IS NOT NULL OR `cityName` IS NOT NULL OR `regionCode` IS NOT NULL OR `logData` IS NOT NULL OR `qrCodeExternalID` IS NOT NULL)"); // Rows still to clean.
}

/**
 * Make an erasure, and its link's history, look eleven minutes old, so the
 * last clearing pass may run.
 *
 * @param  mysqli $db
 * @param  string $org
 * @param  string $code
 * @return int             The erasure's number.
 */
function g2mlErase447_age(mysqli $db, string $org, string $code): int
{
    g2ml_apiurls_test_exec($db, "UPDATE `tblLinkErasures` SET `erasedAt` = DATE_SUB(`erasedAt`, INTERVAL 11 MINUTE) WHERE `orgHandle` = '" . $org . "' AND `shortCode` = '" . $code . "'"); // Older.
    g2ml_apiurls_test_exec($db, "UPDATE `tblActivityLog` SET `createdAt` = DATE_SUB(`createdAt`, INTERVAL 11 MINUTE) WHERE `orgHandle` = '" . $org . "' AND `shortCode` = '" . $code . "'"); // And its history.

    return (int) g2mlErase447_audit($db, $org, $code)['erasureUID']; // Its number.
}

/**
 * Run PHP in a separate process, with the erasure functions loaded and the
 * test database set up.
 *
 * @param  string $code     PHP statements.
 * @param  string $channel  Which copy of the site it is.
 * @return resource[]       [the process, its output pipe].
 */
function g2mlErase447_start(string $code, string $channel = 'live'): array
{
    $functions = var_export(dirname(__DIR__, 2) . '/web/_functions', true); // The library folder.
    $api       = var_export(dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/api/v1/handlers', true); // The handlers.

    $script  = "<?php\n"; // The child's whole program.
    $script .= "define('G2ML_COPY_CHANNEL', " . var_export($channel, true) . ");\n"; // Which copy.

    foreach (['DB_HOST' => DB_HOST, 'DB_PORT' => DB_PORT, 'DB_USER' => DB_USER, 'DB_PASS' => DB_PASS, 'DB_NAME' => DB_NAME, 'DB_CHARSET' => DB_CHARSET] as $name => $value) // The same database.
    {
        $script .= "define('" . $name . "', " . var_export($value, true) . ");\n"; // Set it.
    }

    foreach (['db_connect', 'db_query', 'security', 'settings', 'activity_logger', 'api_response', 'api_auth', 'link_erasure'] as $file) // What the calls need.
    {
        $script .= 'require_once ' . $functions . " . '/" . $file . ".php';\n"; // Load it.
    }

    $script .= 'require_once ' . $api . " . '/erasures.php';\n"; // The handler.
    $script .= "loadSettingsCache();\n"; // As page_init.php does.
    $script .= $code; // What to do.

    $path = tempnam(sys_get_temp_dir(), 'g2ml447_'); // A new file.
    file_put_contents($path, $script); // Written.

    $process = proc_open([PHP_BINARY, $path], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes); // Start it.

    return [$process, $pipes[1], $path]; // To be read by g2mlErase447_finish().
}

/**
 * Wait for a process started above and give back what it printed.
 *
 * @param  array<int, mixed> $started
 * @return string
 */
function g2mlErase447_finish(array $started): string
{
    $output = (string) stream_get_contents($started[1]); // Everything it said.
    fclose($started[1]); // Done.
    proc_close($started[0]); // Ended.
    unlink($started[2]); // Tidy.

    return $output; // Its words.
}

/**
 * Set the daily erasure cap.
 *
 * @param  mysqli $db
 * @param  int    $cap
 * @return void
 */
function g2mlErase447_cap(mysqli $db, int $cap): void
{
    g2ml_apiurls_test_exec($db, "UPDATE `tblSettings` SET `settingValue` = '" . $cap . "' WHERE `settingID` = 'api.link_erasures_per_day' AND `settingScope` = 'System'"); // The new cap.
    assert_same(1, g2mlErase447_count($db, "SELECT COUNT(*) FROM `tblSettings` WHERE `settingID` = 'api.link_erasures_per_day' AND `settingValue` = '" . $cap . "'"), 'the cap setting is missing'); // It exists.
}

test('#447: erasing empties the link, removes what hangs off it, and records who asked without what was erased', function () use ($db): void // The test runner's case.
{
    $f    = g2mlErase447_fixture($db); // Keys.
    $code = g2mlErase447_link($f['key'], 'e1' . $f['mark'], ['tags' => 'e447-' . $f['mark']]); // A link with a title and a tag.

    g2ml_apiurls_test_exec($db, "UPDATE `tblShortURLs` SET `urlNotes` = 'private note', `utmSource` = 's', `utmMedium` = 'm', `utmCampaign` = 'c', `utmTerm` = 't', `utmContent` = 'o', `categoryID` = 'cat', `startDate` = '2026-01-01', `endDate` = '2030-01-01', `lastClickAt` = NOW(), `keptByDeletionRequestUID` = 9 WHERE `shortCode` = '" . $code . "'"); // Fill the rest.

    $uid = (int) g2mlErase447_stored($db, $f['org'], $code)['urlUID']; // Its row number.

    g2ml_apiurls_test_exec($db, "INSERT INTO `tblShortURLSchedules` (`urlUID`, `destinationURL`, `scheduleRules`) VALUES (" . $uid . ", 'https://example.com/s', '{}')"); // A schedule.
    g2ml_apiurls_test_exec($db, "INSERT INTO `tblShortURLDeviceRedirects` (`urlUID`, `deviceType`, `destinationURL`) VALUES (" . $uid . ", 'iphone', 'https://example.com/d')"); // A device rule.
    g2ml_apiurls_test_exec($db, "INSERT INTO `tblShortURLGeoRedirects` (`urlUID`, `geoCode`, `destinationURL`) VALUES (" . $uid . ", 'GB', 'https://example.com/g')"); // A country rule.
    g2ml_apiurls_test_exec($db, "INSERT INTO `tblShortURLAgeGates` (`urlUID`, `customMessage`) VALUES (" . $uid . ", 'words')"); // An age check.
    g2ml_apiurls_test_exec($db, "INSERT INTO `tblLinksPages` (`orgHandle`, `slug`, `pageTitle`) VALUES ('" . $f['org'] . "', 'p" . $f['mark'] . "', 'Page')"); // A links page.
    g2ml_apiurls_test_exec($db, "INSERT INTO `tblLinksPageItems` (`pageUID`, `urlUID`, `itemTitle`, `itemURL`) VALUES (" . (int) mysqli_insert_id($db) . ", " . $uid . ", 'Item', 'https://example.com/i')"); // The link on it.

    $reply = g2mlErase447_erase($f['key'], $code, ['reference' => 'ticket-447']); // Erase it.

    assert_same(200, $reply['status'], (string) json_encode($reply['body'])); // Done.
    assert_same($code, $reply['body']['data']['short_code']); // Which link.
    assert_true($reply['body']['data']['erased'] === true); // Erased.
    assert_true($reply['body']['data']['history_erased'] === false, 'history cannot be finished within ten minutes'); // Still to finish.
    assert_true(preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string) $reply['body']['data']['erased_at']) === 1, 'erased_at'); // A time.

    $row = g2mlErase447_stored($db, $f['org'], $code); // The row that stays.

    foreach (['destinationURL', 'redirectAlias', 'title', 'urlNotes', 'categoryID', 'createdByUserUID', 'utmSource', 'utmMedium', 'utmCampaign', 'utmTerm', 'utmContent', 'qrCodeExternalID', 'qrCodeExternalUUID', 'qrCodeLinkedAt', 'startDate', 'endDate', 'lastClickAt', 'keptByDeletionRequestUID'] as $column) // Every content column.
    {
        assert_same(null, $row[$column], $column . ' was not emptied'); // Empty.
    }

    assert_same(0, (int) $row['isActive']); // Off.
    assert_same($reply['body']['data']['erased_at'], $row['erasedAt']); // Marked.
    assert_same($code, $row['shortCode']); // The code is kept.
    assert_same($code, $row['sharedShortCode']); // Also on the shared codes.
    assert_same('api', $row['createdVia']); // How it was made.
    assert_same($f['keyKeyUID'], (int) $row['createdViaAPIKeyUID']); // With which key.

    foreach (['tblShortURLTags', 'tblShortURLSchedules', 'tblShortURLDeviceRedirects', 'tblShortURLGeoRedirects', 'tblShortURLAgeGates', 'tblLinksPageItems'] as $table) // What hung off it.
    {
        assert_same(0, g2mlErase447_count($db, 'SELECT COUNT(*) FROM `' . $table . '` WHERE `urlUID` = ' . $uid), $table . ' still has rows'); // Gone.
    }

    $audit = g2mlErase447_audit($db, $f['org'], $code); // The record.

    assert_true(is_array($audit), 'no audit row'); // Written.
    assert_same($uid, (int) $audit['urlUID']); // Which link.
    assert_same($f['keyKeyUID'], (int) $audit['apiKeyUID']); // Which key.
    assert_same($f['keyUID'], (int) $audit['keyOwnerUserUID']); // Whose key.
    assert_same('ticket-447', $audit['requestReference']); // Their reference.
    assert_true($audit['requestId'] !== '' && $audit['requestId'] !== null); // The reply's request id.
    assert_same(['erasureUID', 'urlUID', 'orgHandle', 'shortCode', 'apiKeyUID', 'keyOwnerUserUID', 'requestReference', 'requestId', 'erasedAt', 'historyErasedAt', 'lastAttemptAt', 'attempts'], array_keys($audit)); // No destination, title or address column.
    assert_true(!str_contains((string) json_encode($audit), 'secret') && !str_contains((string) json_encode($audit), 'Title'), 'the audit row holds what was erased'); // None of it.

    $logged = g2mlErase447_row($db, "SELECT * FROM `tblActivityLog` WHERE `logAction` = 'link_erased' AND `shortCode` = '" . $code . "'"); // The activity record.

    assert_true(is_array($logged), 'no link_erased record'); // Written.
    assert_same(null, $logged['destinationURL']); // Without the destination.
});

test('#447: an erased link is "not found" when followed, through the shared codes, its own domain and an alias', function () use ($db): void // The test runner's case.
{
    $f = g2mlErase447_fixture($db); // Keys.

    $shared = g2mlErase447_link($f['key'], 'e2' . $f['mark']); // On the shared codes.

    g2ml_apiurls_test_exec($db, "INSERT INTO `tblShortURLs` (`orgHandle`, `shortCode`, `sharedShortCode`, `destinationType`, `redirectAlias`) VALUES ('" . $f['org'] . "', 'al" . $f['mark'] . "', 'al" . $f['mark'] . "', 'alias', '" . $shared . "')"); // A link that chains to it.

    assert_same('success', g2ml_test_lookup($db, 'g2my.link', $shared)['status']); // Works before.
    assert_same('success', g2ml_test_lookup($db, 'g2my.link', 'al' . $f['mark'])['status']); // So does the alias.
    assert_same(200, g2mlErase447_erase($f['key'], $shared)['status']); // Erase.
    assert_same('not_found', g2ml_test_lookup($db, 'g2my.link', $shared)['status'], 'the shared code'); // Gone.
    assert_same('not_found', g2ml_test_lookup($db, 'g2my.link', 'al' . $f['mark'])['status'], 'through an alias'); // Gone.

    $domain = 'x' . $f['mark'] . '.example'; // The other organisation's own address.

    g2ml_apiurls_test_exec($db, "INSERT INTO `tblOrgShortDomains` (`orgHandle`, `shortDomain`, `isDefault`, `isActive`, `verificationStatus`) VALUES ('" . $f['otherOrg'] . "', '" . $domain . "', 1, 1, 'verified')"); // Verified.

    $own = g2mlErase447_link($f['other'], 'e3' . $f['mark']); // A link on that domain.

    assert_same('success', g2ml_test_lookup($db, $domain, $own)['status']); // Works before.
    assert_same(200, g2mlErase447_erase($f['other'], $own)['status']); // Erase.
    assert_same('not_found', g2ml_test_lookup($db, $domain, $own)['status'], 'the own domain'); // Gone.

    g2ml_apiurls_test_exec($db, "DELETE FROM `tblOrgShortDomains` WHERE `shortDomain` = '" . $domain . "'"); // Leave the organisation as it was.
});

test('#447: an erased code is never used again, and the row cannot be filled in again', function () use ($db): void // The test runner's case.
{
    $f    = g2mlErase447_fixture($db); // Keys.
    $code = 'e1' . $f['mark']; // Erased above.

    foreach (['key', 'other'] as $who) // Its own organisation and another.
    {
        $reply = g2mlErase447_call($f[$who], 'POST', 'urls', ['destination_url' => 'https://example.com/again', 'custom_code' => $code]); // Ask for the code.

        assert_same(409, $reply['status'], $who); // Taken.
    }

    assert_true(g2mlErase447_refused($db, "INSERT INTO `tblShortURLs` (`orgHandle`, `shortCode`) VALUES ('" . $f['org'] . "', '" . $code . "')"), 'a raw insert took the code'); // The database refuses.

    foreach (["`destinationURL` = 'https://example.com/back'", '`isActive` = 1', "`title` = 'back'", "`redirectAlias` = 'x'", "`urlNotes` = 'x'", "`utmSource` = 'x'", "`qrCodeExternalID` = 1"] as $change) // Ways to bring it back.
    {
        assert_true(g2mlErase447_refused($db, "UPDATE `tblShortURLs` SET " . $change . " WHERE `orgHandle` = '" . $f['org'] . "' AND `shortCode` = '" . $code . "'"), $change . ' was allowed'); // The CHECK refuses.
    }
});

test('#447: every other route treats an erased link as not there', function () use ($db): void // The test runner's case.
{
    $f    = g2mlErase447_fixture($db); // Keys.
    $code = 'e1' . $f['mark']; // Erased above.

    foreach ([['GET', 'urls/', null], ['PUT', 'urls/', ['destination_url' => 'https://example.com/back']], ['PUT', 'urls/', ['title' => 'back', 'tags' => 'x']], ['DELETE', 'urls/', null], ['GET', 'analytics/', null]] as [$method, $route, $body]) // Each way in.
    {
        $reply = g2mlErase447_call($f['key'], $method, $route . $code, $body); // Aimed at it.

        assert_same(404, $reply['status'], $method . ' ' . $route . ' ' . json_encode($reply['body'])); // Not there.
        assert_same('link_not_found', $reply['body']['error']['error_code']); // The same name as ever.
    }

    $list = g2mlErase447_call($f['key'], 'GET', 'urls'); // The list.

    assert_true(!in_array($code, array_column($list['body']['data']['items'], 'short_code'), true), 'it was listed'); // Not listed.

    require_once dirname(__DIR__, 2) . '/web/Go2My.Link/_functions/staff_links.php'; // The staff screen's functions.

    assert_same(null, g2ml_findLinkForInfo($code, ''), 'the information page found it'); // Not found.

    $links = g2ml_staffFindLinks($code); // Staff search still finds the code.
    $link  = $links['links'][0]; // The one.

    assert_same('erased', g2ml_staffLinkStatus($link)); // And says what happened.

    foreach (['off', 'unblock'] as $change) // Neither button does anything.
    {
        $done = g2ml_staffSetLinkState((int) $link['urlUID'], $change, (int) $f['keyUID']); // Try it.

        assert_false($done['success']); // Refused.
        assert_same('erased', $done['errorCode']); // Why.
    }

    assert_same(null, g2mlErase447_stored($db, $f['org'], $code)['staffDisabledAt']); // Untouched.
});

test('#447: asking again gives the same answer, writes no second record and uses none of the cap', function () use ($db): void // The test runner's case.
{
    $f     = g2mlErase447_fixture($db); // Keys.
    $code  = 'e1' . $f['mark']; // Erased above.
    $first = g2mlErase447_audit($db, $f['org'], $code); // The record.
    $reply = g2mlErase447_erase($f['key'], $code); // Again.

    assert_same(200, $reply['status']); // Fine.
    assert_same($first['erasedAt'], $reply['body']['data']['erased_at']); // The same time.
    assert_same(1, g2mlErase447_count($db, "SELECT COUNT(*) FROM `tblLinkErasures` WHERE `shortCode` = '" . $code . "'")); // One record.

    g2mlErase447_cap($db, 1); // Already used up.

    try // Put the cap back whatever happens.
    {
        assert_same(200, g2mlErase447_erase($f['key'], $code)['status'], 'a repeat at the cap'); // Still answered.
    }
    finally // Always runs.
    {
        g2mlErase447_cap($db, 500); // As shipped.
    }
});

test('#447: only a key with urls:erase may erase, and only its own organisation\'s links', function () use ($db): void // The test runner's case.
{
    $f    = g2mlErase447_fixture($db); // Keys.
    $code = g2mlErase447_link($f['key'], 'e4' . $f['mark']); // A link.

    $reply = g2mlErase447_erase($f['delete'], $code); // urls:delete is not enough.

    assert_same(403, $reply['status']); // Refused.
    assert_same('scope_missing', $reply['body']['error']['error_code']); // Why.

    $theirs  = g2mlErase447_erase($f['other'], $code); // Another organisation.
    $unknown = g2mlErase447_erase($f['other'], 'nothing' . $f['mark']); // A code nobody has.

    assert_same(404, $theirs['status']); // As if it did not exist.
    assert_same($unknown['body']['error'], $theirs['body']['error'], 'the two answers differ'); // No way to tell them apart.
    assert_same('link_not_found', $theirs['body']['error']['error_code']); // The usual name.
    assert_true(g2mlErase447_stored($db, $f['org'], $code)['destinationURL'] !== null, 'the link was erased'); // Untouched.

    $shared = g2mlErase447_link($f['shared'], 'e5' . $f['mark']); // A link of a person with no organisation.

    assert_same(404, g2mlErase447_erase($f['sharedB'], $shared)['status'], 'another person of the shared organisation'); // Not theirs.
    assert_true(g2mlErase447_stored($db, '[default]', $shared)['destinationURL'] !== null); // Untouched.
    assert_same(200, g2mlErase447_erase($f['shared'], $shared)['status'], 'their own'); // Their own works.
    assert_same(404, g2mlErase447_erase($f['sharedB'], $shared)['status'], 'another person, after'); // The record is not theirs either.
    assert_same(200, g2mlErase447_erase($f['shared'], $shared)['status'], 'their own again'); // The repeat still answers.
    assert_same(200, g2mlErase447_erase($f['key'], $code)['status']); // And the organisation's own key.
});

test('#447: links not made through the API, blocked by staff, or with another QR code are refused', function () use ($db): void // The test runner's case.
{
    $f = g2mlErase447_fixture($db); // Keys.

    foreach (['web', 'import', 'admin'] as $index => $how) // Made by people, not by apps.
    {
        $code = g2mlErase447_link($f['key'], 'w' . $index . $f['mark']); // Made, then relabelled.

        g2ml_apiurls_test_exec($db, "UPDATE `tblShortURLs` SET `createdVia` = '" . $how . "' WHERE `shortCode` = '" . $code . "'"); // As if made that way.

        $reply = g2mlErase447_erase($f['key'], $code); // Try.

        assert_same(403, $reply['status'], $how); // Refused.
        assert_same('link_not_erasable', $reply['body']['error']['error_code'], $how); // Why.
        assert_true(g2mlErase447_stored($db, $f['org'], $code)['destinationURL'] !== null, $how . ' was erased'); // Untouched.
        assert_same(null, g2mlErase447_audit($db, $f['org'], $code)); // Nothing recorded.
    }

    $blocked = g2mlErase447_link($f['key'], 'b1' . $f['mark']); // A link staff will block.

    g2ml_apiurls_test_exec($db, "UPDATE `tblShortURLs` SET `isActive` = 0, `staffDisabledAt` = NOW() WHERE `shortCode` = '" . $blocked . "'"); // Blocked.

    $reply = g2mlErase447_erase($f['key'], $blocked); // Try.

    assert_same(409, $reply['status']); // Refused.
    assert_same('link_blocked_by_staff', $reply['body']['error']['error_code']); // Why.
    assert_true(g2mlErase447_stored($db, $f['org'], $blocked)['destinationURL'] !== null); // The evidence is kept.

    g2ml_apiurls_test_exec($db, "UPDATE `tblShortURLs` SET `staffDisabledAt` = NULL WHERE `shortCode` = '" . $blocked . "'"); // Staff lift the block.

    assert_same(200, g2mlErase447_erase($f['key'], $blocked)['status']); // Now it goes.

    $qr   = g2mlErase447_link($f['key'], 'q1' . $f['mark']); // A link with a QR code.
    $uuid = sprintf('%s-0000-4000-8000-000000000447', substr(md5($f['mark']), 0, 8)); // Its id.

    g2ml_apiurls_test_exec($db, "UPDATE `tblShortURLs` SET `createdVia` = 'cuercode', `qrCodeExternalID` = 447, `qrCodeExternalUUID` = '" . $uuid . "' WHERE `shortCode` = '" . $qr . "'"); // As CueRCode would.

    foreach ([[], ['qr_external_uuid' => '00000000-0000-4000-8000-000000000000']] as $extra) // None, and the wrong one.
    {
        $reply = g2mlErase447_erase($f['key'], $qr, $extra); // Try.

        assert_same(409, $reply['status']); // Refused.
        assert_same('qr_uuid_mismatch', $reply['body']['error']['error_code']); // Why.
    }

    assert_true(g2mlErase447_stored($db, $f['org'], $qr)['destinationURL'] !== null); // Untouched.
    assert_same(200, g2mlErase447_erase($f['key'], $qr, ['qr_external_uuid' => strtoupper($uuid)])['status'], 'the right id, in capitals'); // Accepted.
});

test('#447: the request must say "erase", and the reference must be a plain token', function () use ($db): void // The test runner's case.
{
    $f    = g2mlErase447_fixture($db); // Keys.
    $code = g2mlErase447_link($f['key'], 'v1' . $f['mark']); // A link.

    $bad = [ // Body => the field at fault.
        [[], 'confirm'],
        [['confirm' => 'yes'], 'confirm'],
        [['confirm' => true], 'confirm'],
        [['confirm' => 'erase', 'reference' => 'a b'], 'reference'],
        [['confirm' => 'erase', 'reference' => 'someone@example.com'], 'reference'],
        [['confirm' => 'erase', 'reference' => str_repeat('r', 65)], 'reference'],
        [['confirm' => 'erase', 'reference' => "ok\n"], 'reference'],
        [['confirm' => 'erase', 'reference' => 7], 'reference'],
        [['confirm' => 'erase', 'qr_external_uuid' => 7], 'qr_external_uuid'],
    ];

    foreach ($bad as [$body, $field]) // Each one.
    {
        $reply = g2mlErase447_call($f['key'], 'POST', 'erasures/' . $code, $body); // Send it.

        assert_same(422, $reply['status'], (string) json_encode($body)); // Refused.
        assert_same('validation_failed', $reply['body']['error']['error_code']); // The usual name.
        assert_same($field, $reply['body']['error']['field'], (string) json_encode($body)); // Which field.
    }

    assert_true(g2mlErase447_stored($db, $f['org'], $code)['destinationURL'] !== null, 'it was erased'); // Untouched.
});

test('#447: the daily cap gives 429 with Retry-After, and 0 switches erasing off', function () use ($db): void // The test runner's case.
{
    $f     = g2mlErase447_fixture($db); // Keys.
    $code  = 'v1' . $f['mark']; // Made above.
    $used  = g2mlErase447_count($db, "SELECT COUNT(*) FROM `tblLinkErasures` WHERE `orgHandle` = '" . $f['org'] . "' AND `erasedAt` > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)"); // So far today.
    $later = g2mlErase447_link($f['key'], 'c1' . $f['mark']); // A second link.

    try // Put the cap back whatever happens.
    {
        g2mlErase447_cap($db, $used + 1); // Room for one more.

        assert_same(200, g2mlErase447_erase($f['key'], $code)['status']); // The last one.

        $reply = g2mlErase447_erase($f['key'], $later); // One too many.

        assert_same(429, $reply['status']); // Refused.
        assert_same('erase_limit_daily', $reply['body']['error']['error_code']); // Why.
        assert_same(1, preg_match('/^Retry-After: (\d+)\r?$/mi', $reply['headers'], $found), $reply['headers']); // How long to wait.
        assert_true((int) $found[1] > 60 && (int) $found[1] <= 86400, 'Retry-After ' . $found[1]); // Until the oldest one is a day old.
        assert_true(g2mlErase447_stored($db, $f['org'], $later)['destinationURL'] !== null); // Untouched.

        g2mlErase447_cap($db, 0); // Off.

        $reply = g2mlErase447_erase($f['key'], $later); // Try.

        assert_same(403, $reply['status']); // Refused.
        assert_same('erasing_disabled', $reply['body']['error']['error_code']); // Why.
    }
    finally // Always runs.
    {
        g2mlErase447_cap($db, 500); // As shipped.
    }
});

test('#447: a paused key is still refused', function () use ($db): void // The test runner's case.
{
    $f    = g2mlErase447_fixture($db); // Keys.
    $code = 'c1' . $f['mark']; // Still there.

    g2ml_apiurls_test_exec($db, 'UPDATE `tblUsers` SET `forcePasswordReset` = 1 WHERE `userUID` = ' . (int) $f['keyUID']); // The owner must set a new password.

    try // Put it back whatever happens.
    {
        $reply = g2mlErase447_erase($f['key'], $code); // Try.

        assert_same(401, $reply['status']); // Refused.
        assert_same('key_paused_password_reset', $reply['body']['error']['error_code']); // Why.
    }
    finally // Always runs.
    {
        g2ml_apiurls_test_exec($db, 'UPDATE `tblUsers` SET `forcePasswordReset` = 0 WHERE `userUID` = ' . (int) $f['keyUID']); // As it was.
        g2ml_apiurls_test_exec($db, "DELETE FROM `tblAPIRequestLog` WHERE `responseCode` = 401 AND `ipAddress` = '127.0.0.1'"); // And forget the refusal.
    }
});

test('#447: a fault part of the way leaves the link as it was, with no record', function () use ($db): void // The test runner's case.
{
    $f    = g2mlErase447_fixture($db); // Keys.
    $code = 'c1' . $f['mark']; // Still there.
    $uid  = (int) g2mlErase447_stored($db, $f['org'], $code)['urlUID']; // Its row number.

    g2ml_apiurls_test_exec($db, "INSERT INTO `tblShortURLSchedules` (`urlUID`, `destinationURL`, `scheduleRules`) VALUES (" . $uid . ", 'https://example.com/s', '{}')"); // Something to remove.
    g2ml_apiurls_test_exec($db, "CREATE TRIGGER `g2ml_test_447` BEFORE DELETE ON `tblShortURLSchedules` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced fault'"); // Removing it fails.

    try // Remove the trigger whatever happens.
    {
        $reply = g2mlErase447_erase($f['key'], $code); // Try.

        assert_same(503, $reply['status']); // "Try again".
        assert_same('service_unavailable', $reply['body']['error']['error_code']); // The usual name.
        assert_contains('Retry-After:', $reply['headers']); // With a wait.
    }
    finally // Always runs.
    {
        g2ml_apiurls_test_exec($db, 'DROP TRIGGER `g2ml_test_447`'); // Gone.
    }

    $row = g2mlErase447_stored($db, $f['org'], $code); // The row.

    assert_same('https://example.com/secret-' . $code, $row['destinationURL']); // As it was.
    assert_same(null, $row['erasedAt']); // Not marked.
    assert_same(null, g2mlErase447_audit($db, $f['org'], $code)); // Nothing recorded.
});

test('#447: while another erasure holds the organisation\'s lock, nothing is erased', function () use ($db): void // The test runner's case.
{
    $f    = g2mlErase447_fixture($db); // Keys.
    $code = 'c1' . $f['mark']; // Still there.
    $name = "CONCAT('g2ml_erase_', LEFT(SHA2(CONCAT(DATABASE(), '|', '" . $f['org'] . "'), 256), 40))"; // The lock's name.

    assert_same(1, g2mlErase447_count($db, 'SELECT GET_LOCK(' . $name . ', 0)')); // Hold it here.

    try // Let go whatever happens.
    {
        $reply = g2mlErase447_erase($f['key'], $code); // Try.

        assert_same(503, $reply['status']); // "Try again".
        assert_true(g2mlErase447_stored($db, $f['org'], $code)['destinationURL'] !== null); // Untouched.
    }
    finally // Always runs.
    {
        mysqli_query($db, 'SELECT RELEASE_LOCK(' . $name . ')'); // Free.
    }
});

test('#447: calls made at the same moment cannot pass the cap', function () use ($db): void // The test runner's case.
{
    $f     = g2mlErase447_fixture($db); // Keys.
    $codes = []; // Four links.

    foreach ([1, 2, 3, 4] as $number) // Each one.
    {
        $codes[] = g2mlErase447_link($f['other'], 'r' . $number . $f['mark']); // Made.
    }

    $used = g2mlErase447_count($db, "SELECT COUNT(*) FROM `tblLinkErasures` WHERE `orgHandle` = '" . $f['otherOrg'] . "' AND `erasedAt` > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)"); // So far today.

    g2mlErase447_cap($db, $used + 1); // Room for one.

    try // Put the cap back whatever happens.
    {
        $running = []; // The processes.

        foreach ($codes as $code) // Start them all.
        {
            $running[] = g2mlErase447_start('$r = g2ml_linkErase(' . var_export($code, true) . ', ' . var_export($f['otherOrg'], true) . ', ' . (int) $f['otherUID'] . ', ' . (int) $f['otherKeyUID'] . ", null, null, 'race'); echo \$r['outcome'];"); // One erasure.
        }

        $outcomes = array_map('g2mlErase447_finish', $running); // What each said.

        sort($outcomes); // A steady order.

        assert_same('erased,limit,limit,limit', implode(',', $outcomes)); // Exactly one.
        assert_same($used + 1, g2mlErase447_count($db, "SELECT COUNT(*) FROM `tblLinkErasures` WHERE `orgHandle` = '" . $f['otherOrg'] . "'")); // One record more.
    }
    finally // Always runs.
    {
        g2mlErase447_cap($db, 500); // As shipped.
    }
});

test('#447: a test site refuses to erase, because it shares the live database', function () use ($db): void // The test runner's case.
{
    $f    = g2mlErase447_fixture($db); // Keys.
    $code = 'c1' . $f['mark']; // Still there.
    $call = 'try { g2ml_apiHandleLinkErase(["orgHandle" => ' . var_export($f['org'], true) . ', "userUID" => ' . (int) $f['keyUID'] . ', "apiKeyUID" => ' . (int) $f['keyKeyUID'] . '], ["requestId" => "t", "routeParams" => ["code" => ' . var_export($code, true) . '], "body" => ["confirm" => "erase"]]); echo "erased"; } catch (G2mlApiHandlerException $e) { echo $e->getHttpStatusCode() . " " . $e->getErrorCode(); }'; // The handler alone.

    foreach (['alpha', 'beta', 'rc'] as $channel) // Every kind of test copy.
    {
        assert_same('403 not_on_test_site', g2mlErase447_finish(g2mlErase447_start($call, $channel)), $channel); // Refused.
    }

    assert_true(g2mlErase447_stored($db, $f['org'], $code)['destinationURL'] !== null); // Untouched.
});

test('#447: the history is cleared afterwards, finished by the timed job when it fails, and counts are kept', function () use ($db): void // The test runner's case.
{
    $f    = g2mlErase447_fixture($db); // Keys.
    $code = g2mlErase447_link($f['key'], 'h1' . $f['mark']); // A link with a history.
    $same = g2mlErase447_link($f['other'], 'ho' . $f['mark']); // Another organisation's link.

    g2ml_apiurls_test_exec($db, "UPDATE `tblShortURLs` SET `sharedShortCode` = NULL, `shortCode` = '" . $code . "' WHERE `shortCode` = '" . $same . "'"); // The same code there.
    g2mlErase447_click($db, $f['org'], $code, 3); // Three clicks.
    g2mlErase447_click($db, $f['otherOrg'], $code); // One of theirs.
    g2ml_apiurls_test_exec($db, "INSERT INTO `tblActivityLog` (`logAction`, `orgHandle`, `shortCode`, `userUID`, `ipAddress`) VALUES ('staff_link_unblocked', '" . $f['org'] . "', '" . $code . "', " . (int) $f['keyUID'] . ", '192.0.2.9')"); // A staff record.
    g2ml_apiurls_test_exec($db, "INSERT INTO `tblDailyClickCounts` (`orgHandle`, `shortCode`, `statDate`, `unloggedClicks`) VALUES ('" . $f['org'] . "', '" . $code . "', CURRENT_DATE, 5)"); // A day's total.
    g2ml_apiurls_test_exec($db, "CREATE TRIGGER `g2ml_test_447` BEFORE UPDATE ON `tblActivityLog` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'forced fault'"); // Clearing fails.

    try // Remove the trigger whatever happens.
    {
        $reply = g2mlErase447_erase($f['key'], $code); // Erase.

        assert_same(200, $reply['status'], 'the link is gone even so'); // Done.
        assert_true($reply['body']['data']['history_erased'] === false); // Not the history.

        $audit = g2mlErase447_audit($db, $f['org'], $code); // The record.

        assert_same(null, $audit['historyErasedAt']); // Pending.
        assert_true((int) $audit['attempts'] >= 1, 'the attempt was not counted'); // Counted.

        $report = g2ml_retentionErasureFollowUps(microtime(true) + 5); // The timed job, still failing.

        assert_true(isset($report['linkHistory']['error']), 'the failure was not reported'); // Said so.
        assert_same(1, g2ml_retentionAddFailureCount([], [$report['linkHistory']])['failed']); // And counted.
    }
    finally // Always runs.
    {
        g2ml_apiurls_test_exec($db, 'DROP TRIGGER `g2ml_test_447`'); // Gone.
    }

    g2mlErase447_click($db, $f['org'], $code); // A click that was in progress.

    $clicks = g2mlErase447_count($db, "SELECT COUNT(*) FROM `tblActivityLog` WHERE `orgHandle` = '" . $f['org'] . "' AND `shortCode` = '" . $code . "' AND `logAction` = 'redirect'"); // Before.

    g2mlErase447_age($db, $f['org'], $code); // Ten minutes pass.

    $report = g2ml_retentionErasureFollowUps(microtime(true) + 10); // The timed job.

    assert_true(!isset($report['linkHistory']['error']), (string) json_encode($report)); // No fault.

    $audit = g2mlErase447_audit($db, $f['org'], $code); // The record.

    assert_true($audit['historyErasedAt'] !== null, 'not finished'); // Finished.
    assert_same(0, g2mlErase447_count($db, "SELECT COUNT(*) FROM `tblActivityLog` WHERE `orgHandle` = '" . $f['org'] . "' AND `shortCode` = '" . $code . "' AND `logAction` NOT IN ('link_erased', 'staff_link_unblocked') AND (`destinationURL` IS NOT NULL OR `requestPath` IS NOT NULL OR `requestReferer` IS NOT NULL OR `ipAddress` <> '0.0.0.0' OR `requestUserAgent` IS NOT NULL OR `browserVersion` IS NOT NULL OR `osVersion` IS NOT NULL OR `cityName` IS NOT NULL OR `regionCode` IS NOT NULL OR `logData` IS NOT NULL OR `qrCodeExternalID` IS NOT NULL OR `userUID` IS NOT NULL OR `apiKeyUID` IS NOT NULL)"), 'history still holds details'); // All clear.
    assert_same('192.0.2.9', g2mlErase447_row($db, "SELECT `ipAddress` FROM `tblActivityLog` WHERE `logAction` = 'staff_link_unblocked' AND `shortCode` = '" . $code . "'")['ipAddress'], 'the staff record was changed'); // Kept.
    assert_same($clicks, g2mlErase447_count($db, "SELECT COUNT(*) FROM `tblActivityLog` WHERE `orgHandle` = '" . $f['org'] . "' AND `shortCode` = '" . $code . "' AND `logAction` = 'redirect' AND `countryCode` = 'GB' AND `browserName` = 'Firefox' AND `deviceType` = 'desktop'"), 'clicks were lost'); // Counts kept.
    assert_same(5, g2mlErase447_count($db, "SELECT `unloggedClicks` FROM `tblDailyClickCounts` WHERE `orgHandle` = '" . $f['org'] . "' AND `shortCode` = '" . $code . "'")); // The day's total too.
    assert_same(1, g2mlErase447_dirty($db, $f['otherOrg'], $code), 'another organisation\'s history was changed'); // Theirs is untouched.
});

test('#447: history longer than one batch is all cleared', function () use ($db): void // The test runner's case.
{
    $f    = g2mlErase447_fixture($db); // Keys.
    $code = g2mlErase447_link($f['key'], 'h2' . $f['mark']); // A link.

    g2mlErase447_click($db, $f['org'], $code, 1203); // More than two batches.

    assert_same(200, g2mlErase447_erase($f['key'], $code)['status']); // Erase.

    $erasureUID = g2mlErase447_age($db, $f['org'], $code); // Ten minutes pass.

    assert_true(g2ml_linkErasureFinishHistory($erasureUID, microtime(true) + 30), 'not finished'); // All in one go.
    assert_same(0, g2mlErase447_dirty($db, $f['org'], $code)); // Nothing left.
});

test('#447: the request bodies that named the destination are blanked, the erase call\'s own included', function () use ($db): void // The test runner's case.
{
    $f    = g2mlErase447_fixture($db); // Keys.
    $code = g2mlErase447_link($f['key'], 'l1' . $f['mark']); // Logged: the create.
    $keep = g2mlErase447_link($f['other'], 'l2' . $f['mark']); // Another organisation's.

    assert_same(200, g2mlErase447_call($f['key'], 'PUT', 'urls/' . $code, ['title' => 'Changed'])['status']); // Logged: a change.
    assert_same(200, g2mlErase447_erase($f['key'], $code, ['reference' => 'log-447'])['status']); // Logged: the erasure.

    $erasureUID = g2mlErase447_age($db, $f['org'], $code); // Ten minutes pass.

    assert_true(g2ml_linkErasureFinishHistory($erasureUID, microtime(true) + 30)); // Finish.

    $withBody = "SELECT COUNT(*) FROM `tblAPIRequestLog` WHERE `requestBody` IS NOT NULL AND "; // Bodies still held.

    assert_same(0, g2mlErase447_count($db, $withBody . "`endpoint` IN ('/api/v1/urls/" . $code . "', '/api/v1/erasures/" . $code . "')"), 'a body for the link is still there'); // Blank.
    assert_same(0, g2mlErase447_count($db, $withBody . '`apiKeyUID` = ' . (int) $f['keyKeyUID'] . " AND `endpoint` = '/api/v1/urls' AND CAST(`requestBody` AS CHAR) LIKE '%" . $code . "%'"), 'the create body is still there'); // Blank.
    assert_true(g2mlErase447_count($db, $withBody . '`apiKeyUID` = ' . (int) $f['otherKeyUID'] . " AND CAST(`requestBody` AS CHAR) LIKE '%" . $keep . "%'") === 1, 'another organisation\'s log was changed'); // Theirs is kept.
});

test('#447: without migration 064 the site works as before and erasing answers 503', function () use ($db): void // The test runner's case.
{
    $f    = g2mlErase447_fixture($db); // Keys.
    $code = g2mlErase447_link($f['key'], 'm1' . $f['mark']); // A link.

    g2ml_apiurls_test_exec($db, 'ALTER TABLE `tblShortURLs` DROP CONSTRAINT `CK_url_erased_empty`'); // Take away the rule,
    g2ml_apiurls_test_exec($db, 'ALTER TABLE `tblShortURLs` DROP COLUMN `erasedAt`'); // the column
    g2ml_apiurls_test_exec($db, 'DROP TABLE `tblLinkErasures`'); // and the table.

    try // Put them back whatever happens.
    {
        foreach ([['GET', 'urls/' . $code, null], ['GET', 'urls', null], ['PUT', 'urls/' . $code, ['title' => 'x']], ['GET', 'analytics/' . $code, null], ['DELETE', 'urls/' . $code, null]] as [$method, $route, $body]) // The older routes.
        {
            $reply = g2mlErase447_call($f['key'], $method, $route, $body); // Call it.

            assert_same(200, $reply['status'], $method . ' ' . $route . ' ' . json_encode($reply['body'])); // As before.
        }

        $reply = g2mlErase447_erase($f['key'], $code); // Erasing.

        assert_same(503, $reply['status']); // Not yet.
        assert_same('service_unavailable', $reply['body']['error']['error_code']); // The usual name.
    }
    finally // Always runs.
    {
        $file = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/migrations/064_link_erasure.sql'); // The migration.

        foreach ([1, 2] as $time) // Twice: it must be safe to run again.
        {
            foreach (g2ml_test_splitSql($file) as $statement) // Each statement.
            {
                if (preg_match('/^USE\b/i', $statement) !== 1) // The test database stays selected.
                {
                    g2ml_apiurls_test_exec($db, $statement); // Run it.
                }
            }
        }
    }

    assert_same(200, g2mlErase447_erase($f['key'], $code)['status']); // And erasing works again.
});
