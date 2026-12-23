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
 * 🧪 Integration tests — #167 retention sweeps (web/_functions/cron.php)
 * ============================================================================
 *
 * Drives the REAL g2ml_cronRunRetentionJob() and its sub-sweeps against a
 * freshly imported test database:
 *
 *   - the master gate (retention.enforcement_enabled), when off, leaves the
 *     activity log untouched (form attempt records are still cleared, #212);
 *   - the activity-log ANONYMISE sweep sets ipAddress/requestUserAgent on rows
 *     past the age threshold, leaves recent rows untouched, and converges to
 *     zero on a re-run (idempotent);
 *   - the anonymise sweep loops correctly across multiple small batches;
 *   - the activity-log PURGE sweep stays off by default and, when enabled with
 *     a window narrower than the anonymise window, skips itself with a
 *     logged warning rather than destroying not-yet-anonymised rows;
 *   - the expired-export sweep unlinks an expired, PATH-CONFINED file and
 *     NULLs its DB path, leaves an unexpired row+file alone, and — for a
 *     tampered/escaping path — NEVER unlinks the file but still NULLs the
 *     path;
 *   - the session sweep removes an expired session row;
 *   - the advisory lock genuinely blocks a concurrent acquire from a SECOND
 *     connection, and releases cleanly afterwards.
 *
 * Registration model mirrors cron_deletion_job_test.php / settings_scope_
 * dedupe_test.php: cases register at INCLUDE time using the $db handle from
 * run_integration.php's script scope. Helper names are prefixed
 * g2ml_cronret_test_* to stay unique alongside sibling integration files
 * (including cron_deletion_job_test.php's own g2ml_cronjob_test_* helpers).
 * With no reachable test DB the runner skips before this file is ever
 * included.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.7.0 — GDPR Scheduled Jobs (#163, #167)
 * ============================================================================
 */

declare(strict_types=1);

// ----------------------------------------------------------------------------
// $db is provided by run_integration.php's script scope (a connected mysqli).
// If it is somehow unavailable, register nothing rather than fataling.
// ----------------------------------------------------------------------------
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

// ----------------------------------------------------------------------------
// Point the application DB layer (getDB) at the same throwaway server. Each
// constant is guarded individually so this file composes with any sibling
// integration file that already defined them.
// ----------------------------------------------------------------------------
if (!defined('DB_HOST'))
{
    $g2mlCronRetTestHost = getenv('G2ML_TEST_DB_HOST');

    // Use the address from the test settings when one is given, and the local machine when it is not.
    if ($g2mlCronRetTestHost === false || $g2mlCronRetTestHost === '')
    {
        $g2mlCronRetTestHost = '127.0.0.1';
    }

    // Tell the application's database layer the host to use.
    define('DB_HOST', $g2mlCronRetTestHost);
}

// Do the same for the database port.
if (!defined('DB_PORT'))
{
    $g2mlCronRetTestPortRaw = getenv('G2ML_TEST_DB_PORT');

    // Use port 3306 when the test settings give none.
    if ($g2mlCronRetTestPortRaw === false || $g2mlCronRetTestPortRaw === '')
    {
        $g2mlCronRetTestPortRaw = '3306';
    }

    // Tell the application's database layer the port, as a number.
    define('DB_PORT', (int) $g2mlCronRetTestPortRaw);
}

// Do the same for the database user.
if (!defined('DB_USER'))
{
    $g2mlCronRetTestUser = getenv('G2ML_TEST_DB_USER');

    // Use the root user when the test settings give none.
    if ($g2mlCronRetTestUser === false || $g2mlCronRetTestUser === '')
    {
        $g2mlCronRetTestUser = 'root';
    }

    // Tell the application's database layer the user.
    define('DB_USER', $g2mlCronRetTestUser);
}

// Do the same for the database password.
if (!defined('DB_PASS'))
{
    $g2mlCronRetTestPass = getenv('G2ML_TEST_DB_PASS');

    // Use an empty password when the test settings give none.
    if ($g2mlCronRetTestPass === false)
    {
        $g2mlCronRetTestPass = '';
    }

    // Tell the application's database layer the password.
    define('DB_PASS', $g2mlCronRetTestPass);
}

// Do the same for the database name.
if (!defined('DB_NAME'))
{
    $g2mlCronRetTestName = getenv('G2ML_TEST_DB_NAME');

    // Use the standard test database name when the test settings give none.
    if ($g2mlCronRetTestName === false || $g2mlCronRetTestName === '')
    {
        $g2mlCronRetTestName = 'mwtools_Go2MyLink';
    }

    // Tell the application's database layer the name.
    define('DB_NAME', $g2mlCronRetTestName);
}

// Set the character set, unless another test file already did.
if (!defined('DB_CHARSET'))
{
    define('DB_CHARSET', 'utf8mb4');
}

// ----------------------------------------------------------------------------
// g2ml_retentionPurgeExpiredExports() writes/reads under
// G2ML_UPLOADS . '/exports/'. Point it at a throwaway directory under the
// system temp path, guarded so this composes with any sibling integration
// file (e.g. data_export_test.php) that defines it first.
// ----------------------------------------------------------------------------
if (!defined('G2ML_UPLOADS'))
{
    $g2mlCronRetUploadsDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml_it_uploads';

    // Make the folder if it is not there yet.
    if (!is_dir($g2mlCronRetUploadsDir))
    {
        mkdir($g2mlCronRetUploadsDir, 0750, true);
    }

    // Tell the application where uploads go.
    define('G2ML_UPLOADS', $g2mlCronRetUploadsDir);
}

// The folder inside it for data exports.
$g2mlCronRetExportsDir = G2ML_UPLOADS . DIRECTORY_SEPARATOR . 'exports';

// Make the exports folder if it is not there yet.
if (!is_dir($g2mlCronRetExportsDir))
{
    mkdir($g2mlCronRetExportsDir, 0750, true);
}

// ----------------------------------------------------------------------------
// Load the real application function files the code under test depends on.
// ----------------------------------------------------------------------------
$g2mlCronRetFunctionsDir = dirname(__DIR__, 2) . '/web/_functions';

require_once $g2mlCronRetFunctionsDir . '/db_connect.php';
require_once $g2mlCronRetFunctionsDir . '/db_query.php';
require_once $g2mlCronRetFunctionsDir . '/security.php';
require_once $g2mlCronRetFunctionsDir . '/settings.php';
require_once $g2mlCronRetFunctionsDir . '/activity_logger.php';
require_once $g2mlCronRetFunctionsDir . '/data_rights.php';
require_once $g2mlCronRetFunctionsDir . '/session.php';
require_once $g2mlCronRetFunctionsDir . '/cron.php';

// ----------------------------------------------------------------------------
// Small DB helpers (prepared statements throughout).
// ----------------------------------------------------------------------------

/**
 * Insert a throwaway, active user in the [default] org and return its userUID.
 * (The retention sweeps under test do not read tblUsers, but tblUserSessions
 * carries a NOT NULL FK to it.)
 *
 * @param  mysqli $db
 * @param  string $marker
 * @return int
 */
function g2ml_cronret_test_insert_user(mysqli $db, string $marker): int
{
    $statement = mysqli_prepare(
        $db,
        'INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `firstName`, `lastName`, `isActive`) '
        . 'VALUES (\'[default]\', ?, ?, ?, ?, ?, 1)'
    );

    // The values for the new user row: the marker as name, a made-up e-mail address, a dummy password hash and a first and last name.
    $username     = $marker;
    $email        = $marker . '@cronret167.test';
    $passwordHash = 'x';
    $firstName    = 'Cron';
    $lastName     = 'Retention';

    // Bind the values and run the insert.
    mysqli_stmt_bind_param($statement, 'sssss', $username, $email, $passwordHash, $firstName, $lastName);
    $ok = mysqli_stmt_execute($statement);

    // Stop the run if the insert failed, after closing the statement.
    if ($ok === false)
    {
        $error = mysqli_stmt_error($statement);
        mysqli_stmt_close($statement);
        throw new RuntimeException('Insert (user) failed: ' . $error);
    }

    // Read the new user's number and close the statement.
    $userUID = (int) mysqli_stmt_insert_id($statement);
    mysqli_stmt_close($statement);

    return $userUID;
}

/**
 * Insert a tblActivityLog row with an explicit createdAt (days ago), ipAddress,
 * and requestUserAgent, for a given userUID. Returns the logUID.
 *
 * @param  mysqli $db
 * @param  int    $userUID
 * @param  int    $daysAgo
 * @param  string $ipAddress
 * @param  string $userAgent
 * @return int
 */
function g2ml_cronret_test_insert_activity(mysqli $db, int $userUID, int $daysAgo, string $ipAddress, string $userAgent): int
{
    $createdAt = gmdate('Y-m-d H:i:s', time() - ($daysAgo * 86400));
    $logAction = 'cronret167_test_hit';

    // Prepare the insert of one activity log row.
    $statement = mysqli_prepare(
        $db,
        'INSERT INTO `tblActivityLog` (`logAction`, `userUID`, `ipAddress`, `requestUserAgent`, `createdAt`) '
        . 'VALUES (?, ?, ?, ?, ?)'
    );

    // Bind the values and run the insert.
    mysqli_stmt_bind_param($statement, 'sisss', $logAction, $userUID, $ipAddress, $userAgent, $createdAt);
    $ok = mysqli_stmt_execute($statement);

    // Stop the run if the insert failed, after closing the statement.
    if ($ok === false)
    {
        $error = mysqli_stmt_error($statement);
        mysqli_stmt_close($statement);
        throw new RuntimeException('Insert (activity log) failed: ' . $error);
    }

    // Read the new row's number and close the statement.
    $logUID = (int) mysqli_stmt_insert_id($statement);
    mysqli_stmt_close($statement);

    return $logUID;
}

/**
 * Read back a tblActivityLog row's ipAddress/requestUserAgent by logUID.
 *
 * @param  mysqli $db
 * @param  int    $logUID
 * @return array<string, mixed>|null
 */
function g2ml_cronret_test_fetch_activity(mysqli $db, int $logUID): ?array
{
    $statement = mysqli_prepare(
        $db,
        'SELECT `ipAddress`, `requestUserAgent` FROM `tblActivityLog` WHERE `logUID` = ? LIMIT 1'
    );
    mysqli_stmt_bind_param($statement, 'i', $logUID);
    mysqli_stmt_execute($statement);
    $result = mysqli_stmt_get_result($statement);
    $row    = mysqli_fetch_assoc($result);
    mysqli_free_result($result);
    mysqli_stmt_close($statement);

    // Return nothing when there is no such row.
    if ($row === null)
    {
        return null;
    }

    return $row;
}

/**
 * Delete every tblActivityLog row for a userUID. Idempotent.
 *
 * @param  mysqli $db
 * @param  int    $userUID
 * @return void
 */
function g2ml_cronret_test_cleanup_activity(mysqli $db, int $userUID): void
{
    $statement = mysqli_prepare($db, 'DELETE FROM `tblActivityLog` WHERE `userUID` = ?');
    mysqli_stmt_bind_param($statement, 'i', $userUID);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);
}

/**
 * Delete a user (and, via FK cascade, its sessions/consent rows). Idempotent.
 *
 * @param  mysqli $db
 * @param  int    $userUID
 * @return void
 */
function g2ml_cronret_test_cleanup_user(mysqli $db, int $userUID): void
{
    $statement = mysqli_prepare($db, 'DELETE FROM `tblUsers` WHERE `userUID` = ?');
    mysqli_stmt_bind_param($statement, 'i', $userUID);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);
}

/**
 * Insert a tblDataDeletionRequests export-type row with a caller-controlled
 * exportFilePath and exportExpiresAt (expressed as "hours from now", negative
 * for already-expired). Returns the requestUID.
 *
 * @param  mysqli $db
 * @param  int    $userUID
 * @param  string $exportFilePath
 * @param  int    $expiresInHours
 * @return int
 */
function g2ml_cronret_test_insert_export_request(mysqli $db, int $userUID, string $exportFilePath, int $expiresInHours): int
{
    $exportExpiresAt = gmdate('Y-m-d H:i:s', time() + ($expiresInHours * 3600));

    // Prepare the insert of one finished export request.
    $statement = mysqli_prepare(
        $db,
        'INSERT INTO `tblDataDeletionRequests` (`userUID`, `requestType`, `status`, `exportFilePath`, `exportExpiresAt`) '
        . 'VALUES (?, \'export\', \'completed\', ?, ?)'
    );

    // Bind the values and run the insert.
    mysqli_stmt_bind_param($statement, 'iss', $userUID, $exportFilePath, $exportExpiresAt);
    $ok = mysqli_stmt_execute($statement);

    // Stop the run if the insert failed, after closing the statement.
    if ($ok === false)
    {
        $error = mysqli_stmt_error($statement);
        mysqli_stmt_close($statement);
        throw new RuntimeException('Insert (export request) failed: ' . $error);
    }

    // Read the new request's number and close the statement.
    $requestUID = (int) mysqli_stmt_insert_id($statement);
    mysqli_stmt_close($statement);

    return $requestUID;
}

/**
 * Read back a tblDataDeletionRequests row's exportFilePath by requestUID.
 *
 * @param  mysqli $db
 * @param  int    $requestUID
 * @return array<string, mixed>|null
 */
function g2ml_cronret_test_fetch_export_request(mysqli $db, int $requestUID): ?array
{
    $statement = mysqli_prepare(
        $db,
        'SELECT `exportFilePath` FROM `tblDataDeletionRequests` WHERE `requestUID` = ? LIMIT 1'
    );
    mysqli_stmt_bind_param($statement, 'i', $requestUID);
    mysqli_stmt_execute($statement);
    $result = mysqli_stmt_get_result($statement);
    $row    = mysqli_fetch_assoc($result);
    mysqli_free_result($result);
    mysqli_stmt_close($statement);

    // Return nothing when there is no such row.
    if ($row === null)
    {
        return null;
    }

    return $row;
}

/**
 * Insert an expired (or active) tblUserSessions row for a userUID.
 *
 * @param  mysqli $db
 * @param  int    $userUID
 * @param  string $marker
 * @param  int    $expiresInPastSeconds  Positive = already expired.
 * @return int
 */
function g2ml_cronret_test_insert_session(mysqli $db, int $userUID, string $marker, int $expiresInPastSeconds): int
{
    $sessionToken = hash('sha256', $marker);
    $ipAddress    = '203.0.113.167';
    $expiresAt    = gmdate('Y-m-d H:i:s', time() - $expiresInPastSeconds);

    // Prepare the insert of one active session row.
    $statement = mysqli_prepare(
        $db,
        'INSERT INTO `tblUserSessions` (`userUID`, `sessionToken`, `ipAddress`, `expiresAt`, `isActive`) '
        . 'VALUES (?, ?, ?, ?, 1)'
    );

    // Bind the values and run the insert.
    mysqli_stmt_bind_param($statement, 'isss', $userUID, $sessionToken, $ipAddress, $expiresAt);
    $ok = mysqli_stmt_execute($statement);

    // Stop the run if the insert failed, after closing the statement.
    if ($ok === false)
    {
        $error = mysqli_stmt_error($statement);
        mysqli_stmt_close($statement);
        throw new RuntimeException('Insert (session) failed: ' . $error);
    }

    // Read the new session's number and close the statement.
    $sessionUID = (int) mysqli_stmt_insert_id($statement);
    mysqli_stmt_close($statement);

    return $sessionUID;
}

/**
 * Count tblUserSessions rows for a given sessionUID.
 *
 * @param  mysqli $db
 * @param  int    $sessionUID
 * @return int
 */
function g2ml_cronret_test_count_session(mysqli $db, int $sessionUID): int
{
    $statement = mysqli_prepare($db, 'SELECT COUNT(*) AS cnt FROM `tblUserSessions` WHERE `sessionUID` = ?');
    mysqli_stmt_bind_param($statement, 'i', $sessionUID);
    mysqli_stmt_execute($statement);
    $result = mysqli_stmt_get_result($statement);
    $row    = mysqli_fetch_assoc($result);
    mysqli_free_result($result);
    mysqli_stmt_close($statement);

    return (int) $row['cnt'];
}

// ----------------------------------------------------------------------------
// Ensure the [default] org + free tier exist (FK targets for tblUsers).
// ----------------------------------------------------------------------------
$g2mlCronRetSetupResult = mysqli_query(
    $db,
    "INSERT INTO `tblSubscriptionTiers` (`tierID`, `tierName`) "
    . "VALUES ('free', 'Free') "
    . "ON DUPLICATE KEY UPDATE `tierName` = VALUES(`tierName`)"
);

// Stop the whole test run if the plan could not be set up.
if ($g2mlCronRetSetupResult === false)
{
    throw new RuntimeException('Setup query failed (tblSubscriptionTiers): ' . mysqli_error($db));
}

// Make sure the default organisation exists.
$g2mlCronRetSetupResult = mysqli_query(
    $db,
    "INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `orgFallbackURL`, `tierID`, `isActive`) "
    . "VALUES ('[default]', 'Default Test Org', 'https://go2my.link/fallback', 'free', 1) "
    . "ON DUPLICATE KEY UPDATE `orgFallbackURL` = VALUES(`orgFallbackURL`)"
);

// Stop the whole test run if the organisation could not be set up.
if ($g2mlCronRetSetupResult === false)
{
    throw new RuntimeException('Setup query failed (tblOrganisations): ' . mysqli_error($db));
}

// ============================================================================
// (1) Master gate — when off, the activity log is left alone.
// ============================================================================
test('cron retention (#167): master gate off — report {enabled:false}, rows untouched', function () use ($db): void
{
    $marker  = 'cronret167_gate_' . substr(hash('sha256', (string) microtime(true)), 0, 12);
    $userUID = g2ml_cronret_test_insert_user($db, $marker);
    $logUID  = g2ml_cronret_test_insert_activity($db, $userUID, 200, '198.51.100.10', 'TestAgent/1.0');

    // Turn the master switch of the retention job off.
    setSetting('retention.enforcement_enabled', false, 'System');

    // Run the retention job.
    $report = g2ml_cronRunRetentionJob(30, 500);

    // The report must say the job was disabled.
    assert_same(false, $report['enabled'], 'A disabled retention job reports enabled:false');

    // The old row must be untouched.
    $row = g2ml_cronret_test_fetch_activity($db, $logUID);
    assert_same('198.51.100.10', $row['ipAddress'], 'ipAddress untouched while the master gate is off');

    // Remove the test rows and the test user.
    g2ml_cronret_test_cleanup_activity($db, $userUID);
    g2ml_cronret_test_cleanup_user($db, $userUID);
});

// ============================================================================
// (2) Anonymise sweep — old row anonymised, recent row untouched, idempotent.
// ============================================================================
test('cron retention (#167): anonymise sweep treats old rows, leaves recent rows alone, and converges on re-run', function () use ($db): void
{
    $marker    = 'cronret167_anon_' . substr(hash('sha256', (string) microtime(true)), 0, 12);
    $userUID   = g2ml_cronret_test_insert_user($db, $marker);
    $oldLogUID = g2ml_cronret_test_insert_activity($db, $userUID, 91, '198.51.100.20', 'OldAgent/1.0');
    $newLogUID = g2ml_cronret_test_insert_activity($db, $userUID, 89, '198.51.100.21', 'NewAgent/1.0');

    // Turn the job on, with anonymising after 90 days, no purging and a batch size of 500.
    setSetting('retention.enforcement_enabled', true, 'System');
    setSetting('retention.activity_log_anonymise_days', 90, 'System');
    setSetting('retention.activity_log_purge_days', 0, 'System');
    setSetting('retention.batch_size', 500, 'System');

    // Run the retention job for the first time.
    $firstReport = g2ml_cronRunRetentionJob(30, 500);

    // At least the old row must have been swept.
    assert_true($firstReport['anonymise']['swept'] >= 1, 'At least the one old row was swept');

    // The row of 91 days must be anonymised: no address and no user agent.
    $oldRow = g2ml_cronret_test_fetch_activity($db, $oldLogUID);
    assert_same('0.0.0.0', $oldRow['ipAddress'], 'The 91-day-old row is anonymised');
    assert_same(null, $oldRow['requestUserAgent'], 'The 91-day-old row loses its user agent');

    // The row of 89 days must be left completely alone.
    $newRow = g2ml_cronret_test_fetch_activity($db, $newLogUID);
    assert_same('198.51.100.21', $newRow['ipAddress'], 'The 89-day-old row is left completely alone');
    assert_same('NewAgent/1.0', $newRow['requestUserAgent'], 'The 89-day-old row keeps its user agent');

    // Run the job again, which must sweep nothing more.
    $secondReport = g2ml_cronRunRetentionJob(30, 500);
    assert_same(0, $secondReport['anonymise']['swept'], 'A re-run sweeps nothing further — idempotent');

    // Remove the test rows and the test user.
    g2ml_cronret_test_cleanup_activity($db, $userUID);
    g2ml_cronret_test_cleanup_user($db, $userUID);
});

// ============================================================================
// (3) Batching — a small batch size loops across multiple chunks and
//     terminates having swept every eligible row.
// ============================================================================
test('cron retention (#167): the anonymise sweep loops across small batches and terminates', function () use ($db): void
{
    $marker   = 'cronret167_batch_' . substr(hash('sha256', (string) microtime(true)), 0, 12);
    $userUID  = g2ml_cronret_test_insert_user($db, $marker);
    $logUIDs  = [];

    // Make three old rows, all old enough to be anonymised.
    for ($index = 0; $index < 3; $index++)
    {
        $logUIDs[] = g2ml_cronret_test_insert_activity($db, $userUID, 95, '198.51.100.3' . $index, 'BatchAgent/1.0');
    }

    // Anonymise one row at a time, with thirty seconds allowed.
    $deadline = microtime(true) + 30;
    $report   = g2ml_retentionAnonymiseActivityLog(90, 1, $deadline);

    // All three rows must have been swept in several batches, and the loop must have ended by itself.
    assert_same(3, $report['swept'], 'All three eligible rows were swept across multiple 1-row batches');
    assert_true($report['batches'] >= 3, 'The loop actually iterated multiple times (batch size 1, 3 rows)');
    assert_same(false, $report['partial'], 'The loop terminated on its own, not on the time budget');

    // Every row must have been anonymised.
    foreach ($logUIDs as $logUID)
    {
        $row = g2ml_cronret_test_fetch_activity($db, $logUID);
        assert_same('0.0.0.0', $row['ipAddress'], 'Every row in the batch was anonymised');
    }

    // Remove the test rows and the test user.
    g2ml_cronret_test_cleanup_activity($db, $userUID);
    g2ml_cronret_test_cleanup_user($db, $userUID);
});

// ============================================================================
// (4) Purge default-off — rows remain (anonymised only), never deleted.
// ============================================================================
test('cron retention (#167): the purge sweep stays off by default — rows remain', function () use ($db): void
{
    $marker  = 'cronret167_purgeoff_' . substr(hash('sha256', (string) microtime(true)), 0, 12);
    $userUID = g2ml_cronret_test_insert_user($db, $marker);
    $logUID  = g2ml_cronret_test_insert_activity($db, $userUID, 200, '198.51.100.40', 'PurgeOffAgent/1.0');

    // Turn the job on, with anonymising after 90 days and purging switched off (0).
    setSetting('retention.enforcement_enabled', true, 'System');
    setSetting('retention.activity_log_anonymise_days', 90, 'System');
    setSetting('retention.activity_log_purge_days', 0, 'System');
    setSetting('retention.batch_size', 500, 'System');

    // Run the retention job.
    $report = g2ml_cronRunRetentionJob(30, 500);

    // The purge must report that it was skipped because it is disabled.
    assert_same('disabled', $report['purge']['skipped'], 'The purge sweep reports itself skipped:disabled');

    // The old row must still be there, anonymised and not deleted.
    $row = g2ml_cronret_test_fetch_activity($db, $logUID);
    assert_true($row !== null, 'The 200-day-old row still exists — only anonymised, never purged');
    assert_same('0.0.0.0', $row['ipAddress'], 'The row was anonymised by the (still-active) anonymise sweep');

    // Remove the test rows and the test user.
    g2ml_cronret_test_cleanup_activity($db, $userUID);
    g2ml_cronret_test_cleanup_user($db, $userUID);
});

// ============================================================================
// (5) Purge misconfiguration — a purge window narrower than the anonymise
//     window is refused rather than destroying not-yet-anonymised rows.
// ============================================================================
test('cron retention (#167): a misconfigured purge window (< anonymise window) is skipped', function () use ($db): void
{
    $marker  = 'cronret167_misconfig_' . substr(hash('sha256', (string) microtime(true)), 0, 12);
    $userUID = g2ml_cronret_test_insert_user($db, $marker);
    $logUID  = g2ml_cronret_test_insert_activity($db, $userUID, 200, '198.51.100.50', 'MisconfigAgent/1.0');

    // Turn the job on, with anonymising after 90 days and purging after only 30 days.
    setSetting('retention.enforcement_enabled', true, 'System');
    setSetting('retention.activity_log_anonymise_days', 90, 'System');
    setSetting('retention.activity_log_purge_days', 30, 'System');
    setSetting('retention.batch_size', 500, 'System');

    // Run the retention job.
    $report = g2ml_cronRunRetentionJob(30, 500);

    // The purge must refuse to run, because its window is shorter than the anonymise window.
    assert_same('misconfigured', $report['purge']['skipped'], 'purge_days (30) < anonymise_days (90) must be refused');

    // The row must not have been deleted.
    $row = g2ml_cronret_test_fetch_activity($db, $logUID);
    assert_true($row !== null, 'The row was not deleted by the refused purge');

    // Remove the test rows and the test user.
    g2ml_cronret_test_cleanup_activity($db, $userUID);
    g2ml_cronret_test_cleanup_user($db, $userUID);

    // Reset to a safe default for any later test in this process.
    setSetting('retention.activity_log_purge_days', 0, 'System');
});

// ============================================================================
// (6) Expired export sweep — confined file unlinked + path NULLed; unexpired
//     row + file left completely alone.
// ============================================================================
test('cron retention (#167): expired export sweep unlinks a confined file and NULLs the path; unexpired pair untouched', function () use ($db): void
{
    $marker  = 'cronret167_export_' . substr(hash('sha256', (string) microtime(true)), 0, 12);
    $userUID = g2ml_cronret_test_insert_user($db, $marker);

    // The exports folder the sweep works in.
    $exportsDir = G2ML_UPLOADS . DIRECTORY_SEPARATOR . 'exports';

    // Make an export file that has expired, with its request row.
    $expiredFilePath = $exportsDir . DIRECTORY_SEPARATOR . 'export_' . $marker . '_expired.json';
    file_put_contents($expiredFilePath, '{"marker":"' . $marker . '"}');
    $expiredRequestUID = g2ml_cronret_test_insert_export_request($db, $userUID, $expiredFilePath, -1);

    // Make an export file that has not expired, with its request row.
    $activeFilePath = $exportsDir . DIRECTORY_SEPARATOR . 'export_' . $marker . '_active.json';
    file_put_contents($activeFilePath, '{"marker":"' . $marker . '"}');
    $activeRequestUID = g2ml_cronret_test_insert_export_request($db, $userUID, $activeFilePath, 48);

    // Run the export sweep, with thirty seconds allowed.
    $deadline = microtime(true) + 30;
    $report   = g2ml_retentionPurgeExpiredExports($deadline);

    // At least the expired export must have been swept.
    assert_true($report['swept'] >= 1, 'At least the one expired export row was swept');

    // The expired file must be deleted and its path emptied, but the request row must stay.
    assert_false(is_file($expiredFilePath), 'The expired, confined file was unlinked');
    $expiredRow = g2ml_cronret_test_fetch_export_request($db, $expiredRequestUID);
    assert_true($expiredRow !== null, 'The expired request ROW itself remains (audit trail)');
    assert_same(null, $expiredRow['exportFilePath'], 'exportFilePath is NULLed on the expired row');

    // The unexpired file and its row must be left completely alone.
    assert_true(is_file($activeFilePath), 'The unexpired file is left completely alone');
    $activeRow = g2ml_cronret_test_fetch_export_request($db, $activeRequestUID);
    assert_same($activeFilePath, $activeRow['exportFilePath'], 'The unexpired row keeps its exportFilePath');

    // Remove the unexpired file.
    if (is_file($activeFilePath))
    {
        unlink($activeFilePath);
    }

    // Remove the test export requests.
    $cleanupStatement = mysqli_prepare($db, 'DELETE FROM `tblDataDeletionRequests` WHERE `userUID` = ?');
    mysqli_stmt_bind_param($cleanupStatement, 'i', $userUID);
    mysqli_stmt_execute($cleanupStatement);
    mysqli_stmt_close($cleanupStatement);

    // Remove the test user.
    g2ml_cronret_test_cleanup_user($db, $userUID);
});

// ============================================================================
// (7) Path confinement — a tampered/escaping exportFilePath is NEVER
//     unlinked, and its stored path is kept until the file is gone (#371).
// ============================================================================
test('cron retention (#167, #371): a path outside the exports directory is never unlinked, keeps its stored path and is reported', function () use ($db): void
{
    $marker  = 'cronret167_escape_' . substr(hash('sha256', (string) microtime(true)), 0, 12);
    $userUID = g2ml_cronret_test_insert_user($db, $marker);

    // Make a file outside the exports folder, as a tampered path would point to.
    $evilFilePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml_it_evil_' . $marker . '.json';
    file_put_contents($evilFilePath, '{"marker":"' . $marker . '"}');

    // Add an expired request row pointing at it.
    $requestUID = g2ml_cronret_test_insert_export_request($db, $userUID, $evilFilePath, -1);

    // Run the export sweep, with thirty seconds allowed.
    $deadline = microtime(true) + 30;
    $report = g2ml_retentionPurgeExpiredExports($deadline);

    // The file outside the exports folder must never be deleted.
    assert_true(is_file($evilFilePath), 'A path outside the exports directory is NEVER unlinked');

    // The stored path must be kept, and the report must count the file and name the failure.
    $row = g2ml_cronret_test_fetch_export_request($db, $requestUID);
    assert_same($evilFilePath, $row['exportFilePath'], 'The DB path is kept, as the only record of the file');
    assert_true(isset($report['notDeleted']) && $report['notDeleted'] >= 1, 'The file left behind is counted');
    assert_true(isset($report['error']), 'A failure is named');
    assert_same('delete_failed', $report['error'], 'And named as a failed delete');

    // Once somebody has removed it, the next run forgets the path.
    unlink($evilFilePath);
    clearstatcache();
    g2ml_retentionPurgeExpiredExports(microtime(true) + 30);

    // The path must now be cleared, because the file is gone.
    $row = g2ml_cronret_test_fetch_export_request($db, $requestUID);
    assert_same(null, $row['exportFilePath'], 'The path is cleared once the file is gone');

    // Remove the test export requests.
    $cleanupStatement = mysqli_prepare($db, 'DELETE FROM `tblDataDeletionRequests` WHERE `userUID` = ?');
    mysqli_stmt_bind_param($cleanupStatement, 'i', $userUID);
    mysqli_stmt_execute($cleanupStatement);
    mysqli_stmt_close($cleanupStatement);

    // Remove the test user.
    g2ml_cronret_test_cleanup_user($db, $userUID);
});

// ============================================================================
// (8) Sessions — an expired session row is removed and counted.
// ============================================================================
test('cron retention (#167): the session sweep removes an expired session', function () use ($db): void
{
    $marker     = 'cronret167_session_' . substr(hash('sha256', (string) microtime(true)), 0, 12);
    $userUID    = g2ml_cronret_test_insert_user($db, $marker);
    $sessionUID = g2ml_cronret_test_insert_session($db, $userUID, $marker, 3600);

    // The expired session row must exist before the sweep.
    assert_same(1, g2ml_cronret_test_count_session($db, $sessionUID), 'The expired session row exists before the sweep');

    // Run the session sweep.
    $report = g2ml_retentionCleanSessions();

    // At least that session must have been swept, and the row must be gone.
    assert_true($report['swept'] >= 1, 'At least the one expired session was swept');
    assert_same(0, g2ml_cronret_test_count_session($db, $sessionUID), 'The expired session row is gone');

    // Remove the test user.
    g2ml_cronret_test_cleanup_user($db, $userUID);
});

// ============================================================================
// (9) Advisory lock — a concurrent holder on a SECOND connection genuinely
//     blocks g2ml_cronAcquireLock(), and release makes it available again.
// ============================================================================
test('cron retention (#167): the advisory lock blocks a concurrent acquire and releases cleanly', function (): void
{
    $secondConnection = @mysqli_init();

    // Stop if the second connection could not be started.
    if ($secondConnection === false)
    {
        throw new RuntimeException('Could not initialise a second mysqli connection for the lock test');
    }

    // Open the second connection to the same database.
    $opened = @mysqli_real_connect($secondConnection, DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);

    // Stop if the second connection could not be opened.
    if ($opened === false)
    {
        throw new RuntimeException('Could not open a second connection for the lock test: ' . mysqli_connect_error());
    }

    // Take the application's cron lock on the second connection.
    $lockResult = mysqli_query($secondConnection, "SELECT GET_LOCK(CONCAT(DATABASE(), ':g2ml_cron'), 5) AS lockResult");
    $lockRow    = mysqli_fetch_assoc($lockResult);

    // The second connection must get the lock.
    assert_same(1, (int) $lockRow['lockResult'], 'The second connection must acquire the lock first');

    // The application's own connection must not be able to get a lock that is held.
    assert_false(g2ml_cronAcquireLock(), 'The application connection must NOT be able to acquire an already-held lock');

    // Release the lock and close the second connection.
    mysqli_query($secondConnection, "SELECT RELEASE_LOCK(CONCAT(DATABASE(), ':g2ml_cron'))");
    mysqli_close($secondConnection);

    // Once the lock is released, the application must be able to take it.
    assert_true(g2ml_cronAcquireLock(), 'Once released, the application connection can acquire the lock');

    // Release the lock again.
    g2ml_cronReleaseLock();
});

// ============================================================================
// Stray export files (#366): half-written, or with no request row
// ============================================================================

test('cron retention (#366): old part files and unrecorded export files go, new and recorded ones stay, even with the clean-up switched off', function () use ($db): void
{
    $marker  = 'cronret366_' . substr(hash('sha256', (string) microtime(true)), 0, 12); // A fresh marker.
    $userUID = g2ml_cronret_test_insert_user($db, $marker); // An account.
    $folder  = G2ML_UPLOADS . DIRECTORY_SEPARATOR . 'exports' . DIRECTORY_SEPARATOR; // Where exports go.
    $old     = time() - (G2ML_RETENTION_STRAY_EXPORT_HOURS * 3600) - 600; // Old enough.
    $recent  = time() - 600; // Ten minutes old.
    $files   = [ // Name ending => [changed at, whether it should stay].
        'old.json.part'    => [$old, false],    // A killed request's half file.
        'new.json.part'    => [$recent, true],  // Perhaps still being written.
        'old.json'         => [$old, false],    // No request row.
        'new.json'         => [$recent, true],  // Its row may be about to be stored.
        'recorded.json'    => [$old, true],     // A request points at it.
        'elsewhere.json'   => [$old, true],     // The row stored the folder by another path.
    ];

    $saved = getSetting('retention.enforcement_enabled', false); // The setting now.

    try
    {
        foreach ($files as $ending => $file) // Make each.
        {
            $path = $folder . 'export_' . $marker . '_' . $ending; // Its path.
            file_put_contents($path, '{}'); // Some content.
            touch($path, $file[0]); // Its age.
        }

        g2ml_cronret_test_insert_export_request($db, $userUID, $folder . 'export_' . $marker . '_recorded.json', 48); // Recorded.
        g2ml_cronret_test_insert_export_request($db, $userUID, '/another/path/export_' . $marker . '_elsewhere.json', 48); // Same name.

        setSetting('retention.enforcement_enabled', false, 'System'); // Switched off.
        $report = g2ml_cronRunRetentionJob(30, 500, false); // The timed job.
        clearstatcache(); // Look afresh.

        assert_true($report['strayExports']['orphansSwept'] >= 2, 'Both strays are counted'); // Reported.

        foreach ($files as $ending => $file) // Each file.
        {
            assert_same($file[1], is_file($folder . 'export_' . $marker . '_' . $ending), $ending); // As expected.
        }

        // With the switch on, the exports sweep does the same job.
        $path = $folder . 'export_' . $marker . '_later.json.part'; // Another half file.
        file_put_contents($path, '{'); // Some content.
        touch($path, $old); // Old.
        assert_true(g2ml_retentionPurgeExpiredExports(microtime(true) + 30)['orphansSwept'] >= 1); // Swept.
        clearstatcache(); // Look afresh.
        assert_false(is_file($path)); // Gone.
    }
    finally
    {
        setSetting('retention.enforcement_enabled', $saved, 'System'); // Put the switch back.

        foreach (glob($folder . 'export_' . $marker . '_*') as $path) // Anything left.
        {
            unlink($path); // Remove it.
        }

        $db->query('DELETE FROM `tblDataDeletionRequests` WHERE `userUID` = ' . $userUID); // Its requests.
        $db->query('DELETE FROM `tblUsers` WHERE `userUID` = ' . $userUID); // The account.
    }
});

// ============================================================================
// Files that cannot be removed (#371)
// ============================================================================

test('cron retention (#371): more than one batch of stuck rows does not stop later ones', function () use ($db): void // One case.
{
    $marker  = 'cronret371_' . substr(hash('sha256', (string) microtime(true)), 0, 12); // A fresh marker.
    $userUID = g2ml_cronret_test_insert_user($db, $marker); // An account.
    $stuck   = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml_it_stuck_' . $marker . '.json'; // Outside the folder.
    $later   = G2ML_UPLOADS . DIRECTORY_SEPARATOR . 'exports' . DIRECTORY_SEPARATOR . 'export_' . $marker . '_after.json'; // Inside it.
    $log     = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml_it_log_' . $marker . '.txt'; // Where log lines go.
    $saved   = getSetting('retention.enforcement_enabled', false); // The switch now.
    $divisor = getSetting('retention.probabilistic_divisor', 500); // The page-visit chance now.
    $logWas  = (string) ini_get('error_log'); // The log setting now.

    try // Whatever happens, tidy up.
    {
        file_put_contents($stuck, '{}'); // A file nothing here may delete.
        file_put_contents($later, '{}'); // An ordinary expired one.

        for ($i = 0; $i < 55; $i++) // More than one batch.
        {
            g2ml_cronret_test_insert_export_request($db, $userUID, $stuck, -1); // Stuck.
        }

        $laterUID = g2ml_cronret_test_insert_export_request($db, $userUID, $later, -1); // After them.
        $previous = ini_set('error_log', $log); // Catch the log lines.
        $report   = g2ml_retentionPurgeExpiredExports(microtime(true) + 30); // One run.
        clearstatcache(); // Look afresh.

        assert_true($report['notDeleted'] >= 55, 'Each stuck row is counted'); // Reported.
        assert_false(is_file($later), 'The later file was reached and deleted'); // Not starved.
        assert_same(null, g2ml_cronret_test_fetch_export_request($db, $laterUID)['exportFilePath']); // Forgotten.
        assert_same(1, substr_count((string) file_get_contents($log), 'g2ml_retentionPurgeExpiredExports'), 'One line for the run'); // Not one per row.

        // A later expired row is reached by an ordinary page visit too.
        file_put_contents($later, '{}'); // Another ordinary expired one.
        $newUID = g2ml_cronret_test_insert_export_request($db, $userUID, $later, -1); // Its row.
        file_put_contents($log, ''); // Start the log again.
        setSetting('retention.enforcement_enabled', true, 'System'); // Switched on.
        setSetting('retention.probabilistic_divisor', 1, 'System'); // Every visit.
        g2ml_cronMaybeRunProbabilisticRetention('production', 'live'); // The page visit.
        clearstatcache(); // Look afresh.

        assert_false(is_file($later), 'The page visit deleted it'); // Reached.
        assert_same(null, g2ml_cronret_test_fetch_export_request($db, $newUID)['exportFilePath']); // Forgotten.
        assert_same(1, substr_count((string) file_get_contents($log), 'g2ml_retentionPurgeExpiredExports'), 'Still one line'); // Not one per row.

        $again = g2ml_retentionPurgeExpiredExports(microtime(true) + 30); // A further run.
        assert_same(50, $again['notDeleted'], 'At most one batch of failed rows is tried again'); // Bounded.
    }
    finally // Always runs.
    {
        ini_set('error_log', $logWas); // Put the log setting back.
        setSetting('retention.enforcement_enabled', $saved, 'System'); // Put the switch back.
        setSetting('retention.probabilistic_divisor', $divisor, 'System'); // And the chance.

        foreach ([$stuck, $later, $log] as $path) // Anything left.
        {
            if (is_file($path)) // Only if still there.
            {
                unlink($path); // Remove it.
            }
        }

        $db->query('DELETE FROM `tblDataDeletionRequests` WHERE `userUID` = ' . $userUID); // Its requests.
        $db->query('DELETE FROM `tblUsers` WHERE `userUID` = ' . $userUID); // The account.
    }
});

test('cron retention (#371): a file that cannot be deleted keeps its path, and is counted with the clean-up on and off', function () use ($db): void // One case.
{
    $marker  = 'cronret371b_' . substr(hash('sha256', (string) microtime(true)), 0, 12); // A fresh marker.
    $userUID = g2ml_cronret_test_insert_user($db, $marker); // An account.
    $folder  = G2ML_UPLOADS . DIRECTORY_SEPARATOR . 'exports'; // Where exports go.
    $expired = $folder . DIRECTORY_SEPARATOR . 'export_' . $marker . '_expired.json'; // Recorded and expired.
    $stray   = $folder . DIRECTORY_SEPARATOR . 'export_' . $marker . '_stray.json.part'; // Half written.
    $saved   = getSetting('retention.enforcement_enabled', false); // The setting now.
    $mode    = fileperms($folder) & 0777; // The folder's permissions now.

    try // Whatever happens, tidy up.
    {
        file_put_contents($expired, '{}'); // Some content.
        file_put_contents($stray, '{'); // Some content.
        touch($stray, time() - (G2ML_RETENTION_STRAY_EXPORT_HOURS * 3600) - 600); // Old enough.
        $requestUID = g2ml_cronret_test_insert_export_request($db, $userUID, $expired, -1); // Its row.
        chmod($folder, 0500); // Nothing in it can be removed.

        // Permissions do not stop the root user (as in the Docker test
        // images), so run this file as another user to check the rest.
        if (!is_writable($folder)) // Not the root user.
        {
            setSetting('retention.enforcement_enabled', false, 'System'); // Switched off.
            $report = g2ml_cronRunRetentionJob(30, 500, false); // The timed job.
            assert_true(isset($report['strayExports']['notDeleted']), 'The stray file is counted'); // Reported.
            assert_true(isset($report['strayExports']['error'])); // A failure is named.
            assert_same('delete_failed', $report['strayExports']['error']); // By its own name.
            assert_true(isset($report['failed']), 'The run counts a failure'); // Counted.

            $sweep = g2ml_retentionPurgeExpiredExports(microtime(true) + 30); // Switched on.
            assert_true(isset($sweep['notDeleted']) && $sweep['notDeleted'] >= 2, 'Both files are counted'); // Reported.
            assert_true(isset($sweep['error'])); // A failure is named.
            assert_same('delete_failed', $sweep['error']); // By its own name.
            assert_same($expired, g2ml_cronret_test_fetch_export_request($db, $requestUID)['exportFilePath']); // Kept.

            chmod($folder, 0300); // Files can be reached but not listed.
            $sweep = g2ml_retentionPurgeExpiredExports(microtime(true) + 30); // Again.
            assert_true(isset($sweep['error'])); // A failure is named.
            assert_same('folder_unreadable', $sweep['error'], 'Not called a database failure'); // Its own name.
        }
    }
    finally // Always runs.
    {
        chmod($folder, $mode); // Put the permissions back.
        setSetting('retention.enforcement_enabled', $saved, 'System'); // Put the switch back.

        foreach ([$expired, $stray] as $path) // Anything left.
        {
            if (is_file($path)) // Only if still there.
            {
                unlink($path); // Remove it.
            }
        }

        $db->query('DELETE FROM `tblDataDeletionRequests` WHERE `userUID` = ' . $userUID); // Its requests.
        $db->query('DELETE FROM `tblUsers` WHERE `userUID` = ' . $userUID); // The account.
    }
});
