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
 * 🧪 Integration tests — the clean-up on at launch (#253)
 * ============================================================================
 *
 * A freshly imported database has the clean-up switched off; migration 052
 * switches it on and can be run twice; and the real Privacy Policy
 * page, served by a web server, shows the numbers and wording that match the
 * settings.
 *
 * Uses the web server of debug_access_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #253
 * ============================================================================
 */

// Types are checked strictly.
declare(strict_types=1);

// The three settings named in the migration, read straight from the database.
$g2mlRetentionRows = function () use ($db): array
{
    // Set $result for the checks below.
    $result = mysqli_query($db, "SELECT `settingID`, `settingValue`, `settingDefault` FROM `tblSettings` WHERE `settingScope` = 'System' AND `settingID` IN ('retention.enforcement_enabled', 'retention.activity_log_anonymise_days', 'retention.activity_log_purge_days') ORDER BY `settingID`");
    // Set $rows for the checks below.
    $rows   = [];

    // One row at a time.
    while ($row = mysqli_fetch_assoc($result))
    {
        // Keep this row.
        $rows[$row['settingID']] = [$row['settingValue'], $row['settingDefault']];
    }

    // Hand back the result.
    return $rows;
};

// Read while the test files are being loaded, before any test changes anything.
$g2mlRetentionAsImported = $g2mlRetentionRows();

test('retention (#253): a freshly imported database has the clean-up off, nothing anonymised by age or deleted', function () use ($g2mlRetentionAsImported): void
{
    // The result must equal what is expected.
    assert_same(
        [
            'retention.activity_log_anonymise_days' => ['0', '0'],
            'retention.activity_log_purge_days'     => ['0', '0'],
            'retention.enforcement_enabled'         => ['0', '0'],
        ],
        $g2mlRetentionAsImported
    );
});

test('retention (#253): migration 052 turns the old 90 into 0, switches the clean-up on, and a second run changes nothing', function () use ($db, $database, $g2mlRetentionRows): void
{
    // Runs the migration and returns how many rows each of its UPDATEs changed.
    $migrate = function () use ($db, $database): array
    {
        // Set $sql for the checks below.
        $sql = str_replace('USE `mwtools_Go2MyLink`;', 'USE `' . $database . '`;', (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/migrations/052_retention_on_at_launch.sql'));

        // Run the whole file; stop if its first statement fails.
        if (mysqli_multi_query($db, $sql) === false)
        {
            // Report the failure with the database's reason.
            throw new RuntimeException('Migration 052 failed: ' . mysqli_error($db));
        }

        // Set $changed for the checks below.
        $changed = [];

        // Read the result of each statement in turn.
        do
        {
            // Set $result for the checks below.
            $result = mysqli_store_result($db);

            // A statement that returns no rows.
            if ($result === false)
            {
                // A statement with no rows to show: USE, then the UPDATE.
                $changed[] = mysqli_affected_rows($db);
            }
            // Otherwise there are rows to throw away.
            else
            {
                // Release the rows.
                mysqli_free_result($result);
            }

            // The last statement has been reached.
            if (!mysqli_more_results($db))
            {
                // Leave the loop.
                break;
            }

            // Stop if a later statement fails.
            if (mysqli_next_result($db) === false)
            {
                // Report the failure with the database's reason.
                throw new RuntimeException('Migration 052 failed: ' . mysqli_error($db));
            }
        }
        while (true);

        // Hand back the result.
        return array_slice($changed, 1);
    };

    // Puts one setting's value and recorded default in place.
    $put = function (string $name, string $value, string $default) use ($db): void
    {
        // Prepared statement for the two columns.
        $statement = mysqli_prepare($db, "UPDATE `tblSettings` SET `settingValue` = ?, `settingDefault` = ? WHERE `settingID` = ? AND `settingScope` = 'System'");
        // The three values.
        mysqli_stmt_bind_param($statement, 'sss', $value, $default, $name);
        // Write them.
        mysqli_stmt_execute($statement);
        // Release the statement.
        mysqli_stmt_close($statement);
    };

    // Set $before for the checks below.
    $before = $g2mlRetentionRows();
    // The two settings the file changes.
    $switch = 'retention.enforcement_enabled';
    // The period.
    $days = 'retention.activity_log_anonymise_days';

    // The settings are put back even if a check fails.
    try
    {
        // An existing database before launch: off, and the old default of 90.
        $put($switch, '0', '0');
        // The old default.
        $put($days, '90', '90');
        // Value changed, default changed, switched on.
        assert_same([1, 1, 1], $migrate(), 'The first run');
        // Never.
        assert_same(['0', '0'], $g2mlRetentionRows()[$days]);
        // On.
        assert_same(['1', '0'], $g2mlRetentionRows()[$switch]);
        // The result must equal what is expected.
        assert_same([0, 0, 0], $migrate(), 'The second run changes nothing');

        // A 90 chosen after the first run is kept.
        $put($days, '90', '0');
        // Nothing to change.
        assert_same([0, 0, 0], $migrate());
        // Still 90.
        assert_same(['90', '0'], $g2mlRetentionRows()[$days]);

        // A number somebody chose on an old database is kept.
        $put($days, '45', '90');
        // Only the recorded default changes.
        assert_same([0, 1, 0], $migrate());
        // Still 45.
        assert_same(['45', '0'], $g2mlRetentionRows()[$days]);
        // Deleting is left alone.
        assert_same($before['retention.activity_log_purge_days'], $g2mlRetentionRows()['retention.activity_log_purge_days']);
    }
    // Always runs.
    finally
    {
        // Each of the two settings.
        foreach ([$switch, $days] as $name)
        {
            // Put the saved values back.
            $put($name, $before[$name][0], $before[$name][1]);
        }
    }
});

test('retention (#253): the old data move cannot switch the clean-up on', function (): void
{
    // The mover and every file it runs.
    $files = array_merge([dirname(__DIR__, 2) . '/web/_sql/move_old_data.php'], glob(dirname(__DIR__, 2) . '/web/_sql/migrations/00[0-8]_*.sql'));
    // The files were found.
    assert_true(count($files) > 5);

    // Each one in turn.
    foreach ($files as $file)
    {
        // The text of the file.
        $text = (string) file_get_contents($file);
        // It never names the switch.
        assert_false(str_contains($text, 'retention.enforcement_enabled'), basename($file));
    }
});

test('retention (#253): the Privacy Policy page follows the settings', function () use ($db): void
{
    // Set $names for the checks below.
    $names = ['retention.enforcement_enabled', 'retention.activity_log_anonymise_days', 'retention.activity_log_purge_days', 'cron.enabled', 'compliance.data_deletion_grace_days', 'gdpr.deletion_job_enabled', 'gdpr.deletion_job_dry_run'];
    // These may be empty to begin with.
    $mayBeEmpty = ['cron.dispatch_token_hash', 'gdpr.deletion_job_actor_uid'];
    // Set $saved for the checks below.
    $saved = [];

    // Take each value in turn.
    foreach ($names as $name)
    {
        $saved[$name] = getSetting($name, null);
        // This must be so.
        assert_true($saved[$name] !== null, 'The setting is missing: ' . $name);
    }

    // Each of the others, empty or not.
    foreach ($mayBeEmpty as $name)
    {
        // Remember it.
        $saved[$name] = getSetting($name, null);
    }

    // The web server's copy of the site, and the file that says which copy it is.
    $channelFile = g2mlDebugTest_site()['web'] . '/.g2ml-channel';
    // What it held before, or false when there was none.
    $channelBefore = false;

    // Only an existing file is read.
    if (is_file($channelFile))
    {
        // Its contents.
        $channelBefore = file_get_contents($channelFile);
    }

    // An active account to record erasures under.
    mysqli_query($db, "INSERT INTO `tblUsers` (`email`, `username`, `passwordHash`, `firstName`, `lastName`) VALUES ('retention253@example.test', 'retention253', 'x', 'Test', 'Actor')");
    // Its number.
    $actorUID = (int) mysqli_insert_id($db);

    // The page's text as a visitor reads it.
    $page = function (string $host = 'go2my.link', string $sessionID = ''): string
    {
        // Set $response for the checks below.
        $response = g2mlDebugTest_get('main', $host, '/index.php?route=legal/privacy', $sessionID);
        // This text must be present.
        assert_contains('200', $response['status']);
        // This must not be so.
        assert_false(str_contains($response['body'], 'legal.privacy_retention_'), 'A key name is showing');
        // No {name} place may be left in the text.
        assert_same(0, preg_match('/\{(ip|purge|grace|export|api|error|invitation|consent|contact)_/', $response['body']), 'A number was not filled in');

        // Hand back the result.
        return html_entity_decode($response['body'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    };

    // The three periods of #346 are changed too, and put back with the rest.
    foreach (['retention.error_log_days', 'retention.dead_invitation_days', 'retention.consent_record_years', 'retention.contact_message_months'] as $name)
    {
        // Remember it.
        $saved[$name] = getSetting($name, null);
        // Seed 098 must have made it.
        assert_true($saved[$name] !== null, 'The setting is missing: ' . $name);
    }

    // The settings are put back even if a check fails.
    try
    {
        // The account must have been made.
        assert_true($actorUID > 0, 'The test account was not made: ' . mysqli_error($db));
        // The web server acts as the live copy.
        file_put_contents($channelFile, 'live');
        // The page-visit route is closed for this run, so the timer is what
        // lets the clean-up run here.
        setSetting('cron.enabled', true, 'System');
        // No token yet.
        setSetting('cron.dispatch_token_hash', null, 'System');
        // Real erasure, with an account.
        setSetting('gdpr.deletion_job_enabled', true, 'System');
        // Not practice mode.
        setSetting('gdpr.deletion_job_dry_run', false, 'System');
        // The account.
        setSetting('gdpr.deletion_job_actor_uid', $actorUID, 'System');
        // Choose the setting for this check.
        setSetting('retention.enforcement_enabled', true, 'System');
        // Choose the setting for this check.
        setSetting('retention.activity_log_anonymise_days', 61, 'System');
        // Choose the setting for this check.
        setSetting('retention.activity_log_purge_days', 0, 'System');
        // Choose the setting for this check.
        setSetting('compliance.data_deletion_grace_days', 21, 'System');

        // Without a token nothing can run, whatever the switches say.
        $noToken = $page();
        // The clean-up is not claimed.
        assert_contains('The automatic clean-up is not running at present', $noToken);
        // Erasure is not claimed.
        assert_contains('Requests are not being carried out automatically at present', $noToken);

        // A token of the right shape.
        setSetting('cron.dispatch_token_hash', str_repeat('a', 64), 'System');

        // Set $on for the checks below.
        $on = $page();
        // Erasure is described as a scheduled job.
        assert_contains('Once a request is at least 21 days old, a scheduled job carries it out', $on);
        // This text must be present.
        assert_contains('Once a click record is more than 61 days old', $on);
        // This text must be present.
        assert_contains('once that record is more than 61 days old', $on);
        // This text must be present.
        assert_contains('Duration of account + at least 21 days', $on);
        // This text must be present.
        assert_contains('there is a 21-day grace period', $on);
        // This text must be present.
        assert_contains('These records are not deleted automatically.', $on);
        // This text must be present.
        assert_contains('Daily click counts', $on);

        // Choose the setting for this check.
        setSetting('retention.activity_log_purge_days', 200, 'System');
        // This text must be present.
        assert_contains('About 200 days', $page());

        // Practice mode erases nobody.
        setSetting('gdpr.deletion_job_dry_run', true, 'System');
        // The page says so.
        assert_contains('Accounts are not being erased automatically at present', $page());
        // Real mode again, but erasure off.
        setSetting('gdpr.deletion_job_dry_run', false, 'System');
        // Off.
        setSetting('gdpr.deletion_job_enabled', false, 'System');
        // The page says so.
        assert_contains('Accounts are not being erased automatically at present', $page());
        // On again.
        setSetting('gdpr.deletion_job_enabled', true, 'System');

        // A copy that is not the live one words the page the same way.
        file_put_contents($channelFile, 'alpha');
        // Its page, as a global administrator, who may use a test copy (#357).
        $testCopy = $page('alpha.go2my.link', g2mlDebugTest_signIn($db, 'GlobalAdmin', 'GlobalAdmin'));
        // The live copy cleans the shared database, and the page says so.
        assert_contains('Once a click record is more than 61 days old', $testCopy);
        // The clean-up is not denied.
        assert_false(str_contains($testCopy, 'is not running at present'), 'A test copy denies the clean-up');
        // Erasure by the live copy is stated too.
        assert_contains('Once a request is at least 21 days old, a scheduled job carries it out', $testCopy);
        // Sessions and API records as on the live copy.
        assert_false(str_contains($testCopy, 'are not being deleted automatically at present'), 'A test copy denies deleting');
        // Live again.
        file_put_contents($channelFile, 'live');

        // The default: nothing is anonymised by age (D-065).
        setSetting('retention.activity_log_purge_days', 0, 'System');
        // No period.
        setSetting('retention.activity_log_anonymise_days', 0, 'System');

        // Switched on and off, the page says the same.
        foreach ([true, false] as $enforced)
        {
            // Choose the setting for this check.
            setSetting('retention.enforcement_enabled', $enforced, 'System');
            // The page.
            $never = $page();
            // Section 2.2.
            assert_contains('Neither is removed because of the age of the record.', $never);
            // The click row.
            assert_contains('Click records, including the IP address and browser details (the user agent text your browser sends), are kept with no time limit.', $never);
            // The activity row.
            assert_contains('These records, including the IP address and browser details, are kept with no time limit', $never);
            // Nothing promises removal.
            assert_false(str_contains($never, 'days old, an automatic clean-up'), 'The page promises removal');
        }

        // #346: the three rows, with the clean-up on and their own numbers.
        setSetting('retention.enforcement_enabled', true, 'System');
        // Fault records.
        setSetting('retention.error_log_days', 71, 'System');
        // Invitations.
        setSetting('retention.dead_invitation_days', 17, 'System');
        // Cookie choices.
        setSetting('retention.consent_record_years', 4, 'System');
        // The page.
        $periods = $page();
        // Each number is printed.
        assert_contains('Days kept: 71', $periods);
        // Invitations.
        assert_contains('Days kept after expiry: 17', $periods);
        // Cookie choices.
        assert_contains('Years kept: 4', $periods);
        // Contact messages (#352).
        setSetting('retention.contact_message_months', 7, 'System');
        // The page.
        $messagePage = $page();
        // The number, and what the form collects.
        assert_contains('Months kept: 7', $messagePage);
        // Section 2.7.
        assert_contains('When you send us a message with the contact form', $messagePage);

        // 0 means never.
        setSetting('retention.error_log_days', 0, 'System');
        // The page.
        $keptFaults = $page();
        // No number for that row.
        assert_false(str_contains($keptFaults, 'Days kept: '), 'A period is still shown');
        // It says so.
        assert_contains('These records are not deleted automatically.', $keptFaults);

        // Switched off, nothing is promised.
        setSetting('retention.enforcement_enabled', false, 'System');
        // The page.
        $notRunning = $page();
        // No invitation period.
        assert_false(str_contains($notRunning, 'Days kept after expiry: '), 'The page still promises deletion');
        // No cookie choice period.
        assert_false(str_contains($notRunning, 'Years kept: '), 'The page still promises deletion');

        // A period again, for the switched-off wording.
        setSetting('retention.activity_log_anonymise_days', 61, 'System');
        // Records would be deleted if the job were on.
        setSetting('retention.activity_log_purge_days', 200, 'System');

        // Choose the setting for this check.
        setSetting('retention.enforcement_enabled', false, 'System');
        // Set $off for the checks below.
        $off = $page();
        // This text must be present.
        assert_contains('The automatic clean-up is not running at present', $off);
        // The IP address line says there is no time limit at present.
        assert_contains('it is kept there, with your browser details, with no time limit', $off);
        // This must not be so.
        assert_false(str_contains($off, 'more than 61 days old'), 'The page still promises removal');
        // This must not be so.
        assert_false(str_contains($off, 'About 200 days'), 'The page still promises deletion');
    }
    // Always runs.
    finally
    {
        // Take each value in turn.
        foreach ($saved as $name => $value)
        {
            // Choose the setting for this check.
            setSetting($name, $value, 'System');
        }

        // Remove the test account.
        mysqli_query($db, 'DELETE FROM `tblUsers` WHERE `userUID` = ' . $actorUID);

        // There was no channel file before.
        if ($channelBefore === false)
        {
            // Take ours away.
            unlink($channelFile);
        }
        // There was one.
        else
        {
            // Put it back.
            file_put_contents($channelFile, $channelBefore);
        }
    }
});
