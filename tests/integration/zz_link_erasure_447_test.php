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
    g2ml_apiurls_test_exec($db, "UPDATE `tblLinkErasures` SET `erasedAt` = DATE_SUB(`erasedAt`, INTERVAL 11 MINUTE), `lastAttemptAt` = DATE_SUB(`lastAttemptAt`, INTERVAL 11 MINUTE) WHERE `orgHandle` = '" . $org . "' AND `shortCode` = '" . $code . "'"); // Older.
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
    assert_same(['erasureUID', 'urlUID', 'orgHandle', 'shortCode', 'apiKeyUID', 'keyOwnerUserUID', 'requestReference', 'requestId', 'erasedAt', 'historyErasedAt', 'lastAttemptAt', 'attempts', 'requestLogCheckedUID'], array_keys($audit)); // No destination, title or address column.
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

test('#447: a QR identifier that the link does not have is refused, and a link with only a QR number needs it', function () use ($db): void // The test runner's case.
{
    $f     = g2mlErase447_fixture($db); // Keys.
    $plain = g2mlErase447_link($f['key'], 'n1' . $f['mark']); // A link with no QR code.
    $uuid  = '44700000-0000-4000-8000-' . str_pad(substr((string) hexdec($f['mark']), 0, 12), 12, '0', STR_PAD_LEFT); // An id not used elsewhere.

    foreach ([['qr_external_uuid' => $uuid], ['qr_external_id' => 5]] as $extra) // The caller thinks it has a QR code.
    {
        $reply = g2mlErase447_erase($f['key'], $plain, $extra); // Try.

        assert_same(409, $reply['status'], (string) json_encode($extra)); // Refused.
        assert_same('qr_uuid_mismatch', $reply['body']['error']['error_code']); // Why.
    }

    assert_true(g2mlErase447_stored($db, $f['org'], $plain)['destinationURL'] !== null); // Untouched.

    $numbered = g2mlErase447_link($f['key'], 'n2' . $f['mark']); // A link that has only CueRCode's number.

    g2ml_apiurls_test_exec($db, "UPDATE `tblShortURLs` SET `createdVia` = 'cuercode', `qrCodeExternalID` = 991 WHERE `shortCode` = '" . $numbered . "'"); // No UUID.

    foreach ([[], ['qr_external_id' => 992], ['qr_external_uuid' => $uuid], ['qr_external_id' => 991, 'qr_external_uuid' => $uuid]] as $extra) // Not named, or wrongly.
    {
        $reply = g2mlErase447_erase($f['key'], $numbered, $extra); // Try.

        assert_same(409, $reply['status'], (string) json_encode($extra)); // Refused.
        assert_same('qr_uuid_mismatch', $reply['body']['error']['error_code']); // Why.
    }

    foreach (['abc', 0, -1, 1.5, [991]] as $bad) // Not a QR number at all.
    {
        assert_same(422, g2mlErase447_erase($f['key'], $numbered, ['qr_external_id' => $bad])['status'], (string) json_encode($bad)); // Refused as a bad field.
    }

    assert_true(g2mlErase447_stored($db, $f['org'], $numbered)['destinationURL'] !== null); // Untouched.
    assert_same(200, g2mlErase447_erase($f['key'], $numbered, ['qr_external_id' => '991'])['status']); // Named: it goes.

    $both = g2mlErase447_link($f['key'], 'n3' . $f['mark']); // A link with both.

    g2ml_apiurls_test_exec($db, "UPDATE `tblShortURLs` SET `createdVia` = 'cuercode', `qrCodeExternalID` = 993, `qrCodeExternalUUID` = '" . $uuid . "' WHERE `shortCode` = '" . $both . "'"); // As CueRCode would.

    assert_same(409, g2mlErase447_erase($f['key'], $both, ['qr_external_uuid' => $uuid, 'qr_external_id' => 994])['status'], 'a wrong number'); // Refused.
    assert_same(200, g2mlErase447_erase($f['key'], $both, ['qr_external_uuid' => $uuid, 'qr_external_id' => 993])['status']); // Both right.
});

/**
 * How many rows the database has read on this connection so far.
 *
 * @param  mysqli $db
 * @return int
 */
function g2mlErase447_rowsRead(mysqli $db): int
{
    $result = mysqli_query($db, "SHOW SESSION STATUS LIKE 'Handler\\_read%'"); // The read counters.
    $total  = 0; // Their sum.

    while ($row = mysqli_fetch_assoc($result)) // Each counter.
    {
        $total = $total + (int) $row['Value']; // Added up.
    }

    return $total; // Rows read.
}

/**
 * Erase a link directly, without the first history pass the API makes.
 *
 * @param  mysqli               $db
 * @param  array<string, mixed> $f     The fixture.
 * @param  string               $code
 * @return array<string, mixed>        The erasure's row.
 */
function g2mlErase447_eraseOnly(mysqli $db, array $f, string $code): array
{
    $done = g2ml_linkErase($code, $f['org'], (int) $f['keyUID'], (int) $f['keyKeyUID'], null, null, 'direct'); // The erasure alone.

    assert_same('erased', $done['outcome'], (string) json_encode($done)); // It worked.

    return g2mlErase447_audit($db, $f['org'], $code); // Its record.
}

test('#447: clearing a long history does not read the cleared rows again for every batch', function () use ($db): void // The test runner's case.
{
    $f    = g2mlErase447_fixture($db); // Keys.
    $code = g2mlErase447_link($f['key'], 'p1' . $f['mark']); // A link.

    g2mlErase447_click($db, $f['org'], $code, 600); // A long history.

    $record = g2mlErase447_eraseOnly($db, $f, $code); // Erased, history not yet cleared.
    $app    = getDB(); // The connection the clearing uses.
    $before = g2mlErase447_rowsRead($app); // Rows read so far.

    assert_true(g2ml_linkErasureClearActivity($app, $record, microtime(true) + 30, 10), 'not finished'); // Sixty small batches.

    $read = g2mlErase447_rowsRead($app) - $before; // What it cost.

    assert_true($read < 3000, 'read ' . $read . ' rows to clear 600'); // In step with the rows, not with their square.
    assert_same(0, g2mlErase447_dirty($db, $f['org'], $code)); // All cleared.
});

test('#447: a long history takes only its share of the timed job, and the run says when erasures are left', function () use ($db): void // The test runner's case.
{
    $f      = g2mlErase447_fixture($db); // Keys.
    $first  = g2mlErase447_link($f['key'], 'p2' . $f['mark']); // A link.
    $second = g2mlErase447_link($f['key'], 'p3' . $f['mark']); // Another.

    g2mlErase447_click($db, $f['org'], $first, 3000); // Six seconds of clearing at the speed forced below.
    g2mlErase447_eraseOnly($db, $f, $first); // Erased.
    g2mlErase447_eraseOnly($db, $f, $second); // Erased too.

    $report = g2ml_linkErasureFinishPending(microtime(true) + 30, 1); // One erasure a run.

    assert_true($report['partial'] === true, 'more were waiting: ' . json_encode($report)); // Says so.

    g2ml_apiurls_test_exec($db, "UPDATE `tblActivityLog` SET `userUID` = " . (int) $f['keyUID'] . " WHERE `shortCode` = '" . $first . "' AND `logAction` = 'redirect'"); // To be cleared again.
    g2ml_apiurls_test_exec($db, "UPDATE `tblLinkErasures` SET `lastAttemptAt` = NULL WHERE `shortCode` = '" . $first . "'"); // First in the queue.
    g2ml_apiurls_test_exec($db, "CREATE TRIGGER `g2ml_test_447` BEFORE UPDATE ON `tblActivityLog` FOR EACH ROW SET @g2ml_test_447 = SLEEP(0.002)"); // Make clearing slow.

    try // Remove the trigger whatever happens.
    {
        $start = microtime(true); // Now.

        g2ml_retentionErasureFollowUps($start + 6); // The timed job's follow-ups.

        $took = microtime(true) - $start; // How long they took.

        assert_true($took < 4.6, 'the link history took ' . round($took, 1) . ' of 6 seconds'); // About half, at most.
    }
    finally // Always runs.
    {
        g2ml_apiurls_test_exec($db, 'DROP TRIGGER `g2ml_test_447`'); // Gone.
    }
});

test('#447: tag names only this link used are erased with it, and shared ones stay', function () use ($db): void // The test runner's case.
{
    $f    = g2mlErase447_fixture($db); // Keys.
    $only = 'jane-doe-' . $f['mark']; // A tag naming a person.
    $both = 'campaign-' . $f['mark']; // A tag two links share.
    $code = g2mlErase447_link($f['key'], 't1' . $f['mark'], ['tags' => $only . ',' . $both]); // The link to erase.
    $kept = g2mlErase447_link($f['key'], 't2' . $f['mark'], ['tags' => $both]); // Another link.

    $named = "SELECT COUNT(*) FROM `tblTags` WHERE `orgHandle` = '" . $f['org'] . "' AND `tagSlug` = '"; // Find a tag.

    assert_same(1, g2mlErase447_count($db, $named . $only . "'")); // There before.
    assert_same(200, g2mlErase447_erase($f['key'], $code)['status']); // Erase.
    assert_same(0, g2mlErase447_count($db, $named . $only . "'"), 'the name is still in tblTags'); // Gone.
    assert_same(1, g2mlErase447_count($db, $named . $both . "'")); // Still used.
    assert_same(1, g2mlErase447_count($db, "SELECT COUNT(*) FROM `tblShortURLTags` AS `st` INNER JOIN `tblShortURLs` AS `s` ON `s`.`urlUID` = `st`.`urlUID` WHERE `s`.`shortCode` = '" . $kept . "'")); // The other link keeps its tag.
});

test('#447: logged bodies are blanked for addresses with extra slashes and for refused creates of the same code', function () use ($db): void // The test runner's case.
{
    $f    = g2mlErase447_fixture($db); // Keys.
    $code = g2mlErase447_link($f['key'], 's1' . $f['mark']); // A link.

    assert_same(409, g2mlErase447_call($f['key'], 'POST', 'urls', ['destination_url' => 'https://example.com/secret-again', 'custom_code' => $code])['status']); // A refused create.

    g2ml_apiurls_test_exec($db, "UPDATE `tblAPIRequestLog` SET `createdAt` = DATE_SUB(`createdAt`, INTERVAL 1 DAY) WHERE `apiKeyUID` = " . (int) $f['keyKeyUID'] . " AND `responseCode` = 409"); // Long after the create.

    $rows = [ // [address, body, should it be blanked].
        ['/api/v1//urls//' . $code . '//', '{"title":"x"}', true], // Extra slashes.
        ['/api/v1//erasures/' . $code, '{"confirm":"erase"}', true], // Again.
        ['/api/v1//urls//bulk/', '{"items":[{"destination_url":"https://example.com/z"},{"custom_code":"' . $code . '"}]}', true], // A bulk create naming it.
        ['/api/v1/urls/' . $code . 'x', '{"title":"y"}', false], // Another link.
        ['/api/v1/urls', '{"custom_code":"' . $code . 'x"}', false], // Another code.
    ];

    foreach ($rows as $number => [$address, $body, $blank]) // Each made-up row.
    {
        g2ml_apiurls_test_exec($db, "INSERT INTO `tblAPIRequestLog` (`apiKeyUID`, `endpoint`, `httpMethod`, `responseCode`, `ipAddress`, `userAgent`, `requestBody`, `createdAt`) VALUES (" . (int) $f['keyKeyUID'] . ", '" . $address . "', 'POST', 422, '192.0.2.1', 's447-" . $number . "', '" . $body . "', DATE_SUB(NOW(), INTERVAL 1 DAY))"); // Logged a day ago.
    }

    assert_same(200, g2mlErase447_erase($f['key'], $code)['status']); // Erase, with a first history pass.

    foreach ($rows as $number => [$address, $body, $blank]) // Each row.
    {
        $held = g2mlErase447_count($db, "SELECT COUNT(*) FROM `tblAPIRequestLog` WHERE `userAgent` = 's447-" . $number . "' AND `apiKeyUID` = " . (int) $f['keyKeyUID'] . " AND `requestBody` IS NOT NULL"); // Still there?

        assert_same((int) !$blank, $held, $address . ' ' . $body); // As expected.
    }

    assert_same(0, g2mlErase447_count($db, "SELECT COUNT(*) FROM `tblAPIRequestLog` WHERE `apiKeyUID` = " . (int) $f['keyKeyUID'] . " AND `responseCode` = 409 AND `requestBody` IS NOT NULL AND CAST(`requestBody` AS CHAR) LIKE '%" . $code . "%'"), 'the refused create is still there'); // Blank.
});

test('#447: in the shared organisation the daily cap is counted for each key owner', function () use ($db): void // The test runner's case.
{
    $f      = g2mlErase447_fixture($db); // Keys.
    $first  = g2mlErase447_link($f['shared'], 'd1' . $f['mark']); // One person's.
    $second = g2mlErase447_link($f['shared'], 'd2' . $f['mark']); // And again.
    $theirs = g2mlErase447_link($f['sharedB'], 'd3' . $f['mark']); // Another person's.

    g2ml_apiurls_test_exec($db, "UPDATE `tblLinkErasures` SET `erasedAt` = DATE_SUB(`erasedAt`, INTERVAL 2 DAY) WHERE `orgHandle` = '[default]'"); // Older erasures out of the way.

    try // Put the cap back whatever happens.
    {
        g2mlErase447_cap($db, 1); // One each.

        assert_same(200, g2mlErase447_erase($f['shared'], $first)['status']); // Their one.
        assert_same(429, g2mlErase447_erase($f['shared'], $second)['status']); // No more.
        assert_same(200, g2mlErase447_erase($f['sharedB'], $theirs)['status'], 'another person was stopped by the first one'); // Their own count.
    }
    finally // Always runs.
    {
        g2mlErase447_cap($db, 500); // As shipped.
    }
});

test('#447: with erasing switched off, asking about a finished erasure still answers the same', function () use ($db): void // The test runner's case.
{
    $f     = g2mlErase447_fixture($db); // Keys.
    $code  = g2mlErase447_link($f['key'], 'z1' . $f['mark']); // A link.
    $still = g2mlErase447_link($f['key'], 'z2' . $f['mark']); // One not erased.
    $first = g2mlErase447_erase($f['key'], $code); // Erased while on.

    assert_same(200, $first['status']); // Done.

    try // Put the cap back whatever happens.
    {
        g2mlErase447_cap($db, 0); // Off.

        $again = g2mlErase447_erase($f['key'], $code); // Ask again.

        assert_same(200, $again['status'], (string) json_encode($again['body'])); // Still the same answer.
        assert_same($first['body']['data']['erased_at'], $again['body']['data']['erased_at']); // The same erasure.
        assert_same(403, g2mlErase447_erase($f['key'], $still)['status']); // Nothing new is erased.
        assert_same(403, g2mlErase447_erase($f['key'], 'nosuch' . $f['mark'])['status']); // Nor looked for.
    }
    finally // Always runs.
    {
        g2mlErase447_cap($db, 500); // As shipped.
    }
});

test('#447: a staff block that loses the race with an erasure says the link was erased', function () use ($db): void // The test runner's case.
{
    $f    = g2mlErase447_fixture($db); // Keys.
    $code = g2mlErase447_link($f['key'], 'y1' . $f['mark']); // A link.
    $uid  = (int) g2mlErase447_stored($db, $f['org'], $code)['urlUID']; // Its row number.

    g2ml_apiurls_test_exec($db, 'START TRANSACTION'); // An erasure in progress.
    g2ml_apiurls_test_exec($db, 'UPDATE `tblShortURLs` SET `destinationURL` = NULL, `title` = NULL, `isActive` = 0, `erasedAt` = UTC_TIMESTAMP() WHERE `urlUID` = ' . $uid); // Not yet committed.

    $staff   = var_export(dirname(__DIR__, 2) . '/web/Go2My.Link/_functions/staff_links.php', true); // The staff screen's functions.
    $started = g2mlErase447_start('require_once ' . $staff . '; $r = g2ml_staffSetLinkState(' . $uid . ", 'off', " . (int) $f['keyUID'] . "); echo 'code=' . \$r['errorCode'];"); // Staff press "Switch off" meanwhile.

    usleep(1500000); // Time for it to read the link and wait for the row.
    g2ml_apiurls_test_exec($db, 'COMMIT'); // The erasure finishes.

    assert_contains('code=erased', g2mlErase447_finish($started)); // It says what happened.
});

test('#447: an erasure can be looked up by organisation and code through an index', function () use ($db): void // The test runner's case.
{
    $sql = "SELECT COUNT(*) FROM `information_schema`.`STATISTICS` AS `a` INNER JOIN `information_schema`.`STATISTICS` AS `b` ON `b`.`TABLE_SCHEMA` = `a`.`TABLE_SCHEMA` AND `b`.`TABLE_NAME` = `a`.`TABLE_NAME` AND `b`.`INDEX_NAME` = `a`.`INDEX_NAME` WHERE `a`.`TABLE_SCHEMA` = DATABASE() AND `a`.`TABLE_NAME` = 'tblLinkErasures' AND `a`.`SEQ_IN_INDEX` = 1 AND `a`.`COLUMN_NAME` = 'orgHandle' AND `b`.`SEQ_IN_INDEX` = 2 AND `b`.`COLUMN_NAME` = 'shortCode'"; // Such an index.

    assert_true(g2mlErase447_count($db, $sql) >= 1, 'no index on (orgHandle, shortCode)'); // There is one.
});

test('#447: the upgrade check for migration 064 notices a missing rule', function () use ($db): void // The test runner's case.
{
    require_once dirname(__DIR__, 2) . '/web/_functions/setup/steps_manifest.php'; // The list of steps.
    require_once dirname(__DIR__, 2) . '/web/_functions/setup/ledger.php'; // What the checks run through.
    require_once dirname(__DIR__, 2) . '/web/_functions/setup/sql_runner.php'; // And the SQL reader.
    require_once dirname(__DIR__, 2) . '/web/_functions/setup/plan_engine.php'; // The checks themselves.

    $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/steps.json'), true); // Read it.
    $probe    = []; // Migration 064's checks.

    foreach ($manifest['steps'] as $step) // Find the step.
    {
        if ($step['file'] === 'migrations/064_link_erasure.sql') // This one.
        {
            $probe = $step['probe']; // Its checks.
        }
    }

    $holds = function () use ($db, $probe): bool // Does every check hold?
    {
        foreach ($probe as $check) // Each one.
        {
            if (g2ml_planProbeCheck($db, $check) !== true) // Not this one.
            {
                return false; // So the step has not fully run.
            }
        }

        return true; // All of them.
    };

    assert_true($holds(), 'the checks do not hold on a full database'); // As built.

    g2ml_apiurls_test_exec($db, 'ALTER TABLE `tblShortURLs` DROP CONSTRAINT `CK_url_erased_empty`'); // Take the rule away.

    try // Put it back whatever happens.
    {
        assert_false($holds(), 'a missing CK_url_erased_empty was not noticed'); // Noticed.
    }
    finally // Always runs.
    {
        g2mlErase447_migrate($db); // Run the migration again.
    }

    assert_true($holds()); // Back.
});

/**
 * Run migration 064 on the test database.
 *
 * @param  mysqli $db
 * @return void
 */
function g2mlErase447_migrate(mysqli $db): void
{
    foreach (g2ml_test_splitSql((string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/migrations/064_link_erasure.sql')) as $statement) // Each statement.
    {
        if (preg_match('/^USE\b/i', $statement) !== 1) // The test database stays selected.
        {
            g2ml_apiurls_test_exec($db, $statement); // Run it.
        }
    }
}

/**
 * A second connection to the test database, for doing something "meanwhile".
 *
 * @return mysqli
 */
function g2mlErase447_second(): mysqli
{
    return new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, (int) DB_PORT); // The same database.
}

/**
 * Put one made-up row in the API request log.
 *
 * @param  mysqli $db
 * @param  int    $keyUID    The key's number.
 * @param  string $endpoint
 * @param  int    $status
 * @param  string $body      JSON.
 * @return int               The row's number.
 */
function g2mlErase447_log(mysqli $db, int $keyUID, string $endpoint, int $status, string $body): int
{
    $statement = $db->prepare("INSERT INTO `tblAPIRequestLog` (`apiKeyUID`, `endpoint`, `httpMethod`, `responseCode`, `ipAddress`, `requestBody`) VALUES (?, ?, 'POST', ?, '192.0.2.1', ?)"); // One row.
    $statement->bind_param('isis', $keyUID, $endpoint, $status, $body); // Its values.
    $statement->execute(); // Written.

    return (int) $statement->insert_id; // Its number.
}

test('#447: clearing logged bodies does not wait for, or hold up, other rows and keys', function () use ($db): void // The test runner's case.
{
    $f    = g2mlErase447_fixture($db); // Keys.
    $code = g2mlErase447_link($f['key'], 'rv1' . $f['mark']); // A link.
    $mine = g2mlErase447_log($db, (int) $f['keyKeyUID'], '/api/v1/urls/' . $code, 200, '{"title":"x"}'); // A row to clear.
    $them = g2mlErase447_log($db, (int) $f['otherKeyUID'], '/api/v1/urls', 201, '{"title":"theirs"}'); // Another organisation's.

    $answer = g2ml_linkErase($code, $f['org'], (int) $f['keyUID'], (int) $f['keyKeyUID'], null, null, 'w447'); // Erase, history still to do.

    assert_same('erased', $answer['outcome']); // Done.

    $second = g2mlErase447_second(); // Someone else.
    $second->begin_transaction(); // Holding two rows.
    $second->query('UPDATE `tblAPIRequestLog` SET `userAgent` = \'busy\' WHERE `requestUID` = ' . $them); // Their log row.
    $second->query('UPDATE `tblAPIKeys` SET `lastUsedAt` = NOW() WHERE `apiKeyUID` = ' . (int) $f['keyKeyUID']); // Our key, as every API call does.
    getDB()->query('SET SESSION innodb_lock_wait_timeout = 1'); // Waiting at all shows as a failure.

    try // Let go whatever happens.
    {
        $failed = null; // Set by the call.
        g2ml_linkErasureFinishHistory((int) $answer['erasureUID'], microtime(true) + 30, 500, $failed); // Clear.

        assert_false((bool) $failed, 'the clearing waited for a row somebody else held'); // No waiting.
        assert_same(0, g2mlErase447_count($db, 'SELECT COUNT(*) FROM `tblAPIRequestLog` WHERE `requestUID` = ' . $mine . ' AND `requestBody` IS NOT NULL')); // Cleared.
    }
    finally // Always runs.
    {
        $second->rollback(); // Free.
        $second->close(); // Done.
        getDB()->query('SET SESSION innodb_lock_wait_timeout = 50'); // As before.
    }
});

test('#447: clearing logged bodies stops at its time limit and carries on from where it got to', function () use ($db): void // The test runner's case.
{
    $f    = g2mlErase447_fixture($db); // Keys.
    $code = g2mlErase447_link($f['key'], 'rv2' . $f['mark']); // A link.
    $rows = []; // Rows to clear.

    for ($number = 0; $number < 3; $number = $number + 1) // Three calls that named it.
    {
        $rows[] = g2mlErase447_log($db, (int) $f['keyKeyUID'], '/api/v1/urls/' . $code, 200, '{"title":"x"}'); // Logged.
    }

    $answer = g2ml_linkErase($code, $f['org'], (int) $f['keyUID'], (int) $f['keyKeyUID'], null, null, 'w447b'); // Erase.
    $read   = "SELECT * FROM `tblLinkErasures` WHERE `erasureUID` = " . (int) $answer['erasureUID']; // Its record.
    $held   = 'SELECT COUNT(*) FROM `tblAPIRequestLog` WHERE `requestUID` IN (' . implode(', ', $rows) . ') AND `requestBody` IS NOT NULL'; // Still to clear.

    assert_false(g2ml_linkErasureClearRequestLog(getDB(), g2mlErase447_row($db, $read), microtime(true) - 1, 1), 'no time was given'); // Out of time.
    assert_same(3, g2mlErase447_count($db, $held)); // Nothing read or changed.

    assert_true(g2ml_linkErasureClearRequestLog(getDB(), g2mlErase447_row($db, $read), microtime(true) + 30, 1), 'not finished'); // One row at a time.
    assert_same(0, g2mlErase447_count($db, $held)); // All cleared.
    assert_true((int) g2mlErase447_row($db, $read)['requestLogCheckedUID'] >= $rows[2], 'where it got to was not kept'); // Remembered.
});

test('#447: a refused create that asked for the code with blank characters round it is blanked too', function () use ($db): void // The test runner's case.
{
    $f    = g2mlErase447_fixture($db); // Keys.
    $code = g2mlErase447_link($f['key'], 'rv3' . $f['mark']); // A link.
    $key  = (int) $f['keyKeyUID']; // Its key.
    $bulk = g2mlErase447_call($f['key'], 'POST', 'urls/bulk', ['items' => [['destination_url' => 'https://example.com/secret-bulk', 'title' => 'a'], ['destination_url' => 'https://example.com/secret-' . $code, 'custom_code' => ' ' . strtoupper($code) . ' ']]]); // A real bulk call, one item refused.

    assert_same(201, $bulk['status'], json_encode($bulk['body'])); // Bulk answers 201 even so.
    assert_true($bulk['body']['data']['results'][1]['success'] === false, 'the taken code was not refused'); // Refused.

    $bulkRow = g2mlErase447_count($db, "SELECT MAX(`requestUID`) FROM `tblAPIRequestLog` WHERE `apiKeyUID` = " . $key . " AND `endpoint` = '/api/v1/urls/bulk'"); // Its log row.
    $rows    = [ // [row, should it be blanked].
        [$bulkRow, true], // The real bulk call.
        [g2mlErase447_log($db, $key, '/api/v1/urls', 409, (string) json_encode(['custom_code' => '  ' . $code . "\t\n"])), true], // Spaces and more.
        [g2mlErase447_log($db, $key, '/api/v1/urls', 409, (string) json_encode(['custom_code' => $code . ' x'])), false], // A different code.
    ];

    g2ml_apiurls_test_exec($db, 'UPDATE `tblAPIRequestLog` SET `createdAt` = DATE_SUB(`createdAt`, INTERVAL 1 DAY) WHERE `requestUID` IN (' . implode(', ', array_column($rows, 0)) . ')'); // Long after the create.
    assert_same(200, g2mlErase447_erase($f['key'], $code)['status']); // Erase, with a first history pass.

    foreach ($rows as $number => [$row, $blank]) // Each row.
    {
        assert_same((int) !$blank, g2mlErase447_count($db, 'SELECT COUNT(*) FROM `tblAPIRequestLog` WHERE `requestUID` = ' . $row . ' AND `requestBody` IS NOT NULL'), 'row ' . $number); // As expected.
    }
});

test('#447: a change to a link whose code looks secret is logged with the code hidden, and is still blanked', function () use ($db): void // The test runner's case.
{
    $f    = g2mlErase447_fixture($db); // Keys.
    $code = g2mlErase447_link($f['key'], bin2hex(random_bytes(16))); // 32 hexadecimal characters.

    assert_same(200, g2mlErase447_call($f['key'], 'PUT', 'urls/' . $code, ['title' => 'Changed'])['status']); // A change.

    $hidden = "SELECT COUNT(*) FROM `tblAPIRequestLog` WHERE `apiKeyUID` IN (" . (int) $f['keyKeyUID'] . ', ' . (int) $f['otherKeyUID'] . ") AND `endpoint` = '/api/v1/urls/[redacted]' AND `requestBody` IS NOT NULL"; // Rows with the code hidden.

    assert_same(1, g2mlErase447_count($db, $hidden), 'the change was not logged with the code hidden'); // As the log does it.

    $theirs = g2mlErase447_log($db, (int) $f['otherKeyUID'], '/api/v1/urls/[redacted]', 200, '{"title":"theirs"}'); // Another organisation's.

    assert_same(200, g2mlErase447_erase($f['key'], $code)['status']); // Erase.
    assert_same(1, g2mlErase447_count($db, $hidden)); // Only one left,
    assert_same(1, g2mlErase447_count($db, 'SELECT COUNT(*) FROM `tblAPIRequestLog` WHERE `requestUID` = ' . $theirs . ' AND `requestBody` IS NOT NULL'), 'another organisation\'s row was blanked'); // theirs.
});

test('#447: the last walk goes back to the time of the erasure, so a row saved late is not passed', function () use ($db): void // The test runner's case.
{
    $f    = g2mlErase447_fixture($db); // Keys.
    $code = g2mlErase447_link($f['key'], 'rv7' . $f['mark']); // A link.

    assert_same(200, g2mlErase447_erase($f['key'], $code)['status']); // Erase, with a first pass.

    $mark = (int) g2mlErase447_count($db, 'SELECT MAX(`requestUID`) FROM `tblAPIRequestLog`'); // Rows after this are this test's.

    try // Remove the made-up rows whatever happens: they count towards the keys' daily limit.
    {
        $late = g2mlErase447_log($db, (int) $f['keyKeyUID'], '/api/v1/urls/' . $code, 200, '{"title":"late"}'); // Saved late.

        for ($number = 0; $number < 150; $number = $number + 1) // More rows than the overlap.
        {
            $top = g2mlErase447_log($db, (int) $f['otherKeyUID'], '/api/v1/ping', 200, '{}'); // Busy log.
        }

        g2ml_apiurls_test_exec($db, 'UPDATE `tblLinkErasures` SET `requestLogCheckedUID` = ' . $top . " WHERE `orgHandle` = '" . $f['org'] . "' AND `shortCode` = '" . $code . "'"); // As if the walk had gone past it.

        $erasureUID = g2mlErase447_age($db, $f['org'], $code); // Ten minutes pass.
        $checked    = 'SELECT `requestLogCheckedUID` FROM `tblLinkErasures` WHERE `erasureUID` = ' . $erasureUID; // How far it got.

        assert_false(g2ml_linkErasureFinishHistory($erasureUID, microtime(true) - 1), 'no time was given'); // The last walk starts, with no time.
        assert_true(g2mlErase447_count($db, $checked) < $late, 'the walk did not go back'); // Gone back, and kept.

        g2ml_apiurls_test_exec($db, 'UPDATE `tblLinkErasures` SET `requestLogCheckedUID` = ' . $top . ' WHERE `erasureUID` = ' . $erasureUID); // As if it had since got this far.

        assert_false(g2ml_linkErasureFinishHistory($erasureUID, microtime(true) - 1)); // Another try with no time.
        assert_same($top, g2mlErase447_count($db, $checked), 'the walk went back a second time'); // It carries on instead.

        g2ml_apiurls_test_exec($db, 'UPDATE `tblLinkErasures` SET `lastAttemptAt` = NULL WHERE `erasureUID` = ' . $erasureUID); // As if the last walk had not started.

        assert_true(g2ml_linkErasureFinishHistory($erasureUID, microtime(true) + 30), 'not finished'); // Finish.
        assert_same(0, g2mlErase447_count($db, 'SELECT COUNT(*) FROM `tblAPIRequestLog` WHERE `requestUID` = ' . $late . ' AND `requestBody` IS NOT NULL'), 'the late row still holds its body'); // Cleared.
    }
    finally // Always runs.
    {
        g2ml_apiurls_test_exec($db, "DELETE FROM `tblAPIRequestLog` WHERE `requestUID` > " . $mark . " AND `ipAddress` = '192.0.2.1'"); // Tidy up.
    }
});

test('#447: walking the request log holds only a few logged bodies in memory at once', function () use ($db): void // The test runner's case.
{
    $f     = g2mlErase447_fixture($db); // Keys.
    $code  = g2mlErase447_link($f['key'], 'rv8' . $f['mark']); // A link.
    $mark = (int) g2mlErase447_count($db, 'SELECT MAX(`requestUID`) FROM `tblAPIRequestLog`'); // Rows after this are this test's.

    try // Remove the large rows whatever happens: they count towards the key's daily limit.
    {
        $large = (string) json_encode(['custom_code' => 'other', 'title' => str_repeat('x', 55000)]); // Near the largest body kept.
        $first = g2mlErase447_log($db, (int) $f['keyKeyUID'], '/api/v1/urls', 409, $large); // One row.

        for ($number = 1; $number < 200; $number = $number + 1) // About 11 MB in all.
        {
            g2mlErase447_log($db, (int) $f['keyKeyUID'], '/api/v1/urls', 409, $large); // And more.
        }

        $last   = g2mlErase447_log($db, (int) $f['keyKeyUID'], '/api/v1/urls', 409, (string) json_encode(['items' => [['custom_code' => $code]]])); // One to blank, last.
        $answer = g2ml_linkErase($code, $f['org'], (int) $f['keyUID'], (int) $f['keyKeyUID'], null, null, 'w447m'); // Erase.
        $record = g2mlErase447_row($db, 'SELECT * FROM `tblLinkErasures` WHERE `erasureUID` = ' . (int) $answer['erasureUID']); // Its record.

        g2ml_apiurls_test_exec($db, 'UPDATE `tblAPIRequestLog` SET `createdAt` = DATE_SUB(`createdAt`, INTERVAL 1 DAY) WHERE `requestUID` BETWEEN ' . $first . ' AND ' . $last); // Away from the create.
        memory_reset_peak_usage(); // Measure from here.
        $before = memory_get_usage(); // What is held now.

        assert_true(g2ml_linkErasureClearRequestLog(getDB(), $record, microtime(true) + 30), 'not finished'); // Walk.

        $used = memory_get_peak_usage() - $before; // The most added.

        assert_true($used < 4 * 1024 * 1024, 'the walk held ' . $used . ' bytes'); // A few bodies, not all.
        assert_same(0, g2mlErase447_count($db, 'SELECT COUNT(*) FROM `tblAPIRequestLog` WHERE `requestUID` = ' . $last . ' AND `requestBody` IS NOT NULL')); // Still found.
    }
    finally // Always runs.
    {
        g2ml_apiurls_test_exec($db, "DELETE FROM `tblAPIRequestLog` WHERE `requestUID` > " . $mark . " AND `ipAddress` = '192.0.2.1'"); // Tidy up.
    }
});

test('#447: a tag an erasure removes while a new link takes it up is made again for that link', function () use ($db): void // The test runner's case.
{
    $f    = g2mlErase447_fixture($db); // Keys.
    $tag  = 'race-' . $f['mark']; // Only the first link uses it.
    $old  = g2mlErase447_link($f['key'], 'rv4' . $f['mark'], ['tags' => $tag]); // To be erased.
    $new  = g2mlErase447_link($f['key'], 'rv5' . $f['mark']); // To be tagged.
    $oldUID = (int) g2mlErase447_stored($db, $f['org'], $old)['urlUID']; // Its row number.
    $newUID = (int) g2mlErase447_stored($db, $f['org'], $new)['urlUID']; // And this one's.

    getDB()->begin_transaction(); // The erasure, not yet committed.
    g2ml_linkErasureRemoveRelated(getDB(), $oldUID); // It removes the tag.

    $create  = var_export(dirname(__DIR__, 2) . '/web/Go2My.Link/_functions/shorturl_create.php', true); // The attaching code.
    $started = g2mlErase447_start('require_once ' . $create . '; echo "attached=" . g2ml_attachTagsToShortURL(' . $newUID . ", '" . $f['org'] . "', '" . $tag . "');"); // Meanwhile.

    usleep(1500000); // Time for it to find the tag and wait for the row.
    getDB()->commit(); // The erasure finishes.

    assert_contains('attached=1', g2mlErase447_finish($started)); // It says one.
    assert_same(1, g2mlErase447_count($db, "SELECT COUNT(*) FROM `tblShortURLTags` AS `st` INNER JOIN `tblTags` AS `t` ON `t`.`tagUID` = `st`.`tagUID` WHERE `st`.`urlUID` = " . $newUID . " AND `t`.`tagSlug` = '" . $tag . "'"), 'the new link lost its tag'); // And there is one.
});

test('#447: a tag attached to the link just before its rows are removed does not leave its name behind', function () use ($db): void // The test runner's case.
{
    $f    = g2mlErase447_fixture($db); // Keys.
    $code = g2mlErase447_link($f['key'], 'rv6' . $f['mark']); // A link with no tag.
    $uid  = (int) g2mlErase447_stored($db, $f['org'], $code)['urlUID']; // Its row number.
    $tag  = 'late-' . $f['mark']; // A name to attach.

    getDB()->begin_transaction(); // As the erasure.
    getDB()->query('SELECT COUNT(*) FROM `tblTags`')->fetch_all(); // Its picture of the data is now fixed.

    $second = g2mlErase447_second(); // Someone else attaches a tag.
    $second->query("INSERT INTO `tblTags` (`tagName`, `tagSlug`, `orgHandle`) VALUES ('" . $tag . "', '" . $tag . "', '" . $f['org'] . "')"); // The name.
    $second->query('INSERT INTO `tblShortURLTags` (`urlUID`, `tagUID`) VALUES (' . $uid . ', ' . (int) $second->insert_id . ')'); // On this link.
    $second->close(); // Saved.

    g2ml_linkErasureRemoveRelated(getDB(), $uid); // Remove what hangs off the link.
    getDB()->commit(); // Kept.

    assert_same(0, g2mlErase447_count($db, "SELECT COUNT(*) FROM `tblTags` WHERE `tagSlug` = '" . $tag . "'"), 'the name is still in tblTags'); // Gone.
});

test('#447: running migration 064 again adds an index or column that is missing, and its checks notice', function () use ($db): void // The test runner's case.
{
    require_once dirname(__DIR__, 2) . '/web/_functions/setup/steps_manifest.php'; // The list of steps.
    require_once dirname(__DIR__, 2) . '/web/_functions/setup/ledger.php'; // What the checks run through.
    require_once dirname(__DIR__, 2) . '/web/_functions/setup/sql_runner.php'; // And the SQL reader.
    require_once dirname(__DIR__, 2) . '/web/_functions/setup/plan_engine.php'; // The checks themselves.

    $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/steps.json'), true); // Read it.
    $probe    = []; // Migration 064's checks.

    foreach ($manifest['steps'] as $step) // Find the step.
    {
        if ($step['file'] === 'migrations/064_link_erasure.sql') // This one.
        {
            $probe = $step['probe']; // Its checks.
        }
    }

    $there = "SELECT COUNT(DISTINCT `INDEX_NAME`) FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblLinkErasures' AND `INDEX_NAME` = 'IDX_link_erasures_code'"; // The index.
    $column = "SELECT COUNT(*) FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblLinkErasures' AND `COLUMN_NAME` = 'requestLogCheckedUID'"; // The column.

    foreach (['DROP INDEX `IDX_link_erasures_code`', 'DROP COLUMN `requestLogCheckedUID`'] as $removal) // As an earlier form of the table had it.
    {
        g2ml_apiurls_test_exec($db, 'ALTER TABLE `tblLinkErasures` ' . $removal); // Take it away.

        $holds = true; // Unless a check fails.

        try // Put it back whatever happens.
        {
            foreach ($probe as $check) // Each check.
            {
                if (g2ml_planProbeCheck($db, $check) !== true) // Not this one.
                {
                    $holds = false; // Noticed.
                }
            }
        }
        finally // Always runs.
        {
            g2mlErase447_migrate($db); // Run the migration again.
        }

        assert_false($holds, 'the checks did not notice: ' . $removal); // Noticed.
        assert_same(1, g2mlErase447_count($db, $there), 'no index after ' . $removal); // Back.
        assert_same(1, g2mlErase447_count($db, $column), 'no column after ' . $removal); // Back.
    }
});

test('#447: the new redirect lookup cannot be imported before migration 064, and the old one stays', function () use ($db): void // The test runner's case.
{
    require_once dirname(__DIR__, 2) . '/web/_functions/setup/sql_runner.php'; // The setup wizard's loader.

    $file   = dirname(__DIR__, 2) . '/web/_sql/procedures/sp_lookupShortURL.sql'; // The new lookup.
    $oldOne = "SELECT COUNT(*) FROM `information_schema`.`ROUTINES` WHERE `ROUTINE_SCHEMA` = DATABASE() AND `ROUTINE_NAME` = 'sp_lookupShortURL' AND `ROUTINE_DEFINITION` LIKE '%g2ml_old_lookup%'"; // Is the stand-in there?

    g2ml_apiurls_test_exec($db, 'DROP PROCEDURE `sp_lookupShortURL`'); // Replace it
    g2ml_apiurls_test_exec($db, "CREATE PROCEDURE `sp_lookupShortURL`() SELECT 'g2ml_old_lookup'"); // with a stand-in for the older one.
    g2ml_apiurls_test_exec($db, 'ALTER TABLE `tblShortURLs` DROP CONSTRAINT `CK_url_erased_empty`'); // As before migration 064:
    g2ml_apiurls_test_exec($db, 'ALTER TABLE `tblShortURLs` DROP COLUMN `erasedAt`'); // no column.

    try // Put everything back whatever happens.
    {
        $message = ''; // What the plain loader was told.

        try // The server's refusal may arrive as an exception.
        {
            $plain = g2ml_test_runSqlFile($db, $file); // The tests' loader.

            assert_false($plain['ok'], 'the tests\' loader imported it'); // Refused.
            $message = (string) $plain['error']; // Why.
        }
        catch (mysqli_sql_exception $refusal) // As an exception.
        {
            $message = $refusal->getMessage(); // Why.
        }

        assert_contains('run_migration_064_first', $message); // It says what to do.
        assert_same(1, g2mlErase447_count($db, $oldOne), 'the old lookup was dropped'); // Still there.

        $read = g2ml_sqlReadFile($file); // The setup wizard's loader.

        assert_true($read['ok'], $read['error']); // Read.

        $run = g2ml_sqlRunStatements($db, $read['statements']); // Run it.

        assert_true($run['failed'] === true, 'the setup wizard imported it'); // Refused.
        assert_same(1, g2mlErase447_count($db, $oldOne), 'the old lookup was dropped by the wizard'); // Still there.
    }
    finally // Always runs.
    {
        g2mlErase447_migrate($db); // The column again.

        $done = g2ml_test_runSqlFile($db, $file); // And the real lookup.

        assert_true($done['ok'], (string) json_encode($done)); // It imports.
    }

    assert_same(0, g2mlErase447_count($db, $oldOne)); // The new one is in.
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
