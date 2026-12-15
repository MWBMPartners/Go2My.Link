<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * Database tests — counting waiting upgrade steps and the daily error-log row
 * (#383 W9). The test database is imported from the SQL files with no record of
 * steps, so every step is still waiting to be recorded. Nothing is changed
 * except the one error-log row, which is removed again.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (W9)
 */

declare(strict_types=1); // Strict types.

// $db comes from tests/run_integration.php.
if (!isset($db) || !($db instanceof mysqli)) // No test database.
{
    return; // Nothing to do.
}

require_once dirname(__DIR__, 2) . '/web/_functions/upgrade_notice.php'; // The notice.

test('upgrade notice: steps are counted and the connection keeps its own strictness setting', function () use ($db): void
{
    $db->query("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'"); // A setting of our own.

    $count = g2ml_upgradeNoticeCount($db, dirname(__DIR__, 2) . '/web', 'local'); // The repository's own steps.
    $mode  = $db->query('SELECT @@SESSION.sql_mode AS `mode`')->fetch_assoc(); // Afterwards.

    assert_true(is_int($count) && $count > 0, 'some steps wait: ' . var_export($count, true)); // No record yet.
    assert_same('STRICT_TRANS_TABLES', (string) $mode['mode']); // Put back.
});

test('upgrade notice: counting leaves the connection\'s character set, time zone and key checks as they were', function () use ($db): void
{
    $query = 'SELECT @@SESSION.character_set_client AS `client`, @@SESSION.character_set_connection AS `connection`, '
        . '@@SESSION.character_set_results AS `results`, @@SESSION.collation_connection AS `collation`, '
        . '@@SESSION.time_zone AS `zone`, @@SESSION.foreign_key_checks AS `checks`, @@SESSION.sql_mode AS `mode`'; // All seven.
    $db->query("SET SESSION collation_connection = 'utf8mb4_general_ci', time_zone = '+02:00', foreign_key_checks = 0"); // Settings of our own.
    $before = $db->query($query)->fetch_assoc(); // Before.

    g2ml_upgradeNoticeCount($db, dirname(__DIR__, 2) . '/web', 'local'); // Count.

    $after = $db->query($query)->fetch_assoc(); // After.
    $db->query("SET NAMES utf8mb4"); // Back to the tests' usual settings.
    $db->query("SET SESSION time_zone = '+00:00', foreign_key_checks = 1"); // The same.

    assert_same($before, $after); // Unchanged.
});

test('upgrade notice: one error-log row a day, then none until the next day', function () use ($db): void
{
    $root = sys_get_temp_dir() . '/g2ml-un-' . bin2hex(random_bytes(6)) . '/web'; // A copy of its own.
    mkdir($root . '/_auth_keys', 0700, true); // Where the check is noted.
    mkdir($root . '/_sql', 0700); // The SQL files.

    $source = dirname(__DIR__, 2) . '/web/_sql'; // The repository's.

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $entry) // Each file and folder.
    {
        $target = $root . '/_sql' . substr($entry->getPathname(), strlen($source)); // Its place in the copy.

        if ($entry->isDir()) // A folder.
        {
            mkdir($target, 0700); // Made.
        }
        else // A file.
        {
            copy($entry->getPathname(), $target); // Copied.
        }
    }

    file_put_contents($root . '/.g2ml-channel', "live\n"); // The live copy.
    $title = 'Database upgrade steps are waiting (copy: live)'; // The row's title.
    $rows  = function () use ($db, $title): int
    {
        $statement = $db->prepare('SELECT COUNT(*) AS `n` FROM `tblErrorLog` WHERE `errorTitle` = ?'); // How many.
        $statement->bind_param('s', $title); // This title.
        $statement->execute(); // Run.

        return (int) $statement->get_result()->fetch_assoc()['n']; // The number.
    };
    $remove = $db->prepare('DELETE FROM `tblErrorLog` WHERE `errorTitle` = ?'); // Tidying.
    $remove->bind_param('s', $title); // This title.
    $remove->execute(); // Start with none.

    $now = time(); // Now.

    assert_same(true, g2ml_upgradeReportWaiting($db, $root, 'production', $now)); // The day's row.
    assert_same(false, g2ml_upgradeReportWaiting($db, $root, 'production', $now)); // Noted, so nothing more.
    unlink($root . '/_auth_keys/.upgrade_check'); // As after an upload.
    assert_same(false, g2ml_upgradeReportWaiting($db, $root, 'production', $now)); // The row already there stops a second.
    assert_same(1, $rows()); // One only.

    $remove->execute(); // Removed again.
});

test('upgrade notice: the dashboard shows the banner to a global administrator and to nobody else', function () use ($db): void
{
    // The served copy and the sign-in come from debug_access_test.php, which runs earlier.
    assert_true(function_exists('g2mlDebugTest_signIn'), 'debug_access_test.php must be loaded');

    $global = g2mlDebugTest_get('admin', 'admin.go2my.link', '/index.php', g2mlDebugTest_signIn($db, 'GlobalAdmin', 'GlobalAdmin')); // A global administrator.
    $user   = g2mlDebugTest_get('admin', 'admin.go2my.link', '/index.php', g2mlDebugTest_signIn($db, 'User', 'User')); // An ordinary account.

    assert_contains('200', $global['status']); // The page came.
    assert_contains('200', $user['status']); // And this one.
    assert_contains('g2ml-upgrade-notice', $global['body']); // Told.
    assert_true(strpos($global['body'], '<main ') < strpos($global['body'], 'g2ml-upgrade-notice'), 'inside the main content'); // Where it is.
    assert_true(strpos($user['body'], 'g2ml-upgrade-notice') === false, 'not shown to an ordinary account'); // Not told.
});
