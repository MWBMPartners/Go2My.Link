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
 * Integration tests — database backups in pieces (piece W6, #383;
 * web/_functions/setup/backup.php)
 * ============================================================================
 *
 * Uses throwaway databases whose names start g2ml_w6_ and invented data only.
 * The main check: back a database up, import the files into an EMPTY database,
 * and every table has the same CHECKSUM TABLE answer as the original.
 *
 * Helper names start g2ml_w6_ so they cannot clash with other test files.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (W6)
 * ============================================================================
 */

declare(strict_types=1);

// $db and the connection settings come from tests/run_integration.php.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

require_once dirname(__DIR__, 2) . '/web/_functions/setup/backup.php';
require_once dirname(__DIR__, 2) . '/web/_functions/setup/plan_engine.php';

$g2mlW6Suffix = bin2hex(random_bytes(5));
$g2mlW6       = array(
    'src'    => 'g2ml_w6_src_' . $g2mlW6Suffix, // Invented data of every awkward kind.
    'dst'    => 'g2ml_w6_dst_' . $g2mlW6Suffix, // Emptied and filled by each restore.
    'site'   => 'g2ml_w6_site_' . $g2mlW6Suffix, // The site's own tables and seeds, installed here.
    'tmp'    => sys_get_temp_dir() . '/g2ml_w6_' . $g2mlW6Suffix, // Stands in for the copy's folder.
    'admin'  => g2ml_test_connect($socket, $host, $port, '', $user, $password),
);

/** Connect to one database. */
function g2ml_w6_connect(string $name): mysqli
{
    global $socket, $host, $port, $user, $password;

    // Connect to the named database.
    $connection = g2ml_test_connect($socket, $host, $port, $name, $user, $password);

    // Stop with an error when it cannot be reached.
    if ($connection === null)
    {
        throw new RuntimeException('Could not connect to ' . $name);
    }

    // Use the four-byte Unicode character set.
    mysqli_set_charset($connection, 'utf8mb4');

    return $connection;
}

/** Make an empty throwaway database. */
function g2ml_w6_create(string $name): void
{
    global $g2mlW6;

    // Drop the database if it exists, then make it empty again with the standard collation.
    mysqli_query($g2mlW6['admin'], 'DROP DATABASE IF EXISTS `' . $name . '`');
    mysqli_query($g2mlW6['admin'], 'CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
}

/** Run a statement that must work. */
function g2ml_w6_run(mysqli $connection, string $sql): void
{
    if (mysqli_query($connection, $sql) === false)
    {
        throw new RuntimeException('Statement failed: ' . mysqli_error($connection));
    }
}

/** Build the source database: every awkward kind of value and key. */
function g2ml_w6_fill(): mysqli
{
    global $g2mlW6;

    // Make the source database and connect with a fixed time zone and a mode that keeps zero in the auto-number column.
    g2ml_w6_create($g2mlW6['src']);
    $c = g2ml_w6_connect($g2mlW6['src']);
    g2ml_w6_run($c, "SET time_zone = '+00:00'");
    g2ml_w6_run($c, "SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");

    // Make the parent table with many awkward column types.
    g2ml_w6_run($c, 'CREATE TABLE `tblParent` (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, `code` VARCHAR(40) NOT NULL UNIQUE, `note` TEXT DEFAULT NULL,
        `raw` VARBINARY(300) DEFAULT NULL, `blobby` BLOB DEFAULT NULL, `fixed` BINARY(8) DEFAULT NULL, `amount` DECIMAL(20,6) DEFAULT NULL, `f` FLOAT DEFAULT NULL, `d` DOUBLE DEFAULT NULL,
        `bits` BIT(17) DEFAULT NULL, `kind` ENUM(\'a\',\'b c\',\'it\'\'s\') DEFAULT NULL, `tags` SET(\'x\',\'y\') DEFAULT NULL, `j` JSON DEFAULT NULL, `ts` TIMESTAMP NULL DEFAULT NULL, `dt` DATETIME(6) DEFAULT NULL,
        `big` BIGINT UNSIGNED DEFAULT NULL, `yr` YEAR DEFAULT NULL, `fullText` VARCHAR(10) DEFAULT NULL, `latin` VARCHAR(20) CHARACTER SET latin1 DEFAULT NULL,
        `doubled` BIGINT GENERATED ALWAYS AS (CHAR_LENGTH(`code`) * 2) STORED, `upper` VARCHAR(40) GENERATED ALWAYS AS (UPPER(`code`)) VIRTUAL) ENGINE=InnoDB');
    g2ml_w6_run($c, 'CREATE TABLE `tblChild` (`parentID` INT UNSIGNED NOT NULL, `name` VARCHAR(50) NOT NULL, `when` DATE NOT NULL, `v` INT DEFAULT NULL,
        PRIMARY KEY (`parentID`, `name`, `when`), CONSTRAINT `FK_w6_child` FOREIGN KEY (`parentID`) REFERENCES `tblParent` (`id`) ON DELETE CASCADE) ENGINE=InnoDB');
    g2ml_w6_run($c, 'CREATE TABLE `tblBinaryKey` (`k` VARBINARY(16) NOT NULL PRIMARY KEY, `v` VARCHAR(10) DEFAULT NULL) ENGINE=InnoDB');
    g2ml_w6_run($c, 'CREATE TABLE `tblNoKey` (`a` INT DEFAULT NULL, `b` VARCHAR(30) DEFAULT NULL) ENGINE=InnoDB');
    g2ml_w6_run($c, 'CREATE TABLE `tblEmpty` (`id` INT NOT NULL AUTO_INCREMENT PRIMARY KEY) ENGINE=InnoDB');

    // A text full of awkward characters, and every byte value from 0 to 255.
    $nasty = "quote ' double \" slash \\ newline \n return \r nul \0 sub \x1a percent % ; -- # /* */ é 漢字 😀";
    $bytes = '';

    // Build a string holding every byte value.
    for ($i = 0; $i < 256; $i++)
    {
        $bytes .= chr($i);
    }

    // Prepare the insert for the parent table.
    $insert = mysqli_prepare($c, 'INSERT INTO `tblParent` (`id`,`code`,`note`,`raw`,`blobby`,`fixed`,`amount`,`f`,`d`,`bits`,`kind`,`tags`,`j`,`ts`,`dt`,`big`,`yr`,`fullText`,`latin`) VALUES (?,?,?,?,?,?,?,?,?,b\'10000000000000001\',?,?,?,?,?,?,?,?,?)');

    // Add 700 rows with awkward values.
    for ($i = 0; $i < 700; $i++)
    {
        $row = array($i, 'code-' . $i, $nasty . ' ' . str_repeat('x', $i % 90), $bytes, str_repeat($bytes, 2), substr($bytes, $i % 200, 8), '-12345678901234.000001', '1.1234567', '0.1234567890123456', "it's", 'x,y', '{"a": [1, 2.5, "é \\\\ \' "], "b": null}', '2026-03-29 01:30:00', '2026-01-02 03:04:05.123456', '18446744073709551615', '2026', '', 'café');

        if ($i % 5 === 0) // Rows full of nothing.
        {
            $row = array($i, 'code-' . $i, null, null, '', null, null, null, null, null, null, null, null, null, null, null, null, null);
        }

        // Run the parent insert, then add child, binary-key and keyless rows to match.
        mysqli_stmt_execute($insert, $row);
        g2ml_w6_run($c, "INSERT INTO `tblChild` VALUES (" . $i . ", 'n''" . ($i % 7) . "', '2026-01-01', NULL), (" . $i . ", 'm', '2026-01-02', " . $i . ')');
        g2ml_w6_run($c, "INSERT INTO `tblBinaryKey` VALUES (X'" . bin2hex(pack('N', $i * 7919) . "\0\xff") . "', 'v" . $i . "')");
        g2ml_w6_run($c, 'INSERT INTO `tblNoKey` VALUES (' . ($i % 3) . ", 'same'), (NULL, NULL)");
    }

    return $c;
}

/** Every table's CHECKSUM TABLE answer. */
function g2ml_w6_checksums(mysqli $c): array
{
    $sums   = array();
    $tables = mysqli_fetch_all(mysqli_query($c, "SHOW FULL TABLES WHERE `Table_type` = 'BASE TABLE'"), MYSQLI_NUM);

    // Take a checksum of each table.
    foreach ($tables as $table)
    {
        $row             = mysqli_fetch_assoc(mysqli_query($c, 'CHECKSUM TABLE `' . $table[0] . '`'));
        $sums[$table[0]] = (string) $row['Checksum'];
    }

    // Put the checksums in table order so they can be compared.
    ksort($sums);

    return $sums;
}

/** Import every file of a finished backup, one file at a time, as a person would: into an emptied database, or over $into. */
function g2ml_w6_restore(string $runID, array $files, string $into = ''): mysqli
{
    global $g2mlW6;

    // With no database named, use the second test database, empty.
    if ($into === '')
    {
        $into = $g2mlW6['dst'];
        g2ml_w6_create($into);
    }

    // Take the names of the files and sort them so they import in order.
    $names = array_column($files, 'name');
    sort($names);

    foreach ($names as $name)
    {
        $connection = g2ml_w6_connect($into); // A new session for each file.
        $sql        = gzdecode((string) file_get_contents(g2ml_backupRunFolder($g2mlW6['tmp'], $runID) . '/' . $name)); // Reads one gzip stream only.

        // Run the file's statements in one go and stop with the database's message if that failed.
        if (mysqli_multi_query($connection, $sql) === false)
        {
            throw new RuntimeException($name . ': ' . mysqli_error($connection));
        }

        // Check each statement's result as it comes.
        do
        {
            if (mysqli_errno($connection) !== 0)
            {
                throw new RuntimeException($name . ': ' . mysqli_error($connection));
            }
        }
        while (mysqli_more_results($connection) && mysqli_next_result($connection));

        // Check the last result too.
        if (mysqli_errno($connection) !== 0)
        {
            throw new RuntimeException($name . ': ' . mysqli_error($connection));
        }

        // Close the connection.
        mysqli_close($connection);
    }

    return g2ml_w6_connect($into);
}

/** Step until the backup stops running. */
function g2ml_w6_finish(mysqli $c, string $runID, array $options): array
{
    global $g2mlW6;

    // Do one step at a time, up to a fixed number.
    for ($i = 0; $i < 5000; $i++)
    {
        $answer = g2ml_backupStep($c, $g2mlW6['tmp'], $runID, $options);

        // Give the answer as soon as the backup is no longer running.
        if ($answer['status'] !== 'running')
        {
            return $answer;
        }
    }

    return $answer;
}

/** Start a child process that does one step; returns its printed status ('' when killed). */
function g2ml_w6_child(string $runID, int $dieAfter, int $killAfterMicroseconds = 0): string
{
    global $g2mlW6;

    // Start a child process that does one step and dies after the given number of good pieces.
    $command = array(PHP_BINARY, dirname(__DIR__) . '/fixtures/backup_step_child.php', $g2mlW6['src'], $g2mlW6['tmp'], $runID, (string) $dieAfter);
    $process = proc_open($command, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);

    if ($killAfterMicroseconds > 0)
    {
        usleep($killAfterMicroseconds);
        proc_terminate($process, 9); // Killed from outside, wherever it happens to be.
    }

    // Read what the child printed, then close everything.
    $printed = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    return $printed;
}

/** Remove the throwaway folder. */
function g2ml_w6_remove(string $folder): void
{
    if (!is_dir($folder))
    {
        return;
    }

    // Go through everything in the folder.
    foreach (array_diff(scandir($folder), array('.', '..')) as $entry)
    {
        if (is_dir($folder . '/' . $entry))
        {
            g2ml_w6_remove($folder . '/' . $entry);
        }
        else
        {
            unlink($folder . '/' . $entry);
        }
    }

    // Remove the folder itself.
    rmdir($folder);
}

// Drop both test databases when the tests end.
register_shutdown_function(function () use (&$g2mlW6)
{
    mysqli_query($g2mlW6['admin'], 'DROP DATABASE IF EXISTS `' . $g2mlW6['src'] . '`');
    mysqli_query($g2mlW6['admin'], 'DROP DATABASE IF EXISTS `' . $g2mlW6['dst'] . '`');
    mysqli_query($g2mlW6['admin'], 'DROP DATABASE IF EXISTS `' . $g2mlW6['site'] . '`');
    g2ml_w6_remove($g2mlW6['tmp']);
});

// Test: W6: a full backup restores into an empty database with the same checksums, split into parts, private on disk
test('W6: a full backup restores into an empty database with the same checksums, split into parts, private on disk', function (): void
{
    global $g2mlW6;

    // Fill the source, take its checksums and start a full backup.
    $source = g2ml_w6_fill();
    $before = g2ml_w6_checksums($source);
    $start  = g2ml_backupStart($source, $g2mlW6['tmp'], 'full');
    assert_same('running', $start['status'], $start['message']);
    $done = g2ml_w6_finish($source, $start['runID'], array('partBytes' => 100000, 'chunkBytes' => 30000, 'maxUnits' => 3));
    assert_same('complete', $done['status'], $done['message']);
    assert_same($done['tablesTotal'], $done['tablesDone']);
    assert_true(count($done['files']) > count($before), 'Large tables were split into parts');

    // Find the run's folder and check it is private.
    $folder = g2ml_backupRunFolder($g2mlW6['tmp'], $start['runID']);
    clearstatcache();
    assert_same(0700, fileperms($folder) & 0777);

    // Every file must be readable by its owner only.
    foreach ($done['files'] as $file)
    {
        assert_same(0600, fileperms($folder . '/' . $file['name']) & 0777);
    }

    // No unfinished file may be left, and the restored copy must have the same checksums as the source.
    assert_same(array(), glob($folder . '/*.partial'), 'No unfinished file is left');
    assert_same($before, g2ml_w6_checksums(g2ml_w6_restore($start['runID'], $done['files'])));
});

// Test: W6: the site's own database (every real table and seed) restores with the same checksums
test('W6: the site\'s own database (every real table and seed) restores with the same checksums', function (): void
{
    global $g2mlW6;

    g2ml_w6_create($g2mlW6['site']); // Installed here, so the test does not depend on what the test database holds.
    $installed = g2ml_planRun(g2ml_w6_connect($g2mlW6['site']), dirname(__DIR__, 2), 'fresh', array('budgetSeconds' => 300));
    assert_same('finished', $installed['status'], $installed['message']);
    $source = g2ml_w6_connect($g2mlW6['site']);
    $before = g2ml_w6_checksums($source);
    $start  = g2ml_backupStart($source, $g2mlW6['tmp'], 'full');
    $done   = g2ml_w6_finish($source, $start['runID'], array('partBytes' => 1000000, 'chunkBytes' => 200000));
    assert_same('complete', $done['status'], $done['message']);
    assert_same($before, g2ml_w6_checksums(g2ml_w6_restore($start['runID'], $done['files'])));
});

// Test: W6: killed part way, again and again, it carries on and still restores exactly
test('W6: killed part way, again and again, it carries on and still restores exactly', function (): void
{
    global $g2mlW6;

    // Fill the source, take its checksums and start a backup of the named tables, one of which does not exist yet.
    $source = g2ml_w6_fill();
    $before = g2ml_w6_checksums($source);
    $start  = g2ml_backupStart($source, $g2mlW6['tmp'], 'targeted', array('tblParent', 'tblChild', 'tblBinaryKey', 'tblNoKey', 'tblNotThereYet'));
    assert_same(4, $start['tablesTotal']);
    assert_same(1, count($start['warnings']));
    $folder = g2ml_backupRunFolder($g2mlW6['tmp'], $start['runID']);
    $kills  = 0;

    // Killed between doing a piece and recording it, after 1, 2, 3 ... good pieces.
    for ($i = 1; $i <= 30; $i++)
    {
        $printed = g2ml_w6_child($start['runID'], $i);

        // Stop killing once the child finishes normally.
        if ($printed !== '')
        {
            break;
        }

        // Count the kill; the run must still be unfinished, never complete.
        $kills++;
        assert_same('running', g2ml_backupStatus($g2mlW6['tmp'], $start['runID'])['status'], 'A killed request never leaves a "complete" backup');

        foreach (glob($folder . '/*.partial') as $partial)
        {
            file_put_contents($partial, 'half written rubbish', FILE_APPEND); // As a torn write would.
        }
    }

    // The process must really have been killed several times.
    assert_true($kills >= 8, 'The process was really killed several times: ' . $kills);

    // Killed from outside at arbitrary moments.
    for ($i = 0; $i < 25; $i++)
    {
        g2ml_w6_child($start['runID'], 0, random_int(5000, 60000));
    }

    // Finish the run; the restored copy must match the source.
    $done = g2ml_w6_finish($source, $start['runID'], array('chunkRows' => 40, 'partBytes' => 6000));
    assert_same('complete', $done['status'], $done['message']);
    $after = g2ml_w6_checksums(g2ml_w6_restore($start['runID'], $done['files']));
    unset($before['tblEmpty']);
    assert_same($before, $after);
});

// Test: W6: rows added while a table is copied do not keep it going, and a changed table starts again
test('W6: rows added while a table is copied do not keep it going, and a changed table starts again', function (): void
{
    global $g2mlW6;

    $source = g2ml_w6_fill();
    g2ml_w6_run($source, 'ALTER TABLE `tblChild` DROP FOREIGN KEY `FK_w6_child`'); // So only the one table is copied.
    $start  = g2ml_backupStart($source, $g2mlW6['tmp'], 'targeted', array('tblParent'));
    $step   = array('chunkRows' => 100, 'maxUnits' => 3);
    g2ml_backupStep($source, $g2mlW6['tmp'], $start['runID'], $step);
    g2ml_w6_run($source, "INSERT INTO `tblParent` (`id`, `code`) VALUES (5000, 'later')");
    $done = g2ml_w6_finish($source, $start['runID'], $step);
    assert_same(700, $done['rowsSaved']);

    // Start a backup of one table, do one step, change the table, and finish.
    $start = g2ml_backupStart($source, $g2mlW6['tmp'], 'targeted', array('tblParent'));
    g2ml_backupStep($source, $g2mlW6['tmp'], $start['runID'], $step);
    g2ml_w6_run($source, 'ALTER TABLE `tblParent` ADD COLUMN `added` INT DEFAULT 7');
    $done = g2ml_w6_finish($source, $start['runID'], $step);
    assert_same('complete', $done['status'], $done['message']);
    assert_same(701, $done['rowsSaved']);
    assert_same(g2ml_w6_checksums($source)['tblParent'], g2ml_w6_checksums(g2ml_w6_restore($start['runID'], $done['files']))['tblParent']);
});

// Test: W6: refusals, a locked run, a keyless table too large, downloads, and deletion after seven days
test('W6: refusals, a locked run, a keyless table too large, downloads, and deletion after seven days', function (): void
{
    global $g2mlW6;

    // A backup on a test copy (beta) or on an unknown channel is refused, a targeted backup of no tables is not needed, and a run name that climbs out of the folder is refused.
    $source = g2ml_w6_fill();
    assert_same('refused', g2ml_backupStart($source, $g2mlW6['tmp'], 'full', array(), array('copyChannel' => 'beta'))['status']);
    assert_same('refused', g2ml_backupStart($source, $g2mlW6['tmp'], 'full', array(), array('copyChannel' => 'unknown'))['status']);
    assert_same('not-needed', g2ml_backupStart($source, $g2mlW6['tmp'], 'targeted', array())['status']);
    assert_same('refused', g2ml_backupStep($source, $g2mlW6['tmp'], '../../x')['status']);

    // A table with no key and too many rows must fail, with a message pointing to phpMyAdmin.
    $start = g2ml_backupStart($source, $g2mlW6['tmp'], 'targeted', array('tblNoKey'));
    $done  = g2ml_w6_finish($source, $start['runID'], array('keylessRowLimit' => 10));
    assert_same('failed', $done['status']);
    assert_contains('phpMyAdmin', $done['message']);

    // Start a backup of one table and lock the run's folder.
    $start  = g2ml_backupStart($source, $g2mlW6['tmp'], 'targeted', array('tblChild'));
    $folder = g2ml_backupRunFolder($g2mlW6['tmp'], $start['runID']);
    $held   = g2ml_backupLock($folder);
    assert_same('busy', g2ml_backupStep($source, $g2mlW6['tmp'], $start['runID'])['status']);
    fclose($held);

    // A download must be refused until the backup is complete.
    $now   = time();
    $grant = array('mode' => 'signin', 'password_typed_at' => $now);
    assert_false(g2ml_backupDownloadFile($g2mlW6['tmp'], $start['runID'], '001_tblChild.part001.sql.gz', $grant)['ok'], 'Not before it is complete');
    $done = g2ml_w6_finish($source, $start['runID'], array());
    $name = $done['files'][0]['name'];
    assert_true(g2ml_backupDownloadFile($g2mlW6['tmp'], $start['runID'], $name, $grant)['ok']);
    assert_false(g2ml_backupDownloadFile($g2mlW6['tmp'], $start['runID'], $name, $grant, array('now' => $now + 601))['ok'], 'Password too old');
    assert_false(g2ml_backupDownloadFile($g2mlW6['tmp'], $start['runID'], $name, array('mode' => 'recovery', 'password_typed_at' => $now))['ok'], 'A code is not a password');
    assert_false(g2ml_backupDownloadFile($g2mlW6['tmp'], $start['runID'], $name, $grant, array('copyChannel' => 'rc'))['ok']);
    assert_false(g2ml_backupDownloadFile($g2mlW6['tmp'], $start['runID'], $name, $grant, array('copyChannel' => ''))['ok'], 'A copy of unknown kind');
    assert_false(g2ml_backupDownloadFile($g2mlW6['tmp'], $start['runID'], 'state.json', $grant)['ok']);
    file_put_contents($folder . '/' . $name, 'x', FILE_APPEND);
    assert_false(g2ml_backupDownloadFile($g2mlW6['tmp'], $start['runID'], $name, $grant)['ok'], 'A changed file is not handed out');

    // Nothing may be deleted before seven days, and everything after eight.
    assert_same(0, g2ml_backupDeleteExpired($g2mlW6['tmp'], $now + 6 * 86400)['removed']);
    assert_true(count(g2ml_backupList($g2mlW6['tmp'])) > 0);
    assert_true(g2ml_backupDeleteExpired($g2mlW6['tmp'], $now + 8 * 86400)['removed'] > 0);
    assert_same(array(), g2ml_backupList($g2mlW6['tmp']));
});

// Test: W6: a targeted backup takes the tables foreign keys would change, and restoring puts their rows back
test('W6: a targeted backup takes the tables foreign keys would change, and restoring puts their rows back', function (): void
{
    global $g2mlW6;

    // Make a table with foreign keys of several kinds, and its dependants.
    g2ml_w6_create($g2mlW6['src']);
    $c = g2ml_w6_connect($g2mlW6['src']);
    g2ml_w6_run($c, 'CREATE TABLE `tblTop` (`id` INT NOT NULL PRIMARY KEY, `v` INT) ENGINE=InnoDB');
    g2ml_w6_run($c, 'CREATE TABLE `tblCascade` (`id` INT NOT NULL PRIMARY KEY, `top` INT NOT NULL, FOREIGN KEY (`top`) REFERENCES `tblTop` (`id`) ON DELETE CASCADE) ENGINE=InnoDB');
    g2ml_w6_run($c, 'CREATE TABLE `tblGrandchild` (`id` INT NOT NULL PRIMARY KEY, `mid` INT DEFAULT NULL, FOREIGN KEY (`mid`) REFERENCES `tblCascade` (`id`) ON DELETE SET NULL) ENGINE=InnoDB');
    g2ml_w6_run($c, 'CREATE TABLE `tblOnUpdate` (`id` INT NOT NULL PRIMARY KEY, `top` INT NOT NULL, FOREIGN KEY (`top`) REFERENCES `tblTop` (`id`) ON UPDATE CASCADE) ENGINE=InnoDB');
    g2ml_w6_run($c, 'CREATE TABLE `tblRestrict` (`id` INT NOT NULL PRIMARY KEY, `top` INT DEFAULT NULL, FOREIGN KEY (`top`) REFERENCES `tblTop` (`id`)) ENGINE=InnoDB');
    g2ml_w6_run($c, 'INSERT INTO `tblTop` VALUES (1, 10), (2, 20), (3, 30)');
    g2ml_w6_run($c, 'INSERT INTO `tblCascade` VALUES (1, 1), (2, 2)');
    g2ml_w6_run($c, 'INSERT INTO `tblGrandchild` VALUES (1, 1), (2, 2)');
    g2ml_w6_run($c, 'INSERT INTO `tblOnUpdate` VALUES (1, 2), (2, 3)');
    $before = g2ml_w6_checksums($c);

    // Start a targeted backup of the top table.
    $start = g2ml_backupStart($c, $g2mlW6['tmp'], 'targeted', array('tblTop'));
    assert_same(4, $start['tablesTotal'], 'The table, its two children and its grandchild, not the RESTRICT one');
    $done = g2ml_w6_finish($c, $start['runID'], array());
    assert_same('complete', $done['status'], $done['message']);

    g2ml_w6_run($c, 'DELETE FROM `tblTop` WHERE `id` = 1');          // Cascades, then empties the grandchild's link.
    g2ml_w6_run($c, 'UPDATE `tblTop` SET `id` = 30 WHERE `id` = 3'); // Cascades the new number.
    $damaged = g2ml_w6_checksums($c);

    // Each of the four tables must have changed.
    foreach (array('tblTop', 'tblCascade', 'tblGrandchild', 'tblOnUpdate') as $table)
    {
        assert_not_same($before[$table], $damaged[$table], $table . ' was changed by the damage');
    }

    // Restoring must put the tables back exactly.
    assert_same($before, g2ml_w6_checksums(g2ml_w6_restore($start['runID'], $done['files'], $g2mlW6['src'])));
});

// Test: W6: tables that differ only by capitals are both kept
test('W6: tables that differ only by capitals are both kept', function (): void
{
    global $g2mlW6;

    // Make the source database and connect.
    g2ml_w6_create($g2mlW6['src']);
    $c = g2ml_w6_connect($g2mlW6['src']);

    if ((int) mysqli_fetch_row(mysqli_query($c, 'SELECT @@lower_case_table_names'))[0] !== 0)
    {
        return; // This server cannot hold two such tables.
    }

    // Make two tables whose names differ only in capitals, and fill them.
    g2ml_w6_run($c, 'CREATE TABLE `tblCase` (`id` INT NOT NULL PRIMARY KEY) ENGINE=InnoDB');
    g2ml_w6_run($c, 'CREATE TABLE `tblcase` (`other` INT NOT NULL PRIMARY KEY, `v` INT) ENGINE=InnoDB');
    g2ml_w6_run($c, 'INSERT INTO `tblCase` VALUES (1), (2)');
    g2ml_w6_run($c, 'INSERT INTO `tblcase` VALUES (7, 8)');
    $before = g2ml_w6_checksums($c);
    $start  = g2ml_backupStart($c, $g2mlW6['tmp'], 'targeted', array('tblCase'));
    assert_same(2, $start['tablesTotal']);
    $done = g2ml_w6_finish($c, $start['runID'], array());
    assert_same('complete', $done['status'], $done['message']);
    assert_same($before, g2ml_w6_checksums(g2ml_w6_restore($start['runID'], $done['files'])));
});

// Test: W6: a row too large to be imported again fails the backup, and statements stay under the limit
test('W6: a row too large to be imported again fails the backup, and statements stay under the limit', function (): void
{
    global $g2mlW6;

    // Make a table with wide rows.
    g2ml_w6_create($g2mlW6['src']);
    $c = g2ml_w6_connect($g2mlW6['src']);
    g2ml_w6_run($c, 'CREATE TABLE `tblWide` (`id` INT NOT NULL PRIMARY KEY, `v` TEXT) ENGINE=InnoDB');
    g2ml_w6_run($c, "INSERT INTO `tblWide` VALUES (1, REPEAT('a', 3000)), (2, REPEAT('b', 3000)), (3, REPEAT('c', 3000))");

    // A full backup with a small statement limit must complete.
    $start = g2ml_backupStart($c, $g2mlW6['tmp'], 'full');
    $done  = g2ml_w6_finish($c, $start['runID'], array('maxStatementBytes' => 4000));
    assert_same('complete', $done['status'], $done['message']);
    $sql = gzdecode((string) file_get_contents(g2ml_backupRunFolder($g2mlW6['tmp'], $start['runID']) . '/' . $done['files'][0]['name']));
    assert_same(3, substr_count($sql, 'INSERT INTO'), 'One statement for each row');
    assert_contains('STRICT_ALL_TABLES', $sql);

    // A smaller limit must fail, naming the packet size setting.
    $start = g2ml_backupStart($c, $g2mlW6['tmp'], 'full');
    $done  = g2ml_w6_finish($c, $start['runID'], array('maxStatementBytes' => 2000));
    assert_same('failed', $done['status']);
    assert_contains('max_allowed_packet', $done['message']);
});
