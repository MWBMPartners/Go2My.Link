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
 * 🧪 Unit tests — the old MWlink data move's files (#317)
 * ============================================================================
 *
 * Reads the files of the move (no database needed) and fails when one of the
 * #317 rules is broken:
 *   - no file of the move names a database except the old one's stand-in
 *     name, and none switches database with USE;
 *   - every file stops when the wrong database is selected, sets the strict
 *     mode that stops a value from being cut short, and switches off
 *     MariaDB's subquery cache;
 *   - nothing is silently merged or overwritten (no ON DUPLICATE KEY
 *     UPDATE, no INSERT IGNORE, no REPLACE);
 *   - the history copy keeps old keys and IP addresses exactly (D-018);
 *   - the lists dry_run.sql keeps twice are the same both times, and the
 *     test copy of the old tables has exactly the columns it checks;
 *   - the program accepts only safe database names and swaps only the whole
 *     stand-in name.
 * The database test (tests/integration/legacy_data_move_test.php) runs the
 * whole move.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #317
 * ============================================================================
 */

declare(strict_types=1);

// Tell the move program to load its functions only and not to start a move.
if (!defined('G2ML_MOVE_FUNCTIONS_ONLY'))
{
    define('G2ML_MOVE_FUNCTIONS_ONLY', true);
}

require_once dirname(__DIR__, 2) . '/web/_sql/move_old_data.php';

/**
 * Read a file from the repository, failing loudly if it is missing.
 *
 * @param  string $relativePath
 * @return string
 */
function g2ml_ldm_unit_read(string $relativePath): string
{
    $path     = dirname(__DIR__, 2) . '/' . $relativePath;
    $contents = @file_get_contents($path);

    // A file that cannot be read stops the test with a clear message.
    if (!is_string($contents))
    {
        throw new G2mlAssertionError('Missing file: ' . $relativePath);
    }

    return $contents;
}

/**
 * The SQL with every full-line comment removed.
 *
 * @param  string $sql
 * @return string
 */
function g2ml_ldm_unit_statements(string $sql): string
{
    $kept = [];

    // Go through the SQL one line at a time.
    foreach (preg_split('/\R/', $sql) as $line)
    {
        if (str_starts_with(ltrim($line), '--'))
        {
            continue;
        }

        // Keep every line that is not a full-line comment.
        $kept[] = $line;
    }

    return implode("\n", $kept);
}

/**
 * Every copy of a marked list in dry_run.sql (the text between
 * "-- BEGIN LIST: name" and "-- END LIST: name").
 *
 * @param  string $sql
 * @param  string $name
 * @return array<int, string>
 */
function g2ml_ldm_unit_lists(string $sql, string $name): array
{
    $quoted = preg_quote($name, '/');
    preg_match_all('/-- BEGIN LIST: ' . $quoted . '\R(.*?)\R-- END LIST: ' . $quoted . '/s', $sql, $matches);

    return $matches[1];
}

/**
 * The files of the move, plus the check before and after it.
 *
 * @return array<int, string>
 */
function g2ml_ldm_unit_move_files(): array
{
    $files = [];

    // Add the folder to each file of the move.
    foreach (g2ml_move_files() as $relative)
    {
        $files[] = 'web/_sql/' . $relative;
    }

    // The check before the move and the check after it come last.
    $files[] = 'web/_sql/dry_run.sql';
    $files[] = 'web/_sql/verify_old_data_move.sql';

    return $files;
}

// The move's files must be the documented ones, in the documented order.
test('#317: the move\'s files are the documented ones, in the documented order', function (): void
{
    assert_same(
        ['migrations/000_prepare_old_data_move.sql', 'migrations/001_migrate_organisations.sql', 'migrations/002_migrate_users.sql',
         'migrations/003_migrate_categories.sql', 'migrations/004_migrate_shorturls.sql', 'migrations/006_migrate_settings.sql',
         'migrations/008_migrate_account_types.sql', 'migrations/007_migrate_activity_log.sql'],
        g2ml_move_files()
    );

    // The plan document must list every file of the move.
    $plan = g2ml_ldm_unit_read('docs/MIGRATION_PLAN.md');

    // Each file must be named in the plan.
    foreach (g2ml_move_files() as $relative)
    {
        assert_contains('web/_sql/' . $relative, $plan, 'docs/MIGRATION_PLAN.md lists ' . $relative);
    }
});

// No file of the move may name a fixed new database or switch database.
test('#317: no file of the move names a fixed new database or switches database', function (): void
{
    foreach (array_merge(g2ml_ldm_unit_move_files(), ['web/_sql/migrations/044_shared_g2my_codes.sql']) as $file)
    {
        $statements = g2ml_ldm_unit_statements(g2ml_ldm_unit_read($file));

        // Neither the new database name nor a USE line may appear outside comments.
        assert_false(str_contains($statements, 'mwtools_Go2MyLink'), $file . ' names mwtools_Go2MyLink');
        assert_false(preg_match('/^\s*USE\s/mi', $statements) === 1, $file . ' has a USE line');

        // The old database appears only as the stand-in, in backticks or as
        // a quoted name, which the program swaps for the real one.
        preg_match_all('/mwtools_\w+/', $statements, $names);

        // Only the stand-in name for the old database may appear.
        foreach ($names[0] as $name)
        {
            assert_same('mwtools_mwlink', $name, $file . ' names another database');
        }
    }
});

// Every file must stop in the wrong database, be strict, and switch off MariaDB's subquery cache.
test('#317: every file of the move stops in the wrong database, is strict, and switches off MariaDB\'s subquery cache', function (): void
{
    foreach (g2ml_ldm_unit_move_files() as $file)
    {
        $statements = g2ml_ldm_unit_statements(g2ml_ldm_unit_read($file));

        // Each file must hold the stop, the database check and the cache switch.
        assert_contains("SELECT 1 FROM `STOP: ", $statements, $file . ' has a stop');
        assert_contains("DATABASE() <> 'mwtools_mwlink'", $statements, $file . ' refuses the old database');
        assert_contains("'SET SESSION optimizer_switch = ''subquery_cache=off'''", $statements, $file . ' switches off the MariaDB subquery cache');

        // The migration files must also turn on strict mode.
        if (str_contains($file, '/migrations/'))
        {
            assert_contains("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION';", $statements, $file . ' is strict, so nothing is cut short');
        }

        // No file may need a special client feature or privilege.
        assert_false(stripos($statements, 'DELIMITER') !== false, $file . ' must run in any client (no DELIMITER)');
        assert_false(stripos($statements, 'CREATE PROCEDURE') !== false, $file . ' needs no special privilege');
        assert_false(stripos($statements, 'CREATE TEMPORARY') !== false, $file . ' needs no special privilege');
    }
});

// Nothing may be silently merged or overwritten.
test('#317: nothing is silently merged or overwritten', function (): void
{
    foreach (g2ml_ldm_unit_move_files() as $file)
    {
        $statements = g2ml_ldm_unit_statements(g2ml_ldm_unit_read($file));

        // None of the merge-or-overwrite statements may appear, and no existing table may be updated.
        assert_false(stripos($statements, 'ON DUPLICATE KEY') !== false, $file . ' uses ON DUPLICATE KEY UPDATE');
        assert_false(stripos($statements, 'INSERT IGNORE') !== false, $file . ' uses INSERT IGNORE');
        assert_false(preg_match('/\bREPLACE\s+INTO\b/i', $statements) === 1, $file . ' uses REPLACE');
        assert_false(preg_match('/^\s*UPDATE\s+`?tbl(Organisations|Users|Settings|Categories|OrgShortDomains)`?/mi', $statements) === 1, $file . ' changes an existing row');
    }

    // The only UPDATEs are 004's, which fill the empty g2my.link code of a
    // link the move has just brought.
    $links = g2ml_ldm_unit_statements(g2ml_ldm_unit_read('web/_sql/migrations/004_migrate_shorturls.sql'));
    assert_same(2, preg_match_all('/^UPDATE IGNORE `tblShortURLs`/m', $links));
    assert_same(2, substr_count($links, "WHERE  `sharedShortCode` IS NULL"));
});

// The history copy must keep old keys, IP addresses and browser details exactly.
test('#317 D-018: the history copy keeps old keys, IP addresses and browser details exactly', function (): void
{
    $copy = g2ml_ldm_unit_statements(g2ml_ldm_unit_read('web/_sql/migrations/007_migrate_activity_log.sql'));

    // Copied as they are, except for an account already erased here, whose
    // rows arrive in the erased form (D-038, #247).
    $erased = '(`ue`.`userUID` IS NOT NULL AND `ue`.`isActive` = 0)';
    assert_contains("'custAPIKey',          CASE WHEN " . $erased . " AND IFNULL(`old`.`custAPIKey`, '') <> '' THEN '[erased]' ELSE CAST(`old`.`custAPIKey` AS CHAR) END", $copy, 'The old key is copied as it is');
    assert_contains('CASE WHEN ' . $erased . ' THEN NULL ELSE `old`.`logReqUserAgent` END', $copy, 'The browser details are copied as they are');
    assert_contains("CASE WHEN " . $erased . " THEN '0.0.0.0' ELSE IFNULL(`old`.`logReqIP`, '0.0.0.0') END", $copy, 'Only an empty IP address gets a stand-in');
    assert_same(10, substr_count($copy, $erased), 'The erased form is used only for an erased account (the ten values it changes)');
    assert_false(str_contains($copy, "`custAPIKey` = ''"), 'An empty key is not turned into nothing');
    // The one SHA2 looks up the account for userUID; it hashes no copied value.
    $lookup = '`mu`.`legacyKey` = SHA2(CONVERT(`old`.`logUser` USING utf8mb4), 256)';
    assert_contains($lookup, $copy, 'userUID is found from the old username');
    assert_false(preg_match('/SHA2\(|MD5\(|SUBSTRING\(|LEFT\(/', str_replace($lookup, '', $copy)) === 1, 'Nothing copied is hashed or cut short');
    assert_contains('LIMIT 10000', $copy);
});

// The four old history columns must be copied exactly, checked, and the password-like count must show only a number.
test('#317 L2 D-018: the four old history columns are copied exactly into logData, and checked, and the password-like count shows only a number', function (): void
{
    $copy    = g2ml_ldm_unit_statements(g2ml_ldm_unit_read('web/_sql/migrations/007_migrate_activity_log.sql'));
    $dryRun  = g2ml_ldm_unit_read('web/_sql/dry_run.sql');
    $verify  = g2ml_ldm_unit_read('web/_sql/verify_old_data_move.sql');
    $program = g2ml_ldm_unit_read('web/_sql/move_old_data.php');

    // 007 writes each value as the old text, under the old column's name.
    assert_contains("'toolVerBuildTime',    CAST(`old`.`toolVerBuildTime` AS CHAR)", $copy);
    assert_contains("ELSE CAST(`old`.`logReqData` AS CHAR) END", $copy, 'The request data is copied as it is except for an erased account');
    assert_contains("'requestLastUpdate',   CAST(`old`.`requestLastUpdate` AS CHAR)", $copy);
    assert_contains("ELSE CAST(`old`.`logReqIPHex` AS CHAR) END", $copy, 'The hex IP address is copied as it is except for an erased account');
    assert_false(preg_match('/logReqData`[^,]*(SHA2|MD5|SUBSTRING|LEFT|REPLACE)\(/', $copy) === 1, 'The request data is neither hashed nor cut');

    // The check lists the four columns (all four copies of the list) and counts, never shows, the password-like rows.
    foreach (['toolVerBuildTime', 'logReqIPHex', 'logReqData', 'requestLastUpdate'] as $column)
    {
        assert_same(4, substr_count($dryRun, "SELECT 'tblActivityLog', '" . $column . "'"), $column . ' is in every copy of the column list');
        assert_contains('`' . $column . '`', $verify, 'The verification compares ' . $column);
    }

    // The check counts password-like rows and never shows their values.
    assert_contains("REGEXP 'pass|pwd|secret|token|key'", $dryRun);
    assert_contains('@g2ml_dry_accept_request_data', $dryRun);
    assert_false(str_contains($dryRun, 'SELECT `logReqData`'), 'The check never selects a request-data value');
    preg_match('/SELECT \'5\. Old request data with password-like words\'.*?;/s', $dryRun, $shown);
    assert_true(isset($shown[0]), 'The password-like count has its own result');
    assert_false(str_contains($shown[0], 'logReqData'), 'That result names no request data');

    // The option is known and is passed to the check.
    $parsed = g2ml_move_parse_options(['--old-db=old_copy', '--accept-request-data']);
    assert_same('', $parsed['error']);
    assert_true(isset($parsed['options']['accept-request-data']));
    assert_contains('@g2ml_dry_accept_request_data = ', $program);

    // No password, salt or hash column is ever read by the move.
    foreach (['custUserSalt', 'custUserPassHash', 'custPassword'] as $secret)
    {
        assert_false(str_contains($copy, $secret), '007 never reads ' . $secret);
    }
});

// The lists that dry_run.sql keeps more than once must be identical.
test('#317: the lists dry_run.sql keeps more than once are identical', function (): void
{
    $dryRun = g2ml_ldm_unit_read('web/_sql/dry_run.sql');

    // The column list appears four times and every copy is the same.
    $columns = g2ml_ldm_unit_lists($dryRun, 'old columns');
    assert_same(4, count($columns), 'The column list appears four times');
    assert_same($columns[0], $columns[1]);
    assert_same($columns[0], $columns[2]);
    assert_same($columns[0], $columns[3]);

    // The length list appears twice and both copies are the same.
    $lengths = g2ml_ldm_unit_lists($dryRun, 'lengths');
    assert_same(2, count($lengths), 'The length list appears twice');
    assert_same($lengths[0], $lengths[1]);

    // Every variable the length list reads is set by the maxima queries.
    preg_match_all('/@g2ml_dry_len_\w+/', $lengths[0], $read);
    preg_match_all('/INTO\s+((?:@g2ml_dry_len_\w+,?\s*)+);/', $dryRun, $setLists);
    $set = [];

    // Collect the variables that the maxima queries set.
    foreach ($setLists[1] as $list)
    {
        preg_match_all('/@g2ml_dry_len_\w+/', $list, $names);
        $set = array_merge($set, $names[0]);
    }

    // The variables read must be exactly those set, one query each.
    sort($set);
    $readNames = array_values(array_unique($read[0]));
    sort($readNames);
    assert_same($readNames, $set, 'Each length has exactly one maxima query');
});

// The test copy of the old tables must have exactly the columns dry_run.sql checks.
test('#317: the test copy of the old tables has exactly the columns dry_run.sql checks', function (): void
{
    $dryRun  = g2ml_ldm_unit_read('web/_sql/dry_run.sql');
    $fixture = g2ml_ldm_unit_read('tests/fixtures/legacy_mwlink_fixture.sql');

    // Collect the table and column pairs that dry_run.sql checks.
    $columns = g2ml_ldm_unit_lists($dryRun, 'old columns');
    preg_match_all("/SELECT '(tbl\\w+)'(?: AS `oldTable`)?, '(\\w+)'/", $columns[0], $pairs, PREG_SET_ORDER);
    $checked = [];

    // Write each pair as table.column.
    foreach ($pairs as $pair)
    {
        $checked[] = $pair[1] . '.' . $pair[2];
    }

    // There must be 81 checked columns.
    assert_same(81, count($checked));

    // The fixture's CREATE TABLE statements.
    preg_match_all('/CREATE TABLE `(\w+)` \((.*?)\n\) ENGINE/s', $fixture, $tables, PREG_SET_ORDER);
    $inFixture = [];

    // Collect every table.column in the fixture's CREATE TABLE statements.
    foreach ($tables as $table)
    {
        preg_match_all('/^\s+`(\w+)`\s+[A-Z]/m', $table[2], $fields);

        // Add each column of this table.
        foreach ($fields[1] as $field)
        {
            $inFixture[] = $table[1] . '.' . $field;
        }
    }

    // Columns the fixture has on purpose though no script reads them.
    $unread = ['tblCustomers.custUID', 'tblCustomers.custPassword', 'tblSettings.settingsUID', 'tblQRCodes.qrUID', 'tblQRCodes.urlUID', 'tblFixtureDigits.d'];
    $inFixture = array_values(array_diff($inFixture, $unread));

    // Both lists must be the same once sorted.
    sort($checked);
    sort($inFixture);
    assert_same($checked, $inFixture);
});

// The program must accept only safe database names, and swap only the whole stand-in name.
test('#317: the program accepts only safe database names, and swaps only the whole stand-in name', function (): void
{
    assert_true(g2ml_move_valid_name('mwtools_mwlink'));
    assert_true(g2ml_move_valid_name('Old_Export_2026'));
    assert_false(g2ml_move_valid_name(''));
    assert_false(g2ml_move_valid_name('old`; DROP DATABASE x; --'));
    assert_false(g2ml_move_valid_name('old-db'));
    assert_false(g2ml_move_valid_name('old.db'));
    assert_false(g2ml_move_valid_name(str_repeat('a', 65)));

    // Only the whole stand-in name is replaced, not a longer name that starts with it.
    assert_same(
        "SELECT 1 FROM `old_copy`.`tblShortURLs` WHERE 'old_copy' <> DATABASE() AND `mwtools_mwlinkX` = 1",
        g2ml_move_fill_names("SELECT 1 FROM `mwtools_mwlink`.`tblShortURLs` WHERE 'mwtools_mwlink' <> DATABASE() AND `mwtools_mwlinkX` = 1", 'old_copy')
    );
});

// The program must not run from a web page.
test('#317: the program will not run from a web page', function (): void
{
    $program = g2ml_ldm_unit_read('web/_sql/move_old_data.php');

    // It must refuse to run unless it is on the command line, and must not sit in a web folder.
    assert_contains("if (PHP_SAPI !== 'cli')", $program);
    assert_false(str_contains($program, 'public_html'), 'It is not in a web folder');
});

// An unknown or misspelt option must be refused before anything connects.
test('#317 review: an unknown or misspelt option is refused before anything connects', function (): void
{
    $parsed = g2ml_move_parse_options(['--old-db=old_copy', '--stpe=check']);
    assert_same('Unknown option: --stpe', $parsed['error'], 'A misspelt --step must not be ignored (it would run the whole move)');

    // A word that is not an option must also be refused.
    $parsed = g2ml_move_parse_options(['--old-db=old_copy', 'check']);
    assert_same('Not understood: check', $parsed['error']);

    // A full set of valid options must be accepted and read back correctly.
    $parsed = g2ml_move_parse_options(['--old-db=old_copy', '--new-db=new_copy', '--step=check', '--links-owner=Salem874', '--creds=/x', '--write-sql=/y', '--help']);
    assert_same('', $parsed['error']);
    assert_same('check', $parsed['options']['step']);
    assert_same('Salem874', $parsed['options']['links-owner']);
});

/**
 * The tables of a SQL file's CREATE TABLE statements: each table's engine,
 * collation and columns (type, and whether the type has a size in brackets).
 *
 * @param  string $sql
 * @return array<string, array{engine: string, collation: string, columns: array<string, array{type: string, sized: bool}>}>
 */
function g2ml_ldm_unit_tables(string $sql): array
{
    $tables = [];

    // Find each CREATE TABLE statement with its engine and collation.
    preg_match_all('/CREATE TABLE `(\w+)` \((.*?)\n\) ENGINE=(\w+) DEFAULT CHARSET=\w+ COLLATE=(\w+);/s', $sql, $matches, PREG_SET_ORDER);

    // Go through each table.
    foreach ($matches as $match)
    {
        $columns = [];

        // Find each column with its type and whether the type has a size in brackets.
        preg_match_all('/^\s+`(\w+)`\s+([a-z]+)(\([^)]*\))?/m', $match[2], $fields, PREG_SET_ORDER);

        // Go through each column.
        foreach ($fields as $field)
        {
            $sized = false;

            // A type with something in brackets has a size.
            if (isset($field[3]) && $field[3] !== '')
            {
                $sized = true;
            }

            // Remember the column's type and whether it has a size.
            $columns[$field[1]] = ['type' => $field[2], 'sized' => $sized];
        }

        // Remember the table's engine, collation and columns.
        $tables[$match[1]] = ['engine' => $match[3], 'collation' => $match[4], 'columns' => $columns];
    }

    return $tables;
}

/**
 * The seven old tables' columns the move checks, from dry_run.sql's first list:
 * one entry per column, as "table.column", with its kind.
 *
 * @param  string $dryRun
 * @return array<int, array{table: string, column: string, kind: string}>
 */
function g2ml_ldm_unit_checked_columns(string $dryRun): array
{
    $lists  = g2ml_ldm_unit_lists($dryRun, 'old columns');
    $checks = [];

    // Find each table, column and kind named in the first column list.
    preg_match_all('~\'(tbl\w+)\'(?:\s+AS\s+`oldTable`)?,\s*\'(\w+)\'(?:\s+AS\s+`oldColumn`)?,\s*\'([\w-]+)\'~', $lists[0], $matches, PREG_SET_ORDER);

    // Keep one entry for each.
    foreach ($matches as $match)
    {
        $checks[] = ['table' => $match[1], 'column' => $match[2], 'kind' => $match[3]];
    }

    return $checks;
}

// The shape fixture must have the ten old tables, all MyISAM and utf8mb4_unicode_ci, with no DATETIME except in the licence table.
test('#317 L1: the shape fixture has the ten old tables, all MyISAM and utf8mb4_unicode_ci, with no DATETIME except in the licence table', function (): void
{
    $tables = g2ml_ldm_unit_tables(g2ml_ldm_unit_read('tests/fixtures/legacy_mwlink_2026_12_08_shape.sql'));

    // The tables found must be exactly the ten expected ones.
    $names = array_keys($tables);
    sort($names);
    assert_same(
        ['tblActivityLog', 'tblCategories', 'tblCustomerAPIs', 'tblCustomerOrg', 'tblCustomers', 'tblLicenses', 'tblQRCodes', 'tblSettings', 'tblSettingsDictionary', 'tblShortURLs'],
        $names
    );

    // Check each table's engine and collation, and its date columns.
    foreach ($tables as $name => $table)
    {
        assert_same('MyISAM', $table['engine'], $name . ' is MyISAM');
        assert_same('utf8mb4_unicode_ci', $table['collation'], $name . ' is utf8mb4_unicode_ci');

        // The licence table is allowed to use DATETIME.
        if ($name === 'tblLicenses')
        {
            continue;
        }

        // No other column may be a DATETIME.
        foreach ($table['columns'] as $column => $definition)
        {
            assert_false($definition['type'] === 'datetime', $name . '.' . $column . ' is a DATETIME: every date the move reads is a TIMESTAMP (plan section 3, item 2)');
        }
    }
});

// Every column dry_run.sql checks must be in the shape fixture, of a kind the check accepts.
test('#317 L1: every column dry_run.sql checks is in the shape fixture, of a kind the check accepts', function (): void
{
    $dryRun = g2ml_ldm_unit_read('web/_sql/dry_run.sql');
    $tables = g2ml_ldm_unit_tables(g2ml_ldm_unit_read('tests/fixtures/legacy_mwlink_2026_12_08_shape.sql'));
    $checks = g2ml_ldm_unit_checked_columns($dryRun);

    // dry_run.sql must check 81 columns.
    assert_same(81, count($checks), 'dry_run.sql checks 81 columns');

    // The column types allowed for each kind of check.
    $integers = ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'];
    $binaries = ['binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'bit', 'geometry', 'point', 'linestring', 'polygon'];

    // Look at each checked column.
    foreach ($checks as $check)
    {
        $name = $check['table'] . '.' . $check['column'];

        // The table and the column must exist in the fixture.
        assert_true(isset($tables[$check['table']]), 'The fixture has the table ' . $check['table']);
        assert_true(isset($tables[$check['table']]['columns'][$check['column']]), 'The fixture has the column ' . $name);

        // Read the column's type and whether it has a size.
        $type  = $tables[$check['table']]['columns'][$check['column']]['type'];
        $sized = $tables[$check['table']]['columns'][$check['column']]['sized'];

        // A number or flag must be a whole-number type.
        if ($check['kind'] === 'number' || $check['kind'] === 'flag')
        {
            assert_true(in_array($type, $integers, true), $name . ' is a whole number in the fixture');
        }

        // A date must be a TIMESTAMP with no size.
        if ($check['kind'] === 'date' || $check['kind'] === 'exact-date')
        {
            assert_same('timestamp', $type, $name . ' is a TIMESTAMP in the fixture');
            assert_false($sized, $name . ' has no size, so no fractions of a second');
        }

        // A key or text column must not be a binary type.
        if ($check['kind'] === 'key' || $check['kind'] === 'text')
        {
            assert_false(in_array($type, $binaries, true), $name . ' is not binary in the fixture');
        }
    }
});

// The shape fixture must keep the four history columns and never list the password salt or hash.
test('#317 L1: the shape fixture keeps the four history columns, and never lists the old password salt or hash', function (): void
{
    $tables  = g2ml_ldm_unit_tables(g2ml_ldm_unit_read('tests/fixtures/legacy_mwlink_2026_12_08_shape.sql'));
    $checked = [];

    // Collect every table.column that dry_run.sql checks.
    foreach (g2ml_ldm_unit_checked_columns(g2ml_ldm_unit_read('web/_sql/dry_run.sql')) as $check)
    {
        $checked[] = $check['table'] . '.' . $check['column'];
    }

    // The four history columns must be in the fixture.
    foreach (['toolVerBuildTime', 'logReqIPHex', 'logReqData', 'requestLastUpdate'] as $column)
    {
        assert_true(isset($tables['tblActivityLog']['columns'][$column]), 'The fixture has tblActivityLog.' . $column);
    }

    // The password salt, hash and password columns must not be checked.
    foreach (['custUserSalt', 'custUserPassHash', 'custPassword'] as $secret)
    {
        assert_false(in_array('tblCustomers.' . $secret, $checked, true), 'dry_run.sql never lists tblCustomers.' . $secret);
    }
});

// The shape fixture must be invented: example addresses and documentation IP addresses only.
test('#317 L1: the shape fixture is invented: example.com and example.test addresses, documentation IP addresses, no USE or CREATE DATABASE', function (): void
{
    $fixture = g2ml_ldm_unit_read('tests/fixtures/legacy_mwlink_2026_12_08_shape.sql');

    // The fixture must not switch or create databases.
    assert_false(preg_match('/^\s*(USE|CREATE DATABASE)\b/mi', $fixture) === 1, 'The fixture has no USE or CREATE DATABASE line');

    // There must be e-mail addresses, and all must use an invented domain.
    preg_match_all('/[A-Za-z0-9._%+-]+@([A-Za-z0-9.-]+)/', $fixture, $mails);
    assert_true(count($mails[1]) > 0, 'The fixture has e-mail addresses to check');

    // Each e-mail domain must be an example domain.
    foreach ($mails[1] as $domain)
    {
        assert_true(preg_match('/^(?:[a-z0-9-]+\.)*example\.(?:com|test)$/', $domain) === 1, 'E-mail domain ' . $domain . ' is invented');
    }

    // Find every host in a web address.
    preg_match_all('~https?://([^/\s\'"\\\\]+)~', $fixture, $hosts);

    // Each host must be an example domain.
    foreach ($hosts[1] as $host)
    {
        assert_true(preg_match('/^(?:[a-z0-9-]+\.)*example\.(?:com|test|org)$/', $host) === 1, 'Link host ' . $host . ' is invented');
    }

    // Find every IP address.
    preg_match_all('/\b\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}\b/', $fixture, $ips);

    // Each IP address must be in a documentation range.
    foreach ($ips[0] as $ip)
    {
        assert_true(str_starts_with($ip, '198.51.100.') || str_starts_with($ip, '203.0.113.'), 'IP address ' . $ip . ' is in a documentation range');
    }
});

// The batch count and row count in the documents and comments must be the 2026-12-08 ones.
test('#317 L1: the batch count and the row count in the documents and comments are the 2026-12-08 ones', function (): void
{
    $files = [
        'docs/INSTALL.md',
        'docs/MIGRATION_PLAN.md',
        'docs/DATABASE.md',
        'web/_sql/migrations/007_migrate_activity_log.sql',
        'web/_sql/move_old_data.php',
    ];

    // None of the files may still hold the old counts.
    foreach ($files as $file)
    {
        $text = g2ml_ldm_unit_read($file);

        // The old batch and row counts must not appear.
        assert_false(preg_match('/about 43\s*(>\s*)?(runs|batches)|for 429,000|about 429,000|429,611|429K/', $text) === 1, $file . ' still has the old batch or row count');
    }

    // The install guide must hold the new batch count.
    assert_contains('about 63 runs for about 621,000', g2ml_ldm_unit_read('docs/INSTALL.md'), 'docs/INSTALL.md has the 2026-12-08 batch count');
});
