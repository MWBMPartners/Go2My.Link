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
 * 🧪 Integration tests — undoing migrations (#340)
 * ============================================================================
 *
 * Uses two throwaway databases with made-up names and invented data: one
 * filled as the installer fills a new site, and one holding the invented old
 * data for the data move. For each structural migration it runs the undo, the
 * migration, the undo (twice) and the migration again, and compares the
 * database's shape each time. It then puts data in the way and checks the undo
 * refuses and changes nothing.
 *
 * Helper names start g2ml_undo_ so they cannot clash with other test files.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #340
 * ============================================================================
 */

// Types are checked strictly.
declare(strict_types=1);

// $db and the connection settings come from tests/run_integration.php.
if (!isset($db) || !($db instanceof mysqli))
{
    // Without a database there is nothing to test.
    return;
}

// Load the data move's functions without running the program.
if (!defined('G2ML_MOVE_FUNCTIONS_ONLY'))
{
    // Say so.
    define('G2ML_MOVE_FUNCTIONS_ONLY', true);
}

// The move functions.
require_once dirname(__DIR__, 2) . '/web/_sql/move_old_data.php';
// A plain import of the SQL files, to make a site to work on.
require_once dirname(__DIR__) . '/install_support.php';

// A random ending, so two runs cannot use the same names.
$g2mlUndoSuffix = bin2hex(random_bytes(5));
// Everything the tests share.
$g2mlUndo = [
    'new'  => 'g2ml_undo_new_' . $g2mlUndoSuffix,
    'old'  => 'g2ml_undo_old_' . $g2mlUndoSuffix,
    'sql'  => dirname(__DIR__, 2) . '/web/_sql',
    'conn' => g2ml_test_connect($socket, $host, $port, '', $user, $password),
];

/**
 * Run one statement on the tests' own connection.
 *
 * @param  string $sql  The statement.
 * @return array<int, array<int, string|null>>  Its rows, if it has any.
 */
function g2ml_undo_query(string $sql): array
{
    // The shared details.
    global $g2mlUndo;

    // Send it.
    $result = mysqli_query($g2mlUndo['conn'], $sql);

    // A refusal stops the test with the database's reason.
    if ($result === false)
    {
        // Say what failed.
        throw new RuntimeException(mysqli_error($g2mlUndo['conn']) . ' — SQL: ' . $sql);
    }

    // A statement with no rows.
    if ($result === true)
    {
        // Nothing to hand back.
        return [];
    }

    // All the rows.
    $rows = mysqli_fetch_all($result, MYSQLI_NUM);
    // Release them.
    mysqli_free_result($result);

    // Hand them back.
    return $rows;
}

/**
 * The first value of the first row, as text.
 *
 * @param  string $sql  The query.
 * @return string
 */
function g2ml_undo_value(string $sql): string
{
    // Run it.
    $rows = g2ml_undo_query($sql);

    // Hand back the value.
    return (string) $rows[0][0];
}

/**
 * Run a migration or undo file on the selected database. USE lines are left
 * out, so a migration stays in the throwaway database.
 *
 * @param  string $folder  migrations or migrations_undo.
 * @param  string $number  The three-digit number.
 * @return string          The undo's outcome line ('' for a migration).
 */
function g2ml_undo_run(string $folder, string $number): string
{
    // The shared details.
    global $g2mlUndo;

    // The one file with that number.
    $paths = glob($g2mlUndo['sql'] . '/' . $folder . '/' . $number . '_*.sql');
    // It must be there.
    assert_same(1, count($paths), $folder . ' ' . $number);
    // Forget any earlier outcome.
    g2ml_undo_query('SET @g2ml_undo_outcome = NULL');
    // The file without its commented-out blocks (migration 018 has some, and the splitter reads line comments only).
    $sql = (string) preg_replace('#^/\*.*?^\*/#ms', '', (string) file_get_contents($paths[0]));

    // Run each statement in turn.
    foreach (g2ml_test_splitSql($sql) as $statement)
    {
        // The throwaway database stays selected.
        if (preg_match('/^USE\b/i', $statement) === 1)
        {
            // Leave it out.
            continue;
        }

        // Rows a statement prints are read and released.
        g2ml_undo_query($statement);
    }

    // The outcome the undo set.
    $outcome = g2ml_undo_value('SELECT @g2ml_undo_outcome');
    // A file that ran every statement has replaced the unfinished line.
    assert_false(str_starts_with($outcome, 'NOT COMPLETED'), $folder . ' ' . $number . ': ' . $outcome);

    // Hand it back.
    return $outcome;
}

/**
 * Describe the selected database: its shape, and the rows the migrations seed.
 * Column positions are left out, because a column added again can come back in
 * a different place when a later migration's column is still there.
 *
 * @return array<string, array<int, array<int, string|null>>>
 */
function g2ml_undo_snapshot(): array
{
    // Each part and the query that reads it.
    $queries = [
        'database'    => 'SELECT `DEFAULT_COLLATION_NAME` FROM `information_schema`.`SCHEMATA` WHERE `SCHEMA_NAME` = DATABASE()',
        'tables'      => 'SELECT `TABLE_NAME`, `TABLE_TYPE`, `TABLE_COLLATION`, `TABLE_COMMENT` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() ORDER BY 1',
        'columns'     => 'SELECT `TABLE_NAME`, `COLUMN_NAME`, `COLUMN_TYPE`, `IS_NULLABLE`, `COLUMN_DEFAULT`, `EXTRA`, `COLLATION_NAME`, `GENERATION_EXPRESSION` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() ORDER BY 1, 2',
        'indexes'     => 'SELECT `TABLE_NAME`, `INDEX_NAME`, `SEQ_IN_INDEX`, `COLUMN_NAME`, `NON_UNIQUE` FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() ORDER BY 1, 2, 3',
        'constraints' => 'SELECT `TABLE_NAME`, `CONSTRAINT_NAME`, `CONSTRAINT_TYPE` FROM `information_schema`.`TABLE_CONSTRAINTS` WHERE `CONSTRAINT_SCHEMA` = DATABASE() ORDER BY 1, 2',
        'routines'    => 'SELECT `ROUTINE_NAME` FROM `information_schema`.`ROUTINES` WHERE `ROUTINE_SCHEMA` = DATABASE() ORDER BY 1',
        'settings'    => 'SELECT `settingID`, `settingScope`, `settingScopeRef`, `settingValue`, `settingDefault` FROM `tblSettings` ORDER BY 1, 2, 3, 4',
        'tiers'       => 'SELECT * FROM `tblSubscriptionTiers` ORDER BY `tierID`',
    ];
    // The answers.
    $snapshot = [];

    // One part at a time.
    foreach ($queries as $part => $sql)
    {
        // Read it.
        $snapshot[$part] = g2ml_undo_query($sql);
    }

    // Plan values only exist while the pricing tables do.
    if (g2ml_undo_value("SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblTierFeatures'") === '1')
    {
        // Compare them by name, not by row number.
        $snapshot['planValues'] = g2ml_undo_query('SELECT `f`.`featureSlug`, `t`.`tierID`, `t`.`valueBoolean`, `t`.`valueInt`, `t`.`isUnlimited` FROM `tblTierFeatures` AS `t` INNER JOIN `tblFeatures` AS `f` ON `f`.`featureUID` = `t`.`featureUID` ORDER BY 1, 2');
    }

    // The tier rows hold change times, which differ from run to run.
    $snapshot['tiers'] = g2ml_undo_query('SELECT `tierID`, `maxAPIRequestsPerDay`, `tierDescription` FROM `tblSubscriptionTiers` ORDER BY 1');

    // Custom HTML values, while that column exists.
    if (g2ml_undo_value("SELECT COUNT(*) FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblSubscriptionTiers' AND `COLUMN_NAME` = 'hasCustomHTML'") === '1')
    {
        // Add them.
        $snapshot['customHTML'] = g2ml_undo_query('SELECT `tierID`, `hasCustomHTML` FROM `tblSubscriptionTiers` ORDER BY 1');
    }

    // Hand it back.
    return $snapshot;
}

/**
 * Compare two descriptions part by part, so a failure names the part.
 *
 * @param  array<string, mixed> $expected  What it should be.
 * @param  array<string, mixed> $actual    What it is.
 * @param  string               $when      Which step.
 * @return void
 */
function g2ml_undo_same(array $expected, array $actual, string $when): void
{
    // The same parts.
    assert_same(array_keys($expected), array_keys($actual), $when);

    // One at a time.
    foreach ($expected as $part => $rows)
    {
        // Show only the rows that differ.
        $lost = array_diff(array_map('json_encode', $rows), array_map('json_encode', $actual[$part]));
        // And the new ones.
        $new = array_diff(array_map('json_encode', $actual[$part]), array_map('json_encode', $rows));
        // Equal, or say how.
        assert_true($rows === $actual[$part], $when . ' — ' . $part . ' differs. Missing: ' . implode(' ', $lost) . ' Extra: ' . implode(' ', $new));
    }
}

/**
 * Migration, undo, undo again, migration: the shape must come back each time.
 *
 * @param  string $number   The migration.
 * @param  bool   $changes  Whether the undo is expected to change anything.
 * @return void
 */
function g2ml_undo_round_trip(string $number, bool $changes = true): void
{
    // Start from before the migration: today's database already has it.
    g2ml_undo_run('migrations_undo', $number);
    // The shape without it.
    $without = g2ml_undo_snapshot();
    // Run the migration.
    g2ml_undo_run('migrations', $number);
    // The shape with it.
    $with = g2ml_undo_snapshot();

    // An undo that works must make a difference.
    if ($changes)
    {
        // The two shapes differ.
        assert_true($with !== $without, $number . ': the undo changed nothing');
    }

    // Undo it.
    $outcome = g2ml_undo_run('migrations_undo', $number);
    // It must not have refused.
    assert_false(str_starts_with($outcome, 'REFUSED'), $number . ': ' . $outcome);
    // Back to the shape without it.
    g2ml_undo_same($without, g2ml_undo_snapshot(), $number . ' undone');
    // Safe to run twice.
    g2ml_undo_run('migrations_undo', $number);
    // Still the same.
    g2ml_undo_same($without, g2ml_undo_snapshot(), $number . ' undone twice');
    // Run the migration again.
    g2ml_undo_run('migrations', $number);
    // Back to the shape with it.
    g2ml_undo_same($with, g2ml_undo_snapshot(), $number . ' run again');
}

/**
 * Put something in the way, check the undo refuses and changes nothing, then
 * take it away again.
 *
 * @param  string $number  The migration.
 * @param  string $put     Statement that adds the information.
 * @param  string $kept    Query that counts it.
 * @param  string $remove  Statement that takes it away.
 * @return void
 */
function g2ml_undo_refuses(string $number, string $put, string $kept, string $remove): void
{
    // Add it.
    g2ml_undo_query($put);
    // How much there is.
    $count = g2ml_undo_value($kept);
    // There is something to lose.
    assert_true((int) $count > 0, $number . ': nothing was put in the way');
    // The shape before.
    $before = g2ml_undo_snapshot();
    // Try the undo.
    $outcome = g2ml_undo_run('migrations_undo', $number);
    // It says no.
    assert_true(str_starts_with($outcome, 'REFUSED'), $number . ': ' . $outcome);
    // Nothing changed.
    g2ml_undo_same($before, g2ml_undo_snapshot(), $number . ' refused');
    // The information is still there.
    assert_same($count, g2ml_undo_value($kept), $number);
    // Take it away.
    g2ml_undo_query($remove);
}

// The runner has closed its own connection by the end; use the tests' own.
register_shutdown_function(function (): void
{
    // The shared details.
    global $g2mlUndo;

    // Both throwaway databases.
    foreach (['new', 'old'] as $which)
    {
        // Remove it.
        mysqli_query($g2mlUndo['conn'], 'DROP DATABASE IF EXISTS `' . $g2mlUndo[$which] . '`');
    }
});

test('undo (#340) set-up: a new site made as the installer makes it', function () use (&$g2mlUndo): void
{
    // The same character set as a real install.
    g2ml_undo_query('CREATE DATABASE `' . $g2mlUndo['new'] . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    // Select it.
    assert_true(mysqli_select_db($g2mlUndo['conn'], $g2mlUndo['new']));
    // Text is sent as the application sends it.
    assert_true(mysqli_set_charset($g2mlUndo['conn'], 'utf8mb4'));
    // Schema, procedures and seeds.
    $import = g2ml_test_import($g2mlUndo['conn'], $g2mlUndo['sql']);
    // The last line names a failure.
    $last = $import['log'][count($import['log']) - 1];
    // It worked.
    assert_true($import['ok'], $last['file']);
});

test('undo (#340) 042, 043, 045 to 068: undo and run again, newest first', function (): void // One case.
{
    // The redirect lookup reads the column migration 064 adds, so its undo
    // refuses while that lookup is installed (#447). A stand-in takes its place.
    g2ml_undo_query('DROP PROCEDURE IF EXISTS `sp_lookupShortURL`');
    g2ml_undo_query('CREATE PROCEDURE `sp_lookupShortURL`() SELECT 1');
    // The index for "what changed" (#441).
    g2ml_undo_round_trip('068'); // Its round trip.
    // The table for safe retries of API creates (#440). It is empty here.
    g2ml_undo_round_trip('067'); // Its round trip.
    // The withdrawal columns of the API keys (#438).
    g2ml_undo_round_trip('066'); // Only the keys table.
    // The request log's indexes and request id column (#449, #437).
    g2ml_undo_round_trip('065'); // Its round trip: it changes only the log.
    // The full circle for 064 first, then left undone: its rule names columns older undos remove.
    g2ml_undo_round_trip('064');
    g2ml_undo_run('migrations_undo', '064');

    // Empty tables and untouched columns.
    foreach (['063', '062', '061', '060', '059', '058', '057', '056', '055', '054', '053', '051', '050', '047', '046', '045', '043'] as $number)
    {
        // The full circle.
        g2ml_undo_round_trip($number);
    }

    // A new database has no old dead-link address and the old collation is unknown.
    foreach (['048', '042'] as $number)
    {
        // These change nothing.
        g2ml_undo_round_trip($number, false);
    }

    // Statistics rows are removed and put back.
    g2ml_undo_round_trip('049');
    // The clean-up switch goes on and off.
    g2ml_undo_round_trip('052');
});

/**
 * The Enterprise plan's daily API limit as each of the three places holds it,
 * and its description (D-169).
 *
 * @return array{0: string, 1: string, 2: string, 3: string}  Fixed column, plan value, view, description.
 */
function g2ml_undo_enterpriseLimit(): array
{
    // The fixed column and the description.
    $tier = g2ml_undo_query("SELECT `maxAPIRequestsPerDay`, `tierDescription` FROM `tblSubscriptionTiers` WHERE `tierID` = 'enterprise'")[0];
    // The plan value row, as number or "unlimited".
    $value = g2ml_undo_value("SELECT IF(`t`.`isUnlimited` = 1, 'unlimited', `t`.`valueInt`) FROM `tblTierFeatures` AS `t` INNER JOIN `tblFeatures` AS `f` ON `f`.`featureUID` = `t`.`featureUID` WHERE `t`.`tierID` = 'enterprise' AND `f`.`featureSlug` = 'api.requests_per_day'");
    // The view over the plan values.
    $view = g2ml_undo_query("SELECT `maxAPIRequestsPerDay` FROM `vwSubscriptionTierEntitlements` WHERE `tierID` = 'enterprise'")[0][0];

    // The column and the view hold NULL for unlimited.
    $column = $tier[0];

    // Say it in words.
    if ($column === null)
    {
        // The column is unlimited.
        $column = 'unlimited';
    }

    // The same for the view.
    if ($view === null)
    {
        // The view is unlimited.
        $view = 'unlimited';
    }

    // All four.
    return [(string) $column, $value, (string) $view, (string) $tier[1]];
}

/**
 * Put the Enterprise plan back to how it was seeded before D-169, without
 * marking the plan value as edited.
 *
 * @return void
 */
function g2ml_undo_enterpriseOldSeed(): void
{
    // The fixed column and the old words.
    g2ml_undo_query("UPDATE `tblSubscriptionTiers` SET `maxAPIRequestsPerDay` = NULL, `tierDescription` = 'Unlimited everything with dedicated support. For large organisations.' WHERE `tierID` = 'enterprise'");
    // The plan value: unlimited, and its change time equal to its creation time, as a seeded row has.
    g2ml_undo_query("UPDATE `tblTierFeatures` AS `t` INNER JOIN `tblFeatures` AS `f` ON `f`.`featureUID` = `t`.`featureUID` SET `t`.`valueInt` = NULL, `t`.`isUnlimited` = 1, `t`.`updatedAt` = `t`.`createdAt` WHERE `t`.`tierID` = 'enterprise' AND `f`.`featureSlug` = 'api.requests_per_day'");
}

test('D-169: a new site gives Enterprise 75,000 API requests a day, everywhere it is held', function (): void
{
    // The words no longer promise unlimited requests.
    assert_same(['75000', '75000', '75000', 'Unlimited links, domains and pages with dedicated support. For large organisations.'], g2ml_undo_enterpriseLimit());
});

test('D-169: migration 063 changes a seeded Enterprise plan, and can run twice', function (): void
{
    // How a site installed before the change looks.
    g2ml_undo_enterpriseOldSeed();
    // Twice.
    g2ml_undo_run('migrations', '063');
    g2ml_undo_run('migrations', '063');
    // The new number in all three places.
    assert_same(['75000', '75000', '75000'], array_slice(g2ml_undo_enterpriseLimit(), 0, 3));
    // The plan value still looks as seeded, so later undo files do not take it for a person's edit.
    assert_same('0', g2ml_undo_value("SELECT COUNT(*) FROM `tblTierFeatures` WHERE `tierID` = 'enterprise' AND NOT (`updatedAt` <=> `createdAt`)"));
});

test('D-169: migration 063 keeps a number an administrator chose, in either place', function (): void
{
    // Where the plan value row is.
    $row = "UPDATE `tblTierFeatures` AS `t` INNER JOIN `tblFeatures` AS `f` ON `f`.`featureUID` = `t`.`featureUID` SET %s WHERE `t`.`tierID` = 'enterprise' AND `f`.`featureSlug` = 'api.requests_per_day'";

    // A number in the fixed column: neither copy is changed.
    g2ml_undo_enterpriseOldSeed();
    g2ml_undo_query("UPDATE `tblSubscriptionTiers` SET `maxAPIRequestsPerDay` = 12345 WHERE `tierID` = 'enterprise'");
    g2ml_undo_run('migrations', '063');
    assert_same(['12345', 'unlimited', 'unlimited'], array_slice(g2ml_undo_enterpriseLimit(), 0, 3));

    // A number in the plan value: neither copy is changed.
    g2ml_undo_enterpriseOldSeed();
    g2ml_undo_query(sprintf($row, '`t`.`valueInt` = 200000, `t`.`isUnlimited` = 0'));
    g2ml_undo_run('migrations', '063');
    assert_same(['unlimited', '200000', '200000'], array_slice(g2ml_undo_enterpriseLimit(), 0, 3));

    // Unlimited set again by hand (the row was edited): neither copy is changed.
    g2ml_undo_enterpriseOldSeed();
    g2ml_undo_query(sprintf($row, '`t`.`updatedAt` = DATE_ADD(`t`.`createdAt`, INTERVAL 1 DAY)'));
    g2ml_undo_run('migrations', '063');
    assert_same(['unlimited', 'unlimited', 'unlimited'], array_slice(g2ml_undo_enterpriseLimit(), 0, 3));

    // Words somebody rewrote are kept too.
    g2ml_undo_query("UPDATE `tblSubscriptionTiers` SET `tierDescription` = 'Invented words' WHERE `tierID` = 'enterprise'");
    g2ml_undo_run('migrations', '063');
    assert_same('Invented words', g2ml_undo_enterpriseLimit()[3]);

    // The undo keeps a number chosen after the migration.
    g2ml_undo_enterpriseOldSeed();
    g2ml_undo_run('migrations', '063');
    g2ml_undo_query("UPDATE `tblSubscriptionTiers` SET `maxAPIRequestsPerDay` = 80000 WHERE `tierID` = 'enterprise'");
    g2ml_undo_run('migrations_undo', '063');
    assert_same(['80000', '75000', '75000'], array_slice(g2ml_undo_enterpriseLimit(), 0, 3));

    // Put the plan back as a new site has it, for the tests below.
    g2ml_undo_enterpriseOldSeed();
    g2ml_undo_run('migrations', '063');
});

test('D-169: migration 063 does not undo a fixed column set back to empty after it ran', function (): void
{
    // Migrated, then somebody makes the fixed column unlimited again. The plan value still says 75,000.
    g2ml_undo_enterpriseOldSeed();
    g2ml_undo_run('migrations', '063');
    g2ml_undo_query("UPDATE `tblSubscriptionTiers` SET `maxAPIRequestsPerDay` = NULL WHERE `tierID` = 'enterprise'");

    // A second run leaves their choice.
    g2ml_undo_run('migrations', '063');
    assert_same(['unlimited', '75000', '75000'], array_slice(g2ml_undo_enterpriseLimit(), 0, 3));

    // The undo changes neither place, and says so.
    $outcome = g2ml_undo_run('migrations_undo', '063');
    assert_true(str_starts_with($outcome, 'Kept'), $outcome);
    assert_same(['unlimited', '75000', '75000'], array_slice(g2ml_undo_enterpriseLimit(), 0, 3));

    // With both places at 75,000 it undoes both, and a second run has nothing to do.
    g2ml_undo_query("UPDATE `tblSubscriptionTiers` SET `maxAPIRequestsPerDay` = 75000 WHERE `tierID` = 'enterprise'");
    $outcome = g2ml_undo_run('migrations_undo', '063');
    assert_true(str_starts_with($outcome, 'Undone'), $outcome);
    assert_same(['unlimited', 'unlimited', 'unlimited'], array_slice(g2ml_undo_enterpriseLimit(), 0, 3));
    $outcome = g2ml_undo_run('migrations_undo', '063');
    assert_true(str_starts_with($outcome, 'Nothing to undo'), $outcome);

    // Put the plan back as a new site has it, for the tests below.
    g2ml_undo_run('migrations', '063');
    assert_same(['75000', '75000', '75000'], array_slice(g2ml_undo_enterpriseLimit(), 0, 3));
});

test('D-169: an undo of 063 that fails part way changes nothing, and finishes when run again', function (): void
{
    // Both places hold 75,000.
    g2ml_undo_enterpriseOldSeed();
    g2ml_undo_run('migrations', '063');
    // Make the second update, of the plan value, fail.
    g2ml_undo_query("CREATE TRIGGER `g2ml_undo_063_fail` BEFORE UPDATE ON `tblTierFeatures` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'invented failure'");
    // What the failure said.
    $failure = '';

    // The undo stops with the database's error.
    try
    {
        // This cannot finish.
        g2ml_undo_run('migrations_undo', '063');
    }
    catch (Throwable $error)
    {
        // Keep the reason.
        $failure = $error->getMessage();
    }
    finally
    {
        // Later tests must be able to change plan values.
        g2ml_undo_query('DROP TRIGGER `g2ml_undo_063_fail`');
    }

    // It failed for the invented reason, and the outcome says it did not finish.
    assert_contains('invented failure', $failure);
    assert_true(str_starts_with(g2ml_undo_value('SELECT @g2ml_undo_outcome'), 'NOT COMPLETED'));
    // The first update was taken back.
    assert_same(['75000', '75000', '75000'], array_slice(g2ml_undo_enterpriseLimit(), 0, 3));
    // So a second run finishes.
    $outcome = g2ml_undo_run('migrations_undo', '063');
    assert_true(str_starts_with($outcome, 'Undone'), $outcome);
    assert_same(['unlimited', 'unlimited', 'unlimited'], array_slice(g2ml_undo_enterpriseLimit(), 0, 3));
    // Put the plan back as a new site has it, for the tests below.
    g2ml_undo_run('migrations', '063');
});

test('undo (#340) 044 and 009 to 019: undo and run again, newest first', function (): void
{
    // The new database's own short address is verified, which 013's undo rightly protects.
    g2ml_undo_query("UPDATE `tblOrgShortDomains` SET `verificationStatus` = 'pending', `verificationToken` = NULL, `verifiedAt` = NULL, `tlsStatus` = 'none', `isActive` = 0");

    // Newest first.
    foreach (['044', '019', '018', '017', '016', '015', '014', '013', '012', '011', '010', '009'] as $number)
    {
        // The full circle.
        g2ml_undo_round_trip($number);
    }
});

test('undo (#340) 020 and 021: the pricing engine, after its later rows are undone', function (): void
{
    // A new database's pricing rows are all untouched. 021 first.
    g2ml_undo_round_trip('021');
    // 020 will not go while the later rows are there.
    assert_true(str_starts_with(g2ml_undo_run('migrations_undo', '020'), 'REFUSED'));
    // Take the later rows away.
    g2ml_undo_run('migrations_undo', '049');
    // And 021's.
    g2ml_undo_run('migrations_undo', '021');
    // A new site's seed gives plan values to features 020 only registers.
    g2ml_undo_query('DELETE `t` FROM `tblTierFeatures` AS `t` INNER JOIN `tblFeatures` AS `f` ON `f`.`featureUID` = `t`.`featureUID` WHERE `f`.`legacyColumn` IS NULL');
    // The full circle.
    g2ml_undo_round_trip('020');
    // Put the later rows back.
    g2ml_undo_run('migrations', '021');
    // And the statistics rows.
    g2ml_undo_run('migrations', '049');
});

test('undo (#340): an undo refuses, and changes nothing, when information would be lost', function (): void
{
    // Organisation and link used below.
    g2ml_undo_query("INSERT INTO `tblShortURLs` (`orgHandle`, `shortCode`, `destinationURL`) VALUES ('[default]', 'undo-test', 'https://example.test/undo')");
    // Which links are the test's.
    $link = "FROM `tblShortURLs` WHERE `shortCode` = 'undo-test'";
    // Changes that link.
    $set = "UPDATE `tblShortURLs` SET %s WHERE `shortCode` = 'undo-test'";
    // QR record number.
    g2ml_undo_refuses('009', sprintf($set, '`qrCodeExternalID` = 7'), 'SELECT COUNT(`qrCodeExternalID`) ' . $link, sprintf($set, '`qrCodeExternalID` = NULL'));
    // Shared code.
    g2ml_undo_refuses('044', sprintf($set, '`sharedShortCode` = `shortCode`'), 'SELECT COUNT(`sharedShortCode`) ' . $link, sprintf($set, '`sharedShortCode` = NULL'));
    // Staff block.
    g2ml_undo_refuses('046', sprintf($set, "`isActive` = 0, `staffDisableReason` = 'invented'"), 'SELECT COUNT(`staffDisableReason`) ' . $link, sprintf($set, '`staffDisableReason` = NULL'));
    // Kept link.
    g2ml_undo_refuses('047', sprintf($set, '`keptByDeletionRequestUID` = 3'), 'SELECT COUNT(`keptByDeletionRequestUID`) ' . $link, sprintf($set, '`keptByDeletionRequestUID` = NULL'));
    // Verified address.
    g2ml_undo_refuses('013', "UPDATE `tblOrgShortDomains` SET `verificationStatus` = 'verified'", "SELECT COUNT(*) FROM `tblOrgShortDomains` WHERE `verificationStatus` = 'verified'", "UPDATE `tblOrgShortDomains` SET `verificationStatus` = 'pending'");
    // A plan an operator changed.
    g2ml_undo_refuses('016', "UPDATE `tblSubscriptionTiers` SET `hasCustomHTML` = 1 WHERE `tierID` = 'free'", "SELECT COUNT(*) FROM `tblSubscriptionTiers` WHERE `tierID` = 'free' AND `hasCustomHTML` = 1", "UPDATE `tblSubscriptionTiers` SET `hasCustomHTML` = 0 WHERE `tierID` = 'free'");
    // A recorded attempt.
    g2ml_undo_refuses('043', "INSERT INTO `tblFormAttempts` (`formKey`, `ipHash`) VALUES ('contact', REPEAT('a', 64))", 'SELECT COUNT(*) FROM `tblFormAttempts`', 'DELETE FROM `tblFormAttempts`');
    // A daily total.
    g2ml_undo_refuses('050', "INSERT INTO `tblDailyClickCounts` (`orgHandle`, `shortCode`, `statDate`) VALUES ('[default]', 'undo-test', '2026-01-01')", 'SELECT COUNT(*) FROM `tblDailyClickCounts`', 'DELETE FROM `tblDailyClickCounts`');
    // A key's own per-minute limit (#359).
    g2ml_undo_query("INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`) VALUES ('[default]', 'undo-062', 'undo-062@example.invalid', 'x')");
    g2ml_undo_refuses('062', "INSERT INTO `tblAPIKeys` (`userUID`, `orgHandle`, `apiKey`, `apiKeyPrefix`, `perMinuteLimitOverride`) SELECT `userUID`, '[default]', REPEAT('d', 64), 'undo0062', 300 FROM `tblUsers` WHERE `username` = 'undo-062'", "SELECT COUNT(`perMinuteLimitOverride`) FROM `tblAPIKeys` WHERE `apiKeyPrefix` = 'undo0062'", "DELETE FROM `tblAPIKeys` WHERE `apiKeyPrefix` = 'undo0062'");
    g2ml_undo_query("DELETE FROM `tblUsers` WHERE `username` = 'undo-062'");
    // A recorded run.
    g2ml_undo_refuses('051', "INSERT INTO `tblScheduledJobRuns` (`startedAt`, `jobName`, `runResult`) VALUES (NOW(), 'all', 'ok')", 'SELECT COUNT(*) FROM `tblScheduledJobRuns`', 'DELETE FROM `tblScheduledJobRuns`');
    // A saved contact message.
    g2ml_undo_refuses('055', "INSERT INTO `tblContactMessages` (`senderName`, `senderEmail`, `subject`, `messageText`) VALUES ('Invented', 'invented@example.com', '', 'Invented')", 'SELECT COUNT(*) FROM `tblContactMessages`', 'DELETE FROM `tblContactMessages`');
    // A recorded acceptance of the Terms.
    g2ml_undo_refuses('056', "INSERT INTO `tblUsers` (`email`, `username`, `passwordHash`, `termsVersion`) VALUES ('undo-056@example.invalid', 'undo-056', 'x', '1.0')", "SELECT COUNT(*) FROM `tblUsers` WHERE `username` = 'undo-056' AND `termsVersion` IS NOT NULL", "DELETE FROM `tblUsers` WHERE `username` = 'undo-056'");
    // A saved display choice.
    g2ml_undo_refuses('054', "INSERT INTO `tblUsers` (`email`, `username`, `passwordHash`, `displayPrefs`) VALUES ('undo-054@example.invalid', 'undo-054', 'x', 'dark.auto.standard.auto')", "SELECT COUNT(*) FROM `tblUsers` WHERE `username` = 'undo-054' AND `displayPrefs` IS NOT NULL", "DELETE FROM `tblUsers` WHERE `username` = 'undo-054'");
    // A kept sign-in that is still on (#368): needs an account to belong to.
    g2ml_undo_query("INSERT INTO `tblUsers` (`email`, `username`, `passwordHash`) VALUES ('undo-058@example.invalid', 'undo-058', 'x')");
    g2ml_undo_refuses('058', "INSERT INTO `tblUserSessions` (`userUID`, `sessionToken`, `expiresAt`, `isActive`, `staysSignedIn`) SELECT `userUID`, REPEAT('5', 64), DATE_ADD(NOW(), INTERVAL 1 DAY), 1, 1 FROM `tblUsers` WHERE `username` = 'undo-058'", 'SELECT COUNT(*) FROM `tblUserSessions` WHERE `staysSignedIn` = 1', 'DELETE FROM `tblUserSessions` WHERE `sessionToken` = REPEAT(\'5\', 64)');
    // An ended or unticked sign-in is no reason to refuse.
    g2ml_undo_query("INSERT INTO `tblUserSessions` (`userUID`, `sessionToken`, `expiresAt`, `isActive`, `staysSignedIn`) SELECT `userUID`, REPEAT('6', 64), DATE_ADD(NOW(), INTERVAL 1 DAY), 0, 1 FROM `tblUsers` WHERE `username` = 'undo-058'");
    // The undo goes ahead.
    assert_true(str_starts_with(g2ml_undo_run('migrations_undo', '058'), 'Undone'));
    // And the migration puts the columns back, every sign-in unticked.
    g2ml_undo_run('migrations', '058');
    // Remove the account and its sign-ins.
    g2ml_undo_query("DELETE FROM `tblUsers` WHERE `username` = 'undo-058'");
    // A deletion request that records which organisation its answer is about (#379): needs an account to belong to.
    g2ml_undo_query("INSERT INTO `tblUsers` (`email`, `username`, `passwordHash`) VALUES ('undo-059@example.invalid', 'undo-059', 'x')");
    g2ml_undo_refuses('059', "INSERT INTO `tblDataDeletionRequests` (`userUID`, `requestType`, `orgChoice`, `orgChoiceOrgHandle`) SELECT `userUID`, 'deletion', 'remove', '[default]' FROM `tblUsers` WHERE `username` = 'undo-059'", 'SELECT COUNT(*) FROM `tblDataDeletionRequests` WHERE `orgChoiceOrgHandle` IS NOT NULL', 'UPDATE `tblDataDeletionRequests` SET `orgChoiceOrgHandle` = NULL');
    // A left organisation the person asked to have removed, and when an answer was given (D-113, D-115).
    g2ml_undo_refuses('059', "UPDATE `tblDataDeletionRequests` AS `r` INNER JOIN `tblUsers` AS `u` ON `u`.`userUID` = `r`.`userUID` SET `r`.`orgChoiceLeftOrgs` = '[]' WHERE `u`.`username` = 'undo-059'", 'SELECT COUNT(*) FROM `tblDataDeletionRequests` WHERE `orgChoiceLeftOrgs` IS NOT NULL', 'UPDATE `tblDataDeletionRequests` SET `orgChoiceLeftOrgs` = NULL');
    g2ml_undo_refuses('059', "UPDATE `tblDataDeletionRequests` AS `r` INNER JOIN `tblUsers` AS `u` ON `u`.`userUID` = `r`.`userUID` SET `r`.`orgChoiceAnsweredAt` = NOW() WHERE `u`.`username` = 'undo-059'", 'SELECT COUNT(*) FROM `tblDataDeletionRequests` WHERE `orgChoiceAnsweredAt` IS NOT NULL', 'UPDATE `tblDataDeletionRequests` SET `orgChoiceAnsweredAt` = NULL');
    // When a question was asked (D-119).
    g2ml_undo_refuses('059', "UPDATE `tblDataDeletionRequests` AS `r` INNER JOIN `tblUsers` AS `u` ON `u`.`userUID` = `r`.`userUID` SET `r`.`orgChoiceAskedAt` = NOW() WHERE `u`.`username` = 'undo-059'", 'SELECT COUNT(*) FROM `tblDataDeletionRequests` WHERE `orgChoiceAskedAt` IS NOT NULL', 'UPDATE `tblDataDeletionRequests` SET `orgChoiceAskedAt` = NULL');
    // When somebody joined an organisation (D-115).
    g2ml_undo_refuses('059', "UPDATE `tblOrganisations` SET `lastJoinedAt` = NOW() WHERE `orgHandle` = '[default]'", 'SELECT COUNT(*) FROM `tblOrganisations` WHERE `lastJoinedAt` IS NOT NULL', 'UPDATE `tblOrganisations` SET `lastJoinedAt` = NULL');
    // A request with no organisation recorded is no reason to refuse.
    assert_true(str_starts_with(g2ml_undo_run('migrations_undo', '059'), 'Undone'));
    // And the migration puts the column back, empty.
    g2ml_undo_run('migrations', '059');
    // Remove the request, then the account.
    g2ml_undo_query("DELETE `r` FROM `tblDataDeletionRequests` AS `r` INNER JOIN `tblUsers` AS `u` ON `u`.`userUID` = `r`.`userUID` WHERE `u`.`username` = 'undo-059'");
    g2ml_undo_query("DELETE FROM `tblUsers` WHERE `username` = 'undo-059'");
    // A recorded upgrade step, and a recorded run (#383, W3).
    g2ml_undo_refuses('060', "INSERT INTO `tblUpgradeLedger` (`stepID`, `stepKind`, `fileName`, `stepStatus`, `recordedAt`) VALUES ('migration:undo-test', 'migration', 'undo-test.sql', 'done', UTC_TIMESTAMP())", 'SELECT COUNT(*) FROM `tblUpgradeLedger`', 'DELETE FROM `tblUpgradeLedger`');
    g2ml_undo_refuses('060', "INSERT INTO `tblUpgradeRuns` (`lockSlot`, `lockTokenHash`, `startedAt`, `heartbeatAt`) VALUES (1, REPEAT('b', 64), UTC_TIMESTAMP(), UTC_TIMESTAMP())", 'SELECT COUNT(*) FROM `tblUpgradeRuns`', 'DELETE FROM `tblUpgradeRuns`');
    // A history row whose short code would be cut short by the old size (#402).
    g2ml_undo_refuses('061', "INSERT INTO `tblActivityLog` (`logAction`, `shortCode`, `ipAddress`) VALUES ('undo-061', REPEAT('c', 51), '198.51.100.61')", "SELECT COUNT(*) FROM `tblActivityLog` WHERE CHAR_LENGTH(`shortCode`) > 50", "DELETE FROM `tblActivityLog` WHERE `logAction` = 'undo-061'");
    // And one whose method would be (#402).
    g2ml_undo_refuses('061', "INSERT INTO `tblActivityLog` (`logAction`, `requestMethod`, `ipAddress`) VALUES ('undo-061', REPEAT('M', 11), '198.51.100.61')", "SELECT COUNT(*) FROM `tblActivityLog` WHERE CHAR_LENGTH(`requestMethod`) > 10", "DELETE FROM `tblActivityLog` WHERE `logAction` = 'undo-061'");
    // A person named for a test site (#357).
    g2ml_undo_refuses('057', "INSERT INTO `tblTestCopyAccess` (`userUID`, `copyName`) VALUES (1, 'alpha')", 'SELECT COUNT(*) FROM `tblTestCopyAccess`', 'DELETE FROM `tblTestCopyAccess`');
    // A test copy difference.
    g2ml_undo_refuses('053', "INSERT INTO `tblTestCopyValues` (`copyName`, `dataKind`, `rowKey`, `changedColumns`) VALUES ('alpha', 'setting', 'System|invented', '{}')", 'SELECT COUNT(*) FROM `tblTestCopyValues`', 'DELETE FROM `tblTestCopyValues`');
    // An edited feature stops the whole pricing undo.
    g2ml_undo_refuses('020', "INSERT INTO `tblFeatures` (`featureSlug`, `featureName`) VALUES ('invented.extra', 'Invented')", "SELECT COUNT(*) FROM `tblFeatures` WHERE `featureSlug` = 'invented.extra'", "DELETE FROM `tblFeatures` WHERE `featureSlug` = 'invented.extra'");
});

test('undo (#447) 064: refused while a link is erased, while an erasure is recorded, and while the lookup reads the column', function (): void
{
    // Put the migration back.
    g2ml_undo_run('migrations', '064');
    // A link to erase.
    g2ml_undo_query("INSERT INTO `tblShortURLs` (`orgHandle`, `shortCode`, `isActive`) VALUES ('[default]', 'undo-064', 0)");
    // An erased link.
    g2ml_undo_refuses('064', "UPDATE `tblShortURLs` SET `erasedAt` = NOW() WHERE `shortCode` = 'undo-064'", 'SELECT COUNT(`erasedAt`) FROM `tblShortURLs`', "UPDATE `tblShortURLs` SET `erasedAt` = NULL WHERE `shortCode` = 'undo-064'");
    // A record of an erasure.
    g2ml_undo_refuses('064', "INSERT INTO `tblLinkErasures` (`urlUID`, `orgHandle`, `shortCode`, `erasedAt`) VALUES (1, '[default]', 'undo-064', NOW())", 'SELECT COUNT(*) FROM `tblLinkErasures`', 'DELETE FROM `tblLinkErasures`');
    // A lookup that still reads the column.
    g2ml_undo_query('DROP PROCEDURE `sp_lookupShortURL`');
    g2ml_undo_refuses('064', 'CREATE PROCEDURE `sp_lookupShortURL`() SELECT `erasedAt` FROM `tblShortURLs` LIMIT 1', "SELECT COUNT(*) FROM `information_schema`.`ROUTINES` WHERE `ROUTINE_SCHEMA` = DATABASE() AND `ROUTINE_NAME` = 'sp_lookupShortURL'", 'DROP PROCEDURE `sp_lookupShortURL`');
    // With none of the three, it goes ahead.
    assert_true(str_starts_with(g2ml_undo_run('migrations_undo', '064'), 'Undone'));
    // Remove the link.
    g2ml_undo_query("DELETE FROM `tblShortURLs` WHERE `shortCode` = 'undo-064'");
});

test('undo (#449, #437) 065: refused while the log holds a request id', function (): void // One case.
{
    // Put the migration back.
    g2ml_undo_run('migrations', '065'); // The column and indexes.
    // A logged call with an id.
    g2ml_undo_refuses('065', "INSERT INTO `tblAPIRequestLog` (`endpoint`, `httpMethod`, `responseCode`, `ipAddress`, `requestId`) VALUES ('/api/v1/ping', 'GET', 200, '127.0.0.1', 'abcdabcdabcdabcd')", 'SELECT COUNT(`requestId`) FROM `tblAPIRequestLog`', "DELETE FROM `tblAPIRequestLog` WHERE `requestId` = 'abcdabcdabcdabcd'"); // The id is what would be lost.
    // With none, it goes ahead.
    assert_true(str_starts_with(g2ml_undo_run('migrations_undo', '065'), 'Undone')); // As expected.
});

test('undo (#438) 066: refused while a key holds when or by whom it was withdrawn', function (): void // One case.
{
    // Put the migration back.
    g2ml_undo_run('migrations', '066'); // The columns, index and link.
    // An invented owner and a withdrawn key.
    g2ml_undo_query("INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `role`) VALUES ('[default]', 'undo066', 'undo066@example.com', 'x', 'User')"); // The owner.
    g2ml_undo_query("INSERT INTO `tblAPIKeys` (`userUID`, `orgHandle`, `apiKey`, `apiKeyPrefix`, `keyName`) SELECT `userUID`, '[default]', 'undo-066', 'undo066', 'Undo' FROM `tblUsers` WHERE `username` = 'undo066'"); // The key.
    g2ml_undo_refuses('066', "UPDATE `tblAPIKeys` SET `revokedAt` = '2026-01-02 03:04:05' WHERE `apiKey` = 'undo-066'", 'SELECT COUNT(`revokedAt`) FROM `tblAPIKeys`', "UPDATE `tblAPIKeys` SET `revokedAt` = NULL WHERE `apiKey` = 'undo-066'"); // The date is what would be lost.
    // With none, it goes ahead.
    assert_true(str_starts_with(g2ml_undo_run('migrations_undo', '066'), 'Undone')); // As expected.
    // Remove the invented rows.
    g2ml_undo_query("DELETE FROM `tblUsers` WHERE `username` = 'undo066'"); // The key goes with its owner.
});

test('undo (#440) 067: refused while the table holds a row', function (): void // One case.
{
    // Put the migration back.
    g2ml_undo_run('migrations', '067'); // The table.
    // A kept record.
    g2ml_undo_refuses('067', "INSERT INTO `tblAPIIdempotency` (`keyHash`, `requestHash`, `state`, `expiresAt`) VALUES ('undo-067', 'undo-067', 'released', NOW())", 'SELECT COUNT(*) FROM `tblAPIIdempotency`', "DELETE FROM `tblAPIIdempotency` WHERE `keyHash` = 'undo-067'"); // The row is what would be lost.
    // With none, it goes ahead.
    assert_true(str_starts_with(g2ml_undo_run('migrations_undo', '067'), 'Undone')); // As expected.
});

test('undo (#340) 021 and 049: a plan value somebody changed is kept', function (): void
{
    // The Free plan's two values.
    $where = "`tierID` = 'free' AND `featureUID` IN (SELECT `featureUID` FROM `tblFeatures` WHERE `featureSlug` IN ('analytics.retention_days', 'linkspage.analytics_retention_days'))";
    // An operator raises both.
    g2ml_undo_query('UPDATE `tblTierFeatures` SET `valueInt` = 45 WHERE ' . $where);
    // Undo both.
    g2ml_undo_run('migrations_undo', '049');
    // The other one.
    g2ml_undo_run('migrations_undo', '021');
    // Both changed rows are still there.
    assert_same('2', g2ml_undo_value('SELECT COUNT(*) FROM `tblTierFeatures` WHERE `valueInt` = 45'));
    // The feature the kept row uses is still there.
    assert_same('1', g2ml_undo_value("SELECT COUNT(*) FROM `tblFeatures` WHERE `featureSlug` = 'linkspage.analytics_retention_days'"));
});

test('undo (#340) 000 to 008: after the data move, nothing is lost; only unchanged account types go', function () use (&$g2mlUndo): void
{
    // Start again from a clean new site.
    g2ml_undo_query('DROP DATABASE `' . $g2mlUndo['new'] . '`');
    // Make it.
    g2ml_undo_query('CREATE DATABASE `' . $g2mlUndo['new'] . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    // The invented old database.
    g2ml_undo_query('CREATE DATABASE `' . $g2mlUndo['old'] . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci');
    // Fill the old one.
    assert_true(mysqli_select_db($g2mlUndo['conn'], $g2mlUndo['old']));
    // From the fixture.
    $filled = g2ml_move_run_sql($g2mlUndo['conn'], (string) file_get_contents(dirname(__DIR__) . '/fixtures/legacy_mwlink_fixture.sql'));
    // It worked.
    assert_true($filled['ok'], $filled['error']);
    // Fill the new one.
    assert_true(mysqli_select_db($g2mlUndo['conn'], $g2mlUndo['new']));
    // As the installer does.
    assert_true(g2ml_test_import($g2mlUndo['conn'], $g2mlUndo['sql'])['ok']);
    // Before any move the record tables can be made.
    g2ml_undo_run('migrations', '000');
    // Undo the empty tables.
    assert_true(str_starts_with(g2ml_undo_run('migrations_undo', '000'), 'Undone'));
    // Twice is safe.
    assert_true(str_starts_with(g2ml_undo_run('migrations_undo', '000'), 'Nothing'));
    // The whole move, with no named link owner.
    $moved = g2ml_move_move($g2mlUndo['conn'], $g2mlUndo['sql'], $g2mlUndo['old'], null);
    // It worked.
    assert_true($moved['ok'], $moved['error']);
    // Counts every table the move writes to.
    $counts = function (): array
    {
        // The answers.
        $found = [];

        // Each table.
        foreach (['tblOrganisations', 'tblOrgShortDomains', 'tblUsers', 'tblCategories', 'tblShortURLs', 'tblSettings', 'tblActivityLog', 'tblLegacyImportMap', 'tblLegacyImportSkipped', 'tblUserAccountTypes'] as $table)
        {
            // Its row count.
            $found[$table] = g2ml_undo_value('SELECT COUNT(*) FROM `' . $table . '`');
        }

        // Hand them back.
        return $found;
    };
    // After the move.
    $after = $counts();
    // One grant is changed by hand, so it must be kept.
    // Pick the newest grant, which belongs to a moved account.
    $changed = g2ml_undo_value('SELECT MAX(`userAccountTypeUID`) FROM `tblUserAccountTypes`');
    // Revoke it.
    g2ml_undo_query('UPDATE `tblUserAccountTypes` SET `isActive` = 0 WHERE `userAccountTypeUID` = ' . (int) $changed);
    // Undo 008.
    assert_true(str_starts_with(g2ml_undo_run('migrations_undo', '008'), 'Undone'));
    // Some grants went.
    assert_true((int) $counts()['tblUserAccountTypes'] < (int) $after['tblUserAccountTypes']);
    // The changed one stayed.
    assert_same('1', g2ml_undo_value('SELECT COUNT(*) FROM `tblUserAccountTypes` WHERE `userAccountTypeUID` = ' . (int) $changed));
    // After the first undo.
    $once = $counts();
    // Twice is safe.
    g2ml_undo_run('migrations_undo', '008');
    // Nothing more went.
    assert_same($once, $counts());

    // Every other step of the move.
    foreach (['007', '006', '004', '003', '002', '001', '000'] as $number)
    {
        // It refuses.
        assert_true(str_starts_with(g2ml_undo_run('migrations_undo', $number), 'REFUSED'), $number);
        // And changes no row.
        assert_same($once, $counts(), $number);
    }

    // Running the move again puts the grants back and adds nothing else.
    $again = g2ml_move_move($g2mlUndo['conn'], $g2mlUndo['sql'], $g2mlUndo['old'], null);
    // It worked.
    assert_true($again['ok'], $again['error']);
    // Everything is as it was.
    assert_same($after, $counts());
});
