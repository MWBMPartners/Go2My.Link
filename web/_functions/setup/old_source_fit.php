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
 * Go2My.Link — Does the old MWlink database fit the move? (L4)
 * ============================================================================
 *
 * Work item L4 of docs/plans/2026-12-08-installer-live-import-from-old-database.md
 * (decision D-131). Before the wizard copies anything from the OLD database
 * (which may be on another server), it must know that the old tables and
 * columns are the ones the move expects. This file answers that, in plain
 * words, and produces the column allow-list the copier (L5) will use.
 *
 * It does what sections 1 and 2 of web/_sql/dry_run.sql do, but over the old
 * server's catalogue (information_schema, the database's own list of its
 * tables and columns) read through the read-only doorway in old_source.php:
 *
 *   - is the old database there;
 *   - is every table the move reads there;
 *   - is every column the move reads there, and does it hold a suitable kind
 *     of value (the same rules as dry_run.sql: whole numbers, dates, dates
 *     with no fractions of a second, and nothing binary where text is read);
 *   - which old columns does the move NOT read (ignored, but listed);
 *   - which unread columns have a name that suggests "switched off, deleted,
 *     suspended or confirmed" (these stop the move until someone accepts
 *     them, exactly as dry_run.sql does).
 *
 * THE LIST OF TABLES AND COLUMNS IS NOT COPIED HERE. It is read, at run time,
 * from the block between "-- BEGIN LIST: old columns" and "-- END LIST" in
 * web/_sql/dry_run.sql, so there is one source of truth.
 *
 * THE ALLOW-LIST is only the columns that list names, and only when the whole
 * check passes. It can never hold the old password hash, salt or password
 * columns, nor anything from the API key, licence or QR code tables: those are
 * refused when the list is read, and again when the allow-list is built.
 *
 * NAMES FROM A REMOTE SERVER ARE NOT TRUSTED. Every table, column, character
 * set and collation name that comes back from the old server must match a
 * strict pattern before it is used, and every column type must match a strict
 * pattern for the copy to accept it. Anything else is ignored and counted. The
 * copier must still put a backtick round every name it uses in SQL.
 *
 * This file only reads. It does not connect (the wizard does, through
 * g2ml_oldSourceOpen()), writes nothing, and never shows server text.
 *
 * Dependencies: old_source.php (g2ml_oldSourceQuery, g2ml_oldSourceReadOnly,
 *               g2ml_oldSourceCheckDatabaseName).
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #383 (L4)
 * ============================================================================
 */

// Direct access guard: compare the real resolved paths (#198).
$g2mlGuardScriptPath = ''; // No script path yet.

if (isset($_SERVER['SCRIPT_FILENAME'])) // The server names the script being run.
{
    $g2mlGuardScriptPath = (string) $_SERVER['SCRIPT_FILENAME']; // Its path.
}

// https://www.php.net/manual/en/function.realpath.php
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__)) // This file was asked for itself.
{
    header('Location: https://go2my.link'); // Send the visitor to the site.
    exit; // Run nothing.
}

unset($g2mlGuardScriptPath); // Not needed again.

require_once __DIR__ . DIRECTORY_SEPARATOR . 'old_source.php'; // The read-only doorway to the old database.

/** Where the list of old columns lives, relative to the web folder. */
const G2ML_OLD_FIT_LIST_FILE = '_sql/dry_run.sql';

/** The old tables that are never read, whatever any list says. */
const G2ML_OLD_FIT_NEVER_TABLES = ['tblcustomerapis', 'tbllicenses', 'tblqrcodes'];

/** The old columns that are never read, in any table, whatever any list says. */
const G2ML_OLD_FIT_NEVER_COLUMNS = ['custuserpasshash', 'custusersalt', 'custpassword'];

/** The words in a column name that suggest it holds a password or a secret. */
const G2ML_OLD_FIT_SECRET_WORDS = '/pass|salt|hash|secret/i';

/** The words in a column name that suggest it says a row is switched off, deleted or confirmed. */
const G2ML_OLD_FIT_SWITCH_WORDS = '/activ|enabl|disabl|status|delet|remov|suspend|verif|confirm|block|banned|lock|hidden|archiv|approv|valid|publish|expir/';

/** The old tables whose unread columns are searched for the words above (as in dry_run.sql). */
const G2ML_OLD_FIT_SWITCH_TABLES = ['tblCustomerOrg', 'tblCustomers', 'tblCategories', 'tblShortURLs'];

/** The kinds a column in the list may have (as in dry_run.sql). */
const G2ML_OLD_FIT_KINDS = ['key', 'text', 'number', 'flag', 'date', 'exact-date'];

// ============================================================================
// 1. Names and types
// ============================================================================

/**
 * Is this a name that is safe to use for a table or column? Letters, digits
 * and underscores, starting with a letter, at most 64 characters (the longest
 * name MySQL allows). Nothing else, so no quote, space, dot or dash can ever
 * reach SQL through a name.
 *
 * @param  mixed $name
 * @return bool
 */
function g2ml_oldSourceFitValidName(mixed $name): bool
{
    if (!is_string($name))
    {
        return false;
    }

    return preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $name) === 1;
}

/**
 * Is this table or column one that must never be copied? True for the old
 * password hash, salt and password columns, for anything whose name suggests
 * a password, and for the API key, licence and QR code tables.
 *
 * @param  string $table   The old table name ('' when only a column is asked about).
 * @param  string $column  The old column name ('' when only a table is asked about).
 * @return bool
 */
function g2ml_oldSourceFitIsForbidden(string $table, string $column): bool
{
    if ($table !== '' && in_array(strtolower($table), G2ML_OLD_FIT_NEVER_TABLES, true))
    {
        return true;
    }

    if ($column !== '')
    {
        if (in_array(strtolower($column), G2ML_OLD_FIT_NEVER_COLUMNS, true))
        {
            return true;
        }

        if (preg_match(G2ML_OLD_FIT_SECRET_WORDS, $column) === 1)
        {
            return true;
        }
    }

    return false;
}

/**
 * Can the copier handle this kind of column, written exactly like this? The
 * type text must match a strict pattern, so that nothing but a plain type can
 * ever be put into a CREATE TABLE statement. Allowed: whole numbers (optionally
 * unsigned), varchar(n), char(n), the four text types, enum with plain values,
 * timestamp, datetime and date.
 *
 * @param  string $dataType    As in information_schema (for example 'varchar').
 * @param  string $columnType  As in information_schema (for example 'varchar(255)').
 * @return bool
 */
function g2ml_oldSourceFitTypeAllowed(string $dataType, string $columnType): bool
{
    $dataType   = strtolower($dataType);
    $columnType = strtolower($columnType);

    if (in_array($dataType, ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'], true))
    {
        return preg_match('/^' . $dataType . '(\(\d{1,3}\))?( unsigned)?$/D', $columnType) === 1;
    }

    if ($dataType === 'varchar')
    {
        return preg_match('/^varchar\(\d{1,5}\)$/D', $columnType) === 1;
    }

    if ($dataType === 'char')
    {
        return preg_match('/^char\(\d{1,3}\)$/D', $columnType) === 1;
    }

    if (in_array($dataType, ['tinytext', 'text', 'mediumtext', 'longtext'], true))
    {
        return $columnType === $dataType;
    }

    if ($dataType === 'enum')
    {
        return preg_match('/^enum\(\'[A-Za-z0-9_ .\-\/\[\]]{0,60}\'(,\'[A-Za-z0-9_ .\-\/\[\]]{0,60}\'){0,63}\)$/D', $columnType) === 1;
    }

    if ($dataType === 'timestamp' || $dataType === 'datetime')
    {
        return preg_match('/^' . $dataType . '(\(\d\))?$/D', $columnType) === 1;
    }

    if ($dataType === 'date')
    {
        return $columnType === 'date';
    }

    return false;
}

// ============================================================================
// 2. The list of old columns the move reads
// ============================================================================

/**
 * Read the list of old tables and columns the move reads, from dry_run.sql, at
 * run time. The first block between "-- BEGIN LIST: old columns" and
 * "-- END LIST: old columns" is read (dry_run.sql keeps identical copies, and a
 * unit test checks that they match).
 *
 * The list is refused (ok = false) when: the file or the block cannot be read;
 * a name or kind is not valid; the same column appears twice; or it holds a
 * table or column that must never be copied.
 *
 * @param  string|null $path  For tests: another file to read. Default: dry_run.sql.
 * @return array{ok: bool, problem: string, columns: array<int, array{table: string, column: string, kind: string}>}
 */
function g2ml_oldSourceFitReadList(?string $path = null): array
{
    if ($path === null)
    {
        $path = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, G2ML_OLD_FIT_LIST_FILE);
    }

    $failure = ['ok' => false, 'problem' => '', 'columns' => []];

    $sql = @file_get_contents($path);

    if (!is_string($sql))
    {
        $failure['problem'] = 'The file that lists the old columns could not be read.';

        return $failure;
    }

    if (preg_match('/-- BEGIN LIST: old columns\R(.*?)\R-- END LIST: old columns/s', $sql, $block) !== 1)
    {
        $failure['problem'] = 'The list of old columns was not found in the check file.';

        return $failure;
    }

    $found = preg_match_all('/\'([^\']*)\'(?:\s+AS\s+`oldTable`)?\s*,\s*\'([^\']*)\'(?:\s+AS\s+`oldColumn`)?\s*,\s*\'([^\']*)\'/', $block[1], $matches, PREG_SET_ORDER);

    if ($found === false || $found === 0)
    {
        $failure['problem'] = 'The list of old columns is empty.';

        return $failure;
    }

    $columns = [];
    $seen    = [];

    foreach ($matches as $match)
    {
        $table  = $match[1];
        $column = $match[2];
        $kind   = $match[3];

        if (!g2ml_oldSourceFitValidName($table) || !g2ml_oldSourceFitValidName($column))
        {
            $failure['problem'] = 'The list of old columns holds a name that is not a plain name.';

            return $failure;
        }

        if (!in_array($kind, G2ML_OLD_FIT_KINDS, true))
        {
            $failure['problem'] = 'The list of old columns holds a kind of value that is not known.';

            return $failure;
        }

        if (g2ml_oldSourceFitIsForbidden($table, $column))
        {
            $failure['problem'] = 'The list of old columns names a password column or a table that is never copied.';

            return $failure;
        }

        $key = strtolower($table . '.' . $column);

        if (isset($seen[$key]))
        {
            $failure['problem'] = 'The list of old columns names the same column twice.';

            return $failure;
        }

        $seen[$key] = true;
        $columns[]  = ['table' => $table, 'column' => $column, 'kind' => $kind];
    }

    return ['ok' => true, 'problem' => '', 'columns' => $columns];
}

// ============================================================================
// 3. Reading the old server's catalogue
// ============================================================================

/**
 * Make the catalogue from the rows the old server returned. Any name that is
 * not a plain name, or any text that is not plain, is left out and counted, so
 * a hostile or odd server cannot slip anything into later SQL.
 *
 * @param  array<int, array<string, mixed>> $schemaRows  One row per database found.
 * @param  array<int, array<string, mixed>> $tableRows   Keys: tableName, engine, collation, roughRows.
 * @param  array<int, array<string, mixed>> $columnRows  Keys: tableName, columnName, columnType, dataType,
 *                                                       characterSet, collation, precision, position.
 * @return array{database_found: bool, tables: array<string, array{engine: string, collation: string, rough_rows: int}>, columns: array<string, array<string, array{column_type: string, data_type: string, character_set: string, collation: string, precision: int, position: int}>>, ignored_names: int}
 */
function g2ml_oldSourceFitBuildCatalogue(array $schemaRows, array $tableRows, array $columnRows): array
{
    $catalogue = [
        'database_found' => count($schemaRows) > 0,
        'tables'         => [],
        'columns'        => [],
        'ignored_names'  => 0,
    ];

    foreach ($tableRows as $row)
    {
        $name = '';

        if (isset($row['tableName']))
        {
            $name = (string) $row['tableName'];
        }

        if (!g2ml_oldSourceFitValidName($name))
        {
            $catalogue['ignored_names'] = $catalogue['ignored_names'] + 1;

            continue;
        }

        $rough = 0;

        if (isset($row['roughRows']) && is_numeric($row['roughRows']))
        {
            $rough = (int) $row['roughRows'];
        }

        $catalogue['tables'][$name] = [
            'engine'     => g2ml_oldSourceFitPlainText($row, 'engine'),
            'collation'  => g2ml_oldSourceFitPlainText($row, 'collation'),
            'rough_rows' => $rough,
        ];
    }

    foreach ($columnRows as $row)
    {
        $table  = '';
        $column = '';

        if (isset($row['tableName']))
        {
            $table = (string) $row['tableName'];
        }

        if (isset($row['columnName']))
        {
            $column = (string) $row['columnName'];
        }

        if (!g2ml_oldSourceFitValidName($table) || !g2ml_oldSourceFitValidName($column))
        {
            $catalogue['ignored_names'] = $catalogue['ignored_names'] + 1;

            continue;
        }

        $precision = 0;

        if (isset($row['precision']) && is_numeric($row['precision']))
        {
            $precision = (int) $row['precision'];
        }

        $position = 0;

        if (isset($row['position']) && is_numeric($row['position']))
        {
            $position = (int) $row['position'];
        }

        if (!isset($catalogue['columns'][$table]))
        {
            $catalogue['columns'][$table] = [];
        }

        $catalogue['columns'][$table][$column] = [
            'column_type'   => strtolower(g2ml_oldSourceFitText($row, 'columnType')),
            'data_type'     => strtolower(g2ml_oldSourceFitText($row, 'dataType')),
            'character_set' => g2ml_oldSourceFitPlainText($row, 'characterSet'),
            'collation'     => g2ml_oldSourceFitPlainText($row, 'collation'),
            'precision'     => $precision,
            'position'      => $position,
        ];
    }

    return $catalogue;
}

/**
 * A row's value as text ('' when it is missing or empty in the database).
 *
 * @param  array<string, mixed> $row
 * @param  string               $key
 * @return string
 */
function g2ml_oldSourceFitText(array $row, string $key): string
{
    if (!isset($row[$key]))
    {
        return '';
    }

    if (!is_scalar($row[$key]))
    {
        return '';
    }

    return (string) $row[$key];
}

/**
 * A row's value as text, but only when it is a plain word (letters, digits and
 * underscores), such as an engine, character set or collation name. Anything
 * else comes back as ''.
 *
 * @param  array<string, mixed> $row
 * @param  string               $key
 * @return string
 */
function g2ml_oldSourceFitPlainText(array $row, string $key): string
{
    $text = g2ml_oldSourceFitText($row, $key);

    if (preg_match('/^[A-Za-z0-9_]{1,64}$/D', $text) !== 1)
    {
        return '';
    }

    return $text;
}

/**
 * Read the old database's catalogue from the old server, inside a read-only
 * transaction, using only the guarded reading function. Reads: is the database
 * there, its tables, and all of their columns.
 *
 * @param  mysqli $link      An open connection from g2ml_oldSourceOpen().
 * @param  string $database  The old database's name (checked against the name rule).
 * @return array{ok: bool, message: string, catalogue: array<string, mixed>}
 */
function g2ml_oldSourceFitReadCatalogue(mysqli $link, string $database): array
{
    $failure = ['ok' => false, 'message' => '', 'catalogue' => []];

    if (!g2ml_oldSourceCheckDatabaseName($database))
    {
        $failure['message'] = 'The old database name is not a plain name.';

        return $failure;
    }

    $outcome = g2ml_oldSourceReadOnly($link, function (mysqli $readLink) use ($database): array
    {
        $schemas = g2ml_oldSourceQuery(
            $readLink,
            'SELECT `SCHEMA_NAME` AS `schemaName` FROM `information_schema`.`SCHEMATA` WHERE `SCHEMA_NAME` = ?',
            [$database]
        );

        if ($schemas['ok'] !== true)
        {
            return $schemas;
        }

        $tables = g2ml_oldSourceQuery(
            $readLink,
            'SELECT `TABLE_NAME` AS `tableName`, `ENGINE` AS `engine`, `TABLE_COLLATION` AS `collation`, `TABLE_ROWS` AS `roughRows` '
            . 'FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = ? AND `TABLE_TYPE` = ? ORDER BY `TABLE_NAME`',
            [$database, 'BASE TABLE']
        );

        if ($tables['ok'] !== true)
        {
            return $tables;
        }

        $columns = g2ml_oldSourceQuery(
            $readLink,
            'SELECT `TABLE_NAME` AS `tableName`, `COLUMN_NAME` AS `columnName`, `COLUMN_TYPE` AS `columnType`, `DATA_TYPE` AS `dataType`, '
            . '`CHARACTER_SET_NAME` AS `characterSet`, `COLLATION_NAME` AS `collation`, `DATETIME_PRECISION` AS `precision`, `ORDINAL_POSITION` AS `position` '
            . 'FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = ? ORDER BY `TABLE_NAME`, `ORDINAL_POSITION`',
            [$database]
        );

        if ($columns['ok'] !== true)
        {
            return $columns;
        }

        return [
            'ok'      => true,
            'schemas' => $schemas['rows'],
            'tables'  => $tables['rows'],
            'columns' => $columns['rows'],
        ];
    });

    if (!is_array($outcome))
    {
        $failure['message'] = 'The old server would not start a read-only reading, so nothing was read.';

        return $failure;
    }

    if ($outcome['ok'] !== true)
    {
        $failure['message'] = (string) $outcome['message'];

        return $failure;
    }

    return [
        'ok'        => true,
        'message'   => '',
        'catalogue' => g2ml_oldSourceFitBuildCatalogue($outcome['schemas'], $outcome['tables'], $outcome['columns']),
    ];
}

// ============================================================================
// 4. The check itself
// ============================================================================

/**
 * What is wrong with one old column the move reads, as dry_run.sql decides it?
 * 'ok' when nothing; otherwise a plain sentence. The copy's own type rules are
 * applied as well, because a column the copier cannot build must stop the
 * move before anything is copied.
 *
 * @param  string               $kind    One of G2ML_OLD_FIT_KINDS.
 * @param  array<string, mixed> $found   The column's catalogue entry.
 * @return string
 */
function g2ml_oldSourceFitColumnStatus(string $kind, array $found): string
{
    $dataType   = (string) $found['data_type'];
    $columnType = (string) $found['column_type'];
    $whole      = ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'];
    $binary     = ['binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'bit', 'geometry', 'point', 'linestring', 'polygon'];

    if (($kind === 'number' || $kind === 'flag') && !in_array($dataType, $whole, true))
    {
        return 'WRONG TYPE: must be a whole number';
    }

    if (($kind === 'date' || $kind === 'exact-date') && !in_array($dataType, ['date', 'datetime', 'timestamp'], true))
    {
        return 'WRONG TYPE: must be a date';
    }

    if ($kind === 'exact-date' && !in_array($dataType, ['datetime', 'timestamp'], true))
    {
        return 'WRONG TYPE: must be a date and time';
    }

    if ($kind === 'exact-date' && (int) $found['precision'] > 0)
    {
        return 'WRONG TYPE: fractions of a second would be rounded';
    }

    if (($kind === 'key' || $kind === 'text') && in_array($dataType, $binary, true))
    {
        return 'WRONG TYPE: binary, so it cannot be copied as text exactly';
    }

    if (!g2ml_oldSourceFitTypeAllowed($dataType, $columnType))
    {
        return 'WRONG TYPE: the copy cannot handle this kind of column';
    }

    if ((string) $found['character_set'] !== '' && preg_match('/^[a-z0-9_]{1,32}$/D', (string) $found['character_set']) !== 1)
    {
        return 'WRONG TYPE: the character set name is not a plain name';
    }

    return 'ok';
}

/**
 * Compare the old server's catalogue with the list of columns the move reads.
 * Changes nothing. Gives a verdict, each problem, what is ignored, and (only
 * when the verdict is a pass) the allow-list for the copier.
 *
 * The verdict is a pass only when: the old database was found, no table is
 * missing, no column is missing or of a wrong type, and no unread column with
 * a "switched off, deleted, confirmed" kind of name is left unaccepted.
 *
 * @param  array<string, mixed>                                              $catalogue       From g2ml_oldSourceFitBuildCatalogue().
 * @param  array<int, array{table: string, column: string, kind: string}>   $list            From g2ml_oldSourceFitReadList().
 * @param  array<int, string>                                                $acceptedColumns As 'tblCustomers.custIsActive': unread columns the owner has accepted.
 * @return array{
 *     ok: bool,
 *     database_found: bool,
 *     missing_tables: array<int, string>,
 *     missing_columns: array<int, array{table: string, column: string}>,
 *     wrong_columns: array<int, array{table: string, column: string, old_type: string, status: string}>,
 *     ignored_columns: array<int, array{table: string, column: string, old_type: string}>,
 *     other_tables: array<int, string>,
 *     switch_columns: array<int, array{table: string, column: string, old_type: string, status: string}>,
 *     ignored_names: int,
 *     allow_list: array<string, array<int, array{column: string, kind: string, data_type: string, column_type: string, character_set: string, collation: string}>>,
 *     sentences: array<int, string>
 * }
 */
function g2ml_oldSourceFitCheck(array $catalogue, array $list, array $acceptedColumns = []): array
{
    $result = [
        'ok'              => false,
        'database_found'  => $catalogue['database_found'] === true,
        'missing_tables'  => [],
        'missing_columns' => [],
        'wrong_columns'   => [],
        'ignored_columns' => [],
        'other_tables'    => [],
        'switch_columns'  => [],
        'ignored_names'   => (int) $catalogue['ignored_names'],
        'allow_list'      => [],
        'sentences'       => [],
    ];

    if ($result['database_found'] !== true)
    {
        $result['sentences'][] = 'The old database cannot be found on that server, so nothing can be checked.';

        return $result;
    }

    $accepted = [];

    foreach ($acceptedColumns as $name)
    {
        $accepted[strtolower((string) $name)] = true;
    }

    // Columns of each table, found by lower-case name (the old server treats column names without regard to capitals).
    $byLower = [];

    foreach ($catalogue['columns'] as $table => $columns)
    {
        foreach ($columns as $column => $found)
        {
            $byLower[$table][strtolower((string) $column)] = ['name' => (string) $column, 'found' => $found];
        }
    }

    $wanted    = [];
    $readTable = [];
    $allow     = [];

    foreach ($list as $entry)
    {
        $table  = $entry['table'];
        $column = $entry['column'];

        $readTable[$table]                   = true;
        $wanted[$table][strtolower($column)] = true;

        if (!isset($catalogue['tables'][$table]))
        {
            if (!in_array($table, $result['missing_tables'], true))
            {
                $result['missing_tables'][] = $table;
            }

            continue;
        }

        if (!isset($byLower[$table][strtolower($column)]))
        {
            $result['missing_columns'][] = ['table' => $table, 'column' => $column];

            continue;
        }

        $found  = $byLower[$table][strtolower($column)]['found'];
        $status = g2ml_oldSourceFitColumnStatus($entry['kind'], $found);

        if ($status !== 'ok')
        {
            $result['wrong_columns'][] = ['table' => $table, 'column' => $column, 'old_type' => (string) $found['column_type'], 'status' => $status];

            continue;
        }

        if (g2ml_oldSourceFitIsForbidden($table, $column))
        {
            continue;
        }

        $allow[$table][] = [
            'column'        => $column,
            'kind'          => $entry['kind'],
            'data_type'     => (string) $found['data_type'],
            'column_type'   => (string) $found['column_type'],
            'character_set' => (string) $found['character_set'],
            'collation'     => (string) $found['collation'],
        ];
    }

    // Unread columns of the tables the move reads, and old tables the move does not read.
    foreach ($catalogue['columns'] as $table => $columns)
    {
        if (!isset($readTable[$table]))
        {
            continue;
        }

        foreach ($columns as $column => $found)
        {
            if (isset($wanted[$table][strtolower((string) $column)]))
            {
                continue;
            }

            $result['ignored_columns'][] = ['table' => (string) $table, 'column' => (string) $column, 'old_type' => (string) $found['column_type']];

            if (!in_array((string) $table, G2ML_OLD_FIT_SWITCH_TABLES, true))
            {
                continue;
            }

            if (preg_match(G2ML_OLD_FIT_SWITCH_WORDS, strtolower((string) $column)) !== 1)
            {
                continue;
            }

            $status = 'accepted';

            if (!isset($accepted[strtolower($table . '.' . $column)]))
            {
                $status = 'PROBLEM: it may say a row is switched off, deleted or confirmed; look at it, then accept it';
            }

            $result['switch_columns'][] = ['table' => (string) $table, 'column' => (string) $column, 'old_type' => (string) $found['column_type'], 'status' => $status];
        }
    }

    foreach (array_keys($catalogue['tables']) as $table)
    {
        if (!isset($readTable[$table]))
        {
            $result['other_tables'][] = (string) $table;
        }
    }

    $problem = false;

    foreach ($result['switch_columns'] as $switch)
    {
        if ($switch['status'] !== 'accepted')
        {
            $problem = true;
        }
    }

    if (count($result['missing_tables']) > 0 || count($result['missing_columns']) > 0 || count($result['wrong_columns']) > 0)
    {
        $problem = true;
    }

    $result['ok'] = ($problem === false);

    if ($result['ok'] === true)
    {
        $result['allow_list'] = $allow;
    }

    $result['sentences'] = g2ml_oldSourceFitSentences($result);

    return $result;
}

/**
 * Plain sentences for a check result: what is missing, what is the wrong kind,
 * what is ignored. Names in them have already passed the plain-name rule.
 *
 * @param  array<string, mixed> $result  From g2ml_oldSourceFitCheck().
 * @return array<int, string>
 */
function g2ml_oldSourceFitSentences(array $result): array
{
    $sentences = [];

    foreach ($result['missing_tables'] as $table)
    {
        $sentences[] = 'The old table ' . $table . ' is missing.';
    }

    foreach ($result['missing_columns'] as $missing)
    {
        $sentences[] = 'The old table ' . $missing['table'] . ' has no column ' . $missing['column'] . '.';
    }

    foreach ($result['wrong_columns'] as $wrong)
    {
        $sentences[] = 'The old column ' . $wrong['table'] . '.' . $wrong['column'] . ' (' . g2ml_oldSourceFitShowType($wrong['old_type']) . ') cannot be used: ' . $wrong['status'] . '.';
    }

    foreach ($result['switch_columns'] as $switch)
    {
        if ($switch['status'] !== 'accepted')
        {
            $sentences[] = 'The old column ' . $switch['table'] . '.' . $switch['column'] . ' is not read, but its name suggests it says whether a row is switched off, deleted or confirmed. Look at it and accept it before moving.';
        }
    }

    if (count($result['ignored_columns']) > 0)
    {
        $names = [];

        foreach ($result['ignored_columns'] as $ignored)
        {
            $names[] = $ignored['table'] . '.' . $ignored['column'];
        }

        $sentences[] = 'These old columns are not read and are left behind: ' . implode(', ', $names) . '.';
    }

    if (count($result['other_tables']) > 0)
    {
        $sentences[] = 'These old tables are not read and are left behind: ' . implode(', ', $result['other_tables']) . '.';
    }

    if ($result['ignored_names'] > 0)
    {
        $sentences[] = 'The old server named ' . $result['ignored_names'] . ' table or column(s) in a way that is not a plain name; they were ignored.';
    }

    if ($result['ok'] === true)
    {
        $sentences[] = 'The old database fits: every table and column the move reads is there, of a suitable kind.';
    }
    else
    {
        $sentences[] = 'The old database does not fit yet. Nothing will be copied until the problems above are dealt with.';
    }

    return $sentences;
}

/**
 * A column type made safe to show in a sentence: plain characters only.
 *
 * @param  string $type
 * @return string
 */
function g2ml_oldSourceFitShowType(string $type): string
{
    if (preg_match('/^[A-Za-z0-9_(),\' .\-\/]{0,200}$/D', $type) !== 1)
    {
        return 'an unusual type';
    }

    return $type;
}

/**
 * The whole check in one call: read the list, read the old server's catalogue
 * and compare. Changes nothing on either side.
 *
 * @param  mysqli                 $link             An open connection from g2ml_oldSourceOpen().
 * @param  string                 $database         The old database's name.
 * @param  array<int, string>     $acceptedColumns  As for g2ml_oldSourceFitCheck().
 * @param  string|null            $listPath         For tests: another list file.
 * @return array{ok: bool, message: string, check: array<string, mixed>}
 */
function g2ml_oldSourceFitRun(mysqli $link, string $database, array $acceptedColumns = [], ?string $listPath = null): array
{
    $list = g2ml_oldSourceFitReadList($listPath);

    if ($list['ok'] !== true)
    {
        return ['ok' => false, 'message' => $list['problem'], 'check' => []];
    }

    $read = g2ml_oldSourceFitReadCatalogue($link, $database);

    if ($read['ok'] !== true)
    {
        return ['ok' => false, 'message' => $read['message'], 'check' => []];
    }

    return ['ok' => true, 'message' => '', 'check' => g2ml_oldSourceFitCheck($read['catalogue'], $list['columns'], $acceptedColumns)];
}
