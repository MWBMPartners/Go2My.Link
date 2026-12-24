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
 * 🧪 Integration tests — clear refusals for bad input (#454)
 * ============================================================================
 *
 * A bulk row with a title that is too long must say so, not "try again"; a date
 * that does not exist must be a 422 naming its field; and the "after" and
 * "limit" messages must not ask for a "positive" number when 0 is accepted.
 *
 * It borrows the fixture and caller of zz_api_shared_org_453_test.php; every
 * test file is loaded before any test runs.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #454
 * ============================================================================
 */

declare(strict_types=1);

// Do nothing when the test runner has not given a database connection.
if (!isset($db) || !($db instanceof mysqli)) // No database connection.
{
    return; // Nothing to test against.
}

test('#454: a bulk row with a title over 255 characters says so, and the other rows are made', function () use ($db): void // The test runner's case.
{
    $f     = g2mlShared453_fixture($db); // A working key.
    $items = [ // One row too long, one exactly at the limit.
        ['destination_url' => 'https://example.com/long', 'title' => str_repeat('é', 256)], // One character over.
        ['destination_url' => 'https://example.com/fits', 'title' => '  ' . str_repeat('é', 255) . '  '], // Fits once trimmed.
    ];
    $reply = g2mlShared453_call($f['a'], 'POST', 'urls/bulk', ['items' => $items]); // Send them.

    assert_same(201, $reply['status']); // The call works.

    $rows = $reply['body']['data']['results']; // One result per row.

    assert_same(false, $rows[0]['success']); // Refused.
    assert_same('validation_failed', $rows[0]['error_code']); // A value that is not acceptable.
    assert_same('title must be 255 characters or fewer.', $rows[0]['error']); // Says what is wrong.
    assert_same(true, $rows[1]['success']); // Made.
});

test('#454: an impossible date is a 422 naming its field on both statistics routes', function () use ($db): void // The test runner's case.
{
    $f = g2mlShared453_fixture($db); // A working key.

    foreach (['analytics', 'analytics/' . $f['aCode']] as $route) // Both routes.
    {
        foreach (['from' => '2026-02-31', 'to' => '2026-13-45'] as $field => $value) // Either end.
        {
            $reply = g2mlShared453_call($f['a'], 'GET', $route, null, '&' . $field . '=' . $value); // Ask.

            assert_same(422, $reply['status'], $route . ' ' . $field); // Refused.
            assert_same($field, $reply['body']['error']['field'], $route); // The right field.
        }
    }
});

test('#454: the "after" and "limit" messages allow for 0', function () use ($db): void // The test runner's case.
{
    $f = g2mlShared453_fixture($db); // A working key.

    foreach (['urls' => ['after', 'limit'], 'analytics' => ['limit']] as $route => $fields) // Each place.
    {
        foreach ($fields as $field) // Each field.
        {
            $reply = g2mlShared453_call($f['a'], 'GET', $route, null, '&' . $field . '=x'); // Not a number.

            assert_same($field . ' must be a whole number, 0 or more.', $reply['body']['error']['message'], $route . ' ' . $field); // True wording.
        }
    }
});
