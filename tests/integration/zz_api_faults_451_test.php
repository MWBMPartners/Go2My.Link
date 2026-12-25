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
 * 🧪 Integration tests — faults the API used to report wrongly (#451)
 * ============================================================================
 *
 * A save that the database could not do is "503, try again", not 500. Tags that
 * were not saved are said so. A read that fails is never remembered or reported
 * as "not there". A failure is made with a trigger, or by hiding a table or a
 * column for the length of one check.
 *
 * It borrows helpers from api_v1_urls_test.php, zz_api_pipeline_437_test.php
 * and the two zz_api_unreadable files.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #451
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

// Do nothing when the test runner has not given a database connection.
if (!isset($db) || !($db instanceof mysqli)) // Nothing to test against.
{
    return; // Stop reading this file.
}

/**
 * Run $callback while every write of one kind to a table fails with a chosen
 * database error number.
 */
function g2mlFault_while(mysqli $db, string $event, string $table, int $number, callable $callback): void // A helper for this test.
{
    g2ml_apiurls_test_exec($db, 'CREATE TRIGGER `g2ml_fault_451` BEFORE ' . $event . ' ON `' . $table . "` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = " . $number); // Set up or put back the data.

    try // Always remove it again.
    {
        $callback(); // What this step gave.
    }
    finally // Always.
    {
        g2ml_apiurls_test_exec($db, 'DROP TRIGGER `g2ml_fault_451`'); // Set up or put back the data.
    }
}

test('#451: a change or removal the database could not save answers 503, and a value it refuses 500', function () use ($db): void // One case.
{
    $f    = g2mlPipe_key($db); // Owner and key.
    $code = 'f451-' . $f['uid']; // A link of its own.
    g2ml_apiurls_test_exec($db, "INSERT INTO `tblShortURLs` (`orgHandle`, `shortCode`, `destinationURL`, `createdByUserUID`) VALUES ('[default]', '" . $code . "', 'https://example.com/451', " . $f['user'] . ')'); // Set up or put back the data.

    g2mlFault_while($db, 'UPDATE', 'tblShortURLs', 1205, function () use ($f, $code): void // A lock wait timeout.
    {
        foreach (['PUT' => '{"title":"x"}', 'DELETE' => null] as $method => $body) // Both writes.
        {
            $reply = g2mlPipe_call($f['key'], $method, 'urls/' . $code, $body); // Call over HTTP.
            assert_same(503, $reply['status'], $method); // As expected.
            assert_same('service_unavailable', $reply['body']['error']['error_code'], $method); // As expected.
            assert_same('60', g2mlPipe_header($reply['headers'], 'Retry-After'), $method); // As expected.
        }
    });

    g2mlFault_while($db, 'UPDATE', 'tblShortURLs', 1406, function () use ($f, $code): void // "Data too long": it would fail every time.
    {
        assert_same(500, g2mlPipe_call($f['key'], 'PUT', 'urls/' . $code, '{"title":"x"}')['status']); // As expected.
    });
});

test('#451: a change whose tags could not all be saved says so, after saving the rest', function () use ($db): void // One case.
{
    $f    = g2mlPipe_key($db); // Owner and key.
    $code = 't451-' . $f['uid']; // A link of its own.
    g2ml_apiurls_test_exec($db, "INSERT INTO `tblShortURLs` (`orgHandle`, `shortCode`, `destinationURL`, `createdByUserUID`) VALUES ('[default]', '" . $code . "', 'https://example.com/451', " . $f['user'] . ')'); // Set up or put back the data.

    g2mlUnreadable_withoutTable($db, 'tblShortURLTags', function () use ($f, $code): void // With part of the database hidden.
    {
        $reply = g2mlPipe_call($f['key'], 'PUT', 'urls/' . $code, '{"title":"Saved","tags":["one","two"]}'); // Call over HTTP.
        assert_same(503, $reply['status']); // As expected.
        assert_same('tags_not_saved', $reply['body']['error']['error_code']); // As expected.
        assert_same('60', g2mlPipe_header($reply['headers'], 'Retry-After')); // As expected.
    });

    assert_same('Saved', g2mlReview_value($db, "SELECT `title` FROM `tblShortURLs` WHERE `shortCode` = '" . $code . "'")); // As expected.

    // Sending it again works, and words that tidy away to nothing do not count as missing.
    assert_same(200, g2mlPipe_call($f['key'], 'PUT', 'urls/' . $code, '{"tags":["one","two"]}')['status']); // As expected.
    assert_same(200, g2mlPipe_call($f['key'], 'PUT', 'urls/' . $code, '{"tags":["one","###","One"]}')['status']); // As expected.
});

test('#451: an organisation that cannot be read is null, not a fault, and the API says try again', function () use ($db): void // One case.
{
    $keyRow = ['userUID' => 0, 'orgHandle' => '[default]', 'apiKeyUID' => 0]; // The shared organisation.

    g2mlUnreadable_withoutTable($db, 'tblOrganisations', function () use ($keyRow): void // With part of the database hidden.
    {
        assert_same(null, getOrganisation('[default]')); // As expected.
        $answer = g2mlReview_handle(function () use ($keyRow) { return g2ml_apiHandleOrgRead($keyRow, []); }); // Ask the code.
        assert_same(503, $answer['status']); // As expected.
    });
});

test('#451: a bulk row the database could not save says service_unavailable', function () use ($db): void // One case.
{
    $f    = g2mlPipe_key($db); // Owner and key.
    $body = '{"items":[{"destination_url":"https://example.com/bulk451","custom_code":"b451-' . $f['uid'] . '"}]}'; // The test's values.

    g2mlFault_while($db, 'INSERT', 'tblShortURLs', 1205, function () use ($f, $body): void // While writes fail.
    {
        $reply = g2mlPipe_call($f['key'], 'POST', 'urls/bulk', $body); // Call over HTTP.
        assert_same('service_unavailable', $reply['body']['data']['results'][0]['error_code']); // As expected.
    });

    g2mlFault_while($db, 'INSERT', 'tblShortURLs', 1406, function () use ($f, $body): void // A value it refuses.
    {
        $reply = g2mlPipe_call($f['key'], 'POST', 'urls/bulk', $body); // Call over HTTP.
        assert_same('create_failed', $reply['body']['data']['results'][0]['error_code']); // As expected.
    });
});

test('#451: plan features worked out while a read failed are not remembered', function () use ($db): void // One case.
{
    $org = 'f451' . substr(hash('sha256', (string) microtime(true)), 0, 8); // An organisation of its own.
    g2ml_apiurls_test_exec($db, "INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `tierID`, `isActive`) VALUES ('" . $org . "', 'Org 451', 'premium', 1)"); // Set up or put back the data.
    g2ml_clearOrgTierCache(); // Forget cached plans.

    g2mlUnreadable_withoutTable($db, 'tblTierFeatures', function () use ($org): void // With part of the database hidden.
    {
        _g2ml_resolveFeatureValues($org); // Ask the code.
        assert_false(array_key_exists($org, $GLOBALS['g2ml_feature_values_cache']), 'a guess was remembered'); // As expected.
    });

    $now = _g2ml_resolveFeatureValues($org); // The same request, the table back.
    assert_true(is_array($now) && count($now['features']) > 0, 'the real features were not read'); // As expected.
    g2ml_clearOrgTierCache(); // Forget cached plans.
});
