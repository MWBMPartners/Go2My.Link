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
 * 🧪 Go2My.Link — Test runner deprecation recording (#308)
 * ============================================================================
 *
 * The test runner records every deprecation notice and fails the run for each
 * one. This file checks the recording itself: it causes one notice on purpose,
 * checks it was recorded once with the right text, then puts the list back as
 * it found it. It never clears the list, because notices recorded earlier (while
 * files loaded, or by other tests) must still fail the run.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @author     MWBM Partners Ltd (MWservices)
 * @since      Phase v1.0.0
 * ============================================================================
 */

// A deprecation notice raised on purpose is recorded once, with its message.
test('test runner: a deprecation notice is recorded once, with its message', function ()
{
    $before = g2ml_test_get_deprecations();

    // Raise a notice on purpose, the kind a newer PHP version raises.
    trigger_error('self-test deprecation notice', E_USER_DEPRECATED);

    // Read the recorded list, then put the earlier list back so this self-test leaves no trace.
    $recorded = g2ml_test_get_deprecations();
    g2ml_test_restore_deprecations($before);

    // Exactly one new notice must have been recorded.
    assert_same(count($before) + 1, count($recorded), 'exactly one new notice should be recorded');

    // The newest notice carries the message and the file that raised it, and the list is back as it was.
    $last = $recorded[count($recorded) - 1];
    assert_same('self-test deprecation notice', $last['message']);
    assert_same(__FILE__, $last['file']);
    assert_same($before, g2ml_test_get_deprecations(), 'the list should be back as it was');
});

// A notice hidden with the @ operator must not be recorded.
test('test runner: a notice hidden with the @ operator is not recorded', function ()
{
    $before = g2ml_test_get_deprecations();

    // Raise a hidden notice with the @ operator.
    @trigger_error('hidden self-test notice', E_USER_DEPRECATED);

    // Read the list, then put the earlier one back.
    $after = g2ml_test_get_deprecations();
    g2ml_test_restore_deprecations($before);

    // Nothing new was recorded.
    assert_same($before, $after);
});
