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

    $tableRows  = [];
    $columnRows = [];

    preg_match_all('/CREATE TABLE `(\w+)` \((.*?)\n\) ENGINE=(\w+) DEFAULT CHARSET=\w+ COLLATE=(\w+);/s', $sql, $tables, PREG_SET_ORDER);

    foreach ($tables as $table)
    {
        $tableRows[] = ['tableName' => $table[1], 'engine' => $table[3], 'collation' => $table[4], 'roughRows' => '3'];

        preg_match_all('/^\s+`(\w+)`\s+([a-z]+)(\([^)]*\))?/m', $table[2], $fields, PREG_SET_ORDER);

        $position = 0;

        foreach ($fields as $field)
        {
            $position = $position + 1;
            $suffix   = '';

            if (isset($field[3]))
            {
                $suffix = $field[3];
            }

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

    if ($change !== null)
    {
        $change($catalogue);
    }

    $list = g2ml_oldSourceFitReadList();

    assert_true($list['ok'], 'The list in dry_run.sql can be read');

    return g2ml_oldSourceFitCheck($catalogue, $list['columns'], $accepted);
}

test('L4: the list is read from dry_run.sql at run time, 81 columns in 7 tables', function (): void
{
    $list = g2ml_oldSourceFitReadList();

    assert_true($list['ok']);
    assert_same(81, count($list['columns']));

    $tables = [];

    foreach ($list['columns'] as $entry)
    {
        $tables[$entry['table']] = true;
    }

    $names = array_keys($tables);
    sort($names);
    assert_same(['tblActivityLog', 'tblCategories', 'tblCustomerOrg', 'tblCustomers', 'tblSettings', 'tblSettingsDictionary', 'tblShortURLs'], $names);
});

test('L4: the list reader agrees with the file, column by column', function (): void
{
    $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/dry_run.sql');
    preg_match('/-- BEGIN LIST: old columns\R(.*?)\R-- END LIST: old columns/s', $sql, $block);
    $expected = substr_count($block[1], 'UNION ALL') + 1;

    assert_same($expected, count(g2ml_oldSourceFitReadList()['columns']));
});

test('L4: a changed list file is followed (no copy of the list in PHP)', function (): void
{
    $path = tempnam(sys_get_temp_dir(), 'g2ml_fit_');
    file_put_contents($path, "x\n-- BEGIN LIST: old columns\n SELECT 'tblA' AS `oldTable`, 'colOne' AS `oldColumn`, 'text' AS `kind`\n UNION ALL SELECT 'tblA', 'colTwo', 'number'\n-- END LIST: old columns\n");

    $list = g2ml_oldSourceFitReadList($path);
    unlink($path);

    assert_true($list['ok']);
    assert_same([['table' => 'tblA', 'column' => 'colOne', 'kind' => 'text'], ['table' => 'tblA', 'column' => 'colTwo', 'kind' => 'number']], $list['columns']);
});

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

    foreach ($cases as $case)
    {
        $path = tempnam(sys_get_temp_dir(), 'g2ml_fit_');
        file_put_contents($path, "-- BEGIN LIST: old columns\n SELECT " . $case . "\n-- END LIST: old columns\n");

        $list = g2ml_oldSourceFitReadList($path);
        unlink($path);

        assert_false($list['ok'], 'Refused: ' . $case);
        assert_same([], $list['columns']);
    }

    $path = tempnam(sys_get_temp_dir(), 'g2ml_fit_');
    file_put_contents($path, "-- BEGIN LIST: old columns\n SELECT 'tblA', 'colOne', 'text'\n UNION ALL SELECT 'tblA', 'COLONE', 'text'\n-- END LIST: old columns\n");
    assert_false(g2ml_oldSourceFitReadList($path)['ok'], 'The same column twice is refused');
    unlink($path);

    assert_false(g2ml_oldSourceFitReadList('/nonexistent/path/dry_run.sql')['ok'], 'A missing file is refused');
});

test('L4: the real list never holds a password, salt, hash or secret-looking column, or a never-copied table', function (): void
{
    foreach (g2ml_oldSourceFitReadList()['columns'] as $entry)
    {
        assert_false(g2ml_oldSourceFitIsForbidden($entry['table'], $entry['column']), $entry['table'] . '.' . $entry['column']);
    }

    assert_true(g2ml_oldSourceFitIsForbidden('tblCustomers', 'custUserPassHash'));
    assert_true(g2ml_oldSourceFitIsForbidden('tblCustomers', 'CUSTUSERSALT'));
    assert_true(g2ml_oldSourceFitIsForbidden('tblCustomers', 'custPassword'));
    assert_true(g2ml_oldSourceFitIsForbidden('tblCustomerAPIs', ''));
    assert_true(g2ml_oldSourceFitIsForbidden('tblLicenses', 'anything'));
    assert_true(g2ml_oldSourceFitIsForbidden('tblQRCodes', 'anything'));
});

test('L4: the 2026-12-08 shape fits, with the allow-list of 81 columns and none of the left-behind ones', function (): void
{
    $result = g2mlOldFitTest_check();

    assert_true($result['ok'], implode(' ', $result['sentences']));
    assert_same([], $result['missing_tables']);
    assert_same([], $result['missing_columns']);
    assert_same([], $result['wrong_columns']);

    $count = 0;

    foreach ($result['allow_list'] as $columns)
    {
        $count = $count + count($columns);
    }

    assert_same(81, $count);
    assert_same(7, count($result['allow_list']));

    $allowed = [];

    foreach ($result['allow_list'] as $table => $columns)
    {
        foreach ($columns as $column)
        {
            $allowed[] = $table . '.' . $column['column'];
        }
    }

    foreach (['tblCustomers.custUserPassHash', 'tblCustomers.custUserSalt', 'tblCustomers.custPassword', 'tblShortURLs.urlReferer', 'tblCategories.custNotes'] as $left)
    {
        assert_false(in_array($left, $allowed, true), $left . ' is not on the allow-list');
    }

    assert_true(in_array('tblActivityLog.errorCode', $allowed, true));

    // L2: the four history columns the move now copies (D-018) are on the list.
    foreach (['toolVerBuildTime', 'logReqIPHex', 'logReqData', 'requestLastUpdate'] as $copied)
    {
        assert_true(in_array('tblActivityLog.' . $copied, $allowed, true), 'tblActivityLog.' . $copied . ' is on the allow-list');
    }

    assert_true(in_array('tblCustomerOrg.custOrgHandle', $allowed, true));
});

test('L4: the extra columns and tables are listed as left behind, in plain words', function (): void
{
    $result = g2mlOldFitTest_check();

    $ignored = [];

    foreach ($result['ignored_columns'] as $entry)
    {
        $ignored[] = $entry['table'] . '.' . $entry['column'];
    }

    foreach (['tblCustomers.custUserSalt', 'tblCustomers.custUserPassHash', 'tblShortURLs.urlReferer', 'tblCategories.custNotes'] as $name)
    {
        assert_true(in_array($name, $ignored, true), $name . ' is listed as ignored');
    }

    $others = $result['other_tables'];
    sort($others);
    assert_same(['tblCustomerAPIs', 'tblLicenses', 'tblQRCodes'], $others);

    $text = implode(' ', $result['sentences']);
    assert_contains('left behind', $text);
    assert_contains('tblShortURLs.urlReferer', $text);
    assert_contains('The old database fits', $text);
});

test('L4: a missing table is reported, and nothing is allowed', function (): void
{
    $result = g2mlOldFitTest_check(function (array &$catalogue): void
    {
        unset($catalogue['tables']['tblSettings'], $catalogue['columns']['tblSettings']);
    });

    assert_false($result['ok']);
    assert_same(['tblSettings'], $result['missing_tables']);
    assert_same([], $result['allow_list'], 'No allow-list when the check fails');
    assert_contains('The old table tblSettings is missing.', implode(' ', $result['sentences']));
});

test('L4: a missing column is reported by name', function (): void
{
    $result = g2mlOldFitTest_check(function (array &$catalogue): void
    {
        unset($catalogue['columns']['tblShortURLs']['urlLong']);
    });

    assert_false($result['ok']);
    assert_same([['table' => 'tblShortURLs', 'column' => 'urlLong']], $result['missing_columns']);
    assert_contains('The old table tblShortURLs has no column urlLong.', implode(' ', $result['sentences']));
});

test('L4: column names match without regard to capitals, as the old server does', function (): void
{
    $result = g2mlOldFitTest_check(function (array &$catalogue): void
    {
        $catalogue['columns']['tblShortURLs']['URLLONG'] = $catalogue['columns']['tblShortURLs']['urlLong'];
        unset($catalogue['columns']['tblShortURLs']['urlLong']);
    });

    assert_true($result['ok']);
});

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

    foreach ($cases as $case)
    {
        $result = g2mlOldFitTest_check(function (array &$catalogue) use ($case): void
        {
            $catalogue['columns'][$case[0]][$case[1]]['data_type']   = $case[2];
            $catalogue['columns'][$case[0]][$case[1]]['column_type'] = $case[3];

            if ($case[4] === 'fractions of a second')
            {
                $catalogue['columns'][$case[0]][$case[1]]['precision'] = 3;
            }
        });

        assert_false($result['ok'], $case[0] . '.' . $case[1] . ' as ' . $case[3]);
        assert_same(1, count($result['wrong_columns']), $case[3]);
        assert_contains($case[4], $result['wrong_columns'][0]['status']);
        assert_same([], $result['allow_list']);
    }
});

test('L4: the type allow-list takes the plain types and nothing else', function (): void
{
    foreach ([['bigint', 'bigint'], ['int', 'int(11)'], ['int', 'int unsigned'], ['tinyint', 'tinyint(1)'], ['varchar', 'varchar(255)'], ['char', 'char(36)'],
              ['text', 'text'], ['longtext', 'longtext'], ['enum', "enum('System','Organisation','User')"], ['timestamp', 'timestamp'],
              ['datetime', 'datetime'], ['date', 'date']] as $pair)
    {
        assert_true(g2ml_oldSourceFitTypeAllowed($pair[0], $pair[1]), $pair[1]);
    }

    foreach ([['int', 'int); DROP TABLE x'], ['varchar', 'varchar(255) CHARACTER SET x'], ['varchar', 'varchar'], ['enum', "enum('a''b')"], ['enum', "enum('a\\'b')"],
              ['enum', "enum('a`b')"], ['decimal', 'decimal(10,2)'], ['float', 'float'], ['json', 'json'], ['blob', 'blob'], ['bit', 'bit(1)'],
              ['int', 'int(11) zerofill'], ['text', 'text(10)'], ['timestamp', 'timestamp(6) '], ['date', 'date;']] as $pair)
    {
        assert_false(g2ml_oldSourceFitTypeAllowed($pair[0], $pair[1]), $pair[1]);
    }
});

test('L4: a column that may say a row is switched off stops the check until it is accepted', function (): void
{
    $change = function (array &$catalogue): void
    {
        $catalogue['columns']['tblShortURLs']['urlIsActive'] = ['column_type' => 'tinyint(1)', 'data_type' => 'tinyint', 'character_set' => '', 'collation' => '', 'precision' => 0, 'position' => 99];
    };

    $result = g2mlOldFitTest_check($change);

    assert_false($result['ok']);
    assert_same(1, count($result['switch_columns']));
    assert_same('tblShortURLs', $result['switch_columns'][0]['table']);
    assert_same('urlIsActive', $result['switch_columns'][0]['column']);
    assert_contains('PROBLEM', $result['switch_columns'][0]['status']);

    $accepted = g2mlOldFitTest_check($change, ['tblShortURLs.urlisactive']);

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

test('L4: the real 2026-12-08 left-behind columns do not stop the check (plan section 3, item 11)', function (): void
{
    $result = g2mlOldFitTest_check();

    assert_same([], $result['switch_columns']);
});

test('L4: no old database found gives a plain answer and no allow-list', function (): void
{
    $catalogue = g2ml_oldSourceFitBuildCatalogue([], [], []);
    $result    = g2ml_oldSourceFitCheck($catalogue, g2ml_oldSourceFitReadList()['columns']);

    assert_false($result['ok']);
    assert_false($result['database_found']);
    assert_same([], $result['allow_list']);
    assert_contains('cannot be found', implode(' ', $result['sentences']));
});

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

    assert_same(['tblGood'], array_keys($catalogue['tables']));
    assert_same(['goodCol', 'goodTwo'], array_keys($catalogue['columns']['tblGood']));
    assert_same(4, $catalogue['ignored_names']);
    assert_same('', $catalogue['columns']['tblGood']['goodTwo']['character_set'], 'An odd character set name is blanked');
    assert_same('', $catalogue['columns']['tblGood']['goodTwo']['collation']);

    assert_false(g2ml_oldSourceFitValidName('a`b'));
    assert_false(g2ml_oldSourceFitValidName('1abc'));
    assert_false(g2ml_oldSourceFitValidName(''));
    assert_false(g2ml_oldSourceFitValidName("abc\n"));
    assert_false(g2ml_oldSourceFitValidName(str_repeat('a', 65)));
    assert_false(g2ml_oldSourceFitValidName(['a']));
    assert_true(g2ml_oldSourceFitValidName(str_repeat('a', 64)));
});

test('L4: a column type that is odd is never shown raw in a sentence', function (): void
{
    $result = g2mlOldFitTest_check(function (array &$catalogue): void
    {
        $catalogue['columns']['tblShortURLs']['urlLong']['data_type']   = 'json';
        $catalogue['columns']['tblShortURLs']['urlLong']['column_type'] = "json<script>alert('x')</script>";
    });

    $text = implode(' ', $result['sentences']);

    assert_false(str_contains($text, '<script>'));
    assert_contains('an unusual type', $text);
});

test('L4: the allow-list holds only the plain details the copier needs', function (): void
{
    $result = g2mlOldFitTest_check();

    foreach ($result['allow_list'] as $table => $columns)
    {
        assert_true(g2ml_oldSourceFitValidName($table));

        foreach ($columns as $column)
        {
            assert_true(g2ml_oldSourceFitValidName($column['column']));
            assert_true(g2ml_oldSourceFitTypeAllowed($column['data_type'], $column['column_type']), $table . '.' . $column['column']);
            assert_true(in_array($column['kind'], G2ML_OLD_FIT_KINDS, true));
            assert_same(['column', 'kind', 'data_type', 'column_type', 'character_set', 'collation'], array_keys($column));
        }
    }

    $sample = null;

    foreach ($result['allow_list']['tblActivityLog'] as $column)
    {
        if ($column['column'] === 'errorCode')
        {
            $sample = $column;
        }
    }

    assert_same('varchar(255)', $sample['column_type'], 'errorCode is text on the real export (plan section 3, item 4)');
});

test('L4: the statements that read the old catalogue pass the read-only guard', function (): void
{
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/setup/old_source_fit.php');

    preg_match_all("/'(SELECT `[^']*)'(\s*\.\s*'[^']*')*/", $source, $matches, PREG_SET_ORDER);
    assert_same(3, count($matches), 'Three catalogue statements');

    foreach ($matches as $match)
    {
        $statement = $match[0];
        $statement = preg_replace("/'\s*\.\s*'/", '', $statement);
        $statement = trim((string) $statement, "'");

        assert_true(g2ml_oldSourceStatementAllowed($statement), $statement);
        assert_contains('`information_schema`.`', $statement, 'Identifiers are backticked');
        assert_false(str_contains($statement, 'mwtools'), 'No old database name is written into the statement');
    }
});

test('L4: the file never copies the list, never builds SQL from names and uses no shorthand', function (): void
{
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/setup/old_source_fit.php');

    assert_false(str_contains($source, "'custOrgHandle'"), 'No column of the list is written into the PHP');
    assert_false(str_contains($source, "'urlLong'"), 'No column of the list is written into the PHP');
    assert_false(str_contains($source, '<?='), 'No short echo');
});
