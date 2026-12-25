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
 * 🧪 Integration tests — the hourly create limit holds under parallel calls (#439)
 * ============================================================================
 *
 * The limit on links one key makes in an hour (D-174) is checked and the links
 * are made while holding a database lock for that key, so calls made at the
 * same moment cannot all pass the check together.
 *
 * It borrows helpers from api_v1_urls_test.php,
 * zz_api_pipeline_437_test.php and zz_api_unreadable_review_434_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #439
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

// Do nothing when the test runner has not given a database connection.
if (!isset($db) || !($db instanceof mysqli)) // Nothing to test against.
{
    return; // Stop reading this file.
}

/**
 * Make the same create call from several processes at the same moment.
 *
 * @param  array{uid: int, user: int} $key      The key to call with.
 * @param  int                        $calls    How many processes.
 * @param  int                        $perCall  Links each call asks for.
 * @return array<int, int>                      HTTP status => how many calls got it.
 */
function g2mlLock_race(array $key, int $calls, int $perCall): array // A helper for this test.
{
    $startAt   = number_format(microtime(true) + 2.5, 4, '.', ''); // Time for every process to get ready.
    $processes = []; // The running ones.

    for ($i = 0; $i < $calls; $i++) // One process each.
    {
        $command = [PHP_BINARY, dirname(__DIR__) . '/fixtures/create_limit_worker.php', $startAt, (string) $perCall, (string) $key['user'], (string) $key['uid']]; // The worker.
        $pipes   = []; // Its output.
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes); // Start it.
        assert_true(is_resource($process), 'Could not start a worker'); // It started.
        $processes[] = [$process, $pipes[1]]; // Read later.
    }

    $statuses = []; // What came back.

    foreach ($processes as [$process, $pipe]) // Each worker.
    {
        $status = (int) trim((string) stream_get_contents($pipe)); // Its status.
        fclose($pipe); // Finished reading.
        proc_close($process); // Wait for it to end.

        if (!isset($statuses[$status])) // First of its kind.
        {
            $statuses[$status] = 0; // Start counting.
        }

        $statuses[$status]++; // One more.
    }

    return $statuses; // Status => count.
}

/**
 * Change the hourly number for one test.
 */
function g2mlLock_setLimit(mysqli $db, string $value): void // A helper for this test.
{
    g2ml_apiurls_test_exec($db, "UPDATE `tblSettings` SET `settingValue` = '" . $value . "' WHERE `settingID` = 'api.link_creates_per_hour' AND `settingScope` = 'System'"); // Set it for the other processes.
    $GLOBALS['_g2ml_settings_cache']['System']['api.link_creates_per_hour'] = (int) $value; // And for this one.
}

test('D-174: 30 bulk calls at the same moment cannot go over the hourly limit', function () use ($db): void // One case.
{
    $f = g2mlPipe_key($db); // Owner and key.

    try // Put the setting back whatever happens.
    {
        g2mlLock_setLimit($db, '100'); // Room for five calls of 20.
        $statuses = g2mlLock_race($f, 30, 20); // 600 links asked for.

        assert_true(g2mlPipe_count($db, $f['uid']) <= 100, g2mlPipe_count($db, $f['uid']) . ' links made, the limit is 100'); // Never over.
        assert_same([], array_diff(array_keys($statuses), [201, 429, 503]), 'an unexpected status: ' . json_encode($statuses)); // Made, full or busy.
        assert_true(isset($statuses[201]), 'no call got through'); // The lock does not shut everyone out.
    }
    finally // Always.
    {
        g2mlLock_setLimit($db, '1000'); // As seeded.
    }
});

test('D-174: single creates at the same moment cannot take the last place twice', function () use ($db): void // One case.
{
    $f = g2mlPipe_key($db); // Owner and key.
    g2mlPipe_links($db, $f['uid'], 99, 60); // One place left of 100.

    try // Put the setting back whatever happens.
    {
        g2mlLock_setLimit($db, '100'); // The limit.
        $statuses = g2mlLock_race($f, 20, 1); // Twenty want the last place.

        assert_same(100, g2mlPipe_count($db, $f['uid'])); // Exactly one got it.
        assert_same(1, $statuses[201]); // One success.
        assert_same([], array_diff(array_keys($statuses), [201, 429, 503]), 'an unexpected status: ' . json_encode($statuses)); // Full or busy otherwise.
    }
    finally // Always.
    {
        g2mlLock_setLimit($db, '1000'); // As seeded.
    }
});

test('D-174: a busy key lock answers 503 create_limit_busy, and the lock is let go on every path', function () use ($db): void // One case.
{
    $f    = g2mlPipe_key($db); // Owner and key.
    $name = str_replace('?', (string) $f['uid'], G2ML_API_CREATE_LOCK_NAME_SQL); // This key's lock name (the key is a number).
    $one  = g2ml_apiurls_test_context(['destination_url' => 'https://example.com/l']); // A single create.
    $many = g2ml_apiurls_test_context(['items' => [['destination_url' => 'https://example.com/l']]]); // A bulk create.

    assert_same('1', g2mlReview_value($db, 'SELECT GET_LOCK(' . $name . ', 0)')); // Another call holds it.

    try // Let go whatever happens.
    {
        foreach ([['g2ml_apiHandleUrlsCreate', $one], ['g2ml_apiHandleUrlsBulkCreate', $many]] as [$handler, $context]) // Both routes.
        {
            $answer = g2mlReview_handle(function () use ($handler, $f, $context) { return $handler($f['keyRow'], $context); }); // Call it.
            assert_same(503, $answer['status'], $handler); // Try again.
            assert_same('create_limit_busy', $answer['code'], $handler); // And why.
        }

        assert_same(0, g2mlPipe_count($db, $f['uid']), 'something was made without the lock'); // Nothing.
    }
    finally // Always.
    {
        g2mlReview_value($db, 'SELECT RELEASE_LOCK(' . $name . ')'); // Let go.
    }

    $free = function () use ($db, $name): void { assert_same('1', g2mlReview_value($db, 'SELECT IS_FREE_LOCK(' . $name . ')'), 'the lock was not let go'); }; // Nobody holds it.

    g2ml_apiHandleUrlsCreate($f['keyRow'], $one); // A success.
    $free(); // Let go.
    g2ml_apiHandleUrlsBulkCreate($f['keyRow'], $many); // A bulk success.
    $free(); // Let go.

    $bad = g2ml_apiurls_test_context(['destination_url' => 'https://example.com/l', 'custom_code' => '!!']); // A create that fails.
    assert_same(422, g2mlReview_handle(function () use ($f, $bad) { return g2ml_apiHandleUrlsCreate($f['keyRow'], $bad); })['status']); // Refused.
    $free(); // Let go.

    try // Put the setting back whatever happens.
    {
        g2mlLock_setLimit($db, '100'); // Fill the hour.
        g2mlPipe_links($db, $f['uid'], 100, 60); // Over the limit now.
        assert_same(429, g2mlReview_handle(function () use ($f, $one) { return g2ml_apiHandleUrlsCreate($f['keyRow'], $one); })['status']); // Full.
        $free(); // Let go.
    }
    finally // Always.
    {
        g2mlLock_setLimit($db, '1000'); // As seeded.
    }
});
