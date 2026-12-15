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
 * Integration test — the "same result" test (piece W10, #383): an older
 * database brought up to date by the plan engine ends up the same as a fresh
 * install of today's files
 * ============================================================================
 *
 * WHY. The plan engine (web/_functions/setup/plan_engine.php) decides, for a
 * database made before the record of steps existed, which steps are already
 * there and which still have to run. It decides from the list of steps
 * (web/_sql/steps.json): each step's class and its "is it already there?"
 * check. A step in the wrong class, or a check that looks at the wrong thing,
 * would leave an upgraded database quietly different from a new one (risk 2
 * in docs/plans/2026-12-01-install-upgrade-and-updater.md). This test is the
 * defence: it makes a real older database, upgrades it, and compares it with a
 * fresh install, table by table and row by row.
 *
 * THE STARTING DATABASE. tests/fixtures/older_install_9f58807/ holds the
 * schema, stored procedure and seed files exactly as they were at commit
 * 9f58807 (4 June 2026), copied with `git archive` and not changed since.
 * That commit added the first web installer, so it is the oldest point at
 * which anybody could install the site the supported way; nothing has been
 * released, so no later version has a better claim. Being the oldest, it is
 * also the hardest case: every upgrade migration from 010 to 061 and every
 * seed added since then has to do its job. The old installer imported schema,
 * then procedures, then seeds, and never ran a migration; this test does the
 * same, with the W1 statement runner (which W1's own tests compare with the
 * command-line client).
 *
 * WHAT IS COMPARED, after the upgrade, with a fresh install made by the same
 * engine on the same server:
 *   - structure: tables (type, engine, collation, options), columns by name
 *     (type, nullable, default, extra, collation, generated expression),
 *     indexes, foreign keys with their columns, CHECK rules, triggers, views,
 *     stored routines and their bodies (comments inside a body ignored);
 *   - every row of every table (except the record's own two tables), in a
 *     "natural" form: each row is matched by its primary key, or else its
 *     first unique key, that holds no counter (an AUTO_INCREMENT number
 *     depends on the order rows were added, not on what they hold) and no
 *     column that may be NULL (many rows may share NULL in a unique key, as
 *     in tblFeatures.legacyColumn); counters are left out, and a column that
 *     points at another table's counter is replaced by that row's own key.
 *     Two rows with the same label stop the test, and the plain row counts
 *     of each table are compared as well. Each date-time column is compared
 *     only as set or NULL (a seed row carries the time it was added). The
 *     first test proves these rules on a small invented pair of databases.
 *   NOT compared: table and column COMMENTs. They are notes for people, and
 *   migrations often wrote a shorter note than the schema file; nothing reads
 *   them.
 *
 * KNOWN DIFFERENCES. A few differences are real and are not fixed here (see
 * g2ml_w10_knownDifferences() for each one and why). The test fails if any
 * OTHER difference appears, and also if a known one disappears, so the list
 * cannot go stale.
 *
 * ALSO CHECKED: the plan before anything runs (only the link-code migration
 * 044 needs a person, for maintenance mode); a few made-up rows that a
 * person might have added to the older database survive the upgrade
 * unchanged; and a second run has nothing to do.
 *
 * Throwaway databases have made-up names starting g2ml_w10_ and are dropped
 * when the run ends. Helper names start g2ml_w10_ so they cannot clash with
 * other test files. All data in this test is invented.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (W10)
 * ============================================================================
 */

declare(strict_types=1);

// $db and the connection settings ($socket, $host, $port, $user, $password)
// come from tests/run_integration.php.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

require_once dirname(__DIR__, 2) . '/web/_functions/setup/plan_engine.php';

$g2mlW10Suffix = bin2hex(random_bytes(5)); // So two runs at once never share a database.
$g2mlW10       = array(
    'older'   => 'g2ml_w10_old_' . $g2mlW10Suffix,                          // The older database, upgraded.
    'fresh'   => 'g2ml_w10_new_' . $g2mlW10Suffix,                          // A fresh install of today's files.
    'mutA'    => 'g2ml_w10_ma_' . $g2mlW10Suffix,                           // The comparison's self-test, first side.
    'mutB'    => 'g2ml_w10_mb_' . $g2mlW10Suffix,                           // The comparison's self-test, second side.
    'root'    => dirname(__DIR__, 2),                                       // The repository.
    'fixture' => dirname(__DIR__) . '/fixtures/older_install_9f58807',      // The files of the first installer.
    'admin'   => g2ml_test_connect($socket, $host, $port, '', $user, $password), // A connection with no database chosen.
);

/**
 * Open a connection to one of this file's throwaway databases, sending text
 * as utf8mb4.
 *
 * @param  string $name The database name.
 * @return mysqli
 */
function g2ml_w10_connect(string $name): mysqli
{
    global $socket, $host, $port, $user, $password;

    $connection = g2ml_test_connect($socket, $host, $port, $name, $user, $password); // Open it.

    if ($connection === null) // The server would not let us in.
    {
        throw new RuntimeException('Could not connect to the throwaway database ' . $name);
    }

    mysqli_set_charset($connection, 'utf8mb4'); // Text travels as utf8mb4, as the site sends it.

    return $connection;
}

/**
 * Drop one of this file's throwaway databases (never any other).
 *
 * @param  string $name The database name.
 * @return void
 */
function g2ml_w10_drop(string $name): void
{
    global $g2mlW10;

    if (strncmp($name, 'g2ml_w10_', 9) !== 0) // Only this file's own databases.
    {
        return;
    }

    mysqli_query($g2mlW10['admin'], 'DROP DATABASE IF EXISTS `' . $name . '`'); // Gone, if it was there.
}

/**
 * Create an empty throwaway database with the project's collation.
 *
 * @param  string $name The database name.
 * @return void
 */
function g2ml_w10_create(string $name): void
{
    global $g2mlW10;

    g2ml_w10_drop($name); // Start empty.

    // Create the empty database, and stop with a clear message if the server refuses.
    if (mysqli_query($g2mlW10['admin'], 'CREATE DATABASE `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci') === false)
    {
        throw new RuntimeException('Could not create the throwaway database ' . $name);
    }
}

// Whatever happens, the throwaway databases go when the run ends.
register_shutdown_function(function () use (&$g2mlW10): void
{
    g2ml_w10_drop($g2mlW10['older']); // The upgraded one.
    g2ml_w10_drop($g2mlW10['fresh']); // The fresh one.
    g2ml_w10_drop($g2mlW10['mutA']);  // The self-test's two.
    g2ml_w10_drop($g2mlW10['mutB']);
});

/**
 * Run a query and return every row as a list of text values (NULL as <null>).
 *
 * @param  mysqli $connection
 * @param  string $sql
 * @return array<int, array<int, string>>
 */
function g2ml_w10_rows(mysqli $connection, string $sql): array
{
    $result = mysqli_query($connection, $sql); // Ask.

    if ($result === false) // A query this file wrote failed: say which.
    {
        throw new RuntimeException('Query failed: ' . mysqli_error($connection));
    }

    $rows = array(); // The answer.

    while ($row = mysqli_fetch_row($result)) // Each row.
    {
        $line = array(); // Its values as text.

        foreach ($row as $cell) // Each value.
        {
            if ($cell === null)
            {
                $line[] = '<null>';
            }
            else
            {
                $line[] = (string) $cell;
            }
        }

        // Add this row's text values to the answer.
        $rows[] = $line;
    }

    mysqli_free_result($result); // Done with it.

    return $rows;
}

/**
 * Quote a name for SQL with backticks. Only names read from
 * information_schema or written in this file are ever passed in.
 *
 * @param  string $name
 * @return string
 */
function g2ml_w10_name(string $name): string
{
    return '`' . str_replace('`', '``', $name) . '`';
}

/**
 * Reduce a stored routine body to its words: the mysql client keeps comments
 * inside a body and the mariadb client removes them, and how the body was
 * laid out is not part of what it does.
 *
 * @param  string $body
 * @return string
 */
function g2ml_w10_bodyWords(string $body): string
{
    $pattern = '~(\'(?:[^\'\\\\]|\\\\.|\'\')*\'|"(?:[^"\\\\]|\\\\.|"")*"|`(?:[^`]|``)*`)|(--[ \t][^\n]*|\#[^\n]*|/\*.*?\*/)~s'; // A quoted text, or a comment.
    $kept    = preg_replace_callback($pattern, function (array $match): string
    {
        if (isset($match[2]) && $match[2] !== '') // A comment: replaced by a space.
        {
            return ' ';
        }

        return $match[1]; // Quoted text: kept as it is.
    }, $body);

    return (string) preg_replace('/\s+/', ' ', trim((string) $kept)); // Runs of spaces made one.
}

/**
 * Describe the structure of a database, each part as a sorted list of rows.
 * Comments are left out (see the header).
 *
 * @param  mysqli $connection
 * @param  string $name The database.
 * @return array<string, array<int, array<int, string>>>
 */
function g2ml_w10_structure(mysqli $connection, string $name): array
{
    $quoted = "'" . mysqli_real_escape_string($connection, $name) . "'"; // The database name as a value.
    $print  = array();                                                    // The answer.

    // Read each part of the structure from the server's own description tables.
    $print['tables']      = g2ml_w10_rows($connection, "SELECT `TABLE_NAME`, `TABLE_TYPE`, IFNULL(`ENGINE`, ''), IFNULL(`TABLE_COLLATION`, ''), IFNULL(`CREATE_OPTIONS`, '') FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = " . $quoted . " ORDER BY `TABLE_NAME`");
    $print['columns']     = g2ml_w10_rows($connection, "SELECT `TABLE_NAME`, `COLUMN_NAME`, `COLUMN_TYPE`, `IS_NULLABLE`, IFNULL(`COLUMN_DEFAULT`, '<null>'), `EXTRA`, IFNULL(`COLLATION_NAME`, ''), IFNULL(`GENERATION_EXPRESSION`, '') FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = " . $quoted . " ORDER BY `TABLE_NAME`, `COLUMN_NAME`");
    $print['indexes']     = g2ml_w10_rows($connection, "SELECT `TABLE_NAME`, `INDEX_NAME`, `SEQ_IN_INDEX`, IFNULL(`COLUMN_NAME`, ''), `NON_UNIQUE`, `INDEX_TYPE`, IFNULL(`SUB_PART`, '') FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = " . $quoted . " ORDER BY `TABLE_NAME`, `INDEX_NAME`, `SEQ_IN_INDEX`");
    $print['foreignKeys'] = g2ml_w10_rows($connection, "SELECT `r`.`TABLE_NAME`, `r`.`CONSTRAINT_NAME`, `r`.`REFERENCED_TABLE_NAME`, `r`.`UPDATE_RULE`, `r`.`DELETE_RULE`, (SELECT GROUP_CONCAT(CONCAT(`k`.`COLUMN_NAME`, '>', `k`.`REFERENCED_COLUMN_NAME`) ORDER BY `k`.`ORDINAL_POSITION`) FROM `information_schema`.`KEY_COLUMN_USAGE` `k` WHERE `k`.`CONSTRAINT_SCHEMA` = `r`.`CONSTRAINT_SCHEMA` AND `k`.`CONSTRAINT_NAME` = `r`.`CONSTRAINT_NAME` AND `k`.`TABLE_NAME` = `r`.`TABLE_NAME`) FROM `information_schema`.`REFERENTIAL_CONSTRAINTS` `r` WHERE `r`.`CONSTRAINT_SCHEMA` = " . $quoted . " ORDER BY `r`.`TABLE_NAME`, `r`.`CONSTRAINT_NAME`");
    $print['checks']      = g2ml_w10_rows($connection, "SELECT `CONSTRAINT_NAME`, `CHECK_CLAUSE` FROM `information_schema`.`CHECK_CONSTRAINTS` WHERE `CONSTRAINT_SCHEMA` = " . $quoted . " ORDER BY `CONSTRAINT_NAME`, `CHECK_CLAUSE`");
    $print['triggers']    = g2ml_w10_rows($connection, "SELECT `TRIGGER_NAME`, `EVENT_OBJECT_TABLE`, `ACTION_TIMING`, `EVENT_MANIPULATION` FROM `information_schema`.`TRIGGERS` WHERE `TRIGGER_SCHEMA` = " . $quoted . " ORDER BY `TRIGGER_NAME`");
    $print['views']       = g2ml_w10_rows($connection, "SELECT `TABLE_NAME`, `VIEW_DEFINITION` FROM `information_schema`.`VIEWS` WHERE `TABLE_SCHEMA` = " . $quoted . " ORDER BY `TABLE_NAME`");
    $print['routines']    = g2ml_w10_rows($connection, "SELECT `ROUTINE_NAME`, `ROUTINE_TYPE` FROM `information_schema`.`ROUTINES` WHERE `ROUTINE_SCHEMA` = " . $quoted . " ORDER BY `ROUTINE_NAME`");
    $bodies               = g2ml_w10_rows($connection, "SELECT `ROUTINE_NAME`, IFNULL(`ROUTINE_DEFINITION`, '') FROM `information_schema`.`ROUTINES` WHERE `ROUTINE_SCHEMA` = " . $quoted . " ORDER BY `ROUTINE_NAME`");

    // A view's text names its own database, which differs between the two.
    foreach ($print['views'] as $key => $row)
    {
        $print['views'][$key][1] = str_replace(g2ml_w10_name($name) . '.', '', $row[1]);
    }

    // Each routine body by its words.
    $print['routineBodies'] = array();

    // Reduce each routine body to its words, so layout and comments do not count.
    foreach ($bodies as $row)
    {
        $print['routineBodies'][] = array($row[0], g2ml_w10_bodyWords($row[1]));
    }

    return $print;
}

/**
 * Say whether a column can never hold NULL: declared NOT NULL, or a generated
 * column whose expression is a COALESCE or IFNULL (as settingScopeRefKey and
 * effectiveFromKey are), which the server may still report as nullable.
 *
 * @param  array{nullable: bool, expression: string} $info
 * @return bool
 */
function g2ml_w10_neverNull(array $info): bool
{
    if ($info['nullable'] === false) // Declared NOT NULL.
    {
        return true;
    }

    return preg_match('/^\s*(coalesce|ifnull)\s*\(/i', $info['expression']) === 1; // A generated column that always gives a value.
}

/**
 * Choose each table's natural key: the primary key, or else the first unique
 * key in name order, that has no counter in it and no column that can hold
 * NULL. A unique key on a nullable column lets any number of rows share NULL
 * (tblFeatures.legacyColumn is such a key), so it cannot tell rows apart.
 *
 * @param  mysqli $connection
 * @param  string $name     The database.
 * @param  array<string, string> $counters Table => its counter column.
 * @return array<string, array<int, string>> Table => its key columns.
 */
function g2ml_w10_naturalKeys(mysqli $connection, string $name, array $counters): array
{
    $quoted = "'" . mysqli_real_escape_string($connection, $name) . "'"; // The database name as a value.
    $info   = array();                                                    // Table => column => what it can hold.

    // Note for each column whether it can hold NULL and how it is generated.
    foreach (g2ml_w10_rows($connection, "SELECT `TABLE_NAME`, `COLUMN_NAME`, `IS_NULLABLE`, IFNULL(`GENERATION_EXPRESSION`, '') FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = " . $quoted) as $row)
    {
        $info[$row[0]][$row[1]] = array('nullable' => ($row[2] === 'YES'), 'expression' => $row[3]);
    }

    $keys = array(); // The answer.

    foreach (g2ml_w10_rows($connection, "SELECT `TABLE_NAME`, `INDEX_NAME`, GROUP_CONCAT(`COLUMN_NAME` ORDER BY `SEQ_IN_INDEX` SEPARATOR ',') FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = " . $quoted . " AND `NON_UNIQUE` = 0 GROUP BY `TABLE_NAME`, `INDEX_NAME` ORDER BY `TABLE_NAME`, `INDEX_NAME` = 'PRIMARY' DESC, `INDEX_NAME`") as $row)
    {
        if (isset($keys[$row[0]])) // This table's key is already chosen.
        {
            continue;
        }

        $columns = explode(',', $row[2]); // The key's columns.

        if (isset($counters[$row[0]]) && in_array($counters[$row[0]], $columns, true)) // A key on a counter says nothing about the row.
        {
            continue;
        }

        $usable = true; // Until a column that can hold NULL is found.

        // A key is usable only if every one of its columns can never be NULL.
        foreach ($columns as $column)
        {
            if (!isset($info[$row[0]][$column]) || g2ml_w10_neverNull($info[$row[0]][$column]) === false)
            {
                $usable = false;
            }
        }

        // Keep the first usable key for this table.
        if ($usable === true)
        {
            $keys[$row[0]] = $columns;
        }
    }

    return $keys;
}

/**
 * Every row of every table (except the record's own two), in natural form:
 * matched by its natural key (g2ml_w10_naturalKeys()), counters left out, a
 * reference to another table's counter replaced by that row's own key,
 * generated columns left out, and each date-time column reduced to whether it
 * is set (a seed row carries the time it was added, but NULL or not matters).
 * Two rows with the same label stop the comparison with an exception: they
 * would otherwise hide each other.
 *
 * @param  mysqli $connection
 * @param  string $name       The database.
 * @param  array<string, array<int, string>> $forceKeys Table => key columns to use instead (only for the self-test).
 * @return array<string, array{key: array<int, string>, columns: array<int, string>, count: int, rows: array<string, array<string, ?string>>}>
 */
function g2ml_w10_naturalRows(mysqli $connection, string $name, array $forceKeys = array()): array
{
    $quoted   = "'" . mysqli_real_escape_string($connection, $name) . "'"; // The database name as a value.
    $counters = array();                                                    // Table => its counter column.

    // Find the counter (automatic number) column of each table.
    foreach (g2ml_w10_rows($connection, "SELECT `TABLE_NAME`, `COLUMN_NAME` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = " . $quoted . " AND `EXTRA` LIKE '%auto_increment%'") as $row)
    {
        $counters[$row[0]] = $row[1];
    }

    $keys = g2ml_w10_naturalKeys($connection, $name, $counters); // Table => its key columns.

    foreach ($forceKeys as $table => $columns) // The self-test's choice.
    {
        $keys[$table] = $columns;
    }

    // What each counter value stands for: "table:natural key".
    $meanings = array(); // Table => counter value => meaning.

    foreach ($counters as $table => $counter)
    {
        if (!isset($keys[$table])) // No natural key: the counter cannot be translated.
        {
            continue;
        }

        $parts = array(); // The key columns, as text.

        // Write each key column as text, with NULL made visible.
        foreach ($keys[$table] as $column)
        {
            $parts[] = "IFNULL(" . g2ml_w10_name($column) . ", '<null>')";
        }

        $meanings[$table] = array();
        $seen             = array(); // Meaning => true, to catch two rows with one meaning.

        // Read every row's counter value with its natural key, to say what each number stands for.
        foreach (g2ml_w10_rows($connection, 'SELECT ' . g2ml_w10_name($counter) . ', CONCAT_WS(CHAR(31), ' . implode(', ', $parts) . ') FROM ' . g2ml_w10_name($name) . '.' . g2ml_w10_name($table)) as $row)
        {
            $meaning = $table . ':' . $row[1];

            if (isset($seen[$meaning])) // Two rows would be translated to the same thing.
            {
                throw new RuntimeException('Two rows of ' . $table . ' share the natural key "' . $row[1] . '", so its numbers cannot be translated.');
            }

            // Remember this meaning, and what the counter value stands for.
            $seen[$meaning]             = true;
            $meanings[$table][$row[0]] = $meaning;
        }
    }

    // The columns that point at another table's counter.
    $pointers = array(); // Table => column => the table it points at.

    // Find the columns that point at another table's counter.
    foreach (g2ml_w10_rows($connection, "SELECT `TABLE_NAME`, `COLUMN_NAME`, `REFERENCED_TABLE_NAME`, `REFERENCED_COLUMN_NAME` FROM `information_schema`.`KEY_COLUMN_USAGE` WHERE `TABLE_SCHEMA` = " . $quoted . " AND `REFERENCED_TABLE_NAME` IS NOT NULL") as $row)
    {
        if (isset($counters[$row[2]]) && $counters[$row[2]] === $row[3])
        {
            $pointers[$row[0]][$row[1]] = $row[2];
        }
    }

    $answer = array(); // Table => its rows.

    foreach (g2ml_w10_rows($connection, "SELECT `TABLE_NAME` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = " . $quoted . " AND `TABLE_TYPE` = 'BASE TABLE' AND `TABLE_NAME` NOT IN ('tblUpgradeLedger', 'tblUpgradeRuns') ORDER BY `TABLE_NAME`") as $tableRow)
    {
        $table     = $tableRow[0];
        $columns   = array(); // The columns compared.
        $dateTimes = array(); // Column => true for date-time columns (compared as set or not).

        foreach (g2ml_w10_rows($connection, "SELECT `COLUMN_NAME`, `DATA_TYPE` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = " . $quoted . " AND `TABLE_NAME` = '" . mysqli_real_escape_string($connection, $table) . "' AND `EXTRA` NOT LIKE '%GENERATED%' ORDER BY `COLUMN_NAME`") as $columnRow)
        {
            if (isset($counters[$table]) && $counters[$table] === $columnRow[0]) // The counter itself.
            {
                continue;
            }

            // Remember which columns hold dates or times.
            if (in_array($columnRow[1], array('timestamp', 'datetime', 'date', 'time'), true))
            {
                $dateTimes[$columnRow[0]] = true;
            }

            // Compare this column.
            $columns[] = $columnRow[0];
        }

        $key = array(); // This table's natural key (maybe none).

        // Use the table's natural key when it has one.
        if (isset($keys[$table]))
        {
            $key = $keys[$table];
        }

        // Read every row of the table.
        $result = mysqli_query($connection, 'SELECT * FROM ' . g2ml_w10_name($name) . '.' . g2ml_w10_name($table));

        // A failed read must stop the comparison with a clear message.
        if ($result === false)
        {
            throw new RuntimeException('Could not read ' . $table . ': ' . mysqli_error($connection));
        }

        $rows   = array(); // Natural key => row.
        $number = 0;       // For a table with no natural key.
        $count  = 0;       // Rows read.

        while ($raw = mysqli_fetch_assoc($result)) // Each row.
        {
            $count = $count + 1;
            $row   = array(); // Its compared values.

            // Reduce each compared value to its natural form.
            foreach ($columns as $column)
            {
                $value = $raw[$column];

                if ($value !== null && isset($dateTimes[$column])) // A time: only whether it is set.
                {
                    $value = '<set>';
                }
                elseif ($value !== null && isset($pointers[$table][$column]) && isset($meanings[$pointers[$table][$column]][$value])) // A counter elsewhere: use what it stands for.
                {
                    $value = $meanings[$pointers[$table][$column]][$value];
                }

                // Keep the reduced value.
                $row[$column] = $value;
            }

            if (count($key) === 0) // No natural key: the whole row is its key.
            {
                $label = 'row:' . md5(serialize($row));

                if (isset($rows[$label])) // The same row twice: both are kept.
                {
                    $number = $number + 1;
                    $label  = $label . ':' . $number;
                }
            }
            else
            {
                $parts = array(); // The key's values.

                foreach ($key as $column)
                {
                    if ($raw[$column] === null)
                    {
                        $parts[] = '<null>';
                    }
                    elseif (isset($pointers[$table][$column]) && isset($meanings[$pointers[$table][$column]][$raw[$column]])) // A counter elsewhere: what it stands for.
                    {
                        $parts[] = $meanings[$pointers[$table][$column]][$raw[$column]];
                    }
                    else
                    {
                        $parts[] = (string) $raw[$column];
                    }
                }

                // The row's label is its key values joined together.
                $label = implode('|', $parts);

                if (isset($rows[$label])) // Two rows would hide each other.
                {
                    throw new RuntimeException('Two rows of ' . $table . ' share the natural key "' . $label . '" (' . implode(', ', $key) . '), so they cannot be compared one by one.');
                }
            }

            // Store the row under its label.
            $rows[$label] = $row;
        }

        mysqli_free_result($result);
        ksort($rows); // In a fixed order.

        // Record the table's key, columns, row count and rows.
        $answer[$table] = array('key' => $key, 'columns' => $columns, 'count' => $count, 'rows' => $rows);
    }

    return $answer;
}

/**
 * Every difference between a fresh install and an upgraded database, one
 * plain sentence each, sorted.
 *
 * @param  mysqli $fresh
 * @param  string $freshName
 * @param  mysqli $older
 * @param  string $olderName
 * @return array<int, string>
 */
function g2ml_w10_differences(mysqli $fresh, string $freshName, mysqli $older, string $olderName): array
{
    $found = array(); // The sentences.

    // Structure, part by part.
    $freshPrint = g2ml_w10_structure($fresh, $freshName);
    $olderPrint = g2ml_w10_structure($older, $olderName);
    $compare    = function ($left, $right): int
    {
        return strcmp(serialize($left), serialize($right));
    };

    // A routine on only one side is reported once (under "routines"), so only bodies on both sides are compared.
    $olderBodies = array(); // Routine => its words, in the upgraded database.

    // Collect the routine bodies of the upgraded database by routine name.
    foreach ($olderPrint['routineBodies'] as $row)
    {
        $olderBodies[$row[0]] = $row[1];
    }

    // Report each routine whose words differ between the two sides.
    foreach ($freshPrint['routineBodies'] as $row)
    {
        if (isset($olderBodies[$row[0]]) && $olderBodies[$row[0]] !== $row[1])
        {
            $found[] = 'routine body differs: ' . $row[0];
        }
    }

    // The routine bodies are done with, so leave them out of the part-by-part comparison.
    unset($freshPrint['routineBodies'], $olderPrint['routineBodies']);

    // Report each structure row found on only one side.
    foreach ($freshPrint as $part => $rows)
    {
        foreach (array_udiff($rows, $olderPrint[$part], $compare) as $row)
        {
            $found[] = $part . ' only in the fresh install: ' . implode(' | ', $row);
        }

        // Report each structure row found only in the upgraded database.
        foreach (array_udiff($olderPrint[$part], $rows, $compare) as $row)
        {
            $found[] = $part . ' only in the upgraded database: ' . implode(' | ', $row);
        }
    }

    // Rows, table by table.
    $freshRows = g2ml_w10_naturalRows($fresh, $freshName);
    $olderRows = g2ml_w10_naturalRows($older, $olderName);

    foreach ($freshRows as $table => $freshTable)
    {
        if (!isset($olderRows[$table])) // Already reported as a missing table.
        {
            continue;
        }

        // Take this table's rows from the upgraded database.
        $olderTable = $olderRows[$table];

        if ($freshTable['count'] !== $olderTable['count']) // A plain count, whatever the keys say.
        {
            $found[] = 'row count differs: ' . $table . ' ' . $freshTable['count'] . ' in the fresh install, ' . $olderTable['count'] . ' in the upgraded database';
        }

        if (count($freshTable['rows']) !== $freshTable['count'] || count($olderTable['rows']) !== $olderTable['count']) // Every row must have its own label.
        {
            $found[] = 'rows not told apart: ' . $table;
        }

        // Report rows found only in the fresh install.
        foreach (array_keys(array_diff_key($freshTable['rows'], $olderTable['rows'])) as $label)
        {
            $found[] = 'row only in the fresh install: ' . $table . ' ' . $label;
        }

        // Report rows found only in the upgraded database.
        foreach (array_keys(array_diff_key($olderTable['rows'], $freshTable['rows'])) as $label)
        {
            $found[] = 'row only in the upgraded database: ' . $table . ' ' . $label;
        }

        $changed = array(); // Column => the rows it differs in.

        foreach ($freshTable['rows'] as $label => $row)
        {
            if (!isset($olderTable['rows'][$label])) // Reported above.
            {
                continue;
            }

            // Note each column whose value differs, and in which row.
            foreach ($row as $column => $value)
            {
                if (array_key_exists($column, $olderTable['rows'][$label]) && $olderTable['rows'][$label][$column] !== $value)
                {
                    $changed[$column][] = $label;
                }
            }
        }

        // Report each differing column once, listing its rows.
        foreach ($changed as $column => $labels)
        {
            sort($labels);
            $found[] = 'value differs: ' . $table . '.' . $column . ' in ' . implode(', ', $labels);
        }
    }

    // Sort the sentences so they come out in the same order each time.
    sort($found);

    return $found;
}

/**
 * The differences that are real, are reported, and are deliberately not fixed
 * by W10. Each would need a new SQL file or a decision, not a small fix. The
 * test fails if one of them disappears, so this list is removed from as soon
 * as one is fixed.
 *
 * @return array<int, string>
 */
function g2ml_w10_knownDifferences(): array
{
    $known = array(
        // The procedure sp_logActivity was deleted from the repository in July
        // 2026 (#126) because nothing called it. No migration drops it, so an
        // older database keeps a dead procedure. Harmless; dropping it needs a
        // new migration.
        'routines only in the upgraded database: sp_logActivity | PROCEDURE',
        // The setting linkspage.adult_domains was added to seed 003 in place
        // (#50). Seed 003 is for fresh installs only (its ON DUPLICATE KEY
        // UPDATE would reset every setting), so an older database never gets
        // the row. The code falls back to its built-in list of domains, but
        // the staff settings screen cannot show or change it there.
        'row only in the fresh install: tblSettings linkspage.adult_domains|Default|',
        // The unused setting analytics.geoip_enabled was removed from seed 003
        // in place. Nothing removes the row from an older database. Harmless.
        'row only in the upgraded database: tblSettings analytics.geoip_enabled|Default|',
        // The five LinksPage templates were improved in seed 004 in place
        // (accessibility, #287: <main>, the avatar's own alt text). The
        // check for seed 004 proves the templates exist, not which version
        // they are (it says so), so an older database keeps the old HTML and
        // CSS. Running 004 again would overwrite a template edited by hand,
        // which is a decision for the owner.
        'value differs: tblLinksPageTemplates.templateCSS in bold, default, minimal, modern, professional',
        'value differs: tblLinksPageTemplates.templateHTML in bold, default, minimal, modern, professional',
    );

    // Sort the known differences so they can be compared with the found ones.
    sort($known);

    return $known;
}

/**
 * Run the engine until it stops for good, carrying the run lock and any
 * resume from each answer to the next call, as the wizard will. Checks that
 * no call prints anything.
 *
 * @param  string               $name    The database.
 * @param  string               $mode    'fresh' or 'upgrade'.
 * @param  array<string, mixed> $options Options for every call.
 * @return array<string, mixed>          The last answer.
 */
function g2ml_w10_runAll(string $name, string $mode, array $options): array
{
    global $g2mlW10;

    $connection = g2ml_w10_connect($name); // One connection for the whole run.
    $carry      = array();                 // What the last answer handed on.
    $answer     = array();                 // The last answer.

    for ($call = 1; $call <= 400; $call = $call + 1) // Never for ever.
    {
        ob_start();
        $answer  = g2ml_planRun($connection, $g2mlW10['root'], $mode, $carry + $options);
        $printed = ob_get_clean();

        // The engine must print nothing at all.
        assert_same('', $printed, 'the engine printed something');

        if ($answer['status'] === 'phase-done') // Before-code done: the next call starts the next phase.
        {
            $carry = array();
            continue;
        }

        if ($answer['status'] !== 'paused') // Finished, or stopped for good.
        {
            break;
        }

        $carry = array('runID' => $answer['runID'], 'runToken' => $answer['runToken']); // Carry on the same run.

        if ($answer['progress'] !== null) // A file was cut part way.
        {
            $carry['resume'] = $answer['progress'];
        }
    }

    // Close the connection now the run has ended.
    mysqli_close($connection);

    return $answer;
}

/**
 * The blocking steps that need a person, by step ID, sorted.
 *
 * @param  array<string, mixed> $plan
 * @return array<int, string>
 */
function g2ml_w10_blocking(array $plan): array
{
    $blocking = array();

    // Collect the steps that need a person and block the run.
    foreach ($plan['summary']['needsPerson'] as $entry)
    {
        if ($entry['blocking'] === true)
        {
            $blocking[] = $entry['stepID'];
        }
    }

    // Sort the step IDs.
    sort($blocking);

    return $blocking;
}

// ----------------------------------------------------------------------------
// The tests
// ----------------------------------------------------------------------------

/**
 * Make one side of the comparison's self-test: a small invented copy of the
 * tblFeatures shape (a counter, a unique key on a column that may be NULL that
 * sorts BEFORE the real one, and a unique slug), a table that points at its
 * counter, and a table with no key at all.
 *
 * @param  string             $name     The database.
 * @param  array<int, string> $order    The feature slugs, in the order they are added (so the counters differ).
 * @param  int                $logRows  How many identical rows the keyless table gets.
 * @param  bool               $timeSet  Whether the date-time of feature "a" is set.
 * @return void
 */
function g2ml_w10_makeSelfTest(string $name, array $order, int $logRows, bool $timeSet): void
{
    g2ml_w10_create($name);
    $connection = g2ml_w10_connect($name);
    $statements = array(
        "CREATE TABLE `tblW10Feature` (`featureUID` INT UNSIGNED NOT NULL AUTO_INCREMENT, `legacyColumn` VARCHAR(50) NULL, `featureSlug` VARCHAR(50) NOT NULL, `label` VARCHAR(50) NOT NULL, `reviewedAt` DATETIME NULL, PRIMARY KEY (`featureUID`), UNIQUE KEY `UQ_a_legacy` (`legacyColumn`), UNIQUE KEY `UQ_slug` (`featureSlug`)) ENGINE=InnoDB",
        "CREATE TABLE `tblW10Grant` (`tierID` VARCHAR(20) NOT NULL, `featureUID` INT UNSIGNED NOT NULL, PRIMARY KEY (`tierID`, `featureUID`), CONSTRAINT `FK_w10_grant` FOREIGN KEY (`featureUID`) REFERENCES `tblW10Feature` (`featureUID`)) ENGINE=InnoDB",
        "CREATE TABLE `tblW10Log` (`note` VARCHAR(20) NOT NULL) ENGINE=InnoDB",
    );

    // Create each of the three small tables.
    foreach ($statements as $sql)
    {
        assert_true(mysqli_query($connection, $sql), 'self-test table: ' . mysqli_error($connection));
    }

    foreach ($order as $slug) // Every legacyColumn is NULL, as for most real features.
    {
        $time = 'NULL';

        // Feature "a" gets a set time only when asked.
        if ($slug === 'a' && $timeSet === true)
        {
            $time = "'2026-01-01 00:00:00'";
        }

        // Add the feature with its time.
        assert_true(mysqli_query($connection, "INSERT INTO `tblW10Feature` (`legacyColumn`, `featureSlug`, `label`, `reviewedAt`) VALUES (NULL, '" . $slug . "', 'Feature " . $slug . "', " . $time . ")"), mysqli_error($connection));
    }

    // The free tier gets feature "b", by whatever number "b" has here.
    assert_true(mysqli_query($connection, "INSERT INTO `tblW10Grant` (`tierID`, `featureUID`) SELECT 'free', `featureUID` FROM `tblW10Feature` WHERE `featureSlug` = 'b'"), mysqli_error($connection));

    // Add the asked-for number of identical rows to the table with no key.
    for ($row = 0; $row < $logRows; $row = $row + 1)
    {
        assert_true(mysqli_query($connection, "INSERT INTO `tblW10Log` (`note`) VALUES ('same')"), mysqli_error($connection));
    }

    // Close the connection.
    mysqli_close($connection);
}

// Check that the comparison skips a key that may be NULL, refuses rows it cannot tell apart, and sees counts and unset times.
test('same result (W10): the comparison skips a unique key that may be NULL, refuses rows it cannot tell apart, and sees counts and NULL times', function (): void
{
    global $g2mlW10;

    // Two sides that hold the same things, added in a different order (so the counters differ).
    g2ml_w10_makeSelfTest($g2mlW10['mutA'], array('a', 'b', 'c'), 1, true);
    g2ml_w10_makeSelfTest($g2mlW10['mutB'], array('c', 'a', 'b'), 1, true);
    $sideA = g2ml_w10_connect($g2mlW10['mutA']);
    $sideB = g2ml_w10_connect($g2mlW10['mutB']);

    // The key that may be NULL sorts first but is not used; the slug is.
    $rows = g2ml_w10_naturalRows($sideA, $g2mlW10['mutA']);
    assert_same(array('featureSlug'), $rows['tblW10Feature']['key'], 'a unique key on a column that may be NULL cannot tell rows apart');
    assert_same(array('a', 'b', 'c'), array_keys($rows['tblW10Feature']['rows']), 'every feature has its own label');
    assert_same(array('free|tblW10Feature:b'), array_keys($rows['tblW10Grant']['rows']), 'the grant points at "b" by its slug, not its number');
    assert_same('<set>', $rows['tblW10Feature']['rows']['a']['reviewedAt'], 'a date-time is compared as set or not');
    assert_same(null, $rows['tblW10Feature']['rows']['b']['reviewedAt']);
    assert_same(array(), g2ml_w10_differences($sideA, $g2mlW10['mutA'], $sideB, $g2mlW10['mutB']), 'the same things in a different order are the same');

    // MUTATION: matching by the NULL-able key (the old choice) puts three rows under one label, and is refused.
    assert_throws(function () use ($sideA, $g2mlW10): void
    {
        g2ml_w10_naturalRows($sideA, $g2mlW10['mutA'], array('tblW10Feature' => array('legacyColumn')));
    }, RuntimeException::class, 'rows that share a label must stop the comparison');

    // MUTATION: an extra copy of a row in a table with no key, and a time that is NULL on one side.
    g2ml_w10_makeSelfTest($g2mlW10['mutB'], array('c', 'a', 'b'), 2, false);
    $sideB = g2ml_w10_connect($g2mlW10['mutB']);
    $found = g2ml_w10_differences($sideA, $g2mlW10['mutA'], $sideB, $g2mlW10['mutB']);
    assert_true(in_array('row count differs: tblW10Log 1 in the fresh install, 2 in the upgraded database', $found, true), 'a row count that differs is reported: ' . implode(' || ', $found));
    assert_true(in_array('value differs: tblW10Feature.reviewedAt in a', $found, true), 'a time set on one side and NULL on the other is reported: ' . implode(' || ', $found));

    // MUTATION: the grant points at a different feature.
    mysqli_query($sideB, "UPDATE `tblW10Grant` SET `featureUID` = (SELECT `featureUID` FROM `tblW10Feature` WHERE `featureSlug` = 'c')");
    $found = g2ml_w10_differences($sideA, $g2mlW10['mutA'], $sideB, $g2mlW10['mutB']);
    assert_true(in_array('row only in the fresh install: tblW10Grant free|tblW10Feature:b', $found, true), 'a pointer to another feature is reported: ' . implode(' || ', $found));
});

// Check that the older database is built from the first installer's files, as that installer built it.
test('same result (W10): the older database is made from the first installer\'s files, as that installer made it', function (): void
{
    global $g2mlW10;

    assert_true(is_dir($g2mlW10['fixture'] . '/schema'), 'the older files are missing from tests/fixtures');
    g2ml_w10_create($g2mlW10['older']);
    $older = g2ml_w10_connect($g2mlW10['older']);
    $count = 0; // Files run.

    // Schema, then procedures, then seeds, each folder in name order: the old installer's order.
    foreach (array('schema', 'procedures', 'seeds') as $folder)
    {
        $files = glob($g2mlW10['fixture'] . '/' . $folder . '/*.sql');
        sort($files);

        // Run each file of the folder, which must finish.
        foreach ($files as $file)
        {
            $read = g2ml_sqlReadFile($file);
            assert_true($read['ok'], basename($file) . ': ' . $read['error']);
            $ran = g2ml_sqlRunStatements($older, $read['statements']);
            assert_true($ran['finished'], $folder . '/' . basename($file) . ' did not run to its end');
            $count = $count + 1;
        }
    }

    // The right number of files must have run, and the two later tables must not exist yet.
    assert_same(31, $count, 'the first installer had 15 schema files, 3 procedures and 13 seeds');
    assert_same('0', g2ml_w10_rows($older, "SELECT COUNT(*) FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblOrgInvitations' AND `COLUMN_NAME` = 'pendingKey'")[0][0], 'it really is older: migration 010 has not happened');
    assert_same('0', g2ml_w10_rows($older, "SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblFeatures'")[0][0], 'it really is older: the pricing tables (020) are not there');

    // Rows a person might have added while using the older site (all invented).
    mysqli_query($older, "INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `role`) VALUES ('[default]', 'w10person', 'w10-person@example.invalid', 'invented-not-a-real-hash', 'User')");
    $userUID = (int) mysqli_insert_id($older);
    assert_true($userUID > 0, 'the made-up person was added: ' . mysqli_error($older));
    assert_true(mysqli_query($older, "INSERT INTO `tblShortURLs` (`orgHandle`, `shortCode`, `destinationURL`, `createdByUserUID`, `title`) VALUES ('[default]', 'w10code', 'https://example.invalid/w10-page', " . $userUID . ", 'Made up for W10')"), 'the made-up link was added: ' . mysqli_error($older));
    assert_true(mysqli_query($older, "INSERT INTO `tblOrgInvitations` (`orgHandle`, `email`, `invitationToken`, `invitedByUserUID`, `expiresAt`) VALUES ('[default]', 'w10-invitee@example.invalid', 'w10-invented-token', " . $userUID . ", '2030-01-01 00:00:00')"), 'the made-up invitation was added: ' . mysqli_error($older));
});

// Check that the plan for the older database runs each missing step and asks a person only about pausing link-making.
test('same result (W10): the plan for the older database runs every missing step and asks a person only to pause link-making for 044', function (): void
{
    global $g2mlW10;

    // Open the older database and read its state, which must be one that can be adopted for an upgrade.
    $older = g2ml_w10_connect($g2mlW10['older']);
    $state = g2ml_planDetectState($older, $g2mlW10['root']);
    assert_same('adoptable', $state['state'], $state['message']);
    assert_same('upgrade', $state['suggestedMode']);

    // Build the upgrade plan, in which only the 044 steps may need a person.
    $plan = g2ml_planBuild($older, $g2mlW10['root'], 'upgrade');
    assert_true($plan['ok'], $plan['message']);
    assert_same(array('migration:044_shared_g2my_codes', 'migration:044_shared_g2my_codes:again-after-code'), g2ml_w10_blocking($plan), 'only 044 may need a person, and only for maintenance mode');

    $byID = array(); // The plan, by step.

    // Index the plan's steps by their ID.
    foreach ($plan['items'] as $item)
    {
        $byID[$item['stepID']] = $item;
    }

    // 010 keeps its key's name, so its check must look inside the key (found by this test).
    assert_same('run', $byID['migration:010_org_invite_pending_key']['action'], $byID['migration:010_org_invite_pending_key']['reason']);
    assert_same('not-applied', $byID['migration:010_org_invite_pending_key']['probeResult']);
    // Seed 010 grew in place, so it runs again (found by this test).
    assert_same('run', $byID['seed:010_phase6_translations']['action'], $byID['seed:010_phase6_translations']['reason']);
    // What the first installer already made is adopted, not run again.
    assert_same('adopt', $byID['migration:009_cuercode_qr_integration']['action'], $byID['migration:009_cuercode_qr_integration']['reason']);
    assert_same('adopt', $byID['seed:013_cuercode_settings']['action'], $byID['seed:013_cuercode_settings']['reason']);

    // With maintenance mode confirmed nothing blocks.
    $confirmed = g2ml_planBuild($older, $g2mlW10['root'], 'upgrade', array('maintenanceConfirmed' => true));
    assert_true($confirmed['ok'], $confirmed['message']);
    assert_same(array(), g2ml_w10_blocking($confirmed));
});

// Check that the upgraded database matches a fresh install, apart from the known differences.
test('same result (W10): the upgraded older database is the same as a fresh install, apart from the known differences', function (): void
{
    global $g2mlW10;

    // Upgrade the older database: both phases, link-making paused.
    $upgrade = g2ml_w10_runAll($g2mlW10['older'], 'upgrade', array('budgetSeconds' => 60, 'maintenanceConfirmed' => true));
    assert_same('finished', $upgrade['status'], 'the upgrade ended with: ' . $upgrade['status'] . ' ' . $upgrade['message']);

    // A fresh install of today's files, on the same server.
    g2ml_w10_create($g2mlW10['fresh']);
    $install = g2ml_w10_runAll($g2mlW10['fresh'], 'fresh', array('budgetSeconds' => 60));
    assert_same('finished', $install['status'], 'the install ended with: ' . $install['status'] . ' ' . $install['message']);

    // Open both databases.
    $older = g2ml_w10_connect($g2mlW10['older']);
    $fresh = g2ml_w10_connect($g2mlW10['fresh']);

    // The made-up rows came through unchanged, and 010 and 044 did their work on them.
    $person = g2ml_w10_rows($older, "SELECT `orgHandle`, `email`, `passwordHash`, `role` FROM `tblUsers` WHERE `username` = 'w10person'");
    assert_same(array(array('[default]', 'w10-person@example.invalid', 'invented-not-a-real-hash', 'User')), $person, 'the person is unchanged: ' . json_encode($person));
    $link = g2ml_w10_rows($older, "SELECT `destinationURL`, `title`, `isActive`, IFNULL(`sharedShortCode`, '<null>') FROM `tblShortURLs` WHERE `shortCode` = 'w10code'");
    assert_same(array(array('https://example.invalid/w10-page', 'Made up for W10', '1', 'w10code')), $link, 'the link is unchanged and has its shared code (044)');
    $invite = g2ml_w10_rows($older, "SELECT `status`, `invitationToken`, `pendingKey` FROM `tblOrgInvitations` WHERE `email` = 'w10-invitee@example.invalid'");
    assert_same(array(array('pending', 'w10-invented-token', "[default]\nw10-invitee@example.invalid")), $invite, 'the invitation is unchanged and has its pending key (010)');

    // Remove them again, so what is left can be compared with the fresh install.
    mysqli_query($older, "DELETE FROM `tblOrgInvitations` WHERE `email` = 'w10-invitee@example.invalid'");
    mysqli_query($older, "DELETE FROM `tblShortURLs` WHERE `shortCode` = 'w10code'");
    mysqli_query($older, "DELETE FROM `tblUsers` WHERE `username` = 'w10person'");
    assert_same('0', g2ml_w10_rows($older, "SELECT COUNT(*) FROM `tblUsers` WHERE `username` = 'w10person'")[0][0], 'the made-up person was removed');

    // The comparison itself.
    $found = g2ml_w10_differences($fresh, $g2mlW10['fresh'], $older, $g2mlW10['older']);
    $known = g2ml_w10_knownDifferences();
    $new   = array_values(array_diff($found, $known));
    $gone  = array_values(array_diff($known, $found));

    // Nothing new must differ, and no known difference may have disappeared.
    assert_same(array(), $new, 'differences that are not on the known list: ' . substr(implode(' || ', $new), 0, 3000));
    assert_same(array(), $gone, 'known differences that are no longer there (take them off the list): ' . implode(' || ', $gone));

    // Enough was compared for the answer to mean something.
    $rows = g2ml_w10_naturalRows($fresh, $g2mlW10['fresh']);
    assert_true(count($rows) > 50, 'too few tables were compared: ' . count($rows));
    assert_true(count($rows['tblTranslations']['rows']) > 1000, 'too few words were compared');
    assert_same(array('localeCode', 'translationKey'), $rows['tblTranslations']['key'], 'words are matched by locale and key');
    assert_false(in_array('legacyColumn', $rows['tblFeatures']['key'], true), 'features are never matched by legacyColumn, which is NULL for most of them');
    assert_same($rows['tblFeatures']['count'], count($rows['tblFeatures']['rows']), 'every feature has its own label');
    assert_same($rows['tblTierFeatures']['count'], count($rows['tblTierFeatures']['rows']), 'every tier grant has its own label');

    foreach ($rows as $table => $tableRows) // No table loses a row to a shared label.
    {
        assert_same($tableRows['count'], count($tableRows['rows']), $table . ': rows were not told apart');
    }
});

// Check that the record is complete after the upgrade and a second run has nothing to do.
test('same result (W10): after the upgrade the record is complete and a second run has nothing to do', function (): void
{
    global $g2mlW10;

    $older  = g2ml_w10_connect($g2mlW10['older']);
    $record = array(); // Step => status.

    // Read the status of each recorded step.
    foreach (g2ml_w10_rows($older, 'SELECT `stepID`, `stepStatus` FROM `tblUpgradeLedger` ORDER BY `stepID`') as $row)
    {
        $record[$row[0]] = $row[1];
    }

    // Load the list of steps.
    $loaded = g2ml_stepsLoad();
    assert_true($loaded['ok'], implode(' ', $loaded['errors']));

    // Every upgrade step must be recorded as done or adopted.
    foreach (g2ml_stepsForMode($loaded['manifest'], 'upgrade')['steps'] as $step)
    {
        assert_true(isset($record[$step['stepID']]), $step['stepID'] . ' has no record');
        assert_true(in_array($record[$step['stepID']], array('done', 'adopted'), true), $step['stepID'] . ' is ' . $record[$step['stepID']] . ', not done or adopted');
    }

    // Migrations 010 and 019 must have run.
    assert_same('done', $record['migration:010_org_invite_pending_key'], 'migration 010 ran');
    assert_same('done', $record['migration:019_settings_scope_dedupe'], 'migration 019 ran');

    // Run again, which must find nothing to do.
    $again = g2ml_planRun($older, $g2mlW10['root'], 'upgrade', array('maintenanceConfirmed' => true));
    assert_same('nothing-to-do', $again['status'], $again['message']);
    assert_same(array(), $again['stepsRun']);
});
