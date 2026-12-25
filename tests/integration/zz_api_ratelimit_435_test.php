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
 * 🧪 Integration tests — refused calls and the API's allowances (#435)
 * ============================================================================
 *
 * A call refused with 429 must not use up the per-minute or daily allowance, so
 * that a program which retries gets back in. The daily refusal must give the
 * seconds really left, not always 24 hours.
 *
 * Each case uses its own key number, written straight into the request log.
 * This file sorts after api_v1_urls_test.php, whose helpers it borrows.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.1.0 (#435)
 * ============================================================================
 */

declare(strict_types=1);

// Do nothing when the test runner has not given a database connection.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

/**
 * Make a real key (the log's key column must point at one) and give back a key
 * row for the rate limiter.
 *
 * @param  mysqli   $db
 * @param  int|null $dailyOverride  The key's own daily limit, or null for the organisation's.
 * @return array<string, mixed>
 */
function g2mlLimit435_key(mysqli $db, ?int $dailyOverride): array
{
    $marker = 'u435_' . substr(hash('sha256', (string) microtime(true)), 0, 12); // A new owner each time.
    $user   = g2ml_apiurls_test_insert_user($db, '[default]', $marker);
    $made   = g2ml_apiGenerateKey($user, '[default]', '#435', array('urls:read'), null);
    $keyUID = (int) $made['apiKeyUID'];

    if ($dailyOverride !== null) // Give the key its own daily limit.
    {
        g2ml_apiurls_test_exec($db, 'UPDATE `tblAPIKeys` SET `rateLimitOverride` = ' . $dailyOverride . ' WHERE `apiKeyUID` = ' . $keyUID);
    }

    return array('apiKeyUID' => $keyUID, 'orgHandle' => '[default]', 'rateLimitOverride' => $dailyOverride);
}

/**
 * Put rows into the request log.
 */
function g2mlLimit435_log(mysqli $db, array $keyRow, int $status, int $secondsAgo, int $howMany = 1): void
{
    // One row for each call wanted.
    for ($i = 0; $i < $howMany; $i++)
    {
        g2ml_apiurls_test_exec(
            $db,
            'INSERT INTO `tblAPIRequestLog` (`apiKeyUID`, `endpoint`, `httpMethod`, `responseCode`, `ipAddress`, `createdAt`) '
            . 'VALUES (' . (int) $keyRow['apiKeyUID'] . ", '/api/v1/ping', 'GET', " . $status . ", '203.0.113.135', DATE_SUB(NOW(), INTERVAL " . $secondsAgo . ' SECOND))'
        );
    }
}

// Test: refused calls use neither allowance
test('#435: calls refused with 429 use up neither the daily nor the per-minute allowance', function () use ($db): void
{
    $keyRow = g2mlLimit435_key($db, 2); // Two calls a day.
    g2mlLimit435_log($db, $keyRow, 200, 10);
    g2mlLimit435_log($db, $keyRow, 429, 5, 70); // More refusals than the per-minute limit.

    // Ask the limiter.
    $answer = g2ml_apiCheckRateLimit($keyRow);

    // It is let through.
    assert_true($answer['allowed'], 'One accepted call out of two: the second is allowed');
    assert_same(1, $answer['remaining']);
});

// Test: a client that keeps retrying gets back in
test('#435: a client that keeps retrying recovers once the accepted calls age out', function () use ($db): void
{
    $keyRow = g2mlLimit435_key($db, null); // The organisation's daily limit.
    g2mlLimit435_log($db, $keyRow, 200, 61, 60); // A full minute's worth, a little over a minute ago.
    g2mlLimit435_log($db, $keyRow, 429, 1, 60); // And it has been retrying since.

    // The retries did not keep it out.
    assert_true(g2ml_apiCheckRateLimit($keyRow)['allowed']);
});

// Test: the daily refusal says how long is really left
test('#435: the daily refusal gives the seconds until a counted call ages out', function () use ($db): void
{
    $keyRow = g2mlLimit435_key($db, 2);
    g2mlLimit435_log($db, $keyRow, 200, 82800); // 23 hours ago: frees up in one hour.
    g2mlLimit435_log($db, $keyRow, 200, 3600);
    g2mlLimit435_log($db, $keyRow, 429, 86000); // A refusal, older than both: it must not set the time.

    // Ask the limiter.
    $answer = g2ml_apiCheckRateLimit($keyRow);

    // Refused, by the daily limit, for about an hour.
    assert_false($answer['allowed']);
    assert_same('daily', $answer['window']);
    assert_true($answer['retryAfter'] >= 3590 && $answer['retryAfter'] <= 3601, 'Expected about an hour, got ' . $answer['retryAfter']);
    assert_true(abs((int) strtotime($answer['resetAt']) - time() - $answer['retryAfter']) <= 2, 'resetAt must agree with retryAfter');
});

// Test: with more calls counted than the limit (a lowered limit, say), enough of them must age out
test('#435: when more calls are counted than the limit, the wait lasts until the count drops below it', function () use ($db): void
{
    $keyRow = g2mlLimit435_key($db, 1);
    g2mlLimit435_log($db, $keyRow, 200, 82800);
    g2mlLimit435_log($db, $keyRow, 200, 7200); // Both must go: this one does in 22 hours.

    // Ask the limiter.
    $retryAfter = g2ml_apiCheckRateLimit($keyRow)['retryAfter'];

    // Both counted calls have to age out.
    assert_true($retryAfter >= 79190 && $retryAfter <= 79201, 'Expected about 22 hours, got ' . $retryAfter);
});

// Test: a limit of nothing never frees up
test('#435: a daily limit of zero says a full day', function () use ($db): void
{
    assert_same(86400, g2ml_apiCheckRateLimit(g2mlLimit435_key($db, 0))['retryAfter']);
});

// Test: the shared organisation allowance behaves the same way
test('#435: the shared organisation allowance ignores refusals and gives the real time left', function () use ($db): void
{
    $keyRow = g2mlLimit435_key($db, null);
    $org    = 'org435' . substr(hash('sha256', (string) microtime(true)), 0, 8); // An organisation of its own.
    g2ml_apiurls_test_exec($db, "INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `tierID`, `isActive`) VALUES ('" . $org . "', 'Org 435', 'free', 1)");
    g2ml_apiurls_test_exec($db, "UPDATE `tblAPIKeys` SET `orgHandle` = '" . $org . "' WHERE `apiKeyUID` = " . $keyRow['apiKeyUID']);
    $keyRow['orgHandle'] = $org;
    $GLOBALS['g2ml_entitlements_org_tier_cache'][$org] = array('maxAPIRequestsPerDay' => 2); // A plan of two calls a day.

    // One call counted and five refused: still room.
    g2mlLimit435_log($db, $keyRow, 200, 82800);
    g2mlLimit435_log($db, $keyRow, 429, 10, 5);
    assert_true(g2ml_apiCheckRateLimit($keyRow)['allowed']);

    g2mlLimit435_log($db, $keyRow, 200, 20);
    $retryAfter = g2ml_apiCheckRateLimit($keyRow)['retryAfter'];
    unset($GLOBALS['g2ml_entitlements_org_tier_cache'][$org]); // Leave no made-up plan behind.

    // Now full: the wait is until the older call ages out.
    assert_true($retryAfter >= 3590 && $retryAfter <= 3601, 'Expected about an hour, got ' . $retryAfter);
});

// Test: our own "try again" answers use up none of the daily allowance, but still slow a program down
test('#435: calls we answered with 503 count towards the per-minute allowance and not the daily one', function () use ($db): void
{
    $keyRow = g2mlLimit435_key($db, 2); // Two calls a day.
    g2mlLimit435_log($db, $keyRow, 200, 7200);
    g2mlLimit435_log($db, $keyRow, 503, 3600, 5); // Our own faults, an hour ago.

    // There is still room for one more today.
    $answer = g2ml_apiCheckRateLimit($keyRow);
    assert_true($answer['allowed'], 'A 503 of ours must not use up the day');
    assert_same(1, $answer['remaining']);

    // A minute full of 503s is still a full minute.
    $busy = g2mlLimit435_key($db, null);
    g2mlLimit435_log($db, $busy, 503, 10, 60);
    $refused = g2ml_apiCheckRateLimit($busy);
    assert_false($refused['allowed']);
    assert_same('minute', $refused['window']);
});

// Test: the extra calls can age out between the count and the second read
test('#435: when the extra calls have aged out by the second read, the daily wait is one second', function () use ($db): void
{
    $keyRow = g2mlLimit435_key($db, 1);
    $from   = 'FROM tblAPIRequestLog rl WHERE rl.apiKeyUID = ? AND rl.createdAt >= DATE_SUB(NOW(), INTERVAL 1 DAY)';

    // The count said three calls, and none of them is left.
    $wait = _g2ml_apiDailyRetryAfter(array('cnt' => 3, 'freesIn' => 100), 1, $from, 'i', array($keyRow['apiKeyUID']));
    assert_same(1, $wait);
});

// Test: the per-minute refusal says how long is really left
test('#451: the per-minute refusal gives the seconds until a counted call is a minute old', function () use ($db): void // One case.
{
    $keyRow = g2mlLimit435_key($db, null); // A key with no daily limit of its own.
    g2mlLimit435_log($db, $keyRow, 200, 50, 60); // The oldest counted call is 50 seconds old.

    // Ask the limiter.
    $answer = g2ml_apiCheckRateLimit($keyRow); // Ask the code.

    assert_false($answer['allowed']); // As expected.
    assert_same('minute', $answer['window']); // As expected.
    assert_true($answer['retryAfter'] >= 9 && $answer['retryAfter'] <= 11, 'Expected about 10, got ' . $answer['retryAfter']); // As expected.
    assert_true(abs((int) strtotime($answer['resetAt']) - time() - $answer['retryAfter']) <= 2, 'resetAt must agree with retryAfter'); // As expected.
});

// Test: with more calls in the minute than the limit, enough of them must age out
test('#451: with more calls in the minute than the limit, the wait lasts until the count drops below it', function () use ($db): void // One case.
{
    $keyRow = g2mlLimit435_key($db, null); // A key with no daily limit of its own.
    g2mlLimit435_log($db, $keyRow, 200, 55, 5); // Calls already counted.
    g2mlLimit435_log($db, $keyRow, 200, 20, 60); // Five more than the limit: the 6th oldest is 20 seconds old.

    $retryAfter = g2ml_apiCheckRateLimit($keyRow)['retryAfter']; // Ask the code.
    assert_true($retryAfter >= 39 && $retryAfter <= 41, 'Expected about 40, got ' . $retryAfter); // As expected.
});

// Test: the index the two counts need (#449)
test('#449: the request log has an index on key, status and time, in that order', function () use ($db): void // One case.
{
    $found   = mysqli_query($db, "SELECT `COLUMN_NAME` FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblAPIRequestLog' AND `INDEX_NAME` = 'IDX_apireq_key_code_created' ORDER BY `SEQ_IN_INDEX`"); // Ask the database.
    $columns = array(); // The test's values.

    while ($row = mysqli_fetch_assoc($found)) // Each one.
    {
        $columns[] = $row['COLUMN_NAME']; // The test's values.
    }

    assert_same(array('apiKeyUID', 'responseCode', 'createdAt'), $columns); // As expected.
});
