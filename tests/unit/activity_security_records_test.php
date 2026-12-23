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
 * 🧪 Security records kept for visitors who ask not to be tracked (#343)
 * ============================================================================
 *
 * The "always keep" list once named actions the code never records, so failed
 * sign-ins, lockouts and reset requests were dropped. These tests compare the
 * list with the real logActivity() calls under web/.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * ============================================================================
 */

declare(strict_types=1);

require_once __DIR__ . '/../../web/_functions/activity_logger.php'; // The code under test.

/**
 * Every action the code records, with the statuses written next to it.
 *
 * Reads direct logActivity('name', ...) calls, the timed-job helper, and the
 * staff-link screen, which puts the name in $action first. Comment lines are
 * ignored, so an example in a comment cannot count as a call.
 *
 * @return array<string, array<int, string>>  Action => literal statuses.
 */
function g2ml_security_records_test_calls(): array
{
    $calls    = []; // The result.
    $folder   = new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/web', FilesystemIterator::SKIP_DOTS); // All of web/.
    $patterns = [ // The three ways an action name reaches the logger.
        "/\\blogActivity\\(\\s*'([a-z_]+)'(?:\\s*,\\s*'([a-z_]+)')?/", // A direct call.
        "/\\bg2ml_timedJobsLog\\(\\s*'([a-z_]+)'/", // The timed-job helper.
        "/\\\$action\\s*=\\s*'(staff_link_[a-z_]+)'/", // The staff-link screen.
    ];

    foreach (new RecursiveIteratorIterator($folder) as $file) // Each file.
    {
        if ($file->getExtension() !== 'php') // Only PHP holds calls.
        {
            continue; // Next file.
        }

        $code = (string) file_get_contents($file->getPathname()); // Its text.
        $code = (string) preg_replace('#^\s*(//|\*|/\*).*$#m', '', $code); // Drop comment lines.

        foreach ($patterns as $pattern) // Each way of calling.
        {
            preg_match_all($pattern, $code, $matches, PREG_SET_ORDER); // Find them.

            foreach ($matches as $match) // Each call found.
            {
                if (!isset($calls[$match[1]])) // First sight of this action.
                {
                    $calls[$match[1]] = []; // No statuses yet.
                }

                if (isset($match[2]) && $match[2] !== '') // A literal status.
                {
                    $calls[$match[1]][] = $match[2]; // Remember it.
                }
            }
        }
    }

    return $calls; // Everything found.
}

test('security records: every listed action and status is used by a real call (#343)', function (): void
{
    $calls = g2ml_security_records_test_calls(); // What the code records.

    foreach (g2ml_activitySecurityRecords() as $action => $statuses) // The security list.
    {
        assert_true(isset($calls[$action]), $action . ' is listed but no code records it');

        if ($statuses === null) // All statuses kept.
        {
            continue; // Nothing more to compare.
        }

        foreach ($statuses as $status) // Each listed status.
        {
            assert_true(in_array($status, $calls[$action], true), $action . ' / ' . $status . ' is listed but no code records it');
        }
    }

    foreach (g2ml_activityStaffActions() as $action) // The staff list.
    {
        assert_true(isset($calls[$action]), $action . ' is listed but no code records it');
    }
});

test('security records: every unsuccessful sign-in status is kept (#343)', function (): void
{
    $calls = g2ml_security_records_test_calls(); // What the code records.

    foreach ($calls['login'] as $status) // Each sign-in outcome.
    {
        $kept = g2ml_activityIsSecurityRecord('login', $status, []); // Ask the logger's rule.
        assert_same($status !== 'success', $kept, 'login / ' . $status);
    }
});

test('security records: reset requests are kept, and ordinary activity is not (#343)', function (): void
{
    assert_true(g2ml_activityIsSecurityRecord('password_reset_request', 'success', [])); // The name from the issue.
    assert_false(g2ml_activityIsSecurityRecord('logout', 'success', [])); // Routine sign-out.
    assert_false(g2ml_activityIsSecurityRecord('redirect', 'success', [])); // A click.
    assert_false(g2ml_activityIsSecurityRecord('create_link', 'success', [])); // Making a link.
    assert_false(g2ml_activityIsSecurityRecord('assign_account_type', 'success', ['userUID' => 0])); // Automatic at sign-up.
    assert_true(g2ml_activityIsSecurityRecord('assign_account_type', 'success', ['userUID' => 7])); // Given by a person.
});

test('security records: signing out devices, a data export request and the new sign-in refusals are kept (#348)', function (): void
{
    assert_true(g2ml_activityIsSecurityRecord('revoke_session', 'success', [])); // One device.
    assert_true(g2ml_activityIsSecurityRecord('revoke_all_sessions', 'success', [])); // All others.
    assert_true(g2ml_activityIsSecurityRecord('data_export_requested', 'success', [])); // A copy was made.
    assert_true(g2ml_activityIsSecurityRecord('login', 'unknown_email', [])); // No such account.
    assert_true(g2ml_activityIsSecurityRecord('login', 'inactive', [])); // Switched-off account.
});
