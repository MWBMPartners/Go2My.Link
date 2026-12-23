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
 * Go2My.Link — Copying the old MWlink tables into a temporary database (L5)
 * ============================================================================
 *
 * Work item L5 of docs/plans/2026-12-08-installer-live-import-from-old-database.md
 * (decision D-131). The old database may be on another server, and SQL cannot
 * join tables across two servers. So the wizard first COPIES the old tables it
 * needs, through PHP, into a temporary database on the new server. The existing
 * check, move and verification files then run unchanged against that copy.
 *
 * This file is the copier. It holds:
 *
 *   1. Checking the column allow-list (from old_source_fit.php) again, and
 *      checking every name before it is used in SQL.
 *   2. Building the temporary tables from that allow-list ONLY: the table and
 *      column names and the column types come from the checked list, never
 *      from SQL text sent by the old server. Every name is put in backticks.
 *   3. A small state table in the temporary database. It records, for each
 *      copied table, how far the copy has got, the highest history number
 *      copied, and when (by the old server's clock, in UTC) the copy was taken.
 *   4. Copying. The six small tables are emptied and filled again whole, each
 *      in one transaction. The big history table (tblActivityLog, about
 *      621,000 rows) is copied in batches ordered by its number (logUID).
 *      EACH BATCH AND ITS STATE UPDATE ARE SAVED IN ONE TRANSACTION on the new
 *      side. A request that is cut off in the middle therefore leaves nothing
 *      half done, and the next request carries on from the last saved point.
 *      Writing a batch twice is harmless (rows are written "replace by
 *      number").
 *   5. "Bring newer records": the small tables are loaded again, history rows
 *      with a higher number are added, and history rows the old service
 *      changed since the last copy (by its requestLastUpdate column, less five
 *      minutes for safety) are copied again. Nothing is ever removed from the
 *      copy because a row has gone from the old database; such rows are only
 *      counted.
 *   6. Emptying the temporary database at Finish (only the tables this copier
 *      made; anything else found there is left alone and reported).
 *
 * COPY EXACTLY. Values are read as text and written through prepared
 * statements, so nothing is converted. Both connections are set to UTC and
 * utf8mb4. The writing connection uses a strict mode that refuses to cut
 * values short but still accepts the old "zero" dates (0000-00-00 00:00:00),
 * which the move already knows how to handle.
 *
 * This file never sees the old password: the caller hands it a connection that
 * is already open and read-only (from g2ml_oldSourceOpen()). It reads the old
 * database ONLY through g2ml_oldSourceQuery() inside g2ml_oldSourceReadOnly(),
 * so the read-only guard applies to every statement sent to the old server.
 * It never shows text the database sent back; it gives plain sentences and,
 * where useful, the error number.
 *
 * Every function returns plain arrays with an 'ok' flag and a plain English
 * 'message'. Nothing here checks who is asking (the wizard does that first).
 *
 * Dependencies: old_source.php (read-only doorway), old_source_fit.php (names,
 *               types and the allow-list rules).
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #383 (L5)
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

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'log_redaction.php'; // g2ml_serverLog().
require_once __DIR__ . DIRECTORY_SEPARATOR . 'old_source.php'; // The read-only doorway to the old database.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'old_source_fit.php'; // Names, types and the allow-list rules.

/** The progress table the copier keeps inside the temporary database. */
const G2ML_OLD_COPY_STATE_TABLE = 'g2ml_copy_state';

// The table, in the temporary database, where the check after moving keeps its
// answers (old_verify.php, #389). It belongs to the copy like the progress table:
// it is allowed there, and emptying the copy drops it.
const G2ML_OLD_COPY_RESULTS_TABLE = 'g2ml_verify_results';

/** The one big table, copied in batches. */
const G2ML_OLD_COPY_HISTORY_TABLE = 'tblActivityLog';

/** The history table's unique number column, used to take it in order. */
const G2ML_OLD_COPY_HISTORY_KEY = 'logUID';

/** The history column that changes whenever the old service changes a row. Used only to find changed rows. */
const G2ML_OLD_COPY_CHANGED_COLUMN = 'requestLastUpdate';

/** The most history rows one batch asks for. */
const G2ML_OLD_COPY_BATCH_MAX_ROWS = 10000;

/** The fewest history rows a batch is shrunk to. */
const G2ML_OLD_COPY_BATCH_MIN_ROWS = 100;

/** The most data (in bytes) one batch keeps. */
const G2ML_OLD_COPY_BATCH_MAX_BYTES = 8388608;

/** The seconds after which a batch stops adding more insert statements. */
const G2ML_OLD_COPY_BATCH_MAX_SECONDS = 8;

/** Seconds taken off the last copy's start when looking for changed rows (five minutes). */
const G2ML_OLD_COPY_SAFETY_SECONDS = 300;

/** A table other than the history one is reloaded whole; more rows than this is refused. */
const G2ML_OLD_COPY_SMALL_TABLE_MAX_ROWS = 100000;

/** The collation used when the old one is not known to the new server. */
const G2ML_OLD_COPY_FALLBACK_COLLATION = 'utf8mb4_unicode_ci';

/** The most values one insert statement may carry (the database allows 65,535). */
const G2ML_OLD_COPY_MAX_PLACEHOLDERS = 60000;

/** How many history numbers one read of the changed-rows pass may look at (keeps each statement short on the old server). */
const G2ML_OLD_COPY_CHANGED_WINDOW = 50000;

/** The fields of the state table that may be saved. */
const G2ML_OLD_COPY_STATE_FIELDS = ['phase', 'rowsCopied', 'lastKey', 'changedKey', 'batchSize', 'sourceRows', 'takenAt', 'changedSince', 'finishedAt', 'passNumber', 'note'];

// ============================================================================
// 1. Names, results and the allow-list
// ============================================================================

/**
 * Put a table or column name in backticks, after checking it is a plain name
 * (letters, digits and underscores, starting with a letter). Anything else is a
 * programming mistake, so it stops with an exception rather than reaching SQL.
 *
 * @param  string $name
 * @return string
 * @throws InvalidArgumentException When the name is not a plain name.
 */
function g2ml_oldCopyQuote(string $name): string
{
    if (!g2ml_oldSourceFitValidName($name)) // Only plain names may reach SQL.
    {
        throw new InvalidArgumentException('A table or column name that is not a plain name was refused.');
    }

    return '`' . $name . '`'; // Safe: no backtick can be in it.
}

/**
 * Put a database name in backticks, after checking it with the same rule the
 * old-source library uses (letters, digits, underscore, hyphen, dollar sign).
 *
 * @param  string $name
 * @return string
 * @throws InvalidArgumentException When the name is not acceptable.
 */
function g2ml_oldCopyQuoteDatabase(string $name): string
{
    if (!g2ml_oldSourceCheckDatabaseName($name)) // Same rule as the wizard's form.
    {
        throw new InvalidArgumentException('A database name that is not a plain name was refused.');
    }

    return '`' . $name . '`';
}

/**
 * The answer every step gives.
 *
 * @param  bool   $ok       Whether the step worked.
 * @param  bool   $done     Whether the whole copy is finished.
 * @param  string $table    The table the step worked on ('' when none).
 * @param  int    $rows     Rows written by this step.
 * @param  string $message  A plain sentence.
 * @return array{ok: bool, done: bool, table: string, rows: int, message: string, interrupted: bool}
 */
function g2ml_oldCopyResult(bool $ok, bool $done, string $table, int $rows, string $message): array
{
    return [
        'ok'          => $ok,
        'done'        => $done,
        'table'       => $table,
        'rows'        => $rows,
        'message'     => $message,
        'interrupted' => false,
    ];
}

/**
 * Check the allow-list again before anything is built from it. It must be a
 * list of plain table names, each with a list of plain column names whose types
 * pass the strict type rule, and it must never hold a password column or a
 * table that is never copied. The history table, when present, must hold its
 * number column as a whole-number type.
 *
 * @param  array<string, mixed> $allow  Table => list of column arrays, as from g2ml_oldSourceFitCheck().
 * @return array{ok: bool, problem: string, small: array<int, string>, history: string}
 *         'small' are the tables reloaded whole, in order; 'history' is the big table's name ('' when there is none).
 */
function g2ml_oldCopyCheckAllowList(array $allow): array
{
    $failure = ['ok' => false, 'problem' => '', 'small' => [], 'history' => ''];

    if (count($allow) === 0) // Nothing to copy is not a plan.
    {
        $failure['problem'] = 'The list of columns to copy is empty, so there is nothing to copy.';

        // Give back the failure.
        return $failure;
    }

    // The small tables to copy whole, and the history table when the list has one.
    $small   = [];
    $history = '';

    foreach ($allow as $table => $columns)
    {
        $table = (string) $table; // Array keys that look like numbers become numbers; make it text again.

        // Refuse a table that is not a plain name or that is never copied.
        if (!g2ml_oldSourceFitValidName($table) || g2ml_oldSourceFitIsForbidden($table, ''))
        {
            $failure['problem'] = 'The list of columns to copy names a table that is not allowed.';

            // Give back the failure.
            return $failure;
        }

        // Refuse the name of the copier's own progress table.
        if (strtolower($table) === strtolower(G2ML_OLD_COPY_STATE_TABLE))
        {
            $failure['problem'] = 'The list of columns to copy uses the name of the copier\'s own progress table.';

            // Give back the failure.
            return $failure;
        }

        // Refuse a table with no columns.
        if (!is_array($columns) || count($columns) === 0)
        {
            $failure['problem'] = 'The list of columns to copy has a table with no columns.';

            // Give back the failure.
            return $failure;
        }

        // The column names already seen in this table.
        $seen = [];

        // Check each column of the table.
        foreach ($columns as $column)
        {
            $problem = g2ml_oldCopyColumnProblem($table, $column);

            // Refuse the list when a column has a problem.
            if ($problem !== '')
            {
                $failure['problem'] = $problem;

                // Give back the failure.
                return $failure;
            }

            // Work out the column's name in lower case.
            $lower = strtolower((string) $column['column']);

            // Refuse the same column named twice.
            if (isset($seen[$lower]))
            {
                $failure['problem'] = 'The list of columns to copy names the same column twice.';

                // Give back the failure.
                return $failure;
            }

            // Remember the column name.
            $seen[$lower] = true;
        }

        if ($table === G2ML_OLD_COPY_HISTORY_TABLE)
        {
            $history = $table; // Copied last, in batches.
        }
        else
        {
            $small[] = $table;
        }
    }

    // Check the history table's number column, when the list has a history table.
    if ($history !== '')
    {
        $keyProblem = g2ml_oldCopyHistoryKeyProblem($allow[$history]);

        // Refuse the list when the history table's number column has a problem.
        if ($keyProblem !== '')
        {
            $failure['problem'] = $keyProblem;

            // Give back the failure.
            return $failure;
        }
    }

    return ['ok' => true, 'problem' => '', 'small' => $small, 'history' => $history];
}

/**
 * What is wrong with one column entry of the allow-list ('' when nothing).
 *
 * @param  string $table
 * @param  mixed  $column
 * @return string
 */
function g2ml_oldCopyColumnProblem(string $table, mixed $column): string
{
    if (!is_array($column) || !isset($column['column'], $column['data_type'], $column['column_type']))
    {
        return 'The list of columns to copy has an entry that is not complete.';
    }

    // Take the column's name.
    $name = (string) $column['column'];

    // Refuse a column name that is not a plain name or that is never copied.
    if (!g2ml_oldSourceFitValidName($name) || g2ml_oldSourceFitIsForbidden($table, $name))
    {
        return 'The list of columns to copy names a column that is not allowed.';
    }

    // Refuse a column of a kind the copy cannot handle.
    if (!g2ml_oldSourceFitTypeAllowed((string) $column['data_type'], (string) $column['column_type']))
    {
        return 'The list of columns to copy has a column of a kind the copy cannot handle.';
    }

    // Refuse a character set name that is not a plain name.
    if (isset($column['character_set']) && (string) $column['character_set'] !== '')
    {
        if (preg_match('/^[a-z0-9_]{1,32}$/D', (string) $column['character_set']) !== 1)
        {
            return 'The list of columns to copy has a character set name that is not a plain name.';
        }
    }

    // Refuse a collation name that is not a plain name.
    if (isset($column['collation']) && (string) $column['collation'] !== '')
    {
        if (preg_match('/^[a-z0-9_]{1,64}$/D', (string) $column['collation']) !== 1)
        {
            return 'The list of columns to copy has a collation name that is not a plain name.';
        }
    }

    return '';
}

/**
 * Does the history table's column list hold its number column as a whole
 * number? ('' when it does.)
 *
 * @param  array<int, array<string, mixed>> $columns
 * @return string
 */
function g2ml_oldCopyHistoryKeyProblem(array $columns): string
{
    foreach ($columns as $column)
    {
        if (strtolower((string) $column['column']) === strtolower(G2ML_OLD_COPY_HISTORY_KEY))
        {
            if (in_array(strtolower((string) $column['data_type']), ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'], true))
            {
                return '';
            }

            // Say the history number column is not a whole number.
            return 'The history number column is not a whole number, so the history cannot be copied in order.';
        }
    }

    return 'The history table has no number column in the list, so it cannot be copied in order.';
}

/**
 * The names of the columns of one allow-list table, in order.
 *
 * @param  array<int, array<string, mixed>> $columns
 * @return array<int, string>
 */
function g2ml_oldCopyColumnNames(array $columns): array
{
    $names = [];

    // Collect the name of each column.
    foreach ($columns as $column)
    {
        $names[] = (string) $column['column'];
    }

    return $names;
}

// ============================================================================
// 2. Building the temporary tables (pure: makes SQL text, runs nothing)
// ============================================================================

/**
 * Choose the collation for a copied text column. The old collation is used when
 * it is a utf8mb4 one that the new server knows. Otherwise (an older character
 * set, or a name the new server does not know) the project's own collation is
 * used. Text read through a utf8mb4 connection loses nothing either way.
 *
 * @param  string             $oldCollation   As the old server reported it (may be '').
 * @param  array<int, string> $knownCollations  utf8mb4 collations the new server knows.
 * @return string
 */
function g2ml_oldCopyChooseCollation(string $oldCollation, array $knownCollations): string
{
    $oldCollation = strtolower($oldCollation);

    // Use the old collation when it is a plain utf8mb4 one that the new server knows.
    if (preg_match('/^utf8mb4_[a-z0-9_]{1,50}$/D', $oldCollation) === 1 && in_array($oldCollation, $knownCollations, true))
    {
        return $oldCollation;
    }

    return G2ML_OLD_COPY_FALLBACK_COLLATION;
}

/**
 * The definition of one temporary column. Every column may be empty and has no
 * default, so a row from the old table always fits; the history number column
 * is the one exception (it is the key). The type text comes from the allow-list
 * and has already passed the strict type rule; whole numbers lose only their
 * display width, which a recent MySQL warns about and which changes nothing.
 *
 * @param  array<string, mixed> $column
 * @param  array<int, string>   $knownCollations
 * @param  bool                 $isKey  True for the history number column.
 * @return string
 */
function g2ml_oldCopyColumnDefinition(array $column, array $knownCollations, bool $isKey): string
{
    $name       = g2ml_oldCopyQuote((string) $column['column']);
    $dataType   = strtolower((string) $column['data_type']);
    $columnType = strtolower((string) $column['column_type']);

    if (!g2ml_oldSourceFitTypeAllowed($dataType, $columnType)) // A last check before the text is used.
    {
        throw new InvalidArgumentException('A column kind that is not allowed was refused.');
    }

    // Start with a column that may be empty, and make it NOT NULL when it is the key.
    $nullPart = 'NULL DEFAULT NULL';

    // A key column may not be empty.
    if ($isKey)
    {
        $nullPart = 'NOT NULL';
    }

    // A whole number column keeps its type, and "unsigned" when the old column had it.
    if (in_array($dataType, ['tinyint', 'smallint', 'mediumint', 'int', 'bigint'], true))
    {
        $type = $dataType;

        // Keep "unsigned" from the old column type.
        if (strpos($columnType, ' unsigned') !== false)
        {
            $type = $type . ' unsigned';
        }

        // Give back the definition of the whole number column.
        return $name . ' ' . $type . ' ' . $nullPart;
    }

    if ($dataType === 'enum')
    {
        // The allow-list keeps an enum's type text in lower case, which would change the
        // capitals of its listed values ('System' would become 'system'). The copy therefore
        // holds the value as plain text, long enough for the longest listed value. The
        // value itself is copied exactly, and text compares the same way an enum does.
        $longest = 1;

        // Read the listed values of the enum column.
        preg_match_all("/'([^']*)'/", $columnType, $values);

        // Find the longest of the listed values.
        foreach ($values[1] as $value)
        {
            if (strlen($value) > $longest)
            {
                $longest = strlen($value);
            }
        }

        // Store the enum as a varchar long enough for the longest value.
        $columnType = 'varchar(' . $longest . ')';
        $dataType   = 'varchar';
    }

    // A text column is created with the utf8mb4 character set and a collation the server knows.
    if (in_array($dataType, ['varchar', 'char', 'tinytext', 'text', 'mediumtext', 'longtext'], true))
    {
        $oldCollation = '';

        // Take the old collation when the column has one.
        if (isset($column['collation']))
        {
            $oldCollation = (string) $column['collation'];
        }

        // Choose the collation to use.
        $collation = g2ml_oldCopyChooseCollation($oldCollation, $knownCollations);

        // Give back the definition of the text column.
        return $name . ' ' . $columnType . ' CHARACTER SET utf8mb4 COLLATE ' . $collation . ' ' . $nullPart;
    }

    return $name . ' ' . $columnType . ' ' . $nullPart; // timestamp, datetime, date.
}

/**
 * The statement that makes one temporary table. InnoDB, so that a batch and its
 * state update can be saved together or not at all. The history table gets its
 * number as the primary key; no other table gets any key, so the check before
 * moving still sees repeated keys if the old data has any.
 *
 * @param  string                             $tempDb
 * @param  string                             $table
 * @param  array<int, array<string, mixed>>   $columns
 * @param  array<int, string>                 $knownCollations
 * @return string
 */
function g2ml_oldCopyBuildCreateSql(string $tempDb, string $table, array $columns, array $knownCollations): string
{
    $parts   = [];
    $keyName = '';

    // Work out the definition of each column, and the key when this is the history table.
    foreach ($columns as $column)
    {
        $isKey = false;

        // The history table's number column is the key.
        if ($table === G2ML_OLD_COPY_HISTORY_TABLE && strtolower((string) $column['column']) === strtolower(G2ML_OLD_COPY_HISTORY_KEY))
        {
            $isKey   = true;
            $keyName = (string) $column['column'];
        }

        // Add the column's definition.
        $parts[] = '    ' . g2ml_oldCopyColumnDefinition($column, $knownCollations, $isKey);
    }

    // Add the primary key when there is one.
    if ($keyName !== '')
    {
        $parts[] = '    PRIMARY KEY (' . g2ml_oldCopyQuote($keyName) . ')';
    }

    return 'CREATE TABLE IF NOT EXISTS ' . g2ml_oldCopyQuoteDatabase($tempDb) . '.' . g2ml_oldCopyQuote($table)
        . " (\n" . implode(",\n", $parts) . "\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=" . G2ML_OLD_COPY_FALLBACK_COLLATION;
}

/**
 * The statement that makes the progress table.
 *
 * @param  string $tempDb
 * @return string
 */
function g2ml_oldCopyBuildStateSql(string $tempDb): string
{
    return 'CREATE TABLE IF NOT EXISTS ' . g2ml_oldCopyQuoteDatabase($tempDb) . '.' . g2ml_oldCopyQuote(G2ML_OLD_COPY_STATE_TABLE) . " (\n"
        . "    `tableName`    varchar(64)  NOT NULL,\n"
        . "    `phase`        varchar(16)  NOT NULL DEFAULT 'pending',\n"
        . "    `rowsCopied`   bigint       NOT NULL DEFAULT 0,\n"
        . "    `lastKey`      varchar(40)  NULL DEFAULT NULL,\n"
        . "    `changedKey`   varchar(40)  NULL DEFAULT NULL,\n"
        . '    `batchSize`    int          NOT NULL DEFAULT ' . G2ML_OLD_COPY_BATCH_MAX_ROWS . ",\n"
        . "    `sourceRows`   bigint       NULL DEFAULT NULL,\n"
        . "    `takenAt`      varchar(19)  NULL DEFAULT NULL,\n"
        . "    `changedSince` varchar(19)  NULL DEFAULT NULL,\n"
        . "    `finishedAt`   varchar(19)  NULL DEFAULT NULL,\n"
        . "    `passNumber`   int          NOT NULL DEFAULT 1,\n"
        . "    `note`         varchar(200) NULL DEFAULT NULL,\n"
        . "    PRIMARY KEY (`tableName`)\n"
        . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=' . G2ML_OLD_COPY_FALLBACK_COLLATION;
}

// ============================================================================
// 3. Reading a batch from the old side (pure SQL building)
// ============================================================================

/**
 * Is this text a whole number safe to write into SQL (digits only)? Used for
 * the history number, which comes back from the old server and is written into
 * the next reading as a number, never as text.
 *
 * @param  mixed $value
 * @return bool
 */
function g2ml_oldCopyKeyIsSafe(mixed $value): bool
{
    if (!is_string($value))
    {
        return false;
    }

    return preg_match('/^[0-9]{1,20}$/D', $value) === 1;
}

/**
 * The reading statement for one batch of the history table: rows after a
 * number, in order, optionally only those changed since a time. Values for the
 * time go in as data ("?"); the number is written in as digits only after it
 * has passed the strict rule.
 *
 * @param  string             $oldDb
 * @param  string             $table
 * @param  array<int, string> $columnNames
 * @param  string             $keyColumn
 * @param  string|null        $afterKey     Highest number already copied (null: from the start).
 * @param  string|null        $upToKey      Highest number this read may reach (null: no upper bound). A changed-rows
 *                                          read must always have one, because the "changed" column has no index and an
 *                                          unbounded read could scan the whole old table in one statement.
 * @param  int                $limit        Most rows to read.
 * @param  bool               $onlyChanged  True to add the "changed since" condition (one "?").
 * @return string
 * @throws InvalidArgumentException When a name, the number or the limit is not acceptable.
 */
function g2ml_oldCopyBatchSql(string $oldDb, string $table, array $columnNames, string $keyColumn, ?string $afterKey, ?string $upToKey, int $limit, bool $onlyChanged): string
{
    if ($afterKey !== null && !g2ml_oldCopyKeyIsSafe($afterKey)) // Digits only.
    {
        throw new InvalidArgumentException('A history number that is not a plain number was refused.');
    }

    // Refuse a number that is not plain.
    if ($upToKey !== null && !g2ml_oldCopyKeyIsSafe($upToKey))
    {
        throw new InvalidArgumentException('A history number that is not a plain number was refused.');
    }

    // Refuse a read of changed rows without an upper limit.
    if ($onlyChanged && $upToKey === null)
    {
        throw new InvalidArgumentException('A changed-rows read without an upper limit was refused.');
    }

    if ($limit < 1 || $limit > G2ML_OLD_COPY_BATCH_MAX_ROWS) // Always inside the plan's range.
    {
        throw new InvalidArgumentException('A batch size outside the allowed range was refused.');
    }

    // Quote each column name.
    $quotedColumns = [];

    // Quote each column name.
    foreach ($columnNames as $name)
    {
        $quotedColumns[] = g2ml_oldCopyQuote($name);
    }

    // Build the condition: rows with a key, after the last key copied, up to the limit, and changed since the cut-off when asked.
    $key   = g2ml_oldCopyQuote($keyColumn);
    $where = $key . ' IS NOT NULL';

    // Only rows after the last key copied are read.
    if ($afterKey !== null)
    {
        $where = $key . ' > ' . $afterKey;
    }

    // Only rows up to the upper limit are read.
    if ($upToKey !== null)
    {
        $where = $where . ' AND ' . $key . ' <= ' . $upToKey;
    }

    // When only changed rows are wanted, add the changed-time condition.
    if ($onlyChanged)
    {
        $where = $where . ' AND ' . g2ml_oldCopyQuote(G2ML_OLD_COPY_CHANGED_COLUMN) . ' >= ?';
    }

    return 'SELECT ' . implode(', ', $quotedColumns) . ' FROM ' . g2ml_oldCopyQuoteDatabase($oldDb) . '.' . g2ml_oldCopyQuote($table)
        . ' WHERE ' . $where . ' ORDER BY ' . $key . ' ASC LIMIT ' . $limit;
}

/**
 * The range of history numbers one changed-rows read looks at, starting at the
 * next number that exists. Rows from that number up to 50,000 numbers further on.
 *
 * @param  string $nextKey  The lowest history number still to look at (digits only).
 * @return array{after: string|null, upTo: string}|null  null when the number is empty, not plain, or too large to add to safely.
 */
function g2ml_oldCopyChangedWindow(string $nextKey): ?array
{
    if (!g2ml_oldCopyKeyIsSafe($nextKey) || strlen($nextKey) > 18)
    {
        return null;
    }

    // Take the next key as a number.
    $first = (int) $nextKey;
    $after = null;

    // The key to read after is one less than the next key, when the next key is above zero.
    if ($first > 0)
    {
        $after = (string) ($first - 1);
    }

    return ['after' => $after, 'upTo' => (string) ($first + G2ML_OLD_COPY_CHANGED_WINDOW - 1)];
}

/**
 * Where the changed-rows pass is up to after one window: when the window held a
 * full batch it carries on after the last row copied; otherwise the whole window
 * has been looked at and the pass moves past its top.
 *
 * @param  int         $fetched  Rows the old server sent.
 * @param  int         $written  Rows written.
 * @param  int         $limit    The batch size asked for.
 * @param  string|null $lastKey  The history number of the last row written (null when none).
 * @param  string      $upTo     The window's top.
 * @return string
 */
function g2ml_oldCopyChangedCursor(int $fetched, int $written, int $limit, ?string $lastKey, string $upTo): string
{
    if ($lastKey !== null && ($fetched >= $limit || $written < $fetched))
    {
        return $lastKey;
    }

    return $upTo;
}

/**
 * Is the history number column unique on its own in the old table? True when
 * the old table's index list holds an index of that one column that does not
 * allow repeats. Without it, "replace by number" could silently merge rows.
 *
 * @param  array<int, array<string, mixed>> $rows       Rows with indexName, nonUnique, seq, columnName.
 * @param  string                           $keyColumn
 * @return bool
 */
function g2ml_oldCopyKeyIsUnique(array $rows, string $keyColumn): bool
{
    $byIndex = [];

    // Group the index rows by index name.
    foreach ($rows as $row)
    {
        $byIndex[(string) $row['indexName']][] = $row;
    }

    // A unique index of just this one column makes the key unique.
    foreach ($byIndex as $parts)
    {
        if (count($parts) === 1 && (int) $parts[0]['nonUnique'] === 0 && strtolower((string) $parts[0]['columnName']) === strtolower($keyColumn))
        {
            return true;
        }
    }

    return false;
}

/**
 * The reading statement for a whole small table.
 *
 * @param  string             $oldDb
 * @param  string             $table
 * @param  array<int, string> $columnNames
 * @return string
 */
function g2ml_oldCopyWholeSql(string $oldDb, string $table, array $columnNames): string
{
    $quotedColumns = [];

    // Quote each column name.
    foreach ($columnNames as $name)
    {
        $quotedColumns[] = g2ml_oldCopyQuote($name);
    }

    return 'SELECT ' . implode(', ', $quotedColumns) . ' FROM ' . g2ml_oldCopyQuoteDatabase($oldDb) . '.' . g2ml_oldCopyQuote($table);
}

// ============================================================================
// 4. Batch planning (pure)
// ============================================================================

/**
 * How many bytes one row of text values is worth, for the batch limits.
 *
 * @param  array<string, mixed> $row
 * @return int
 */
function g2ml_oldCopyRowBytes(array $row): int
{
    $bytes = 16; // A little for the row itself.

    // Add up the size of the values in the row.
    foreach ($row as $value)
    {
        if ($value !== null)
        {
            $bytes = $bytes + strlen((string) $value) + 4;
        }
    }

    return $bytes;
}

/**
 * How many of the rows read fit inside the batch's data limit. At least one row
 * is always kept (a single huge row must still get through), and none beyond
 * the limit.
 *
 * @param  array<int, int> $rowBytes  Size of each row in order.
 * @param  int             $maxBytes
 * @return int
 */
function g2ml_oldCopyTrimBatch(array $rowBytes, int $maxBytes): int
{
    $total = 0;
    $keep  = 0;

    // Count how many rows fit in the byte limit, always at least one.
    foreach ($rowBytes as $bytes)
    {
        if ($keep > 0 && $total + $bytes > $maxBytes)
        {
            break;
        }

        // Add the row and count it.
        $total = $total + $bytes;
        $keep  = $keep + 1;
    }

    return $keep;
}

/**
 * Split rows into insert statements. Each statement stays under the byte
 * budget (half the new server's largest message, worked out by the caller) and
 * under the most values one statement may carry. A single row bigger than the
 * budget gets a statement of its own.
 *
 * @param  array<int, int> $rowBytes
 * @param  int             $byteBudget
 * @param  int             $columnCount
 * @return array<int, array{0: int, 1: int}>  List of [first row, how many rows].
 */
function g2ml_oldCopyChunkRows(array $rowBytes, int $byteBudget, int $columnCount): array
{
    $perChunkMax = intdiv(G2ML_OLD_COPY_MAX_PLACEHOLDERS, max(1, $columnCount));
    $chunks      = [];
    $start       = 0;
    $count       = 0;
    $bytes       = 0;

    // Split the rows into chunks that fit the byte budget and the largest allowed number of rows.
    foreach ($rowBytes as $index => $size)
    {
        if ($count > 0 && ($bytes + $size > $byteBudget || $count >= $perChunkMax))
        {
            $chunks[] = [$start, $count];
            $start    = (int) $index;
            $count    = 0;
            $bytes    = 0;
        }

        // Count the row in the chunk.
        $count = $count + 1;
        $bytes = $bytes + $size;
    }

    // Close the last chunk.
    if ($count > 0)
    {
        $chunks[] = [$start, $count];
    }

    return $chunks;
}

/**
 * The size of the next batch. A batch that had to be cut short (too much data
 * or too much time) makes the next one the size that actually fitted. A full
 * batch that was small and quick makes the next one twice as big. Otherwise it
 * stays. Always between the plan's smallest and largest.
 *
 * @param  int   $current  The size asked for this time.
 * @param  int   $fetched  Rows the old server sent.
 * @param  int   $written  Rows actually written (never more than fetched).
 * @param  int   $bytes    Data written, in bytes.
 * @param  float $seconds  Time the batch took.
 * @return int
 */
function g2ml_oldCopyNextBatchSize(int $current, int $fetched, int $written, int $bytes, float $seconds): int
{
    $next = $current;

    if ($written < $fetched)
    {
        $next = $written; // Only this many fitted.
    }
    elseif ($fetched >= $current && $bytes < intdiv(G2ML_OLD_COPY_BATCH_MAX_BYTES, 4) && $seconds < (G2ML_OLD_COPY_BATCH_MAX_SECONDS / 4))
    {
        $next = $current * 2; // Plenty of room; go faster.
    }

    // Never go above the largest batch size.
    if ($next > G2ML_OLD_COPY_BATCH_MAX_ROWS)
    {
        $next = G2ML_OLD_COPY_BATCH_MAX_ROWS;
    }

    // Never go below the smallest batch size.
    if ($next < G2ML_OLD_COPY_BATCH_MIN_ROWS)
    {
        $next = G2ML_OLD_COPY_BATCH_MIN_ROWS;
    }

    return $next;
}

// ============================================================================
// 5. State: what is done and what is next (pure)
// ============================================================================

/**
 * What to do next, from the saved state alone. The small tables come first,
 * each reloaded whole until it is marked done; the history table last.
 *
 * @param  array<string, array<string, mixed>> $states   State rows by table name.
 * @param  array<int, string>                  $small    Small tables, in order.
 * @param  string                              $history  The history table's name ('' when none).
 * @return array{table: string, action: string}  action is 'reload', 'pending', 'copying', 'changed' or 'none'.
 */
function g2ml_oldCopyNextAction(array $states, array $small, string $history): array
{
    foreach ($small as $table)
    {
        if (!isset($states[$table]) || (string) $states[$table]['phase'] !== 'done')
        {
            return ['table' => $table, 'action' => 'reload'];
        }
    }

    // The history table is looked at after the small tables.
    if ($history !== '')
    {
        if (!isset($states[$history]))
        {
            return ['table' => $history, 'action' => 'pending'];
        }

        // Read the phase of the history table.
        $phase = (string) $states[$history]['phase'];

        // A history table that is not done must go on.
        if ($phase === 'pending' || $phase === 'copying' || $phase === 'changed')
        {
            return ['table' => $history, 'action' => $phase];
        }

        if ($phase !== 'done')
        {
            return ['table' => $history, 'action' => 'pending']; // An unknown phase starts that table's pass again.
        }
    }

    return ['table' => '', 'action' => 'none'];
}

/**
 * The time from which changed history rows are looked for: the last copy's
 * start less five minutes, in UTC.
 *
 * @param  string|null $takenAt  'Y-m-d H:i:s' in UTC, or null.
 * @return string|null  The earlier time in the same form, or null when there is no earlier copy.
 */
function g2ml_oldCopyChangedSince(?string $takenAt): ?string
{
    if ($takenAt === null || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $takenAt) !== 1)
    {
        return null;
    }

    // Read the time in UTC.
    $zone = new DateTimeZone('UTC');
    $when = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $takenAt, $zone);

    // Give back nothing when the time could not be read.
    if ($when === false)
    {
        return null;
    }

    return $when->modify('-' . G2ML_OLD_COPY_SAFETY_SECONDS . ' seconds')->format('Y-m-d H:i:s');
}

/**
 * How far the whole copy has got, as a whole percentage. A finished table
 * counts as complete; a table in progress counts rows copied against the rows
 * expected; a table not yet started counts nothing. Tables are weighted by the
 * rows expected (a table whose size is not yet known counts as one row).
 *
 * @param  array<string, array<string, mixed>> $states
 * @return int  0 to 100.
 */
function g2ml_oldCopyPercent(array $states): int
{
    $total = 0.0;
    $done  = 0.0;

    // Work out how much of the copy is done, weighting each table by its rows.
    foreach ($states as $state)
    {
        $weight = 1.0;

        // Weigh the table by its number of rows, or as one when the number is not known.
        if ($state['sourceRows'] !== null && (int) $state['sourceRows'] > 0)
        {
            $weight = (float) (int) $state['sourceRows'];
        }

        // Work out how much of this table is done.
        $fraction = 0.0;

        // A finished table is all done; a started one is done in proportion to the rows copied.
        if ((string) $state['phase'] === 'done')
        {
            $fraction = 1.0;
        }
        elseif ((string) $state['phase'] !== 'pending' && $state['sourceRows'] !== null && (int) $state['sourceRows'] > 0)
        {
            $fraction = min(1.0, (float) (int) $state['rowsCopied'] / $weight);
        }

        // Add this table to the totals.
        $total = $total + $weight;
        $done  = $done + ($weight * $fraction);
    }

    // Report zero when there is nothing to count.
    if ($total <= 0.0)
    {
        return 0;
    }

    return (int) floor(($done / $total) * 100);
}

/**
 * The state fields to save when "Bring newer records" starts a new pass over a
 * finished copy: every small table is to be reloaded, and the history table is
 * to be read again from its saved number, with changed rows looked for from
 * five minutes before the last copy was taken.
 *
 * @param  string                      $table
 * @param  bool                        $isHistory
 * @param  array<string, mixed>        $state  The table's current state.
 * @return array<string, mixed>
 */
function g2ml_oldCopyNewerFields(string $table, bool $isHistory, array $state): array
{
    $fields = [
        'phase'      => 'pending',
        'rowsCopied' => 0,
        'passNumber' => (int) $state['passNumber'] + 1,
        'note'       => null,
    ];

    // The history table also clears its changed-rows place and gets a new cut-off time for changed rows.
    if ($isHistory)
    {
        $fields['changedKey']   = null;
        $fields['changedSince'] = g2ml_oldCopyChangedSince($state['takenAt']);
    }

    return $fields;
}

// ============================================================================
// 6. Plain sentences for errors on the new side
// ============================================================================

/**
 * A plain sentence for a database error number on the new server. Only the
 * number is used; the text the server sent is never shown.
 *
 * @param  int $number
 * @return string
 */
function g2ml_oldCopyErrorSentence(int $number): string
{
    $sentence = 'The new database stopped the copy';

    // Choose the sentence from the database's error number.
    if ($number === 1044 || $number === 1142 || $number === 1143 || $number === 1227)
    {
        $sentence = 'The new database user is not allowed to do this in the temporary database. It needs the right to create, fill, change and drop tables there';
    }
    elseif ($number === 1045)
    {
        $sentence = 'The new database refused the user name or password';
    }
    elseif ($number === 1049)
    {
        $sentence = 'The temporary database does not exist. Make it in the hosting panel first';
    }
    elseif ($number === 1114 || $number === 1021 || $number === 1036 || $number === 28)
    {
        $sentence = 'The new database ran out of room';
    }
    elseif ($number === 1153 || $number === 2006 || $number === 2013)
    {
        $sentence = 'The new database refused a message as too large, or the connection to it was lost';
    }
    elseif ($number === 1205 || $number === 1213)
    {
        $sentence = 'The new database was busy and gave up waiting';
    }
    elseif ($number === 1146)
    {
        $sentence = 'A table the copier expected in the temporary database is missing';
    }

    return $sentence . ' (error ' . $number . ').';
}

// ============================================================================
// 7. Talking to the new database
// ============================================================================

/**
 * Run one prepared statement on the new database. Values go in as data, as
 * text (null stays null). Works with mysqli set to throw exceptions or not.
 *
 * @param  mysqli            $link
 * @param  string            $sql
 * @param  array<int, mixed> $values
 * @return array{ok: bool, rows: array<int, array<string, mixed>>, affected: int, errno: int}
 */
function g2ml_oldCopyNewQuery(mysqli $link, string $sql, array $values = []): array
{
    $failure = ['ok' => false, 'rows' => [], 'affected' => 0, 'errno' => 0];

    // Run the query inside a try block, so a database error is turned into a failed answer.
    try
    {
        $statement = $link->prepare($sql);

        // Give back the error number when the query could not be prepared.
        if ($statement === false)
        {
            $failure['errno'] = $link->errno;

            // Give back the failure.
            return $failure;
        }

        // Bind the values, all as text, with null kept as null.
        if (count($values) > 0)
        {
            $params = [];

            // Turn each value into text, but keep null as null.
            foreach ($values as $value)
            {
                if ($value === null)
                {
                    $params[] = null;
                }
                else
                {
                    $params[] = (string) $value;
                }
            }

            // Bind the values to the query.
            $statement->bind_param(str_repeat('s', count($params)), ...$params);
        }

        // Give back the error number when the query failed.
        if ($statement->execute() !== true)
        {
            $failure['errno'] = $statement->errno;
            $statement->close();

            // Give back the failure.
            return $failure;
        }

        // Read the rows the query gave, when it gave any.
        $rows   = [];
        $result = $statement->get_result();

        // Read every row and free the result.
        if ($result instanceof mysqli_result)
        {
            $row = $result->fetch_assoc();

            // Read each row in turn.
            while ($row !== null && $row !== false)
            {
                $rows[] = $row;
                $row    = $result->fetch_assoc();
            }

            // Free the result.
            $result->free();
        }

        // Count the rows the query changed and close the statement.
        $affected = (int) $statement->affected_rows;
        $statement->close();
    }
    catch (mysqli_sql_exception $exception)
    {
        $failure['errno'] = (int) $exception->getCode();

        // Give back the failure with the error number.
        return $failure;
    }

    return ['ok' => true, 'rows' => $rows, 'affected' => $affected, 'errno' => 0];
}

/**
 * Start a transaction on the new database.
 *
 * @param  mysqli $link
 * @return bool
 */
function g2ml_oldCopyBegin(mysqli $link): bool
{
    try
    {
        return $link->begin_transaction() === true;
    }
    catch (mysqli_sql_exception $exception)
    {
        return false;
    }
}

/**
 * Save a transaction on the new database.
 *
 * @param  mysqli $link
 * @return bool
 */
function g2ml_oldCopyCommit(mysqli $link): bool
{
    try
    {
        return $link->commit() === true;
    }
    catch (mysqli_sql_exception $exception)
    {
        return false;
    }
}

/**
 * Throw away an unsaved transaction on the new database.
 *
 * @param  mysqli $link
 * @return void
 */
function g2ml_oldCopyRollback(mysqli $link): void
{
    try
    {
        $link->rollback();
    }
    catch (mysqli_sql_exception $exception)
    {
        g2ml_serverLog('[Go2My.Link] old copy: rollback failed (' . (int) $exception->getCode() . ').');
    }
}

/**
 * Run some work inside one transaction on the new database. The work is saved
 * only when it returns ok = true and nothing throws. Otherwise everything it
 * wrote is thrown away, so a cut-off or failed batch leaves nothing behind.
 *
 * @param  mysqli   $new
 * @param  callable $work  Returns an array with at least 'ok' (bool) and 'message' (string).
 * @return array<string, mixed>  What the work returned, or a failure array when it threw or could not be saved.
 */
function g2ml_oldCopyInTransaction(mysqli $new, callable $work): array
{
    if (!g2ml_oldCopyBegin($new))
    {
        return ['ok' => false, 'interrupted' => false, 'errno' => 0, 'message' => 'The new database would not start a transaction, so nothing was copied.'];
    }

    try
    {
        $outcome = $work();
    }
    catch (LogicException | Error $fault)
    {
        // A mistake in the copier itself (a wrong type, a refused name), not a cut-off. Carrying on would only repeat it.
        g2ml_oldCopyRollback($new);
        g2ml_serverLog('[Go2My.Link] old copy: a fault in the copier stopped a batch (' . get_class($fault) . ').');

        // Give back the failure that is a fault in the copier.
        return ['ok' => false, 'interrupted' => false, 'errno' => 0, 'message' => 'The copy stopped because of a fault in the copier itself (' . get_class($fault) . '). Nothing from this batch was kept. Carrying on would only repeat it, so please report it.'];
    }
    catch (Throwable $thrown)
    {
        g2ml_oldCopyRollback($new);

        // Give back that the copy was stopped before the batch was saved.
        return ['ok' => false, 'interrupted' => true, 'errno' => 0, 'message' => 'The copy was stopped before this batch was saved. Nothing from it was kept; the next request carries on from the last saved point.'];
    }

    // Roll back a batch that failed.
    if ($outcome['ok'] !== true)
    {
        g2ml_oldCopyRollback($new);
        $outcome['interrupted'] = false;

        // Give back the failure.
        return $outcome;
    }

    // Roll back a batch that could not be saved.
    if (!g2ml_oldCopyCommit($new))
    {
        g2ml_oldCopyRollback($new);

        // Give back the failure that the batch could not be saved.
        return ['ok' => false, 'interrupted' => false, 'errno' => 0, 'message' => 'The new database would not save this batch, so nothing from it was kept.'];
    }

    // The batch was saved.
    $outcome['interrupted'] = false;

    return $outcome;
}

/**
 * Set up the new connection for copying: time zone UTC, character set utf8mb4,
 * and a strict mode that refuses to cut values short but accepts the old zero
 * dates (it does not list NO_ZERO_DATE or NO_ZERO_IN_DATE).
 *
 * @param  mysqli $new
 * @return array{ok: bool, message: string}
 */
function g2ml_oldCopyPrepareNewSide(mysqli $new): array
{
    $saved = &g2ml_oldCopySavedSettings();
    $id    = spl_object_id($new);

    // Remember the new connection's own time zone and SQL mode the first time.
    if (!isset($saved[$id]))
    {
        $before = g2ml_oldCopyNewQuery($new, 'SELECT @@session.time_zone AS `zoneNow`, @@session.sql_mode AS `modeNow`');

        // Read them when the question was answered.
        if ($before['ok'] === true && count($before['rows']) > 0)
        {
            $zone = (string) $before['rows'][0]['zoneNow'];
            $mode = (string) $before['rows'][0]['modeNow'];

            // Remember them for this connection, only when they are plain values.
            if (preg_match('/^[A-Za-z0-9_\/+:\-]{1,64}$/D', $zone) === 1 && preg_match('/^[A-Z0-9_,]{0,500}$/D', $mode) === 1)
            {
                $saved[$id] = ['time_zone' => $zone, 'sql_mode' => $mode];
            }
        }
    }

    // Set the new connection to the UTC time zone.
    $set = g2ml_oldCopyNewQuery($new, "SET SESSION time_zone = '+00:00'");

    // Give back the failure when that was refused.
    if ($set['ok'] !== true)
    {
        return ['ok' => false, 'message' => g2ml_oldCopyErrorSentence($set['errno'])];
    }

    // Set a strict SQL mode.
    $set = g2ml_oldCopyNewQuery($new, "SET SESSION sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");

    // Give back the failure when that was refused.
    if ($set['ok'] !== true)
    {
        return ['ok' => false, 'message' => g2ml_oldCopyErrorSentence($set['errno'])];
    }

    // Set the utf8mb4 character set.
    try
    {
        if ($new->set_charset('utf8mb4') !== true)
        {
            return ['ok' => false, 'message' => 'The new database would not use the utf8mb4 character set.'];
        }
    }
    catch (mysqli_sql_exception $exception)
    {
        return ['ok' => false, 'message' => g2ml_oldCopyErrorSentence((int) $exception->getCode())];
    }

    return ['ok' => true, 'message' => ''];
}

/**
 * The time zone and mode the new connection had before the copier changed them,
 * kept per connection so they can be put back.
 *
 * @return array<int, array{time_zone: string, sql_mode: string}>
 */
function &g2ml_oldCopySavedSettings(): array
{
    static $saved = [];

    return $saved;
}

/**
 * Put the new connection's time zone and mode back as they were before the
 * copier set them (the connection may be used for other things afterwards).
 * Does nothing when they were never changed or could not be read first.
 *
 * @param  mysqli $new
 * @return void
 */
function g2ml_oldCopyRestoreNewSide(mysqli $new): void
{
    $saved = &g2ml_oldCopySavedSettings();
    $id    = spl_object_id($new);

    // Do nothing when no settings were saved for this connection.
    if (!isset($saved[$id]))
    {
        return;
    }

    // Take the saved settings off the list.
    $before = $saved[$id];
    unset($saved[$id]);

    // Put the time zone and the SQL mode back.
    g2ml_oldCopyNewQuery($new, 'SET SESSION time_zone = ?', [$before['time_zone']]);
    g2ml_oldCopyNewQuery($new, 'SET SESSION sql_mode = ?', [$before['sql_mode']]);
}

/**
 * Set up the old connection for copying: time zone UTC (the library already did
 * this when it connected; it is done again here so a copy never depends on it).
 *
 * @param  mysqli $old
 * @return array{ok: bool, message: string}
 */
function g2ml_oldCopyPrepareOldSide(mysqli $old): array
{
    $set = g2ml_oldSourceRunStatement($old, "SET SESSION time_zone = '+00:00'");

    // Give back the failure when the old connection would not use UTC.
    if ($set['ok'] !== true)
    {
        return ['ok' => false, 'message' => $set['message']];
    }

    return ['ok' => true, 'message' => ''];
}

/**
 * How much one insert statement may carry: half of the new server's largest
 * message, less a margin.
 *
 * @param  mysqli $new
 * @return int  Bytes; never less than 32 KB.
 */
function g2ml_oldCopyPacketBudget(mysqli $new): int
{
    $read   = g2ml_oldCopyNewQuery($new, 'SELECT @@max_allowed_packet AS `packetSize`');
    $budget = 524288; // A careful guess when the server will not say.

    // Use half the packet size less a little, or a careful guess, as the byte budget for an insert.
    if ($read['ok'] === true && count($read['rows']) > 0)
    {
        $budget = intdiv((int) $read['rows'][0]['packetSize'], 2) - 8192;
    }

    // Never use a budget below 32 kilobytes.
    if ($budget < 32768)
    {
        $budget = 32768;
    }

    return $budget;
}

/**
 * Write rows into a temporary table, a few insert statements at a time. Must be
 * called inside a transaction. Stops after the statement that passes the
 * deadline when more are waiting (the rows not written are simply not counted).
 *
 * @param  mysqli                           $new
 * @param  string                           $tempDb
 * @param  string                           $table
 * @param  array<int, string>               $columnNames
 * @param  array<int, array<string, mixed>> $rows
 * @param  array<int, int>                  $rowBytes
 * @param  string                           $verb      'INSERT' or 'REPLACE'.
 * @param  int                              $budget    Bytes per statement.
 * @param  float|null                       $deadline  microtime(true) after which no new statement starts.
 * @return array{ok: bool, written: int, errno: int, message: string}
 */
function g2ml_oldCopyInsertRows(mysqli $new, string $tempDb, string $table, array $columnNames, array $rows, array $rowBytes, string $verb, int $budget, ?float $deadline): array
{
    if ($verb !== 'INSERT' && $verb !== 'REPLACE') // Only these two words ever reach SQL here.
    {
        throw new InvalidArgumentException('An insert word that is not allowed was refused.');
    }

    // Quote each column name.
    $quotedColumns = [];

    // Quote each column name.
    foreach ($columnNames as $name)
    {
        $quotedColumns[] = g2ml_oldCopyQuote($name);
    }

    // Build the start of the insert and the placeholders for one row.
    $head    = $verb . ' INTO ' . g2ml_oldCopyQuoteDatabase($tempDb) . '.' . g2ml_oldCopyQuote($table) . ' (' . implode(', ', $quotedColumns) . ') VALUES ';
    $oneRow  = '(' . implode(', ', array_fill(0, count($columnNames), '?')) . ')';
    $chunks  = g2ml_oldCopyChunkRows($rowBytes, $budget, count($columnNames));
    $written = 0;

    // Write each chunk of rows.
    foreach ($chunks as $index => $chunk)
    {
        $slice  = array_slice($rows, $chunk[0], $chunk[1]);
        $values = [];

        // Collect the values of the rows in the chunk.
        foreach ($slice as $row)
        {
            foreach ($columnNames as $name)
            {
                $values[] = $row[$name];
            }
        }

        // Build and run the insert for the chunk.
        $sql  = $head . implode(', ', array_fill(0, count($slice), $oneRow));
        $done = g2ml_oldCopyNewQuery($new, $sql, $values);

        // Give back the failure when the insert failed.
        if ($done['ok'] !== true)
        {
            return ['ok' => false, 'written' => $written, 'errno' => $done['errno'], 'message' => g2ml_oldCopyErrorSentence($done['errno'])];
        }

        // Count the rows written.
        $written = $written + count($slice);

        if ($deadline !== null && microtime(true) > $deadline && $index < count($chunks) - 1)
        {
            break; // Out of time: keep what is written; the next batch takes the rest.
        }
    }

    return ['ok' => true, 'written' => $written, 'errno' => 0, 'message' => ''];
}

// ============================================================================
// 8. State table: reading and saving
// ============================================================================

/**
 * Read every state row.
 *
 * @param  mysqli $new
 * @param  string $tempDb
 * @return array{ok: bool, states: array<string, array<string, mixed>>, message: string}
 */
function g2ml_oldCopyLoadStates(mysqli $new, string $tempDb): array
{
    $sql = 'SELECT `tableName`, `phase`, `rowsCopied`, `lastKey`, `changedKey`, `batchSize`, `sourceRows`, `takenAt`, `changedSince`, `finishedAt`, `passNumber`, `note` FROM '
        . g2ml_oldCopyQuoteDatabase($tempDb) . '.' . g2ml_oldCopyQuote(G2ML_OLD_COPY_STATE_TABLE);

    // Read the progress rows from the temporary database.
    $read = g2ml_oldCopyNewQuery($new, $sql);

    // Give back the failure when they could not be read.
    if ($read['ok'] !== true)
    {
        return ['ok' => false, 'states' => [], 'message' => g2ml_oldCopyErrorSentence($read['errno'])];
    }

    // The progress of each table.
    $states = [];

    // Read each progress row.
    foreach ($read['rows'] as $row)
    {
        $sourceRows = null;

        // Take the expected row count when it is known.
        if ($row['sourceRows'] !== null)
        {
            $sourceRows = (int) $row['sourceRows'];
        }

        // Keep the table's progress.
        $states[(string) $row['tableName']] = [
            'tableName'    => (string) $row['tableName'],
            'phase'        => (string) $row['phase'],
            'rowsCopied'   => (int) $row['rowsCopied'],
            'lastKey'      => $row['lastKey'],
            'changedKey'   => $row['changedKey'],
            'batchSize'    => (int) $row['batchSize'],
            'sourceRows'   => $sourceRows,
            'takenAt'      => $row['takenAt'],
            'changedSince' => $row['changedSince'],
            'finishedAt'   => $row['finishedAt'],
            'passNumber'   => (int) $row['passNumber'],
            'note'         => $row['note'],
        ];
    }

    return ['ok' => true, 'states' => $states, 'message' => ''];
}

/**
 * Save some fields of one table's state row. Only the fields named in
 * G2ML_OLD_COPY_STATE_FIELDS are accepted; their values go in as data.
 *
 * @param  mysqli               $new
 * @param  string               $tempDb
 * @param  string               $table
 * @param  array<string, mixed> $fields
 * @return array{ok: bool, errno: int, message: string}
 */
function g2ml_oldCopySaveState(mysqli $new, string $tempDb, string $table, array $fields): array
{
    $sets   = [];
    $values = [];

    foreach ($fields as $name => $value)
    {
        if (!in_array((string) $name, G2ML_OLD_COPY_STATE_FIELDS, true)) // Only known fields.
        {
            throw new InvalidArgumentException('A state field that is not known was refused.');
        }

        // Add the field to the update.
        $sets[]   = g2ml_oldCopyQuote((string) $name) . ' = ?';
        $values[] = $value;
    }

    // Add the table's name and update the progress row.
    $values[] = $table;
    $sql      = 'UPDATE ' . g2ml_oldCopyQuoteDatabase($tempDb) . '.' . g2ml_oldCopyQuote(G2ML_OLD_COPY_STATE_TABLE)
        . ' SET ' . implode(', ', $sets) . ' WHERE `tableName` = ?';
    $done     = g2ml_oldCopyNewQuery($new, $sql, $values);

    // Give back the failure when the update was refused.
    if ($done['ok'] !== true)
    {
        return ['ok' => false, 'errno' => $done['errno'], 'message' => g2ml_oldCopyErrorSentence($done['errno'])];
    }

    return ['ok' => true, 'errno' => 0, 'message' => ''];
}

// ============================================================================
// 9. Reading the old database
// ============================================================================

/**
 * Run one reading statement on the old database inside a read-only transaction.
 *
 * @param  mysqli            $old
 * @param  string            $sql
 * @param  array<int, mixed> $values
 * @return array{ok: bool, rows: array<int, array<string, mixed>>, number: int, message: string}
 */
function g2ml_oldCopyOldSelect(mysqli $old, string $sql, array $values = []): array
{
    $outcome = g2ml_oldSourceReadOnly($old, function (mysqli $link) use ($sql, $values): array
    {
        return g2ml_oldSourceQuery($link, $sql, $values);
    });

    // Give back the failure when the old server would not start a read-only reading.
    if (!is_array($outcome))
    {
        return ['ok' => false, 'rows' => [], 'number' => 0, 'message' => 'The old server would not start a read-only reading, so nothing was read.'];
    }

    return ['ok' => ($outcome['ok'] === true), 'rows' => $outcome['rows'], 'number' => (int) $outcome['number'], 'message' => (string) $outcome['message']];
}

/**
 * The old server's time now, in UTC, as 'Y-m-d H:i:s'. The copy is dated by the
 * old server's own clock, because the old service stamps its changes with it.
 *
 * @param  mysqli $old
 * @return array{ok: bool, time: string, message: string}
 */
function g2ml_oldCopyOldTime(mysqli $old): array
{
    $read = g2ml_oldCopyOldSelect($old, "SELECT DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-%d %H:%i:%s') AS `nowUtc`");

    // Give back the failure when the old server would not tell the time.
    if ($read['ok'] !== true || count($read['rows']) === 0)
    {
        return ['ok' => false, 'time' => '', 'message' => 'The old server would not tell the time. ' . $read['message']];
    }

    return ['ok' => true, 'time' => (string) $read['rows'][0]['nowUtc'], 'message' => ''];
}

/**
 * Count the rows of an old table, optionally only those with a number above a
 * saved one.
 *
 * @param  mysqli      $old
 * @param  string      $oldDb
 * @param  string      $table
 * @param  string|null $keyColumn  Column to compare ('' or null: count all rows).
 * @param  string|null $afterKey   Count only rows with a number above this.
 * @return array{ok: bool, count: int, message: string}
 */
function g2ml_oldCopyOldCount(mysqli $old, string $oldDb, string $table, ?string $keyColumn, ?string $afterKey): array
{
    $sql = 'SELECT COUNT(*) AS `rowCount` FROM ' . g2ml_oldCopyQuoteDatabase($oldDb) . '.' . g2ml_oldCopyQuote($table);

    // Count only the rows that have a key, when a key column is given.
    if ($keyColumn !== null && $keyColumn !== '')
    {
        $sql = $sql . ' WHERE ' . g2ml_oldCopyQuote($keyColumn) . ' IS NOT NULL';

        // Count only the rows after the key given, when one is given.
        if ($afterKey !== null)
        {
            if (!g2ml_oldCopyKeyIsSafe($afterKey))
            {
                return ['ok' => false, 'count' => 0, 'message' => 'A saved history number is not a plain number, so the old rows could not be counted.'];
            }

            // Add the condition on the key.
            $sql = $sql . ' AND ' . g2ml_oldCopyQuote($keyColumn) . ' > ' . $afterKey;
        }
    }

    // Count the old rows.
    $read = g2ml_oldCopyOldSelect($old, $sql);

    // Give back the failure when the count could not be made.
    if ($read['ok'] !== true || count($read['rows']) === 0)
    {
        return ['ok' => false, 'count' => 0, 'message' => 'The old rows of ' . $table . ' could not be counted. ' . $read['message']];
    }

    return ['ok' => true, 'count' => (int) $read['rows'][0]['rowCount'], 'message' => ''];
}

/**
 * The lowest history number above a given one that the old table holds (an
 * indexed lookup, so it is quick), or null when there is none.
 *
 * @param  mysqli      $old
 * @param  string      $oldDb
 * @param  string      $table
 * @param  string      $keyColumn
 * @param  string|null $afterKey  Digits only, or null for the lowest of all.
 * @return array{ok: bool, key: string|null, message: string}
 */
function g2ml_oldCopyOldNextKey(mysqli $old, string $oldDb, string $table, string $keyColumn, ?string $afterKey): array
{
    $key = g2ml_oldCopyQuote($keyColumn);
    $sql = 'SELECT MIN(' . $key . ') AS `nextKey` FROM ' . g2ml_oldCopyQuoteDatabase($oldDb) . '.' . g2ml_oldCopyQuote($table) . ' WHERE ' . $key . ' IS NOT NULL';

    // Look only at keys after the key given, when one is given.
    if ($afterKey !== null)
    {
        if (!g2ml_oldCopyKeyIsSafe($afterKey))
        {
            return ['ok' => false, 'key' => null, 'message' => 'A saved history number is not a plain number. Copy the history again from the start.'];
        }

        // Add the condition on the key.
        $sql = $sql . ' AND ' . $key . ' > ' . $afterKey;
    }

    // Search for the next key.
    $read = g2ml_oldCopyOldSelect($old, $sql);

    // Give back the failure when the search could not be made.
    if ($read['ok'] !== true || count($read['rows']) === 0)
    {
        return ['ok' => false, 'key' => null, 'message' => 'The old history could not be searched for the next number. ' . $read['message']];
    }

    // Take the next key.
    $value = $read['rows'][0]['nextKey'];

    // Give back no key when there is no later row.
    if ($value === null)
    {
        return ['ok' => true, 'key' => null, 'message' => ''];
    }

    return ['ok' => true, 'key' => (string) $value, 'message' => ''];
}

/**
 * Check on the old server that the history number column is unique on its own,
 * read through the guarded read-only path.
 *
 * @param  mysqli $old
 * @param  string $oldDb
 * @param  string $table
 * @param  string $keyColumn
 * @return array{ok: bool, message: string}
 */
function g2ml_oldCopyOldKeyUniqueCheck(mysqli $old, string $oldDb, string $table, string $keyColumn): array
{
    $read = g2ml_oldCopyOldSelect(
        $old,
        'SELECT `INDEX_NAME` AS `indexName`, `NON_UNIQUE` AS `nonUnique`, `SEQ_IN_INDEX` AS `seq`, `COLUMN_NAME` AS `columnName` FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = ? AND `TABLE_NAME` = ?',
        [$oldDb, $table]
    );

    // Give back the failure when the indexes could not be read.
    if ($read['ok'] !== true)
    {
        return ['ok' => false, 'message' => 'The old history\'s indexes could not be read. ' . $read['message']];
    }

    // Give back the failure when the number column is not unique on its own.
    if (!g2ml_oldCopyKeyIsUnique($read['rows'], $keyColumn))
    {
        return ['ok' => false, 'message' => 'The old history\'s number column (' . $keyColumn . ') is not unique on its own, so copying "replace by number" could merge different rows. Nothing was copied from the history.'];
    }

    return ['ok' => true, 'message' => ''];
}

/**
 * Turn the values the old server sent into text for writing (whole numbers
 * come back as PHP numbers; null stays null).
 *
 * @param  array<int, array<string, mixed>> $rows
 * @return array<int, array<string, mixed>>
 */
function g2ml_oldCopyRowsAsText(array $rows): array
{
    $out = [];

    // Turn each row into text, but keep null as null.
    foreach ($rows as $row)
    {
        $clean = [];

        // Turn each value into text, but keep null as null.
        foreach ($row as $name => $value)
        {
            if ($value === null)
            {
                $clean[$name] = null;
            }
            else
            {
                $clean[$name] = (string) $value;
            }
        }

        // Keep the row.
        $out[] = $clean;
    }

    return $out;
}

// ============================================================================
// 10. Preparing the temporary database
// ============================================================================

/**
 * Get the temporary database ready: refuse unsafe targets, make the progress
 * table and the temporary tables when they are not there, and add a state row
 * for each table. Safe to run again at every request: it changes nothing that
 * is already right.
 *
 * Refused (nothing written): a name that is not plain; the new database's own
 * name; a temporary database that does not exist; a temporary database that
 * holds any table that is not one of this copier's own; or one of its own
 * tables with different columns from the allow-list (an earlier copy of another
 * shape).
 *
 * @param  mysqli                $new
 * @param  string                $tempDb       The temporary database's name.
 * @param  string                $protectedDb  The new site's real database name; never touched.
 * @param  string                $oldDb        The old database's name; never the target.
 * @param  array<string, mixed>  $allow        The checked allow-list.
 * @return array{ok: bool, message: string, created: array<int, string>}
 */
function g2ml_oldCopyPrepareTarget(mysqli $new, string $tempDb, string $protectedDb, string $oldDb, array $allow): array
{
    try
    {
        return g2ml_oldCopyPrepareTargetInner($new, $tempDb, $protectedDb, $oldDb, $allow);
    }
    finally
    {
        g2ml_oldCopyRestoreNewSide($new);
    }
}

/**
 * The work of g2ml_oldCopyPrepareTarget(), before the connection's own settings are put back.
 *
 * @param  mysqli                $new
 * @param  string                $tempDb
 * @param  string                $protectedDb
 * @param  string                $oldDb
 * @param  array<string, mixed>  $allow
 * @return array{ok: bool, message: string, created: array<int, string>}
 */
function g2ml_oldCopyPrepareTargetInner(mysqli $new, string $tempDb, string $protectedDb, string $oldDb, array $allow): array
{
    $failure = ['ok' => false, 'message' => '', 'created' => []];
    $plan    = g2ml_oldCopyCheckAllowList($allow);

    // Give back the failure when the list of columns is not usable.
    if ($plan['ok'] !== true)
    {
        $failure['message'] = $plan['problem'];

        // Give back the failure.
        return $failure;
    }

    // Check the names of the temporary, protected and old databases.
    $guard = g2ml_oldCopyCheckTargetName($tempDb, $protectedDb, $oldDb);

    // Give back the failure when a name is not allowed.
    if ($guard !== '')
    {
        $failure['message'] = $guard;

        // Give back the failure.
        return $failure;
    }

    // Set up the new connection.
    $sides = g2ml_oldCopyPrepareNewSide($new);

    // Give back the failure when the new connection could not be set up.
    if ($sides['ok'] !== true)
    {
        $failure['message'] = $sides['message'];

        // Give back the failure.
        return $failure;
    }

    // Ask whether the temporary database exists.
    $exists = g2ml_oldCopyNewQuery($new, 'SELECT `SCHEMA_NAME` AS `schemaName` FROM `information_schema`.`SCHEMATA` WHERE `SCHEMA_NAME` = ?', [$tempDb]);

    // Give back the failure when that could not be asked.
    if ($exists['ok'] !== true)
    {
        $failure['message'] = g2ml_oldCopyErrorSentence($exists['errno']);

        // Give back the failure.
        return $failure;
    }

    // Give back the failure when the temporary database is not there or cannot be seen.
    if (count($exists['rows']) === 0)
    {
        $failure['message'] = 'The temporary database does not exist, or the new database user cannot see it. Make it in the hosting panel and add the new database user to it.';

        // Give back the failure.
        return $failure;
    }

    // Read the tables and columns already in the temporary database.
    $inside = g2ml_oldCopyReadTargetColumns($new, $tempDb);

    // Give back the failure when they could not be read.
    if ($inside['ok'] !== true)
    {
        $failure['message'] = $inside['message'];

        // Give back the failure.
        return $failure;
    }

    // The tables the copier makes itself.
    $ours = [strtolower(G2ML_OLD_COPY_STATE_TABLE) => true, strtolower(G2ML_OLD_COPY_RESULTS_TABLE) => true];

    // Add each table of the list to the tables that are the copier's own.
    foreach ($allow as $table => $columns)
    {
        $ours[strtolower((string) $table)] = true;
    }

    // Refuse a table in the temporary database that the copier did not make.
    foreach ($inside['tables'] as $lowerName => $found)
    {
        if (!isset($ours[$lowerName]))
        {
            $failure['message'] = 'The temporary database already holds a table that this copy did not make. Use an empty database, so nothing of yours can be touched.';

            // Give back the failure.
            return $failure;
        }
    }

    // Compare each existing table with the columns wanted.
    foreach ($allow as $table => $columns)
    {
        $lowerTable = strtolower((string) $table);

        // A table that does not exist yet needs no comparison.
        if (!isset($inside['tables'][$lowerTable]))
        {
            continue;
        }

        // Collect the columns wanted, in lower case.
        $wanted = [];

        // Add each wanted column in lower case.
        foreach (g2ml_oldCopyColumnNames($columns) as $name)
        {
            $wanted[] = strtolower($name);
        }

        // Take the columns the table already has.
        $have = $inside['tables'][$lowerTable];

        // Put both lists in the same order.
        sort($wanted);
        sort($have);

        // Refuse a table made for a different set of columns.
        if ($wanted !== $have)
        {
            $failure['message'] = 'The temporary table ' . $table . ' was made for a different set of columns. Empty the temporary database, then start the copy again.';

            // Give back the failure.
            return $failure;
        }
    }

    return g2ml_oldCopyBuildTables($new, $tempDb, $allow, $inside['tables']);
}

/**
 * Check the temporary database's name against the rules before any SQL uses it.
 *
 * @param  string $tempDb
 * @param  string $protectedDb
 * @param  string $oldDb
 * @return string  '' when it is acceptable, otherwise a plain sentence.
 */
function g2ml_oldCopyCheckTargetName(string $tempDb, string $protectedDb, string $oldDb): string
{
    if (!g2ml_oldSourceCheckDatabaseName($tempDb))
    {
        return 'The temporary database name is not a plain name.';
    }

    // Refuse a protected database name that is not a plain name.
    if (!g2ml_oldSourceCheckDatabaseName($protectedDb))
    {
        return 'The new site\'s database name is missing or not a plain name, so the copier cannot be sure it is not touching it. Nothing was touched.';
    }

    // Refuse an old database name that is not a plain name.
    if (!g2ml_oldSourceCheckDatabaseName($oldDb))
    {
        return 'The old database name is missing or not a plain name, so the copier cannot be sure it is not touching it. Nothing was touched.';
    }

    // Refuse a temporary database that is the new site's own database.
    if (strtolower($tempDb) === strtolower($protectedDb))
    {
        return 'The temporary database must not be the new site\'s own database. Nothing was touched.';
    }

    // Refuse a temporary database that is the old database.
    if (strtolower($tempDb) === strtolower($oldDb))
    {
        return 'The temporary database must not be the old database. Nothing was touched.';
    }

    // Refuse a temporary database that is one of the server's own databases.
    if (strtolower($tempDb) === 'information_schema' || strtolower($tempDb) === 'mysql' || strtolower($tempDb) === 'performance_schema' || strtolower($tempDb) === 'sys')
    {
        return 'The temporary database must not be one of the database server\'s own databases.';
    }

    return '';
}

/**
 * The tables and columns that are in the temporary database now.
 *
 * @param  mysqli $new
 * @param  string $tempDb
 * @return array{ok: bool, message: string, tables: array<string, array<int, string>>}  Lower-case table => lower-case columns.
 */
function g2ml_oldCopyReadTargetColumns(mysqli $new, string $tempDb): array
{
    $tables = g2ml_oldCopyNewQuery($new, 'SELECT `TABLE_NAME` AS `tableName` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = ?', [$tempDb]);

    // Give back the failure when the tables could not be listed.
    if ($tables['ok'] !== true)
    {
        return ['ok' => false, 'message' => g2ml_oldCopyErrorSentence($tables['errno']), 'tables' => []];
    }

    // Read the columns of the temporary database.
    $columns = g2ml_oldCopyNewQuery($new, 'SELECT `TABLE_NAME` AS `tableName`, `COLUMN_NAME` AS `columnName` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = ?', [$tempDb]);

    // Give back the failure when the columns could not be read.
    if ($columns['ok'] !== true)
    {
        return ['ok' => false, 'message' => g2ml_oldCopyErrorSentence($columns['errno']), 'tables' => []];
    }

    // Collect the columns of each table.
    $found = [];

    // Start each table with no columns.
    foreach ($tables['rows'] as $row)
    {
        $found[strtolower((string) $row['tableName'])] = [];
    }

    // Add each column to its table.
    foreach ($columns['rows'] as $row)
    {
        $lowerTable = strtolower((string) $row['tableName']);

        // Keep the column when its table is known.
        if (isset($found[$lowerTable]))
        {
            $found[$lowerTable][] = strtolower((string) $row['columnName']);
        }
    }

    return ['ok' => true, 'message' => '', 'tables' => $found];
}

/**
 * Make the progress table and the temporary tables that are missing, and a
 * state row for each table.
 *
 * @param  mysqli                $new
 * @param  string                $tempDb
 * @param  array<string, mixed>  $allow
 * @param  array<string, mixed>  $existing  Lower-case names of tables already there.
 * @return array{ok: bool, message: string, created: array<int, string>}
 */
function g2ml_oldCopyBuildTables(mysqli $new, string $tempDb, array $allow, array $existing): array
{
    $collations = g2ml_oldCopyNewQuery($new, "SELECT `COLLATION_NAME` AS `collationName` FROM `information_schema`.`COLLATIONS` WHERE `CHARACTER_SET_NAME` = 'utf8mb4'");

    // Give back the failure when the collations could not be read.
    if ($collations['ok'] !== true)
    {
        return ['ok' => false, 'message' => g2ml_oldCopyErrorSentence($collations['errno']), 'created' => []];
    }

    // Collect the collations the server knows.
    $known = [];

    // Note each collation, in lower case.
    foreach ($collations['rows'] as $row)
    {
        $known[] = strtolower((string) $row['collationName']);
    }

    // The tables made, and the work to do: the progress table and each table of the list.
    $created = [];
    $jobs    = [G2ML_OLD_COPY_STATE_TABLE => g2ml_oldCopyBuildStateSql($tempDb)];

    // Add the work for each table of the list.
    foreach ($allow as $table => $columns)
    {
        $jobs[(string) $table] = g2ml_oldCopyBuildCreateSql($tempDb, (string) $table, $columns, $known);
    }

    foreach ($jobs as $table => $sql)
    {
        if (isset($existing[strtolower((string) $table)]))
        {
            continue; // Already there and the right shape.
        }

        // Make the table.
        $done = g2ml_oldCopyNewQuery($new, $sql);

        // Give back the failure when the table could not be made.
        if ($done['ok'] !== true)
        {
            return ['ok' => false, 'message' => g2ml_oldCopyErrorSentence($done['errno']), 'created' => $created];
        }

        // Note the table as made.
        $created[] = (string) $table;
    }

    // Add a progress row for each table, keeping any row that is already there.
    foreach ($allow as $table => $columns)
    {
        $insert = 'INSERT IGNORE INTO ' . g2ml_oldCopyQuoteDatabase($tempDb) . '.' . g2ml_oldCopyQuote(G2ML_OLD_COPY_STATE_TABLE) . ' (`tableName`) VALUES (?)';
        $done   = g2ml_oldCopyNewQuery($new, $insert, [(string) $table]);

        // Give back the failure when a progress row could not be added.
        if ($done['ok'] !== true)
        {
            return ['ok' => false, 'message' => g2ml_oldCopyErrorSentence($done['errno']), 'created' => $created];
        }
    }

    return ['ok' => true, 'message' => 'The temporary database is ready.', 'created' => $created];
}

// ============================================================================
// 11. Copying
// ============================================================================

/**
 * One piece of copying work. Does the next thing the saved state says is
 * needed: reload one small table whole, start the history pass, copy one batch
 * of history, or finish. Each piece is saved in one transaction.
 *
 * @param  mysqli        $old          Open, read-only connection to the old database.
 * @param  mysqli        $new          Connection to the new server.
 * @param  string        $oldDb        The old database's name.
 * @param  string        $tempDb       The temporary database's name.
 * @param  array         $allow        The checked allow-list.
 * @param  callable|null $beforeSave   For tests: called after rows are written and before the state is saved. May throw to act as a cut-off.
 * @return array{ok: bool, done: bool, table: string, rows: int, message: string, interrupted: bool}
 */
function g2ml_oldCopyStep(mysqli $old, mysqli $new, string $oldDb, string $tempDb, array $allow, ?callable $beforeSave = null): array
{
    try
    {
        return g2ml_oldCopyStepInner($old, $new, $oldDb, $tempDb, $allow, $beforeSave);
    }
    finally
    {
        g2ml_oldCopyRestoreNewSide($new);
    }
}

/**
 * The work of g2ml_oldCopyStep(), before the new connection's own settings are put back.
 *
 * @param  mysqli        $old
 * @param  mysqli        $new
 * @param  string        $oldDb
 * @param  string        $tempDb
 * @param  array         $allow
 * @param  callable|null $beforeSave
 * @return array{ok: bool, done: bool, table: string, rows: int, message: string, interrupted: bool}
 */
function g2ml_oldCopyStepInner(mysqli $old, mysqli $new, string $oldDb, string $tempDb, array $allow, ?callable $beforeSave): array
{
    $plan = g2ml_oldCopyCheckAllowList($allow);

    // Give back the failure when the list of columns is not usable.
    if ($plan['ok'] !== true)
    {
        return g2ml_oldCopyResult(false, false, '', 0, $plan['problem']);
    }

    // Give back the failure when a database name is not a plain name.
    if (!g2ml_oldSourceCheckDatabaseName($oldDb) || !g2ml_oldSourceCheckDatabaseName($tempDb))
    {
        return g2ml_oldCopyResult(false, false, '', 0, 'A database name is not a plain name, so nothing was copied.');
    }

    // Give back the failure when the temporary database is the old database.
    if (strtolower($oldDb) === strtolower($tempDb))
    {
        return g2ml_oldCopyResult(false, false, '', 0, 'The temporary database must not be the old database, so nothing was copied.');
    }

    // Set up the new connection.
    $newSide = g2ml_oldCopyPrepareNewSide($new);

    // Give back the failure when the new connection could not be set up.
    if ($newSide['ok'] !== true)
    {
        return g2ml_oldCopyResult(false, false, '', 0, $newSide['message']);
    }

    // Set up the old connection.
    $oldSide = g2ml_oldCopyPrepareOldSide($old);

    // Give back the failure when the old connection could not be set up.
    if ($oldSide['ok'] !== true)
    {
        return g2ml_oldCopyResult(false, false, '', 0, $oldSide['message']);
    }

    // Read the progress of each table.
    $load = g2ml_oldCopyLoadStates($new, $tempDb);

    // Give back the failure when the progress could not be read.
    if ($load['ok'] !== true)
    {
        return g2ml_oldCopyResult(false, false, '', 0, $load['message'] . ' Prepare the temporary database first.');
    }

    // Work out the next piece of work.
    $next = g2ml_oldCopyNextAction($load['states'], $plan['small'], $plan['history']);

    // Report that the copy is complete when there is nothing left.
    if ($next['action'] === 'none')
    {
        return g2ml_oldCopyResult(true, true, '', 0, 'The copy is complete.');
    }

    // Give back the failure when the progress table has no row for the table.
    if (!isset($load['states'][$next['table']]))
    {
        return g2ml_oldCopyResult(false, false, $next['table'], 0, 'The progress table has no row for ' . $next['table'] . '. Prepare the temporary database first.');
    }

    // Take the table's progress and its columns.
    $state   = $load['states'][$next['table']];
    $columns = $allow[$next['table']];

    // A small table is copied whole.
    if ($next['action'] === 'reload')
    {
        return g2ml_oldCopyReloadSmall($old, $new, $oldDb, $tempDb, $next['table'], $columns, $beforeSave);
    }

    // A history table that has not started is started.
    if ($next['action'] === 'pending')
    {
        return g2ml_oldCopyStartHistory($old, $new, $oldDb, $tempDb, $next['table'], $state);
    }

    return g2ml_oldCopyHistoryBatch($old, $new, $oldDb, $tempDb, $next['table'], $columns, $state, ($next['action'] === 'changed'), $beforeSave);
}

/**
 * Empty one small table and fill it again whole, with its state saved in the
 * same transaction.
 *
 * @param  mysqli                           $old
 * @param  mysqli                           $new
 * @param  string                           $oldDb
 * @param  string                           $tempDb
 * @param  string                           $table
 * @param  array<int, array<string, mixed>> $columns
 * @param  callable|null                    $beforeSave
 * @return array{ok: bool, done: bool, table: string, rows: int, message: string, interrupted: bool}
 */
function g2ml_oldCopyReloadSmall(mysqli $old, mysqli $new, string $oldDb, string $tempDb, string $table, array $columns, ?callable $beforeSave): array
{
    $time = g2ml_oldCopyOldTime($old);

    // Give back the failure when the old server would not tell the time.
    if ($time['ok'] !== true)
    {
        return g2ml_oldCopyResult(false, false, $table, 0, $time['message']);
    }

    // Count the rows of the old table.
    $count = g2ml_oldCopyOldCount($old, $oldDb, $table, null, null);

    // Give back the failure when they could not be counted.
    if ($count['ok'] !== true)
    {
        return g2ml_oldCopyResult(false, false, $table, 0, $count['message']);
    }

    // Refuse a table that is too big to be copied whole.
    if ($count['count'] > G2ML_OLD_COPY_SMALL_TABLE_MAX_ROWS)
    {
        return g2ml_oldCopyResult(false, false, $table, 0, 'The old table ' . $table . ' holds ' . $count['count'] . ' rows, which is more than a table copied whole may hold (' . G2ML_OLD_COPY_SMALL_TABLE_MAX_ROWS . '). Nothing was copied.');
    }

    // Read the whole old table.
    $names = g2ml_oldCopyColumnNames($columns);
    $read  = g2ml_oldCopyOldSelect($old, g2ml_oldCopyWholeSql($oldDb, $table, $names));

    // Give back the failure when the old table could not be read.
    if ($read['ok'] !== true)
    {
        return g2ml_oldCopyResult(false, false, $table, 0, 'The old table ' . $table . ' could not be read. ' . $read['message']);
    }

    // Turn the rows into text and work out the size of each.
    $rows     = g2ml_oldCopyRowsAsText($read['rows']);
    $rowBytes = [];

    // Work out the size of each row.
    foreach ($rows as $row)
    {
        $rowBytes[] = g2ml_oldCopyRowBytes($row);
    }

    // Work out the byte budget of one insert and take the time of the old server.
    $budget = g2ml_oldCopyPacketBudget($new);
    $taken  = $time['time'];

    // Empty the table and put the rows in, in one transaction.
    $outcome = g2ml_oldCopyInTransaction($new, function () use ($new, $tempDb, $table, $names, $rows, $rowBytes, $budget, $taken, $beforeSave): array
    {
        $empty = g2ml_oldCopyNewQuery($new, 'DELETE FROM ' . g2ml_oldCopyQuoteDatabase($tempDb) . '.' . g2ml_oldCopyQuote($table));

        // Give back the failure when the table could not be emptied.
        if ($empty['ok'] !== true)
        {
            return ['ok' => false, 'errno' => $empty['errno'], 'message' => g2ml_oldCopyErrorSentence($empty['errno'])];
        }

        // Insert the rows.
        $put = g2ml_oldCopyInsertRows($new, $tempDb, $table, $names, $rows, $rowBytes, 'INSERT', $budget, null);

        // Give back the failure when the rows could not be inserted.
        if ($put['ok'] !== true)
        {
            return $put;
        }

        // Run the test hook, if there is one, before the progress is saved.
        if ($beforeSave !== null)
        {
            $beforeSave($table, $put['written']);
        }

        // Save the table as done.
        $saved = g2ml_oldCopySaveState($new, $tempDb, $table, [
            'phase'      => 'done',
            'rowsCopied' => $put['written'],
            'sourceRows' => $put['written'],
            'takenAt'    => $taken,
            'finishedAt' => gmdate('Y-m-d H:i:s'),
            'note'       => null,
        ]);

        // Give back the failure when the progress could not be saved.
        if ($saved['ok'] !== true)
        {
            return $saved;
        }

        return ['ok' => true, 'errno' => 0, 'message' => '', 'written' => $put['written']];
    });

    // Give back the failure when the transaction failed.
    if ($outcome['ok'] !== true)
    {
        $result                = g2ml_oldCopyResult(false, false, $table, 0, (string) $outcome['message']);
        $result['interrupted'] = ($outcome['interrupted'] === true);

        // Give back the failure.
        return $result;
    }

    return g2ml_oldCopyResult(true, false, $table, (int) $outcome['written'], 'Copied ' . $outcome['written'] . ' rows of ' . $table . '.');
}

/**
 * Start a pass over the history table: note the old server's time and how many
 * rows are expected. Saved by itself in one transaction.
 *
 * @param  mysqli               $old
 * @param  mysqli               $new
 * @param  string               $oldDb
 * @param  string               $tempDb
 * @param  string               $table
 * @param  array<string, mixed> $state
 * @return array{ok: bool, done: bool, table: string, rows: int, message: string, interrupted: bool}
 */
function g2ml_oldCopyStartHistory(mysqli $old, mysqli $new, string $oldDb, string $tempDb, string $table, array $state): array
{
    $time = g2ml_oldCopyOldTime($old);

    // Give back the failure when the old server would not tell the time.
    if ($time['ok'] !== true)
    {
        return g2ml_oldCopyResult(false, false, $table, 0, $time['message']);
    }

    // Take the last history number copied.
    $lastKey = $state['lastKey'];

    // Give back the failure when it is not a plain number.
    if ($lastKey !== null && !g2ml_oldCopyKeyIsSafe($lastKey))
    {
        return g2ml_oldCopyResult(false, false, $table, 0, 'The saved history number is not a plain number. Copy the history again from the start.');
    }

    // Check that the history number column is unique on its own.
    $unique = g2ml_oldCopyOldKeyUniqueCheck($old, $oldDb, $table, G2ML_OLD_COPY_HISTORY_KEY);

    // Give back the failure when it is not.
    if ($unique['ok'] !== true)
    {
        return g2ml_oldCopyResult(false, false, $table, 0, $unique['message']);
    }

    // Count the history rows still to copy.
    $count = g2ml_oldCopyOldCount($old, $oldDb, $table, G2ML_OLD_COPY_HISTORY_KEY, $lastKey);

    // Give back the failure when they could not be counted.
    if ($count['ok'] !== true)
    {
        return g2ml_oldCopyResult(false, false, $table, 0, $count['message']);
    }

    // Remember the time and the number of rows expected.
    $taken   = $time['time'];
    $expects = $count['count'];

    // Save that the history copy has started, in one transaction.
    $outcome = g2ml_oldCopyInTransaction($new, function () use ($new, $tempDb, $table, $taken, $expects): array
    {
        return g2ml_oldCopySaveState($new, $tempDb, $table, [
            'phase'      => 'copying',
            'rowsCopied' => 0,
            'sourceRows' => $expects,
            'takenAt'    => $taken,
            'finishedAt' => null,
        ]);
    });

    // Give back the failure when the progress could not be saved.
    if ($outcome['ok'] !== true)
    {
        return g2ml_oldCopyResult(false, false, $table, 0, (string) $outcome['message']);
    }

    return g2ml_oldCopyResult(true, false, $table, 0, 'Started copying ' . $table . ': ' . $expects . ' rows to bring across.');
}

/**
 * Copy one batch of the history table, with its state saved in the same
 * transaction. When no rows are left, the pass moves on or finishes.
 *
 * @param  mysqli                           $old
 * @param  mysqli                           $new
 * @param  string                           $oldDb
 * @param  string                           $tempDb
 * @param  string                           $table
 * @param  array<int, array<string, mixed>> $columns
 * @param  array<string, mixed>             $state
 * @param  bool                             $changedPass  True when copying rows the old service changed.
 * @param  callable|null                    $beforeSave
 * @return array{ok: bool, done: bool, table: string, rows: int, message: string, interrupted: bool}
 */
function g2ml_oldCopyHistoryBatch(mysqli $old, mysqli $new, string $oldDb, string $tempDb, string $table, array $columns, array $state, bool $changedPass, ?callable $beforeSave): array
{
    $started = microtime(true);
    $names   = g2ml_oldCopyColumnNames($columns);
    $cursor  = $state['lastKey'];

    // A pass over changed rows starts from the changed-rows cursor.
    if ($changedPass)
    {
        $cursor = $state['changedKey'];
    }

    // Give back the failure when the cursor is not a plain number.
    if ($cursor !== null && !g2ml_oldCopyKeyIsSafe($cursor))
    {
        return g2ml_oldCopyResult(false, false, $table, 0, 'The saved history number is not a plain number. Copy the history again from the start.');
    }

    // Find the history number column's name as the old table spells it.
    $keyName = G2ML_OLD_COPY_HISTORY_KEY;

    // Look for the history number column among the columns.
    foreach ($names as $name)
    {
        if (strtolower($name) === strtolower(G2ML_OLD_COPY_HISTORY_KEY))
        {
            $keyName = $name;
        }
    }

    // Take the batch size, and use the largest one when it is out of range.
    $size = (int) $state['batchSize'];

    // A batch size out of range is replaced by the largest.
    if ($size < G2ML_OLD_COPY_BATCH_MIN_ROWS || $size > G2ML_OLD_COPY_BATCH_MAX_ROWS)
    {
        $size = G2ML_OLD_COPY_BATCH_MAX_ROWS;
    }

    // The values to bind: the changed-since time on a changed-rows pass.
    $values = [];

    // A changed-rows pass also binds the changed-since time.
    if ($changedPass)
    {
        $values[] = (string) $state['changedSince'];
    }

    // Start reading after the cursor.
    $afterKey = $cursor;
    $upTo     = null;

    if ($changedPass)
    {
        // Look at one range of history numbers at a time, so no statement scans the whole old table.
        $next = g2ml_oldCopyOldNextKey($old, $oldDb, $table, $keyName, $cursor);

        // Give back the failure when the next key could not be found.
        if ($next['ok'] !== true)
        {
            return g2ml_oldCopyResult(false, false, $table, 0, $next['message']);
        }

        // When no later key is left, the pass is at its end.
        if ($next['key'] === null)
        {
            return g2ml_oldCopyHistoryPassEnd($new, $tempDb, $table, $state, true);
        }

        // Work out the range of keys to read this time.
        $window = g2ml_oldCopyChangedWindow($next['key']);

        // Give back the failure when a key is too large for the range.
        if ($window === null)
        {
            return g2ml_oldCopyResult(false, false, $table, 0, 'A history number is too large for the changed-rows pass to step through. Copy the history again from the start.');
        }

        // Read from the start of the range (inclusive) up to its end.
        $afterKey = $window['after'];
        $upTo     = $window['upTo'];
    }

    // Read the next batch of history rows.
    $read = g2ml_oldCopyOldSelect($old, g2ml_oldCopyBatchSql($oldDb, $table, $names, $keyName, $afterKey, $upTo, $size, $changedPass), $values);

    // Give back the failure when the batch could not be read.
    if ($read['ok'] !== true)
    {
        return g2ml_oldCopyHistoryReadFailed($new, $tempDb, $table, $changedPass, $read);
    }

    // Turn the rows into text.
    $rows = g2ml_oldCopyRowsAsText($read['rows']);

    if (count($rows) === 0)
    {
        if ($changedPass) // The changed-rows pass always has a range here: it was set above.
        {
            // Nothing changed in this range: save that it was looked at and move on.
            $skip = g2ml_oldCopyInTransaction($new, function () use ($new, $tempDb, $table, $upTo): array
            {
                return g2ml_oldCopySaveState($new, $tempDb, $table, ['changedKey' => $upTo]);
            });

            // Give back the failure when the skip could not be saved.
            if ($skip['ok'] !== true)
            {
                return g2ml_oldCopyResult(false, false, $table, 0, (string) $skip['message']);
            }

            // Say that no history rows changed in this range.
            return g2ml_oldCopyResult(true, false, $table, 0, 'No history rows changed in the numbers up to ' . $upTo . '.');
        }

        // The batch was empty, so this pass is at its end.
        return g2ml_oldCopyHistoryPassEnd($new, $tempDb, $table, $state, $changedPass);
    }

    // Work out the size of each row.
    $rowBytes = [];

    // Work out the size of each row.
    foreach ($rows as $row)
    {
        $rowBytes[] = g2ml_oldCopyRowBytes($row);
    }

    // Keep only as many rows as fit the byte limit.
    $fetched = count($rows);
    $keep    = g2ml_oldCopyTrimBatch($rowBytes, G2ML_OLD_COPY_BATCH_MAX_BYTES);
    $rows    = array_slice($rows, 0, $keep);
    $rowBytes = array_slice($rowBytes, 0, $keep);

    foreach ($rows as $row)
    {
        if (!g2ml_oldCopyKeyIsSafe($row[$keyName])) // A number that is empty or not plain cannot be a safe place to resume from.
        {
            return g2ml_oldCopyResult(false, false, $table, 0, 'The old history holds a number that is not a plain whole number, so the copy stopped.');
        }
    }

    // Work out the byte budget of one insert and the time limit.
    $budget   = g2ml_oldCopyPacketBudget($new);
    $deadline = $started + G2ML_OLD_COPY_BATCH_MAX_SECONDS;

    // Insert the rows and save the progress in one transaction.
    $outcome = g2ml_oldCopyInTransaction($new, function () use ($new, $tempDb, $table, $names, $rows, $rowBytes, $budget, $deadline, $beforeSave, $keyName, $state, $changedPass, $fetched, $size, $started, $upTo): array
    {
        $put = g2ml_oldCopyInsertRows($new, $tempDb, $table, $names, $rows, $rowBytes, 'REPLACE', $budget, $deadline);

        // Give back the failure when the rows could not be written.
        if ($put['ok'] !== true)
        {
            return $put;
        }

        // Run the test hook, if there is one, before the progress is saved.
        if ($beforeSave !== null)
        {
            $beforeSave($table, $put['written']);
        }

        // Work out the new batch size and the rows copied so far.
        $written = $put['written'];
        $bytes   = array_sum(array_slice($rowBytes, 0, $written));
        $lastRow = $rows[$written - 1];
        $fields  = [
            'batchSize'  => g2ml_oldCopyNextBatchSize($size, $fetched, $written, (int) $bytes, microtime(true) - $started),
            'rowsCopied' => (int) $state['rowsCopied'] + $written,
        ];

        // A changed-rows pass moves the changed-rows cursor; the first pass moves the last key.
        if ($changedPass)
        {
            $fields['changedKey'] = g2ml_oldCopyChangedCursor($fetched, $written, $size, (string) $lastRow[$keyName], (string) $upTo);
        }
        else
        {
            $fields['lastKey'] = (string) $lastRow[$keyName];
        }

        // Save the progress.
        $saved = g2ml_oldCopySaveState($new, $tempDb, $table, $fields);

        // Give back the failure when the progress could not be saved.
        if ($saved['ok'] !== true)
        {
            return $saved;
        }

        return ['ok' => true, 'errno' => 0, 'message' => '', 'written' => $written];
    });

    // Give back the failure when the transaction failed.
    if ($outcome['ok'] !== true)
    {
        $result                = g2ml_oldCopyResult(false, false, $table, 0, (string) $outcome['message']);
        $result['interrupted'] = ($outcome['interrupted'] === true);

        // Give back the failure.
        return $result;
    }

    // Name what was copied, for the message.
    $what = 'history rows';

    // Use the other name on a changed-rows pass.
    if ($changedPass)
    {
        $what = 'changed history rows';
    }

    return g2ml_oldCopyResult(true, false, $table, (int) $outcome['written'], 'Copied ' . $outcome['written'] . ' ' . $what . ' of ' . $table . '.');
}

/**
 * What to do when reading a history batch failed. When the "changed since"
 * column is not in the old table (error 1054), the changed-rows pass cannot
 * run: it is ended with a plain note, and the owner can ask for the history to
 * be copied again from the start. Any other failure is reported.
 *
 * @param  mysqli                $new
 * @param  string                $tempDb
 * @param  string                $table
 * @param  bool                  $changedPass
 * @param  array<string, mixed>  $read
 * @return array{ok: bool, done: bool, table: string, rows: int, message: string, interrupted: bool}
 */
function g2ml_oldCopyHistoryReadFailed(mysqli $new, string $tempDb, string $table, bool $changedPass, array $read): array
{
    if ($changedPass && (int) $read['number'] === 1054)
    {
        $note  = 'The old history has no column that says when a row changed, so changed rows could not be looked for. Copy the history again from the start to be sure.';
        $saved = g2ml_oldCopyInTransaction($new, function () use ($new, $tempDb, $table, $note): array
        {
            return g2ml_oldCopySaveState($new, $tempDb, $table, ['phase' => 'done', 'finishedAt' => gmdate('Y-m-d H:i:s'), 'note' => $note]);
        });

        // Give back the failure when the progress could not be saved.
        if ($saved['ok'] !== true)
        {
            return g2ml_oldCopyResult(false, false, $table, 0, (string) $saved['message']);
        }

        // Give back the success.
        return g2ml_oldCopyResult(true, false, $table, 0, $note);
    }

    return g2ml_oldCopyResult(false, false, $table, 0, 'The old history could not be read. ' . $read['message']);
}

/**
 * The history pass has no rows left: move from the new-rows pass to the
 * changed-rows pass (when there is an earlier copy to compare with), or mark
 * the history done.
 *
 * @param  mysqli               $new
 * @param  string               $tempDb
 * @param  string               $table
 * @param  array<string, mixed> $state
 * @param  bool                 $changedPass
 * @return array{ok: bool, done: bool, table: string, rows: int, message: string, interrupted: bool}
 */
function g2ml_oldCopyHistoryPassEnd(mysqli $new, string $tempDb, string $table, array $state, bool $changedPass): array
{
    $fields  = ['phase' => 'done', 'finishedAt' => gmdate('Y-m-d H:i:s')];
    $message = 'The history copy is complete.';

    // After the first pass, look for changed rows when the copy has a cut-off time.
    if (!$changedPass && $state['changedSince'] !== null)
    {
        $fields  = ['phase' => 'changed', 'changedKey' => null];
        $message = 'New history rows are in. Now looking for history rows the old service changed.';
    }

    // Save that the pass has ended.
    $outcome = g2ml_oldCopyInTransaction($new, function () use ($new, $tempDb, $table, $fields): array
    {
        return g2ml_oldCopySaveState($new, $tempDb, $table, $fields);
    });

    // Give back the failure when the progress could not be saved.
    if ($outcome['ok'] !== true)
    {
        return g2ml_oldCopyResult(false, false, $table, 0, (string) $outcome['message']);
    }

    return g2ml_oldCopyResult(true, false, $table, 0, $message);
}

/**
 * Keep copying until everything is copied, something fails, or the time given
 * runs out (a web request has about ten seconds). The temporary database is
 * prepared first, every time, so the caller needs only this one call.
 *
 * @param  mysqli        $old
 * @param  mysqli        $new
 * @param  string        $oldDb
 * @param  string        $tempDb
 * @param  string        $protectedDb   The new site's own database name; never touched.
 * @param  array         $allow
 * @param  float         $budgetSeconds  Stop starting new pieces of work after this many seconds.
 * @param  callable|null $beforeSave     For tests, as for g2ml_oldCopyStep().
 * @return array{ok: bool, done: bool, table: string, rows: int, message: string, interrupted: bool, steps: int, percent: int}
 */
function g2ml_oldCopyRun(mysqli $old, mysqli $new, string $oldDb, string $tempDb, string $protectedDb, array $allow, float $budgetSeconds, ?callable $beforeSave = null): array
{
    $prepared = g2ml_oldCopyPrepareTarget($new, $tempDb, $protectedDb, $oldDb, $allow);

    // Give back the failure when the temporary database could not be prepared.
    if ($prepared['ok'] !== true)
    {
        $result            = g2ml_oldCopyResult(false, false, '', 0, $prepared['message']);
        $result['steps']   = 0;
        $result['percent'] = 0;

        // Give back the failure.
        return $result;
    }

    // Note the start time and what has been done so far.
    $started = microtime(true);
    $steps   = 0;
    $rows    = 0;
    $result  = g2ml_oldCopyResult(true, false, '', 0, '');

    // Take steps until one fails, the copy is done, or the time is used up.
    while (true)
    {
        $result = g2ml_oldCopyStep($old, $new, $oldDb, $tempDb, $allow, $beforeSave);
        $steps  = $steps + 1;
        $rows   = $rows + $result['rows'];

        // Stop when a step failed or the copy is done.
        if ($result['ok'] !== true || $result['done'] === true)
        {
            break;
        }

        // Stop when the time is used up.
        if ((microtime(true) - $started) >= $budgetSeconds)
        {
            break;
        }
    }

    // Add the number of steps and rows to the result.
    $result['steps'] = $steps;
    $result['rows']  = $rows;

    // Add the percentage done to the result.
    $progress          = g2ml_oldCopyProgress($new, $tempDb);
    $result['percent'] = $progress['percent'];

    return $result;
}

// ============================================================================
// 12. Progress, newer records, comparing, and clearing up
// ============================================================================

/**
 * How far the copy has got, from the saved state.
 *
 * @param  mysqli $new
 * @param  string $tempDb
 * @return array{ok: bool, message: string, percent: int, done: bool, taken_at: string, tables: array<string, array<string, mixed>>}
 *         'taken_at' is the oldest time, by the old server's clock (UTC), at which a table's latest copy started.
 */
function g2ml_oldCopyProgress(mysqli $new, string $tempDb): array
{
    $load = g2ml_oldCopyLoadStates($new, $tempDb);

    // Give back the failure when the progress could not be read.
    if ($load['ok'] !== true)
    {
        return ['ok' => false, 'message' => $load['message'], 'percent' => 0, 'done' => false, 'taken_at' => '', 'tables' => []];
    }

    // The copy is done when every table is done.
    $all   = (count($load['states']) > 0);
    $taken = '';

    // Look at each table.
    foreach ($load['states'] as $state)
    {
        if ((string) $state['phase'] !== 'done')
        {
            $all = false;
        }

        // Remember the earliest time at which a table was read.
        if ($state['takenAt'] !== null && ($taken === '' || (string) $state['takenAt'] < $taken))
        {
            $taken = (string) $state['takenAt'];
        }
    }

    return [
        'ok'       => true,
        'message'  => '',
        'percent'  => g2ml_oldCopyPercent($load['states']),
        'done'     => $all,
        'taken_at' => $taken,
        'tables'   => $load['states'],
    ];
}

/**
 * "Bring newer records": start a new pass over a finished copy. The small
 * tables will be loaded again; the history continues after its highest copied
 * number and then looks for rows the old service changed. Does nothing (and
 * says so) when the earlier copy is not finished: carry on with that instead.
 *
 * @param  mysqli $new
 * @param  string $tempDb
 * @param  array  $allow
 * @return array{ok: bool, message: string}
 */
function g2ml_oldCopyBringNewer(mysqli $new, string $tempDb, array $allow): array
{
    try
    {
        return g2ml_oldCopyBringNewerInner($new, $tempDb, $allow);
    }
    finally
    {
        g2ml_oldCopyRestoreNewSide($new);
    }
}

/**
 * The work of g2ml_oldCopyBringNewer(), before the new connection's own settings are put back.
 *
 * @param  mysqli $new
 * @param  string $tempDb
 * @param  array  $allow
 * @return array{ok: bool, message: string}
 */
function g2ml_oldCopyBringNewerInner(mysqli $new, string $tempDb, array $allow): array
{
    if (!g2ml_oldSourceCheckDatabaseName($tempDb))
    {
        return ['ok' => false, 'message' => 'The temporary database name is not a plain name.'];
    }

    // Check the list of columns to copy.
    $plan = g2ml_oldCopyCheckAllowList($allow);

    // Give back the failure when the list is not usable.
    if ($plan['ok'] !== true)
    {
        return ['ok' => false, 'message' => $plan['problem']];
    }

    // Set up the new connection.
    $sides = g2ml_oldCopyPrepareNewSide($new);

    // Give back the failure when it could not be set up.
    if ($sides['ok'] !== true)
    {
        return ['ok' => false, 'message' => $sides['message']];
    }

    // Read the progress of each table.
    $load = g2ml_oldCopyLoadStates($new, $tempDb);

    // Give back the failure when it could not be read.
    if ($load['ok'] !== true)
    {
        return ['ok' => false, 'message' => $load['message']];
    }

    // Work out what is still to do.
    $next = g2ml_oldCopyNextAction($load['states'], $plan['small'], $plan['history']);

    // Refuse while the earlier copy is not finished.
    if ($next['action'] !== 'none')
    {
        return ['ok' => false, 'message' => 'The earlier copy is not finished yet. Carry on with it first.'];
    }

    // Set up each table for a pass over newer rows, in one transaction.
    $outcome = g2ml_oldCopyInTransaction($new, function () use ($new, $tempDb, $load, $plan): array
    {
        foreach ($load['states'] as $table => $state)
        {
            $isHistory = ((string) $table === $plan['history']);
            $saved     = g2ml_oldCopySaveState($new, $tempDb, (string) $table, g2ml_oldCopyNewerFields((string) $table, $isHistory, $state));

            // Give back the failure when the progress could not be saved.
            if ($saved['ok'] !== true)
            {
                return $saved;
            }
        }

        return ['ok' => true, 'errno' => 0, 'message' => ''];
    });

    // Give back the failure when the transaction failed.
    if ($outcome['ok'] !== true)
    {
        return ['ok' => false, 'message' => (string) $outcome['message']];
    }

    return ['ok' => true, 'message' => 'Ready to bring newer records across.'];
}

/**
 * Check that a database holds only this copier's own tables, so that something
 * destructive (emptying it, or clearing the history in it) is safe to do there.
 *
 * It must hold the progress table; it must hold no table that is not the progress
 * table or an allow-listed table; and each allow-listed table found must have a
 * row in the progress table. An empty database passes only when $allowEmpty is
 * true (emptying twice is harmless). Nothing is written.
 *
 * @param  mysqli                $new
 * @param  string                $tempDb
 * @param  array<string, mixed>  $allow
 * @param  bool                  $allowEmpty  True when a database with no tables at all counts as fine.
 * @return array{ok: bool, message: string, empty: bool, tables: array<int, string>}  'tables' are the copier's own tables found, with their allow-list spelling.
 */
function g2ml_oldCopyCheckOwned(mysqli $new, string $tempDb, array $allow, bool $allowEmpty): array
{
    $failure = ['ok' => false, 'message' => '', 'empty' => false, 'tables' => []];
    $inside  = g2ml_oldCopyReadTargetColumns($new, $tempDb);

    // Give back the failure when the tables could not be read.
    if ($inside['ok'] !== true)
    {
        $failure['message'] = $inside['message'];

        // Give back the failure.
        return $failure;
    }

    // Say the database holds no copy, when it is empty.
    if (count($inside['tables']) === 0)
    {
        if ($allowEmpty)
        {
            return ['ok' => true, 'message' => '', 'empty' => true, 'tables' => []];
        }

        // Refuse a database that holds no copy.
        $failure['message'] = 'That database holds no copy made here, so nothing was changed.';

        // Give back the failure.
        return $failure;
    }

    // The tables this copy makes, by lower-case name.
    $ours = [strtolower(G2ML_OLD_COPY_STATE_TABLE) => G2ML_OLD_COPY_STATE_TABLE, strtolower(G2ML_OLD_COPY_RESULTS_TABLE) => G2ML_OLD_COPY_RESULTS_TABLE];

    // Add each table of the list.
    foreach ($allow as $table => $columns)
    {
        $ours[strtolower((string) $table)] = (string) $table;
    }

    // Collect the tables that this copy did not make.
    $foreign = [];

    // Note each table that is not the copier's own.
    foreach ($inside['tables'] as $lowerName => $columns)
    {
        if (!isset($ours[$lowerName]))
        {
            if (g2ml_oldSourceFitValidName($lowerName))
            {
                $foreign[] = $lowerName;
            }
            else
            {
                $foreign[] = '(a table with an unusual name)';
            }
        }
    }

    // Refuse a database that holds tables this copy did not make.
    if (count($foreign) > 0)
    {
        $failure['message'] = 'That database holds tables this copy did not make (' . implode(', ', $foreign) . '), so it was not touched.';

        // Give back the failure.
        return $failure;
    }

    // Refuse a database with no progress table.
    if (!isset($inside['tables'][strtolower(G2ML_OLD_COPY_STATE_TABLE)]))
    {
        $failure['message'] = 'That database has no progress table from this copier, so it was not touched.';

        // Give back the failure.
        return $failure;
    }

    // Read the progress of each table.
    $load = g2ml_oldCopyLoadStates($new, $tempDb);

    // Give back the failure when it could not be read.
    if ($load['ok'] !== true)
    {
        $failure['message'] = $load['message'];

        // Give back the failure.
        return $failure;
    }

    // Collect the names of the tables, as this copy spells them.
    $found = [];

    // Refuse a copied table that has no row in the progress table.
    foreach ($inside['tables'] as $lowerName => $columns)
    {
        $name = $ours[$lowerName];

        // Refuse a copied table that has no row in the progress table.
        if ($name !== G2ML_OLD_COPY_STATE_TABLE && $name !== G2ML_OLD_COPY_RESULTS_TABLE && !isset($load['states'][$name]))
        {
            $failure['message'] = 'The copied table ' . $name . ' has no row in the progress table, so that database was not touched.';

            // Give back the failure.
            return $failure;
        }

        // Note the table.
        $found[] = $name;
    }

    return ['ok' => true, 'message' => '', 'empty' => false, 'tables' => $found];
}

/**
 * Copy the history again from the start: empties the copied history and its
 * saved place, in one transaction. For when the old history has no "changed"
 * column, or the owner wants to be certain. Refused (nothing touched) unless the
 * database is a proper copier database: not the new site's, not the old one, with
 * the progress table, the history table and no foreign table in it.
 *
 * @param  mysqli               $new
 * @param  string               $tempDb
 * @param  string               $protectedDb  The new site's database name.
 * @param  string               $oldDb        The old database's name.
 * @param  array<string, mixed> $allow
 * @return array{ok: bool, message: string}
 */
function g2ml_oldCopyRestartHistory(mysqli $new, string $tempDb, string $protectedDb, string $oldDb, array $allow): array
{
    try
    {
        return g2ml_oldCopyRestartHistoryInner($new, $tempDb, $protectedDb, $oldDb, $allow);
    }
    finally
    {
        g2ml_oldCopyRestoreNewSide($new);
    }
}

/**
 * The work of g2ml_oldCopyRestartHistory(), before the new connection's own settings are put back.
 *
 * @param  mysqli               $new
 * @param  string               $tempDb
 * @param  string               $protectedDb
 * @param  string               $oldDb
 * @param  array<string, mixed> $allow
 * @return array{ok: bool, message: string}
 */
function g2ml_oldCopyRestartHistoryInner(mysqli $new, string $tempDb, string $protectedDb, string $oldDb, array $allow): array
{
    $plan = g2ml_oldCopyCheckAllowList($allow);

    // Give back the failure when the list is not usable.
    if ($plan['ok'] !== true)
    {
        return ['ok' => false, 'message' => $plan['problem']];
    }

    // Give back the failure when there is no history table.
    if ($plan['history'] === '')
    {
        return ['ok' => false, 'message' => 'There is no history table in the list, so there is nothing to copy again.'];
    }

    // Check the names of the databases.
    $guard = g2ml_oldCopyCheckTargetName($tempDb, $protectedDb, $oldDb);

    // Give back the failure when a name is not allowed.
    if ($guard !== '')
    {
        return ['ok' => false, 'message' => $guard];
    }

    // Check that the temporary database holds only this copy's tables.
    $owned = g2ml_oldCopyCheckOwned($new, $tempDb, $allow, false);

    // Give back the failure when it does not.
    if ($owned['ok'] !== true)
    {
        return ['ok' => false, 'message' => $owned['message']];
    }

    // Give back the failure when the history table was not copied.
    if (!in_array($plan['history'], $owned['tables'], true))
    {
        return ['ok' => false, 'message' => 'That database has no copied history table, so it was not touched.'];
    }

    // Set up the new connection.
    $sides = g2ml_oldCopyPrepareNewSide($new);

    // Give back the failure when it could not be set up.
    if ($sides['ok'] !== true)
    {
        return ['ok' => false, 'message' => $sides['message']];
    }

    // Empty the history table in one transaction, and save the progress as starting again.
    $outcome = g2ml_oldCopyInTransaction($new, function () use ($new, $tempDb): array
    {
        $empty = g2ml_oldCopyNewQuery($new, 'DELETE FROM ' . g2ml_oldCopyQuoteDatabase($tempDb) . '.' . g2ml_oldCopyQuote(G2ML_OLD_COPY_HISTORY_TABLE));

        // Give back the failure when the table could not be emptied.
        if ($empty['ok'] !== true)
        {
            return ['ok' => false, 'errno' => $empty['errno'], 'message' => g2ml_oldCopyErrorSentence($empty['errno'])];
        }

        return g2ml_oldCopySaveState($new, $tempDb, G2ML_OLD_COPY_HISTORY_TABLE, [
            'phase'        => 'pending',
            'rowsCopied'   => 0,
            'lastKey'      => null,
            'changedKey'   => null,
            'sourceRows'   => null,
            'changedSince' => null,
            'finishedAt'   => null,
            'note'         => null,
            'batchSize'    => G2ML_OLD_COPY_BATCH_MAX_ROWS,
        ]);
    });

    // Give back the failure when the transaction failed.
    if ($outcome['ok'] !== true)
    {
        return ['ok' => false, 'message' => (string) $outcome['message']];
    }

    return ['ok' => true, 'message' => 'The history will be copied again from the start.'];
}

/**
 * Compare the old database with the copy, table by table. Changes nothing, and
 * nothing is ever removed from the copy because a row has gone from the old
 * database: such rows are only counted. Also counts the history rows the old
 * database holds that are newer than the copy (a higher number than any copied),
 * for the verification's line "At HH:MM the old database had N rows newer than
 * the copy".
 *
 * @param  mysqli $old
 * @param  mysqli $new
 * @param  string $oldDb
 * @param  string $tempDb
 * @param  array  $allow
 * @return array{ok: bool, message: string, old_time: string, newer_than_copy: int, tables: array<string, array{old_rows: int, copy_rows: int, gone_from_old: int, not_yet_copied: int}>}
 */
function g2ml_oldCopyCompare(mysqli $old, mysqli $new, string $oldDb, string $tempDb, array $allow): array
{
    $failure = ['ok' => false, 'message' => '', 'old_time' => '', 'newer_than_copy' => 0, 'tables' => []];
    $plan    = g2ml_oldCopyCheckAllowList($allow);

    // Give back the failure when the list is not usable.
    if ($plan['ok'] !== true)
    {
        $failure['message'] = $plan['problem'];

        // Give back the failure.
        return $failure;
    }

    // Set up the old connection.
    $oldSide = g2ml_oldCopyPrepareOldSide($old);

    // Give back the failure when it could not be set up.
    if ($oldSide['ok'] !== true)
    {
        $failure['message'] = $oldSide['message'];

        // Give back the failure.
        return $failure;
    }

    // Read the old server's time.
    $time = g2ml_oldCopyOldTime($old);

    // Give back the failure when it could not be read.
    if ($time['ok'] !== true)
    {
        $failure['message'] = $time['message'];

        // Give back the failure.
        return $failure;
    }

    // Compare each table's rows in the old database with the rows copied.
    $tables = [];
    $newer  = 0;

    // Count the rows of each table in the old database.
    foreach ($allow as $table => $columns)
    {
        $table  = (string) $table;
        $oldNum = g2ml_oldCopyOldCount($old, $oldDb, $table, null, null);

        // Give back the failure when they could not be counted.
        if ($oldNum['ok'] !== true)
        {
            $failure['message'] = $oldNum['message'];

            // Give back the failure.
            return $failure;
        }

        // Count the rows copied.
        $copyNum = g2ml_oldCopyNewQuery($new, 'SELECT COUNT(*) AS `rowCount` FROM ' . g2ml_oldCopyQuoteDatabase($tempDb) . '.' . g2ml_oldCopyQuote($table));

        // Give back the failure when they could not be counted.
        if ($copyNum['ok'] !== true)
        {
            $failure['message'] = g2ml_oldCopyErrorSentence($copyNum['errno']);

            // Give back the failure.
            return $failure;
        }

        // Work out, from the two row counts only, how many rows are gone from the old database and how many are not yet copied.
        $copyRows = (int) $copyNum['rows'][0]['rowCount'];
        $oldRows  = $oldNum['count'];
        $gone     = 0;
        $missing  = 0;

        // When the copy holds more rows than the old table, the difference is counted as gone from the old database.
        if ($copyRows > $oldRows)
        {
            $gone = $copyRows - $oldRows;
        }

        // When the old table holds more rows than the copy, the difference is counted as not yet copied.
        if ($oldRows > $copyRows)
        {
            $missing = $oldRows - $copyRows;
        }

        // Keep the figures of this table.
        $tables[$table] = ['old_rows' => $oldRows, 'copy_rows' => $copyRows, 'gone_from_old' => $gone, 'not_yet_copied' => $missing];
    }

    // Look for history rows above the highest number copied.
    if ($plan['history'] !== '')
    {
        $top = g2ml_oldCopyNewQuery($new, 'SELECT MAX(`' . G2ML_OLD_COPY_HISTORY_KEY . '`) AS `topKey` FROM ' . g2ml_oldCopyQuoteDatabase($tempDb) . '.' . g2ml_oldCopyQuote($plan['history']));

        // Give back the failure when the highest number could not be read.
        if ($top['ok'] !== true)
        {
            $failure['message'] = g2ml_oldCopyErrorSentence($top['errno']);

            // Give back the failure.
            return $failure;
        }

        // Take the highest history number copied, if there is one.
        $topKey = null;

        // Take the highest history number copied, if there is one.
        if ($top['rows'][0]['topKey'] !== null)
        {
            $topKey = (string) $top['rows'][0]['topKey'];
        }

        // Count the old history rows above the highest number copied.
        $above = g2ml_oldCopyOldCount($old, $oldDb, $plan['history'], G2ML_OLD_COPY_HISTORY_KEY, $topKey);

        // Give back the failure when they could not be counted.
        if ($above['ok'] !== true)
        {
            $failure['message'] = $above['message'];

            // Give back the failure.
            return $failure;
        }

        // Keep the count.
        $newer = $above['count'];
    }

    return [
        'ok'              => true,
        'message'         => 'Compared the old database with the copy. Nothing was changed or removed.',
        'old_time'        => $time['time'],
        'newer_than_copy' => $newer,
        'tables'          => $tables,
    ];
}

/**
 * Empty the temporary database at Finish: drop the tables this copier made
 * (the copied tables and the progress table), and nothing else.
 *
 * It REFUSES, and drops nothing, unless the database is a proper copier
 * database: it is not the new site's database and not the old database (capitals
 * ignored); the progress table g2ml_copy_state is in it; it holds no table that
 * is not the progress table or an allow-listed table (any other table is named
 * and the whole database is left alone); and every copied table has a row in the
 * progress table. A database with no tables at all is fine (emptying twice is
 * harmless). The owner then deletes the temporary database in the hosting panel.
 *
 * @param  mysqli $new
 * @param  string $tempDb
 * @param  string $protectedDb  The new site's database name.
 * @param  string $oldDb        The old database's name.
 * @param  array  $allow
 * @return array{ok: bool, message: string, dropped: array<int, string>}
 */
function g2ml_oldCopyEmpty(mysqli $new, string $tempDb, string $protectedDb, string $oldDb, array $allow): array
{
    $failure = ['ok' => false, 'message' => '', 'dropped' => []];
    $plan    = g2ml_oldCopyCheckAllowList($allow);

    // Give back the failure when the list is not usable.
    if ($plan['ok'] !== true)
    {
        $failure['message'] = $plan['problem'];

        // Give back the failure.
        return $failure;
    }

    // Check the names of the databases.
    $guard = g2ml_oldCopyCheckTargetName($tempDb, $protectedDb, $oldDb);

    // Give back the failure when a name is not allowed.
    if ($guard !== '')
    {
        $failure['message'] = $guard;

        // Give back the failure.
        return $failure;
    }

    // Check that the temporary database holds only this copy's tables.
    $owned = g2ml_oldCopyCheckOwned($new, $tempDb, $allow, true);

    // Give back the failure when it does not.
    if ($owned['ok'] !== true)
    {
        $failure['message'] = $owned['message'];

        // Give back the failure.
        return $failure;
    }

    // Report that an empty temporary database needs nothing done.
    if ($owned['empty'] === true)
    {
        return ['ok' => true, 'message' => 'The temporary database is already empty. You can delete it in the hosting panel.', 'dropped' => []];
    }

    // Collect the tables dropped.
    $dropped = [];

    // The copied tables first, then the check's answers, and the progress table last, so a stop part way still leaves a database the checks recognise.
    $names = [];

    // List the copied tables first.
    foreach ($owned['tables'] as $name)
    {
        if ($name !== G2ML_OLD_COPY_STATE_TABLE && $name !== G2ML_OLD_COPY_RESULTS_TABLE)
        {
            $names[] = $name;
        }
    }

    // Then the check's answers, and the progress table last.
    $names[] = G2ML_OLD_COPY_RESULTS_TABLE;
    $names[] = G2ML_OLD_COPY_STATE_TABLE;

    // Drop each table.
    foreach ($names as $name)
    {
        $done = g2ml_oldCopyNewQuery($new, 'DROP TABLE IF EXISTS ' . g2ml_oldCopyQuoteDatabase($tempDb) . '.' . g2ml_oldCopyQuote($name));

        // Give back the failure, with what was dropped so far, when a drop failed.
        if ($done['ok'] !== true)
        {
            $failure['message'] = g2ml_oldCopyErrorSentence($done['errno']);
            $failure['dropped'] = $dropped;

            // Give back the failure.
            return $failure;
        }

        // Note the table as dropped.
        $dropped[] = $name;
    }

    return ['ok' => true, 'message' => 'The temporary database has been emptied. You can now delete it in the hosting panel.', 'dropped' => $dropped];
}
