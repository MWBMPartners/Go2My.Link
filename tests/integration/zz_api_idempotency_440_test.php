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
 * 🧪 Integration tests — safe retries with Idempotency-Key (#440)
 * ============================================================================
 *
 * A create sent twice with the same Idempotency-Key makes one link and gives
 * the same answer. Most checks go over HTTP to the copy of the site that
 * debug_access_test.php makes; it borrows helpers from
 * zz_api_pipeline_437_test.php and the two zz_api_unreadable files.
 *
 * Needs migration 067 (schema/067_api_idempotency.sql).
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #440
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

// Do nothing when the test runner has not given a database connection.
if (!isset($db) || !($db instanceof mysqli)) // Nothing to test against.
{
    return; // Stop reading this file.
}

require_once dirname(__DIR__, 2) . '/web/_functions/api_idempotency.php'; // The code under test.

/**
 * Send one create with an Idempotency-Key.
 *
 * @param  string $key    The API key.
 * @param  string $name   The Idempotency-Key value.
 * @param  string $body   The raw JSON body.
 * @param  string $route  "urls" or "urls/bulk".
 * @return array{status: int, headers: string, body: array<string, mixed>}
 */
function g2mlIdem_post(string $key, string $name, string $body, string $route = 'urls'): array // A helper for this test.
{
    return g2mlPipe_call($key, 'POST', $route, $body, 'Idempotency-Key: ' . $name . "\r\n"); // With the header.
}

/**
 * The error name of a reply, or ''.
 */
function g2mlIdem_error(array $reply): string // A helper for this test.
{
    if (!isset($reply['body']['error']['error_code'])) // Not a refusal.
    {
        return ''; // None.
    }

    return (string) $reply['body']['error']['error_code']; // Its name.
}

/**
 * One column of the stored row for a key and name, newest first.
 */
function g2mlIdem_column(mysqli $db, int $apiKeyUID, string $name, string $column): ?string // A helper for this test.
{
    return g2mlReview_value($db, 'SELECT `' . $column . '` FROM `tblAPIIdempotency` WHERE `apiKeyUID` = ' . $apiKeyUID . " AND `keyHash` = '" . hash('sha256', $name) . "' ORDER BY `idempotencyUID` DESC LIMIT 1"); // Read it.
}

test('#440: the same key and body make one link and get the same answer', function () use ($db): void // One case.
{
    $f    = g2mlPipe_key($db); // Owner and key.
    $body = '{"destination_url":"https://example.com/idem","title":"Once"}'; // The call.

    $first  = g2mlIdem_post($f['key'], 'same-1', $body); // The call.
    $second = g2mlIdem_post($f['key'], 'same-1', '{ "title":"Once", "destination_url":"https://example.com/idem" }'); // Sent again, keys in another order.

    assert_same(201, $first['status'], json_encode($first['body'])); // Made.
    assert_same(201, $second['status'], json_encode($second['body'])); // The same status.
    assert_same($first['body']['data'], $second['body']['data']); // The same data.
    assert_same('', g2mlPipe_header($first['headers'], 'Idempotency-Replayed')); // Not a replay.
    assert_same('true', g2mlPipe_header($second['headers'], 'Idempotency-Replayed')); // A replay, said so.
    assert_not_same($first['body']['meta']['requestId'], $second['body']['meta']['requestId']); // Its own id.
    assert_same(1, g2mlPipe_count($db, $f['uid'])); // One link only.
    assert_same(null, g2mlPipe_logged($db, $second['body']['meta']['requestId'])['requestBody']); // A replay's body is not kept again.

    $other = g2mlPipe_key($db); // Another key.
    assert_same('', g2mlPipe_header(g2mlIdem_post($other['key'], 'same-1', $body)['headers'], 'Idempotency-Replayed')); // Names belong to one key.
});

test('#440: the same key with a different body or route is refused', function () use ($db): void // One case.
{
    $f = g2mlPipe_key($db); // Owner and key.

    assert_same(201, g2mlIdem_post($f['key'], 'diff-1', '{"destination_url":"https://example.com/a"}')['status']); // Made.

    $changed = g2mlIdem_post($f['key'], 'diff-1', '{"destination_url":"https://example.com/b"}'); // Another destination.
    assert_same(409, $changed['status']); // Refused.
    assert_same('idempotency_key_reused', g2mlIdem_error($changed)); // Why.

    $bulk = g2mlIdem_post($f['key'], 'diff-1', '{"destination_url":"https://example.com/a"}', 'urls/bulk'); // The same body to the other route.
    assert_same('idempotency_key_reused', g2mlIdem_error($bulk)); // Refused too.
    assert_same(1, g2mlPipe_count($db, $f['uid'])); // Nothing more was made.
});

test('#440: a header that is not 1 to 255 visible characters is refused', function () use ($db): void // One case.
{
    $f = g2mlPipe_key($db); // Owner and key.

    foreach (['', 'two words', str_repeat('k', 256), "caf\xc3\xa9"] as $name) // Each bad value.
    {
        $reply = g2mlIdem_post($f['key'], $name, '{"destination_url":"https://example.com/h"}'); // Call over HTTP.
        assert_same(400, $reply['status'], 'value "' . $name . '"'); // Refused.
        assert_same('idempotency_key_invalid', g2mlIdem_error($reply), $name); // Why.
    }

    assert_same(0, g2mlPipe_count($db, $f['uid'])); // Nothing made.
    assert_same(201, g2mlIdem_post($f['key'], str_repeat('k', 255), '{"destination_url":"https://example.com/h"}')['status']); // 255 is allowed.
});

test('#440: a bulk reply is replayed whole, failed rows included', function () use ($db): void // One case.
{
    $f    = g2mlPipe_key($db); // Owner and key.
    $body = '{"items":[{"destination_url":"https://example.com/one"},{"destination_url":""}]}'; // One good row, one bad.

    $first  = g2mlIdem_post($f['key'], 'bulk-1', $body, 'urls/bulk'); // The call.
    $second = g2mlIdem_post($f['key'], 'bulk-1', $body, 'urls/bulk'); // Again.

    assert_same(201, $first['status']); // Processed.
    assert_false($first['body']['data']['results'][1]['success']); // The bad row failed.
    assert_same($first['body']['data'], $second['body']['data']); // The same rows.
    assert_same('true', g2mlPipe_header($second['headers'], 'Idempotency-Replayed')); // Said so.
    assert_same(1, g2mlPipe_count($db, $f['uid'])); // One link.
});

test('#440: a refusal or a 503 frees the key; an unexpected fault does not', function () use ($db): void // One case.
{
    $f    = g2mlPipe_key($db); // Owner and key.
    $body = '{"destination_url":"https://example.com/freed"}'; // A good call.

    assert_same(422, g2mlIdem_post($f['key'], 'free-1', '{"destination_url":""}')['status']); // Refused.
    assert_same(201, g2mlIdem_post($f['key'], 'free-1', $body)['status']); // The name is free for a corrected body.

    g2mlFault_while($db, 'INSERT', 'tblShortURLs', 1205, function () use ($f, $body): void // While writes fail.
    {
        assert_same(503, g2mlIdem_post($f['key'], 'free-2', $body)['status']); // "Try again".
    });

    $again = g2mlIdem_post($f['key'], 'free-2', $body); // The same call again.
    assert_same(201, $again['status']); // It is made now.
    assert_same('', g2mlPipe_header($again['headers'], 'Idempotency-Replayed')); // A new call, not a replay.

    $file    = g2mlDebugTest_site()['web'] . '/Go2My.Link/public_html/api/v1/handlers/urls.php'; // The copy's own handler.
    $before  = (string) file_get_contents($file); // As it is.
    $broken  = str_replace("function g2ml_apiHandleUrlsCreate(array \$keyRow, array \$context): array\n{\n", "function g2ml_apiHandleUrlsCreate(array \$keyRow, array \$context): array\n{\n    throw new RuntimeException('broken for #440');\n", $before); // A handler that breaks.

    assert_not_same($before, $broken, 'the handler was not found to break'); // The change took.

    try // Put it back whatever happens.
    {
        file_put_contents($file, $broken); // Break it.
        assert_same(500, g2mlIdem_post($f['key'], 'free-3', $body)['status']); // An unexpected fault.
    }
    finally // Always.
    {
        file_put_contents($file, $before); // Mend it.
    }

    $after = g2mlIdem_post($f['key'], 'free-3', $body); // The same call again.
    assert_same(409, $after['status']); // Nobody knows whether a link was made.
    assert_same('idempotency_unfinished', g2mlIdem_error($after)); // Why.
});

test('#440: a call still running is "in progress"; one that stopped is "unfinished"', function () use ($db): void // One case.
{
    $f    = g2mlPipe_key($db); // Owner and key.
    $body = '{"destination_url":"https://example.com/running"}'; // The call.
    $lock = str_replace('?', "'" . $f['uid'] . '|' . hash('sha256', 'run-1') . "'", G2ML_API_IDEMPOTENCY_LOCK_NAME_SQL); // The name's lock.

    assert_same('1', g2mlReview_value($db, 'SELECT GET_LOCK(' . $lock . ', 0)')); // As if another call held it.

    try // Let go whatever happens.
    {
        $busy = g2mlIdem_post($f['key'], 'run-1', $body); // The call.
        assert_same(409, $busy['status']); // Refused.
        assert_same('idempotency_in_progress', g2mlIdem_error($busy)); // Why.
        assert_same('5', g2mlPipe_header($busy['headers'], 'Retry-After')); // When to ask again.
    }
    finally // Always.
    {
        g2mlReview_value($db, 'SELECT RELEASE_LOCK(' . $lock . ')'); // Let go.
    }

    $gate = g2ml_apiIdempotencyOpen($f['uid'], 'run-2', g2ml_apiIdempotencyRequestHash('urls', ['destination_url' => 'https://example.com/running'], $body)); // Claim it.
    assert_same('claimed', $gate['state']); // Ours.
    g2ml_apiIdempotencyClose($gate); // Stop without storing, as a process that died would.

    $stopped = g2mlIdem_post($f['key'], 'run-2', $body); // The call.
    assert_same(409, $stopped['status']); // Refused.
    assert_same('idempotency_unfinished', g2mlIdem_error($stopped)); // Why.
    assert_same(0, g2mlPipe_count($db, $f['uid'])); // Nothing made.
});

test('#440: two claims at the same moment cannot both win', function () use ($db): void // One case.
{
    $f         = g2mlPipe_key($db); // Owner and key.
    $startAt   = microtime(true) + 1.0; // Time for every process to be ready.
    $processes = []; // The workers.

    for ($i = 0; $i < 10; $i++) // Ten at once.
    {
        $pipes   = []; // Filled below.
        $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/fixtures/idempotency_worker.php', sprintf('%.4f', $startAt), (string) $f['uid'], 'race-1'], [1 => ['pipe', 'w']], $pipes); // One worker.
        $processes[] = [$process, $pipes[1]]; // Keep it.
    }

    $states = []; // What each was told.

    foreach ($processes as [$process, $pipe]) // Each worker.
    {
        $states[] = trim((string) stream_get_contents($pipe)); // Its answer.
        fclose($pipe); // Finished reading.
        proc_close($process); // Wait for it to end.
    }

    $counts = array_count_values($states); // How many of each.

    assert_same(1, $counts['claimed'], json_encode($counts)); // Exactly one.
    assert_same([], array_diff(array_keys($counts), ['claimed', 'in_progress', 'replay']), json_encode($counts)); // The rest wait or replay.
});

test('#440: a missing table refuses a call that sends the header, and only that call', function () use ($db): void // One case.
{
    $f    = g2mlPipe_key($db); // Owner and key.
    $body = '{"destination_url":"https://example.com/notable"}'; // The call.

    g2mlUnreadable_withoutTable($db, 'tblAPIIdempotency', function () use ($db, $f, $body): void // As before migration 067.
    {
        $reply = g2mlIdem_post($f['key'], 'table-1', $body); // With the header.
        assert_same(503, $reply['status']); // Never ignored silently.
        assert_same('service_unavailable', g2mlIdem_error($reply)); // "Try again".
        assert_same(0, g2mlPipe_count($db, $f['uid'])); // Nothing made.
        assert_same(201, g2mlPipe_call($f['key'], 'POST', 'urls', $body)['status']); // Without it, as ever.
    });
});

test('#440: a replay does not meet the hourly limit on links', function () use ($db): void // One case.
{
    $f    = g2mlPipe_key($db); // Owner and key.
    $body = '{"destination_url":"https://example.com/full"}'; // The call.

    assert_same(201, g2mlIdem_post($f['key'], 'full-1', $body)['status']); // Made.
    g2mlPipe_links($db, $f['uid'], 1000, 60); // The hour is full now.

    assert_same(201, g2mlIdem_post($f['key'], 'full-1', $body)['status']); // The replay still answers.
    assert_same('create_limit_hourly', g2mlIdem_error(g2mlIdem_post($f['key'], 'full-2', $body))); // A new call is refused.
    assert_same('create_limit_hourly', g2mlIdem_error(g2mlIdem_post($f['key'], 'full-2', $body))); // And its name was freed, not left unfinished.
});

test('#440: after 24 hours the reply is emptied, the row kept and the name free again', function () use ($db): void // One case.
{
    $f    = g2mlPipe_key($db); // Owner and key.
    $body = '{"destination_url":"https://example.com/old"}'; // The call.
    $old  = 'UPDATE `tblAPIIdempotency` SET `expiresAt` = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE `apiKeyUID` = ' . $f['uid']; // Age this key's rows.
    $rows = 'SELECT COUNT(*) FROM `tblAPIIdempotency` WHERE `apiKeyUID` = ' . $f['uid']; // Count them.
    $held = $rows . ' AND (`replyData` IS NOT NULL OR `activeKeyHash` IS NOT NULL)'; // Rows still holding something.

    g2mlIdem_post($f['key'], 'age-1', $body); // Made.
    assert_same('1', g2mlReview_value($db, $held)); // Held for now.
    g2ml_apiurls_test_exec($db, $old); // A day passes.

    $again = g2mlIdem_post($f['key'], 'age-1', $body); // The same name.
    assert_same(201, $again['status']); // A new call.
    assert_same('', g2mlPipe_header($again['headers'], 'Idempotency-Replayed')); // Not a replay.
    assert_same('2', g2mlReview_value($db, $rows)); // The old row is kept.
    assert_same('1', g2mlReview_value($db, $held)); // And emptied.
    assert_same(2, g2mlPipe_count($db, $f['uid'])); // Two links.

    g2ml_apiurls_test_exec($db, $old); // Another day passes.
    $report = g2ml_apiIdempotencyEmptyExpired(500, microtime(true) + 10); // The timed job's part.

    assert_false(isset($report['error']), json_encode($report)); // It worked.
    assert_same('0', g2mlReview_value($db, $held)); // Nothing left.
    assert_same('2', g2mlReview_value($db, $rows)); // Every row kept.

    $cron = g2ml_cronRunRetentionJob(10, 500, false); // The job itself.
    assert_true(isset($cron['idempotency']), 'the timed job does not report it'); // It runs there.
});

test('#440: erasing a link or the account empties the stored reply', function () use ($db): void // One case.
{
    $f    = g2mlPipe_key($db); // Owner and key.
    $code = 'idem-' . $f['uid']; // A code of its own.
    $body = '{"destination_url":"https://example.com/erase-me","custom_code":"' . $code . '"}'; // The call.
    $bulk = '{"items":[{"destination_url":"https://example.com/bulk-erase","custom_code":"' . $code . 'b"}]}'; // A bulk one.

    assert_same(201, g2mlIdem_post($f['key'], 'erase-1', $body)['status']); // Made.
    assert_same(201, g2mlIdem_post($f['key'], 'erase-2', $bulk, 'urls/bulk')['status']); // Made.
    assert_contains('erase-me', (string) g2mlIdem_column($db, $f['uid'], 'erase-1', 'replyData')); // The address is held.

    foreach ([$code, $code . 'b'] as $erased) // Both links.
    {
        $done = g2ml_linkErase($erased, '[default]', $f['user'], $f['uid'], null, null, 'test-request'); // Erase it.
        assert_same('erased', $done['outcome'], json_encode($done)); // It worked.
    }

    assert_same(null, g2mlIdem_column($db, $f['uid'], 'erase-1', 'replyData')); // Emptied.
    assert_same(null, g2mlIdem_column($db, $f['uid'], 'erase-2', 'replyData')); // Emptied.

    $replay = g2mlIdem_post($f['key'], 'erase-1', $body); // Sent again.
    assert_same(409, $replay['status']); // Never made a second time.
    assert_same('idempotency_reply_removed', g2mlIdem_error($replay)); // Why.

    assert_same(201, g2mlIdem_post($f['key'], 'account-1', '{"destination_url":"https://example.com/account"}')['status']); // Made.
    g2ml_eraseAPIKeys($db, $f['user']); // Account erasure's part.
    assert_same('0', g2mlReview_value($db, "SELECT COUNT(*) FROM `tblAPIIdempotency` WHERE `keyHash` = '" . hash('sha256', 'account-1') . "' AND `replyData` IS NOT NULL")); // Emptied.
    assert_same('1', g2mlReview_value($db, "SELECT COUNT(*) FROM `tblAPIIdempotency` WHERE `keyHash` = '" . hash('sha256', 'account-1') . "'")); // The row is kept.
});

/**
 * Run a step while saving one link fails as a lost database connection does: the
 * database answers with the given error number, only for destinations that hold
 * the word "lost".
 */
function g2mlIdem_whileLost(mysqli $db, int $number, callable $callback): void // A helper for this test.
{
    g2ml_apiurls_test_exec($db, "CREATE TRIGGER `g2ml_lost_440` BEFORE INSERT ON `tblShortURLs` FOR EACH ROW BEGIN IF NEW.`destinationURL` LIKE '%lost%' THEN SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = " . $number . '; END IF; END'); // The fault.

    try // Always remove it again.
    {
        $callback(); // The step.
    }
    finally // Always.
    {
        g2ml_apiurls_test_exec($db, 'DROP TRIGGER `g2ml_lost_440`'); // Mend it.
    }
}

test('#440: a connection lost while a link is saved leaves the outcome unknown, not free to repeat', function () use ($db): void // One case.
{
    $f    = g2mlPipe_key($db); // Owner and key.
    $body = '{"destination_url":"https://example.com/lost"}'; // The call.

    foreach ([2006, 2013, 2055, 4031] as $number) // Every "connection is gone" number.
    {
        $name  = 'lost-' . $number; // Its own name.
        $reply = []; // Filled inside.

        g2mlIdem_whileLost($db, $number, function () use (&$reply, $f, $name, $body): void // While saving fails.
        {
            $reply = g2mlIdem_post($f['key'], $name, $body); // The call.
        });

        assert_same(500, $reply['status'], $number . ' ' . json_encode($reply['body'])); // Not "try again".
        assert_same('create_outcome_unknown', g2mlIdem_error($reply), (string) $number); // Why.

        $again = g2mlIdem_post($f['key'], $name, $body); // The same call again.
        assert_same(409, $again['status'], $number . ' ' . json_encode($again['body'])); // Never run twice.
        assert_same('idempotency_unfinished', g2mlIdem_error($again), (string) $number); // Why.
    }

    assert_same(0, g2mlPipe_count($db, $f['uid'])); // The repeats made nothing.
});

test('#440: a bulk row whose connection was lost says so, and the whole call is not replayed as finished', function () use ($db): void // One case.
{
    $f     = g2mlPipe_key($db); // Owner and key.
    $body  = '{"items":[{"destination_url":"https://example.com/lost-row"},{"destination_url":"https://example.com/fine-row"}]}'; // One of each.
    $reply = []; // Filled inside.

    g2mlIdem_whileLost($db, 2013, function () use (&$reply, $f, $body): void // While one row fails.
    {
        $reply = g2mlIdem_post($f['key'], 'lost-bulk', $body, 'urls/bulk'); // The call.
    });

    assert_same(201, $reply['status'], json_encode($reply['body'])); // Processed.
    assert_same('create_outcome_unknown', $reply['body']['data']['results'][0]['error_code']); // Its own name.
    assert_contains('may or may not', $reply['body']['data']['results'][0]['error']); // And its own words.
    assert_true($reply['body']['data']['results'][1]['success']); // The other row was made.

    $again = g2mlIdem_post($f['key'], 'lost-bulk', $body, 'urls/bulk'); // Again.
    assert_same(409, $again['status'], json_encode($again['body'])); // Refused.
    assert_same('idempotency_unfinished', g2mlIdem_error($again)); // Check first.
    assert_same(1, g2mlPipe_count($db, $f['uid'])); // Nothing more was made.
});

test('#440: a finished call is replayed without the lock and without a duplicate-key error', function () use ($db): void // One case.
{
    $f    = g2mlPipe_key($db); // Owner and key.
    $body = '{"destination_url":"https://example.com/finished"}'; // The call.

    assert_same(201, g2mlIdem_post($f['key'], 'done-1', $body)['status']); // Made.

    $lock = str_replace('?', "'" . $f['uid'] . '|' . hash('sha256', 'done-1') . "'", G2ML_API_IDEMPOTENCY_LOCK_NAME_SQL); // The name's lock.
    assert_same('1', g2mlReview_value($db, 'SELECT GET_LOCK(' . $lock . ', 0)')); // As if another repeat held it.

    try // Let go whatever happens.
    {
        $replay = g2mlIdem_post($f['key'], 'done-1', $body); // The repeat.
        assert_same(201, $replay['status'], json_encode($replay['body'])); // Not "still running".
        assert_same('true', g2mlPipe_header($replay['headers'], 'Idempotency-Replayed')); // Replayed.
    }
    finally // Always.
    {
        g2mlReview_value($db, 'SELECT RELEASE_LOCK(' . $lock . ')'); // Let go.
    }

    $GLOBALS['_g2ml_last_errno'] = 0; // No error before the repeat.
    $gate                        = g2ml_apiIdempotencyOpen($f['uid'], 'done-1', g2ml_apiIdempotencyRequestHash('urls', ['destination_url' => 'https://example.com/finished'], $body)); // Repeat it here.
    assert_same('replay', $gate['state']); // Answered from the row.
    assert_same(0, dbLastErrno()); // No insert was tried and refused.
});

test('#440: the request fingerprint is blanked whenever the name is freed', function () use ($db): void // One case.
{
    $f    = g2mlPipe_key($db); // Owner and key.
    $body = '{"destination_url":"https://example.com/blank"}'; // The call.
    $held = 'SELECT COUNT(*) FROM `tblAPIIdempotency` WHERE `apiKeyUID` = ' . $f['uid'] . " AND `activeKeyHash` IS NULL AND `requestHash` <> ''"; // Freed rows still holding it.
    $old  = 'UPDATE `tblAPIIdempotency` SET `expiresAt` = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE `apiKeyUID` = ' . $f['uid']; // Age the rows.

    assert_same(422, g2mlIdem_post($f['key'], 'blank-1', '{"destination_url":""}')['status']); // A refusal frees it.
    assert_same('0', g2mlReview_value($db, $held)); // Blanked.

    g2mlIdem_post($f['key'], 'blank-2', $body); // Made.
    g2ml_apiurls_test_exec($db, $old); // A day passes.
    g2mlIdem_post($f['key'], 'blank-2', $body); // The name is taken again.
    assert_same('0', g2mlReview_value($db, $held)); // The old row is blank.

    g2ml_apiurls_test_exec($db, $old); // Another day.
    g2ml_apiIdempotencyEmptyExpired(500, microtime(true) + 10); // The timed job.
    assert_same('0', g2mlReview_value($db, $held)); // Blank.

    g2mlIdem_post($f['key'], 'blank-3', $body); // Made.
    g2ml_eraseAPIKeys($db, $f['user']); // Account erasure's part.
    assert_same('0', g2mlReview_value($db, $held)); // Blank.
});

test('#440: a reply whose links cannot be checked for erasure is emptied and left unfinished, not "removed"', function () use ($db): void // One case.
{
    $f    = g2mlPipe_key($db); // Owner and key.
    $body = '{"destination_url":"https://example.com/unchecked"}'; // The call.
    $hash = g2ml_apiIdempotencyRequestHash('urls', ['destination_url' => 'https://example.com/unchecked'], $body); // Its fingerprint.
    $gate = g2ml_apiIdempotencyOpen($f['uid'], 'unchecked-1', $hash); // Claim the name.
    assert_same('claimed', $gate['state']); // Ours.

    g2mlUnreadable_withoutLinkID($db, function () use ($gate): void // While the erased check cannot be read.
    {
        g2ml_apiIdempotencyStore($gate, '[default]', ['short_code' => 'unchecked-1'], 201); // Keep the reply.
    });

    assert_same('unfinished', g2mlIdem_column($db, $f['uid'], 'unchecked-1', 'state')); // Not "done".
    assert_same(null, g2mlIdem_column($db, $f['uid'], 'unchecked-1', 'replyData')); // Nothing kept that might be erased.
    assert_same('unfinished', g2ml_apiIdempotencyOpen($f['uid'], 'unchecked-1', $hash)['state']); // The caller checks the list.
});

test('#440: a reply that names an erased link and cannot be emptied is not marked finished', function () use ($db): void // One case.
{
    $f    = g2mlPipe_key($db); // Owner and key.
    $code = 'gone-' . $f['uid']; // A link of its own.
    $body = '{"destination_url":"https://example.com/stuck"}'; // The call.
    $hash = g2ml_apiIdempotencyRequestHash('urls', ['destination_url' => 'https://example.com/stuck'], $body); // Its fingerprint.
    g2ml_apiurls_test_exec($db, "INSERT INTO `tblShortURLs` (`orgHandle`, `shortCode`, `destinationURL`, `createdByUserUID`, `isActive`, `erasedAt`) VALUES ('[default]', '" . $code . "', NULL, " . $f['user'] . ', 0, NOW())'); // Erased while the call ran.
    $gate = g2ml_apiIdempotencyOpen($f['uid'], 'stuck-1', $hash); // Claim the name.
    assert_same('claimed', $gate['state']); // Ours.
    g2ml_apiurls_test_exec($db, 'CREATE TRIGGER `g2ml_stuck_440` BEFORE UPDATE ON `tblAPIIdempotency` FOR EACH ROW BEGIN IF NEW.`emptiedAt` IS NOT NULL AND OLD.`emptiedAt` IS NULL THEN SIGNAL SQLSTATE \'45000\' SET MYSQL_ERRNO = 1205; END IF; END'); // Emptying fails.

    try // Always remove it again.
    {
        g2ml_apiIdempotencyStore($gate, '[default]', ['short_code' => $code], 201); // Keep the reply.
    }
    finally // Always.
    {
        g2ml_apiurls_test_exec($db, 'DROP TRIGGER `g2ml_stuck_440`'); // Mend it.
    }

    assert_same('unfinished', g2mlIdem_column($db, $f['uid'], 'stuck-1', 'state')); // Not "done".
    assert_same('unfinished', g2ml_apiIdempotencyOpen($f['uid'], 'stuck-1', $hash)['state']); // Never replayed.
});
