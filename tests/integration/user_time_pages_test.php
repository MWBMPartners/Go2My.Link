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
 * 🧪 Database tests — the dashboard works in the profile's time zone (#353)
 * ============================================================================
 *
 * Real pages from a test copy of the site: a typed start date is stored in UTC,
 * shown back unchanged, kept exactly when untouched, and refused when the
 * clocks skip it.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #353
 * ============================================================================
 */

// Types are checked strictly.
declare(strict_types=1);

// The shared helpers for signing in and posting forms come from the files below.
require_once __DIR__ . '/unfinished_controls_test.php';

// The same database connection the other files use.
$g2mlUserTimeDb = g2ml_test_connect(
    getenv('G2ML_TEST_DB_SOCKET'),
    g2ml_test_env('G2ML_TEST_DB_HOST', '127.0.0.1'),
    (int) g2ml_test_env('G2ML_TEST_DB_PORT', '3306'),
    g2ml_test_env('G2ML_TEST_DB_NAME', 'mwtools_Go2MyLink'),
    g2ml_test_env('G2ML_TEST_DB_USER', 'root'),
    g2ml_test_env('G2ML_TEST_DB_PASS', '')
);

// Without a database there is nothing to test; the runner reports that itself.
if ($g2mlUserTimeDb !== null)
{
    test('#353: link dates are typed and shown in the profile zone and stored in UTC', function () use ($g2mlUserTimeDb): void
    {
        $db        = $g2mlUserTimeDb;
        $sessionID = g2mlDebugTest_signIn($db, 'User', 'User');
        $email     = $sessionID . '@debug319.test';
        $userUID   = (string) g2mlUnfinishedTest_row($db, 'SELECT `userUID` FROM `tblUsers` WHERE `email` = ?', array($email))['userUID'];
        // The session file holds no zone: the page must read it from the account.
        g2mlCaptchaTest_run($db, "UPDATE `tblUsers` SET `timezone` = 'Asia/Kolkata' WHERE `userUID` = ?", array($userUID));
        $read = 'SELECT `urlUID`, `startDate`, `endDate` FROM `tblShortURLs` WHERE `shortCode` = ?';

        // Create a link whose start and end times are given in the Kolkata time zone.
        try
        {
            $made = g2mlUnfinishedTest_submit('admin', '/index.php?route=links/create', 'create-link-form', array(
                'destination_url' => 'https://example.com/tz', 'custom_code' => 'tz353link', 'is_active' => '1',
                'start_date' => '2027-01-15T09:05', 'end_date' => '2027-07-01T00:15', 'date_zone' => 'Asia/Kolkata',
            ), $sessionID);

            // Check the create succeeded and that the saved times are stored as UTC (Kolkata is 5.5 hours ahead).
            assert_contains('303', $made['status'], $made['body']);
            $row = g2mlUnfinishedTest_row($db, $read, array('tz353link'));
            assert_same('2027-01-15 03:35:00', $row['startDate']);
            assert_same('2027-06-30 18:45:00', $row['endDate']);

            // Seconds that the box cannot show must survive an untouched save.
            g2mlCaptchaTest_run($db, "UPDATE `tblShortURLs` SET `startDate` = '2027-01-15 03:35:42' WHERE `shortCode` = 'tz353link'");

            // Open the edit page and check it shows the times back in the Kolkata zone.
            $path = '/index.php?route=links/edit&id=tz353link';
            $page = g2mlDebugTest_get('admin', 'go2my.link', $path, $made['session']);
            assert_contains('value="2027-01-15T09:05"', $page['body']);
            assert_contains('value="2027-07-01T00:15"', $page['body']);
            assert_contains('Asia/Kolkata', $page['body']);

            // Save the edit form again with the same times and check the stored UTC start keeps the 42 seconds of the old value.
            $fields = array('destination_url' => 'https://example.com/tz', 'active_switch_shown' => '1', 'is_active' => '1',
                'start_date' => '2027-01-15T09:05', 'end_date' => '2027-07-01T00:15', 'date_zone' => 'Asia/Kolkata');
            $saved  = g2mlUnfinishedTest_submit('admin', $path, 'edit-link-form', $fields, $made['session']);
            assert_contains('303', $saved['status'], $saved['body']);
            assert_same('2027-01-15 03:35:42', g2mlUnfinishedTest_row($db, $read, array('tz353link'))['startDate']);

            // A time London skips: refused, shown back as typed, nothing saved.
            $fields['date_zone']  = 'Europe/London';
            $fields['start_date'] = '2027-03-28T01:30';
            $refused              = g2mlUnfinishedTest_submit('admin', $path, 'edit-link-form', $fields, $saved['session']);
            assert_contains('200', $refused['status']);
            assert_contains('does not exist in Europe/London', $refused['body']);
            assert_contains('value="2027-03-28T01:30"', $refused['body']);
            assert_same('2027-01-15 03:35:42', g2mlUnfinishedTest_row($db, $read, array('tz353link'))['startDate']);

            // The list shows the creation date; a late UTC evening is the next day in India.
            g2mlCaptchaTest_run($db, "UPDATE `tblShortURLs` SET `createdAt` = '2026-03-10 20:00:00' WHERE `shortCode` = 'tz353link'");
            $list = g2mlDebugTest_get('admin', 'go2my.link', '/index.php?route=links', $saved['session']);
            assert_contains('11 Mar 2026', $list['body']);
            assert_contains('datetime="2026-03-10T20:00:00Z"', $list['body']);

            // Statistics are not shifted, and the page says so.
            $analytics = g2mlDebugTest_get('admin', 'go2my.link', '/index.php?route=analytics', $saved['session']);
            assert_contains('counted by UTC day', $analytics['body']);
        }
        finally
        {
            g2mlCaptchaTest_run($db, "DELETE FROM `tblShortURLs` WHERE `shortCode` = 'tz353link'");
        }
    });
}
