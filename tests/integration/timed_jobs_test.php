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
 * 🧪 Integration tests — timed jobs: the token, the record of runs and the
 *    staff page, against a real database and real web requests (#178)
 * ============================================================================
 *
 * Uses the temporary copy of the site and the web servers from
 * debug_access_test.php, so the secret address and the staff page are asked
 * for over HTTP, exactly as a timer and a browser would. Each test puts back
 * every setting it changed and removes the rows it added.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #178
 * ============================================================================
 */

declare(strict_types=1);

// Do nothing when no test database connection was handed in.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

require_once __DIR__ . '/debug_access_test.php';

// Point the application's database functions at the test server, as the other
// integration files do. Each constant is guarded, so the files can be loaded
// in any order.
foreach (['DB_HOST' => ['G2ML_TEST_DB_HOST', '127.0.0.1'], 'DB_USER' => ['G2ML_TEST_DB_USER', 'root'], 'DB_NAME' => ['G2ML_TEST_DB_NAME', 'mwtools_Go2MyLink']] as $g2mlTimedJobsConstant => $g2mlTimedJobsSource)
{
    if (!defined($g2mlTimedJobsConstant))
    {
        define($g2mlTimedJobsConstant, g2ml_test_env($g2mlTimedJobsSource[0], $g2mlTimedJobsSource[1]));
    }
}

// The port must be a whole number, as the application expects.
if (!defined('DB_PORT'))
{
    define('DB_PORT', (int) g2ml_test_env('G2ML_TEST_DB_PORT', '3306'));
}

// The password may be empty, so only a missing variable is replaced.
if (!defined('DB_PASS'))
{
    $g2mlTimedJobsPass = getenv('G2ML_TEST_DB_PASS');

    // An unset variable means an empty password.
    if ($g2mlTimedJobsPass === false)
    {
        $g2mlTimedJobsPass = '';
    }

    // Define the password constant for the application database code.
    define('DB_PASS', $g2mlTimedJobsPass);
}

// The connection character set is always utf8mb4.
if (!defined('DB_CHARSET'))
{
    define('DB_CHARSET', 'utf8mb4');
}

// The folder holding the site's function files.
$g2mlTimedJobsFunctionsDir = dirname(__DIR__, 2) . '/web/_functions/';

require_once $g2mlTimedJobsFunctionsDir . 'db_connect.php';
require_once $g2mlTimedJobsFunctionsDir . 'db_query.php';
require_once $g2mlTimedJobsFunctionsDir . 'security.php';
require_once $g2mlTimedJobsFunctionsDir . 'settings.php';
require_once $g2mlTimedJobsFunctionsDir . 'dnt.php';
require_once $g2mlTimedJobsFunctionsDir . 'activity_logger.php';
require_once $g2mlTimedJobsFunctionsDir . 'cron.php';

// Load the timed jobs functions when that file exists.
if (is_file($g2mlTimedJobsFunctionsDir . 'timed_jobs.php'))
{
    require_once $g2mlTimedJobsFunctionsDir . 'timed_jobs.php';
}

/**
 * Mark the temporary copy of the site as a channel, or remove the mark ('').
 */
function g2mlTimedJobsTest_mark(string $channel): void
{
    $file = g2mlDebugTest_site()['web'] . '/.g2ml-channel';

    // Remove any earlier mark first.
    if (is_file($file))
    {
        unlink($file);
    }

    // Write the new channel name into the mark file, unless an empty one means no mark.
    if ($channel !== '')
    {
        file_put_contents($file, $channel . "\n");
    }
}

/**
 * Ask the secret address, with an optional token header and POST body.
 *
 * @param  array<string, string> $headers  Extra request headers.
 * @param  array<string, string> $post     Sent as a form body when not empty.
 * @return array{status: string, body: string}
 */
function g2mlTimedJobsTest_call(string $host, string $path, array $headers = [], array $post = []): array
{
    $site   = g2mlDebugTest_site();
    $header = 'Host: ' . $host . "\r\n";

    // Add each extra header as its own line.
    foreach ($headers as $name => $value)
    {
        $header .= $name . ': ' . $value . "\r\n";
    }

    // Start with a plain GET request.
    $options = ['header' => $header, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30, 'method' => 'GET'];

    // When there is a form body, send it as a POST.
    if (count($post) > 0)
    {
        $options['method']  = 'POST';
        $options['header'] .= "Content-Type: application/x-www-form-urlencoded\r\n";
        $options['content'] = http_build_query($post);
    }

    // Open the page on the test web server.
    $stream = fopen('http://127.0.0.1:' . $site['ports']['admin'] . $path, 'r', false, stream_context_create(['http' => $options]));

    // Fail loudly when there was no answer.
    if ($stream === false)
    {
        throw new RuntimeException('No answer for ' . $path);
    }

    // Read the answer headers and body, then close the stream.
    $meta = stream_get_meta_data($stream);
    $body = (string) stream_get_contents($stream);
    fclose($stream);

    return ['status' => (string) $meta['wrapper_data'][0], 'body' => $body];
}

/**
 * The value and sensitivity of System settings, to put back afterwards.
 *
 * @param  array<int, string> $settingIDs
 * @return array<string, array{settingValue: string|null, isSensitive: int}|null>
 */
function g2mlTimedJobsTest_saveSettings(mysqli $db, array $settingIDs): array
{
    $saved = [];

    // Read each setting's value and sensitivity as stored.
    foreach ($settingIDs as $settingID)
    {
        $statement = $db->prepare("SELECT `settingValue`, `isSensitive` FROM `tblSettings` WHERE `settingID` = ? AND `settingScope` = 'System'");
        $statement->bind_param('s', $settingID);
        $statement->execute();
        $row = $statement->get_result()->fetch_assoc();
        $statement->close();

        // Keep the row when there is one, or null when the setting did not exist.
        if (is_array($row))
        {
            $saved[$settingID] = ['settingValue' => $row['settingValue'], 'isSensitive' => (int) $row['isSensitive']];
        }
        else
        {
            $saved[$settingID] = null;
        }
    }

    return $saved;
}

/**
 * Put back what g2mlTimedJobsTest_saveSettings() saved, as it was stored, and
 * reload the settings cache. A System row that did not exist before (for
 * example analytics.log_activity, which is seeded at Default scope) is removed.
 */
function g2mlTimedJobsTest_restoreSettings(mysqli $db, array $saved): void
{
    foreach ($saved as $settingID => $row)
    {
        if ($row === null)
        {
            $statement = $db->prepare("DELETE FROM `tblSettings` WHERE `settingID` = ? AND `settingScope` = 'System'");
            $statement->bind_param('s', $settingID);
            $statement->execute();
            $statement->close();

            // loadSettingsCache() adds to the cache and never removes, so a
            // value set during the test would otherwise stay in force.
            unset($GLOBALS['_g2ml_settings_cache']['System'][$settingID]);
            continue;
        }

        // Write the old value and sensitivity back.
        $statement = $db->prepare("UPDATE `tblSettings` SET `settingValue` = ?, `isSensitive` = ? WHERE `settingID` = ? AND `settingScope` = 'System'");
        $statement->bind_param('sis', $row['settingValue'], $row['isSensitive'], $settingID);
        $statement->execute();
        $statement->close();
    }

    // Reload the settings cache so it matches the database again.
    loadSettingsCache();
}

/**
 * Store a System setting as plain text, as the address will read it.
 */
function g2mlTimedJobsTest_store(mysqli $db, string $settingID, ?string $value): void
{
    $statement = $db->prepare("UPDATE `tblSettings` SET `settingValue` = ?, `isSensitive` = 0 WHERE `settingID` = ? AND `settingScope` = 'System'");
    $statement->bind_param('ss', $value, $settingID);

    // Fail loudly when the update did not work.
    if ($statement->execute() === false || $statement->affected_rows < 0)
    {
        throw new RuntimeException('Could not store ' . $settingID . ': ' . $statement->error);
    }

    // Release the statement.
    $statement->close();
}

/**
 * How many run records there are with this trigger source and result.
 */
function g2mlTimedJobsTest_countRuns(mysqli $db, string $source, string $result): int
{
    $statement = $db->prepare('SELECT COUNT(*) FROM `tblScheduledJobRuns` WHERE `triggerSource` = ? AND `runResult` = ?');
    $statement->bind_param('ss', $source, $result);
    $statement->execute();
    $count = (int) $statement->get_result()->fetch_row()[0];
    $statement->close();

    return $count;
}

// The settings that the tests in this file change and put back afterwards.
const G2ML_TIMED_JOBS_TEST_SETTINGS = [
    'cron.enabled', 'cron.dispatch_token', 'cron.dispatch_token_hash', 'cron.dispatch_token_created_at',
    'cron.trigger_method', 'gdpr.deletion_job_enabled', 'gdpr.deletion_job_dry_run', 'gdpr.deletion_job_actor_uid',
    'retention.enforcement_enabled', 'analytics.log_activity', 'cron.stale_warning_hours',
];

// The seed must add the four settings, with no token and a 3-hour warning.
test('timed jobs (#178): seed 092 adds the four settings, with no token and a 3-hour warning', function () use ($db): void
{
    $result = $db->query("SELECT `settingID`, `settingValue`, `settingDataType`, `isSensitive` FROM `tblSettings` WHERE `settingScope` = 'System' AND `settingID` IN ('cron.trigger_method', 'cron.dispatch_token_hash', 'cron.dispatch_token_created_at', 'cron.stale_warning_hours') ORDER BY `settingID`");
    $rows   = $result->fetch_all(MYSQLI_ASSOC);

    // There must be four settings, and the 3-hour warning and empty token must be as seeded.
    assert_same(4, count($rows), 'All four settings must exist');
    assert_same(['cron.dispatch_token_created_at', 'cron.dispatch_token_hash', 'cron.stale_warning_hours', 'cron.trigger_method'], array_column($rows, 'settingID'));
    assert_same('3', $rows[2]['settingValue']);
    assert_same('integer', $rows[2]['settingDataType']);
    assert_same(null, $rows[1]['settingValue'], 'No token is made by a seed');

    // The switches themselves are not looked at here: other tests in this run
    // change them. tests/unit/timed_jobs_test.php checks that seed 092 never
    // touches them, and seed 020 is unchanged in what it switches.
});

// A run is recorded with counts only, old records are removed, and the newest comes first.
test('timed jobs (#178): a run is recorded with counts only, old records go, and the newest comes first', function () use ($db): void
{
    $db->query("DELETE FROM `tblScheduledJobRuns`");

    // Add an old record, record two runs, and read them back, always cleaning up afterwards.
    try
    {
        $db->query("INSERT INTO `tblScheduledJobRuns` (`startedAt`, `jobName`, `triggerSource`, `runResult`) VALUES (DATE_SUB(UTC_TIMESTAMP(), INTERVAL 200 DAY), 'all', 'github', 'ok')");

        // Record a deletion run whose summary holds request numbers, and a skipped run.
        $summary = g2ml_timedJobsRunSummary(['deletion' => ['enabled' => true, 'mode' => 'dry-run', 'due' => 2, 'wouldProcess' => [987654, 987655]]]);
        assert_true(g2ml_timedJobsRecordRun(gmdate('Y-m-d H:i:s', time() - 60), 'deletion', 'dreamhost', 'ok', $summary, 25));
        assert_true(g2ml_timedJobsRecordRun(gmdate('Y-m-d H:i:s'), 'all', 'unspecified', 'skipped', ['reason' => 'already_running'], 0));

        // The 200-day-old record must be gone, the order newest first, and the saved values right.
        $runs = g2ml_timedJobsRecentRuns(10);
        assert_true(is_array($runs));
        assert_same(2, count($runs), 'The record older than 180 days is removed');
        assert_same('skipped', $runs[0]['runResult'], 'Newest first');
        assert_same('dreamhost', $runs[1]['triggerSource']);
        assert_same(25, (int) $runs[1]['elapsedMs']);

        // The stored summary must hold a count but never the request numbers.
        $stored = json_decode((string) $runs[1]['summary'], true);
        assert_same(2, $stored['deletion']['wouldProcessCount']);
        assert_false(str_contains((string) $runs[1]['summary'], '987654'), 'Request numbers are never recorded');
    }
    finally
    {
        $db->query("DELETE FROM `tblScheduledJobRuns`");
    }
});

// Migration 051 must make the table on an older database, and must be safe to run twice.
test('timed jobs (#178): migration 051 makes the table on an older database, and can be run again', function () use ($db): void
{
    $path = dirname(__DIR__, 2) . '/web/_sql/migrations/051_scheduled_job_runs.sql';
    $sql  = (string) file_get_contents($path);
    $sql  = substr($sql, (int) strpos($sql, 'CREATE TABLE IF NOT EXISTS `'));
    $sql  = rtrim(trim($sql), ';');

    // A helper that says whether the table exists.
    $exists = static function () use ($db): int
    {
        $result = $db->query("SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblScheduledJobRuns'");

        return (int) $result->fetch_row()[0];
    };

    // A fresh install has the table.
    assert_same(1, $exists(), 'A fresh install has the table from schema 045');

    // Drop the table to look like an older database.
    $db->query('DROP TABLE `tblScheduledJobRuns`');
    assert_same(0, $exists());

    // Run the migration twice and check the table and its collation, always rebuilding the table afterwards.
    try
    {
        assert_true($db->query($sql) === true, 'Migration 051 must run: ' . $db->error);
        assert_same(1, $exists());
        assert_true($db->query($sql) === true, 'Migration 051 must run again: ' . $db->error);
        assert_same(1, $exists());

        // The table must use the utf8mb4_unicode_ci collation.
        $collation = $db->query("SELECT `TABLE_COLLATION` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblScheduledJobRuns'")->fetch_row()[0];
        assert_same('utf8mb4_unicode_ci', $collation);
    }
    finally
    {
        $schema = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/schema/045_scheduled_job_runs.sql');
        $schema = rtrim(trim(substr($schema, (int) strpos($schema, 'CREATE TABLE IF NOT EXISTS `'))), ';');
        $db->query($schema);
    }
});

// The address must take the token in a header or a POST field, and record what started the run.
test('timed jobs (#178): the address takes the screen\'s token in a header or a POST field, and records what started it', function () use ($db): void
{
    $saved = g2mlTimedJobsTest_saveSettings($db, G2ML_TIMED_JOBS_TEST_SETTINGS);
    $token = bin2hex(random_bytes(32));
    $older = bin2hex(random_bytes(32));

    // Start with an empty record of runs.
    $db->query("DELETE FROM `tblScheduledJobRuns`");

    // Try the address with and without a token, then always put the settings back.
    try
    {
        g2mlTimedJobsTest_mark('live');
        g2mlTimedJobsTest_store($db, 'cron.enabled', '1');
        g2mlTimedJobsTest_store($db, 'cron.dispatch_token', $older);
        g2mlTimedJobsTest_store($db, 'cron.dispatch_token_hash', null);

        // Before a token is made on the screen, the older one works.
        $response = g2mlTimedJobsTest_call('admin.go2my.link', '/cron.php?job=retention&via=webcron', ['X-G2ML-Cron-Token' => $older]);
        assert_contains('200', $response['status'], 'The older token works until a new one is made');
        assert_same(1, g2mlTimedJobsTest_countRuns($db, 'webcron', 'ok'));

        // Once a hash is stored, only the matching token is let in.
        g2mlTimedJobsTest_store($db, 'cron.dispatch_token_hash', g2ml_timedJobsHashToken($token));

        // A token in a header, with the label github, runs the job and is recorded as github.
        $response = g2mlTimedJobsTest_call('admin.go2my.link', '/cron.php?job=retention&via=github', ['X-G2ML-Cron-Token' => $token]);
        assert_contains('200', $response['status'], $response['body']);
        assert_contains('"jobName": "retention"', $response['body']);
        assert_same(1, g2mlTimedJobsTest_countRuns($db, 'github', 'ok'), 'The run is recorded as started by GitHub');

        // A token in a POST body also works, and is recorded as dreamhost.
        $response = g2mlTimedJobsTest_call('admin.go2my.link', '/cron.php?job=retention&via=dreamhost', [], ['token' => $token]);
        assert_contains('200', $response['status'], 'A token in a POST body works too');
        assert_same(1, g2mlTimedJobsTest_countRuns($db, 'dreamhost', 'ok'));

        // A label that is not known is recorded as unspecified.
        $response = g2mlTimedJobsTest_call('admin.go2my.link', '/cron.php?job=retention&via=nonsense', ['X-G2ML-Cron-Token' => $token]);
        assert_contains('200', $response['status']);
        assert_same(1, g2mlTimedJobsTest_countRuns($db, 'unspecified', 'ok'), 'An unknown label is recorded as not stated');

        // A wrong, older, hash-only or missing token is refused with a plain Not Found.
        foreach (['wrong' => ['X-G2ML-Cron-Token' => str_repeat('e', 64)], 'older' => ['X-G2ML-Cron-Token' => $older], 'hash' => ['X-G2ML-Cron-Token' => g2ml_timedJobsHashToken($token)], 'none' => []] as $label => $headers)
        {
            $response = g2mlTimedJobsTest_call('admin.go2my.link', '/cron.php?job=retention&via=webcron', $headers);
            assert_contains('404', $response['status'], 'Refused: ' . $label);
            assert_same('Not Found', $response['body']);
        }

        // None of the refused calls left a record.
        assert_same(1, g2mlTimedJobsTest_countRuns($db, 'webcron', 'ok'), 'A refused call records nothing');

        // A test address refuses the right token (#158).
        $response = g2mlTimedJobsTest_call('admin.alpha.go2my.link', '/cron.php?job=retention&via=github', ['X-G2ML-Cron-Token' => $token]);
        assert_contains('404', $response['status']);
        assert_same(1, g2mlTimedJobsTest_countRuns($db, 'github', 'ok'));
    }
    finally
    {
        g2mlTimedJobsTest_mark('');
        g2mlTimedJobsTest_restoreSettings($db, $saved);
        $db->query("DELETE FROM `tblScheduledJobRuns`");
    }
});

// A report-only run must say how many requests are due, but never their numbers.
test('timed jobs (#178): a report-only run answers with a count of the due requests, never their numbers', function () use ($db): void
{
    $saved = g2mlTimedJobsTest_saveSettings($db, G2ML_TIMED_JOBS_TEST_SETTINGS);
    $token = bin2hex(random_bytes(32));

    // Sign in and add one old pending deletion request for the signed-in user.
    $admin     = g2mlDebugTest_signIn($db, 'User', 'User');
    $userUID   = (int) $db->query("SELECT `userUID` FROM `tblUsers` WHERE `username` = '" . $db->real_escape_string($admin) . "'")->fetch_row()[0];
    $db->query("INSERT INTO `tblDataDeletionRequests` (`userUID`, `requestType`, `status`, `createdAt`) VALUES (" . $userUID . ", 'deletion', 'pending', DATE_SUB(NOW(), INTERVAL 400 DAY))");
    $requestUID = (int) $db->insert_id;

    // Run the deletion job in report-only mode and check the answer, always cleaning up afterwards.
    try
    {
        assert_true($requestUID > 0, 'The request must be added: ' . $db->error);
        g2mlTimedJobsTest_mark('live');
        g2mlTimedJobsTest_store($db, 'cron.enabled', '1');
        g2mlTimedJobsTest_store($db, 'cron.dispatch_token_hash', g2ml_timedJobsHashToken($token));
        g2mlTimedJobsTest_store($db, 'gdpr.deletion_job_enabled', '1');
        g2mlTimedJobsTest_store($db, 'gdpr.deletion_job_dry_run', '1');

        // Call the deletion job through the address.
        $response = g2mlTimedJobsTest_call('admin.go2my.link', '/cron.php?job=deletion&via=github', ['X-G2ML-Cron-Token' => $token]);
        assert_contains('200', $response['status'], $response['body']);

        // The answer must say dry-run and count the due request without listing its number.
        $answer = json_decode($response['body'], true);
        assert_same('dry-run', $answer['jobs']['deletion']['mode']);
        assert_true($answer['jobs']['deletion']['wouldProcessCount'] >= 1, 'The due request is counted');
        assert_same($answer['jobs']['deletion']['due'], $answer['jobs']['deletion']['wouldProcessCount']);
        assert_false(array_key_exists('wouldProcess', $answer['jobs']['deletion']), 'No list of request numbers');
    }
    finally
    {
        g2mlTimedJobsTest_mark('');
        g2mlTimedJobsTest_restoreSettings($db, $saved);
        $db->query("DELETE FROM `tblDataDeletionRequests` WHERE `requestUID` = " . $requestUID);
        $db->query("DELETE FROM `tblActivityLog` WHERE `userUID` = " . $userUID);
        $db->query("DELETE FROM `tblScheduledJobRuns`");
    }
});

// The screen's changes must be saved and always written to the activity log.
test('timed jobs (#178): the screen\'s changes are saved and always written to the activity log', function () use ($db): void
{
    $saved     = g2mlTimedJobsTest_saveSettings($db, G2ML_TIMED_JOBS_TEST_SETTINGS);
    $sessionID = g2mlDebugTest_signIn($db, 'GlobalAdmin', 'GlobalAdmin');
    $staffRow  = $db->query("SELECT `userUID`, `email` FROM `tblUsers` WHERE `username` = '" . $db->real_escape_string($sessionID) . "'")->fetch_assoc();
    $staffUID  = (int) $staffRow['userUID'];

    try
    {
        // Start from the shipped state, whatever earlier tests left behind.
        foreach (['cron.enabled' => '0', 'gdpr.deletion_job_enabled' => '0', 'gdpr.deletion_job_dry_run' => '1', 'retention.enforcement_enabled' => '0', 'gdpr.deletion_job_actor_uid' => null, 'cron.trigger_method' => null, 'cron.dispatch_token' => null, 'cron.dispatch_token_hash' => null, 'cron.dispatch_token_created_at' => null, 'cron.stale_warning_hours' => '3'] as $settingID => $value)
        {
            g2mlTimedJobsTest_store($db, $settingID, $value);
            unset($GLOBALS['_g2ml_settings_cache']['System'][$settingID]);
        }

        // Reload the settings and switch activity logging off.
        loadSettingsCache();
        setSetting('analytics.log_activity', false, 'System');

        // Creating a token must succeed and be logged.
        $made = g2ml_timedJobsApplyChange('token_create', $staffUID);
        assert_true($made['success'], $made['errorCode']);
        assert_true($made['logged'], 'The token record must be logged');
        assert_same(64, strlen((string) $made['token']));

        // Only the hash of the token is stored.
        $row = $db->query("SELECT `settingValue`, `isSensitive` FROM `tblSettings` WHERE `settingID` = 'cron.dispatch_token_hash' AND `settingScope` = 'System'")->fetch_assoc();
        assert_same(g2ml_timedJobsHashToken((string) $made['token']), $row['settingValue'], 'Only the hash is stored');

        // The token record is kept even with logging off, and never holds the token.
        $log = $db->query("SELECT `logData` FROM `tblActivityLog` WHERE `logAction` = 'timed_jobs_token_created' AND `userUID` = " . $staffUID)->fetch_assoc();
        assert_true(is_array($log), 'Kept even with activity logging off');
        assert_false(str_contains((string) $log['logData'], (string) $made['token']), 'The token is never logged');

        // Switching the jobs off first says there is no change, and switching them on works.
        assert_same('no_change', g2ml_timedJobsApplyChange('jobs_off', $staffUID)['errorCode']);
        assert_same('', g2ml_timedJobsApplyChange('jobs_on', $staffUID)['errorCode']);
        assert_same(true, getSetting('cron.enabled', false));

        // An unknown account cannot be the actor, but the staff account can.
        assert_same('not_found', g2ml_timedJobsSetActor('nobody-178@example.invalid', $staffUID)['errorCode']);
        assert_same('', g2ml_timedJobsSetActor((string) $staffRow['email'], $staffUID)['errorCode']);

        // Erasure switches: live needs confirming, and then reads as live.
        assert_same('', g2ml_timedJobsApplyChange('deletion_on', $staffUID)['errorCode']);
        assert_same('not_confirmed', g2ml_timedJobsApplyChange('deletion_live', $staffUID, false)['errorCode']);
        assert_same('', g2ml_timedJobsApplyChange('deletion_live', $staffUID, true)['errorCode']);
        assert_same('live', g2ml_cronDeletionMode(getSetting('gdpr.deletion_job_enabled', false), getSetting('gdpr.deletion_job_dry_run', true)));
        assert_same('', g2ml_timedJobsApplyChange('deletion_dry_run', $staffUID)['errorCode']);

        // Setting the method works once, and the same method again says no change.
        assert_same('', g2ml_timedJobsSetMethod('github', $staffUID)['errorCode']);
        assert_same('no_change', g2ml_timedJobsSetMethod('github', $staffUID)['errorCode']);

        $posted = []; // The page sends every period it shows, so this does too.

        foreach (g2ml_timedJobsAvailablePeriods() as $periodID => $period)
        {
            $posted[$periodID] = (string) $period['value']; // Unchanged.
        }

        $posted['cron.stale_warning_hours'] = '0'; // Below the lowest allowed.
        assert_same('invalid', g2ml_timedJobsSetPeriods($posted, $staffUID)['errorCode']);
        $posted['cron.stale_warning_hours'] = '12'; // An allowed value.
        assert_same('', g2ml_timedJobsSetPeriods($posted, $staffUID)['errorCode']);
        assert_same(12, g2ml_timedJobsWarningHours());

        // Removing the token works once, and then says there is no change.
        assert_same('', g2ml_timedJobsApplyChange('token_remove', $staffUID)['errorCode']);
        assert_same('no_change', g2ml_timedJobsApplyChange('token_remove', $staffUID)['errorCode']);

        // Each kind of change must have been written to the activity log the expected number of times.
        $actions = $db->query("SELECT `logAction`, COUNT(*) AS `n` FROM `tblActivityLog` WHERE `userUID` = " . $staffUID . " AND `logAction` LIKE 'timed\\_jobs\\_%' GROUP BY `logAction` ORDER BY `logAction`")->fetch_all(MYSQLI_ASSOC);
        assert_same(
            [
                ['logAction' => 'timed_jobs_actor_changed', 'n' => 1],
                ['logAction' => 'timed_jobs_method_changed', 'n' => 1],
                ['logAction' => 'timed_jobs_periods_changed', 'n' => 1],
                ['logAction' => 'timed_jobs_switch_changed', 'n' => 4],
                ['logAction' => 'timed_jobs_token_created', 'n' => 1],
                ['logAction' => 'timed_jobs_token_removed', 'n' => 1],
            ],
            array_map(static function (array $row): array
            {
                return ['logAction' => $row['logAction'], 'n' => (int) $row['n']];
            }, $actions)
        );
    }
    finally
    {
        g2mlTimedJobsTest_restoreSettings($db, $saved);
        $db->query("DELETE FROM `tblActivityLog` WHERE `userUID` = " . $staffUID);
    }
});

test('timed jobs (#178): an account that is not active cannot carry out erasures', function () use ($db): void
{
    $saved    = g2mlTimedJobsTest_saveSettings($db, G2ML_TIMED_JOBS_TEST_SETTINGS); // To put back.
    $marker   = g2mlDebugTest_signIn($db, 'User', 'User', 0); // A switched-off account.
    $row      = $db->query("SELECT `userUID`, `email` FROM `tblUsers` WHERE `username` = '" . $db->real_escape_string($marker) . "'")->fetch_assoc(); // Its number.
    $actorUID = (int) $row['userUID']; // As a number.

    try
    {
        setSetting('gdpr.deletion_job_actor_uid', $actorUID, 'System'); // Recorded anyway.
        setSetting('gdpr.deletion_job_enabled', true, 'System'); // Erasure on.
        setSetting('gdpr.deletion_job_dry_run', true, 'System'); // Report-only, so far.

        assert_same('not_found', g2ml_timedJobsSetActor((string) $row['email'], $actorUID)['errorCode']); // Cannot be chosen.
        assert_same('actor_missing', g2ml_timedJobsApplyChange('deletion_live', $actorUID, true)['errorCode']); // Screen gate.

        setSetting('gdpr.deletion_job_dry_run', false, 'System'); // Switched by another road.

        $report = g2ml_cronRunDeletionJob(5); // The run itself.
        assert_same('actor_not_configured', $report['error'], 'A real run refuses an inactive account'); // Run gate.
    }
    finally
    {
        g2mlTimedJobsTest_restoreSettings($db, $saved); // Put the switches back.
        $db->query("DELETE FROM `tblActivityLog` WHERE `userUID` = " . $actorUID . " OR (`logAction` = 'cron_deletion_job_run' AND `logData` LIKE '%actor\\_not\\_configured%')"); // Tidy.
    }
});

// The staff page must answer a GlobalAdmin with the runs, and refuse anyone else.
test('timed jobs (#178): the staff page answers a GlobalAdmin with the runs, and refuses anyone else', function () use ($db): void
{
    $db->query("DELETE FROM `tblScheduledJobRuns`");
    g2ml_timedJobsRecordRun(gmdate('Y-m-d H:i:s'), 'all', 'github', 'partial', ['retention' => ['partial' => true]], 50000);

    // Check the live copy and a test copy, then other roles, always removing the mark afterwards.
    try
    {
        g2mlTimedJobsTest_mark('live');

        // Sign in as a GlobalAdmin and open the page.
        $admin    = g2mlDebugTest_signIn($db, 'GlobalAdmin', 'GlobalAdmin');
        $response = g2mlDebugTest_get('admin', 'admin.go2my.link', '/index.php?route=staff/timed-jobs', $admin);

        // The page must show the runs, must not be cached, and must show nothing of test copies.
        assert_contains('200', $response['status']);
        assert_contains('Timed Jobs', $response['body']);
        assert_contains('GitHub scheduled task</td>', $response['body']);
        assert_contains('Stopped early', $response['body']);
        assert_contains('Cache-Control: no-store', $response['headers']);
        assert_false(str_contains($response['body'], 'This is not the live copy'), 'The live copy says nothing about test copies');
        g2mlDebugTest_assertNothingLeaked($response, 'timed jobs page', false);

        $response = g2mlDebugTest_get('admin', 'admin.alpha.go2my.link', '/index.php?route=staff/timed-jobs', $admin);
        assert_contains('This is not the live copy', $response['body'], 'A test copy says it can only be looked at');
        assert_false(str_contains($response['body'], '?confirm='), 'A test copy offers no change (D-058)'); // No buttons.

        $before  = g2mlTimedJobsTest_saveSettings($db, G2ML_TIMED_JOBS_TEST_SETTINGS); // As stored now.
        $cookie  = g2ml_sessionCookieName(g2ml_environmentForHost('admin.alpha.go2my.link')) . '=' . $admin; // The sign-in.
        $refused = g2mlTimedJobsTest_call('admin.alpha.go2my.link', '/index.php?route=staff/timed-jobs', ['Cookie' => $cookie], ['action' => 'change', 'change' => 'token_create']); // Try a change.
        assert_contains('403', $refused['status'], 'A test copy refuses a change (D-058)'); // Refused.
        assert_contains('Nothing changed. This is not the live copy', $refused['body']); // Plain message.
        assert_same($before, g2mlTimedJobsTest_saveSettings($db, G2ML_TIMED_JOBS_TEST_SETTINGS), 'Nothing was written'); // Unchanged.

        // A User and an Admin must both be refused.
        foreach (['User', 'Admin'] as $role)
        {
            $other    = g2mlDebugTest_signIn($db, $role, $role);
            $response = g2mlDebugTest_get('admin', 'admin.go2my.link', '/index.php?route=staff/timed-jobs', $other);

            // They get 403 and see none of the runs.
            assert_contains('403', $response['status'], $role);
            assert_false(str_contains($response['body'], 'GitHub scheduled task'), $role . ' must see nothing of it');
        }
    }
    finally
    {
        g2mlTimedJobsTest_mark('');
        $db->query("DELETE FROM `tblScheduledJobRuns`");
    }
});

test('timed jobs (#342): a run with a problem answers 409, names the job only, and still runs the clean-up', function () use ($db): void
{
    $saved = g2mlTimedJobsTest_saveSettings($db, G2ML_TIMED_JOBS_TEST_SETTINGS); // To put back.
    $token = bin2hex(random_bytes(32)); // This test's token.

    $db->query("DELETE FROM `tblScheduledJobRuns`"); // A clean record.

    try
    {
        g2mlTimedJobsTest_mark('live'); // The live copy.
        g2mlTimedJobsTest_store($db, 'cron.enabled', '1'); // Jobs on.
        g2mlTimedJobsTest_store($db, 'cron.dispatch_token_hash', g2ml_timedJobsHashToken($token)); // Its token.
        g2mlTimedJobsTest_store($db, 'gdpr.deletion_job_enabled', '1'); // Erasure on.
        g2mlTimedJobsTest_store($db, 'gdpr.deletion_job_dry_run', '0'); // Really erasing.
        g2mlTimedJobsTest_store($db, 'gdpr.deletion_job_actor_uid', null); // No account.

        $response = g2mlTimedJobsTest_call('admin.go2my.link', '/cron.php?job=all&via=github', ['X-G2ML-Cron-Token' => $token]); // As GitHub calls.
        assert_contains('409', $response['status'], $response['body']); // A failure.
        $answer = json_decode($response['body'], true); // The answer.
        assert_same('error', $answer['status']); // Says so.
        assert_same(['deletion'], $answer['problemJobs']); // Only erasure.
        assert_true(isset($answer['jobs']['retention']['forms']), 'The clean-up still ran');
        assert_false(str_contains($response['body'], 'requestUID'), 'No request numbers');
        assert_same(1, g2mlTimedJobsTest_countRuns($db, 'github', 'error')); // Recorded.

        $response = g2mlTimedJobsTest_call('admin.go2my.link', '/cron.php?job=retention&via=webcron', ['X-G2ML-Cron-Token' => $token]); // The other job alone.
        assert_contains('200', $response['status'], 'A job with no problem is not reported as failed');
    }
    finally
    {
        g2mlTimedJobsTest_mark(''); // Unmark.
        g2mlTimedJobsTest_restoreSettings($db, $saved); // Put back.
        $db->query("DELETE FROM `tblScheduledJobRuns`"); // Tidy.
        $db->query("DELETE FROM `tblActivityLog` WHERE `logAction` = 'cron_deletion_job_run'"); // Tidy.
        $db->query("UPDATE `tblSettings` SET `settingValue` = NULL WHERE `settingID` = 'cron.problem_email_sent_at'"); // Tidy.
    }
});

test('timed jobs (#342): a delete that fails in the clean-up is reported', function () use ($db): void
{
    $db->query('RENAME TABLE `tblFormAttempts` TO `tblFormAttempts_g2ml342`'); // Make the delete fail.

    try
    {
        $report = g2ml_cronRunRetentionJob(5, 100, false); // The job itself.
        assert_same('delete_failed', $report['forms']['error']); // Said by the sweep.
        assert_true($report['failed'] >= 1); // And counted.
    }
    finally
    {
        $db->query('RENAME TABLE `tblFormAttempts_g2ml342` TO `tblFormAttempts`'); // Put it back.
    }
});

test('timed jobs (#342): global administrators are e-mailed about a problem at most once a day', function () use ($db): void
{
    require_once dirname(__DIR__, 2) . '/web/_functions/environment.php'; // Addresses.
    require_once dirname(__DIR__, 2) . '/web/_functions/email.php'; // The e-mail code.

    $marker = g2mlDebugTest_signIn($db, 'GlobalAdmin', 'GlobalAdmin'); // At least one administrator.
    $sentTo = []; // What would have been sent.
    $works  = true; // Whether the stand-in mail system accepts.
    $GLOBALS['g2ml_email_send_override'] = function (string $to, string $subject, string $body, string $headers) use (&$sentTo, &$works): bool
    {
        $sentTo[] = ['to' => $to, 'body' => $body]; // Keep it.
        return $works; // Accept or refuse.
    };

    try
    {
        $db->query("UPDATE `tblSettings` SET `settingValue` = NULL WHERE `settingID` = 'cron.problem_email_sent_at'"); // None sent yet.

        $works = false; // The mail system refuses.
        assert_same('send_failed', g2ml_timedJobsEmailProblem(['deletion'], true)); // Nothing went.
        $works = true; // It works again.
        $sentTo = []; // Start counting.
        assert_same('sent', g2ml_timedJobsEmailProblem(['deletion'], true), 'A failed attempt does not use up the day');
        $count = count($sentTo); // How many administrators.
        assert_true($count >= 1);
        assert_contains('staff/timed-jobs', $sentTo[0]['body']); // The page.
        assert_contains('account erasure', $sentTo[0]['body']); // The job.

        assert_same('already_sent', g2ml_timedJobsEmailProblem(['deletion'], true)); // Not again today.
        assert_same($count, count($sentTo));

        $db->query("UPDATE `tblSettings` SET `settingValue` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 25 HOUR) WHERE `settingID` = 'cron.problem_email_sent_at'"); // A day later.
        assert_same('sent', g2ml_timedJobsEmailProblem(['retention'], false)); // Again.
    }
    finally
    {
        unset($GLOBALS['g2ml_email_send_override']); // Real mail again.
        $db->query("UPDATE `tblSettings` SET `settingValue` = NULL WHERE `settingID` = 'cron.problem_email_sent_at'"); // Tidy.
    }
});
