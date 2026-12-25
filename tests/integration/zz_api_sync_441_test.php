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
 * 🧪 Integration tests — what an app needs to stay in step (#441)
 * ============================================================================
 *
 * Finding a link by its QR code, listing what changed since a time, switching a
 * link on or off and setting its dates, within the link limit and staff blocks.
 * It borrows helpers from zz_api_pipeline_437_test.php, the two
 * zz_api_unreadable files and debug_access_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #441
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

// Do nothing when the test runner has not given a database connection.
if (!isset($db) || !($db instanceof mysqli)) // Nothing to test against.
{
    return; // Stop reading this file.
}

require_once dirname(__DIR__, 2) . '/web/_functions/entitlements.php'; // The plans the limit reads.
require_once dirname(__DIR__, 2) . '/web/_functions/data_rights.php'; // The owner limit compares organisations.
require_once dirname(__DIR__, 2) . '/web/_functions/analytics.php'; // The statistics window on a reply.

/**
 * Put one link in the shared organisation, owned by a key's owner.
 *
 * @param  mysqli               $db
 * @param  array<string, mixed> $f      From g2mlPipe_key().
 * @param  string               $code   A short start for the code; the key's number is added.
 * @param  string               $extra  More "`column` = value" settings, with a leading comma.
 * @return string                       The code.
 */
function g2mlSync_link(mysqli $db, array $f, string $code, string $extra = ''): string // A helper for this test.
{
    $code = $code . '-' . $f['uid']; // Of its own.
    g2ml_apiurls_test_exec($db, "INSERT INTO `tblShortURLs` SET `orgHandle` = '[default]', `shortCode` = '" . $code . "', `destinationURL` = 'https://example.com/sync', `createdByUserUID` = " . $f['user'] . ", `updatedAt` = '2020-01-01 00:00:00'" . $extra); // An old one.

    return $code; // For the test.
}

/**
 * One column of a link.
 */
function g2mlSync_column(mysqli $db, string $code, string $column): ?string // A helper for this test.
{
    return g2mlReview_value($db, 'SELECT `' . $column . "` FROM `tblShortURLs` WHERE `shortCode` = '" . $code . "' AND `orgHandle` = '[default]'"); // Read it.
}

/**
 * The codes a list call gives, in order. The query goes after "urls".
 *
 * @return array<int, string>
 */
function g2mlSync_codes(array $f, string $query): array // A helper for this test.
{
    $reply = g2mlPipe_call($f['key'], 'GET', 'urls' . $query); // Over HTTP.
    assert_same(200, $reply['status'], $query . ' ' . json_encode($reply['body'])); // It worked.

    return array_column($reply['body']['data']['items'], 'short_code'); // The codes.
}

/**
 * Send one change.
 */
function g2mlSync_put(array $f, string $code, string $body): array // A helper for this test.
{
    return g2mlPipe_call($f['key'], 'PUT', 'urls/' . $code, $body); // Over HTTP.
}

test('#441: a link is found by its QR code id or number, and only your own', function () use ($db): void // One case.
{
    $f        = g2mlPipe_key($db); // Owner and key.
    $stranger = g2mlPipe_key($db); // Another person in the shared organisation.
    $uuid     = sprintf('3fa85f64-5717-4562-b3fc-%012d', $f['uid']); // A QR id of its own.
    $code     = g2mlSync_link($db, $f, 'qr', ", `qrCodeExternalUUID` = '" . $uuid . "', `qrCodeExternalID` = " . (900000 + $f['uid'])); // A QR link.
    g2mlSync_link($db, $f, 'plain'); // And one without.

    assert_same([$code], g2mlSync_codes($f, '&qr_external_uuid=' . $uuid)); // By id.
    assert_same([$code], g2mlSync_codes($f, '&qr_external_id=' . (900000 + $f['uid']))); // By number.
    assert_same([], g2mlSync_codes($stranger, '&qr_external_uuid=' . $uuid)); // Not somebody else's.
    assert_same([], g2mlSync_codes($stranger, '&qr_external_id=' . (900000 + $f['uid']))); // Nor by number.

    foreach (['qr_external_uuid=abc' => 'qr_external_uuid', 'qr_external_id=0' => 'qr_external_id', 'qr_external_id=x' => 'qr_external_id', 'updated_since=yesterday' => 'updated_since', 'updated_since=2026-02-31' => 'updated_since'] as $query => $field) // Bad values.
    {
        $reply = g2mlPipe_call($f['key'], 'GET', 'urls&' . $query); // Call.
        assert_same(422, $reply['status'], $query); // Refused.
        assert_same($field, $reply['body']['error']['field'], $query); // Naming it.
    }
});

test('#441: updated_since lists changes, and a click is not a change', function () use ($db): void // One case.
{
    $f       = g2mlPipe_key($db); // Owner and key.
    $changed = g2mlSync_link($db, $f, 'changed'); // To be changed.
    $clicked = g2mlSync_link($db, $f, 'clicked', ", `sharedShortCode` = 'clicked-" . $f['uid'] . "'"); // To be clicked, on g2my.link.
    $tagged  = g2mlSync_link($db, $f, 'tagged'); // To be tagged.
    $gone    = g2mlSync_link($db, $f, 'removed'); // To be switched off.
    $blocked = g2mlSync_link($db, $f, 'blocked'); // For staff to block.
    $all     = [$changed, $clicked, $tagged, $gone, $blocked]; // In the order made.
    $since   = '&updated_since=2021-06-01T00:00:00Z'; // Between then and now.

    assert_same($all, g2mlSync_codes($f, '&updated_since=2019-12-31')); // A date alone works.
    assert_same($all, g2mlSync_codes($f, '&updated_since=' . rawurlencode('2020-01-01 00:00:00'))); // The exact moment is included.
    assert_same([], g2mlSync_codes($f, $since)); // Nothing has changed.

    assert_same(200, g2mlSync_put($f, $changed, '{"title":"New"}')['status']); // A change.
    assert_same(200, g2mlSync_put($f, $tagged, '{"tags":["one"]}')['status']); // Tags only.
    assert_same(200, g2mlPipe_call($f['key'], 'DELETE', 'urls/' . $gone)['status']); // Switched off.
    g2ml_apiurls_test_exec($db, 'UPDATE `tblShortURLs` SET `staffPreviousIsActive` = `isActive`, `isActive` = 0, `staffDisabledAt` = UTC_TIMESTAMP() WHERE `shortCode` = ' . "'" . $blocked . "'"); // As the staff page does.
    $visit = g2mlDebugTest_get('short', 'g2my.link', '/index.php?code=clicked-' . $f['uid']) /* What the rewrite rule would ask for. */; // A visitor follows the link.

    assert_same('1', g2mlSync_column($db, $clicked, 'clickCount'), $visit['status'] . ' ' . $visit['headers']); // The click was counted.
    assert_same([$changed, $tagged, $gone, $blocked], g2mlSync_codes($f, $since)); // And the click is not listed.
});

test('#441: list and single replies carry the dates and whether staff have blocked the link', function () use ($db): void // One case.
{
    $f    = g2mlPipe_key($db); // Owner and key.
    $code = g2mlSync_link($db, $f, 'dated', ", `startDate` = '2030-01-02 03:04:05'"); // With a start.

    $item = g2mlPipe_call($f['key'], 'GET', 'urls')['body']['data']['items'][0]; // In the list.
    assert_same('2030-01-02 03:04:05', $item['start_date']); // The date.
    assert_same(null, $item['end_date']); // None.
    assert_false($item['blocked_by_staff']); // Not blocked.

    g2ml_apiurls_test_exec($db, "UPDATE `tblShortURLs` SET `isActive` = 0, `staffDisabledAt` = UTC_TIMESTAMP(), `staffDisableReason` = 'secret words' WHERE `shortCode` = '" . $code . "'"); // Blocked.

    $one = g2mlPipe_call($f['key'], 'GET', 'urls/' . $code); // Read it.
    assert_true($one['body']['data']['blocked_by_staff']); // Said.
    assert_false(str_contains(json_encode($one['body']), 'secret words')); // Never why.
});

test('#441: dates can be set and cleared, and an end not after the start is refused', function () use ($db): void // One case.
{
    $f    = g2mlPipe_key($db); // Owner and key.
    $code = g2mlSync_link($db, $f, 'window'); // A link.

    $set = g2mlSync_put($f, $code, '{"start_date":"2030-01-01","end_date":"2030-01-31T12:00:00Z"}'); // Both.
    assert_same(200, $set['status'], json_encode($set['body'])); // Saved.
    assert_same('2030-01-01 00:00:00', $set['body']['data']['start_date']); // The start of that day.
    assert_same('2030-01-31 12:00:00', $set['body']['data']['end_date']); // The "Z" is accepted.

    foreach (['{"end_date":"2029-12-31"}' => 'end_date', '{"start_date":"2030-02-01"}' => 'end_date', '{"start_date":"2030-01-05 10:00:00","end_date":"2030-01-05 10:00:00"}' => 'end_date', '{"start_date":"0999-01-01"}' => 'start_date', '{"end_date":5}' => 'end_date', '{"start_date":""}' => 'start_date'] as $body => $field) // Each refusal.
    {
        $reply = g2mlSync_put($f, $code, $body); // Call.
        assert_same(422, $reply['status'], $body); // Refused.
        assert_same($field, $reply['body']['error']['field'], $body); // Naming it.
    }

    assert_same('2030-01-01 00:00:00', g2mlSync_column($db, $code, 'startDate')); // Unchanged.

    $cleared = g2mlSync_put($f, $code, '{"start_date":null,"end_date":null}'); // Null clears.
    assert_same(200, $cleared['status']); // Saved.
    assert_same(null, g2mlSync_column($db, $code, 'startDate')); // Gone.
    assert_same(null, g2mlSync_column($db, $code, 'endDate')); // Gone.
});

test('#441: a create and a bulk row take dates too', function () use ($db): void // One case.
{
    $f = g2mlPipe_key($db); // Owner and key.

    $made = g2mlPipe_call($f['key'], 'POST', 'urls', '{"destination_url":"https://example.com/d","start_date":"2030-03-01","end_date":"2030-03-02"}'); // With dates.
    assert_same(201, $made['status'], json_encode($made['body'])); // Made.
    assert_same('2030-03-02 23:59:59', g2mlSync_column($db, $made['body']['data']['short_code'], 'endDate')); // The end of that day.

    $wrong = g2mlPipe_call($f['key'], 'POST', 'urls', '{"destination_url":"https://example.com/d","start_date":"2030-03-02","end_date":"2030-03-01"}'); // Backwards.
    assert_same(422, $wrong['status']); // Refused.

    $bulk = g2mlPipe_call($f['key'], 'POST', 'urls/bulk', '{"items":[{"destination_url":"https://example.com/b","end_date":"2030-04-01"},{"destination_url":"https://example.com/b","start_date":"soon"}]}'); // One good, one bad.
    assert_same(201, $bulk['status']); // Processed.
    $rows = $bulk['body']['data']['results']; // Per row.
    assert_same('2030-04-01 23:59:59', g2mlSync_column($db, $rows[0]['short_code'], 'endDate')); // Saved.
    assert_same('validation_failed', $rows[1]['error_code']); // Refused.
    assert_same(2, (int) g2mlReview_value($db, 'SELECT COUNT(*) FROM `tblShortURLs` WHERE `createdByUserUID` = ' . $f['user'])); // Two links only.
});

test('#441: a link is switched off and on again', function () use ($db): void // One case.
{
    $f    = g2mlPipe_key($db); // Owner and key.
    $code = g2mlSync_link($db, $f, 'onoff'); // A link.

    $off = g2mlSync_put($f, $code, '{"is_active":false}'); // Off.
    assert_same(200, $off['status'], json_encode($off['body'])); // Saved.
    assert_false($off['body']['data']['is_active']); // Off.

    $on = g2mlSync_put($f, $code, '{"is_active":true}'); // On.
    assert_same(200, $on['status'], json_encode($on['body'])); // Saved.
    assert_true($on['body']['data']['is_active']); // On.

    assert_same(200, g2mlSync_put($f, $code, '{"is_active":true}')['status']); // Already on is fine.

    foreach (['{"is_active":"true"}', '{"is_active":1}', '{"is_active":null}'] as $body) // Only true or false.
    {
        $reply = g2mlSync_put($f, $code, $body); // Call.
        assert_same(422, $reply['status'], $body); // Refused.
        assert_same('is_active', $reply['body']['error']['field'], $body); // Naming it.
    }
});

test('#441: a staff-blocked link is not switched on, and nothing else in the call is saved', function () use ($db): void // One case.
{
    $f    = g2mlPipe_key($db); // Owner and key.
    $code = g2mlSync_link($db, $f, 'held', ', `isActive` = 0, `staffPreviousIsActive` = 1, `staffDisabledAt` = UTC_TIMESTAMP()'); // Blocked.

    $reply = g2mlSync_put($f, $code, '{"is_active":true,"title":"No","tags":["no"]}'); // Try.
    assert_same(409, $reply['status']); // Refused.
    assert_same('link_blocked_by_staff', $reply['body']['error']['error_code']); // Why.
    assert_same(null, g2mlSync_column($db, $code, 'title')); // Nothing saved.
    assert_same('0', g2mlSync_column($db, $code, 'isActive')); // Still off.

    assert_same(200, g2mlSync_put($f, $code, '{"is_active":false}')['status']); // Switching off is allowed,
    assert_same('0', g2mlSync_column($db, $code, 'staffPreviousIsActive')); // and it stays off when the block goes.
});

test('#441: a block saved between the read and the write wins', function () use ($db): void // One case.
{
    $f    = g2mlPipe_key($db); // Owner and key.
    $code = g2mlSync_link($db, $f, 'race', ', `isActive` = 0'); // Off.

    g2ml_apiurls_test_exec($db, 'START TRANSACTION'); // Staff are saving a block.
    g2ml_apiurls_test_exec($db, "UPDATE `tblShortURLs` SET `staffPreviousIsActive` = `isActive`, `staffDisabledAt` = UTC_TIMESTAMP() WHERE `shortCode` = '" . $code . "'"); // Not yet saved.

    $pipes   = []; // Filled below.
    $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/fixtures/switch_on_worker.php', $code, (string) $f['user'], (string) $f['uid']], [1 => ['pipe', 'w']], $pipes); // The call.
    sleep(3); // Long enough to read the link and wait to write it.
    g2ml_apiurls_test_exec($db, 'COMMIT'); // The block is saved.

    $answer = trim((string) stream_get_contents($pipes[1])); // What it was told.
    fclose($pipes[1]); // Finished reading.
    proc_close($process); // Wait for it to end.

    assert_same('409 link_blocked_by_staff', $answer); // Refused.
    assert_same('0', g2mlSync_column($db, $code, 'isActive')); // Still off.
    assert_same(null, g2mlSync_column($db, $code, 'title')); // Nothing saved.
});

test('#441: switching on keeps to the link limit, and saves nothing when it is full or busy', function () use ($db): void // One case.
{
    $made = g2mlReview_org($db); // A Free-plan organisation with one link.
    $org  = $made['org']; // Its handle.
    g2ml_apiurls_test_exec($db, "UPDATE `tblShortURLs` SET `isActive` = 0 WHERE `urlUID` = " . $made['urlUID']); // Its link is off.
    $context = ['body' => ['is_active' => true, 'title' => 'After'], 'routeParams' => ['code' => $made['code']]]; // Switch it on.
    $call    = function () use ($made, $context) { return g2ml_apiHandleUrlsUpdate($made['keyRow'], $context); }; // The call.

    $rows = []; // Fill the plan.

    for ($i = 0; $i < 50; $i++) // The Free plan's number.
    {
        $rows[] = "('" . $org . "', 'full" . $i . $org . "', 'https://example.com/f')"; // One link.
    }

    g2ml_apiurls_test_exec($db, 'INSERT INTO `tblShortURLs` (`orgHandle`, `shortCode`, `destinationURL`) VALUES ' . implode(', ', $rows)); // All at once.

    $full = g2mlReview_handle($call); // Try.
    assert_same(403, $full['status']); // Full.
    assert_same('link_limit_reached', $full['code']); // Why.
    assert_same('Before', g2mlReview_value($db, 'SELECT `title` FROM `tblShortURLs` WHERE `urlUID` = ' . $made['urlUID'])); // Nothing saved.

    g2ml_apiurls_test_exec($db, "UPDATE `tblShortURLs` SET `isActive` = 0 WHERE `orgHandle` = '" . $org . "'"); // Room again.
    $gate = g2ml_linkLimitOpen($org, null); // Somebody else is creating for this organisation.

    try // Let go whatever happens.
    {
        $pipes   = []; // Filled below.
        $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/fixtures/switch_on_worker.php', $made['code'], (string) $made['user'], (string) $made['keyRow']['apiKeyUID'], $org], [1 => ['pipe', 'w']], $pipes); // Another connection.
        $answer  = trim((string) stream_get_contents($pipes[1])); // What it was told.
        fclose($pipes[1]); // Finished reading.
        proc_close($process); // Wait for it to end.
        assert_same('503 link_limit_busy', $answer); // Try again.
    }
    finally // Always.
    {
        g2ml_linkLimitClose($gate); // Let go.
    }

    assert_same('Before', g2mlReview_value($db, 'SELECT `title` FROM `tblShortURLs` WHERE `urlUID` = ' . $made['urlUID'])); // Nothing saved.
    assert_same(200, g2mlReview_handle($call)['status']); // With room and nobody else, it works.
    assert_same('1', g2mlReview_value($db, 'SELECT `isActive` FROM `tblShortURLs` WHERE `urlUID` = ' . $made['urlUID'])); // On.
});

test('#441: a block saved after the first read refuses a call that only switches on', function () use ($db): void // One case.
{
    $f     = g2mlPipe_key($db); // Owner and key.
    $code  = g2mlSync_link($db, $f, 'late', ', `isActive` = 0'); // Off.
    $other = g2ml_test_connect(getenv('G2ML_TEST_DB_SOCKET'), g2ml_test_env('G2ML_TEST_DB_HOST', '127.0.0.1'), (int) g2ml_test_env('G2ML_TEST_DB_PORT', '3306'), g2ml_test_env('G2ML_TEST_DB_NAME', 'mwtools_Go2MyLink'), g2ml_test_env('G2ML_TEST_DB_USER', 'root'), g2ml_test_env('G2ML_TEST_DB_PASS', '')); // A second connection.
    assert_true($other !== null); // Connected.

    // The call reads the link first and our short domains second: holding the
    // domains' table stops it between the two.
    g2ml_apiurls_test_exec($other, 'LOCK TABLES `tblOrgShortDomains` WRITE'); // Hold it there.
    $pipes   = []; // Filled below.
    $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/fixtures/switch_on_worker.php', $code, (string) $f['user'], (string) $f['uid'], '[default]', '{"is_active":true}'], [1 => ['pipe', 'w']], $pipes); // Only switching on.
    sleep(3); // Long enough to read the link and wait.
    g2ml_apiurls_test_exec($db, "UPDATE `tblShortURLs` SET `staffPreviousIsActive` = `isActive`, `staffDisabledAt` = UTC_TIMESTAMP() WHERE `shortCode` = '" . $code . "'"); // Staff block it.
    g2ml_apiurls_test_exec($other, 'UNLOCK TABLES'); // The call goes on.
    $other->close(); // Finished.

    $answer = trim((string) stream_get_contents($pipes[1])); // What it was told.
    fclose($pipes[1]); // Finished reading.
    proc_close($process); // Wait for it to end.

    assert_same('409 link_blocked_by_staff', $answer); // Refused, not "saved".
    assert_same('0', g2mlSync_column($db, $code, 'isActive')); // Still off.
});

test('#441: seed 145 updates the help words about urls:write, and keeps words the owner changed', function () use ($db): void // One case.
{
    $key   = "`localeCode` = 'en-GB' AND `translationKey` = 'help.api.s4_urls_write_desc'"; // The row.
    $read  = 'SELECT `translationValue` FROM `tblTranslations` WHERE ' . $key; // Its words.
    $new   = (string) g2mlReview_value($db, $read); // As a fresh install has them.
    $seed  = dirname(__DIR__, 2) . '/web/_sql/seeds/145_api_write_scope_words.sql'; // The update for older databases.
    $write = function (string $words) use ($db, $key): void // Put these words in the row.
    {
        g2ml_apiurls_test_exec($db, "UPDATE `tblTranslations` SET `translationValue` = '" . $db->real_escape_string($words) . "' WHERE " . $key); // Set them.
    };

    assert_contains('switch', $new); // Seed 022 has the true words.
    assert_true(is_file($seed), 'seed 145 is missing'); // The update exists.

    // The seed names the live database; run its statement on the test one.
    $sql = (string) preg_replace('/^USE `[^`]+`;$/m', '', (string) file_get_contents($seed)); // Without the USE line.
    $run = function () use ($db, $sql): void // Run the seed.
    {
        assert_true($db->multi_query($sql), $db->error); // Every statement.

        while ($db->more_results() && $db->next_result()) // Read them all.
        {
        }
    };

    try // Leave the words as they were.
    {
        $write('create new links and change the destination of existing ones.'); // As an older database has them.
        $run(); // Update.
        assert_same($new, g2mlReview_value($db, $read)); // The same as a fresh install.

        $write('our own words'); // The owner's edit.
        $run(); // Again.
        assert_same('our own words', g2mlReview_value($db, $read)); // Kept.
    }
    finally // Always.
    {
        $write($new); // As before.
    }
});
