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
 * 🧪 Integration tests — moving the old MWlink data (#317)
 * ============================================================================
 *
 * Owner decisions D-002 (the new install brings the old links and accounts),
 * D-010 (tested on a throwaway database until the real export arrives),
 * D-018 (all the old history, copied exactly) and D-003 (g2my.link codes).
 *
 * What it does, in the documented order:
 *   1. makes two empty databases with made-up names (so it also proves that
 *      neither name is fixed): a "new" one filled by the installer's own
 *      import and first-administrator functions, exactly as the web
 *      installer does, and an "old" one filled from
 *      tests/fixtures/legacy_mwlink_fixture.sql (invented data shaped the way
 *      the move scripts assume the old tables are);
 *   2. adds a little to the new site first, the way a person might before
 *      the move (an organisation, a link), to make clashes;
 *   3. runs web/_sql/move_old_data.php's own functions: the check, the move
 *      (migrations 000-008 and every batch of 007), the verification;
 *   4. checks what arrived, row by row, and that a moved link redirects;
 *   5. runs everything again (nothing changes), then again after an
 *      "updated export";
 *   6. breaks the old tables on purpose to see the check stop loudly.
 *
 * Every test before #317 would fail: the scripts named fixed databases, so
 * none of this could run against databases with other names at all.
 *
 * Helper names start g2ml_ldm_ so they cannot clash with other test files.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #317
 * ============================================================================
 */

declare(strict_types=1);

// $db and the connection settings ($socket, $host, $port, $user, $password)
// come from tests/run_integration.php, which includes this file at its top
// level.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

// Tell the move script to define its functions only and not to run itself.
if (!defined('G2ML_MOVE_FUNCTIONS_ONLY'))
{
    define('G2ML_MOVE_FUNCTIONS_ONLY', true);
}

require_once dirname(__DIR__, 2) . '/web/_sql/move_old_data.php';
require_once dirname(__DIR__, 2) . '/web/_functions/setup/old_verify.php';
require_once dirname(__DIR__, 2) . '/web/_functions/setup/install_steps.php';
require_once dirname(__DIR__) . '/install_support.php';

// A random ending, so the two test databases have names no other run uses, and the settings this file keeps.
$g2mlLdmSuffix  = bin2hex(random_bytes(5));
$g2mlLdm        = [
    'new'      => 'g2ml_move_new_' . $g2mlLdmSuffix,
    'old'      => 'g2ml_move_old_' . $g2mlLdmSuffix,
    'sqlDir'   => dirname(__DIR__, 2) . '/web/_sql',
    'fixture'  => dirname(__DIR__) . '/fixtures/legacy_mwlink_fixture.sql',
    'admin'    => [
        'username'  => 'Salem874',
        'email'     => 'owner@example.test',
        'password'  => 'Move-Test-Password-1!',
        'firstName' => 'Move',
        'lastName'  => 'Test',
    ],
    'socket'   => $socket,
    'host'     => $host,
    'port'     => $port,
    'user'     => $user,
    'password' => $password,
    'conn'     => null,
    'before'   => [],
    'pieced'   => 0,
    'kinds'    => [],
];

/**
 * Run the check after moving both ways and insist they agree (#389): the file
 * run whole, as by hand or from the command line, and the setup wizard's way,
 * in pieces (the history in several ranges of numbers). Every list and the
 * overall line must be the same. Returns the whole-file answer, so every test
 * that checks a planted fault checks it on both ways at once.
 *
 * @param  bool $acceptLinks
 * @param  bool $acceptHistory
 * @param  int  $firstSize     The first history range of the pieced run.
 * @return array<string, mixed>
 */
function g2ml_ldm_verify(bool $acceptLinks = false, bool $acceptHistory = false, int $firstSize = 700): array
{
    global $g2mlLdm;

    // Run the check twice: once as the whole file, and once in pieces the way the setup wizard does it.
    $whole  = g2ml_move_verify(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], $acceptLinks, $acceptHistory);
    $pieced = g2ml_oldVerifyRunAll(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], ['firstSize' => $firstSize, 'acceptLinks' => $acceptLinks, 'acceptHistory' => $acceptHistory]);

    // The answers table is the wizard's; the old database is left as it was.
    g2ml_ldm_exec('DROP TABLE IF EXISTS `' . $g2mlLdm['old'] . '`.`g2ml_verify_results`');
    $g2mlLdm['pieced'] = $g2mlLdm['pieced'] + 1;

    // When the whole file stopped before its overall line, the pieced run must have stopped too, so hand back the whole answer.
    if (g2ml_move_find($whole['resultSets'], '5. Overall') === null)
    {
        assert_false($pieced['ok'], 'The file stopped when run whole, so it stops in pieces too');

        // Hand back the whole-file answer.
        return $whole;
    }

    // The pieced run must have finished and saved every piece.
    assert_true($pieced['ok'], 'The check in pieces ran to the end: ' . $pieced['message']);
    assert_true($pieced['report']['complete'], 'Every piece was saved');
    $first = '';

    // Find the first list that differs between the two ways.
    foreach ($whole['resultSets'] as $index => $set)
    {
        $other = null;

        // Take the pieced run's list at the same place, if there is one.
        if (isset($pieced['report']['resultSets'][$index]))
        {
            $other = $pieced['report']['resultSets'][$index];
        }

        // Remember the first difference only.
        if ($first === '' && $other !== $set)
        {
            $first = 'list ' . $index . ': whole ' . json_encode($set) . ' | in pieces ' . json_encode($other);
        }
    }

    // Both ways must list exactly the same, and the kinds of fault found are noted.
    assert_same($whole['resultSets'], $pieced['report']['resultSets'], 'The check in pieces lists exactly what the file run whole lists, overall line included. First difference: ' . $first);
    g2ml_ldm_note_kinds($whole['resultSets']);

    return $whole;
}

/**
 * Note which kinds of fault a whole-file answer reported, so the last #389
 * test can insist both ways were compared on every kind the file finds.
 *
 * @param  array<int, array<int, array<string, mixed>>> $resultSets
 * @return void
 */
function g2ml_ldm_note_kinds(array $resultSets): void
{
    global $g2mlLdm;

    // Find the three lists this note is about.
    $history = g2ml_move_find($resultSets, '4. Activity history');
    $overall = g2ml_move_find($resultSets, '5. Overall');
    $erased  = g2ml_move_find($resultSets, '4. History rows still holding an erased person');

    // If the history list is there, note which kinds of fault it shows.
    if ($history !== null)
    {
        foreach (['different', 'notCopied', 'copiedButNotInThisExport', 'goneForNoKnownReason', 'cleanedByErasure', 'cleanedByCleanUp', 'deletedByCleanUp'] as $column)
        {
            if ((int) $history[0][$column] > 0)
            {
                $g2mlLdm['kinds'][$column] = true;
            }
        }

        // Note also when the history says rows were copied twice.
        if (str_contains((string) $history[0]['status'], 'copied twice'))
        {
            $g2mlLdm['kinds']['copiedTwice'] = true;
        }
    }

    // If the overall list is there, note which kinds of question it shows.
    if ($overall !== null)
    {
        foreach (['oldRowsNeitherBroughtNorListed', 'linkQuestions', 'historyQuestions'] as $column)
        {
            if ((int) $overall[0][$column] > 0)
            {
                $g2mlLdm['kinds'][$column] = true;
            }
        }
    }

    // Note when history rows still hold an erased person's address.
    if ($erased !== null && (int) $erased[0]['rows'] > 0)
    {
        $g2mlLdm['kinds']['erasedAddress'] = true;
    }
}

/**
 * The test's own connection, with the new database selected (opened the
 * first time it is asked for).
 *
 * @return mysqli
 */
function g2ml_ldm_db(): mysqli
{
    global $g2mlLdm;

    // Reuse the connection if it is already open.
    if ($g2mlLdm['conn'] instanceof mysqli)
    {
        return $g2mlLdm['conn'];
    }

    // Open the connection to the test server.
    $connection = g2ml_test_connect($g2mlLdm['socket'], $g2mlLdm['host'], $g2mlLdm['port'], '', $g2mlLdm['user'], $g2mlLdm['password']);

    // Stop if the connection could not be opened.
    if ($connection === null)
    {
        throw new RuntimeException('Could not open a second connection to the test server');
    }

    // Use the full UTF-8 character set and keep the connection for next time.
    mysqli_set_charset($connection, 'utf8mb4');
    $g2mlLdm['conn'] = $connection;

    return $connection;
}

/**
 * Run a statement, stopping loudly when the database refuses it.
 *
 * @param  string $sql
 * @return void
 */
function g2ml_ldm_exec(string $sql): void
{
    $connection = g2ml_ldm_db();
    $result     = mysqli_query($connection, $sql);

    // Stop with the database's own message when the statement fails.
    if ($result === false)
    {
        throw new RuntimeException('Query failed: ' . mysqli_error($connection) . ' — SQL: ' . $sql);
    }

    // Free the result of a statement that returns rows.
    if ($result instanceof mysqli_result)
    {
        mysqli_free_result($result);
    }
}

/**
 * Read rows.
 *
 * @param  string $sql
 * @return array<int, array<string, mixed>>
 */
function g2ml_ldm_rows(string $sql): array
{
    $connection = g2ml_ldm_db();
    $result     = mysqli_query($connection, $sql);

    // Stop with the database's own message when the query fails.
    if (!($result instanceof mysqli_result))
    {
        throw new RuntimeException('Query failed: ' . mysqli_error($connection) . ' — SQL: ' . $sql);
    }

    // Start with an empty list.
    $rows = [];

    // Read the rows one at a time until there are no more.
    while (true)
    {
        $row = mysqli_fetch_assoc($result);

        // Stop at the end of the rows.
        if (!is_array($row))
        {
            break;
        }

        // Keep the row.
        $rows[] = $row;
    }

    // Free the result.
    mysqli_free_result($result);

    return $rows;
}

/**
 * The first column of the first row, as text (null when there is no row or
 * the value is empty).
 *
 * @param  string $sql
 * @return string|null
 */
function g2ml_ldm_value(string $sql): ?string
{
    $rows = g2ml_ldm_rows($sql);

    // Give nothing when there is no row.
    if (count($rows) === 0)
    {
        return null;
    }

    // Take the first value of the first row.
    $value = reset($rows[0]);

    // Give nothing when that value is null.
    if ($value === null)
    {
        return null;
    }

    return (string) $value;
}

/**
 * Select the new database on the test's connection.
 *
 * @return void
 */
function g2ml_ldm_use_new(): void
{
    global $g2mlLdm;

    // Stop when the new database cannot be selected.
    if (mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['new']) === false)
    {
        throw new RuntimeException('Could not select the new test database');
    }
}

/**
 * Run a whole SQL file on the test's connection.
 *
 * @param  string $path
 * @return void
 */
function g2ml_ldm_run_file(string $path): void
{
    $sql = file_get_contents($path);

    // Stop when the file cannot be read.
    if (!is_string($sql))
    {
        throw new RuntimeException('Could not read ' . $path);
    }

    // Run the file's SQL.
    $result = g2ml_move_run_sql(g2ml_ldm_db(), $sql);

    // Stop with the database's message when it failed.
    if (!$result['ok'])
    {
        throw new RuntimeException(basename($path) . ': ' . $result['error']);
    }
}

/**
 * The skip reason recorded for one old row, or null.
 *
 * @param  string $legacyTable
 * @param  string $legacyKey
 * @return string|null
 */
function g2ml_ldm_reason(string $legacyTable, string $legacyKey): ?string
{
    $connection = g2ml_ldm_db();

    return g2ml_ldm_value(
        "SELECT `reason` FROM `tblLegacyImportSkipped` WHERE `legacyTable` = '"
        . mysqli_real_escape_string($connection, $legacyTable) . "' AND `legacyKey` = '"
        . mysqli_real_escape_string($connection, $legacyKey) . "'"
    );
}

/**
 * The skip reason recorded for one old account (recorded by a SHA-256 of
 * its old username).
 *
 * @param  string $oldUsername
 * @return string|null
 */
function g2ml_ldm_account_reason(string $oldUsername): ?string
{
    return g2ml_ldm_reason('tblCustomers', hash('sha256', $oldUsername));
}

/**
 * Call the redirect lookup the way g2my.link does.
 *
 * @param  string $domain
 * @param  string $code
 * @return array<string, mixed>
 */
function g2ml_ldm_lookup(string $domain, string $code): array
{
    $connection = g2ml_ldm_db();
    $statement  = mysqli_prepare($connection, 'CALL `sp_lookupShortURL`(?, ?, @d, @s, @o, @u1, @u2, @u3, @u4, @u5)');

    // Stop when the lookup cannot be prepared.
    if ($statement === false)
    {
        throw new RuntimeException('Prepare failed: ' . mysqli_error($connection));
    }

    // Hand over the domain and the short code.
    mysqli_stmt_bind_param($statement, 'ss', $domain, $code);

    // Stop when the lookup cannot be run.
    if (mysqli_stmt_execute($statement) === false)
    {
        throw new RuntimeException('Lookup failed: ' . mysqli_stmt_error($statement));
    }

    // Close the statement.
    mysqli_stmt_close($statement);

    // Read past any further results of the call, so the connection is free again.
    while (mysqli_more_results($connection))
    {
        mysqli_next_result($connection);
    }

    // Read the answer the lookup stored in its three session variables.
    $rows = g2ml_ldm_rows('SELECT @d AS `destination`, @s AS `status`, @o AS `orgHandle`');

    return $rows[0];
}

/**
 * Counts of the tables the move writes to, to compare two runs.
 *
 * @return array<string, string|null>
 */
function g2ml_ldm_counts(): array
{
    $counts = [];

    // Count the rows of each table the move writes to.
    foreach (['tblOrganisations', 'tblOrgShortDomains', 'tblUsers', 'tblUserAccountTypes', 'tblCategories', 'tblShortURLs', 'tblSettings', 'tblActivityLog', 'tblLegacyImportMap', 'tblLegacyImportSkipped'] as $table)
    {
        $counts[$table] = g2ml_ldm_value('SELECT COUNT(*) FROM `' . $table . '`');
    }

    return $counts;
}

// When the run ends, drop both test databases and close the test's own connection.
register_shutdown_function(function (): void
{
    global $g2mlLdm;

    // The runner has closed its own connection by now; use the test's own.
    if ($g2mlLdm['conn'] instanceof mysqli)
    {
        mysqli_query($g2mlLdm['conn'], 'DROP DATABASE IF EXISTS `' . $g2mlLdm['new'] . '`');
        mysqli_query($g2mlLdm['conn'], 'DROP DATABASE IF EXISTS `' . $g2mlLdm['old'] . '`');
        mysqli_close($g2mlLdm['conn']);
        $g2mlLdm['conn'] = null;
    }
});

// ============================================================================
// 1-2. Set up: an installer-made new database, the old fixture, and a little
//      made in the new site first
// ============================================================================

// Set-up: make the new database with the installer, the old one from the fixture, and a few rows in the new site first.
test('#317 set-up: the installer fills a new database, the fixture fills an old one, both with made-up names', function () use (&$g2mlLdm): void
{
    g2ml_ldm_exec('CREATE DATABASE `' . $g2mlLdm['new'] . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    g2ml_ldm_exec('CREATE DATABASE `' . $g2mlLdm['old'] . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');

    // The old tables.
    assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
    g2ml_ldm_run_file($g2mlLdm['fixture']);
    assert_same('10055', g2ml_ldm_value('SELECT COUNT(*) FROM `tblActivityLog`'), 'The fixture has 10,055 activity rows');

    // The new site, made by the installer's own functions.
    g2ml_ldm_use_new();
    $import = g2ml_test_import(g2ml_ldm_db(), $g2mlLdm['sqlDir']);
    $last   = $import['log'][count($import['log']) - 1];

    if (isset($last['error'])) // The last import step reports an error text.
    {
        $lastError = $last['error']; // Use it.
    }
    else // The step reports none.
    {
        $lastError = ''; // Empty text.
    }

    // The import must have worked; if not, name the file and the error.
    assert_true($import['ok'], $last['file'] . ': ' . $lastError);

    // Make the installer's administrator account.
    $admin = g2ml_installCreateAdmin(g2ml_ldm_db(), $g2mlLdm['admin']);
    assert_true($admin['ok'], $admin['error']);

    // Made in the new site before the move: an organisation with an old
    // organisation's handle, and a link that takes number 1 and an old
    // link's code.
    g2ml_ldm_exec("INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `tierID`) VALUES ('fx-taken', 'Made in the new site', 'free')");
    g2ml_ldm_exec("INSERT INTO `tblShortURLs` (`orgHandle`, `shortCode`, `sharedShortCode`, `destinationURL`) VALUES ('[default]', 'fx-precode', 'fx-precode', 'https://new.example.test/keep')");
    assert_same('1', g2ml_ldm_value("SELECT `urlUID` FROM `tblShortURLs` WHERE `shortCode` = 'fx-precode'"), 'The new link took number 1');

    // Keep the new site's name setting and the administrator's password hash, to compare after the move.
    $g2mlLdm['before']['siteName'] = g2ml_ldm_rows("SELECT `settingScope`, `settingValue` FROM `tblSettings` WHERE `settingID` = 'site.name' ORDER BY `settingScope`");
    $g2mlLdm['before']['adminHash'] = g2ml_ldm_value("SELECT `passwordHash` FROM `tblUsers` WHERE `username` = 'Salem874'");
});

// ============================================================================
// 2b. The old history's long values (#402): with the new columns at their old
//     sizes, both checks stop before anything is copied; migration 061 widens
//     them and then everything fits
// ============================================================================

/**
 * A second connection, used as the "old server" for the early length check
 * (it reads inside its own read-only transaction).
 *
 * @return mysqli
 */
function g2ml_ldm_old_link(): mysqli
{
    // The shared settings.
    global $g2mlLdm;

    // A fresh connection with no database selected.
    $connection = g2ml_test_connect($g2mlLdm['socket'], $g2mlLdm['host'], $g2mlLdm['port'], '', $g2mlLdm['user'], $g2mlLdm['password']);

    // It must open.
    if ($connection === null)
    {
        // Stop loudly.
        throw new RuntimeException('Could not open a connection for the old side');
    }

    // Text as the move sends it.
    mysqli_set_charset($connection, 'utf8mb4');

    return $connection;
}

test('#402 with the history columns at their old sizes, the early length check and the check before moving both stop, naming the two old columns; migration 061 makes them fit', function () use (&$g2mlLdm): void
{
    g2ml_ldm_use_new();
    // The sizes a database made before #402 has.
    g2ml_ldm_exec('ALTER TABLE `tblActivityLog` MODIFY `shortCode` VARCHAR(50) DEFAULT NULL, MODIFY `requestMethod` VARCHAR(10) DEFAULT NULL');

    // The early check, made before the copy: old values measured on the old side, sizes read on the new side.
    $old   = g2ml_ldm_old_link();
    $early = g2ml_oldSourceFitLengthsRun($old, $g2mlLdm['old'], g2ml_ldm_db());
    assert_true($early['ok'], $early['message']);
    assert_false($early['check']['ok'], 'The early check stops');
    $tooLong = [];

    // Each value that does not fit, as names and numbers only.
    foreach ($early['check']['too_long'] as $long)
    {
        $tooLong[] = $long['old'] . ' ' . $long['longest'] . '>' . $long['limit'];
    }

    // Sort the names, so the order the check found them in does not matter.
    sort($tooLong);
    assert_same(['tblActivityLog.logInitiatingMethod 16>10', 'tblActivityLog.logRequestShortCode 157>50'], $tooLong);
    assert_contains('migration 061', implode(' ', $early['check']['sentences']), 'The sentence says what to do');

    // The check before moving stops too, on the same two columns.
    $check = g2ml_move_check(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old']);
    assert_false($check['ok']);
    assert_contains('value too long', $check['error']);
    $problems = [];

    // Collect the old columns whose lengths the check before moving does not accept.
    foreach (g2ml_move_find($check['resultSets'], '4. Lengths') as $row)
    {
        if ($row['status'] !== 'ok' && $row['status'] !== 'ok (no values)')
        {
            $problems[] = $row['oldColumn'];
        }
    }

    // Sort the names, so the order does not matter.
    sort($problems);
    assert_same(['logInitiatingMethod', 'logRequestShortCode'], $problems);

    // Migration 061 widens them (run as the wizard runs it: without its USE line).
    $migration = (string) file_get_contents($g2mlLdm['sqlDir'] . '/migrations/061_activity_log_old_lengths.sql');

    // Run each statement of the migration, except its USE line.
    foreach (g2ml_test_splitSql($migration) as $statement)
    {
        if (preg_match('/^USE\b/i', $statement) === 1)
        {
            continue;
        }

        // Run the statement.
        g2ml_ldm_exec($statement);
    }

    // After the migration the widened columns must be 255 long, and the index must be there.
    assert_same('255', g2ml_ldm_value("SELECT `CHARACTER_MAXIMUM_LENGTH` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblActivityLog' AND `COLUMN_NAME` = 'shortCode'"));
    assert_same('255', g2ml_ldm_value("SELECT `CHARACTER_MAXIMUM_LENGTH` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblActivityLog' AND `COLUMN_NAME` = 'requestMethod'"));
    assert_same('1', g2ml_ldm_value("SELECT COUNT(*) FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblActivityLog' AND `INDEX_NAME` = 'IDX_log_shortcode_created' AND `COLUMN_NAME` = 'shortCode'"), 'The index on the short code is kept');

    // Run the early length check again: it must now pass.
    $after = g2ml_oldSourceFitLengthsRun($old, $g2mlLdm['old'], g2ml_ldm_db());
    assert_true($after['ok'], $after['message']);
    assert_true($after['check']['ok'], implode(' ', $after['check']['sentences']));
    mysqli_close($old);
});

// ============================================================================
// 3. The check, the move and the verification
// ============================================================================

// The check before moving must pass on the fixture and list the old columns that no script reads.
test('#317 the check before moving passes on the fixture and lists the old columns no script reads', function () use (&$g2mlLdm): void
{
    g2ml_ldm_use_new();
    $check = g2ml_move_check(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old']);

    // The check must have passed.
    assert_true($check['ok'], $check['error']);
    assert_true(g2ml_move_find($check['resultSets'], '=== DRY RUN PASSED') !== null, 'The check says it passed');

    // The unread columns must be listed, and be exactly these three.
    $unread = g2ml_move_find($check['resultSets'], '2. Old columns the move does not read');
    assert_true($unread !== null, 'The unread columns are listed');
    $names = array_map(function (array $row): string
    {
        return $row['oldTable'] . '.' . $row['oldColumn'];
    }, $unread);
    sort($names);
    assert_same(['tblCustomers.custPassword', 'tblCustomers.custUID', 'tblSettings.settingsUID'], $names);

    // Every column the move reads must be there, in the right shape.
    $shape = g2ml_move_find($check['resultSets'], '2. Old shape');
    assert_same(81, count($shape), 'Every column the move reads is checked');

    // Each one must be reported ok.
    foreach ($shape as $row)
    {
        assert_same('ok', $row['status'], $row['oldTable'] . '.' . $row['oldColumn']);
    }

    $expect = g2ml_move_find($check['resultSets'], '5. Expect');
    $byCheck = array_column($expect, 'found', 'check');
    assert_same('1', (string) $byCheck['Old organisations whose handle the new site already uses'], 'The check foresees the handle clash');
    assert_same('1', (string) $byCheck['Old [default] organisation (joins the new [default], with its accounts, categories and links)'], 'and that the old [default] joins the new one, not a clash (#403)');
    assert_same('1', (string) $byCheck['Old links whose number the new site already uses (they get a new number)'], 'and the number clash');
    assert_same('2', (string) $byCheck['Old accounts whose username or email the new site already uses'], 'and the two account clashes');
    // D-140: links 103 and 114 (fx-acme has an administrator); 104, 105, 106, 107, 111 and 113 have none.
    assert_same('2', (string) $byCheck['Old links of an organisation with an administrator (that administrator will own them)']);
    assert_same('6', (string) $byCheck['Old links of an organisation with no administrator (their owner is the account named with --links-owner, or nobody)']);
});

// The move must run its files in the documented order and copy the history in two batches.
test('#317 the move runs in the documented order and copies the history in two batches', function () use (&$g2mlLdm): void
{
    g2ml_ldm_use_new();
    $moved = g2ml_move_move(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], 'Salem874');

    // The move must have worked, and used two batches.
    assert_true($moved['ok'], $moved['error']);
    assert_same(2, $moved['batches'], '10,055 rows in batches of 10,000');

    // The files run must be exactly these, in this order.
    $files = array_column($moved['results'], 'file');
    assert_same(
        ['dry_run.sql', 'migrations/000_prepare_old_data_move.sql', 'migrations/001_migrate_organisations.sql', 'migrations/002_migrate_users.sql',
         'migrations/003_migrate_categories.sql', 'migrations/004_migrate_shorturls.sql', 'migrations/006_migrate_settings.sql',
         'migrations/008_migrate_account_types.sql', 'migrations/007_migrate_activity_log.sql', 'migrations/007_migrate_activity_log.sql'],
        $files
    );
});

test('#317 the verification lists every old row left behind, says NEEDS YOUR DECISION for live links that do not work, and PASS once accepted', function () use (&$g2mlLdm): void
{
    g2ml_ldm_use_new();
    $undecided = g2ml_ldm_verify();
    assert_false($undecided['ok'], 'Old links that worked and do not work here need a decision');
    assert_true($undecided['needsDecision']);
    $overall = g2ml_move_find($undecided['resultSets'], '5. Overall');
    assert_same('NEEDS YOUR DECISION', $overall[0]['result']);
    // 107 (organisation left behind), 110 (code taken), 111 (duplicate) and
    // 106 (left off g2my.link); 108 and 109 never worked, so they do not count.
    assert_same('4', (string) $overall[0]['itemsNeedingDecision']);

    // With the decision accepted for the links, the verification must pass.
    $verify = g2ml_ldm_verify(true);
    assert_true($verify['ok'], $verify['error']);
    assert_same('PASS (accepted)', g2ml_move_find($verify['resultSets'], '5. Overall')[0]['result']);

    // In every count, no old row may be neither brought across nor listed.
    foreach (g2ml_move_find($verify['resultSets'], '1. Counts') as $row)
    {
        assert_same('0', (string) $row['neither'], $row['what'] . ': every old row is brought across or listed');
        assert_same('PASS', $row['status'], $row['what']);
    }

    // The old links left behind must be exactly these five.
    $links = g2ml_move_find($verify['resultSets'], '2. Short links left behind');
    assert_same(['107', '108', '109', '110', '111'], array_map('strval', array_column($links, 'oldNumber')));

    // Old link 1 must be listed as having a new number.
    $renumbered = g2ml_move_find($verify['resultSets'], '3e. Links with a new number');
    assert_same(1, count($renumbered), 'Old link 1 came with a new number');
    assert_same('1', (string) $renumbered[0]['oldNumber']);

    // Six old accounts must be listed as left behind.
    $accounts = g2ml_move_find($verify['resultSets'], '2. Accounts left behind');
    assert_same(6, count($accounts), 'Six old accounts are listed, with their old details');

    // The activity history must pass, with all 10,055 rows copied.
    $activity = g2ml_move_find($verify['resultSets'], '4. Activity history');
    assert_same('PASS', $activity[0]['status']);
    assert_same('10055', (string) $activity[0]['copiedRows']);

    // One link must be listed as left off g2my.link, held by the default organisation.
    $leftOff = g2ml_move_find($verify['resultSets'], '3c. Links left off g2my.link');
    assert_same(1, count($leftOff), 'One link is left off g2my.link');
    assert_same('fx-gamma', $leftOff[0]['organisation']);
    assert_same('[default]', $leftOff[0]['heldByOrganisation']);

    // #403: the old [default] counts as brought across, and is listed with what came with it.
    $counts = [];

    // Collect each count as old rows, brought across and left behind.
    foreach (g2ml_move_find($verify['resultSets'], '1. Counts') as $row)
    {
        $counts[$row['what']] = $row['oldRows'] . '/' . $row['broughtAcross'] . '/' . $row['leftBehind'];
    }

    // Check the counts for organisations and their web addresses, and the joined old default organisation.
    assert_same('6/5/1', $counts['Organisations'], 'Six old organisations: five brought (the old [default] joined), one left behind');
    assert_same('3/2/1', $counts['Organisation short web addresses'], 'The old [default]\'s address is brought; fx-gamma\'s is taken');
    $joined = g2ml_move_find($verify['resultSets'], '3f. Old organisation joined to the new [default]');
    assert_same(1, count($joined), 'The joined organisation is listed');
    assert_same('[default]', $joined[0]['oldHandle']);
    assert_same('[default]', $joined[0]['joinedTo']);
    assert_same('1', (string) $joined[0]['accountsBrought']);
    assert_same('1', (string) $joined[0]['categoriesBrought']);
    assert_same('1', (string) $joined[0]['linksBrought']);
    assert_same('now an address of [default]', $joined[0]['shortWebAddress']);

    // The new [default]'s own details are not reported as "changed from the old row".
    $differ = g2ml_move_find($verify['resultSets'], '3a. Other rows that now differ');

    // An empty section comes back as null.
    if ($differ === null)
    {
        $differ = [];
    }

    // The joined default organisation must not be listed as changed.
    foreach ($differ as $row)
    {
        assert_false($row['what'] === 'Organisation' && $row['oldKey'] === '[default]', 'The joined organisation is not compared');
    }
});

// ============================================================================
// 4. What arrived
// ============================================================================

// A clash on an organisation handle must be listed and not merged, and the short domains must come across verified.
test('#317 organisations: a clash is listed, not merged; short domains come across verified', function () use (&$g2mlLdm): void
{
    g2ml_ldm_use_new();

    // Check the clash reason, the untouched new organisation, the name and plan of the moved ones, and the short domains.
    assert_same('handle-taken', g2ml_ldm_reason('tblCustomerOrg', 'fx-taken'));
    assert_same('Made in the new site', g2ml_ldm_value("SELECT `orgName` FROM `tblOrganisations` WHERE `orgHandle` = 'fx-taken'"), 'The new organisation is untouched');
    assert_same('fx-noname', g2ml_ldm_value("SELECT `orgName` FROM `tblOrganisations` WHERE `orgHandle` = 'fx-noname'"), 'An empty name becomes the handle');
    assert_same('free', g2ml_ldm_value("SELECT `tierID` FROM `tblOrganisations` WHERE `orgHandle` = 'fx-acme'"));
    assert_same('verified', g2ml_ldm_value("SELECT `verificationStatus` FROM `tblOrgShortDomains` WHERE `shortDomain` = 'acme.example.test' AND `orgHandle` = 'fx-acme'"));
    assert_same('domain-taken', g2ml_ldm_reason('tblCustomerOrg:shortURLDomain', 'fx-gamma'));
    assert_same('[default]', g2ml_ldm_value("SELECT `orgHandle` FROM `tblOrgShortDomains` WHERE `shortDomain` = 'g2my.link'"), 'g2my.link still belongs to [default]');

    // #403, D-138: the old [default] joins the new one, which is not changed.
    assert_same(null, g2ml_ldm_reason('tblCustomerOrg', '[default]'), 'The old [default] is not left behind');
    assert_same('[default]', g2ml_ldm_value("SELECT `newKey` FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblCustomerOrg' AND `legacyKey` = '[default]'"), 'It is recorded as joined to the new [default]');
    assert_same('1', g2ml_ldm_value("SELECT COUNT(*) FROM `tblOrganisations` WHERE `orgHandle` = '[default]'"), 'There is still one [default]');
    $default = g2ml_ldm_rows("SELECT `orgName`, `orgURL`, `orgFallbackURL`, `orgNotes` FROM `tblOrganisations` WHERE `orgHandle` = '[default]'")[0];
    assert_true($default['orgName'] !== 'Old Default (fixture)', 'The new [default] keeps its own name');
    assert_true($default['orgFallbackURL'] !== 'https://old-default.example.test/missing', 'and its own fallback address');
    assert_false(str_contains((string) $default['orgNotes'], 'Old default note'), 'and its own notes');
    $address = g2ml_ldm_rows("SELECT `orgHandle`, `isDefault`, `isActive`, `verificationStatus` FROM `tblOrgShortDomains` WHERE `shortDomain` = 'old-default.example.test'");
    assert_same(1, count($address), 'The old [default]\'s short web address came across');
    assert_same('[default]', $address[0]['orgHandle'], 'as an address of the new [default]');
    assert_same('0', (string) $address[0]['isDefault'], 'an extra one: g2my.link stays its main address');
    assert_same('1', (string) $address[0]['isActive']);
    assert_same('verified', $address[0]['verificationStatus']);
    assert_same('1', g2ml_ldm_value("SELECT `isDefault` FROM `tblOrgShortDomains` WHERE `shortDomain` = 'g2my.link'"));
});

// The installer's administrator must never be merged with an old account.
test('#317 accounts: the installer\'s administrator is never merged with an old account', function () use (&$g2mlLdm): void
{
    g2ml_ldm_use_new();

    // The administrator's account must still be the only one with that e-mail address, with its own name, role and password.
    $admin = g2ml_ldm_rows("SELECT `userUID`, `username`, `email`, `role`, `passwordHash` FROM `tblUsers` WHERE `email` = 'owner@example.test'");
    assert_same(1, count($admin), 'One account has the owner\'s email');
    assert_same('Salem874', $admin[0]['username'], 'Its username is unchanged');
    assert_same('GlobalAdmin', $admin[0]['role']);
    assert_same($g2mlLdm['before']['adminHash'], $admin[0]['passwordHash'], 'Its password is unchanged');

    // Each old account that was not brought across must have the right reason recorded.
    assert_same('email-taken', g2ml_ldm_account_reason('fx_owner_old'));
    assert_contains('number ' . $admin[0]['userUID'], (string) g2ml_ldm_value("SELECT `detail` FROM `tblLegacyImportSkipped` WHERE `reason` = 'email-taken'"), 'The detail names the account it clashed with');
    assert_same('username-taken', g2ml_ldm_account_reason('salem874'));
    assert_same('org-not-moved', g2ml_ldm_account_reason('fx_taken_user'));
    assert_same('no-email', g2ml_ldm_account_reason('fx_no_email'));
    assert_same('no-username', g2ml_ldm_account_reason(''));
    assert_same('duplicate-in-old', g2ml_ldm_account_reason('fx_zed'));
    assert_same(null, g2ml_ldm_account_reason('FX_ZED'), 'The one that sorts first comes across');

    // No old user name may be kept in the record table.
    assert_same('0', g2ml_ldm_value("SELECT COUNT(*) FROM `tblLegacyImportMap` WHERE `legacyKey` LIKE '%fx\\_%'"), 'No old username is kept in the record table');
});

// Passwords must be reset, and roles and account types must be right.
test('#317 accounts: passwords must be reset, roles and account types are right', function () use (&$g2mlLdm): void
{
    g2ml_ldm_use_new();

    // Read every account that came across, with its account type.
    $moved = g2ml_ldm_rows("SELECT `u`.`username`, `u`.`orgHandle`, `u`.`role`, `u`.`passwordHash`, `u`.`forcePasswordReset`, `u`.`emailVerified`, `a`.`accountTypeID`, `a`.`orgHandle` AS `typeOrg`
                            FROM `tblUsers` `u`
                            INNER JOIN `tblLegacyImportMap` `m` ON `m`.`legacyTable` = 'tblCustomers' AND `m`.`newKey` = CAST(`u`.`userUID` AS CHAR)
                            LEFT JOIN `tblUserAccountTypes` `a` ON `a`.`userUID` = `u`.`userUID`
                            ORDER BY `u`.`username`");
    assert_same(8, count($moved), 'Eight old accounts came across, each with one account type');

    // Index the accounts by user name.
    $byName = [];

    // Every account must be made to reset its password, be marked verified, have an unusable password and a type in its own organisation.
    foreach ($moved as $row)
    {
        $byName[$row['username']] = $row;
        assert_same('1', (string) $row['forcePasswordReset'], $row['username'] . ' must reset the password');
        assert_same('1', (string) $row['emailVerified']);
        assert_false(password_verify('fixture-not-a-password', (string) $row['passwordHash']), 'The old plain-text password does not work');
        assert_same($row['orgHandle'], $row['typeOrg'], 'The account type is in the account\'s organisation');
    }

    assert_same('Admin', $byName['fx_acme_admin']['role']);
    assert_same('admin', $byName['fx_acme_admin']['accountTypeID']);
    assert_same('User', $byName['fx_acme_staff']['role']);
    assert_same('user', $byName['fx_acme_staff']['accountTypeID']);
    assert_same('[default]', $byName['fx_solo']['orgHandle'], 'An account with no organisation goes into [default]');
    $names = array_keys($byName);
    sort($names, SORT_STRING);
    assert_same(['FX_ZED', 'fx_acme_admin', 'fx_acme_staff', 'fx_beta_only', 'fx_def_admin', 'fx_gamma_one', 'fx_gamma_two', 'fx_solo'], $names);
    // #403: the old [default]'s administrator joins the new [default] as an ordinary account.
    assert_same('[default]', $byName['fx_def_admin']['orgHandle']);
    assert_same('User', $byName['fx_def_admin']['role'], 'Never an administrator of the new [default]');
    assert_same('user', $byName['fx_def_admin']['accountTypeID']);
});

// Links must have the right owners and codes, and nothing may be overwritten.
test('#317 links: owners, codes, and nothing overwritten', function () use (&$g2mlLdm): void
{
    g2ml_ldm_use_new();

    // Index the links by their number.
    $links = [];

    // Read every link with its owner.
    foreach (g2ml_ldm_rows("SELECT `s`.`urlUID`, `s`.`orgHandle`, `s`.`shortCode`, `s`.`sharedShortCode`, `s`.`destinationURL`, `s`.`destinationType`, `s`.`redirectAlias`, `s`.`createdVia`, `s`.`categoryID`, `u`.`username` AS `owner`
                            FROM `tblShortURLs` `s` LEFT JOIN `tblUsers` `u` ON `u`.`userUID` = `s`.`createdByUserUID`") as $row)
    {
        $links[(string) $row['urlUID']] = $row;
    }

    // Eleven old links must have come across, besides the one made in the new site.
    assert_same(11, count($links) - 1, 'Eleven old links came across (plus the one made in the new site)');

    // Owners (the rule in migration 004).
    assert_same('Salem874', $links['101']['owner'], 'A link with no organisation goes to the named account');
    assert_same('fx_acme_admin', $links['103']['owner'], 'An organisation link goes to its old administrator');
    assert_same('fx_acme_admin', $links['114']['owner']);
    // D-140: an organisation with no administrator leaves its links to the named account.
    assert_same('Salem874', $links['104']['owner'], 'One old account that is not the administrator: the named account');
    assert_same('Salem874', $links['105']['owner'], 'Two old accounts and no administrator: the named account');
    assert_same('Salem874', $links['113']['owner'], 'No old accounts: the named account');
    // #403, D-138, D-028: a link of the old [default] joins the new [default] and goes to the named account.
    assert_same('[default]', $links['99']['orgHandle']);
    assert_same('Salem874', $links['99']['owner'], 'A link of the old [default] goes to the named account, not its old administrator');
    assert_same('fx-def1', $links['99']['sharedShortCode'], 'and it is on g2my.link');
    assert_same('fx-cat-def', $links['99']['categoryID'], 'with its category');
    assert_same('[default]', g2ml_ldm_value("SELECT `orgHandle` FROM `tblCategories` WHERE `categoryID` = 'fx-cat-def'"), 'which came into the new [default] too');

    // g2my.link codes (D-003, the rule of migration 044).
    assert_same('fx-home', $links['101']['sharedShortCode']);
    assert_same(null, $links['103']['sharedShortCode'], 'An organisation with its own verified domain keeps its codes there');
    assert_same('fx-beta1', $links['104']['sharedShortCode']);
    assert_same(null, $links['106']['sharedShortCode'], 'fx-gamma\'s fx-home clashes with [default]\'s, so it is left off');

    // Kinds, categories, marks.
    assert_same('alias', $links['102']['destinationType']);
    assert_same('fx-home', $links['102']['redirectAlias']);
    assert_same(null, $links['102']['destinationURL'], 'An empty old destination of an alias is empty');
    assert_same('fx-cat-news', $links['103']['categoryID']);
    assert_same('import', $links['101']['createdVia']);

    // Nothing overwritten.
    assert_same('https://new.example.test/keep', $links['1']['destinationURL'], 'The link made in the new site keeps its destination');
    assert_same('fx-precode', $links['1']['shortCode'], 'and its code');
    assert_same(null, g2ml_ldm_reason('tblShortURLs', '1'), 'An old link whose number is taken is still brought');
    $renumbered = g2ml_ldm_rows("SELECT `urlUID`, `destinationURL` FROM `tblShortURLs` WHERE `shortCode` = 'fx-idclash'");
    assert_same(1, count($renumbered));
    assert_true((int) $renumbered[0]['urlUID'] > 114, 'with a new number');
    assert_same('https://example.test/idclash', $renumbered[0]['destinationURL']);
    assert_same('https://example.test/idclash', g2ml_ldm_lookup('g2my.link', 'fx-idclash')['destination'], 'and it redirects');
    assert_same('code-taken', g2ml_ldm_reason('tblShortURLs', '110'));
    assert_same('org-not-moved', g2ml_ldm_reason('tblShortURLs', '107'));
    assert_same('no-destination', g2ml_ldm_reason('tblShortURLs', '108'));
    assert_same('no-code', g2ml_ldm_reason('tblShortURLs', '109'));
    assert_same('duplicate-in-old', g2ml_ldm_reason('tblShortURLs', '111'));

    // Zero dates, UTM values and flags.
    $zero = g2ml_ldm_rows("SELECT `createdAt`, `startDate`, `updatedAt` FROM `tblShortURLs` WHERE `urlUID` = 112")[0];
    assert_true(substr((string) $zero['createdAt'], 0, 4) >= '2026', 'A zero added date becomes the time of the move');
    assert_same(null, $zero['startDate'], 'A zero start date becomes empty');
    $utm = g2ml_ldm_rows("SELECT `utmSource`, `utmContent`, `validateDestination`, `allowLinksPage`, `endDate` FROM `tblShortURLs` WHERE `urlUID` = 114")[0];
    assert_same('fxsrc', $utm['utmSource']);
    assert_same('fxcont', $utm['utmContent']);
    assert_same('0', (string) $utm['validateDestination']);
    assert_same('1', (string) $utm['allowLinksPage']);
    assert_same('2099-12-31 23:59:59', $utm['endDate']);

    // "My Links" (web/Go2My.Link/_admin/public_html/pages/links/index.php
    // lists the links whose createdByUserUID is the signed-in account).
    $mine = g2ml_ldm_rows("SELECT `s`.`shortCode` FROM `tblShortURLs` `s` INNER JOIN `tblUsers` `u` ON `u`.`userUID` = `s`.`createdByUserUID`
                           WHERE `u`.`username` = 'fx_acme_admin' ORDER BY `s`.`shortCode`");
    assert_same(['fx-acme1', 'fx-acme2'], array_column($mine, 'shortCode'), 'The old administrator sees the organisation\'s links in My Links');
});

// A moved link must redirect: on g2my.link, as an alias, and on an organisation's own domain.
test('#317 a moved link redirects: g2my.link, an alias, and an organisation\'s own domain', function () use (&$g2mlLdm): void
{
    g2ml_ldm_use_new();

    // Look up the home link, which belongs to the default organisation.
    $home = g2ml_ldm_lookup('g2my.link', 'fx-home');
    assert_same('success', $home['status']);
    assert_same('https://example.test/home', $home['destination'], 'g2my.link/fx-home is [default]\'s link, not fx-gamma\'s');
    assert_same('[default]', $home['orgHandle']);

    // Look up the alias, which follows the home link.
    $alias = g2ml_ldm_lookup('g2my.link', 'fx-alias');
    assert_same('success', $alias['status']);
    assert_same('https://example.test/home', $alias['destination'], 'The alias follows to fx-home');

    // Look up a link of an organisation on g2my.link.
    $beta = g2ml_ldm_lookup('g2my.link', 'fx-beta1');
    assert_same('success', $beta['status']);
    assert_same('fx-beta', $beta['orgHandle'], 'An organisation\'s g2my.link link is counted for the organisation');

    // Look up a link on the organisation's own domain.
    $acme = g2ml_ldm_lookup('acme.example.test', 'fx-acme1');
    assert_same('success', $acme['status']);
    assert_same('https://acme.example.test/1', $acme['destination'], 'The organisation\'s own domain works straight away');

    // The same link must not open on g2my.link.
    $notShared = g2ml_ldm_lookup('g2my.link', 'fx-acme1');
    assert_same('not_found', $notShared['status'], 'A link on an organisation\'s own domain does not open on g2my.link');

    // The link made in the new site must still go where it did.
    $kept = g2ml_ldm_lookup('g2my.link', 'fx-precode');
    assert_same('https://new.example.test/keep', $kept['destination'], 'The new site\'s own link still goes where it did');

    // #403: a link of the old [default] works on g2my.link and on the old service's own address.
    $joined = g2ml_ldm_lookup('g2my.link', 'fx-def1');
    assert_same('success', $joined['status']);
    assert_same('https://example.test/default-one', $joined['destination']);
    $oldAddress = g2ml_ldm_lookup('old-default.example.test', 'fx-def1');
    assert_same('success', $oldAddress['status'], 'The old service\'s address answers for the new [default]');
    assert_same('[default]', $oldAddress['orgHandle']);
});

// The new settings must always win over the old ones.
test('#317 settings: the new ones always win', function () use (&$g2mlLdm): void
{
    g2ml_ldm_use_new();

    // The site name must be unchanged, and each old setting that was not brought across must have the right reason.
    assert_same($g2mlLdm['before']['siteName'], g2ml_ldm_rows("SELECT `settingScope`, `settingValue` FROM `tblSettings` WHERE `settingID` = 'site.name' ORDER BY `settingScope`"), 'site.name is exactly as it was');
    assert_same('setting-exists', g2ml_ldm_reason('tblSettingsDictionary', 'site.name'));
    assert_same('setting-exists', g2ml_ldm_reason('tblSettings', 'site.name|System|'));
    assert_same('user-scope', g2ml_ldm_reason('tblSettings', 'fx.user_pref|User|7'));
    assert_same('org-not-moved', g2ml_ldm_reason('tblSettings', 'fx.org_taken|Organisation|fx-taken'));

    // Check the old-only setting that was brought across: both its values, and the old group in the description.
    $only = g2ml_ldm_rows("SELECT `settingScope`, `settingScopeRef`, `settingValue`, `settingDescription` FROM `tblSettings` WHERE `settingID` = 'fx.legacy_only' ORDER BY `settingScope`");
    assert_same(2, count($only));
    assert_same('Default', $only[0]['settingScope']);
    assert_same('old-default', $only[0]['settingValue']);
    assert_same('System', $only[1]['settingScope']);
    assert_same(null, $only[1]['settingScopeRef'], 'A System value has no reference, like every other System row');
    assert_same('old-value', $only[1]['settingValue']);
    assert_contains('fxgroup', (string) $only[1]['settingDescription'], 'The old group is kept in the description');

    // The organisation setting must have come across with its organisation.
    assert_same('fx-acme', g2ml_ldm_value("SELECT `settingScopeRef` FROM `tblSettings` WHERE `settingID` = 'fx.org_pref' AND `settingScope` = 'Organisation'"));
});

// The activity history must come across with every row, key, address and browser detail exactly as it was.
test('#317 activity history: every row, with old keys, IP addresses and browser details exactly as they were (D-018)', function () use (&$g2mlLdm): void
{
    g2ml_ldm_use_new();

    // All 10,055 rows must be there.
    assert_same('10055', g2ml_ldm_value("SELECT COUNT(*) FROM `tblActivityLog` WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') IS NOT NULL"));

    // Collect the copied rows by their old number.
    $rows = [];

    // Read every copied row and decode its extra data.
    foreach (g2ml_ldm_rows("SELECT * FROM `tblActivityLog` WHERE CAST(JSON_UNQUOTE(JSON_EXTRACT(`logData`, '$.legacy_logUID')) AS UNSIGNED) IN (1, 2, 3, 4, 5, 11050)") as $row)
    {
        $data = json_decode((string) $row['logData'], true);
        $rows[(string) $data['legacy_logUID']] = ['row' => $row, 'data' => $data];
    }

    // The first row was complete: it must be copied exactly, with nothing replaced.
    $first = $rows['1'];
    assert_same('198.51.100.7', $first['row']['ipAddress'], 'The IP address is copied as it was');
    assert_same('Mozilla/5.0 (fixture)', $first['row']['requestUserAgent'], 'and the browser details');
    assert_same('https://referrer.example.test/page', $first['row']['requestReferer']);
    assert_same('fx-old-secret-key-0001', $first['data']['custAPIKey'], 'and the old secret key');
    assert_same('42', $first['data']['logLicenseID']);
    assert_same('2024-05-06 07:08:09', $first['row']['createdAt']);
    assert_same(null, $first['data']['legacyReplaced'], 'Nothing was replaced in a complete row');

    // The second row was empty: it must have the stand-in values, and each stand-in must be listed.
    $empty = $rows['2'];
    assert_same('unknown', $empty['row']['logAction']);
    assert_same(null, $empty['row']['logStatus'], 'An empty outcome stays empty');
    assert_same('0.0.0.0', $empty['row']['ipAddress']);
    assert_same('1970-01-01 00:00:00', $empty['row']['createdAt']);
    assert_same('logAction,logReqIP,activityStart', $empty['data']['legacyReplaced'], 'Each stand-in is listed');
    assert_same(null, $empty['data']['legacyActivityStart']);

    // A zero date must be kept in the extra data, and an IPv6 address must be copied as it was.
    assert_same('0000-00-00 00:00:00', $rows['3']['data']['legacyActivityStart'], 'A zero date is kept in logData');
    assert_same('2001:db8::1', $rows['3']['row']['ipAddress'], 'An IPv6 address is copied as it was');

    // An empty old key must stay empty, long values must arrive whole, and awkward characters must arrive unchanged.
    assert_same('', $rows['4']['data']['custAPIKey'], 'An empty old key stays an empty key');
    assert_same(str_repeat('fx-long-code-', 12) . 'x', $rows['4']['row']['shortCode'], 'A 157-character old "short code" arrives whole (#402)');
    assert_same('FIXTURE-METHOD16', $rows['4']['row']['requestMethod'], 'and a 16-character method (#402)');
    assert_same('404', $rows['4']['data']['errorCode']);
    assert_same('Fehler "ü" \\ backslash, comma, | bar', $rows['4']['data']['errorDebug'], 'Awkward characters arrive unchanged');

    // A long browser string must not be cut short, and the made-up clicks must be there with their keys.
    assert_same(473, strlen((string) $rows['5']['row']['requestUserAgent']), 'A long browser string is not cut short');
    assert_same('fx-key-10050', $rows['11050']['data']['custAPIKey']);

    // The new rows follow the old order.
    assert_same('0', g2ml_ldm_value("SELECT COUNT(*) FROM `tblActivityLog` `a` INNER JOIN `tblActivityLog` `b` ON `b`.`logUID` > `a`.`logUID`
                                     WHERE CAST(JSON_UNQUOTE(JSON_EXTRACT(`b`.`logData`, '$.legacy_logUID')) AS UNSIGNED) < CAST(JSON_UNQUOTE(JSON_EXTRACT(`a`.`logData`, '$.legacy_logUID')) AS UNSIGNED)
                                       AND CAST(JSON_UNQUOTE(JSON_EXTRACT(`a`.`logData`, '$.legacy_logUID')) AS UNSIGNED) <= 5"), 'Copied in the old order');
});

// The four old history columns must arrive exactly in the extra data, with empty ones staying empty.
test('#317 L2 history: the four old columns toolVerBuildTime, logReqIPHex, logReqData and requestLastUpdate arrive exactly in logData, empty ones stay empty, and running again adds nothing', function () use (&$g2mlLdm): void
{
    g2ml_ldm_use_new();

    // A helper that reads the extra data of every copied row, indexed by the old number.
    $read = function (): array
    {
        $rows = [];

        // Decode the extra data of each row.
        foreach (g2ml_ldm_rows("SELECT `logData` FROM `tblActivityLog` WHERE CAST(JSON_UNQUOTE(JSON_EXTRACT(`logData`, '$.legacy_logUID')) AS UNSIGNED) IN (1, 2, 3, 4, 5, 11050)") as $row)
        {
            $data = json_decode((string) $row['logData'], true);
            $rows[(string) $data['legacy_logUID']] = $data;
        }

        return $rows;
    };

    // Read the copied rows now.
    $rows = $read();

    // Row 1: all four filled in. Each is the old text, nothing else.
    assert_same('2023-05-06 07:08:09', $rows['1']['toolVerBuildTime']);
    assert_same('C6336407', $rows['1']['logReqIPHex']);
    assert_same("Accept: text/html\nAccept-Language: en-GB", $rows['1']['logReqData']);
    assert_same('2024-05-06 07:08:10', $rows['1']['requestLastUpdate']);

    // Row 2: all four are NULL in the old row. Each key is there and is a JSON null (like every other copied value).
    foreach (['toolVerBuildTime', 'logReqIPHex', 'logReqData', 'requestLastUpdate'] as $key)
    {
        assert_true(array_key_exists($key, $rows['2']), $key . ' is in logData of an old row that had nothing');
        assert_same(null, $rows['2'][$key], $key . ' stays empty (NULL), it is not turned into text');
        assert_same(null, $rows['11050'][$key], $key . ' stays empty on the made-up clicks');
    }

    // Row 3: a zero time is kept as the old text; an empty time stays empty.
    assert_same('0000-00-00 00:00:00', $rows['3']['requestLastUpdate']);
    assert_same(null, $rows['3']['toolVerBuildTime']);

    // Row 4: awkward characters are not changed; an empty text is not NULL.
    assert_same('', $rows['4']['logReqIPHex']);
    assert_same("Line \"one\"\nLine two \\ backslash, ü, € | bar", $rows['4']['logReqData']);
    assert_same('2024-05-07 00:00:01', $rows['4']['requestLastUpdate']);

    // Row 5: empty text stays empty text.
    assert_same('', $rows['5']['logReqIPHex']);
    assert_same('', $rows['5']['logReqData']);

    // The strings are stored as JSON text values, never as numbers or nested data.
    assert_same('STRING', strtoupper((string) g2ml_ldm_value("SELECT JSON_TYPE(JSON_EXTRACT(`logData`, '$.logReqIPHex')) FROM `tblActivityLog` WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = 1")));

    // The verification compares all four and passes.
    $verify = g2ml_ldm_verify(true, true);
    assert_true($verify['ok'], $verify['error']);
    $activity = g2ml_move_find($verify['resultSets'], '4. Activity history');
    assert_same('0', (string) $activity[0]['different']);

    // Running the move again: no row is added and no value changes.
    $before = g2ml_ldm_rows("SELECT `logUID`, `logData` FROM `tblActivityLog` WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') IS NOT NULL ORDER BY `logUID`");
    $moved  = g2ml_move_move(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], 'Salem874');
    assert_true($moved['ok'], $moved['error']);
    assert_same($before, g2ml_ldm_rows("SELECT `logUID`, `logData` FROM `tblActivityLog` WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') IS NOT NULL ORDER BY `logUID`"), 'Nothing is added or changed on a second run');
});

// When one of the four copied values has changed, the verification must name it.
test('#317 L2 the verification names each of the four copied values when one has changed', function () use (&$g2mlLdm): void
{
    g2ml_ldm_use_new();
    $saved = (string) g2ml_ldm_value("SELECT CAST(`logData` AS CHAR) FROM `tblActivityLog` WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = 1");

    // Put the row's logData back exactly as it was (the text goes in as data, so it works on MySQL and MariaDB).
    $restore = function () use ($saved): void
    {
        $statement = mysqli_prepare(g2ml_ldm_db(), "UPDATE `tblActivityLog` SET `logData` = ? WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = 1");
        mysqli_stmt_bind_param($statement, 's', $saved);
        mysqli_stmt_execute($statement);
        mysqli_stmt_close($statement);
    };

    // For each of the four values in turn, change it in one row, check the verification names it, and put it back.
    try
    {
        foreach (['toolVerBuildTime', 'logReqIPHex', 'logReqData', 'requestLastUpdate'] as $key)
        {
            g2ml_ldm_exec("UPDATE `tblActivityLog` SET `logData` = JSON_SET(`logData`, '$." . $key . "', 'changed') WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = 1");
            $verify = g2ml_ldm_verify(true, true);
            assert_false($verify['ok'], 'A changed ' . $key . ' makes the verification fail');
            $listed = g2ml_move_find($verify['resultSets'], '4. History rows that differ');
            assert_same('1', (string) $listed[0]['oldNumber']);
            assert_same('DIFFERENT', $listed[0][$key], $key . ' is the column named as different');
            $restore();
        }

        // A value that is missing altogether (a history copied before these columns were added) is a difference too.
        g2ml_ldm_exec("UPDATE `tblActivityLog` SET `logData` = JSON_REMOVE(`logData`, '$.logReqData') WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = 1");
        $verify = g2ml_ldm_verify(true, true);
        assert_false($verify['ok'], 'A missing logReqData makes the verification fail');
    }
    finally
    {
        $restore();
    }

    // Once everything is put back, the verification must pass again.
    $verify = g2ml_ldm_verify(true, true);
    assert_true($verify['ok'], 'Put back as it was: ' . $verify['error']);
});

// The check must count old request data that holds password-like words, show only the number, and stop until the owner accepts it.
test('#317 L2 the check counts old request data holding password-like words, shows only the number, and stops until the owner accepts it', function () use (&$g2mlLdm): void
{
    $secretText = 'invented-secret-value-93711';

    // Run the check on the clean fixture: it must pass and count none.
    g2ml_ldm_use_new();
    $none = g2ml_move_check(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old']);
    assert_true($none['ok'], $none['error']);
    $line = g2ml_move_find($none['resultSets'], '5. Old request data with password-like words');
    assert_same('0', (string) $line[0]['oldRowsWithPasswordLikeWords'], 'The fixture has none');
    assert_same('ok: none found', $line[0]['status']);

    // Plant password-like words in three old rows, with a made-up value.
    assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
    $statement = mysqli_prepare(g2ml_ldm_db(), 'UPDATE `tblActivityLog` SET `logReqData` = ? WHERE `logUID` = ?');
    $text = 'x=1&PassWord=' . $secretText;
    $uid  = 4;
    mysqli_stmt_bind_param($statement, 'si', $text, $uid);
    mysqli_stmt_execute($statement);
    $text = 'api_KEY: ' . $secretText;
    $uid  = 5;
    mysqli_stmt_execute($statement);
    $text = 'Authorization: Bearer ' . $secretText . ' (a TOKEN)';
    $uid  = 2;
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);

    // The check must now stop and show only the count, never the values.
    try
    {
        g2ml_ldm_use_new();
        $stopped = g2ml_move_check(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old']);
        assert_false($stopped['ok'], 'The check stops until it is accepted');
        assert_contains('STOP: old request data holds password-like words', $stopped['error']);
        $line = g2ml_move_find($stopped['resultSets'], '5. Old request data with password-like words');
        assert_same('3', (string) $line[0]['oldRowsWithPasswordLikeWords'], 'Capitals do not matter, and each row is counted once');
        assert_contains('PROBLEM', (string) $line[0]['status']);
        assert_false(str_contains(json_encode($stopped), $secretText), 'No value of the request data is shown anywhere in the check');

        // When accepted, the check must pass, show the same count and still show no value.
        $accepted = g2ml_move_check(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], '', true);
        assert_true($accepted['ok'], $accepted['error']);
        $line = g2ml_move_find($accepted['resultSets'], '5. Old request data with password-like words');
        assert_same('3', (string) $line[0]['oldRowsWithPasswordLikeWords']);
        assert_same('accepted', $line[0]['status']);
        assert_false(str_contains(json_encode($accepted), $secretText), 'Nor when it is accepted');

        // The move itself refuses to start without the tick, and changes nothing.
        $before = g2ml_ldm_counts();
        $refused = g2ml_move_move(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], 'Salem874');
        assert_false($refused['ok']);
        assert_contains('STOP: old request data holds password-like words', $refused['error']);
        assert_same($before, g2ml_ldm_counts(), 'The refused move changed nothing');
    }
    finally
    {
        assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
        g2ml_ldm_exec("UPDATE `tblActivityLog` SET `logReqData` = 'Line \"one\"\nLine two \\\\ backslash, ü, € | bar' WHERE `logUID` = 4");
        g2ml_ldm_exec("UPDATE `tblActivityLog` SET `logReqData` = '' WHERE `logUID` = 5");
        g2ml_ldm_exec('UPDATE `tblActivityLog` SET `logReqData` = NULL WHERE `logUID` = 2');
        g2ml_ldm_use_new();
    }

    // After the old rows are put back, the check must pass again.
    $again = g2ml_move_check(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old']);
    assert_true($again['ok'], 'Put back as it was: ' . $again['error']);
});

// A later run must copy the hex address and request data of an erased account already erased, and the verification must accept it.
test('#317 L2 a later run copies the hex IP address and request data of an erased account already erased, and the verification accepts it', function () use (&$g2mlLdm): void
{
    g2ml_ldm_use_new();
    g2ml_ldm_exec("UPDATE `tblUsers` SET `isActive` = 0 WHERE `username` = 'fx_acme_admin'");

    // Make a row for an erased account and one for another account, then run the move.
    try
    {
        assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
        g2ml_ldm_exec("INSERT INTO `tblActivityLog` (`logUID`, `logAction`, `logStatus`, `logReqIP`, `logUser`, `custAPIKey`, `activityStart`, `toolVerBuildTime`, `logReqIPHex`, `logReqData`, `requestLastUpdate`)
                       VALUES (30001, 'api', 'success', '198.51.100.98', 'fx_acme_admin', 'fx-secret', '2024-08-02 00:00:00', '2023-05-06 07:08:09', 'C6336462', 'page=2', '2024-08-02 00:00:05'),
                              (30002, 'api', 'success', '198.51.100.97', 'nobody_erased', 'fx-secret', '2024-08-02 00:00:01', NULL, 'C6336461', 'page=3', NULL)");
        g2ml_ldm_use_new();
        $moved = g2ml_move_move(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], 'Salem874');
        assert_true($moved['ok'], $moved['error']);

        // The erased account's hex address and request data must be erased, the other two values kept.
        $erased = json_decode((string) g2ml_ldm_value("SELECT CAST(`logData` AS CHAR) FROM `tblActivityLog` WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = 30001"), true);
        assert_same('[erased]', $erased['logReqIPHex'], 'The hex IP address of an erased account is erased like the IP address');
        assert_same('[erased]', $erased['logReqData'], 'and so is the request data, which repeats identifiers (D-038)');
        assert_same('2023-05-06 07:08:09', $erased['toolVerBuildTime']);
        assert_same('2024-08-02 00:00:05', $erased['requestLastUpdate']);

        // The row of the account that is not erased must keep its values exactly.
        $other = json_decode((string) g2ml_ldm_value("SELECT CAST(`logData` AS CHAR) FROM `tblActivityLog` WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = 30002"), true);
        assert_same('C6336461', $other['logReqIPHex'], 'An account that is not erased keeps it');
        assert_same(null, $other['toolVerBuildTime']);
        assert_same('page=3', $other['logReqData'], 'Another account\'s request data is copied exactly');

        // The verification must accept the result, with no differing rows.
        $verify = g2ml_ldm_verify(true, true);
        assert_true($verify['ok'], $verify['error']);
        assert_same('0', (string) g2ml_move_find($verify['resultSets'], '4. Activity history')[0]['different']);
    }
    finally
    {
        g2ml_ldm_use_new();
        g2ml_ldm_exec("DELETE FROM `tblActivityLog` WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') IN (30001, 30002)");
        g2ml_ldm_exec("DELETE FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblActivityLog' AND `legacyKey` IN ('30001', '30002')");
        g2ml_ldm_exec("UPDATE `tblUsers` SET `isActive` = 1 WHERE `username` = 'fx_acme_admin'");
        assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
        g2ml_ldm_exec('DELETE FROM `tblActivityLog` WHERE `logUID` IN (30001, 30002)');
        g2ml_ldm_use_new();
    }
});

// The verification must notice a copied value that has changed.
test('#317 the verification notices a copied value that has changed', function () use (&$g2mlLdm): void
{
    g2ml_ldm_use_new();
    g2ml_ldm_exec("UPDATE `tblActivityLog` SET `requestUserAgent` = 'changed' WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = 1");

    // Change one copied value, check the verification fails and names that row, and always put it back.
    try
    {
        $verify = g2ml_ldm_verify(true);
        assert_false($verify['ok'], 'One changed value makes the verification fail, even with the link lists accepted');
        $activity = g2ml_move_find($verify['resultSets'], '4. Activity history');
        assert_same('FAIL: copied rows differ from the old rows (see the list below)', $activity[0]['status']);
        $listed = g2ml_move_find($verify['resultSets'], '4. History rows that differ');
        assert_same('1', (string) $listed[0]['oldNumber'], 'The changed row is named');
        assert_same('DIFFERENT', $listed[0]['browserDetails'], 'and what changed');
    }
    finally
    {
        g2ml_ldm_exec("UPDATE `tblActivityLog` SET `requestUserAgent` = 'Mozilla/5.0 (fixture)' WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = 1");
    }
});

// ============================================================================
// 5. Running again
// ============================================================================

// Running the whole move again must change nothing.
test('#317 running the whole move again changes nothing', function () use (&$g2mlLdm): void
{
    g2ml_ldm_use_new();
    $before = g2ml_ldm_counts();
    $map    = g2ml_ldm_rows("SELECT `legacyTable`, `legacyKey`, `newKey` FROM `tblLegacyImportMap` WHERE `legacyTable` <> 'tblActivityLog' ORDER BY `legacyTable`, `legacyKey`");

    // Run the move again: it must make one look at the history and find nothing left.
    $moved = g2ml_move_move(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], 'Salem874');
    assert_true($moved['ok'], $moved['error']);
    assert_same(1, $moved['batches'], 'One look at the history, which finds nothing left');

    // No table may have gained or lost a row, and the record table must be the same.
    assert_same($before, g2ml_ldm_counts(), 'Not one row more or fewer anywhere');
    assert_same($map, g2ml_ldm_rows("SELECT `legacyTable`, `legacyKey`, `newKey` FROM `tblLegacyImportMap` WHERE `legacyTable` <> 'tblActivityLog' ORDER BY `legacyTable`, `legacyKey`"));

    // The verification must still pass.
    $verify = g2ml_ldm_verify(true);
    assert_true($verify['ok'], $verify['error']);
});

test('#317 an updated export: new old rows come across, changed ones are listed, deleted ones stay deleted', function () use (&$g2mlLdm): void
{
    // In the old database: a new link, a changed destination, new history.
    assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
    g2ml_ldm_exec("INSERT INTO `tblShortURLs` (`urlUID`, `urlID`, `urlLong`, `urlDateAdded`) VALUES (115, 'fx-later', 'https://example.test/later', '2024-06-01 00:00:00')");
    g2ml_ldm_exec("UPDATE `tblShortURLs` SET `urlLong` = 'https://example.test/home-CHANGED' WHERE `urlUID` = 101");
    g2ml_ldm_exec("UPDATE `tblCustomerOrg` SET `custOrgName` = 'Beta Renamed (fixture)' WHERE `custOrgHandle` = 'fx-beta'");
    g2ml_ldm_exec("UPDATE `tblCustomers` SET `custContactEmail` = 'acme-staff-new@example.test' WHERE `custUsername` = 'fx_acme_staff'");
    g2ml_ldm_exec("INSERT INTO `tblActivityLog` (`logUID`, `logAction`, `logStatus`, `logReqIP`, `activityStart`) VALUES (20001, 'redirect', 'success', '198.51.100.20', '2025-06-01 00:00:00'), (20002, 'redirect', 'success', '198.51.100.21', '2025-06-01 00:01:00')");

    // In the new site: the owner deletes one moved link.
    g2ml_ldm_use_new();
    g2ml_ldm_exec('DELETE FROM `tblShortURLs` WHERE `urlUID` = 104');

    // Run the move on the changed old data.
    $moved = g2ml_move_move(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], 'Salem874');
    assert_true($moved['ok'], $moved['error']);

    // Old link 1 was given number 115 when it came with a new number, so the
    // export's new link 115 comes with a new number too.
    assert_same('https://example.test/later', g2ml_ldm_value("SELECT `destinationURL` FROM `tblShortURLs` WHERE `shortCode` = 'fx-later'"), 'The new old link came across');
    assert_same('fx-later', g2ml_ldm_value("SELECT `sharedShortCode` FROM `tblShortURLs` WHERE `shortCode` = 'fx-later'"), 'with its g2my.link code');
    assert_true((int) g2ml_ldm_value("SELECT `urlUID` FROM `tblShortURLs` WHERE `shortCode` = 'fx-later'") > 115, 'with a new number, as 115 is taken');
    assert_same('https://example.test/home', g2ml_ldm_value('SELECT `destinationURL` FROM `tblShortURLs` WHERE `urlUID` = 101'), 'A moved link is never overwritten');
    assert_same('0', g2ml_ldm_value('SELECT COUNT(*) FROM `tblShortURLs` WHERE `urlUID` = 104'), 'A link deleted in the new site is not brought back');
    assert_same('10057', g2ml_ldm_value("SELECT COUNT(*) FROM `tblActivityLog` WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') IS NOT NULL"), 'Only the two new history rows were added');

    // The verification must pass, and list the one link whose old destination was changed.
    $verify = g2ml_ldm_verify(true);
    assert_true($verify['ok'], $verify['error']);
    $differ = g2ml_move_find($verify['resultSets'], '3a. Links that now differ');
    assert_same(1, count($differ), 'The changed link is listed for a person to decide');
    assert_same('101', (string) $differ[0]['number']);

    // Collect the other rows that now differ.
    $others = g2ml_move_find($verify['resultSets'], '3a. Other rows that now differ');
    $found  = [];

    // Describe each other row that now differs, as text.
    foreach ($others as $row)
    {
        $found[] = $row['what'] . ' ' . $row['oldKey'] . ' ' . $row['field'] . ': ' . $row['oldValue'] . ' / ' . $row['newValue'];
    }

    // A renamed organisation and a changed e-mail address must be listed, and the new site's organisation name must stay as it was.
    assert_true(in_array('Organisation fx-beta name: Beta Renamed (fixture) / Beta Example (fixture)', $found, true), 'A renamed organisation is listed: ' . implode('; ', $found));
    assert_true(in_array('Account fx_acme_staff email: acme-staff-new@example.test / acme-staff@example.test', $found, true), 'A changed email is listed');
    assert_same('Beta Example (fixture)', g2ml_ldm_value("SELECT `orgName` FROM `tblOrganisations` WHERE `orgHandle` = 'fx-beta'"), 'and nothing is overwritten');
});

// ============================================================================
// 6. Stopping loudly
// ============================================================================

// The check must stop and name the column when an old column is missing, and the move must then change nothing.
test('#317 the check stops, naming the column, when an old column is missing; the move then changes nothing', function () use (&$g2mlLdm): void
{
    assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
    g2ml_ldm_exec('ALTER TABLE `tblShortURLs` DROP COLUMN `urlNotes`');

    // Take a column away, run the check, and always put the column back.
    try
    {
        g2ml_ldm_use_new();
        $before = g2ml_ldm_counts();
        $check  = g2ml_move_check(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old']);

        // The check must stop, and list the missing column first.
        assert_false($check['ok']);
        assert_contains('STOP: the old tables are not shaped as expected', $check['error']);
        $shape = g2ml_move_find($check['resultSets'], '2. Old shape');
        assert_same('urlNotes', $shape[0]['oldColumn'], 'The missing column is listed first');
        assert_same('MISSING', $shape[0]['status']);

        // The move must refuse to start and change nothing.
        $moved = g2ml_move_move(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], 'Salem874');
        assert_false($moved['ok'], 'The move refuses to start');
        assert_same($before, g2ml_ldm_counts(), 'and changes nothing');
    }
    finally
    {
        assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
        g2ml_ldm_exec('ALTER TABLE `tblShortURLs` ADD COLUMN `urlNotes` TEXT');
    }
});

// The check must stop when an old value would not fit, and nothing may be cut short.
test('#317 the check stops when an old value would not fit, and nothing is cut short', function () use (&$g2mlLdm): void
{
    assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
    g2ml_ldm_exec('ALTER TABLE `tblActivityLog` MODIFY `logReqUserAgent` TEXT');
    g2ml_ldm_exec("UPDATE `tblActivityLog` SET `logReqUserAgent` = REPEAT('x', 600) WHERE `logUID` = 20002");

    // Make one old value too long, run the check, and always put the old state back.
    try
    {
        g2ml_ldm_use_new();
        $check = g2ml_move_check(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old']);

        // The check must stop, and name the one column whose value is too long, with its length.
        assert_false($check['ok']);
        assert_contains('value too long', $check['error']);
        $lengths = g2ml_move_find($check['resultSets'], '4. Lengths');
        $problems = array_values(array_filter($lengths, function (array $row): bool
        {
            return $row['status'] !== 'ok' && $row['status'] !== 'ok (no values)';
        }));
        assert_same(1, count($problems));
        assert_same('logReqUserAgent', $problems[0]['oldColumn']);
        assert_same('600', (string) $problems[0]['longest']);
    }
    finally
    {
        assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
        g2ml_ldm_exec("UPDATE `tblActivityLog` SET `logReqUserAgent` = NULL WHERE `logUID` = 20002");
        g2ml_ldm_exec('ALTER TABLE `tblActivityLog` MODIFY `logReqUserAgent` VARCHAR(500) DEFAULT NULL');
    }
});

// Every step must refuse to run in the wrong database.
test('#317 every step refuses to run in the wrong database', function () use (&$g2mlLdm): void
{
    assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
    $before = g2ml_ldm_value('SELECT COUNT(*) FROM `tblShortURLs`');

    // Run each file with the old database selected: each must refuse.
    foreach (array_merge(g2ml_move_files(), ['dry_run.sql', 'verify_old_data_move.sql', 'migrations/044_shared_g2my_codes.sql']) as $relative)
    {
        $result = g2ml_move_run_file(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $relative, $g2mlLdm['old']);
        assert_false($result['ok'], $relative . ' must refuse to run with the old database selected');
        assert_contains('STOP:', $result['error'], $relative);
    }

    // The old database must be untouched.
    assert_same($before, g2ml_ldm_value('SELECT COUNT(*) FROM `tblShortURLs`'), 'The old database is untouched');
});

// The move must stop before the links when the named owner does not exist.
test('#317 the move stops before the links when the named owner does not exist', function () use (&$g2mlLdm): void
{
    g2ml_ldm_use_new();
    $moved = g2ml_move_move(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], 'nobody_by_this_name');

    // The move must fail, name the links file and say the named account does not exist.
    assert_false($moved['ok']);
    assert_contains('004_migrate_shorturls.sql', $moved['error']);
    assert_contains('STOP: the account named to own the links does not exist', $moved['error']);
});

// The command that writes the SQL files must fill in the old database's name in every file, in running order.
test('#317 --write-sql fills in the old database\'s name in every file, in running order', function () use (&$g2mlLdm): void
{
    $folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml_move_sql_' . bin2hex(random_bytes(4));

    // Write the files to a new folder, check them, and always remove them afterwards.
    try
    {
        $written = g2ml_move_write_sql($g2mlLdm['sqlDir'], $g2mlLdm['old'], $folder);

        // The files must be written with these names, in running order.
        assert_same(
            ['01_dry_run.sql', '02_000_prepare_old_data_move.sql', '03_001_migrate_organisations.sql', '04_002_migrate_users.sql', '05_003_migrate_categories.sql',
             '06_004_migrate_shorturls.sql', '07_006_migrate_settings.sql', '08_008_migrate_account_types.sql', '09_007_migrate_activity_log.sql', '10_verify_old_data_move.sql'],
            array_map('basename', $written)
        );

        // No file may still name the placeholder database or the new database.
        foreach ($written as $path)
        {
            $sql = (string) file_get_contents($path);
            assert_false(str_contains($sql, 'mwtools_mwlink'), basename($path) . ' still names mwtools_mwlink');
            assert_false(str_contains($sql, 'mwtools_Go2MyLink'), basename($path) . ' names the new database');
        }

        // The links file must name the old database's links table.
        assert_contains('`' . $g2mlLdm['old'] . '`.`tblShortURLs`', (string) file_get_contents($written[5]));
    }
    finally
    {
        foreach ((array) glob($folder . DIRECTORY_SEPARATOR . '*.sql') as $path)
        {
            unlink((string) $path);
        }

        // Remove the folder.
        if (is_dir($folder))
        {
            rmdir($folder);
        }
    }
});

// ============================================================================
// 7. Review findings (Codex, #317): a winner among duplicates is chosen only
//    from rows that can come across, and an earlier run's row always wins
// ============================================================================

test('#317 review: a fresher export with another group for an imported System setting keeps the imported one', function () use (&$g2mlLdm): void
{
    // fx.legacy_only came across from group "fxgroup"; "aaa" sorts first.
    assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
    g2ml_ldm_exec("INSERT INTO `tblSettings` (`settingsID`, `settingsScope`, `settingsGroup`, `settingsValue`) VALUES ('fx.legacy_only', 'System', 'aaa', 'fresher-value')");

    // Run the move again with the changed old data.
    g2ml_ldm_use_new();
    $moved = g2ml_move_move(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], 'Salem874');
    assert_true($moved['ok'], $moved['error']);
    assert_same('old-value', g2ml_ldm_value("SELECT `settingValue` FROM `tblSettings` WHERE `settingID` = 'fx.legacy_only' AND `settingScope` = 'System'"), 'The value brought first stays');
    assert_same('duplicate-in-old', g2ml_ldm_reason('tblSettings', 'fx.legacy_only|System|aaa'));
});

// A fresher export that spells an imported setting definition with other capitals must keep the imported one.
test('#317 review: a fresher export spelling an imported setting definition with other capitals keeps the imported one', function () use (&$g2mlLdm): void
{
    assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
    g2ml_ldm_exec("DELETE FROM `tblSettingsDictionary` WHERE `settingsID` = 'fx.legacy_only'");
    g2ml_ldm_exec("INSERT INTO `tblSettingsDictionary` (`settingsID`, `settingsValueDefault`) VALUES ('FX.Legacy_Only', 'fresher-default')");

    // Run the move again with the changed old data.
    g2ml_ldm_use_new();
    $moved = g2ml_move_move(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], 'Salem874');
    assert_true($moved['ok'], $moved['error']);
    assert_same('old-default', g2ml_ldm_value("SELECT `settingValue` FROM `tblSettings` WHERE `settingID` = 'fx.legacy_only' AND `settingScope` = 'Default'"));
    assert_same('duplicate-in-old', g2ml_ldm_reason('tblSettingsDictionary', 'FX.Legacy_Only'));
});

test('#317 review: an old account is not left behind because of an account that is itself left behind', function () use (&$g2mlLdm): void
{
    // fx_dupa sorts first but cannot come (its organisation did not); fx_dupb shares its email.
    assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
    g2ml_ldm_exec("INSERT INTO `tblCustomers` (`custOrgHandle`, `custUsername`, `custContactEmail`) VALUES ('fx-taken', 'fx_dupa', 'dup@example.test'), (NULL, 'fx_dupb', 'dup@example.test')");

    // Run the move again with the changed old data.
    g2ml_ldm_use_new();
    $moved = g2ml_move_move(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], 'Salem874');
    assert_true($moved['ok'], $moved['error']);
    assert_same('org-not-moved', g2ml_ldm_account_reason('fx_dupa'));
    assert_same(null, g2ml_ldm_account_reason('fx_dupb'), 'fx_dupb is not a duplicate of an account that stayed behind');
    assert_same('1', g2ml_ldm_value("SELECT COUNT(*) FROM `tblUsers` WHERE `username` = 'fx_dupb'"));
});

test('#317 review: an old link is not left behind because of a link that is itself left behind', function () use (&$g2mlLdm): void
{
    // 116 has the lower number but no destination; 117 has the same code in other capitals.
    assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
    g2ml_ldm_exec("INSERT INTO `tblShortURLs` (`urlUID`, `urlID`, `urlLong`, `urlDateAdded`) VALUES (116, 'fx-dupcode', '', '2024-06-02 00:00:00'), (117, 'FX-DUPCODE', 'https://example.test/dupcode', '2024-06-02 00:00:00')");

    // Run the move again with the changed old data.
    g2ml_ldm_use_new();
    $moved = g2ml_move_move(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], 'Salem874');
    assert_true($moved['ok'], $moved['error']);
    assert_same('no-destination', g2ml_ldm_reason('tblShortURLs', '116'));
    assert_same(null, g2ml_ldm_reason('tblShortURLs', '117'), '117 is not a duplicate of a link that stayed behind');
    assert_same('https://example.test/dupcode', g2ml_ldm_value('SELECT `destinationURL` FROM `tblShortURLs` WHERE `urlUID` = 117'));
});

test('#317 review: a row brought on an earlier run wins even when its old row is missing from a fresher export', function () use (&$g2mlLdm): void
{
    // The fresher export no longer has fx_solo or link 101, but has rows that
    // clash with what they became.
    assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
    g2ml_ldm_exec("DELETE FROM `tblCustomers` WHERE `custUsername` = 'fx_solo'");
    g2ml_ldm_exec("INSERT INTO `tblCustomers` (`custUsername`, `custContactEmail`) VALUES ('fx_solo_again', 'SOLO@example.test')");
    g2ml_ldm_exec('DELETE FROM `tblShortURLs` WHERE `urlUID` = 101');
    g2ml_ldm_exec("INSERT INTO `tblShortURLs` (`urlUID`, `urlID`, `urlLong`, `urlDateAdded`) VALUES (118, 'FX-HOME', 'https://example.test/other-home', '2024-06-03 00:00:00')");

    // Run the move again with the changed old data.
    g2ml_ldm_use_new();
    $moved = g2ml_move_move(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], 'Salem874');
    assert_true($moved['ok'], $moved['error']);
    assert_same('duplicate-in-old', g2ml_ldm_account_reason('fx_solo_again'));
    assert_same('duplicate-in-old', g2ml_ldm_reason('tblShortURLs', '118'));
    assert_same('https://example.test/home', g2ml_ldm_value('SELECT `destinationURL` FROM `tblShortURLs` WHERE `urlUID` = 101'), 'The link brought first is untouched');

    // The verification must pass.
    $verify = g2ml_ldm_verify(true);
    assert_true($verify['ok'], $verify['error']);
});

// ============================================================================
// 8. Independent review findings (#317)
// ============================================================================

// A later run with an owner named must give owners to unchanged ownerless links that the move brought, and to no others.
test('#317 review: a later run with --links-owner gives owners to unchanged ownerless links the move brought, and to no others', function () use (&$g2mlLdm): void
{
    assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
    g2ml_ldm_exec("INSERT INTO `tblShortURLs` (`urlUID`, `urlID`, `urlLong`, `urlDateAdded`) VALUES (119, 'fx-unowned', 'https://example.test/unowned', '2024-06-04 00:00:00'), (120, 'fx-edited', 'https://example.test/edited', '2024-06-04 00:00:00')");

    // First without --links-owner: both come with no owner, which D-028 rules out.
    g2ml_ldm_use_new();
    $moved = g2ml_move_move(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], null);
    assert_true($moved['ok'], $moved['error']);
    assert_same(null, g2ml_ldm_value('SELECT `createdByUserUID` FROM `tblShortURLs` WHERE `urlUID` = 119'));
    $verify = g2ml_ldm_verify();
    assert_true($verify['needsDecision'], 'A link with no organisation and no owner needs a decision (D-028)');

    // Someone edits 120 in the new site; a link of the old site whose owner was
    // removed (101's owner cleared, as erasure does) must not be handed on either.
    g2ml_ldm_exec("UPDATE `tblShortURLs` SET `destinationURL` = 'https://example.test/edited-here' WHERE `urlUID` = 120");
    g2ml_ldm_exec('UPDATE `tblShortURLs` SET `createdByUserUID` = NULL WHERE `urlUID` = 101');

    // Run the move again, this time with an owner named.
    $moved = g2ml_move_move(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], 'Salem874');
    assert_true($moved['ok'], $moved['error']);
    assert_same('Salem874', g2ml_ldm_value('SELECT `u`.`username` FROM `tblShortURLs` `s` INNER JOIN `tblUsers` `u` ON `u`.`userUID` = `s`.`createdByUserUID` WHERE `s`.`urlUID` = 119'), 'The unchanged ownerless link gets the named owner');
    assert_same(null, g2ml_ldm_value('SELECT `createdByUserUID` FROM `tblShortURLs` WHERE `urlUID` = 120'), 'An edited link is not handed to anybody');
    assert_same(null, g2ml_ldm_value('SELECT `createdByUserUID` FROM `tblShortURLs` WHERE `urlUID` = 101'), 'A link whose owner was removed is not handed to anybody');
    assert_same('0', g2ml_ldm_value("SELECT COUNT(*) FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblShortURLs:noOwner' AND `legacyKey` = '119'"), 'The mark goes once the link has an owner');
});

// A later run must never give a link to an erased account, or to one that is no longer in the organisation.
test('#317 review: a later run never gives a link to an erased account, or one no longer in the organisation', function () use (&$g2mlLdm): void
{
    assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
    g2ml_ldm_exec("INSERT INTO `tblShortURLs` (`urlUID`, `urlOrgID`, `urlID`, `urlLong`, `urlDateAdded`) VALUES (121, 'fx-beta', 'fx-beta2', 'https://beta.example.test/2', '2024-06-05 00:00:00'), (122, 'fx-acme', 'fx-acme3', 'https://acme.example.test/3', '2024-06-05 00:00:00')");

    // In the new site: fx-beta's only old account is erased (as
    // g2ml_anonymiseUserData() does), and fx-acme's administrator moves out
    // of the organisation.
    g2ml_ldm_use_new();
    g2ml_ldm_exec("UPDATE `tblUsers` SET `isActive` = 0, `email` = CONCAT('deleted_', `userUID`, '@anonymised.go2my.link') WHERE `username` = 'fx_beta_only'");
    g2ml_ldm_exec("UPDATE `tblUsers` SET `orgHandle` = '[default]' WHERE `username` = 'fx_acme_admin'");

    // Run the move, check who owns each new link, and always put the account back.
    try
    {
        $moved = g2ml_move_move(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], 'Salem874');
        assert_true($moved['ok'], $moved['error']);
        $ownerOf = "SELECT `u`.`username` FROM `tblShortURLs` `s` INNER JOIN `tblUsers` `u` ON `u`.`userUID` = `s`.`createdByUserUID` WHERE `s`.`shortCode` = ";
        assert_same('Salem874', g2ml_ldm_value($ownerOf . "'fx-beta2'"), 'Not given to an erased account: the named account instead (D-140)');
        assert_same('Salem874', g2ml_ldm_value($ownerOf . "'fx-acme3'"), 'Not given to an account no longer in the organisation: the named account instead (D-140)');
    }
    finally
    {
        g2ml_ldm_exec("UPDATE `tblUsers` SET `orgHandle` = 'fx-acme' WHERE `username` = 'fx_acme_admin'");
    }
});

// An organisation's link must go to its administrator by a fixed rule, and an owner already given must never change.
test('D-140: an organisation\'s link goes to its administrator by a fixed rule, and an owner already given never changes', function () use (&$g2mlLdm): void
{
    $ownerOf = "SELECT `u`.`username` FROM `tblShortURLs` `s` LEFT JOIN `tblUsers` `u` ON `u`.`userUID` = `s`.`createdByUserUID` WHERE `s`.`shortCode` = ";
    $owners  = 'SELECT `urlUID`, `createdByUserUID` FROM `tblShortURLs` ORDER BY `urlUID`';

    // Add one old fx-gamma link and run the move; answer who owns it.
    $moveOne = function (int $number, string $code) use (&$g2mlLdm, $ownerOf): ?string
    {
        assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
        g2ml_ldm_exec("INSERT INTO `tblShortURLs` (`urlUID`, `urlOrgID`, `urlID`, `urlLong`, `urlDateAdded`) VALUES (" . $number . ", 'fx-gamma', '" . $code . "', 'https://gamma.example.test/" . $code . "', '2024-06-06 00:00:00')");
        g2ml_ldm_use_new();
        $moved = g2ml_move_move(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], 'Salem874');
        assert_true($moved['ok'], $moved['error']);

        return g2ml_ldm_value($ownerOf . "'" . $code . "'");
    };

    // Use the new database.
    g2ml_ldm_use_new();

    try
    {
        // Two administrators, neither named by the old service: the lowest account number.
        g2ml_ldm_exec("UPDATE `tblUsers` SET `role` = 'Admin' WHERE `username` IN ('fx_gamma_one', 'fx_gamma_two')");
        $lowest = g2ml_ldm_value("SELECT `username` FROM `tblUsers` WHERE `username` IN ('fx_gamma_one', 'fx_gamma_two') ORDER BY `userUID` LIMIT 1");
        $other  = 'fx_gamma_two';

        // If the lower account is the second one, the other is the first.
        if ($lowest === 'fx_gamma_two')
        {
            $other = 'fx_gamma_one';
        }

        // With no named administrator, the link must go to the administrator with the lowest account number, and an unedited stand-in link must pass to the administrator who arrived.
        assert_same($lowest, $moveOne(9140, 'fx-d140a'), 'Lowest account number');
        assert_same($lowest, g2ml_ldm_value($ownerOf . "'fx-gamma1'"), 'D-144: an unedited stand-in link passes to the administrator who arrived');

        // The old service's named administrator wins over a lower number.
        assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
        g2ml_ldm_exec("UPDATE `tblCustomerOrg` SET `custAdminUsername` = '" . $other . "' WHERE `custOrgHandle` = 'fx-gamma'");
        assert_same($other, $moveOne(9141, 'fx-d140b'), 'The old named administrator');

        // A suspended administrator does not count.
        g2ml_ldm_exec("UPDATE `tblUsers` SET `isSuspended` = 1 WHERE `username` = '" . $other . "'");
        assert_same($lowest, $moveOne(9142, 'fx-d140c'), 'Not a suspended account');

        // Nor one whose staff grant has run out: nobody left, so the named account.
        g2ml_ldm_exec("UPDATE `tblUserAccountTypes` SET `expiresAt` = '2020-01-01 00:00:00' WHERE `orgHandle` = 'fx-gamma' AND `accountTypeID` = 'admin' AND `userUID` = (SELECT `userUID` FROM `tblUsers` WHERE `username` = '" . $lowest . "')");
        assert_same('1', g2ml_ldm_value("SELECT COUNT(*) FROM `tblUserAccountTypes` WHERE `orgHandle` = 'fx-gamma' AND `accountTypeID` = 'admin' AND `expiresAt` < NOW() AND `userUID` = (SELECT `userUID` FROM `tblUsers` WHERE `username` = '" . $lowest . "')"), 'The grant the earlier run made has now run out');
        assert_same('Salem874', $moveOne(9143, 'fx-d140d'), 'No administrator left');

        // Set by hand, then run again: nothing changes, for any link.
        g2ml_ldm_exec("UPDATE `tblShortURLs` SET `createdByUserUID` = (SELECT `userUID` FROM `tblUsers` WHERE `username` = 'fx_acme_staff') WHERE `shortCode` = 'fx-d140a'");
        $before = g2ml_ldm_rows($owners);
        $moved  = g2ml_move_move(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], 'Salem874');
        assert_true($moved['ok'], $moved['error']);
        assert_same($before, g2ml_ldm_rows($owners), 'A second run changes no owner');
        assert_same('fx_acme_staff', g2ml_ldm_value($ownerOf . "'fx-d140a'"), 'The owner set by hand stays');

        // The check after moving counts the owners, whole and in pieces.
        $verify = g2ml_ldm_verify(true, true);
        $lines  = g2ml_move_find($verify['resultSets'], '3g. Who owns the moved links');
        $kinds  = array_unique(array_column($lines, 'ownerIs'));
        assert_true(in_array('the organisation\'s administrator', $kinds, true));
        assert_true(in_array('not an administrator of the organisation', $kinds, true));
    }
    finally
    {
        g2ml_ldm_use_new();
        g2ml_ldm_exec("DELETE FROM `tblUserAccountTypes` WHERE `orgHandle` = 'fx-gamma' AND `accountTypeID` = 'admin'");
        g2ml_ldm_exec("UPDATE `tblUsers` SET `role` = 'User', `isSuspended` = 0 WHERE `username` IN ('fx_gamma_one', 'fx_gamma_two')");
        assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
        g2ml_ldm_exec("UPDATE `tblCustomerOrg` SET `custAdminUsername` = NULL WHERE `custOrgHandle` = 'fx-gamma'");
        g2ml_ldm_use_new();
    }
});

// An administrator who arrives later must take over the unedited stand-in links, and nothing else.
test('D-144: an administrator who arrives later takes over the unedited stand-in links, and nothing else', function () use (&$g2mlLdm): void
{
    $ownerOf = "SELECT `u`.`username` FROM `tblShortURLs` `s` LEFT JOIN `tblUsers` `u` ON `u`.`userUID` = `s`.`createdByUserUID` WHERE `s`.`shortCode` = ";
    $state   = 'SELECT * FROM `tblShortURLs` ORDER BY `urlUID`';
    $codes   = ['plain', 'clicked', 'title', 'notes', 'dates', 'reverted', 'blocked', 'hand', 'erased', 'tagged'];
    $move    = function () use (&$g2mlLdm): void
    {
        g2ml_ldm_use_new();
        $moved = g2ml_move_move(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], 'Salem874');
        assert_true($moved['ok'], $moved['error']);
    };

    // Old links of fx-noname, which has no account at all.
    assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));

    // Add old links of the organisation, one for each case below.
    foreach ($codes as $index => $code)
    {
        g2ml_ldm_exec("INSERT INTO `tblShortURLs` (`urlUID`, `urlOrgID`, `urlID`, `urlLong`, `urlDateAdded`, `urlLastUpdated`) VALUES (" . (9160 + $index) . ", 'fx-noname', 'd144-" . $code . "', 'https://noname.example.test/" . $code . "', '2024-06-07 00:00:00', '2024-06-08 00:00:00')");
    }

    // Run the move.
    $move();

    // With no administrator yet, every one of them must belong to the named account.
    foreach ($codes as $code)
    {
        assert_same('Salem874', g2ml_ldm_value($ownerOf . "'d144-" . $code . "'"), $code . ': no administrator yet');
    }

    // The redirect's own click statement, as written in the g2my.link page.
    $page = (string) file_get_contents(dirname(__DIR__, 2) . '/web/G2My.Link/public_html/index.php');
    assert_same(1, preg_match('/"(UPDATE tblShortURLs\s+SET clickCount = clickCount \+ 1,[^"]*)"/', $page, $found), 'the click statement');
    g2ml_ldm_exec(str_replace(['shortCode = ?', 'orgHandle = ?'], ["shortCode = 'd144-clicked'", "orgHandle = 'fx-noname'"], $found[1]));
    assert_same('1', g2ml_ldm_value("SELECT `clickCount` FROM `tblShortURLs` WHERE `shortCode` = 'd144-clicked'"));

    g2ml_ldm_exec("UPDATE `tblShortURLs` SET `title` = 'Mine now' WHERE `shortCode` = 'd144-title'");
    g2ml_ldm_exec("UPDATE `tblShortURLs` SET `urlNotes` = 'A note' WHERE `shortCode` = 'd144-notes'");
    g2ml_ldm_exec("UPDATE `tblShortURLs` SET `endDate` = '2099-01-01 00:00:00' WHERE `shortCode` = 'd144-dates'");
    // Changed and changed back: only the "last updated" time shows it.
    g2ml_ldm_exec("UPDATE `tblShortURLs` SET `title` = 'x' WHERE `shortCode` = 'd144-reverted'");
    g2ml_ldm_exec("UPDATE `tblShortURLs` SET `title` = NULL WHERE `shortCode` = 'd144-reverted'");
    g2ml_ldm_exec("UPDATE `tblShortURLs` SET `staffDisabledAt` = NOW(), `staffPreviousIsActive` = 1, `isActive` = 0 WHERE `shortCode` = 'd144-blocked'");
    g2ml_ldm_exec("UPDATE `tblShortURLs` SET `createdByUserUID` = (SELECT `userUID` FROM `tblUsers` WHERE `username` = 'fx_solo') WHERE `shortCode` = 'd144-hand'");
    g2ml_ldm_exec("UPDATE `tblShortURLs` SET `createdByUserUID` = NULL WHERE `shortCode` = 'd144-erased'");
    g2ml_ldm_exec("INSERT INTO `tblTags` (`orgHandle`, `tagName`, `tagSlug`) VALUES ('fx-noname', 'd144', 'd144')");
    g2ml_ldm_exec("INSERT INTO `tblShortURLTags` (`urlUID`, `tagUID`) SELECT `s`.`urlUID`, `t`.`tagUID` FROM `tblShortURLs` `s`, `tblTags` `t` WHERE `s`.`shortCode` = 'd144-tagged' AND `t`.`tagName` = 'd144'");
    $blocked = g2ml_ldm_rows("SELECT * FROM `tblShortURLs` WHERE `shortCode` = 'd144-blocked'");

    // Remember the staff account's organisation and role, to put them back.
    $was = g2ml_ldm_rows("SELECT `orgHandle`, `role` FROM `tblUsers` WHERE `username` = 'fx_acme_staff'")[0];

    try
    {
        // An administrator arrives.
        g2ml_ldm_exec("UPDATE `tblUsers` SET `orgHandle` = 'fx-noname', `role` = 'Admin' WHERE `username` = 'fx_acme_staff'");
        $default = g2ml_ldm_rows("SELECT `urlUID`, `createdByUserUID` FROM `tblShortURLs` WHERE `orgHandle` = '[default]' ORDER BY `urlUID`");
        $move();

        // The unedited link and the clicked link (a click is not an edit) must pass to the new administrator.
        assert_same('fx_acme_staff', g2ml_ldm_value($ownerOf . "'d144-plain'"), 'unedited');
        assert_same('fx_acme_staff', g2ml_ldm_value($ownerOf . "'d144-clicked'"), 'a click is not an edit');

        // A link whose title, notes, dates, switch-off or tags were changed must stay where it was.
        foreach (['title', 'notes', 'dates', 'reverted', 'blocked', 'tagged'] as $code)
        {
            assert_same('Salem874', g2ml_ldm_value($ownerOf . "'d144-" . $code . "'"), $code . ' stays');
        }

        // A link set by hand and a link of an erased owner must stay, staff blocks must be untouched, and no stand-in work must be recorded.
        assert_same('fx_solo', g2ml_ldm_value($ownerOf . "'d144-hand'"), 'an owner set by hand');
        assert_same(null, g2ml_ldm_value($ownerOf . "'d144-erased'"), 'an erased owner');
        assert_same($blocked, g2ml_ldm_rows("SELECT * FROM `tblShortURLs` WHERE `shortCode` = 'd144-blocked'"), 'the staff block is untouched');
        assert_same($default, g2ml_ldm_rows("SELECT `urlUID`, `createdByUserUID` FROM `tblShortURLs` WHERE `orgHandle` = '[default]' ORDER BY `urlUID`"), 'links with no organisation');
        assert_same('0', g2ml_ldm_value("SELECT COUNT(*) FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblShortURLs:orgAdmin'"), 'no working note left');

        // Any number of further runs changes nothing.
        $after = g2ml_ldm_rows($state);
        $notes = g2ml_ldm_rows("SELECT `legacyTable`, `legacyKey`, `newKey` FROM `tblLegacyImportMap` WHERE `legacyTable` LIKE 'tblShortURLs%' ORDER BY `legacyTable`, `legacyKey`");
        $move();
        $move();
        assert_same($after, g2ml_ldm_rows($state));
        assert_same($notes, g2ml_ldm_rows("SELECT `legacyTable`, `legacyKey`, `newKey` FROM `tblLegacyImportMap` WHERE `legacyTable` LIKE 'tblShortURLs%' ORDER BY `legacyTable`, `legacyKey`"));

        // The ones kept back are listed, whole and in pieces.
        $verify = g2ml_ldm_verify(true, true);
        $kept   = [];

        // Collect the reason each kept link was kept.
        foreach (g2ml_move_find($verify['resultSets'], '3h. Links kept from the administrator') as $row)
        {
            $kept[$row['code']] = $row['why'];
        }

        // The blocked link and the changed links must be listed with their reasons, and the passed-on link must not be listed.
        assert_same('staff have switched it off', $kept['d144-blocked']);
        assert_contains('changed since the move', $kept['d144-title']);
        assert_contains('changed since the move', $kept['d144-hand']);
        assert_false(isset($kept['d144-plain']), 'passed on, so not listed');
    }
    finally
    {
        g2ml_ldm_use_new();
        g2ml_ldm_exec("UPDATE `tblUsers` SET `orgHandle` = '" . $was['orgHandle'] . "', `role` = '" . $was['role'] . "' WHERE `username` = 'fx_acme_staff'");
    }
});

// An old history row numbered below the last copied one must still be copied.
test('#317 review: an old history row numbered below the last copied one is still copied', function () use (&$g2mlLdm): void
{
    assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
    g2ml_ldm_exec("INSERT INTO `tblActivityLog` (`logUID`, `logAction`, `logStatus`, `logReqIP`, `activityStart`) VALUES (500, 'redirect', 'success', '198.51.100.50', '2024-07-01 00:00:00')");

    // Run the move.
    g2ml_ldm_use_new();
    $moved = g2ml_move_move(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], 'Salem874');
    assert_true($moved['ok'], $moved['error']);
    assert_same('198.51.100.50', g2ml_ldm_value("SELECT `ipAddress` FROM `tblActivityLog` WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = 500"));

    // The verification must pass.
    $verify = g2ml_ldm_verify(true);
    assert_true($verify['ok'], $verify['error']);
});

// Copied history rows must be linked to the account their old user name belongs to, without being changed.
test('#317 review: copied history rows are linked to the account their old username belongs to, without changing them', function () use (&$g2mlLdm): void
{
    g2ml_ldm_use_new();
    $row = g2ml_ldm_rows("SELECT `a`.`userUID`, `u`.`username`, JSON_UNQUOTE(JSON_EXTRACT(`a`.`logData`, '$.logUser')) AS `logUser`
                          FROM `tblActivityLog` `a` LEFT JOIN `tblUsers` `u` ON `u`.`userUID` = `a`.`userUID`
                          WHERE JSON_EXTRACT(`a`.`logData`, '$.legacy_logUID') = 4")[0];
    assert_same('fx_acme_admin', $row['username'], 'The row belongs to the old account it names');
    assert_same('fx_acme_admin', $row['logUser'], 'and the old value is still there');
    assert_same(null, g2ml_ldm_value("SELECT `userUID` FROM `tblActivityLog` WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = 2"), 'A row with no old username has no account');
});

// The overall result must count the short web addresses too.
test('#317 review: the overall result counts the short web addresses too', function () use (&$g2mlLdm): void
{
    g2ml_ldm_use_new();
    $saved = g2ml_ldm_rows("SELECT `legacyKey`, `newKey` FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblCustomerOrg:shortURLDomain'");
    g2ml_ldm_exec("DELETE FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblCustomerOrg:shortURLDomain'");

    // Delete the records of the short web addresses, check the overall result fails, and always put them back.
    try
    {
        $verify = g2ml_ldm_verify(true);
        assert_false($verify['ok']);
        assert_same('FAIL', g2ml_move_find($verify['resultSets'], '5. Overall')[0]['result'], 'A short web address neither brought nor listed fails the move');
    }
    finally
    {
        foreach ($saved as $row)
        {
            g2ml_ldm_exec("INSERT INTO `tblLegacyImportMap` (`legacyTable`, `legacyKey`, `newKey`) VALUES ('tblCustomerOrg:shortURLDomain', '"
                . mysqli_real_escape_string(g2ml_ldm_db(), $row['legacyKey']) . "', '" . mysqli_real_escape_string(g2ml_ldm_db(), $row['newKey']) . "')");
        }
    }
});

// The check must stop for an old column nobody reads that may switch rows off.
test('#317 review: the check stops for an unread old column that may switch rows off', function () use (&$g2mlLdm): void
{
    assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
    g2ml_ldm_exec('ALTER TABLE `tblShortURLs` ADD COLUMN `urlIsActive` TINYINT(1) DEFAULT 1');

    // Add the column, run the check, and always take the column away again.
    try
    {
        g2ml_ldm_use_new();
        $check = g2ml_move_check(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old']);
        assert_false($check['ok']);
        assert_contains('STOP: the old tables are not shaped as expected', $check['error']);
        $flags = g2ml_move_find($check['resultSets'], '2. Old columns that may switch rows off');
        assert_same('urlIsActive', $flags[0]['oldColumn']);
    }
    finally
    {
        assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
        g2ml_ldm_exec('ALTER TABLE `tblShortURLs` DROP COLUMN `urlIsActive`');
    }
});

// The length check must count the text put in front of old notes.
test('#317 review: the length check counts the "[Migrated from MWlink]" put in front of notes', function () use (&$g2mlLdm): void
{
    assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
    g2ml_ldm_exec("UPDATE `tblShortURLs` SET `urlNotes` = REPEAT('x', 65530) WHERE `urlUID` = 114");

    // Make a note that fits the old column but not with the text in front, and always put it back.
    try
    {
        g2ml_ldm_use_new();
        $check = g2ml_move_check(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old']);
        assert_false($check['ok'], 'The note fits the old column but not with the prefix');
        $problems = array_values(array_filter(g2ml_move_find($check['resultSets'], '4. Lengths'), function (array $row): bool
        {
            return str_starts_with((string) $row['status'], 'PROBLEM');
        }));
        assert_same(1, count($problems));
        assert_same('urlNotes', $problems[0]['oldColumn']);
    }
    finally
    {
        assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
        g2ml_ldm_exec('UPDATE `tblShortURLs` SET `urlNotes` = NULL WHERE `urlUID` = 114');
    }
});

// ============================================================================
// 9. Round 2 of the independent review (#317)
// ============================================================================

// The history check must allow the deliberate clean-ups only on the rows they apply to, and in exactly the form they use.
test('#317 review 3: the history check allows the deliberate clean-ups only on the rows they apply to, in exactly the form they use', function () use (&$g2mlLdm): void
{
    g2ml_ldm_use_new();
    $where = "WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') IN (4, 1001)";
    $saved = g2ml_ldm_rows('SELECT `logUID`, `ipAddress`, `requestUserAgent`, `requestReferer`, `requestPath`, `destinationURL`, `logData` FROM `tblActivityLog` ' . $where);
    $days  = g2ml_ldm_rows("SELECT `settingUID`, `settingValue` FROM `tblSettings` WHERE `settingID` = 'retention.activity_log_anonymise_days' AND `settingScope` = 'System'");

    // A helper that runs the verification and gives back its answer and the history line.
    $history = function () use (&$g2mlLdm): array
    {
        $verify = g2ml_ldm_verify(true, true);

        return ['verify' => $verify, 'row' => g2ml_move_find($verify['resultSets'], '4. Activity history')[0]];
    };

    try
    {
        // Row 4 (old username fx_acme_admin) treated the way #247's erasure
        // treats a moved row: '[erased]' over the old username and key, the IP
        // address and browser details blanked, userUID removed.
        g2ml_ldm_exec("UPDATE `tblActivityLog` SET `ipAddress` = '0.0.0.0', `requestUserAgent` = NULL, `requestReferer` = NULL, `requestPath` = NULL, `destinationURL` = NULL, `userUID` = NULL,
                       `logData` = JSON_SET(`logData`, '$.logUser', '[erased]') WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = 4");

        // While the account is not erased, the blanked row must count as data loss.
        $result = $history();
        assert_false($result['verify']['ok'], 'While the account is not erased, that is data loss');
        assert_same(1, (int) $result['row']['different']);

        // Now the account is erased (switched off, as g2ml_anonymiseUserData() does).
        g2ml_ldm_exec("UPDATE `tblUsers` SET `isActive` = 0 WHERE `username` = 'fx_acme_admin'");
        $result = $history();
        assert_true($result['verify']['ok'], 'The erased account\'s row may be cleaned: ' . $result['verify']['error']);
        assert_same('1', (string) $result['row']['cleanedByErasure'], 'and is counted as cleaned by erasure');
        assert_same('0', (string) $result['row']['different']);
        assert_false(str_contains((string) $result['row']['oldRows'], '.'), 'Counts are whole numbers');

        // Not the exact form #247 writes: JSON null instead of '[erased]'.
        g2ml_ldm_exec("UPDATE `tblActivityLog` SET `logData` = JSON_SET(`logData`, '$.logUser', NULL) WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = 4");
        $result = $history();
        assert_false($result['verify']['ok'], 'Only the exact form erasure uses is allowed');
        g2ml_ldm_exec("UPDATE `tblActivityLog` SET `logData` = JSON_SET(`logData`, '$.logUser', '[erased]') WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = 4");

        // A period of 90 days, as an administrator may set (the default is 0,
        // never: D-065).
        g2ml_ldm_exec("UPDATE `tblSettings` SET `settingValue` = '90' WHERE `settingID` = 'retention.activity_log_anonymise_days' AND `settingScope` = 'System'");

        // Row 1001 (dated 2025, older than 90 days) cleaned by the age
        // clean-up. With the clean-up's switch off (as seeded) it may still
        // have run before, so a person decides; with it on, it is expected.
        g2ml_ldm_exec("UPDATE `tblActivityLog` SET `ipAddress` = '0.0.0.0', `requestUserAgent` = NULL WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = 1001");
        $result = $history();
        assert_true($result['verify']['ok'], 'Accepted: ' . $result['verify']['error']);
        assert_same('1', (string) $result['row']['cleanedByCleanUp']);
        assert_contains('NEEDS YOUR DECISION', (string) $result['row']['status'], 'The switch is off, so a person decides');
        $linksOnly = g2ml_ldm_verify(true);
        assert_true($linksOnly['needsDecision'], 'Accepting the link questions does not accept the history question');
        $overall = g2ml_move_find($linksOnly['resultSets'], '5. Overall')[0];
        assert_same('1', (string) $overall['historyQuestions']);
        assert_same('no', $overall['historyQuestionsAccepted']);
        g2ml_ldm_exec("UPDATE `tblSettings` SET `settingValue` = '1' WHERE `settingID` = 'retention.enforcement_enabled' AND `settingScope` = 'System'");
        $result = $history();
        assert_same('PASS', $result['row']['status'], 'With the clean-up switched on, the cleaned row is expected');
        g2ml_ldm_exec("UPDATE `tblSettings` SET `settingValue` = '0' WHERE `settingID` = 'retention.enforcement_enabled' AND `settingScope` = 'System'");

        // With a 10-year limit the clean-up could not have reached it, so it is a difference.
        g2ml_ldm_exec("UPDATE `tblSettings` SET `settingValue` = '3650' WHERE `settingID` = 'retention.activity_log_anonymise_days' AND `settingScope` = 'System'");
        $result = $history();
        assert_false($result['verify']['ok'], 'A blanked IP address on a row the clean-up has not reached is data loss');

        // And the clean-up never touches the referring page.
        g2ml_ldm_exec("UPDATE `tblSettings` SET `settingValue` = '90' WHERE `settingID` = 'retention.activity_log_anonymise_days' AND `settingScope` = 'System'");
        g2ml_ldm_exec("UPDATE `tblActivityLog` SET `requestReferer` = 'https://elsewhere.example.test/' WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = 1001");
        $result = $history();
        assert_false($result['verify']['ok'], 'A change neither clean-up makes still fails');
    }
    finally
    {
        foreach ($saved as $row)
        {
            $statement = mysqli_prepare(g2ml_ldm_db(), 'UPDATE `tblActivityLog` SET `ipAddress` = ?, `requestUserAgent` = ?, `requestReferer` = ?, `requestPath` = ?, `destinationURL` = ?, `logData` = ? WHERE `logUID` = ?');
            mysqli_stmt_bind_param($statement, 'ssssssi', $row['ipAddress'], $row['requestUserAgent'], $row['requestReferer'], $row['requestPath'], $row['destinationURL'], $row['logData'], $row['logUID']);
            mysqli_stmt_execute($statement);
            mysqli_stmt_close($statement);
        }

        // Put each retention setting back as it was.
        foreach ($days as $row)
        {
            $statement = mysqli_prepare(g2ml_ldm_db(), 'UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingUID` = ?');
            mysqli_stmt_bind_param($statement, 'si', $row['settingValue'], $row['settingUID']);
            mysqli_stmt_execute($statement);
            mysqli_stmt_close($statement);
        }

        // Make the account active again.
        g2ml_ldm_exec("UPDATE `tblUsers` SET `isActive` = 1 WHERE `username` = 'fx_acme_admin'");
    }

    // The verification must pass again once everything is put back.
    $verify = g2ml_ldm_verify(true);
    assert_true($verify['ok'], 'Put back as it was: ' . $verify['error']);
});

// Erasure as it is done by the erasure code must keep the referring page of clicks, an erased address must be accepted on any row, and a later run must copy the erased values.
test('#317 review 4: erasure as #247 does it — clicks keep their referring page, an erased address is accepted on any row, and a later run copies an erased account\'s new rows already erased', function () use (&$g2mlLdm): void
{
    g2ml_ldm_use_new();
    $saved = g2ml_ldm_rows("SELECT `logUID`, `ipAddress`, `requestUserAgent`, `requestReferer`, `requestPath`, `logData` FROM `tblActivityLog` WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') IN (1, 3)");
    $history = function () use (&$g2mlLdm): array
    {
        $verify = g2ml_ldm_verify(true, true);

        return ['verify' => $verify, 'row' => g2ml_move_find($verify['resultSets'], '4. Activity history')[0]];
    };

    // Row 3's request path mentions fx_acme_admin's address, in the old data and in the copy.
    assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
    g2ml_ldm_exec("UPDATE `tblActivityLog` SET `logInitiatingURL` = '/fx-missing?u=Acme-Admin%40example.test' WHERE `logUID` = 3");
    g2ml_ldm_use_new();
    g2ml_ldm_exec("UPDATE `tblActivityLog` SET `requestPath` = '/fx-missing?u=Acme-Admin%40example.test' WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = 3");

    // Erase two accounts, check each kind of change, and always put everything back.
    try
    {
        g2ml_ldm_exec("UPDATE `tblUsers` SET `isActive` = 0 WHERE `username` IN ('fx_solo', 'fx_acme_admin')");

        // Row 1 is a click of fx_solo: erasure blanks IP and browser and writes
        // [erased] over the old username and key, but keeps the referring page.
        g2ml_ldm_exec("UPDATE `tblActivityLog` SET `ipAddress` = '0.0.0.0', `requestUserAgent` = NULL, `userUID` = NULL,
                       `logData` = JSON_SET(`logData`, '$.logUser', '[erased]', '$.custAPIKey', '[erased]') WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = 1");
        $result = $history();
        assert_same('0', (string) $result['row']['different'], 'A click erased as #247 does it is accepted');

        // Emptying a click's referring page must count as a difference, because erasure keeps it.
        g2ml_ldm_exec("UPDATE `tblActivityLog` SET `requestReferer` = NULL WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = 1");
        $result = $history();
        assert_same('1', (string) $result['row']['different'], 'Erasure keeps a click\'s referring page, so emptying it is a difference');

        // Row 3 is somebody else's row: the erased person's address replaced.
        g2ml_ldm_exec("UPDATE `tblActivityLog` SET `requestReferer` = 'https://referrer.example.test/page' WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = 1");
        g2ml_ldm_exec("UPDATE `tblActivityLog` SET `requestPath` = '/fx-missing?u=[erased]' WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = 3");
        $result = $history();
        assert_same('0', (string) $result['row']['different'], 'An erased address on any row is accepted');

        // Anything else changed beside the erased address must count as a difference, and then the address is put back.
        g2ml_ldm_exec("UPDATE `tblActivityLog` SET `requestPath` = '/fx-missing?u=[erased]&more' WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = 3");
        $result = $history();
        assert_same('1', (string) $result['row']['different'], 'Anything else changed beside the address is a difference');
        g2ml_ldm_exec("UPDATE `tblActivityLog` SET `requestPath` = '/fx-missing?u=[erased]' WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = 3");

        // An updated export brings a new old row of the erased fx_acme_admin.
        assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
        g2ml_ldm_exec("INSERT INTO `tblActivityLog` (`logUID`, `logAction`, `logStatus`, `logInitiatingURL`, `logReqRefURL`, `logReqUserAgent`, `logReqIP`, `logUser`, `custAPIKey`, `activityStart`)
                       VALUES (30000, 'api', 'success', '/api/x', 'https://ref.example.test/', 'agent/1', '198.51.100.99', 'fx_acme_admin', 'fx-secret', '2024-08-01 00:00:00')");
        g2ml_ldm_use_new();
        $moved = g2ml_move_move(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], 'Salem874');
        assert_true($moved['ok'], $moved['error']);
        $copy = g2ml_ldm_rows("SELECT `ipAddress`, `requestUserAgent`, `requestReferer`, `requestPath`, `userUID`, JSON_UNQUOTE(JSON_EXTRACT(`logData`, '$.logUser')) AS `oldUser`, JSON_UNQUOTE(JSON_EXTRACT(`logData`, '$.custAPIKey')) AS `oldKey`
                               FROM `tblActivityLog` WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = 30000")[0];
        assert_same(['ipAddress' => '0.0.0.0', 'requestUserAgent' => null, 'requestReferer' => null, 'requestPath' => null, 'userUID' => null, 'oldUser' => '[erased]', 'oldKey' => '[erased]'], $copy, 'It arrives in the erased form (D-038)');
        $result = $history();
        assert_same('0', (string) $result['row']['different'], 'and the check accepts it');
    }
    finally
    {
        foreach ($saved as $row)
        {
            $statement = mysqli_prepare(g2ml_ldm_db(), 'UPDATE `tblActivityLog` SET `ipAddress` = ?, `requestUserAgent` = ?, `requestReferer` = ?, `requestPath` = ?, `logData` = ? WHERE `logUID` = ?');
            mysqli_stmt_bind_param($statement, 'sssssi', $row['ipAddress'], $row['requestUserAgent'], $row['requestReferer'], $row['requestPath'], $row['logData'], $row['logUID']);
            mysqli_stmt_execute($statement);
            mysqli_stmt_close($statement);
        }

        // Put the databases and accounts back as they were.
        g2ml_ldm_use_new();
        g2ml_ldm_exec("DELETE FROM `tblActivityLog` WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = 30000");
        g2ml_ldm_exec("DELETE FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblActivityLog' AND `legacyKey` = '30000'");
        g2ml_ldm_exec("UPDATE `tblUsers` SET `isActive` = 1 WHERE `username` IN ('fx_solo', 'fx_acme_admin')");
        assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
        g2ml_ldm_exec('DELETE FROM `tblActivityLog` WHERE `logUID` = 30000');
        g2ml_ldm_exec("UPDATE `tblActivityLog` SET `logInitiatingURL` = '/fx-missing' WHERE `logUID` = 3");
        g2ml_ldm_use_new();
    }

    // The verification must pass again once everything is put back.
    $verify = g2ml_ldm_verify(true);
    assert_true($verify['ok'], 'Put back as it was: ' . $verify['error']);
});

// An account status column must stop the check with the advice of D-034, and it must be possible to accept it without editing SQL.
test('#317 review 2: an account status column stops the check with the D-034 advice, and can be accepted without editing SQL', function () use (&$g2mlLdm): void
{
    assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
    g2ml_ldm_exec('ALTER TABLE `tblCustomers` ADD COLUMN `custIsActive` TINYINT(1) DEFAULT 1');

    // Add the column, check the advice, and always take it away again.
    try
    {
        g2ml_ldm_use_new();
        $check = g2ml_move_check(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old']);
        assert_false($check['ok']);
        $flags = g2ml_move_find($check['resultSets'], '2. Old columns that may switch rows off');
        assert_same('custIsActive', $flags[0]['oldColumn']);
        assert_contains('D-034', (string) $flags[0]['status'], 'The advice keeps accounts switched on');

        // The column must be accepted when it is named in the list.
        $accepted = g2ml_move_check(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], 'tblCustomers.custIsActive');
        assert_true($accepted['ok'], $accepted['error']);
        assert_same('accepted', g2ml_move_find($accepted['resultSets'], '2. Old columns that may switch rows off')[0]['status']);

        // A list that is not made of table and column names must be refused.
        $bad = g2ml_move_check(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], "x'; DROP TABLE y; --");
        assert_false($bad['ok'], 'A list that is not TABLE.COLUMN names is refused');
    }
    finally
    {
        assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
        g2ml_ldm_exec('ALTER TABLE `tblCustomers` DROP COLUMN `custIsActive`');
    }
});

// A history record from the first version of step 007 must stop the move and the verification with a clear message.
test('#317 review 2: a history record from the first version of step 007 stops the move and the verification with a clear message', function () use (&$g2mlLdm): void
{
    g2ml_ldm_use_new();
    g2ml_ldm_exec("DELETE FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblActivityLog:format'");

    // Take away the marker of the new format, check the stops, and always put the marker back.
    try
    {
        $copy = g2ml_move_run_file(g2ml_ldm_db(), $g2mlLdm['sqlDir'], 'migrations/007_migrate_activity_log.sql', $g2mlLdm['old']);
        assert_false($copy['ok']);
        assert_contains('STOP: the history record is in the old format (see 007)', $copy['error']);

        // The verification must stop too, with the same message.
        $verify = g2ml_ldm_verify(true);
        assert_false($verify['ok']);
        assert_contains('old format', $verify['error']);
    }
    finally
    {
        g2ml_ldm_exec("INSERT INTO `tblLegacyImportMap` (`legacyTable`, `legacyKey`, `newKey`) VALUES ('tblActivityLog:format', '2', 'one row per history row')");
    }
});

// ============================================================================
// 10. Round 5 of the independent review (#317)
// ============================================================================

// An organisation named in other capitals must be the same organisation, as in the old database, and keep its own spelling.
test('#317 review 5: an organisation named in other capitals is the same organisation, as in the old database, and keeps its own spelling', function () use (&$g2mlLdm): void
{
    assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
    g2ml_ldm_exec("INSERT INTO `tblCustomers` (`custOrgHandle`, `custUsername`, `custContactEmail`) VALUES ('FX-BETA', 'fx_case_user', 'case-user@example.test')");
    g2ml_ldm_exec("INSERT INTO `tblCategories` (`categoryID`, `custOrgHandle`, `categoryName`) VALUES ('fx-cat-case', 'Fx-Beta', 'Case')");
    g2ml_ldm_exec("INSERT INTO `tblShortURLs` (`urlUID`, `urlOrgID`, `urlID`, `urlLong`, `urlDateAdded`) VALUES (123, 'fx-BETA', 'fx-case-link', 'https://beta.example.test/case', '2024-06-06 00:00:00')");

    // Run the move.
    g2ml_ldm_use_new();
    $moved = g2ml_move_move(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], 'Salem874');
    assert_true($moved['ok'], $moved['error']);
    assert_same(null, g2ml_ldm_account_reason('fx_case_user'), 'Not "organisation did not come across"');
    assert_same('fx-beta', g2ml_ldm_value("SELECT CAST(`orgHandle` AS BINARY) FROM `tblUsers` WHERE `username` = 'fx_case_user'"), 'Stored with the organisation\'s own spelling');
    assert_same('fx-beta', g2ml_ldm_value("SELECT CAST(`orgHandle` AS BINARY) FROM `tblCategories` WHERE `categoryID` = 'fx-cat-case'"));
    assert_same('fx-beta', g2ml_ldm_value("SELECT CAST(`orgHandle` AS BINARY) FROM `tblShortURLs` WHERE `shortCode` = 'fx-case-link'"));
    assert_same(null, g2ml_ldm_reason('tblShortURLs', '123'));
});

test('#317 review 5: the verification counts copied history rows that still hold an erased person\'s address (report only)', function () use (&$g2mlLdm): void
{
    g2ml_ldm_use_new();
    g2ml_ldm_exec("UPDATE `tblUsers` SET `isActive` = 0 WHERE `username` = 'fx_acme_admin'");
    assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
    // Somebody else's row, copied after fx_acme_admin was erased, naming the address.
    g2ml_ldm_exec("INSERT INTO `tblActivityLog` (`logUID`, `logAction`, `logStatus`, `logInitiatingURL`, `logReqIP`, `logUser`, `activityStart`)
                   VALUES (30001, 'api', 'success', '/x?u=Acme-Admin@example.test', '198.51.100.98', 'fx_gamma_one', '2024-08-02 00:00:00')");

    // Erase the account, copy the row naming it, check the count, and always remove the row and the account's erased state.
    try
    {
        g2ml_ldm_use_new();
        $moved = g2ml_move_move(g2ml_ldm_db(), $g2mlLdm['sqlDir'], $g2mlLdm['old'], 'Salem874');
        assert_true($moved['ok'], $moved['error']);
        $verify = g2ml_ldm_verify(true, true);
        $still  = g2ml_move_find($verify['resultSets'], '4. History rows still holding an erased person');
        assert_same('1', (string) $still[0]['rows'], 'The copied mention is counted');
        assert_same('0', (string) g2ml_move_find($verify['resultSets'], '4. Activity history')[0]['different'], 'and it is not a difference (it is the old value)');
    }
    finally
    {
        g2ml_ldm_use_new();
        g2ml_ldm_exec("DELETE FROM `tblActivityLog` WHERE JSON_EXTRACT(`logData`, '$.legacy_logUID') = 30001");
        g2ml_ldm_exec("DELETE FROM `tblLegacyImportMap` WHERE `legacyTable` = 'tblActivityLog' AND `legacyKey` = '30001'");
        g2ml_ldm_exec("UPDATE `tblUsers` SET `isActive` = 1 WHERE `username` = 'fx_acme_admin'");
        assert_true(mysqli_select_db(g2ml_ldm_db(), $g2mlLdm['old']));
        g2ml_ldm_exec('DELETE FROM `tblActivityLog` WHERE `logUID` = 30001');
        g2ml_ldm_use_new();
    }
});

// Every history fault the check finds must be found the same way whole and in pieces.
test('#389 every history fault the check finds is found the same way whole and in pieces', function () use (&$g2mlLdm): void
{
    g2ml_ldm_use_new();
    $old      = '`' . $g2mlLdm['old'] . '`.`tblActivityLog`';
    $where    = "JSON_EXTRACT(`logData`, '$.legacy_logUID') = 1001";
    $settings = g2ml_ldm_rows("SELECT `settingUID`, `settingValue` FROM `tblSettings` WHERE `settingID` IN ('retention.activity_log_purge_days', 'retention.enforcement_enabled') AND `settingScope` = 'System'");
    $columns  = [];

    // Collect the names of all the columns of the new history table.
    foreach (g2ml_ldm_rows("SELECT `COLUMN_NAME` AS `c` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = '" . $g2mlLdm['new'] . "' AND `TABLE_NAME` = 'tblActivityLog' AND `COLUMN_NAME` <> 'logUID' ORDER BY `ORDINAL_POSITION`") as $row)
    {
        $columns[] = '`' . $row['c'] . '`';
    }

    // Make the column list and keep a copy of the old and new row, in temporary tables.
    $list = implode(', ', $columns);
    g2ml_ldm_exec('CREATE TEMPORARY TABLE `g2ml_ldm_keep_new` AS SELECT * FROM `tblActivityLog` WHERE ' . $where);
    g2ml_ldm_exec('CREATE TEMPORARY TABLE `g2ml_ldm_keep_old` AS SELECT * FROM ' . $old . ' WHERE `logUID` = 1001');
    $status = function (array $verify): array
    {
        return g2ml_move_find($verify['resultSets'], '4. Activity history')[0];
    };

    try
    {
        // Copied twice: a second new row for the same old row.
        g2ml_ldm_exec('INSERT INTO `tblActivityLog` (' . $list . ') SELECT ' . $list . ' FROM `g2ml_ldm_keep_new`');
        assert_contains('copied twice', (string) $status(g2ml_ldm_verify(true, true))['status']);
        g2ml_ldm_exec('DELETE FROM `tblActivityLog` WHERE ' . $where . ' AND `logUID` NOT IN (SELECT `logUID` FROM `g2ml_ldm_keep_new`)');

        // Not copied: an old row the move has not brought yet.
        g2ml_ldm_exec('INSERT INTO ' . $old . " (`logUID`, `logAction`, `logStatus`, `activityStart`) VALUES (40001, 'api', 'success', '2024-08-02 00:00:00')");
        assert_same('1', (string) $status(g2ml_ldm_verify(true, true))['notCopied']);
        g2ml_ldm_exec('DELETE FROM ' . $old . ' WHERE `logUID` = 40001');

        // Gone: the copied row was deleted here. With the clean-up off nobody knows why; with it on and the row old enough, the clean-up did it.
        g2ml_ldm_exec('DELETE FROM `tblActivityLog` WHERE ' . $where);
        assert_same('1', (string) $status(g2ml_ldm_verify(true, true))['goneForNoKnownReason']);
        g2ml_ldm_exec("UPDATE `tblSettings` SET `settingValue` = '90' WHERE `settingID` = 'retention.activity_log_purge_days' AND `settingScope` = 'System'");
        g2ml_ldm_exec("UPDATE `tblSettings` SET `settingValue` = '1' WHERE `settingID` = 'retention.enforcement_enabled' AND `settingScope` = 'System'");
        assert_same('1', (string) $status(g2ml_ldm_verify(true, true))['deletedByCleanUp']);
        g2ml_ldm_exec('INSERT INTO `tblActivityLog` SELECT * FROM `g2ml_ldm_keep_new`');

        // Copied, but this export does not have it (an older export).
        g2ml_ldm_exec('DELETE FROM ' . $old . ' WHERE `logUID` = 1001');
        assert_same('1', (string) $status(g2ml_ldm_verify(true, true))['copiedButNotInThisExport']);
    }
    finally
    {
        g2ml_ldm_exec('DELETE FROM ' . $old . ' WHERE `logUID` IN (1001, 40001)');
        g2ml_ldm_exec('INSERT INTO ' . $old . ' SELECT * FROM `g2ml_ldm_keep_old`');
        g2ml_ldm_exec('DELETE FROM `tblActivityLog` WHERE ' . $where);
        g2ml_ldm_exec('INSERT INTO `tblActivityLog` SELECT * FROM `g2ml_ldm_keep_new`');
        g2ml_ldm_exec('DROP TEMPORARY TABLE IF EXISTS `g2ml_ldm_keep_new`');
        g2ml_ldm_exec('DROP TEMPORARY TABLE IF EXISTS `g2ml_ldm_keep_old`');

        // Put each retention setting back as it was.
        foreach ($settings as $row)
        {
            $statement = mysqli_prepare(g2ml_ldm_db(), 'UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingUID` = ?');
            mysqli_stmt_bind_param($statement, 'si', $row['settingValue'], $row['settingUID']);
            mysqli_stmt_execute($statement);
            mysqli_stmt_close($statement);
        }
    }

    // The verification must pass again once everything is put back.
    $verify = g2ml_ldm_verify(true);
    assert_true($verify['ok'], 'Put back as it was: ' . $verify['error']);
});

// The check in pieces must never give a wrong answer: tiny ranges, a stop part way, a missing piece and a change under the run.
test('#389 the check in pieces: tiny ranges, a stop part way, a missing piece and a change under the run never give a wrong answer', function () use (&$g2mlLdm): void
{
    g2ml_ldm_use_new();
    $site    = g2ml_ldm_db();
    $old     = $g2mlLdm['old'];
    $sqlDir  = $g2mlLdm['sqlDir'];
    $results = '`' . $old . '`.`g2ml_verify_results`';
    $whole   = g2ml_move_verify($site, $sqlDir, $old, true, true);
    $line    = g2ml_move_find($whole['resultSets'], '5. Overall');
    assert_true($line !== null, 'The file run whole gives an overall line');

    try
    {
        // A run in ranges of 100 history numbers, stopped after a few pieces as a killed request would be.
        $start = g2ml_oldVerifyStart($site, $sqlDir, $old);
        assert_true($start['ok'], $start['message']);
        $options = ['firstSize' => 100, 'targetSeconds' => 0.000001, 'acceptLinks' => true, 'acceptHistory' => true];

        // Run six pieces and stop, as a killed request would.
        for ($index = 0; $index < 6; $index = $index + 1)
        {
            $step = g2ml_oldVerifyStep($site, $sqlDir, $old, $start['runID'], $options);
            assert_true($step['ok'], $step['message']);
        }

        // A fresh connection carries on: nothing kept in the old one is needed, and nothing done is done again.
        $saved = (int) g2ml_ldm_value('SELECT COUNT(*) FROM ' . $results);
        $other = g2ml_test_connect($g2mlLdm['socket'], $g2mlLdm['host'], $g2mlLdm['port'], $g2mlLdm['new'], $g2mlLdm['user'], $g2mlLdm['password']);
        assert_true($other instanceof mysqli, 'A second connection opens');
        mysqli_set_charset($other, 'utf8mb4');
        $step = g2ml_oldVerifyStep($other, $sqlDir, $old, $start['runID'], $options);
        assert_true($step['ok'], $step['message']);
        assert_same($saved + 1, (int) g2ml_ldm_value('SELECT COUNT(*) FROM ' . $results), 'One more piece, none repeated');

        // Count the pieces still to run.
        $steps = 0;

        // Carry on until the run says it is done.
        while (true)
        {
            $step = g2ml_oldVerifyStep($other, $sqlDir, $old, $start['runID'], $options);
            assert_true($step['ok'], $step['message']);

            // Stop when the run is done.
            if ($step['done'] === true)
            {
                break;
            }

            // Count the piece.
            $steps = $steps + 1;
        }

        // Close the second connection.
        $other->close();
        assert_true($steps > 100, 'Ranges of 100 numbers make many pieces (' . $steps . ')');
        assert_true((int) g2ml_ldm_value('SELECT MAX(`rangeTo` - `rangeFrom` + 1) FROM ' . $results . " WHERE `pieceKind` LIKE 'history%'") <= 100, 'No range is larger than asked');
        $report = g2ml_oldVerifyReport($site, $old, $start['runID']);
        assert_true($report['complete'], 'Every piece is in');
        assert_same($whole['resultSets'], $report['resultSets'], 'The same lists and overall line as the file run whole');
        assert_same((string) $line[0]['result'], $report['verdict']);

        // Pressing again after the end changes nothing.
        $after = g2ml_oldVerifyStep($site, $sqlDir, $old, $start['runID'], $options);
        assert_true($after['ok'] && $after['done'], 'Done stays done');

        // Accepting nothing, then everything, works the overall line out again from the saved answers.
        $none = g2ml_oldVerifyAccept($site, $sqlDir, $old, $start['runID'], false, false);
        assert_true($none['ok'], $none['message']);
        $wholeNone = g2ml_move_verify($site, $sqlDir, $old);
        $reportNone = g2ml_oldVerifyReport($site, $old, $start['runID']);
        assert_same(g2ml_move_find($wholeNone['resultSets'], '5. Overall')[0], $reportNone['overall'], 'Not accepted: the same overall line as the file run whole without acceptance');
        $all = g2ml_oldVerifyAccept($site, $sqlDir, $old, $start['runID'], true, true);
        assert_true($all['ok'], $all['message']);
        assert_same((string) $line[0]['result'], g2ml_oldVerifyReport($site, $old, $start['runID'])['verdict'], 'Accepted again: the same as the file run whole');

        // A missing piece: the overall line is refused, never worked out from part of the history.
        $second = g2ml_oldVerifyStart($site, $sqlDir, $old);
        assert_true($second['ok'], $second['message']);
        assert_same('0', g2ml_ldm_value('SELECT COUNT(*) FROM ' . $results . " WHERE `runID` = '" . $start['runID'] . "'"), 'A new run forgets the old one');

        // Run a second run in ranges of 2000, until the history of the new site has been taken.
        while (true)
        {
            $step = g2ml_oldVerifyStep($site, $sqlDir, $old, $second['runID'], ['firstSize' => 2000]);
            assert_true($step['ok'], $step['message']);

            // Stop once the history of the new site has been taken.
            if ($step['kind'] === 'taken')
            {
                break;
            }
        }

        // Delete one of those saved pieces: the run must then refuse to give an overall line.
        g2ml_ldm_exec('DELETE FROM ' . $results . " WHERE `pieceKind` = 'history_new' ORDER BY `rangeFrom` LIMIT 1");
        $refused = g2ml_oldVerifyStep($site, $sqlDir, $old, $second['runID']);
        assert_false($refused['ok'], 'A missing range stops the overall line');
        assert_same('0', g2ml_ldm_value('SELECT COUNT(*) FROM ' . $results . " WHERE `pieceKind` = 'overall'"), 'No overall line was saved');

        // A change under the run: the overall line is refused and the caller is told the data changed.
        $third = g2ml_oldVerifyStart($site, $sqlDir, $old);
        assert_true($third['ok'], $third['message']);
        g2ml_ldm_exec("INSERT INTO `tblLegacyImportSkipped` (`legacyTable`, `legacyKey`, `reason`) VALUES ('tblTestOnly', 'x', 'test-only')");
        $changed = null;

        // Run a third run in ranges of 5000, until it stops or finishes.
        while (true)
        {
            $step = g2ml_oldVerifyStep($site, $sqlDir, $old, $third['runID'], ['firstSize' => 5000]);

            // Keep the step that stopped or finished, and leave the loop.
            if ($step['ok'] !== true || $step['done'] === true)
            {
                $changed = $step;
                break;
            }
        }

        // The run must never finish across a change, and must say the data changed.
        assert_false($changed['ok'], 'A run is never finished across a change');
        assert_true($changed['changed'], 'and says the data changed');
    }
    finally
    {
        g2ml_ldm_use_new();
        g2ml_ldm_exec("DELETE FROM `tblLegacyImportSkipped` WHERE `legacyTable` = 'tblTestOnly'");
        g2ml_ldm_exec('DROP TABLE IF EXISTS ' . $results);
    }

    // Every check in this file must have been run in pieces too.
    assert_true($g2mlLdm['pieced'] >= 20, 'Every check in this file also ran in pieces (' . $g2mlLdm['pieced'] . ')');
    $missing = [];

    // Find each kind of fault that was never planted.
    foreach (['different', 'notCopied', 'copiedButNotInThisExport', 'goneForNoKnownReason', 'cleanedByErasure', 'cleanedByCleanUp', 'deletedByCleanUp', 'copiedTwice', 'oldRowsNeitherBroughtNorListed', 'linkQuestions', 'historyQuestions', 'erasedAddress'] as $kind)
    {
        if (!isset($g2mlLdm['kinds'][$kind]))
        {
            $missing[] = $kind;
        }
    }

    // Every kind of fault must have been planted and compared.
    assert_same('', implode(', ', $missing), 'Both ways were compared on a planted fault of every kind the file finds; not planted');
});

// Both made-up databases must be removed at the end.
test('#317 clean-up: both made-up databases are removed', function () use (&$g2mlLdm): void
{
    g2ml_ldm_exec('DROP DATABASE IF EXISTS `' . $g2mlLdm['new'] . '`');
    g2ml_ldm_exec('DROP DATABASE IF EXISTS `' . $g2mlLdm['old'] . '`');

    // Neither database may still be listed.
    assert_same('0', g2ml_ldm_value(
        "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE `SCHEMA_NAME` IN ('" . $g2mlLdm['new'] . "', '" . $g2mlLdm['old'] . "')"
    ));
});
