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
 * Unit tests — does the old MWlink database fit the move? (L4, D-131)
 * ============================================================================
 *
 * No database server is needed. The check is a pure function over a catalogue
 * (the old server's list of tables and columns) given as an array, so these
 * tests build that array from the invented fixture
 * tests/fixtures/legacy_mwlink_2026_12_08_shape.sql, change it in small ways,
 * and look at the result. Reading the catalogue from a real server (the SQL
 * text and the read-only transaction) waits for the two-server Docker tests of
 * work item L6; here only the statements' passing the read-only guard is
 * checked.
 *
 * All names and values are invented.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (L4)
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/setup/old_source_fit.php';

/**
 * The invented 2026-12-08 fixture as a catalogue, the shape the check reads.
 *
 * @return array<string, mixed>
 */
function g2mlOldFitTest_catalogue(): array
{
    $sql = (string) file_get_contents(dirname(__DIR__) . '/fixtures/legacy_mwlink_2026_12_08_shape.sql');

    // Start the lists of table rows and column rows.
    $tableRows  = [];
    $columnRows = [];

    // Find every table in the fixture file.
    preg_match_all('/CREATE TABLE `(\w+)` \((.*?)\n\) ENGINE=(\w+) DEFAULT CHARSET=\w+ COLLATE=(\w+);/s', $sql, $tables, PREG_SET_ORDER);

    // Go through each table found.
    foreach ($tables as $table)
    {
        $tableRows[] = ['tableName' => $table[1], 'engine' => $table[3], 'collation' => $table[4], 'roughRows' => '3'];

        // Find every column in the table.
        preg_match_all('/^\s+`(\w+)`\s+([a-z]+)(\([^)]*\))?/m', $table[2], $fields, PREG_SET_ORDER);

        // Start counting the column positions.
        $position = 0;

        // Go through each column.
        foreach ($fields as $field)
        {
            $position = $position + 1;
            $suffix   = '';

            // Use the column's size or values part when it has one.
            if (isset($field[3]))
            {
                $suffix = $field[3];
            }

            // Add the column's row.
            $columnRows[] = [
                'tableName'    => $table[1],
                'columnName'   => $field[1],
                'columnType'   => $field[2] . $suffix,
                'dataType'     => $field[2],
                'characterSet' => 'utf8mb4',
                'collation'    => 'utf8mb4_unicode_ci',
                'precision'    => null,
                'position'     => (string) $position,
            ];
        }
    }

    return g2ml_oldSourceFitBuildCatalogue([['schemaName' => 'old_example_db']], $tableRows, $columnRows);
}

/**
 * The check on the fixture, with optional changes to the catalogue.
 *
 * @param  callable|null $change  Called with the catalogue by reference.
 * @param  array<int, string> $accepted
 * @return array<string, mixed>
 */
function g2mlOldFitTest_check(?callable $change = null, array $accepted = []): array
{
    $catalogue = g2mlOldFitTest_catalogue();

    // Let the test change the catalogue when it asks to.
    if ($change !== null)
    {
        $change($catalogue);
    }

    // Read the list of columns to be copied.
    $list = g2ml_oldSourceFitReadList();

    // Check: The list in dry_run.sql can be read
    assert_true($list['ok'], 'The list in dry_run.sql can be read');

    return g2ml_oldSourceFitCheck($catalogue, $list['columns'], $accepted);
}

// Test: L4: the list is read from dry_run.sql at run time, 81 columns in 7 tables
test('L4: the list is read from dry_run.sql at run time, 81 columns in 7 tables', function (): void
{
    $list = g2ml_oldSourceFitReadList();

    // Check the results.
    assert_true($list['ok']);
    assert_same(81, count($list['columns']));

    // Collect the table names in the list.
    $tables = [];

    // Go through each column in the list.
    foreach ($list['columns'] as $entry)
    {
        $tables[$entry['table']] = true;
    }

    // Sort the table names and check them.
    $names = array_keys($tables);
    sort($names);
    assert_same(['tblActivityLog', 'tblCategories', 'tblCustomerOrg', 'tblCustomers', 'tblSettings', 'tblSettingsDictionary', 'tblShortURLs'], $names);
});

// Test: L4: the list reader agrees with the file, column by column
test('L4: the list reader agrees with the file, column by column', function (): void
{
    $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/dry_run.sql');
    preg_match('/-- BEGIN LIST: old columns\R(.*?)\R-- END LIST: old columns/s', $sql, $block);
    $expected = substr_count($block[1], 'UNION ALL') + 1;

    // Check the results.
    assert_same($expected, count(g2ml_oldSourceFitReadList()['columns']));
});

// Test: L4: a changed list file is followed (no copy of the list in PHP)
test('L4: a changed list file is followed (no copy of the list in PHP)', function (): void
{
    $path = tempnam(sys_get_temp_dir(), 'g2ml_fit_');
    file_put_contents($path, "x\n-- BEGIN LIST: old columns\n SELECT 'tblA' AS `oldTable`, 'colOne' AS `oldColumn`, 'text' AS `kind`\n UNION ALL SELECT 'tblA', 'colTwo', 'number'\n-- END LIST: old columns\n");

    // Read the list from the file, then remove the file.
    $list = g2ml_oldSourceFitReadList($path);
    unlink($path);

    // Check the results.
    assert_true($list['ok']);
    assert_same([['table' => 'tblA', 'column' => 'colOne', 'kind' => 'text'], ['table' => 'tblA', 'column' => 'colTwo', 'kind' => 'number']], $list['columns']);
});

// Test: L4: a list holding a password column, a never-copied table, a bad name, a bad kind or a repeat is refused
test('L4: a list holding a password column, a never-copied table, a bad name, a bad kind or a repeat is refused', function (): void
{
    $cases = [
        "'tblCustomers', 'custUserPassHash', 'text'",
        "'tblCustomers', 'custUserSalt', 'text'",
        "'tblCustomers', 'custPassword', 'text'",
        "'tblCustomers', 'someSecretValue', 'text'",
        "'tblCustomerAPIs', 'apiName', 'text'",
        "'tblLicenses', 'licenseName', 'text'",
        "'tblQRCodes', 'qrName', 'text'",
        "'tblA', 'bad`name', 'text'",
        "'tblA', 'col one', 'text'",
        "'tblA', 'colOne', 'sideways'",
    ];

    // Check that each bad list is refused.
    foreach ($cases as $case)
    {
        $path = tempnam(sys_get_temp_dir(), 'g2ml_fit_');
        file_put_contents($path, "-- BEGIN LIST: old columns\n SELECT " . $case . "\n-- END LIST: old columns\n");

        // Read the list from the file, then remove the file.
        $list = g2ml_oldSourceFitReadList($path);
        unlink($path);

        // Check the results.
        assert_false($list['ok'], 'Refused: ' . $case);
        assert_same([], $list['columns']);
    }

    // Check that the same column twice is refused.
    $path = tempnam(sys_get_temp_dir(), 'g2ml_fit_');
    file_put_contents($path, "-- BEGIN LIST: old columns\n SELECT 'tblA', 'colOne', 'text'\n UNION ALL SELECT 'tblA', 'COLONE', 'text'\n-- END LIST: old columns\n");
    assert_false(g2ml_oldSourceFitReadList($path)['ok'], 'The same column twice is refused');
    unlink($path);

    // Check: A missing file is refused
    assert_false(g2ml_oldSourceFitReadList('/nonexistent/path/dry_run.sql')['ok'], 'A missing file is refused');
});

// Test: L4: the real list never holds a password, salt, hash or secret-looking column, or a never-copied table
test('L4: the real list never holds a password, salt, hash or secret-looking column, or a never-copied table', function (): void
{
    foreach (g2ml_oldSourceFitReadList()['columns'] as $entry)
    {
        assert_false(g2ml_oldSourceFitIsForbidden($entry['table'], $entry['column']), $entry['table'] . '.' . $entry['column']);
    }

    // Check the results.
    assert_true(g2ml_oldSourceFitIsForbidden('tblCustomers', 'custUserPassHash'));
    assert_true(g2ml_oldSourceFitIsForbidden('tblCustomers', 'CUSTUSERSALT'));
    assert_true(g2ml_oldSourceFitIsForbidden('tblCustomers', 'custPassword'));
    assert_true(g2ml_oldSourceFitIsForbidden('tblCustomerAPIs', ''));
    assert_true(g2ml_oldSourceFitIsForbidden('tblLicenses', 'anything'));
    assert_true(g2ml_oldSourceFitIsForbidden('tblQRCodes', 'anything'));
});

// Test: L4: the 2026-12-08 shape fits, with the allow-list of 81 columns and none of the left-behind ones
test('L4: the 2026-12-08 shape fits, with the allow-list of 81 columns and none of the left-behind ones', function (): void
{
    $result = g2mlOldFitTest_check();

    // Check the results.
    assert_true($result['ok'], implode(' ', $result['sentences']));
    assert_same([], $result['missing_tables']);
    assert_same([], $result['missing_columns']);
    assert_same([], $result['wrong_columns']);

    // Count the columns in the allow-list.
    $count = 0;

    // Add up the columns of each table.
    foreach ($result['allow_list'] as $columns)
    {
        $count = $count + count($columns);
    }

    // Check the results.
    assert_same(81, $count);
    assert_same(7, count($result['allow_list']));

    // Collect each table and column name in the allow-list.
    $allowed = [];

    // Go through each table.
    foreach ($result['allow_list'] as $table => $columns)
    {
        foreach ($columns as $column)
        {
            $allowed[] = $table . '.' . $column['column'];
        }
    }

    // Check the left-behind columns are not on the allow-list.
    foreach (['tblCustomers.custUserPassHash', 'tblCustomers.custUserSalt', 'tblCustomers.custPassword', 'tblShortURLs.urlReferer', 'tblCategories.custNotes'] as $left)
    {
        assert_false(in_array($left, $allowed, true), $left . ' is not on the allow-list');
    }

    // Check the results.
    assert_true(in_array('tblActivityLog.errorCode', $allowed, true));

    // L2: the four history columns the move now copies (D-018) are on the list.
    foreach (['toolVerBuildTime', 'logReqIPHex', 'logReqData', 'requestLastUpdate'] as $copied)
    {
        assert_true(in_array('tblActivityLog.' . $copied, $allowed, true), 'tblActivityLog.' . $copied . ' is on the allow-list');
    }

    // Check the results.
    assert_true(in_array('tblCustomerOrg.custOrgHandle', $allowed, true));
});

// Test: L4: the extra columns and tables are listed as left behind, in plain words
test('L4: the extra columns and tables are listed as left behind, in plain words', function (): void
{
    $result = g2mlOldFitTest_check();

    // Collect the names of the ignored columns.
    $ignored = [];

    // Go through each ignored column.
    foreach ($result['ignored_columns'] as $entry)
    {
        $ignored[] = $entry['table'] . '.' . $entry['column'];
    }

    // Check each extra column is listed as ignored.
    foreach (['tblCustomers.custUserSalt', 'tblCustomers.custUserPassHash', 'tblShortURLs.urlReferer', 'tblCategories.custNotes'] as $name)
    {
        assert_true(in_array($name, $ignored, true), $name . ' is listed as ignored');
    }

    // Check which other tables are listed.
    $others = $result['other_tables'];
    sort($others);
    assert_same(['tblCustomerAPIs', 'tblLicenses', 'tblQRCodes'], $others);

    // Join the sentences and check what they say.
    $text = implode(' ', $result['sentences']);
    assert_contains('left behind', $text);
    assert_contains('tblShortURLs.urlReferer', $text);
    assert_contains('The old database fits', $text);
});

// Test: L4: a missing table is reported, and nothing is allowed
test('L4: a missing table is reported, and nothing is allowed', function (): void
{
    $result = g2mlOldFitTest_check(function (array &$catalogue): void
    {
        unset($catalogue['tables']['tblSettings'], $catalogue['columns']['tblSettings']);
    });

    // Check the results.
    assert_false($result['ok']);
    assert_same(['tblSettings'], $result['missing_tables']);
    assert_same([], $result['allow_list'], 'No allow-list when the check fails');
    assert_contains('The old table tblSettings is missing.', implode(' ', $result['sentences']));
});

// Test: L4: a missing column is reported by name
test('L4: a missing column is reported by name', function (): void
{
    $result = g2mlOldFitTest_check(function (array &$catalogue): void
    {
        unset($catalogue['columns']['tblShortURLs']['urlLong']);
    });

    // Check the results.
    assert_false($result['ok']);
    assert_same([['table' => 'tblShortURLs', 'column' => 'urlLong']], $result['missing_columns']);
    assert_contains('The old table tblShortURLs has no column urlLong.', implode(' ', $result['sentences']));
});

// Test: L4: column names match without regard to capitals, as the old server does
test('L4: column names match without regard to capitals, as the old server does', function (): void
{
    $result = g2mlOldFitTest_check(function (array &$catalogue): void
    {
        $catalogue['columns']['tblShortURLs']['URLLONG'] = $catalogue['columns']['tblShortURLs']['urlLong'];
        unset($catalogue['columns']['tblShortURLs']['urlLong']);
    });

    // Check the results.
    assert_true($result['ok']);
});

// Test: L4: unsuitable types are reported: number, flag, dates, fractions, binary, and kinds the copy cannot build
test('L4: unsuitable types are reported: number, flag, dates, fractions, binary, and kinds the copy cannot build', function (): void
{
    $cases = [
        ['tblShortURLs', 'urlUID', 'varchar', 'varchar(20)', 'must be a whole number'],
        ['tblShortURLs', 'allowLinksPage', 'text', 'text', 'must be a whole number'],
        ['tblShortURLs', 'urlStartDate', 'varchar', 'varchar(30)', 'must be a date'],
        ['tblActivityLog', 'activityStart', 'date', 'date', 'must be a date and time'],
        ['tblActivityLog', 'activityStart', 'timestamp', 'timestamp(3)', 'fractions of a second'],
        ['tblShortURLs', 'urlLong', 'blob', 'blob', 'binary'],
        ['tblCustomers', 'custUsername', 'varbinary', 'varbinary(50)', 'binary'],
        ['tblShortURLs', 'urlDescription', 'json', 'json', 'cannot handle'],
        ['tblShortURLs', 'urlDescription', 'varchar', 'varchar(255); DROP TABLE x', 'cannot handle'],
        ['tblShortURLs', 'urlDescription', 'enum', "enum('a','b'); DROP", 'cannot handle'],
    ];

    // Check each unsuitable type is reported with its reason.
    foreach ($cases as $case)
    {
        $result = g2mlOldFitTest_check(function (array &$catalogue) use ($case): void
        {
            $catalogue['columns'][$case[0]][$case[1]]['data_type']   = $case[2];
            $catalogue['columns'][$case[0]][$case[1]]['column_type'] = $case[3];

            // Give the column a precision of 3 for the fractions of a second case.
            if ($case[4] === 'fractions of a second')
            {
                $catalogue['columns'][$case[0]][$case[1]]['precision'] = 3;
            }
        });

        // Check the results.
        assert_false($result['ok'], $case[0] . '.' . $case[1] . ' as ' . $case[3]);
        assert_same(1, count($result['wrong_columns']), $case[3]);
        assert_contains($case[4], $result['wrong_columns'][0]['status']);
        assert_same([], $result['allow_list']);
    }
});

// Test: L4: the type allow-list takes the plain types and nothing else
test('L4: the type allow-list takes the plain types and nothing else', function (): void
{
    foreach ([['bigint', 'bigint'], ['int', 'int(11)'], ['int', 'int unsigned'], ['tinyint', 'tinyint(1)'], ['varchar', 'varchar(255)'], ['char', 'char(36)'],
              ['text', 'text'], ['longtext', 'longtext'], ['enum', "enum('System','Organisation','User')"], ['timestamp', 'timestamp'],
              ['datetime', 'datetime'], ['date', 'date']] as $pair)
    {
        assert_true(g2ml_oldSourceFitTypeAllowed($pair[0], $pair[1]), $pair[1]);
    }

    // Check that each odd type is refused.
    foreach ([['int', 'int); DROP TABLE x'], ['varchar', 'varchar(255) CHARACTER SET x'], ['varchar', 'varchar'], ['enum', "enum('a''b')"], ['enum', "enum('a\\'b')"],
              ['enum', "enum('a`b')"], ['decimal', 'decimal(10,2)'], ['float', 'float'], ['json', 'json'], ['blob', 'blob'], ['bit', 'bit(1)'],
              ['int', 'int(11) zerofill'], ['text', 'text(10)'], ['timestamp', 'timestamp(6) '], ['date', 'date;']] as $pair)
    {
        assert_false(g2ml_oldSourceFitTypeAllowed($pair[0], $pair[1]), $pair[1]);
    }
});

// Test: L4: a column that may say a row is switched off stops the check until it is accepted
test('L4: a column that may say a row is switched off stops the check until it is accepted', function (): void
{
    $change = function (array &$catalogue): void
    {
        $catalogue['columns']['tblShortURLs']['urlIsActive'] = ['column_type' => 'tinyint(1)', 'data_type' => 'tinyint', 'character_set' => '', 'collation' => '', 'precision' => 0, 'position' => 99];
    };

    // Check the catalogue with the possibly switched-off column added.
    $result = g2mlOldFitTest_check($change);

    // Check the results.
    assert_false($result['ok']);
    assert_same(1, count($result['switch_columns']));
    assert_same('tblShortURLs', $result['switch_columns'][0]['table']);
    assert_same('urlIsActive', $result['switch_columns'][0]['column']);
    assert_contains('PROBLEM', $result['switch_columns'][0]['status']);

    // Check again with the column accepted by name.
    $accepted = g2mlOldFitTest_check($change, ['tblShortURLs.urlisactive']);

    // Check the results.
    assert_true($accepted['ok']);
    assert_same('accepted', $accepted['switch_columns'][0]['status']);
    assert_false(isset($accepted['allow_list']['tblShortURLs']) && in_array('urlIsActive', array_column($accepted['allow_list']['tblShortURLs'], 'column'), true), 'An accepted column is still not copied');

    // Not one of the four tables searched: not a stop.
    $other = g2mlOldFitTest_check(function (array &$catalogue): void
    {
        $catalogue['columns']['tblSettings']['settingsStatus'] = ['column_type' => 'int', 'data_type' => 'int', 'character_set' => '', 'collation' => '', 'precision' => 0, 'position' => 99];
    });
    assert_true($other['ok']);
});

// Test: L4: the real 2026-12-08 left-behind columns do not stop the check (plan section 3, item 11)
test('L4: the real 2026-12-08 left-behind columns do not stop the check (plan section 3, item 11)', function (): void
{
    $result = g2mlOldFitTest_check();

    // Check the results.
    assert_same([], $result['switch_columns']);
});

// Test: L4: no old database found gives a plain answer and no allow-list
test('L4: no old database found gives a plain answer and no allow-list', function (): void
{
    $catalogue = g2ml_oldSourceFitBuildCatalogue([], [], []);
    $result    = g2ml_oldSourceFitCheck($catalogue, g2ml_oldSourceFitReadList()['columns']);

    // Check the results.
    assert_false($result['ok']);
    assert_false($result['database_found']);
    assert_same([], $result['allow_list']);
    assert_contains('cannot be found', implode(' ', $result['sentences']));
});

// Test: L4: names from the old server that are not plain are left out and counted, never used
test('L4: names from the old server that are not plain are left out and counted, never used', function (): void
{
    $catalogue = g2ml_oldSourceFitBuildCatalogue(
        [['schemaName' => 'x']],
        [['tableName' => 'tblGood', 'engine' => 'MyISAM', 'collation' => 'utf8mb4_unicode_ci', 'roughRows' => '1'], ['tableName' => 'bad`table', 'engine' => 'x', 'collation' => 'y', 'roughRows' => '1']],
        [
            ['tableName' => 'tblGood', 'columnName' => 'goodCol', 'columnType' => 'int', 'dataType' => 'int', 'characterSet' => null, 'collation' => null, 'precision' => null, 'position' => '1'],
            ['tableName' => 'tblGood', 'columnName' => 'bad col', 'columnType' => 'int', 'dataType' => 'int', 'characterSet' => null, 'collation' => null, 'precision' => null, 'position' => '2'],
            ['tableName' => 'tblGood', 'columnName' => 'x`; DROP', 'columnType' => 'int', 'dataType' => 'int', 'characterSet' => null, 'collation' => null, 'precision' => null, 'position' => '3'],
            ['tableName' => 'bad.table', 'columnName' => 'a', 'columnType' => 'int', 'dataType' => 'int', 'characterSet' => null, 'collation' => null, 'precision' => null, 'position' => '1'],
            ['tableName' => 'tblGood', 'columnName' => 'goodTwo', 'columnType' => 'int', 'dataType' => 'int', 'characterSet' => 'utf8mb4`; --', 'collation' => 'a b', 'precision' => null, 'position' => '4'],
        ]
    );

    // Check the results.
    assert_same(['tblGood'], array_keys($catalogue['tables']));
    assert_same(['goodCol', 'goodTwo'], array_keys($catalogue['columns']['tblGood']));
    assert_same(4, $catalogue['ignored_names']);
    assert_same('', $catalogue['columns']['tblGood']['goodTwo']['character_set'], 'An odd character set name is blanked');
    assert_same('', $catalogue['columns']['tblGood']['goodTwo']['collation']);

    // Check the results.
    assert_false(g2ml_oldSourceFitValidName('a`b'));
    assert_false(g2ml_oldSourceFitValidName('1abc'));
    assert_false(g2ml_oldSourceFitValidName(''));
    assert_false(g2ml_oldSourceFitValidName("abc\n"));
    assert_false(g2ml_oldSourceFitValidName(str_repeat('a', 65)));
    assert_false(g2ml_oldSourceFitValidName(['a']));
    assert_true(g2ml_oldSourceFitValidName(str_repeat('a', 64)));
});

// Test: L4: a column type that is odd is never shown raw in a sentence
test('L4: a column type that is odd is never shown raw in a sentence', function (): void
{
    $result = g2mlOldFitTest_check(function (array &$catalogue): void
    {
        $catalogue['columns']['tblShortURLs']['urlLong']['data_type']   = 'json';
        $catalogue['columns']['tblShortURLs']['urlLong']['column_type'] = "json<script>alert('x')</script>";
    });

    // Join the sentences into one text.
    $text = implode(' ', $result['sentences']);

    // Check the results.
    assert_false(str_contains($text, '<script>'));
    assert_contains('an unusual type', $text);
});

// Test: L4: the allow-list holds only the plain details the copier needs
test('L4: the allow-list holds only the plain details the copier needs', function (): void
{
    $result = g2mlOldFitTest_check();

    // Check each table and column in the allow-list.
    foreach ($result['allow_list'] as $table => $columns)
    {
        assert_true(g2ml_oldSourceFitValidName($table));

        // Check each column of the table.
        foreach ($columns as $column)
        {
            assert_true(g2ml_oldSourceFitValidName($column['column']));
            assert_true(g2ml_oldSourceFitTypeAllowed($column['data_type'], $column['column_type']), $table . '.' . $column['column']);
            assert_true(in_array($column['kind'], G2ML_OLD_FIT_KINDS, true));
            assert_same(['column', 'kind', 'data_type', 'column_type', 'character_set', 'collation'], array_keys($column));
        }
    }

    // Look for the error code column of the activity log.
    $sample = null;

    // Go through the activity log's columns.
    foreach ($result['allow_list']['tblActivityLog'] as $column)
    {
        if ($column['column'] === 'errorCode')
        {
            $sample = $column;
        }
    }

    // Check: errorCode is text on the real export (plan section 3, item 4)
    assert_same('varchar(255)', $sample['column_type'], 'errorCode is text on the real export (plan section 3, item 4)');
});

// Test: L4: the statements that read the old catalogue pass the read-only guard
test('L4: the statements that read the old catalogue pass the read-only guard', function (): void
{
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/setup/old_source_fit.php');

    preg_match_all("/'(SELECT `[^']*)'(\s*\.\s*'[^']*')*/", $source, $matches, PREG_SET_ORDER);
    // Three read the old catalogue; the fourth (#402) reads the NEW database's
    // column limits. It never goes through the old doorway, but it is held to
    // the same rules here anyway: read-only, backticked, no database name.
    assert_same(4, count($matches), 'Four catalogue statements');

    // Check each of the four statements.
    foreach ($matches as $match)
    {
        $statement = $match[0];
        $statement = preg_replace("/'\s*\.\s*'/", '', $statement);
        $statement = trim((string) $statement, "'");

        // Check the results.
        assert_true(g2ml_oldSourceStatementAllowed($statement), $statement);
        assert_contains('`information_schema`.`', $statement, 'Identifiers are backticked');
        assert_false(str_contains($statement, 'mwtools'), 'No old database name is written into the statement');
    }
});

// Test: L4: the file never copies the list, never builds SQL from names and uses no shorthand
test('L4: the file never copies the list, never builds SQL from names and uses no shorthand', function (): void
{
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/setup/old_source_fit.php');

    // Check these results, the first being: No column of the list is written into the PHP
    assert_false(str_contains($source, "'custOrgHandle'"), 'No column of the list is written into the PHP');
    assert_false(str_contains($source, "'urlLong'"), 'No column of the list is written into the PHP');
    assert_false(str_contains($source, '<?='), 'No short echo');
});

// ---------------------------------------------------------------------------
// #402: the early length check. An old value longer than its new column used
// to stop the move only after the long copy; now it is caught first.
// ---------------------------------------------------------------------------

test('#402: the length list is read from dry_run.sql, with the text put in front of notes', function (): void
{
    // Read the real list.
    $list = g2ml_oldSourceFitReadLengthList(null);

    // It reads cleanly.
    assert_true($list['ok'], 'The list reads: ' . $list['problem']);
    // Every measured column is there.
    assert_same(44, count($list['entries']), 'Forty-four old columns are measured');

    // Find the history columns that #402 is about, and the prefixed notes.
    $byOld = [];

    // Index the entries by old name.
    foreach ($list['entries'] as $entry)
    {
        // Old table and column, joined.
        $byOld[$entry['old_table'] . '.' . $entry['old_column']] = $entry;
    }

    // The two history columns from the real export.
    assert_same('tblActivityLog.shortCode', $byOld['tblActivityLog.logRequestShortCode']['new_table'] . '.' . $byOld['tblActivityLog.logRequestShortCode']['new_column']);
    assert_same('tblActivityLog.requestMethod', $byOld['tblActivityLog.logInitiatingMethod']['new_table'] . '.' . $byOld['tblActivityLog.logInitiatingMethod']['new_column']);

    // The text put in front matches what dry_run.sql measures with.
    $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/dry_run.sql');

    // Each prefixed column.
    foreach ($list['entries'] as $entry)
    {
        // Only those with text in front.
        if ($entry['prefix'] === '')
        {
            continue;
        }

        // The same words are in the measuring statement.
        assert_contains("CONCAT('" . $entry['prefix'] . "', CONVERT(IFNULL(`" . $entry['old_column'] . '`', $sql, 'Prefix for ' . $entry['old_column']);
    }
});

test('#402: the length check names every value too long, counts TEXT in bytes and adds the text in front', function (): void
{
    // Three old columns: a VARCHAR, a TEXT with a prefix, and one whose new column is gone.
    $entries = [
        ['old_table' => 'tblActivityLog', 'old_column' => 'logRequestShortCode', 'new_table' => 'tblActivityLog', 'new_column' => 'shortCode', 'prefix' => ''],
        ['old_table' => 'tblShortURLs', 'old_column' => 'urlNotes', 'new_table' => 'tblShortURLs', 'new_column' => 'notes', 'prefix' => '[Migrated from MWlink] '],
        ['old_table' => 'tblCategories', 'old_column' => 'categoryName', 'new_table' => 'tblCategories', 'new_column' => 'categoryName', 'prefix' => ''],
    ];

    // The new sizes: VARCHAR(50), TEXT (65535 bytes).
    $limits = [
        'tblActivityLog.shortCode' => ['data_type' => 'varchar', 'chars' => 50, 'bytes' => 200],
        'tblShortURLs.notes' => ['data_type' => 'text', 'chars' => 65535, 'bytes' => 65535],
        'tblCategories.categoryName' => ['data_type' => 'varchar', 'chars' => 100, 'bytes' => 400],
    ];

    // All fit: 50 characters (200 bytes, which is not what counts), and notes 65512 bytes plus 23.
    $fits = g2ml_oldSourceFitLengthCheck($entries, [
        'tblActivityLog.logRequestShortCode' => ['chars' => 50, 'bytes' => 200],
        'tblShortURLs.urlNotes' => ['chars' => 10, 'bytes' => 65512],
    ], $limits);
    assert_true($fits['ok'], 'Everything fits');
    assert_same([], $fits['too_long']);
    assert_same('Every old value fits its new column.', $fits['sentences'][0]);

    // Too long: 157 characters, and notes one byte over once the prefix is added.
    $long = g2ml_oldSourceFitLengthCheck($entries, [
        'tblActivityLog.logRequestShortCode' => ['chars' => 157, 'bytes' => 157],
        'tblShortURLs.urlNotes' => ['chars' => 10, 'bytes' => 65513],
    ], $limits);
    assert_false($long['ok'], 'Too long stops the move');
    assert_same(2, count($long['too_long']));
    assert_same(['old' => 'tblActivityLog.logRequestShortCode', 'new' => 'tblActivityLog.shortCode', 'longest' => 157, 'limit' => 50], $long['too_long'][0]);
    assert_same(65536, $long['too_long'][1]['longest'], 'The text in front is counted, in bytes');
    assert_contains('migration 061', implode(' ', $long['sentences']));

    // A new column that is not there stops the move too.
    $gone = $limits;
    unset($gone['tblCategories.categoryName']);
    $missing = g2ml_oldSourceFitLengthCheck($entries, [], $gone);
    assert_false($missing['ok']);
    assert_same(['tblCategories.categoryName'], $missing['missing']);

    // No values at all (an empty old table): nothing to compare, so it passes.
    $empty = g2ml_oldSourceFitLengthCheck($entries, ['tblActivityLog.logRequestShortCode' => ['chars' => null, 'bytes' => null]], $limits);
    assert_true($empty['ok'], 'No values, nothing too long');
});
