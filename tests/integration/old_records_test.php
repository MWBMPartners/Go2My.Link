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
 * Integration tests — deleting old records after their periods (#346, D-062)
 * ============================================================================
 *
 * Old and new rows of the three kinds are written, the real clean-up job is
 * run, and what is left is checked: with the switch off, with the periods at
 * 0, with the default periods, in small batches, and when the time is used up.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #346
 * ============================================================================
 */

// Types are checked strictly.
declare(strict_types=1);

// Runs one statement and stops the test if the database refuses it.
$g2mlOldRecordsRun = function (string $sql) use ($db): void
{
    // mysqli_query() answers false when the statement fails.
    if (mysqli_query($db, $sql) === false)
    {
        // Say why.
        throw new RuntimeException('Statement failed: ' . mysqli_error($db));
    }
};

// The marks of the test rows still present, in order.
$g2mlOldRecordsLeft = function () use ($db): array
{
    // One column from each of the three tables.
    $result = mysqli_query($db, "SELECT `errorTitle` AS `mark` FROM `tblErrorLog` WHERE `errorTitle` LIKE 't346-%' UNION ALL SELECT `invitationToken` FROM `tblOrgInvitations` WHERE `invitationToken` LIKE 't346-%' UNION ALL SELECT `sessionID` FROM `tblConsentRecords` WHERE `sessionID` LIKE 't346-%' ORDER BY `mark`");
    // Collected here.
    $marks = [];

    // One row at a time.
    while ($row = mysqli_fetch_assoc($result))
    {
        // Keep the mark.
        $marks[] = $row['mark'];
    }

    // Hand back the result.
    return $marks;
};

test('old records (#346): only rows past their period are deleted, and only with the clean-up on', function () use ($db, $g2mlOldRecordsRun, $g2mlOldRecordsLeft): void
{
    // The settings this test changes.
    $names = ['retention.enforcement_enabled', 'retention.error_log_days', 'retention.dead_invitation_days', 'retention.consent_record_years', 'retention.contact_message_months'];
    // Their values as imported.
    $saved = [];

    // Take each in turn.
    foreach ($names as $name)
    {
        // Remember it.
        $saved[$name] = getSetting($name, null);
    }

    // The defaults of D-062 come from seed 098.
    assert_same([90, 30, 6], [$saved['retention.error_log_days'], $saved['retention.dead_invitation_days'], $saved['retention.consent_record_years']]);
    // The contact message period comes from seed 099 (#352, D-073).
    assert_same(12, $saved['retention.contact_message_months']);

    // Parents the invitations need; existing rows are left alone.
    $g2mlOldRecordsRun("INSERT IGNORE INTO `tblSubscriptionTiers` (`tierID`, `tierName`) VALUES ('free', 'Free')");
    // The organisation.
    $g2mlOldRecordsRun("INSERT IGNORE INTO `tblOrganisations` (`orgHandle`, `orgName`, `orgFallbackURL`, `tierID`, `isActive`) VALUES ('[default]', 'Default Test Org', 'https://go2my.link/fallback', 'free', 1)");
    // The inviter.
    $g2mlOldRecordsRun("INSERT INTO `tblUsers` (`email`, `username`, `passwordHash`, `firstName`, `lastName`) VALUES ('old346@example.test', 'old346', 'x', 'Old', 'Records')");
    // Their number.
    $userUID = (int) mysqli_insert_id($db);

    // Everything is put back even if a check fails.
    try
    {
        // Fault records either side of 90 days.
        foreach (['t346-e-old1' => 91, 't346-e-old2' => 400, 't346-e-new' => 89] as $mark => $daysAgo)
        {
            // Write it.
            $g2mlOldRecordsRun("INSERT INTO `tblErrorLog` (`errorTitle`, `createdAt`) VALUES ('" . $mark . "', DATE_SUB(NOW(), INTERVAL " . $daysAgo . " DAY))");
        }

        // Invitations: mark => status, days since expiry (negative: still to come).
        foreach (['t346-i-pending' => ['pending', 31], 't346-i-expired' => ['expired', 31], 't346-i-cancelled' => ['cancelled', 31], 't346-i-accepted' => ['accepted', 900], 't346-i-recent' => ['cancelled', 29], 't346-i-live' => ['pending', -3]] as $mark => $case)
        {
            // Write it, each to its own address.
            $g2mlOldRecordsRun("INSERT INTO `tblOrgInvitations` (`orgHandle`, `email`, `invitationToken`, `invitedByUserUID`, `status`, `expiresAt`) VALUES ('[default]', '" . $mark . "@example.test', '" . $mark . "', " . $userUID . ", '" . $case[0] . "', DATE_SUB(NOW(), INTERVAL " . $case[1] . " DAY))");
        }

        // Cookie choices either side of 6 years; the old one is its owner's only choice.
        foreach (['t346-c-old' => '6 YEAR) - INTERVAL 1 DAY', 't346-c-new' => '6 YEAR) + INTERVAL 1 DAY'] as $mark => $age)
        {
            // Write it.
            $g2mlOldRecordsRun("INSERT INTO `tblConsentRecords` (`sessionID`, `consentType`, `consentGiven`, `createdAt`) VALUES ('" . $mark . "', 'analytics', 1, DATE_SUB(NOW(), INTERVAL " . $age . ")");
        }

        // All eleven rows.
        $all = $g2mlOldRecordsLeft();
        // They were written.
        assert_same(11, count($all));

        // Switched off: nothing is touched.
        setSetting('retention.enforcement_enabled', false, 'System');
        // Run the job.
        g2ml_cronRunRetentionJob(30, 500);
        // All still there.
        assert_same($all, $g2mlOldRecordsLeft());

        // Switched on with every period 0: never.
        setSetting('retention.enforcement_enabled', true, 'System');

        // The three periods.
        foreach (['retention.error_log_days', 'retention.dead_invitation_days', 'retention.consent_record_years'] as $name)
        {
            // Never.
            setSetting($name, 0, 'System');
        }

        // Run the job.
        $never = g2ml_cronRunRetentionJob(30, 500);
        // Each says it is off.
        assert_same([['skipped' => 'disabled'], ['skipped' => 'disabled'], ['skipped' => 'disabled']], [$never['errorRecords'], $never['invitations'], $never['consentRecords']]);
        // All still there.
        assert_same($all, $g2mlOldRecordsLeft());

        // No time left: nothing is deleted and the report says there may be more.
        assert_same(['swept' => 0, 'batches' => 0, 'partial' => true], g2ml_retentionPurgeErrorLog(90, 500, microtime(true) - 1));

        // One row per batch still gets them all.
        $batched = g2ml_retentionPurgeErrorLog(90, 1, microtime(true) + 30);
        // At least the two old ones, one at a time.
        assert_true($batched['swept'] >= 2 && $batched['batches'] >= $batched['swept']);

        // The defaults.
        foreach ($names as $name)
        {
            // The first stays on.
            if ($name !== 'retention.enforcement_enabled')
            {
                // As imported.
                setSetting($name, $saved[$name], 'System');
            }
        }

        // Run the job as the page-visit fallback does.
        $report = g2ml_cronRunRetentionJob(30, 500, false);
        // Nothing failed.
        assert_false(isset($report['failed']));
        // Exactly the rows within their periods, and the accepted invitation.
        assert_same(['t346-c-new', 't346-e-new', 't346-i-accepted', 't346-i-live', 't346-i-recent'], $g2mlOldRecordsLeft());
        // The run's record keeps the counts.
        assert_same(3, g2ml_timedJobsRunSummary($report)['invitations']['swept']);
    }
    // Always runs.
    finally
    {
        // Put the settings back.
        foreach ($saved as $name => $value)
        {
            // One at a time.
            setSetting($name, $value, 'System');
        }

        // Remove what is left of the test rows.
        $g2mlOldRecordsRun("DELETE FROM `tblErrorLog` WHERE `errorTitle` LIKE 't346-%'");
        // Cookie choices.
        $g2mlOldRecordsRun("DELETE FROM `tblConsentRecords` WHERE `sessionID` LIKE 't346-%'");
        // The user; their invitations go with them.
        $g2mlOldRecordsRun('DELETE FROM `tblUsers` WHERE `userUID` = ' . $userUID);
    }
});
