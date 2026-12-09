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
 * Unit tests — the copier for the old MWlink tables (L5, D-131)
 * ============================================================================
 *
 * No database server is needed. These tests cover the parts that are pure
 * functions: checking the allow-list, building the SQL text for the temporary
 * tables and for each batch, planning batches, choosing what to do next from
 * the saved state (the resume logic), and the plain error sentences. The
 * copying itself, against real databases, is in
 * tests/integration/old_source_copy_test.php.
 *
 * All names and values are invented.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (L5)
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/setup/old_source_copy.php';

/**
 * A small invented allow-list in the shape g2ml_oldSourceFitCheck() gives.
 *
 * @return array<string, array<int, array<string, string>>>
 */
function g2mlOldCopyTest_allow(): array
{
    return [
        'tblSettings' => [
            ['column' => 'settingsUID', 'kind' => 'number', 'data_type' => 'int', 'column_type' => 'int(11) unsigned', 'character_set' => '', 'collation' => ''],
            ['column' => 'settingsID', 'kind' => 'text', 'data_type' => 'varchar', 'column_type' => 'varchar(255)', 'character_set' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'],
        ],
        'tblActivityLog' => [
            ['column' => 'logUID', 'kind' => 'number', 'data_type' => 'bigint', 'column_type' => 'bigint', 'character_set' => '', 'collation' => ''],
            ['column' => 'logAction', 'kind' => 'text', 'data_type' => 'varchar', 'column_type' => 'varchar(255)', 'character_set' => 'utf8mb3', 'collation' => 'utf8mb3_general_ci'],
            ['column' => 'logReqData', 'kind' => 'text', 'data_type' => 'longtext', 'column_type' => 'longtext', 'character_set' => 'utf8mb4', 'collation' => 'utf8mb4_0900_ai_ci'],
            ['column' => 'activityStart', 'kind' => 'exact-date', 'data_type' => 'timestamp', 'column_type' => 'timestamp', 'character_set' => '', 'collation' => ''],
        ],
    ];
}

/**
 * Whether a callback throws an InvalidArgumentException.
 *
 * @param  callable $callback
 * @return bool
 */
function g2mlOldCopyTest_refuses(callable $callback): bool
{
    try
    {
        $callback();
    }
    catch (InvalidArgumentException $exception)
    {
        return true;
    }

    return false;
}

// ----------------------------------------------------------------------------
// Names
// ----------------------------------------------------------------------------

test('#383 L5 names: a plain name is put in backticks and anything else is refused', function (): void
{
    assert_same('`tblSettings`', g2ml_oldCopyQuote('tblSettings'));
    assert_same('`my-db$1`', g2ml_oldCopyQuoteDatabase('my-db$1'));

    foreach (['', 'a`b', 'a b', 'a;DROP', 'a.b', '1abc', 'a-b', "a\nb", 'tbl`; DROP TABLE x; --'] as $bad)
    {
        assert_true(g2mlOldCopyTest_refuses(function () use ($bad): void { g2ml_oldCopyQuote($bad); }), 'refused: ' . $bad);
    }

    foreach (['', 'a`b', 'a b', 'a.b', 'a;b', str_repeat('a', 65)] as $bad)
    {
        assert_true(g2mlOldCopyTest_refuses(function () use ($bad): void { g2ml_oldCopyQuoteDatabase($bad); }), 'database refused: ' . $bad);
    }
});

test('#383 L5 the temporary database name: the new site database and the server databases are refused', function (): void
{
    assert_same('', g2ml_oldCopyCheckTargetName('g2ml_temp_copy', 'mwtools_Go2MyLink', 'mwtools_mwlink'));
    assert_true(g2ml_oldCopyCheckTargetName('mwtools_Go2MyLink', 'mwtools_Go2MyLink', 'mwtools_mwlink') !== '');
    assert_true(g2ml_oldCopyCheckTargetName('MWTOOLS_GO2MYLINK', 'mwtools_Go2MyLink', 'mwtools_mwlink') !== '', 'capitals do not hide it');
    assert_true(g2ml_oldCopyCheckTargetName('mwtools_mwlink', 'mwtools_Go2MyLink', 'mwtools_mwlink') !== '', 'the old database is refused');
    assert_true(g2ml_oldCopyCheckTargetName('MWTools_MWLink', 'mwtools_Go2MyLink', 'mwtools_mwlink') !== '', 'the old database is refused whatever the capitals');
    assert_true(g2ml_oldCopyCheckTargetName('g2ml_temp_copy', '', 'mwtools_mwlink') !== '', 'an empty protected name is refused');
    assert_true(g2ml_oldCopyCheckTargetName('g2ml_temp_copy', 'bad name', 'mwtools_mwlink') !== '', 'an odd protected name is refused');
    assert_true(g2ml_oldCopyCheckTargetName('g2ml_temp_copy', 'mwtools_Go2MyLink', '') !== '', 'an empty old name is refused');
    assert_true(g2ml_oldCopyCheckTargetName('mysql', 'x', 'y') !== '');
    assert_true(g2ml_oldCopyCheckTargetName('information_schema', 'x', 'y') !== '');
    assert_true(g2ml_oldCopyCheckTargetName('bad name', 'x', 'y') !== '');
    assert_true(g2ml_oldCopyCheckTargetName('a`b', 'x', 'y') !== '');
});

// ----------------------------------------------------------------------------
// The allow-list
// ----------------------------------------------------------------------------

test('#383 L5 the allow-list: a good list is accepted and the history table is put last', function (): void
{
    $plan = g2ml_oldCopyCheckAllowList(g2mlOldCopyTest_allow());

    assert_true($plan['ok'], $plan['problem']);
    assert_same(['tblSettings'], $plan['small']);
    assert_same('tblActivityLog', $plan['history']);
});

test('#383 L5 the allow-list: names or types that could carry SQL are refused', function (): void
{
    $base = g2mlOldCopyTest_allow();

    $badTable = $base;
    $badTable['tblA`; DROP TABLE x; --'] = $base['tblSettings'];
    assert_false(g2ml_oldCopyCheckAllowList($badTable)['ok'], 'bad table name');

    $badColumn = $base;
    $badColumn['tblSettings'][1]['column'] = 'a`b';
    assert_false(g2ml_oldCopyCheckAllowList($badColumn)['ok'], 'bad column name');

    foreach (['int); DROP TABLE x; --', "enum('a','b'); DROP", 'varchar(10) DEFAULT 1', 'blob', 'json', "enum('it''s')"] as $type)
    {
        $badType = $base;
        $badType['tblSettings'][1]['column_type'] = $type;
        $badType['tblSettings'][1]['data_type']   = strtolower((string) preg_replace('/[^a-zA-Z].*$/s', '', $type));
        assert_false(g2ml_oldCopyCheckAllowList($badType)['ok'], 'bad type: ' . $type);
    }

    $badCollation = $base;
    $badCollation['tblSettings'][1]['collation'] = "x'; DROP";
    assert_false(g2ml_oldCopyCheckAllowList($badCollation)['ok'], 'bad collation');

    $badSet = $base;
    $badSet['tblSettings'][1]['character_set'] = 'utf8`';
    assert_false(g2ml_oldCopyCheckAllowList($badSet)['ok'], 'bad character set');
});

test('#383 L5 the allow-list: password columns and never-copied tables can never be in it', function (): void
{
    foreach (['custUserPassHash', 'custUserSalt', 'custPassword', 'somePassThing', 'apiSecret'] as $column)
    {
        $list = g2mlOldCopyTest_allow();
        $list['tblSettings'][] = ['column' => $column, 'kind' => 'text', 'data_type' => 'varchar', 'column_type' => 'varchar(255)', 'character_set' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'];
        assert_false(g2ml_oldCopyCheckAllowList($list)['ok'], 'refused: ' . $column);
    }

    foreach (['tblCustomerAPIs', 'tblLicenses', 'tblQRCodes'] as $table)
    {
        $list = g2mlOldCopyTest_allow();
        $list[$table] = $list['tblSettings'];
        assert_false(g2ml_oldCopyCheckAllowList($list)['ok'], 'refused: ' . $table);
    }
});

test('#383 L5 the allow-list: an empty list, an empty table, a twice-named column and the progress table name are refused', function (): void
{
    assert_false(g2ml_oldCopyCheckAllowList([])['ok']);

    $empty = g2mlOldCopyTest_allow();
    $empty['tblSettings'] = [];
    assert_false(g2ml_oldCopyCheckAllowList($empty)['ok']);

    $twice = g2mlOldCopyTest_allow();
    $twice['tblSettings'][] = $twice['tblSettings'][0];
    assert_false(g2ml_oldCopyCheckAllowList($twice)['ok']);

    $own = g2mlOldCopyTest_allow();
    $own[G2ML_OLD_COPY_STATE_TABLE] = $own['tblSettings'];
    assert_false(g2ml_oldCopyCheckAllowList($own)['ok']);

    $incomplete = g2mlOldCopyTest_allow();
    unset($incomplete['tblSettings'][0]['column_type']);
    assert_false(g2ml_oldCopyCheckAllowList($incomplete)['ok']);
});

test('#383 L5 the allow-list: the history table needs its number column as a whole number', function (): void
{
    $none = g2mlOldCopyTest_allow();
    array_shift($none['tblActivityLog']);
    assert_false(g2ml_oldCopyCheckAllowList($none)['ok'], 'no number column');

    $text = g2mlOldCopyTest_allow();
    $text['tblActivityLog'][0] = ['column' => 'logUID', 'kind' => 'key', 'data_type' => 'varchar', 'column_type' => 'varchar(20)', 'character_set' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'];
    assert_false(g2ml_oldCopyCheckAllowList($text)['ok'], 'text number column');

    $noHistory = g2mlOldCopyTest_allow();
    unset($noHistory['tblActivityLog']);
    $plan = g2ml_oldCopyCheckAllowList($noHistory);
    assert_true($plan['ok']);
    assert_same('', $plan['history']);
});

// ----------------------------------------------------------------------------
// Building the temporary tables
// ----------------------------------------------------------------------------

test('#383 L5 collation: the old one is kept only when it is utf8mb4 and the new server knows it', function (): void
{
    $known = ['utf8mb4_unicode_ci', 'utf8mb4_general_ci'];

    assert_same('utf8mb4_general_ci', g2ml_oldCopyChooseCollation('utf8mb4_general_ci', $known));
    assert_same('utf8mb4_general_ci', g2ml_oldCopyChooseCollation('UTF8MB4_GENERAL_CI', $known));
    assert_same('utf8mb4_unicode_ci', g2ml_oldCopyChooseCollation('utf8mb4_0900_ai_ci', $known), 'not known to the new server');
    assert_same('utf8mb4_unicode_ci', g2ml_oldCopyChooseCollation('utf8mb3_general_ci', $known), 'older character set');
    assert_same('utf8mb4_unicode_ci', g2ml_oldCopyChooseCollation('', $known));
    assert_same('utf8mb4_unicode_ci', g2ml_oldCopyChooseCollation("utf8mb4_x'; DROP", $known), 'odd text never passes');
});

test('#383 L5 the create statement is built from the allow-list, backticks everything, and uses InnoDB', function (): void
{
    $allow = g2mlOldCopyTest_allow();
    $known = ['utf8mb4_unicode_ci'];
    $sql   = g2ml_oldCopyBuildCreateSql('g2ml_temp', 'tblActivityLog', $allow['tblActivityLog'], $known);

    assert_contains('CREATE TABLE IF NOT EXISTS `g2ml_temp`.`tblActivityLog`', $sql);
    assert_contains('`logUID` bigint NOT NULL', $sql);
    assert_contains('PRIMARY KEY (`logUID`)', $sql);
    assert_contains('`logAction` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL', $sql);
    assert_contains('`logReqData` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL', $sql);
    assert_contains('`activityStart` timestamp NULL DEFAULT NULL', $sql);
    assert_contains('ENGINE=InnoDB', $sql);

    $small = g2ml_oldCopyBuildCreateSql('g2ml_temp', 'tblSettings', $allow['tblSettings'], $known);

    assert_contains('`settingsUID` int unsigned NULL DEFAULT NULL', $small, 'display width dropped, unsigned kept');
    assert_false(strpos($small, 'PRIMARY KEY') !== false, 'no key on a small table');
    assert_false(strpos($small, 'UNIQUE') !== false, 'no unique rule on a small table');
});

test('#383 L5 an enum is held as plain text long enough for its longest value (the allow-list lower-cases the type text)', function (): void
{
    $column = ['column' => 'settingsScope', 'kind' => 'text', 'data_type' => 'enum', 'column_type' => "enum('','[default]','system','organisation','user')", 'character_set' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'];
    $sql    = g2ml_oldCopyBuildCreateSql('db', 'tblSettings', [$column], ['utf8mb4_unicode_ci']);

    assert_contains('`settingsScope` varchar(12) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL', $sql);
    assert_false(strpos($sql, 'enum') !== false, 'no enum in the copy');

    $empty = ['column' => 'x', 'kind' => 'text', 'data_type' => 'enum', 'column_type' => "enum('')", 'character_set' => '', 'collation' => ''];
    assert_contains('`x` varchar(1)', g2ml_oldCopyBuildCreateSql('db', 'tblX', [$empty], []));
});

test('#383 L5 the create statement refuses a bad type or name even if the list check was skipped', function (): void
{
    $column = ['column' => 'a', 'kind' => 'text', 'data_type' => 'varchar', 'column_type' => 'varchar(10) DEFAULT 1; --', 'character_set' => '', 'collation' => ''];

    assert_true(g2mlOldCopyTest_refuses(function () use ($column): void { g2ml_oldCopyBuildCreateSql('db', 'tblX', [$column], []); }));
    assert_true(g2mlOldCopyTest_refuses(function (): void { g2ml_oldCopyBuildCreateSql('db`x', 'tblX', [], []); }));
    assert_true(g2mlOldCopyTest_refuses(function (): void { g2ml_oldCopyBuildCreateSql('db', 'tbl`X', [], []); }));
});

test('#383 L5 the progress table is made by fixed text and carries no data from anywhere', function (): void
{
    $sql = g2ml_oldCopyBuildStateSql('g2ml_temp');

    assert_contains('`g2ml_temp`.`g2ml_copy_state`', $sql);
    assert_contains('PRIMARY KEY (`tableName`)', $sql);
    assert_contains('ENGINE=InnoDB', $sql);

    foreach (G2ML_OLD_COPY_STATE_FIELDS as $field)
    {
        assert_contains('`' . $field . '`', $sql, 'state field ' . $field);
    }
});

// ----------------------------------------------------------------------------
// Reading a batch
// ----------------------------------------------------------------------------

test('#383 L5 the batch statement orders by the number, uses a digits-only number and only SELECT', function (): void
{
    $sql = g2ml_oldCopyBatchSql('mwtools_mwlink', 'tblActivityLog', ['logUID', 'logAction'], 'logUID', '1234', null, 500, false);

    assert_same('SELECT `logUID`, `logAction` FROM `mwtools_mwlink`.`tblActivityLog` WHERE `logUID` > 1234 ORDER BY `logUID` ASC LIMIT 500', $sql);
    assert_true(g2ml_oldSourceStatementAllowed($sql), 'passes the read-only guard');

    $first = g2ml_oldCopyBatchSql('mwtools_mwlink', 'tblActivityLog', ['logUID'], 'logUID', null, null, 100, false);
    assert_contains('`logUID` IS NOT NULL', $first);
    assert_true(g2ml_oldSourceStatementAllowed($first));

    $changed = g2ml_oldCopyBatchSql('mwtools_mwlink', 'tblActivityLog', ['logUID'], 'logUID', '7', '50006', 100, true);
    assert_contains('`logUID` > 7 AND `logUID` <= 50006 AND `requestLastUpdate` >= ?', $changed);
    assert_true(g2ml_oldSourceStatementAllowed($changed));

    $whole = g2ml_oldCopyWholeSql('mwtools_mwlink', 'tblSettings', ['settingsUID']);
    assert_same('SELECT `settingsUID` FROM `mwtools_mwlink`.`tblSettings`', $whole);
    assert_true(g2ml_oldSourceStatementAllowed($whole));
});

test('#383 L5 the batch statement refuses a number, a size or a name that is not plain', function (): void
{
    foreach (['1; DROP TABLE x', '-1', '1.5', '', ' 1', '12345678901234567890123', '0x10', "1\n"] as $bad)
    {
        assert_true(g2mlOldCopyTest_refuses(function () use ($bad): void { g2ml_oldCopyBatchSql('db', 'tblA', ['a'], 'logUID', $bad, null, 10, false); }), 'number refused: ' . $bad);
    }

    assert_true(g2mlOldCopyTest_refuses(function (): void { g2ml_oldCopyBatchSql('db', 'tblA', ['a'], 'logUID', null, null, 0, false); }));
    assert_true(g2mlOldCopyTest_refuses(function (): void { g2ml_oldCopyBatchSql('db', 'tblA', ['a'], 'logUID', null, null, 10001, false); }));
    assert_true(g2mlOldCopyTest_refuses(function (): void { g2ml_oldCopyBatchSql('db', 'tblA', ['a`b'], 'logUID', null, null, 10, false); }));
    assert_true(g2mlOldCopyTest_refuses(function (): void { g2ml_oldCopyBatchSql('db`x', 'tblA', ['a'], 'logUID', null, null, 10, false); }));
    assert_true(g2mlOldCopyTest_refuses(function (): void { g2ml_oldCopyWholeSql('db', 'tbl A', ['a']); }));
});

test('#383 L5 the history number is "safe" only when it is 1 to 20 digits', function (): void
{
    assert_true(g2ml_oldCopyKeyIsSafe('0'));
    assert_true(g2ml_oldCopyKeyIsSafe('621000'));
    assert_true(g2ml_oldCopyKeyIsSafe('18446744073709551615'));
    assert_false(g2ml_oldCopyKeyIsSafe(''));
    assert_false(g2ml_oldCopyKeyIsSafe('1 OR 1=1'));
    assert_false(g2ml_oldCopyKeyIsSafe(5));
    assert_false(g2ml_oldCopyKeyIsSafe(null));
});

// ----------------------------------------------------------------------------
// Batch planning
// ----------------------------------------------------------------------------

test('#383 L5 trimming a batch keeps at least one row and never goes over the data limit', function (): void
{
    assert_same(0, g2ml_oldCopyTrimBatch([], 100));
    assert_same(1, g2ml_oldCopyTrimBatch([500], 100), 'one huge row still gets through');
    assert_same(3, g2ml_oldCopyTrimBatch([40, 40, 20, 1], 100));
    assert_same(2, g2ml_oldCopyTrimBatch([40, 40, 21, 1], 100));
    assert_same(4, g2ml_oldCopyTrimBatch([10, 10, 10, 10], 100));
});

test('#383 L5 splitting into insert statements respects the data budget and the value count', function (): void
{
    assert_same([], g2ml_oldCopyChunkRows([], 100, 5));
    assert_same([[0, 4]], g2ml_oldCopyChunkRows([10, 10, 10, 10], 100, 5));
    assert_same([[0, 2], [2, 2]], g2ml_oldCopyChunkRows([60, 30, 60, 30], 100, 5));
    assert_same([[0, 1], [1, 1]], g2ml_oldCopyChunkRows([500, 500], 100, 5), 'a row bigger than the budget gets its own statement');

    $many = array_fill(0, 25000, 1);
    $perChunk = intdiv(G2ML_OLD_COPY_MAX_PLACEHOLDERS, 10);

    foreach (g2ml_oldCopyChunkRows($many, 100000000, 10) as $chunk)
    {
        assert_true($chunk[1] <= $perChunk, 'no statement carries more values than the database allows');
    }

    $total = 0;

    foreach (g2ml_oldCopyChunkRows($many, 100000000, 10) as $chunk)
    {
        $total = $total + $chunk[1];
    }

    assert_same(25000, $total, 'every row is in some statement');
});

test('#383 L5 the next batch size shrinks to what fitted, grows when there is room and stays inside the plan limits', function (): void
{
    assert_same(300, g2ml_oldCopyNextBatchSize(1000, 1000, 300, 9000000, 1.0), 'cut short: the size that fitted');
    assert_same(G2ML_OLD_COPY_BATCH_MIN_ROWS, g2ml_oldCopyNextBatchSize(1000, 1000, 5, 9000000, 1.0), 'never below the smallest');
    assert_same(2000, g2ml_oldCopyNextBatchSize(1000, 1000, 1000, 1000, 0.1), 'small and quick: twice as big');
    assert_same(G2ML_OLD_COPY_BATCH_MAX_ROWS, g2ml_oldCopyNextBatchSize(8000, 8000, 8000, 1000, 0.1), 'never above the largest');
    assert_same(1000, g2ml_oldCopyNextBatchSize(1000, 1000, 1000, 6000000, 0.1), 'lots of data: stays');
    assert_same(1000, g2ml_oldCopyNextBatchSize(1000, 1000, 1000, 1000, 5.0), 'slow: stays');
    assert_same(1000, g2ml_oldCopyNextBatchSize(1000, 400, 400, 1000, 0.1), 'the end of the table: stays');
});

test('#383 L5 a row is sized by its values and null counts as nothing', function (): void
{
    assert_true(g2ml_oldCopyRowBytes(['a' => null, 'b' => null]) < g2ml_oldCopyRowBytes(['a' => 'x', 'b' => null]));
    assert_true(g2ml_oldCopyRowBytes(['a' => str_repeat('x', 1000)]) >= 1000);
});

test('#383 L5 values from the old server become text and null stays null', function (): void
{
    $rows = g2ml_oldCopyRowsAsText([['a' => 5, 'b' => null, 'c' => '0000-00-00 00:00:00', 'd' => 'x']]);

    assert_same([['a' => '5', 'b' => null, 'c' => '0000-00-00 00:00:00', 'd' => 'x']], $rows);
});

// ----------------------------------------------------------------------------
// State and resuming
// ----------------------------------------------------------------------------

/**
 * A state row for the tests.
 *
 * @param  string      $table
 * @param  string      $phase
 * @param  string|null $takenAt
 * @return array<string, mixed>
 */
function g2mlOldCopyTest_state(string $table, string $phase, ?string $takenAt = null): array
{
    return [
        'tableName' => $table, 'phase' => $phase, 'rowsCopied' => 0, 'lastKey' => null, 'changedKey' => null,
        'batchSize' => 10000, 'sourceRows' => null, 'takenAt' => $takenAt, 'changedSince' => null,
        'finishedAt' => null, 'passNumber' => 1, 'note' => null,
    ];
}

test('#383 L5 resuming: small tables first in order, then the history, then nothing', function (): void
{
    $small = ['tblA', 'tblB'];

    $states = ['tblA' => g2mlOldCopyTest_state('tblA', 'pending'), 'tblB' => g2mlOldCopyTest_state('tblB', 'pending'), 'tblActivityLog' => g2mlOldCopyTest_state('tblActivityLog', 'pending')];
    assert_same(['table' => 'tblA', 'action' => 'reload'], g2ml_oldCopyNextAction($states, $small, 'tblActivityLog'));

    $states['tblA']['phase'] = 'done';
    assert_same(['table' => 'tblB', 'action' => 'reload'], g2ml_oldCopyNextAction($states, $small, 'tblActivityLog'));

    $states['tblB']['phase'] = 'done';
    assert_same(['table' => 'tblActivityLog', 'action' => 'pending'], g2ml_oldCopyNextAction($states, $small, 'tblActivityLog'));

    $states['tblActivityLog']['phase'] = 'copying';
    assert_same(['table' => 'tblActivityLog', 'action' => 'copying'], g2ml_oldCopyNextAction($states, $small, 'tblActivityLog'), 'resumes in the middle of the history');

    $states['tblActivityLog']['phase'] = 'changed';
    assert_same(['table' => 'tblActivityLog', 'action' => 'changed'], g2ml_oldCopyNextAction($states, $small, 'tblActivityLog'));

    $states['tblActivityLog']['phase'] = 'done';
    assert_same(['table' => '', 'action' => 'none'], g2ml_oldCopyNextAction($states, $small, 'tblActivityLog'));
});

test('#383 L5 resuming: a missing or odd state starts that table again, and there may be no history table', function (): void
{
    assert_same(['table' => 'tblA', 'action' => 'reload'], g2ml_oldCopyNextAction([], ['tblA'], ''));
    assert_same(['table' => 'tblActivityLog', 'action' => 'pending'], g2ml_oldCopyNextAction([], [], 'tblActivityLog'));
    assert_same(['table' => 'tblActivityLog', 'action' => 'pending'], g2ml_oldCopyNextAction(['tblActivityLog' => g2mlOldCopyTest_state('tblActivityLog', 'strange')], [], 'tblActivityLog'));
    assert_same(['table' => '', 'action' => 'none'], g2ml_oldCopyNextAction(['tblA' => g2mlOldCopyTest_state('tblA', 'done')], ['tblA'], ''));
});

test('#383 L5 "changed since" is the last copy start less five minutes, in UTC, and null without an earlier copy', function (): void
{
    assert_same('2026-12-08 10:55:00', g2ml_oldCopyChangedSince('2026-12-08 11:00:00'));
    assert_same('2026-12-07 23:57:30', g2ml_oldCopyChangedSince('2026-12-08 00:02:30'), 'across midnight');
    assert_same(null, g2ml_oldCopyChangedSince(null));
    assert_same(null, g2ml_oldCopyChangedSince('last tuesday'));
    assert_same(null, g2ml_oldCopyChangedSince("2026-12-08 11:00:00'; DROP"));
});

test('#383 L5 bring newer records: small tables go back to pending, the history keeps its place and looks for changes', function (): void
{
    $small = g2mlOldCopyTest_state('tblA', 'done', '2026-12-08 11:00:00');
    $small['rowsCopied'] = 30;
    $fields = g2ml_oldCopyNewerFields('tblA', false, $small);

    assert_same('pending', $fields['phase']);
    assert_same(0, $fields['rowsCopied']);
    assert_same(2, $fields['passNumber']);
    assert_false(array_key_exists('changedSince', $fields));
    assert_false(array_key_exists('lastKey', $fields), 'the history place is never part of a small table');

    $history = g2mlOldCopyTest_state('tblActivityLog', 'done', '2026-12-08 11:00:00');
    $history['lastKey'] = '5000';
    $fields = g2ml_oldCopyNewerFields('tblActivityLog', true, $history);

    assert_same('pending', $fields['phase']);
    assert_same('2026-12-08 10:55:00', $fields['changedSince']);
    assert_same(null, $fields['changedKey']);
    assert_false(array_key_exists('lastKey', $fields), 'the highest copied number is kept, so the pass carries on after it');

    $fresh = g2ml_oldCopyNewerFields('tblActivityLog', true, g2mlOldCopyTest_state('tblActivityLog', 'done'));
    assert_same(null, $fresh['changedSince'], 'no earlier copy start, no changed-rows pass');
});

test('#383 L5 progress: finished tables count whole, started tables by rows, unstarted ones nothing', function (): void
{
    assert_same(0, g2ml_oldCopyPercent([]));

    $a = g2mlOldCopyTest_state('tblA', 'done');
    $a['sourceRows'] = 100;
    $b = g2mlOldCopyTest_state('tblB', 'copying');
    $b['sourceRows'] = 100;
    $b['rowsCopied'] = 50;

    assert_same(75, g2ml_oldCopyPercent(['tblA' => $a, 'tblB' => $b]));

    $b['phase'] = 'done';
    $b['rowsCopied'] = 100;
    assert_same(100, g2ml_oldCopyPercent(['tblA' => $a, 'tblB' => $b]));

    $c = g2mlOldCopyTest_state('tblC', 'pending');
    $c['sourceRows'] = 100;
    $c['rowsCopied'] = 90;
    assert_same(0, g2ml_oldCopyPercent(['tblC' => $c]), 'pending counts nothing');
});

// ----------------------------------------------------------------------------
// Sentences and the source itself
// ----------------------------------------------------------------------------

test('#383 L5 a changed-rows read must have an upper limit, and the limit must be a plain number', function (): void
{
    assert_true(g2mlOldCopyTest_refuses(function (): void { g2ml_oldCopyBatchSql('db', 'tblA', ['a'], 'logUID', '5', null, 10, true); }), 'no unbounded changed-rows read');
    assert_true(g2mlOldCopyTest_refuses(function (): void { g2ml_oldCopyBatchSql('db', 'tblA', ['a'], 'logUID', '5', '9; DROP', 10, true); }));
    assert_true(g2mlOldCopyTest_refuses(function (): void { g2ml_oldCopyBatchSql('db', 'tblA', ['a'], 'logUID', '5', '-9', 10, false); }));
});

test('#383 L5 the changed-rows window starts at the next number that exists and is 50,000 numbers wide', function (): void
{
    assert_same(['after' => '99', 'upTo' => '50099'], g2ml_oldCopyChangedWindow('100'));
    assert_same(['after' => null, 'upTo' => '49999'], g2ml_oldCopyChangedWindow('0'));
    assert_same(['after' => '1', 'upTo' => '50001'], g2ml_oldCopyChangedWindow('2'));
    assert_same(null, g2ml_oldCopyChangedWindow(''));
    assert_same(null, g2ml_oldCopyChangedWindow('1 OR 1'));
    assert_same(null, g2ml_oldCopyChangedWindow('18446744073709551615'), 'too large to add to safely');
});

test('#383 L5 the changed-rows pass moves on after a full batch, a trimmed batch, or a whole window', function (): void
{
    assert_same('4100', g2ml_oldCopyChangedCursor(300, 300, 300, '4100', '50099'), 'a full batch: carry on after its last row');
    assert_same('4100', g2ml_oldCopyChangedCursor(300, 120, 300, '4100', '50099'), 'a trimmed batch: carry on after what was written');
    assert_same('50099', g2ml_oldCopyChangedCursor(40, 40, 300, '4100', '50099'), 'a short batch: the window is done');
    assert_same('50099', g2ml_oldCopyChangedCursor(0, 0, 300, null, '50099'), 'nothing found: the window is done');
});

test('#383 L5 a number column is "unique" only when an index of that one column forbids repeats', function (): void
{
    $unique = [['indexName' => 'activityUID', 'nonUnique' => '0', 'seq' => '1', 'columnName' => 'logUID']];
    $plain  = [['indexName' => 'logUID', 'nonUnique' => '1', 'seq' => '1', 'columnName' => 'logUID']];
    $pair   = [['indexName' => 'combo', 'nonUnique' => '0', 'seq' => '1', 'columnName' => 'logUID'], ['indexName' => 'combo', 'nonUnique' => '0', 'seq' => '2', 'columnName' => 'other']];

    assert_true(g2ml_oldCopyKeyIsUnique($unique, 'logUID'));
    assert_true(g2ml_oldCopyKeyIsUnique($unique, 'LOGUID'), 'capitals do not matter');
    assert_false(g2ml_oldCopyKeyIsUnique($plain, 'logUID'), 'an index that allows repeats');
    assert_false(g2ml_oldCopyKeyIsUnique($pair, 'logUID'), 'unique only together with another column');
    assert_false(g2ml_oldCopyKeyIsUnique([], 'logUID'), 'no index at all');
    assert_false(g2ml_oldCopyKeyIsUnique($unique, 'other'));
});

test('#383 L5 error sentences name only the error number, never database text', function (): void
{
    foreach ([1044, 1045, 1049, 1114, 1153, 1205, 1146, 9999] as $number)
    {
        $sentence = g2ml_oldCopyErrorSentence($number);

        assert_contains('(error ' . $number . ')', $sentence);
        assert_true(substr($sentence, -1) === '.', 'a whole sentence');
    }

    assert_contains('not allowed', g2ml_oldCopyErrorSentence(1044));
});

test('#383 L5 the copier file takes no password, writes no shorthand and reads the old side only through the guarded library', function (): void
{
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/setup/old_source_copy.php');

    assert_false(preg_match('/function\s+\w+\([^)]*\$\w*(password|passwd|secret)/i', $source) === 1, 'no function takes a password');
    assert_false(strpos($source, '<?=') !== false, 'no short echo');
    assert_false(strpos($source, '?:') !== false, 'no Elvis operator');
    assert_false(strpos($source, '??') !== false, 'no null coalescing');
    assert_false(strpos($source, 'custUserPassHash') !== false, 'never names the password hash');
    assert_false(strpos($source, 'custUserSalt') !== false, 'never names the salt');

    // Every call that sends something to the old server goes through g2ml_oldSourceQuery / RunStatement, never mysqli directly.
    assert_false(preg_match('/\$old->(query|real_query|multi_query|prepare)\(/', $source) === 1, 'the old connection is never used directly');
    assert_false(preg_match('/mysqli_(query|real_query|multi_query|prepare)\(\s*\$old/', $source) === 1, 'the old connection is never used directly (procedural)');
});
