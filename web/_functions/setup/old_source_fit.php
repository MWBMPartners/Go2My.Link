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

    // A column name can also mark the column as one that is never copied.
    if ($column !== '')
    {
        if (in_array(strtolower($column), G2ML_OLD_FIT_NEVER_COLUMNS, true))
        {
            return true;
        }

        // A column whose name suggests a password is never copied.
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

    // A whole number column is allowed with an optional display width and "unsigned".
    if (in_array($dataType, ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'], true))
    {
        return preg_match('/^' . $dataType . '(\(\d{1,3}\))?( unsigned)?$/D', $columnType) === 1;
    }

    // A varchar column is allowed with a length of up to five digits.
    if ($dataType === 'varchar')
    {
        return preg_match('/^varchar\(\d{1,5}\)$/D', $columnType) === 1;
    }

    // A char column is allowed with a length of up to three digits.
    if ($dataType === 'char')
    {
        return preg_match('/^char\(\d{1,3}\)$/D', $columnType) === 1;
    }

    // A text column is allowed only as the plain type.
    if (in_array($dataType, ['tinytext', 'text', 'mediumtext', 'longtext'], true))
    {
        return $columnType === $dataType;
    }

    // An enum column is allowed only with short, plain values.
    if ($dataType === 'enum')
    {
        return preg_match('/^enum\(\'[A-Za-z0-9_ .\-\/\[\]]{0,60}\'(,\'[A-Za-z0-9_ .\-\/\[\]]{0,60}\'){0,63}\)$/D', $columnType) === 1;
    }

    // A timestamp or datetime column is allowed with an optional fraction digit.
    if ($dataType === 'timestamp' || $dataType === 'datetime')
    {
        return preg_match('/^' . $dataType . '(\(\d\))?$/D', $columnType) === 1;
    }

    // A date column is allowed only as the plain type.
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

    // Start with the answer for a list that could not be used.
    $failure = ['ok' => false, 'problem' => '', 'columns' => []];

    // Read the check file.
    $sql = @file_get_contents($path);

    // Refuse when the file could not be read.
    if (!is_string($sql))
    {
        $failure['problem'] = 'The file that lists the old columns could not be read.';

        // Give back the failure.
        return $failure;
    }

    // Refuse when the block that lists the old columns is not in the file.
    if (preg_match('/-- BEGIN LIST: old columns\R(.*?)\R-- END LIST: old columns/s', $sql, $block) !== 1)
    {
        $failure['problem'] = 'The list of old columns was not found in the check file.';

        // Give back the failure.
        return $failure;
    }

    // Find each entry of the list: an old table, an old column and a kind.
    $found = preg_match_all('/\'([^\']*)\'(?:\s+AS\s+`oldTable`)?\s*,\s*\'([^\']*)\'(?:\s+AS\s+`oldColumn`)?\s*,\s*\'([^\']*)\'/', $block[1], $matches, PREG_SET_ORDER);

    // Refuse when the list holds no entries.
    if ($found === false || $found === 0)
    {
        $failure['problem'] = 'The list of old columns is empty.';

        // Give back the failure.
        return $failure;
    }

    // The entries that pass every check, and the full names already seen.
    $columns = [];
    $seen    = [];

    // Check each entry in turn.
    foreach ($matches as $match)
    {
        $table  = $match[1];
        $column = $match[2];
        $kind   = $match[3];

        // Refuse a table or column name that is not a plain name.
        if (!g2ml_oldSourceFitValidName($table) || !g2ml_oldSourceFitValidName($column))
        {
            $failure['problem'] = 'The list of old columns holds a name that is not a plain name.';

            // Give back the failure.
            return $failure;
        }

        // Refuse a kind that is not one of the known kinds.
        if (!in_array($kind, G2ML_OLD_FIT_KINDS, true))
        {
            $failure['problem'] = 'The list of old columns holds a kind of value that is not known.';

            // Give back the failure.
            return $failure;
        }

        // Refuse a table or column that must never be copied.
        if (g2ml_oldSourceFitIsForbidden($table, $column))
        {
            $failure['problem'] = 'The list of old columns names a password column or a table that is never copied.';

            // Give back the failure.
            return $failure;
        }

        // Work out the entry's full name, ignoring capitals.
        $key = strtolower($table . '.' . $column);

        // Refuse the same column named twice.
        if (isset($seen[$key]))
        {
            $failure['problem'] = 'The list of old columns names the same column twice.';

            // Give back the failure.
            return $failure;
        }

        // Remember the name and keep the entry.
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

    // Go through each table the old server reported.
    foreach ($tableRows as $row)
    {
        $name = '';

        // Take the table name from the row when it has one.
        if (isset($row['tableName']))
        {
            $name = (string) $row['tableName'];
        }

        // Skip a table whose name is not a plain name, and count it.
        if (!g2ml_oldSourceFitValidName($name))
        {
            $catalogue['ignored_names'] = $catalogue['ignored_names'] + 1;

            // Go on to the next table.
            continue;
        }

        // Start with no rough row count.
        $rough = 0;

        // Take the rough row count from the row when it is a number.
        if (isset($row['roughRows']) && is_numeric($row['roughRows']))
        {
            $rough = (int) $row['roughRows'];
        }

        // Keep the table's engine, collation and rough row count.
        $catalogue['tables'][$name] = [
            'engine'     => g2ml_oldSourceFitPlainText($row, 'engine'),
            'collation'  => g2ml_oldSourceFitPlainText($row, 'collation'),
            'rough_rows' => $rough,
        ];
    }

    // Go through each column the old server reported.
    foreach ($columnRows as $row)
    {
        $table  = '';
        $column = '';

        // Take the table name from the row when it has one.
        if (isset($row['tableName']))
        {
            $table = (string) $row['tableName'];
        }

        // Take the column name from the row when it has one.
        if (isset($row['columnName']))
        {
            $column = (string) $row['columnName'];
        }

        // Skip a column whose table or column name is not a plain name, and count it.
        if (!g2ml_oldSourceFitValidName($table) || !g2ml_oldSourceFitValidName($column))
        {
            $catalogue['ignored_names'] = $catalogue['ignored_names'] + 1;

            // Go on to the next column.
            continue;
        }

        // Start with no time precision.
        $precision = 0;

        // Take the time precision from the row when it is a number.
        if (isset($row['precision']) && is_numeric($row['precision']))
        {
            $precision = (int) $row['precision'];
        }

        // Start with no position.
        $position = 0;

        // Take the column's position from the row when it is a number.
        if (isset($row['position']) && is_numeric($row['position']))
        {
            $position = (int) $row['position'];
        }

        // Make room for this table's columns when it is the first one seen.
        if (!isset($catalogue['columns'][$table]))
        {
            $catalogue['columns'][$table] = [];
        }

        // Keep the column's types, character set, collation, precision and position.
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

    // Give back an empty text when the value is not a single plain value.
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

    // Give back an empty text when the text is not a plain name.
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

    // Refuse when the database name is not a plain name.
    if (!g2ml_oldSourceCheckDatabaseName($database))
    {
        $failure['message'] = 'The old database name is not a plain name.';

        // Give back the failure.
        return $failure;
    }

    // Read the old server's tables and columns in a read-only reading.
    $outcome = g2ml_oldSourceReadOnly($link, function (mysqli $readLink) use ($database): array
    {
        $schemas = g2ml_oldSourceQuery(
            $readLink,
            'SELECT `SCHEMA_NAME` AS `schemaName` FROM `information_schema`.`SCHEMATA` WHERE `SCHEMA_NAME` = ?',
            [$database]
        );

        // Give back the failure when the list of databases could not be read.
        if ($schemas['ok'] !== true)
        {
            return $schemas;
        }

        // Read the tables of the old database.
        $tables = g2ml_oldSourceQuery(
            $readLink,
            'SELECT `TABLE_NAME` AS `tableName`, `ENGINE` AS `engine`, `TABLE_COLLATION` AS `collation`, `TABLE_ROWS` AS `roughRows` '
            . 'FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = ? AND `TABLE_TYPE` = ? ORDER BY `TABLE_NAME`',
            [$database, 'BASE TABLE']
        );

        // Give back the failure when the tables could not be read.
        if ($tables['ok'] !== true)
        {
            return $tables;
        }

        // Read the columns of the old database.
        $columns = g2ml_oldSourceQuery(
            $readLink,
            'SELECT `TABLE_NAME` AS `tableName`, `COLUMN_NAME` AS `columnName`, `COLUMN_TYPE` AS `columnType`, `DATA_TYPE` AS `dataType`, '
            . '`CHARACTER_SET_NAME` AS `characterSet`, `COLLATION_NAME` AS `collation`, `DATETIME_PRECISION` AS `precision`, `ORDINAL_POSITION` AS `position` '
            . 'FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = ? ORDER BY `TABLE_NAME`, `ORDINAL_POSITION`',
            [$database]
        );

        // Give back the failure when the columns could not be read.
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

    // Refuse when the old server would not start a read-only reading.
    if (!is_array($outcome))
    {
        $failure['message'] = 'The old server would not start a read-only reading, so nothing was read.';

        // Give back the failure.
        return $failure;
    }

    // Give back the failure when the reading itself failed.
    if ($outcome['ok'] !== true)
    {
        $failure['message'] = (string) $outcome['message'];

        // Give back the failure with the reading's message.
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

    // A number or a flag must be a whole number column.
    if (($kind === 'number' || $kind === 'flag') && !in_array($dataType, $whole, true))
    {
        return 'WRONG TYPE: must be a whole number';
    }

    // A date must be a date, datetime or timestamp column.
    if (($kind === 'date' || $kind === 'exact-date') && !in_array($dataType, ['date', 'datetime', 'timestamp'], true))
    {
        return 'WRONG TYPE: must be a date';
    }

    // An exact date must have a time as well.
    if ($kind === 'exact-date' && !in_array($dataType, ['datetime', 'timestamp'], true))
    {
        return 'WRONG TYPE: must be a date and time';
    }

    // An exact date must not hold fractions of a second, because they would be rounded.
    if ($kind === 'exact-date' && (int) $found['precision'] > 0)
    {
        return 'WRONG TYPE: fractions of a second would be rounded';
    }

    // A key or text must not be a binary column.
    if (($kind === 'key' || $kind === 'text') && in_array($dataType, $binary, true))
    {
        return 'WRONG TYPE: binary, so it cannot be copied as text exactly';
    }

    // Refuse a column type that the copy cannot handle.
    if (!g2ml_oldSourceFitTypeAllowed($dataType, $columnType))
    {
        return 'WRONG TYPE: the copy cannot handle this kind of column';
    }

    // Refuse a character set name that is not a plain name.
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

    // Stop when the old database was not found on the server.
    if ($result['database_found'] !== true)
    {
        $result['sentences'][] = 'The old database cannot be found on that server, so nothing can be checked.';

        // Give back the result.
        return $result;
    }

    // Collect the columns the person has accepted, by lower-case name.
    $accepted = [];

    // Note each accepted column.
    foreach ($acceptedColumns as $name)
    {
        $accepted[strtolower((string) $name)] = true;
    }

    // Columns of each table, found by lower-case name (the old server treats column names without regard to capitals).
    $byLower = [];

    // Find the columns of each table by their lower-case names.
    foreach ($catalogue['columns'] as $table => $columns)
    {
        foreach ($columns as $column => $found)
        {
            $byLower[$table][strtolower((string) $column)] = ['name' => (string) $column, 'found' => $found];
        }
    }

    // The columns wanted, the tables that are read and the columns allowed to be copied.
    $wanted    = [];
    $readTable = [];
    $allow     = [];

    // Check each wanted column against what the old server has.
    foreach ($list as $entry)
    {
        $table  = $entry['table'];
        $column = $entry['column'];

        // Note that this table is read and this column is wanted.
        $readTable[$table]                   = true;
        $wanted[$table][strtolower($column)] = true;

        // Note a table of the list that is missing from the old database.
        if (!isset($catalogue['tables'][$table]))
        {
            if (!in_array($table, $result['missing_tables'], true))
            {
                $result['missing_tables'][] = $table;
            }

            // Go on to the next entry.
            continue;
        }

        // Note a column of the list that is missing from its table.
        if (!isset($byLower[$table][strtolower($column)]))
        {
            $result['missing_columns'][] = ['table' => $table, 'column' => $column];

            // Go on to the next entry.
            continue;
        }

        // Look at the old column and judge whether its type is right.
        $found  = $byLower[$table][strtolower($column)]['found'];
        $status = g2ml_oldSourceFitColumnStatus($entry['kind'], $found);

        // Note a column whose type is wrong.
        if ($status !== 'ok')
        {
            $result['wrong_columns'][] = ['table' => $table, 'column' => $column, 'old_type' => (string) $found['column_type'], 'status' => $status];

            // Go on to the next entry.
            continue;
        }

        // Never allow a forbidden column.
        if (g2ml_oldSourceFitIsForbidden($table, $column))
        {
            continue;
        }

        // Allow the column, with its old type details.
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

        // Look at the columns of this table that the list does not want.
        foreach ($columns as $column => $found)
        {
            if (isset($wanted[$table][strtolower((string) $column)]))
            {
                continue;
            }

            // Note the column as not read and left behind.
            $result['ignored_columns'][] = ['table' => (string) $table, 'column' => (string) $column, 'old_type' => (string) $found['column_type']];

            // Only the tables that hold a switch are looked at further.
            if (!in_array((string) $table, G2ML_OLD_FIT_SWITCH_TABLES, true))
            {
                continue;
            }

            // Only a column whose name suggests a switch (off, deleted, confirmed) is looked at further.
            if (preg_match(G2ML_OLD_FIT_SWITCH_WORDS, strtolower((string) $column)) !== 1)
            {
                continue;
            }

            // Such a column is accepted only when the person has accepted it.
            $status = 'accepted';

            // A column the person has not accepted is a problem.
            if (!isset($accepted[strtolower($table . '.' . $column)]))
            {
                $status = 'PROBLEM: it may say a row is switched off, deleted or confirmed; look at it, then accept it';
            }

            // Note the switch column and its status.
            $result['switch_columns'][] = ['table' => (string) $table, 'column' => (string) $column, 'old_type' => (string) $found['column_type'], 'status' => $status];
        }
    }

    // Note each old table that is not read at all.
    foreach (array_keys($catalogue['tables']) as $table)
    {
        if (!isset($readTable[$table]))
        {
            $result['other_tables'][] = (string) $table;
        }
    }

    // Assume no problem until one is found.
    $problem = false;

    // A switch column that has not been accepted is a problem.
    foreach ($result['switch_columns'] as $switch)
    {
        if ($switch['status'] !== 'accepted')
        {
            $problem = true;
        }
    }

    // A missing table, a missing column or a wrong column is a problem.
    if (count($result['missing_tables']) > 0 || count($result['missing_columns']) > 0 || count($result['wrong_columns']) > 0)
    {
        $problem = true;
    }

    // The old database fits when no problem was found.
    $result['ok'] = ($problem === false);

    // Give the allow list only when everything fits.
    if ($result['ok'] === true)
    {
        $result['allow_list'] = $allow;
    }

    // Write the sentences that explain the result.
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

    // Say which old tables are missing.
    foreach ($result['missing_tables'] as $table)
    {
        $sentences[] = 'The old table ' . $table . ' is missing.';
    }

    // Say which old columns are missing.
    foreach ($result['missing_columns'] as $missing)
    {
        $sentences[] = 'The old table ' . $missing['table'] . ' has no column ' . $missing['column'] . '.';
    }

    // Say which old columns have the wrong type.
    foreach ($result['wrong_columns'] as $wrong)
    {
        $sentences[] = 'The old column ' . $wrong['table'] . '.' . $wrong['column'] . ' (' . g2ml_oldSourceFitShowType($wrong['old_type']) . ') cannot be used: ' . $wrong['status'] . '.';
    }

    // Say which switch columns have not been accepted.
    foreach ($result['switch_columns'] as $switch)
    {
        if ($switch['status'] !== 'accepted')
        {
            $sentences[] = 'The old column ' . $switch['table'] . '.' . $switch['column'] . ' is not read, but its name suggests it says whether a row is switched off, deleted or confirmed. Look at it and accept it before moving.';
        }
    }

    // Name the old columns that are not read and are left behind.
    if (count($result['ignored_columns']) > 0)
    {
        $names = [];

        // Collect the full name of each ignored column.
        foreach ($result['ignored_columns'] as $ignored)
        {
            $names[] = $ignored['table'] . '.' . $ignored['column'];
        }

        // Say which old columns are left behind.
        $sentences[] = 'These old columns are not read and are left behind: ' . implode(', ', $names) . '.';
    }

    // Say which old tables are left behind.
    if (count($result['other_tables']) > 0)
    {
        $sentences[] = 'These old tables are not read and are left behind: ' . implode(', ', $result['other_tables']) . '.';
    }

    // Say how many names were not plain names.
    if ($result['ignored_names'] > 0)
    {
        $sentences[] = 'The old server named ' . $result['ignored_names'] . ' table or column(s) in a way that is not a plain name; they were ignored.';
    }

    // End with whether the old database fits.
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

    // Refuse when the list of columns could not be read.
    if ($list['ok'] !== true)
    {
        return ['ok' => false, 'message' => $list['problem'], 'check' => []];
    }

    // Read the old database's tables and columns.
    $read = g2ml_oldSourceFitReadCatalogue($link, $database);

    // Refuse when they could not be read.
    if ($read['ok'] !== true)
    {
        return ['ok' => false, 'message' => $read['message'], 'check' => []];
    }

    return ['ok' => true, 'message' => '', 'check' => g2ml_oldSourceFitCheck($read['catalogue'], $list['columns'], $acceptedColumns)];
}

// ============================================================================
// 5. Do the old values fit the new columns? (#402)
// ============================================================================
//
// Section 4 of web/_sql/dry_run.sql measures the longest old value of every
// text column the move copies into a column with a size limit, and stops when
// one is too long. But the dry run only runs after the copy, which takes
// minutes on the real export. This does the same measuring on the OLD server,
// through the read-only doorway, before anything is copied, and compares it
// with the sizes in the NEW database. The list of columns is read at run time
// from the block between "-- BEGIN LIST: lengths" and "-- END LIST: lengths"
// in dry_run.sql, so there is still one source of truth.

/**
 * The text some steps put in front of an old value before it is stored, by
 * old column. dry_run.sql measures these columns with the text in front
 * (its variables ending "_prefixed"); a unit test checks that the two agree.
 */
const G2ML_OLD_FIT_LENGTH_PREFIXES = [
    'tblCustomerOrg.custOrgNotes' => '[Migrated from MWlink] ',
    'tblCustomers.custNotes'      => '[Migrated from MWlink] Password force-reset required. ',
    'tblShortURLs.urlNotes'       => '[Migrated from MWlink] ',
];

/**
 * Read the list of old columns whose values must fit a new column, from
 * dry_run.sql, at run time. Each entry names the old table and column, the
 * new table and column, and the text put in front of the value ('' for none).
 *
 * The list is refused (ok = false) when: the file or the block cannot be read;
 * a name is not a plain name; or a column measured with text in front has no
 * known text in G2ML_OLD_FIT_LENGTH_PREFIXES.
 *
 * @param  string|null $path  For tests: another file to read. Default: dry_run.sql.
 * @return array{ok: bool, problem: string, entries: array<int, array{old_table: string, old_column: string, new_table: string, new_column: string, prefix: string}>}
 */
function g2ml_oldSourceFitReadLengthList(?string $path = null): array
{
    // The default file is dry_run.sql beside the move.
    if ($path === null)
    {
        // The web folder, then the list file in it.
        $path = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, G2ML_OLD_FIT_LIST_FILE);
    }

    // The answer when anything is wrong.
    $failure = ['ok' => false, 'problem' => '', 'entries' => []];

    // Read the whole file (a missing file gives false, not a warning).
    $sql = @file_get_contents($path);

    // The file could not be read.
    if (!is_string($sql))
    {
        // Say so plainly.
        $failure['problem'] = 'The file that lists the old columns to measure could not be read.';

        // Give back the failure.
        return $failure;
    }

    // The first block between the two markers (dry_run.sql keeps two identical copies).
    if (preg_match('/-- BEGIN LIST: lengths\R(.*?)\R-- END LIST: lengths/s', $sql, $block) !== 1)
    {
        // The block is not there.
        $failure['problem'] = 'The list of old columns to measure was not found in the check file.';

        // Give back the failure.
        return $failure;
    }

    // Each line: 'oldTable', 'oldColumn', 'newTable', 'newColumn', @variable (the first line also has AS names).
    $pattern = '/\'([^\']*)\'(?:\s+AS\s+`oldTable`)?\s*,\s*\'([^\']*)\'(?:\s+AS\s+`oldColumn`)?\s*,\s*\'([^\']*)\'(?:\s+AS\s+`newTable`)?\s*,\s*\'([^\']*)\'(?:\s+AS\s+`newColumn`)?\s*,\s*@(g2ml_dry_len_[a-z0-9_]+)/';
    // Find every line.
    $found = preg_match_all($pattern, $block[1], $matches, PREG_SET_ORDER);

    // Nothing found.
    if ($found === false || $found === 0)
    {
        // An empty list would let anything through, so it is refused.
        $failure['problem'] = 'The list of old columns to measure is empty.';

        // Give back the failure.
        return $failure;
    }

    // The entries found so far.
    $entries = [];

    // Each line of the list.
    foreach ($matches as $match)
    {
        // Every name must be a plain name before it is used in SQL.
        if (!g2ml_oldSourceFitValidName($match[1]) || !g2ml_oldSourceFitValidName($match[2]) || !g2ml_oldSourceFitValidName($match[3]) || !g2ml_oldSourceFitValidName($match[4]))
        {
            // Refuse the whole list.
            $failure['problem'] = 'The list of old columns to measure holds a name that is not a plain name.';

            // Give back the failure.
            return $failure;
        }

        // No text in front, unless the dry run measures it with some.
        $prefix = '';
        // The old column's full name, as the prefix list keys it.
        $key = $match[1] . '.' . $match[2];

        // The dry run measures this one with text in front.
        if (str_ends_with($match[5], '_prefixed'))
        {
            // The text must be known here too.
            if (!isset(G2ML_OLD_FIT_LENGTH_PREFIXES[$key]))
            {
                // Refuse rather than measure it wrongly.
                $failure['problem'] = 'The list of old columns to measure has a column measured with text in front that this check does not know.';

                // Give back the failure.
                return $failure;
            }

            // The text put in front of it.
            $prefix = G2ML_OLD_FIT_LENGTH_PREFIXES[$key];
        }

        // Keep the entry.
        $entries[] = [
            'old_table'  => $match[1],
            'old_column' => $match[2],
            'new_table'  => $match[3],
            'new_column' => $match[4],
            'prefix'     => $prefix,
        ];
    }

    // The whole list was sound.
    return ['ok' => true, 'problem' => '', 'entries' => $entries];
}

/**
 * Compare the longest old values with the new columns' sizes. Changes
 * nothing. A new TEXT column is measured in bytes, any other in characters,
 * exactly as dry_run.sql does.
 *
 * @param  array<int, array{old_table: string, old_column: string, new_table: string, new_column: string, prefix: string}> $entries  From g2ml_oldSourceFitReadLengthList().
 * @param  array<string, array{chars: int|null, bytes: int|null}> $measured  By 'oldTable.oldColumn': the longest old value (null when the table has no rows or the column holds no value).
 * @param  array<string, array{data_type: string, chars: int|null, bytes: int|null}> $limits  By 'newTable.newColumn': the new column's type and sizes.
 * @return array{ok: bool, too_long: array<int, array{old: string, new: string, longest: int, limit: int}>, missing: array<int, string>, sentences: array<int, string>}
 */
function g2ml_oldSourceFitLengthCheck(array $entries, array $measured, array $limits): array
{
    // What is found.
    $result = ['ok' => false, 'too_long' => [], 'missing' => [], 'sentences' => []];

    // Each old column that must fit.
    foreach ($entries as $entry)
    {
        // The two full names.
        $oldName = $entry['old_table'] . '.' . $entry['old_column'];
        $newName = $entry['new_table'] . '.' . $entry['new_column'];

        // The new column is not there at all.
        if (!isset($limits[$newName]))
        {
            // Listed; it stops the move.
            $result['missing'][] = $newName;

            // Go on to the next column.
            continue;
        }

        // Nothing was measured: the old table has no rows, or the column holds no value.
        if (!isset($measured[$oldName]))
        {
            continue;
        }

        // A TEXT column is measured in bytes; any other text column in characters.
        $isText = str_ends_with(strtolower($limits[$newName]['data_type']), 'text');
        // The measure that applies.
        $unit = 'chars';

        // TEXT columns count bytes.
        if ($isText)
        {
            // Bytes, as the database counts them.
            $unit = 'bytes';
        }

        // The longest old value in that measure.
        $longest = $measured[$oldName][$unit];

        // No value at all.
        if ($longest === null)
        {
            continue;
        }

        // Text put in front of the value counts too (it is added to an empty value as well).
        if ($entry['prefix'] !== '')
        {
            // The text's own length, in the same measure.
            $extra = strlen($entry['prefix']);

            // Characters, not bytes, for a non-TEXT column.
            if (!$isText)
            {
                // The characters of the text in front.
                $extra = mb_strlen($entry['prefix'], 'UTF-8');
            }

            // Add it.
            $longest = $longest + $extra;
        }

        // The new column's size in the same measure.
        $limit = $limits[$newName][$unit];

        // A size the database did not give is not compared.
        if ($limit === null)
        {
            continue;
        }

        // Too long: listed, and it stops the move.
        if ($longest > $limit)
        {
            // Keep the names and the two numbers, never a value.
            $result['too_long'][] = ['old' => $oldName, 'new' => $newName, 'longest' => $longest, 'limit' => $limit];
        }
    }

    // Plain sentences, names and numbers only.
    foreach ($result['missing'] as $missing)
    {
        // The new database is not ready for the move.
        $result['sentences'][] = 'The new database has no column ' . $missing . ', which the move fills. Bring the new database up to date first.';
    }

    // Each value that would not fit.
    foreach ($result['too_long'] as $long)
    {
        // Say which column, how long and how much room there is.
        $result['sentences'][] = 'The old column ' . $long['old'] . ' holds a value ' . $long['longest'] . ' long, but ' . $long['new'] . ' in the new database holds at most ' . $long['limit'] . '. Bring the new database up to date (migration 061 widens the history columns), then run this again.';
    }

    // It passes only when nothing is missing and nothing is too long.
    $result['ok'] = (count($result['missing']) === 0 && count($result['too_long']) === 0);

    // The closing sentence.
    if ($result['ok'])
    {
        // All good.
        $result['sentences'][] = 'Every old value fits its new column.';
    }
    else
    {
        // Nothing is copied.
        $result['sentences'][] = 'Some old values do not fit the new database, so nothing was copied.';
    }

    return $result;
}

/**
 * Measure the longest old value of every listed column, on the OLD server,
 * inside a read-only transaction, one statement per old table. Only names
 * that passed the plain-name rule reach the statement, each in backticks. No
 * value is ever read: only lengths.
 *
 * @param  mysqli                                                       $link      An open connection from g2ml_oldSourceOpen().
 * @param  string                                                       $database  The old database's name.
 * @param  array<int, array{old_table: string, old_column: string}>    $entries   From g2ml_oldSourceFitReadLengthList().
 * @return array{ok: bool, message: string, measured: array<string, array{chars: int|null, bytes: int|null}>}
 */
function g2ml_oldSourceFitMeasureLengths(mysqli $link, string $database, array $entries): array
{
    // The answer when anything is wrong.
    $failure = ['ok' => false, 'message' => '', 'measured' => []];

    // The database name goes into the statement, so it must be a plain name.
    if (!g2ml_oldSourceCheckDatabaseName($database))
    {
        // Say so plainly.
        $failure['message'] = 'The old database name is not a plain name.';

        // Give back the failure.
        return $failure;
    }

    // The columns to measure, by old table, each once.
    $byTable = [];

    // Each entry of the list.
    foreach ($entries as $entry)
    {
        // Checked again here: nothing else may reach the statement.
        if (!g2ml_oldSourceFitValidName($entry['old_table']) || !g2ml_oldSourceFitValidName($entry['old_column']))
        {
            // Refuse.
            $failure['message'] = 'A column to measure has a name that is not a plain name.';

            // Give back the failure.
            return $failure;
        }

        // Never a password column or a table that is never copied.
        if (g2ml_oldSourceFitIsForbidden($entry['old_table'], $entry['old_column']))
        {
            // Refuse.
            $failure['message'] = 'A column to measure is one that is never read.';

            // Give back the failure.
            return $failure;
        }

        // Group by table, once per column.
        $byTable[$entry['old_table']][$entry['old_column']] = true;
    }

    // Measure inside the read-only doorway.
    $outcome = g2ml_oldSourceReadOnly($link, function (mysqli $readLink) use ($database, $byTable): array
    {
        // The lengths found so far.
        $measured = [];

        // One statement per old table.
        foreach ($byTable as $table => $columns)
        {
            // The parts of the statement, and which column each answer belongs to.
            $parts  = [];
            $names  = [];
            $number = 0;

            // Two measures per column: characters and bytes, both as utf8mb4 (as dry_run.sql does).
            foreach (array_keys($columns) as $column)
            {
                // The longest in characters.
                $parts[] = 'MAX(CHAR_LENGTH(CONVERT(`' . $column . '` USING utf8mb4))) AS `c' . $number . '`';
                // The longest in bytes.
                $parts[] = 'MAX(LENGTH(CONVERT(`' . $column . '` USING utf8mb4))) AS `b' . $number . '`';
                // Remember which column this number is.
                $names[$number] = $column;
                // The next number.
                $number = $number + 1;
            }

            // Read the lengths.
            $read = g2ml_oldSourceQuery($readLink, 'SELECT ' . implode(', ', $parts) . ' FROM `' . $database . '`.`' . $table . '`');

            // A statement that failed stops the measuring.
            if ($read['ok'] !== true)
            {
                return $read;
            }

            // The one answer row.
            $row = [];

            // A MAX() always gives one row.
            if (count($read['rows']) > 0)
            {
                // Take it.
                $row = $read['rows'][0];
            }

            // Each column's two measures.
            foreach ($names as $index => $column)
            {
                // Empty unless a number came back.
                $chars = null;
                $bytes = null;

                // The characters, when there is a value.
                if (isset($row['c' . $index]) && is_numeric($row['c' . $index]))
                {
                    // As a whole number.
                    $chars = (int) $row['c' . $index];
                }

                // The bytes, when there is a value.
                if (isset($row['b' . $index]) && is_numeric($row['b' . $index]))
                {
                    // As a whole number.
                    $bytes = (int) $row['b' . $index];
                }

                // Only a column with a value is recorded.
                if ($chars !== null || $bytes !== null)
                {
                    // Keyed as the list keys it.
                    $measured[$table . '.' . $column] = ['chars' => $chars, 'bytes' => $bytes];
                }
            }
        }

        // Every table was measured.
        return ['ok' => true, 'measured' => $measured];
    });

    // The read-only reading could not start.
    if (!is_array($outcome))
    {
        // Say so plainly.
        $failure['message'] = 'The old server would not start a read-only reading, so nothing was measured.';

        // Give back the failure.
        return $failure;
    }

    // A statement failed.
    if ($outcome['ok'] !== true)
    {
        // The library's own plain sentence.
        $failure['message'] = (string) $outcome['message'];

        // Give back the failure.
        return $failure;
    }

    return ['ok' => true, 'message' => '', 'measured' => $outcome['measured']];
}

/**
 * Read the sizes of the new database's columns (the database the connection
 * has selected), from its catalogue. Reads only.
 *
 * @param  mysqli $new  An open connection to the NEW database.
 * @return array{ok: bool, message: string, limits: array<string, array{data_type: string, chars: int|null, bytes: int|null}>}
 */
function g2ml_oldSourceFitNewLimits(mysqli $new): array
{
    // The answer when anything is wrong.
    $failure = ['ok' => false, 'message' => 'The sizes of the new database\'s columns could not be read.', 'limits' => []];

    // A fixed statement: no value goes into it.
    $result = mysqli_query($new, 'SELECT `TABLE_NAME` AS `tableName`, `COLUMN_NAME` AS `columnName`, `DATA_TYPE` AS `dataType`, '
        . '`CHARACTER_MAXIMUM_LENGTH` AS `chars`, `CHARACTER_OCTET_LENGTH` AS `bytes` '
        . 'FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE()');

    // The statement failed.
    if (!($result instanceof mysqli_result))
    {
        return $failure;
    }

    // The sizes found.
    $limits = [];

    // Each column of the new database.
    while (true)
    {
        // The next row.
        $row = mysqli_fetch_assoc($result);

        // No more rows.
        if (!is_array($row))
        {
            break;
        }

        // Empty unless the database gave a size.
        $chars = null;
        $bytes = null;

        // The size in characters.
        if ($row['chars'] !== null)
        {
            // As a whole number.
            $chars = (int) $row['chars'];
        }

        // The size in bytes.
        if ($row['bytes'] !== null)
        {
            // As a whole number.
            $bytes = (int) $row['bytes'];
        }

        // Keyed as the list keys it.
        $limits[(string) $row['tableName'] . '.' . (string) $row['columnName']] = ['data_type' => (string) $row['dataType'], 'chars' => $chars, 'bytes' => $bytes];
    }

    // Release the result.
    mysqli_free_result($result);

    return ['ok' => true, 'message' => '', 'limits' => $limits];
}

/**
 * The whole length check in one call: read the list, measure the old values on
 * the old server, read the new sizes and compare. Changes nothing on either
 * side. Run it after g2ml_oldSourceFitRun() passes and before anything is
 * copied (#402).
 *
 * @param  mysqli      $old          An open connection to the OLD server.
 * @param  string      $oldDatabase  The old database's name.
 * @param  mysqli      $new          An open connection to the NEW database (selected).
 * @param  string|null $listPath     For tests: another list file.
 * @return array{ok: bool, message: string, check: array<string, mixed>}
 */
function g2ml_oldSourceFitLengthsRun(mysqli $old, string $oldDatabase, mysqli $new, ?string $listPath = null): array
{
    // The list from dry_run.sql.
    $list = g2ml_oldSourceFitReadLengthList($listPath);

    // The list could not be read.
    if ($list['ok'] !== true)
    {
        return ['ok' => false, 'message' => $list['problem'], 'check' => []];
    }

    // The longest old values.
    $measured = g2ml_oldSourceFitMeasureLengths($old, $oldDatabase, $list['entries']);

    // They could not be measured.
    if ($measured['ok'] !== true)
    {
        return ['ok' => false, 'message' => $measured['message'], 'check' => []];
    }

    // The new sizes.
    $limits = g2ml_oldSourceFitNewLimits($new);

    // They could not be read.
    if ($limits['ok'] !== true)
    {
        return ['ok' => false, 'message' => $limits['message'], 'check' => []];
    }

    return ['ok' => true, 'message' => '', 'check' => g2ml_oldSourceFitLengthCheck($list['entries'], $measured['measured'], $limits['limits'])];
}
