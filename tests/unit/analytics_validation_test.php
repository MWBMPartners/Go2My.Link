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
 * 🧪 Unit tests — Analytics data-layer whitelists + /api/v1/analytics query
 * parameter validation (#41)
 * ============================================================================
 *
 * Covers the DB-FREE pieces of the analytics feature:
 *   (1) g2ml_analyticsValidDimensions() — the fixed dimension whitelist that
 *       stands between client input and a SQL column name
 *       (web/_functions/analytics.php).
 *   (2) The query-parameter validators in
 *       web/Go2My.Link/public_html/api/v1/handlers/analytics.php:
 *       _g2ml_apiAnalyticsValidateDateParam(), _g2ml_apiAnalyticsResolveRange(),
 *       _g2ml_apiAnalyticsValidateBucket(), _g2ml_apiAnalyticsValidateDimension(),
 *       _g2ml_apiAnalyticsValidateLimit().
 *
 * DB-touching behaviour (the actual aggregate queries, org-scoping, the
 * {code} existence check, and the full handler happy/error paths) is
 * covered by tests/integration/analytics_test.php against a real schema.
 *
 * Requiring the handler file here is safe under the test harness: its
 * direct-access guard compares the real path of $_SERVER['SCRIPT_FILENAME']
 * (the CLI runner, tests/run.php) with the handler's own real path — the two
 * never match under the CLI SAPI, mirroring every other handler file
 * included by this suite's tests.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.1.0 — Phase 7 (#41)
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/security.php';
require_once dirname(__DIR__, 2) . '/web/_functions/api_response.php';
require_once dirname(__DIR__, 2) . '/web/_functions/analytics.php';
require_once dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/api/v1/handlers/analytics.php';

// ============================================================================
// 🔒 g2ml_analyticsValidDimensions() — the fixed whitelist
// ============================================================================

// Make sure the list of allowed breakdown columns is exactly the six we document.
test('analyticsValidDimensions: returns exactly the six documented dimensions, no more, no less', function (): void
{
    $dimensions = g2ml_analyticsValidDimensions();

    // Count the list, then check that each documented column is in it.
    assert_same(6, count($dimensions), 'Exactly six dimensions are whitelisted');
    assert_true(in_array('browserName', $dimensions, true), 'browserName must be whitelisted');
    assert_true(in_array('osName', $dimensions, true), 'osName must be whitelisted');
    assert_true(in_array('deviceType', $dimensions, true), 'deviceType must be whitelisted');
    assert_true(in_array('requestReferer', $dimensions, true), 'requestReferer must be whitelisted');
    assert_true(in_array('scanSource', $dimensions, true), 'scanSource must be whitelisted');
    assert_true(in_array('countryCode', $dimensions, true), 'countryCode must be whitelisted — IP geolocation (#43) is now in scope');
});

// ============================================================================
// 📅 _g2ml_apiAnalyticsValidateDateParam()
// ============================================================================

// An empty date must give back nothing, so the caller can pick its own default.
test('validateDateParam: null/empty input returns null (caller applies its own default)', function (): void
{
    assert_same(null, _g2ml_apiAnalyticsValidateDateParam(null, 'from', false));
    assert_same(null, _g2ml_apiAnalyticsValidateDateParam('', 'from', false));
    assert_same(null, _g2ml_apiAnalyticsValidateDateParam('   ', 'from', false));
});

// A date on its own, used as a start, must mean the very start of that day.
test('validateDateParam: a date-only "from" value expands to the START of that day', function (): void
{
    $result = _g2ml_apiAnalyticsValidateDateParam('2026-07-01', 'from', false);
    assert_same('2026-07-01 00:00:00', $result, 'A date-only "from" must expand to 00:00:00');
});

// A date on its own, used as an end, must mean the very last second of that day.
test('validateDateParam: a date-only "to" value expands to the END of that day', function (): void
{
    $result = _g2ml_apiAnalyticsValidateDateParam('2026-07-01', 'to', true);
    assert_same('2026-07-01 23:59:59', $result, 'A date-only "to" must expand to 23:59:59');
});

// A full date and time keeps its value, with the T swapped for a space.
test('validateDateParam: a full datetime value is normalised (T -> space) and passed through', function (): void
{
    assert_same('2026-07-01 14:30:00', _g2ml_apiAnalyticsValidateDateParam('2026-07-01 14:30:00', 'from', false));
    assert_same('2026-07-01 14:30:00', _g2ml_apiAnalyticsValidateDateParam('2026-07-01T14:30:00', 'from', false));
});

// A badly formed date must be refused with a 422 error that names the field.
test('validateDateParam: a malformed value throws a 422 G2mlApiHandlerException naming the field', function (): void
{
    assert_throws(function (): void
    {
        _g2ml_apiAnalyticsValidateDateParam('not-a-date', 'from', false);
    }, G2mlApiHandlerException::class, 'A malformed date must throw G2mlApiHandlerException');

    // A slash-separated date is also refused, and the error must carry the right code and field name.
    try
    {
        _g2ml_apiAnalyticsValidateDateParam('2026/07/01', 'to', true);
        assert_true(false, 'Expected an exception for a slash-separated date');
    }
    catch (G2mlApiHandlerException $caught)
    {
        assert_same(422, $caught->getHttpStatusCode(), 'A malformed date is a 422');
        assert_same('to', $caught->getField(), 'The field name must be the one passed in');
    }
});

// ============================================================================
// 📆 _g2ml_apiAnalyticsResolveRange()
// ============================================================================

// Dates that are given are checked and used as they are, with date-only values widened to a whole day.
test('resolveRange: explicit from/to are validated and returned verbatim (date-only expanded)', function (): void
{
    $_GET = ['from' => '2026-06-01', 'to' => '2026-06-30'];

    // Work out the range from the request.
    $range = _g2ml_apiAnalyticsResolveRange();

    // Check the start and end came out as the start and end of their days.
    assert_same('2026-06-01 00:00:00', $range['from'], 'from expands to start-of-day');
    assert_same('2026-06-30 23:59:59', $range['to'], 'to expands to end-of-day');

    // Clear the request values so later tests start clean.
    $_GET = [];
});

// With no dates given, the range must be the last 30 days up to now.
test('resolveRange: with neither from nor to supplied, defaults to a 30-day window ending now', function (): void
{
    $_GET = [];

    // Work out the range from an empty request.
    $range = _g2ml_apiAnalyticsResolveRange();

    // Turn the start, end and the current time into plain seconds so they can be compared.
    $toTimestamp   = strtotime($range['to']);
    $fromTimestamp = strtotime($range['from']);
    $nowTimestamp  = time();

    // The end must be about now, allowing five seconds of drift.
    assert_true(($nowTimestamp - $toTimestamp) < 5, 'to must default to approximately now (within 5 seconds)');

    // The window should be thirty days long, counted in seconds.
    $expectedSpanSeconds = 30 * 24 * 60 * 60;
    $actualSpanSeconds    = $toTimestamp - $fromTimestamp;

    // The real length must match thirty days, again within five seconds.
    assert_true(abs($actualSpanSeconds - $expectedSpanSeconds) < 5, 'The default window must span exactly 30 days');
});

// A start date that is later than the end date must be refused.
test('resolveRange: "from" after "to" throws a 422 naming the "from" field', function (): void
{
    $_GET = ['from' => '2026-07-10', 'to' => '2026-07-01'];

    // Asking for the range must throw an error that names the start field.
    assert_throws(function (): void
    {
        _g2ml_apiAnalyticsResolveRange();
    }, G2mlApiHandlerException::class, 'from > to must be rejected');

    // Clear the request values so later tests start clean.
    $_GET = [];
});

// A date or time that does not exist must be refused, naming the field it was sent in (#454).
test('validateDateParam: a date or time that does not exist throws a 422 naming its field', function (): void // The test runner's case.
{
    $impossible = ['2026-02-31', '2026-13-45', '2026-00-10', '2025-02-29', '0000-01-01', '2026-06-01 24:00:00', '2026-06-01T12:60:00', '2026-06-01 12:00:60', '2026-02-30 10:00:00']; // None of these can happen.

    foreach (['from', 'to'] as $field) // Either end of the range.
    {
        foreach ($impossible as $value) // Each one.
        {
            try // It must be refused.
            {
                _g2ml_apiAnalyticsValidateDateParam($value, $field, false); // Check it.
                assert_true(false, $value . ' was accepted'); // It was not refused.
            }
            catch (G2mlApiHandlerException $caught) // Refused.
            {
                assert_same(422, $caught->getHttpStatusCode(), $value); // As a bad value.
                assert_same($field, $caught->getField(), $value); // Naming the right field.
                assert_contains('does not exist', $caught->getMessage(), $value); // Saying why.
            }
        }
    }

    assert_same('2024-02-29 00:00:00', _g2ml_apiAnalyticsValidateDateParam('2024-02-29', 'from', false)); // A leap day is real.
});

// The blame must go to "to" when "to" is the impossible one (#454).
test('resolveRange: an impossible "to" is blamed on "to", not on "from"', function (): void // The test runner's case.
{
    $_GET = ['to' => '2026-13-45']; // Only "to" is wrong.

    try // It must be refused.
    {
        _g2ml_apiAnalyticsResolveRange(); // Work out the range.
        assert_true(false, 'an impossible "to" was accepted'); // It was not refused.
    }
    catch (G2mlApiHandlerException $caught) // Refused.
    {
        assert_same('to', $caught->getField()); // The right field.
    }

    $_GET = []; // Start clean.
});

// ============================================================================
// 🪣 _g2ml_apiAnalyticsValidateBucket()
// ============================================================================

// With no bucket given, grouping must default to days.
test('validateBucket: null/empty defaults to "day"', function (): void
{
    assert_same('day', _g2ml_apiAnalyticsValidateBucket(null));
    assert_same('day', _g2ml_apiAnalyticsValidateBucket(''));
});

// The three allowed ways of grouping must come back unchanged.
test('validateBucket: day/week/month all pass through verbatim', function (): void
{
    assert_same('day', _g2ml_apiAnalyticsValidateBucket('day'));
    assert_same('week', _g2ml_apiAnalyticsValidateBucket('week'));
    assert_same('month', _g2ml_apiAnalyticsValidateBucket('month'));
});

// A grouping that is not allowed must be refused with a 422 naming the bucket field.
test('validateBucket: an unrecognised bucket throws a 422 naming the "bucket" field', function (): void
{
    try
    {
        _g2ml_apiAnalyticsValidateBucket('year');
        assert_true(false, 'Expected an exception for an unrecognised bucket');
    }
    catch (G2mlApiHandlerException $caught)
    {
        assert_same(422, $caught->getHttpStatusCode());
        assert_same('bucket', $caught->getField());
    }
});

// ============================================================================
// 🧩 _g2ml_apiAnalyticsValidateDimension()
// ============================================================================

// With no breakdown asked for, nothing must come back.
test('validateDimension: null/empty returns null (no breakdown requested)', function (): void
{
    assert_same(null, _g2ml_apiAnalyticsValidateDimension(null));
    assert_same(null, _g2ml_apiAnalyticsValidateDimension(''));
});

// Every column on the allowed list must come back unchanged.
test('validateDimension: every whitelisted dimension passes through verbatim', function (): void
{
    foreach (g2ml_analyticsValidDimensions() as $dimension)
    {
        assert_same($dimension, _g2ml_apiAnalyticsValidateDimension($dimension));
    }
});

// A column that is not on the list, or that looks like an attack, must be refused with a 422.
test('validateDimension: an unrecognised or SQL-injection-shaped dimension throws a 422', function (): void
{
    try
    {
        _g2ml_apiAnalyticsValidateDimension('ipAddress');
        assert_true(false, 'Expected an exception for a non-whitelisted (but real-looking) column name');
    }
    catch (G2mlApiHandlerException $caught)
    {
        assert_same(422, $caught->getHttpStatusCode());
        assert_same('dimension', $caught->getField());
    }

    // An attack-shaped column name must be refused just like any other unknown name.
    assert_throws(function (): void
    {
        _g2ml_apiAnalyticsValidateDimension('shortCode`; DROP TABLE tblActivityLog; --');
    }, G2mlApiHandlerException::class, 'An injection-shaped dimension must be rejected the same as any other unrecognised value');
});

// ============================================================================
// 🔢 _g2ml_apiAnalyticsValidateLimit()
// ============================================================================

// With no limit given, the caller's own default must be used.
test('validateLimit: null/empty returns the caller-supplied default', function (): void
{
    assert_same(10, _g2ml_apiAnalyticsValidateLimit(null, 10, 100));
    assert_same(25, _g2ml_apiAnalyticsValidateLimit('', 25, 100));
});

// A sensible whole number inside the range must come back as a number.
test('validateLimit: a valid positive integer within range passes through as an int', function (): void
{
    assert_same(42, _g2ml_apiAnalyticsValidateLimit('42', 10, 100));
});

// A number above the maximum must be cut down to the maximum.
test('validateLimit: a value above the max is clamped to the max', function (): void
{
    assert_same(100, _g2ml_apiAnalyticsValidateLimit('9999', 10, 100));
});

// A limit of zero is not useful, so the default is used instead.
test('validateLimit: zero falls back to the default', function (): void
{
    assert_same(10, _g2ml_apiAnalyticsValidateLimit('0', 10, 100));
});

// Text that is not a number must be refused with a 422 naming the limit field.
test('validateLimit: a non-numeric value throws a 422 naming the "limit" field', function (): void
{
    try
    {
        _g2ml_apiAnalyticsValidateLimit('abc', 10, 100);
        assert_true(false, 'Expected an exception for a non-numeric limit');
    }
    catch (G2mlApiHandlerException $caught)
    {
        assert_same(422, $caught->getHttpStatusCode());
        assert_same('limit', $caught->getField());
    }
});

// A negative limit must be refused because only digits are accepted.
test('validateLimit: a negative value throws a 422 (it fails the digit-only pattern)', function (): void
{
    assert_throws(function (): void
    {
        _g2ml_apiAnalyticsValidateLimit('-5', 10, 100);
    }, G2mlApiHandlerException::class, 'A negative limit must be rejected');
});
