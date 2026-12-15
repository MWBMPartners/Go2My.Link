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
 * Go2My.Link — Database backups in pieces (piece W6 of the install and upgrade
 * plan, issue #383; decisions D-126, and D-029 and D-106 for test copies)
 * ============================================================================
 *
 * The host has no command line and no mysqldump, and one web request may only
 * run for a short time. So this file writes a backup a little at a time: each
 * call to g2ml_backupStep() does a few small pieces of work and returns, and
 * the next call carries on. It has no web page. The upgrade screens (piece
 * W7c) call these functions and show what they return:
 *
 *   g2ml_backupTablesForPlan()  the tables a plan's changing steps write to
 *   g2ml_backupStart()          begin a 'targeted' or 'full' backup
 *   g2ml_backupStep()           do the next pieces; repeat until 'complete'
 *   g2ml_backupStatus()         how far one backup has got, and its files
 *   g2ml_backupList()           every backup kept by this copy
 *   g2ml_backupDownloadFile()   one file, only just after a typed password
 *   g2ml_backupSendFile()       send that file to the browser
 *   g2ml_backupDeleteExpired()  remove backups older than seven days (D-126)
 *
 * WHERE: <copy>/_backups/upgrade/<run>/. That is outside every web folder, the
 * uploads never touch _backups/ (scripts/sftp-deploy.sh), the folders are
 * 0700 and the files 0600.
 *
 * WHAT: one gzip file per table, named 001_tblName.part001.sql.gz, split when a
 * part holds about 20 MB of SQL (measured before compression, because that is
 * what phpMyAdmin has to work through). Part 001 drops and recreates the table;
 * later parts only add rows. Import a table's parts in number order. Each file
 * switches foreign key checks off for itself, so tables can be imported in any
 * order, and holds no "USE" line, so it goes into whichever database you pick.
 * Stored procedures are not in a backup: they come from the site's own files.
 *
 * STOPPING AT ANY MOMENT IS SAFE. The progress is kept in state.json, which is
 * replaced whole after each piece. Rows are appended to a ".partial" file as
 * one more gzip section, and on the next call that file is first cut back to
 * the last length recorded, so a half-written piece is thrown away. A part
 * only gets its final name once it has been rewritten whole and checked. A
 * backup says "complete" only when every table is finished and every file is
 * there with the right size.
 *
 * NOT ONE SNAPSHOT. The site keeps running while a backup is made. A table is
 * copied up to the newest key it held when its turn came; a row changed while
 * that table is being copied may be saved in its old or its new state. Tables
 * are not frozen against each other.
 *
 * A TABLE WITH NO USABLE KEY (no primary key or whole-column unique key of
 * numbers, text, bytes or dates) cannot be cut into ranges. It is read in one
 * statement in one request, started again from nothing if that is cut off, and
 * refused when it holds too many rows (export it in phpMyAdmin instead).
 *
 * TABLES CHANGED THROUGH FOREIGN KEYS. A targeted backup also takes every
 * table whose rows the database itself changes when a chosen table's rows are
 * changed or removed (ON DELETE or ON UPDATE CASCADE, SET NULL or SET
 * DEFAULT), and their children in turn.
 *
 * PERSONAL DATA. These files hold everything in the tables. Nothing from a
 * row is ever put in a log or a message. Only the live copy may make or
 * download one: test copies use the live database (D-029, D-106), and a copy
 * whose kind is not known is refused too.
 *
 * THE CONNECTION. These functions change the connection's session settings
 * (character set, time zone, SQL mode), so pass a connection that is not used
 * for anything that depends on them (see #399).
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #383 (W6)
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

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'environment.php';   // Which copy of the site this is.
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'log_redaction.php'; // g2ml_serverLog().

if (!defined('G2ML_BACKUP_KEEP_SECONDS')) // Unless a test set it first.
{
    define('G2ML_BACKUP_KEEP_SECONDS', 7 * 86400); // Seven days (D-126).
}

if (!defined('G2ML_BACKUP_PART_BYTES')) // Unless a test set it first.
{
    define('G2ML_BACKUP_PART_BYTES', 20 * 1024 * 1024); // SQL text in one part, before compression.
}

if (!defined('G2ML_BACKUP_PASSWORD_SECONDS')) // Unless a test set it first.
{
    define('G2ML_BACKUP_PASSWORD_SECONDS', 600); // A typed password allows downloads for 10 minutes.
}

// ============================================================================
// 1. FILES AND FOLDERS
// ============================================================================

/**
 * The folder that holds every upgrade backup of one copy.
 *
 * @param  string $copyRoot The copy's top folder (web/ in the repository).
 * @return string
 */
function g2ml_backupBaseFolder(string $copyRoot): string
{
    return rtrim($copyRoot, '/\\') . DIRECTORY_SEPARATOR . '_backups' . DIRECTORY_SEPARATOR . 'upgrade'; // Under _backups/.
}

/**
 * The folder of one backup, or '' when the name is not one this file makes (so
 * a name from a request can never lead anywhere else).
 *
 * @param  string $copyRoot The copy's top folder.
 * @param  string $runID    The backup's name.
 * @return string
 */
function g2ml_backupRunFolder(string $copyRoot, string $runID): string
{
    if (preg_match('/^\d{8}-\d{6}-[0-9a-f]{12}$/D', $runID) !== 1) // Not our shape.
    {
        return ''; // Refused.
    }

    return g2ml_backupBaseFolder($copyRoot) . DIRECTORY_SEPARATOR . $runID; // Its folder.
}

/**
 * Make the backup folders, private, with a rule that stops a web server
 * serving them should one ever be pointed at them by mistake.
 *
 * @param  string $folder A backup folder to make.
 * @return bool
 */
function g2ml_backupMakeFolder(string $folder): bool
{
    $oldMask = umask(0077); // Private from the start.
    $made    = (is_dir($folder) || @mkdir($folder, 0700, true)); // Make it and any parent.

    if ($made === true) // It is there.
    {
        @chmod($folder, 0700);          // The backup's own folder.
        @chmod(dirname($folder), 0700); // And "upgrade".
        $rule = dirname($folder) . DIRECTORY_SEPARATOR . '.htaccess'; // The web server's rule file.

        if (!is_file($rule)) // Not written yet.
        {
            @file_put_contents($rule, "Require all denied\n"); // Refuse every request.
        }
    }

    umask($oldMask); // Back to how it was.

    return $made;
}

/**
 * Replace a file's contents in one step: write beside it, then rename, so a
 * stopped request leaves either the old file or the new one.
 *
 * @param  string $file     The file.
 * @param  string $contents Its new contents.
 * @return bool
 */
function g2ml_backupWriteFile(string $file, string $contents): bool
{
    $temporary = $file . '.tmp';                                  // Beside it.
    $oldMask   = umask(0077);                                     // Private.
    $written   = @file_put_contents($temporary, $contents);       // Write it all.
    umask($oldMask);                                              // Back to how it was.

    if ($written !== strlen($contents)) // Short or failed (a full disk).
    {
        @unlink($temporary); // Do not leave half a file.
        return false;
    }

    @chmod($temporary, 0600); // Owner only.

    return @rename($temporary, $file); // Swap it in.
}

/**
 * Read a backup's progress record.
 *
 * @param  string     $folder The backup's folder.
 * @return array<string, mixed>|null Null when missing or unreadable.
 */
function g2ml_backupReadState(string $folder): ?array
{
    $file = $folder . DIRECTORY_SEPARATOR . 'state.json'; // The record.

    if (!is_file($file)) // None.
    {
        return null;
    }

    $state = json_decode((string) @file_get_contents($file), true); // Read it.

    if (!is_array($state) || !isset($state['runID'], $state['status'], $state['tables'])) // Not a record of ours.
    {
        return null;
    }

    return $state;
}

/**
 * Save a backup's progress record.
 *
 * @param  string               $folder The backup's folder.
 * @param  array<string, mixed> $state  The record.
 * @return void
 */
function g2ml_backupSaveState(string $folder, array $state): void
{
    $json = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES); // As text.

    if (g2ml_backupWriteFile($folder . DIRECTORY_SEPARATOR . 'state.json', $json) !== true) // Could not be kept.
    {
        throw new RuntimeException('write');
    }
}

/**
 * Lock one backup so two requests cannot work on it at once. The lock goes by
 * itself when the request ends, however it ends.
 *
 * @param  string $folder The backup's folder.
 * @return resource|null  The open lock file, or null when another request holds it.
 */
function g2ml_backupLock(string $folder)
{
    $oldMask = umask(0077);                                        // Private.
    $handle  = @fopen($folder . DIRECTORY_SEPARATOR . 'lock', 'c'); // Open or make it.
    umask($oldMask);                                               // Back to how it was.

    if ($handle === false) // Could not open.
    {
        return null;
    }

    // https://www.php.net/manual/en/function.flock.php
    if (flock($handle, LOCK_EX | LOCK_NB) !== true) // Do not wait.
    {
        fclose($handle); // Someone else has it.
        return null;
    }

    return $handle;
}

// ============================================================================
// 2. READING THE DATABASE
// ============================================================================

/**
 * A name in backticks, with any backtick inside doubled.
 *
 * @param  string $name A table or column name.
 * @return string
 */
function g2ml_backupName(string $name): string
{
    return '`' . str_replace('`', '``', $name) . '`';
}

/**
 * Run work with mysqli set to throw on any failure, then put the caller's
 * setting back. A failed read must never look like an empty table.
 *
 * @param  callable $body The work.
 * @return mixed
 */
function g2ml_backupStrict(callable $body)
{
    $driver              = new mysqli_driver();                        // The extension's settings.
    $saved               = $driver->report_mode;                       // The caller's mode.
    $driver->report_mode = MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT; // Every failure throws.

    try
    {
        return $body();
    }
    finally
    {
        $driver->report_mode = $saved; // Always put back.
    }
}

/**
 * The session the backup reads in: text as utf8mb4, times as UTC, and no SQL
 * mode that changes how values are read or names are quoted.
 *
 * @param  mysqli $db An open connection.
 * @return void
 */
function g2ml_backupSession(mysqli $db): void
{
    mysqli_set_charset($db, 'utf8mb4');                    // Text as utf8mb4.
    mysqli_query($db, "SET time_zone = '+00:00'");         // TIMESTAMP values as UTC.
    mysqli_query($db, "SET sql_mode = ''");                // Plain reading and escaping.
    mysqli_query($db, 'SET sql_quote_show_create = 1');    // Backticks in SHOW CREATE TABLE.
}

/**
 * Every row of a short query.
 *
 * @param  mysqli $db  An open connection.
 * @param  string $sql The query.
 * @return array<int, array<string, mixed>>
 */
function g2ml_backupRows(mysqli $db, string $sql): array
{
    $result = mysqli_query($db, $sql);                 // Ask.
    $rows   = mysqli_fetch_all($result, MYSQLI_ASSOC); // Read all.
    mysqli_free_result($result);                       // Done with it.

    return $rows;
}

/**
 * The tables given, plus every table whose rows the database changes by itself
 * when rows of one of them are changed or removed: a foreign key with CASCADE,
 * SET NULL or SET DEFAULT that points at a table already in the set. Repeated
 * until nothing is added, so grandchildren are found too.
 *
 * @param  mysqli             $db      An open connection.
 * @param  array<int, string> $chosen  The starting tables (real names).
 * @param  array<int, string> $present Every table in the database.
 * @return array<int, string>          In name order.
 */
function g2ml_backupWithChildren(mysqli $db, array $chosen, array $present): array
{
    $links = g2ml_backupRows($db, "SELECT `TABLE_NAME` AS `child`, `REFERENCED_TABLE_NAME` AS `parent` FROM `information_schema`.`REFERENTIAL_CONSTRAINTS` WHERE `CONSTRAINT_SCHEMA` = DATABASE() AND (`DELETE_RULE` IN ('CASCADE', 'SET NULL', 'SET DEFAULT') OR `UPDATE_RULE` IN ('CASCADE', 'SET NULL', 'SET DEFAULT'))");

    do
    {
        $added = false; // Whether this round found another.
        $have  = array_map('strtolower', $chosen); // For comparing without capitals (only ever takes more).

        foreach ($links as $link) // Each foreign key that changes rows.
        {
            if (!in_array(strtolower((string) $link['parent']), $have, true)) // Its parent is not in the set.
            {
                continue;
            }

            foreach ($present as $real) // The child's real name.
            {
                if (strtolower($real) === strtolower((string) $link['child']) && !in_array($real, $chosen, true))
                {
                    $chosen[] = $real;
                    $added    = true;
                }
            }
        }
    }
    while ($added);

    sort($chosen, SORT_STRING); // Stable order.

    return $chosen;
}

/**
 * The statement that recreates a table, and a fingerprint of its shape (the
 * next automatic number is left out, because it moves with every new row).
 *
 * @param  mysqli $db    An open connection.
 * @param  string $table The table.
 * @return array{create: string, shape: string}
 */
function g2ml_backupDefinition(mysqli $db, string $table): array
{
    $rows   = g2ml_backupRows($db, 'SHOW CREATE TABLE ' . g2ml_backupName($table)); // Ask the server.
    $create = (string) $rows[0]['Create Table'];                                     // Its statement.

    return array(
        'create' => $create,
        'shape'  => hash('sha256', (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', $create)), // Shape only.
    );
}

/**
 * The columns that are saved, how each value is read and written, and the key
 * the table is cut by. Generated columns are left out: the database works them
 * out again on import.
 *
 * @param  mysqli $db    An open connection.
 * @param  string $table The table.
 * @return array{columns: array<int, array{name: string, form: string}>, key: array<int, string>}
 */
function g2ml_backupColumns(mysqli $db, string $table): array
{
    $quoted  = "'" . mysqli_real_escape_string($db, $table) . "'"; // The table name as a value.
    $exact   = ' AND BINARY `TABLE_NAME` = ' . $quoted;            // Never a table differing only by capitals.
    $columns = array();                                            // Saved columns.
    $types   = array();                                            // Column => type and whether it may be empty.
    $rows    = g2ml_backupRows($db, 'SELECT `COLUMN_NAME` AS `name`, `DATA_TYPE` AS `type`, `IS_NULLABLE` AS `nullable`, `GENERATION_EXPRESSION` AS `generated` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ' . $quoted . $exact . ' ORDER BY `ORDINAL_POSITION`');

    foreach ($rows as $row) // Each column.
    {
        if ((string) $row['generated'] !== '') // Worked out by the database (NULL or '' means it is not).
        {
            continue;
        }

        $type = strtolower((string) $row['type']); // Its type.
        $form = 'text';                            // Quoted text unless listed below.

        if (in_array($type, array('tinyint', 'smallint', 'mediumint', 'int', 'bigint', 'decimal', 'year'), true)) // Exact numbers.
        {
            $form = 'number';
        }
        elseif (in_array($type, array('float', 'double'), true)) // Approximate numbers.
        {
            $form = 'real';
        }
        elseif ($type === 'bit') // Bits.
        {
            $form = 'bit';
        }
        elseif (in_array($type, array('binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob', 'geometry', 'point', 'linestring', 'polygon', 'multipoint', 'multilinestring', 'multipolygon', 'geometrycollection', 'geomcollection', 'vector'), true)) // Raw bytes.
        {
            $form = 'bytes';
        }

        $columns[] = array('name' => (string) $row['name'], 'form' => $form); // Saved.

        // These types sort in one order and compare in another, or lose precision, so they cannot cut a table.
        $usable = !in_array($type, array('enum', 'set', 'json', 'float', 'double', 'bit', 'geometry', 'point', 'linestring', 'polygon', 'multipoint', 'multilinestring', 'multipolygon', 'geometrycollection', 'geomcollection', 'vector'), true);

        if ($usable && $row['nullable'] === 'NO') // Never empty.
        {
            $types[(string) $row['name']] = true; // May be part of the key.
        }
    }

    $indexes = array(); // Unique index name => its columns in order, or null when unusable.
    $rows    = g2ml_backupRows($db, 'SELECT `INDEX_NAME` AS `index`, `COLUMN_NAME` AS `column`, `SUB_PART` AS `part` FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ' . $quoted . $exact . ' AND `NON_UNIQUE` = 0 ORDER BY `INDEX_NAME`, `SEQ_IN_INDEX`');

    foreach ($rows as $row) // Each column of each unique index.
    {
        $name = (string) $row['index']; // The index.

        if (!array_key_exists($name, $indexes)) // First column of it.
        {
            $indexes[$name] = array();
        }

        if ($row['column'] === null || $row['part'] !== null || !isset($types[(string) $row['column']])) // Part of a column, or a column that cannot cut.
        {
            $indexes[$name] = null;
        }
        elseif ($indexes[$name] !== null) // Still usable.
        {
            $indexes[$name][] = (string) $row['column'];
        }
    }

    $key = array(); // None yet.

    if (isset($indexes['PRIMARY'])) // The primary key first.
    {
        $key = $indexes['PRIMARY'];
    }
    else
    {
        foreach ($indexes as $candidate) // Else the first usable unique key.
        {
            if ($candidate !== null)
            {
                $key = $candidate;
                break;
            }
        }
    }

    return array('columns' => $columns, 'key' => $key);
}

/**
 * One value as it is written in the SQL file.
 *
 * @param  mysqli $db    An open connection (for escaping).
 * @param  mixed  $value The value as read.
 * @param  string $form  'number', 'real', 'bit', 'bytes' or 'text'.
 * @return string
 */
function g2ml_backupLiteral(mysqli $db, mixed $value, string $form): string
{
    if ($value === null) // No value.
    {
        return 'NULL';
    }

    if ($form === 'bytes') // Raw bytes as hexadecimal, so nothing can be altered.
    {
        return "X'" . bin2hex((string) $value) . "'";
    }

    if ($form === 'text') // Quoted and escaped.
    {
        return "'" . mysqli_real_escape_string($db, (string) $value) . "'";
    }

    $number = (string) $value; // Numbers and bits.

    if (!is_numeric($number)) // Never put anything else in unquoted.
    {
        throw new RuntimeException('value');
    }

    return $number;
}

/**
 * The list of values to select, one per saved column.
 *
 * @param  array<int, array{name: string, form: string}> $columns The saved columns.
 * @return string
 */
function g2ml_backupSelectList(array $columns): string
{
    $parts = array(); // One per column.

    foreach ($columns as $column) // Each.
    {
        $name = g2ml_backupName($column['name']); // Quoted.

        if ($column['form'] === 'real') // Adding a double gives every digit; FLOAT is otherwise rounded to six.
        {
            $parts[] = '(' . $name . ' + 0e0) AS ' . $name;
        }
        elseif ($column['form'] === 'bit') // As a number.
        {
            $parts[] = '(' . $name . ' + 0) AS ' . $name;
        }
        else // As stored.
        {
            $parts[] = $name;
        }
    }

    return implode(', ', $parts);
}

/**
 * The condition "this row's key is after (or not after) these key values",
 * written out column by column so the database can use the key's index.
 *
 * @param  array<int, string> $key      The key's columns.
 * @param  array<int, string> $literals Their values, ready for SQL.
 * @param  bool               $after    True for "greater than", false for "up to and including".
 * @return string
 */
function g2ml_backupRange(array $key, array $literals, bool $after): string
{
    $choices = array(); // Joined with OR.
    $equal   = array(); // The earlier columns, all equal.
    $last    = count($key) - 1; // The final column.

    foreach ($key as $position => $column) // Each key column.
    {
        $operator = ' < '; // Up to.

        if ($after) // After.
        {
            $operator = ' > ';
        }
        elseif ($position === $last) // The last column includes the value itself.
        {
            $operator = ' <= ';
        }

        $terms     = $equal;                                                      // Earlier columns equal.
        $terms[]   = g2ml_backupName($column) . $operator . $literals[$position]; // This one beyond.
        $choices[] = '(' . implode(' AND ', $terms) . ')';                        // One way to qualify.
        $equal[]   = g2ml_backupName($column) . ' = ' . $literals[$position];     // For the next column.
    }

    return '(' . implode(' OR ', $choices) . ')';
}

// ============================================================================
// 3. WRITING PARTS
// ============================================================================

/**
 * The text at the top of every part.
 *
 * @param  string $table The table.
 * @param  int    $part  The part number.
 * @return string
 */
function g2ml_backupHeader(string $table, int $part): string
{
    return '-- Go2My.Link backup: table ' . g2ml_backupName($table) . ', part ' . $part . "\n"
        . "-- Import this table's parts in number order.\n"
        . "SET NAMES utf8mb4;\n"
        . "SET time_zone = '+00:00';\n"
        . "SET foreign_key_checks = 0;\n"
        . "SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO,STRICT_ALL_TABLES';\n\n";
}

/**
 * The names of one part's file and of the unfinished file behind it.
 *
 * @param  array<string, mixed> $table The table's progress.
 * @return string                      The final file name.
 */
function g2ml_backupPartName(array $table): string
{
    return sprintf('%03d_%s.part%03d.sql.gz', $table['number'], $table['name'], $table['part']);
}

/**
 * Add SQL text to a table's unfinished part as one more gzip section. The file
 * is first cut back to the length last recorded, which throws away anything a
 * stopped request half wrote.
 *
 * @param  string               $folder The backup's folder.
 * @param  array<string, mixed> $table  The table's progress (updated).
 * @param  string               $sql    The text.
 * @return void
 */
function g2ml_backupAppend(string $folder, array &$table, string $sql): void
{
    $file    = $folder . DIRECTORY_SEPARATOR . g2ml_backupPartName($table) . '.partial'; // The unfinished file.
    $section = gzencode($sql, 6);                                                        // One gzip section.
    $oldMask = umask(0077);                                                              // Private.
    $handle  = @fopen($file, 'c+b');                                                     // Open or make, without emptying.
    umask($oldMask);                                                                     // Back to how it was.

    if ($handle === false || $section === false) // Cannot write.
    {
        throw new RuntimeException('write');
    }

    clearstatcache(true, $file); // Ask the disk, not PHP's memory.

    // The file must hold at least what was recorded; cut off anything after it.
    $sound = ((int) filesize($file) >= $table['partialBytes'] && ftruncate($handle, $table['partialBytes']) && fseek($handle, $table['partialBytes']) === 0);
    $sound = ($sound && fwrite($handle, $section) === strlen($section) && fflush($handle) && fsync($handle)); // Written and on disk.
    fclose($handle); // Close it.

    if ($sound !== true) // A full disk, or a file that lost data.
    {
        throw new RuntimeException('write');
    }

    $table['partialBytes'] += strlen($section); // Recorded length.
    $table['partRaw']      += strlen($sql);     // SQL text so far.
}

/**
 * Give an unfinished part its final form: one gzip stream, checked to hold all
 * the text written into it, renamed into place.
 *
 * @param  string               $folder The backup's folder.
 * @param  array<string, mixed> $table  The table's progress (not changed).
 * @return array{name: string, bytes: int, sha256: string}
 */
function g2ml_backupFinishPart(string $folder, array $table): array
{
    $name      = g2ml_backupPartName($table);              // The final name.
    $final     = $folder . DIRECTORY_SEPARATOR . $name;    // The final file.
    $temporary = $final . '.tmp';                          // While being written.
    $in        = @gzopen($final . '.partial', 'rb');       // Reads every section in turn.
    $oldMask   = umask(0077);                              // Private.
    $out       = @gzopen($temporary, 'wb6');               // One new stream.
    umask($oldMask);                                       // Back to how it was.

    if ($in === false || $out === false) // Cannot read or write.
    {
        throw new RuntimeException('write');
    }

    $copied = 0; // Text copied.

    while (!gzeof($in)) // Until the end.
    {
        $block = gzread($in, 262144); // 256 KB at a time.

        if ($block === false || $block === '') // Nothing more.
        {
            break;
        }

        if (gzwrite($out, $block) !== strlen($block)) // A full disk.
        {
            throw new RuntimeException('write');
        }

        $copied += strlen($block); // Count it.
    }

    gzclose($in); // Done reading.

    if (gzclose($out) !== true || $copied !== $table['partRaw']) // Not all there.
    {
        throw new RuntimeException('write');
    }

    @chmod($temporary, 0600); // Owner only.

    if (@rename($temporary, $final) !== true) // Into place.
    {
        throw new RuntimeException('write');
    }

    clearstatcache(true, $final); // Ask the disk.

    return array('name' => $name, 'bytes' => (int) filesize($final), 'sha256' => (string) hash_file('sha256', $final));
}

/**
 * Read rows from a query without holding the whole answer in memory, and turn
 * them into INSERT statements of roughly the size asked for. No statement is
 * ever longer than the database will accept back; a single row that cannot
 * fit in one stops the backup.
 *
 * @param  mysqli        $db           An open connection.
 * @param  mysqli_result $result       An unbuffered result.
 * @param  string        $table        The table.
 * @param  array<int, array{name: string, form: string}> $columns The saved columns.
 * @param  int           $chunkBytes   Stop once this much has been taken.
 * @param  int           $maxStatement The longest one statement may be.
 * @return array{sql: string, rows: int, last: array<string, mixed>|null, more: bool}
 */
function g2ml_backupInsert(mysqli $db, mysqli_result $result, string $table, array $columns, int $chunkBytes, int $maxStatement): array
{
    $names = array(); // The column list.

    foreach ($columns as $column) // Each.
    {
        $names[] = g2ml_backupName($column['name']);
    }

    $start   = 'INSERT INTO ' . g2ml_backupName($table) . ' (' . implode(', ', $names) . ") VALUES\n"; // Every statement's top.
    $sql     = '';      // Finished statements.
    $tuples  = array(); // Rows of the statement being built.
    $current = strlen($start); // Its length.
    $length  = 0;       // Bytes of rows so far.
    $rows    = 0;       // Rows so far.
    $last    = null;    // The last row taken.
    $more    = false;   // Whether rows were left because the batch is full.

    while (is_array($row = mysqli_fetch_assoc($result))) // Each row.
    {
        $values = array(); // Its values.

        foreach ($columns as $column) // Each column.
        {
            $values[] = g2ml_backupLiteral($db, $row[$column['name']], $column['form']);
        }

        $tuple = '(' . implode(',', $values) . ')';  // The row.
        $size  = strlen($tuple) + 3;                 // With its comma, line end and semicolon.

        if (strlen($start) + $size > $maxStatement) // It could never be imported again.
        {
            throw new RuntimeException('packet');
        }

        if ($current + $size > $maxStatement) // This statement is full: begin another.
        {
            $sql    .= $start . implode(",\n", $tuples) . ";\n";
            $tuples  = array();
            $current = strlen($start);
        }

        $tuples[] = $tuple;         // Kept.
        $current += $size;          // This statement.
        $length  += strlen($tuple); // This batch.
        $rows++;                    // Counted.
        $last     = $row;           // Where we are.

        if ($length >= $chunkBytes) // Full enough.
        {
            $more = true;
            break;
        }
    }

    if (count($tuples) > 0) // The last statement.
    {
        $sql .= $start . implode(",\n", $tuples) . ";\n";
    }

    return array('sql' => $sql, 'rows' => $rows, 'last' => $last, 'more' => $more);
}

/**
 * Delete a table's files (finished or not), to start that table again.
 *
 * @param  string               $folder The backup's folder.
 * @param  array<string, mixed> $table  The table's progress.
 * @return array<string, mixed>         The progress, back at the beginning.
 */
function g2ml_backupResetTable(string $folder, array $table): array
{
    $found = glob($folder . DIRECTORY_SEPARATOR . sprintf('%03d_', $table['number']) . '*'); // Its files.

    if (is_array($found)) // Some list.
    {
        foreach ($found as $file) // Each.
        {
            @unlink($file);
        }
    }

    return array(
        'name'         => $table['name'],
        'number'       => $table['number'],
        'stage'        => 'pending', // pending, rows, closing or done.
        'part'         => 1,
        'partialBytes' => 0,
        'partRaw'      => 0,
        'after'        => null, // The last key saved.
        'upTo'         => null, // The newest key when the table's turn came.
        'rowsSaved'    => 0,
        'finished'     => false,
        'shape'        => '',
        'files'        => array(),
    );
}

// ============================================================================
// 4. ONE PIECE OF WORK
// ============================================================================

/**
 * Do the next piece of one table: look at it and write its opening, save one
 * batch of rows, or finish one part. The progress is updated in memory; the
 * caller saves it.
 *
 * @param  mysqli               $db     An open connection.
 * @param  string               $folder The backup's folder.
 * @param  array<string, mixed> $state  The backup's record (updated).
 * @param  int                  $at     Which table.
 * @param  array<string, mixed> $opts   Checked options.
 * @return void
 */
function g2ml_backupUnit(mysqli $db, string $folder, array &$state, int $at, array $opts): void
{
    $table      = $state['tables'][$at];                       // Its progress.
    $name       = $table['name'];                              // Its name.
    $definition = g2ml_backupDefinition($db, $name);           // Its shape now.

    if ($table['shape'] !== '' && $table['shape'] !== $definition['shape']) // Changed under us: what is saved no longer fits.
    {
        $table = g2ml_backupResetTable($folder, $table);
    }

    $shape   = g2ml_backupColumns($db, $name); // Columns and key.
    $columns = $shape['columns'];
    $key     = $shape['key'];
    $select  = 'SELECT ' . g2ml_backupSelectList($columns) . ' FROM ' . g2ml_backupName($name);
    $opening = 'DROP TABLE IF EXISTS ' . g2ml_backupName($name) . ";\n" . $definition['create'] . ";\n\n"; // Part 1 only.
    $forms   = array(); // Column => form.

    foreach ($columns as $column) // Each.
    {
        $forms[$column['name']] = $column['form'];
    }

    if (count($key) === 0 && $table['stage'] !== 'closing') // No key to cut by: all in this one request.
    {
        $table          = g2ml_backupResetTable($folder, $table); // From nothing.
        $table['shape'] = $definition['shape'];
        $counted        = g2ml_backupRows($db, 'SELECT COUNT(*) AS `rows` FROM ' . g2ml_backupName($name)); // How big.

        if ((int) $counted[0]['rows'] > $opts['keylessRowLimit']) // Too big to finish in one request.
        {
            throw new RuntimeException('keyless');
        }

        $result  = mysqli_query($db, $select, MYSQLI_USE_RESULT); // One statement, so one consistent read.
        $pending = g2ml_backupHeader($name, 1) . $opening;        // Text waiting to be written.

        do
        {
            $batch                = g2ml_backupInsert($db, $result, $name, $columns, $opts['chunkBytes'], $opts['maxStatementBytes']); // Some rows.
            $table['rowsSaved']  += $batch['rows'];
            g2ml_backupAppend($folder, $table, $pending . $batch['sql']); // Written.
            $pending = '';

            if ($batch['more'] && $table['partRaw'] >= $opts['partBytes']) // This part is full.
            {
                $table['files'][]      = g2ml_backupFinishPart($folder, $table);
                @unlink($folder . DIRECTORY_SEPARATOR . g2ml_backupPartName($table) . '.partial'); // No longer needed.
                $table['part']++;
                $table['partialBytes'] = 0;
                $table['partRaw']      = 0;
                $pending               = g2ml_backupHeader($name, $table['part']); // The next part's top.
            }
        }
        while ($batch['more']);

        mysqli_free_result($result); // Done reading.
        $table['finished'] = true;
        $table['stage']    = 'closing'; // The last part is finished next.
    }
    elseif ($table['stage'] === 'pending') // First look.
    {
        $table          = g2ml_backupResetTable($folder, $table); // Clear anything a stopped request left.
        $table['shape'] = $definition['shape'];
        $keyList        = array(); // The key, newest first.

        foreach ($key as $column) // Each.
        {
            $keyList[] = g2ml_backupName($column) . ' DESC';
        }

        $keyColumns = array(); // The key's saved-column entries.

        foreach ($key as $column) // Each.
        {
            $keyColumns[] = array('name' => $column, 'form' => $forms[$column]);
        }

        // Read the row with the highest key, to find where the table ends.
        $newest = g2ml_backupRows($db, 'SELECT ' . g2ml_backupSelectList($keyColumns) . ' FROM ' . g2ml_backupName($name) . ' ORDER BY ' . implode(', ', $keyList) . ' LIMIT 1');

        if (count($newest) === 0) // An empty table.
        {
            $table['finished'] = true;
        }
        else // Stop at this key, so a busy table cannot keep the copy going for ever.
        {
            $table['upTo'] = array();

            foreach ($key as $column) // Each.
            {
                $table['upTo'][] = g2ml_backupLiteral($db, $newest[0][$column], $forms[$column]);
            }
        }

        g2ml_backupAppend($folder, $table, g2ml_backupHeader($name, 1) . $opening); // Part 1's opening.
        $table['stage'] = 'rows';

        if ($table['finished']) // Nothing to copy.
        {
            $table['stage'] = 'closing';
        }
    }
    elseif ($table['stage'] === 'rows') // The next batch.
    {
        $where = array(g2ml_backupRange($key, $table['upTo'], false)); // Not past the newest key.

        if ($table['after'] !== null) // Past what is saved.
        {
            $where[] = g2ml_backupRange($key, $table['after'], true);
        }

        $order = array(); // Key order.

        foreach ($key as $column) // Each.
        {
            $order[] = g2ml_backupName($column);
        }

        $sql    = $select . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . implode(', ', $order) . ' LIMIT ' . (int) $opts['chunkRows'];
        $result = mysqli_query($db, $sql, MYSQLI_USE_RESULT); // One row at a time.
        $batch  = g2ml_backupInsert($db, $result, $name, $columns, $opts['chunkBytes'], $opts['maxStatementBytes']);
        mysqli_free_result($result); // Discards any rows not taken.

        if ($batch['rows'] === 0) // Nothing left.
        {
            $table['finished'] = true;
            $table['stage']    = 'closing';

            if ($table['partRaw'] === 0) // No part is open.
            {
                $table['stage'] = 'done';
            }
        }
        else
        {
            $top = ''; // A later part needs its own top.

            // A later part of a table file needs its own top; the first part (nothing written yet) gets the header.
            if ($table['partRaw'] === 0)
            {
                $top = g2ml_backupHeader($name, $table['part']);
            }

            g2ml_backupAppend($folder, $table, $top . $batch['sql']); // Written.
            $table['after'] = array();

            foreach ($key as $column) // Remember where we are.
            {
                $table['after'][] = g2ml_backupLiteral($db, $batch['last'][$column], $forms[$column]);
            }

            // Count the rows written in this piece.
            $table['rowsSaved'] += $batch['rows'];

            if ($table['partRaw'] >= $opts['partBytes']) // Full.
            {
                $table['stage'] = 'closing';
            }
        }
    }
    elseif ($table['stage'] === 'closing') // Finish the open part.
    {
        $table['files'][]      = g2ml_backupFinishPart($folder, $table);
        $partial               = $folder . DIRECTORY_SEPARATOR . g2ml_backupPartName($table) . '.partial';
        $table['part']++;
        $table['partialBytes'] = 0;
        $table['partRaw']      = 0;
        $table['stage']        = 'rows';

        if ($table['finished']) // That was the last.
        {
            $table['stage'] = 'done';
        }

        $state['remove'] = $partial; // Deleted only after the record says the part is done.
    }

    $state['tables'][$at] = $table; // Keep it.
}

// ============================================================================
// 5. THE INTERFACE FOR THE SCREENS
// ============================================================================

/**
 * The tables a plan's waiting steps change or remove rows in, for a targeted
 * backup. $plan is what g2ml_planBuild() returned.
 *
 * @param  array<string, mixed> $plan The plan.
 * @return array<int, string>
 */
function g2ml_backupTablesForPlan(array $plan): array
{
    if (!isset($plan['summary']['backupTables']) || !is_array($plan['summary']['backupTables'])) // No plan.
    {
        return array();
    }

    return array_values($plan['summary']['backupTables']);
}

/**
 * The answer every function here gives about one backup. It never holds a
 * value from a row.
 *
 * @param  string                    $status  'running', 'complete', 'failed', 'busy', 'not-needed' or 'refused'.
 * @param  string                    $message A plain sentence.
 * @param  array<string, mixed>|null $state   The backup's record, if any.
 * @return array<string, mixed>
 */
function g2ml_backupAnswer(string $status, string $message, ?array $state = null): array
{
    $answer = array(
        'ok'          => in_array($status, array('running', 'complete', 'busy', 'not-needed'), true),
        'status'      => $status,
        'message'     => $message,
        'runID'       => '',
        'kind'        => '',
        'tablesDone'  => 0,
        'tablesTotal' => 0,
        'rowsSaved'   => 0,
        'files'       => array(),
        'warnings'    => array(),
        'startedAt'   => 0,
        'expiresAt'   => 0,
    ); // The empty answer.

    if ($state === null) // Nothing more to say.
    {
        return $answer;
    }

    // Copy the run's identity, warnings and timing into the answer.
    $answer['runID']       = $state['runID'];
    $answer['kind']        = $state['kind'];
    $answer['warnings']    = $state['warnings'];
    $answer['startedAt']   = $state['startedAt'];
    $answer['expiresAt']   = g2ml_backupExpiresAt($state);
    $answer['tablesTotal'] = count($state['tables']);

    foreach ($state['tables'] as $table) // Each table.
    {
        $answer['rowsSaved'] += $table['rowsSaved'];

        // Count the table as done when its stage says so.
        if ($table['stage'] === 'done')
        {
            $answer['tablesDone']++;
        }

        foreach ($table['files'] as $file) // Each finished part.
        {
            $answer['files'][] = array('name' => $file['name'], 'bytes' => $file['bytes'], 'table' => $table['name']);
        }
    }

    return $answer;
}

/**
 * When a backup is due to be deleted: seven days after it was completed, or
 * after it was last worked on if it never was.
 *
 * @param  array<string, mixed> $state The record.
 * @return int                         Unix time.
 */
function g2ml_backupExpiresAt(array $state): int
{
    $from = (int) $state['updatedAt']; // Last worked on.

    if ((int) $state['completedAt'] > 0) // Finished.
    {
        $from = (int) $state['completedAt'];
    }

    return $from + G2ML_BACKUP_KEEP_SECONDS;
}

/**
 * Whether this copy may not touch backups' contents: only the live copy may.
 * 'copyChannel' can only make the answer stricter.
 *
 * @param  array<string, mixed> $options The caller's options.
 * @return bool
 */
function g2ml_backupRefusedHere(array $options): bool
{
    if (isset($options['copyChannel']) && $options['copyChannel'] !== 'live') // Named as something else.
    {
        return true;
    }

    return (g2ml_currentCopyChannel() !== 'live'); // Or is something else.
}

/**
 * The options with safe defaults and limits.
 *
 * @param  array<string, mixed> $options
 * @return array<string, mixed>
 */
function g2ml_backupOptions(array $options): array
{
    $clean = array(
        'budgetSeconds'   => 10.0,                  // Time for starting new pieces in one call.
        'maxUnits'        => 0,                     // Stop after this many pieces (0 = no limit). For tests.
        'partBytes'       => G2ML_BACKUP_PART_BYTES,
        'chunkBytes'      => 1048576,               // About 1 MB of SQL per INSERT.
        'chunkRows'       => 500,                   // At most this many rows per INSERT.
        'keylessRowLimit' => 100000,                // Most rows a table with no key may hold.
        'maxStatementBytes' => 0,                   // Lowers the longest statement allowed (0 = the database's own limit).
        'faultHook'       => null,                  // Called at risky moments. For tests.
    );

    if (isset($options['budgetSeconds']) && is_numeric($options['budgetSeconds']))
    {
        $clean['budgetSeconds'] = max(0.0, min(20.0, (float) $options['budgetSeconds'])); // Never near the host's limit.
    }

    foreach (array('maxUnits', 'partBytes', 'chunkBytes', 'chunkRows', 'keylessRowLimit', 'maxStatementBytes') as $key) // Whole numbers.
    {
        if (isset($options[$key]) && is_int($options[$key]) && $options[$key] > 0)
        {
            $clean[$key] = $options[$key];
        }
    }

    // A test may supply a hook that stops the request part way; keep it only if it can be called.
    if (isset($options['faultHook']) && is_callable($options['faultHook']))
    {
        $clean['faultHook'] = $options['faultHook'];
    }

    return $clean;
}

/**
 * Begin a backup. Nothing is copied yet; call g2ml_backupStep() until the
 * status is 'complete'.
 *
 * @param  mysqli             $db       An open connection.
 * @param  string             $copyRoot The copy's top folder.
 * @param  string             $kind     'targeted' (the tables given) or 'full' (every table).
 * @param  array<int, string> $tables   For 'targeted'.
 * @param  array<string, mixed> $options 'copyChannel'.
 * @return array<string, mixed>          See g2ml_backupAnswer().
 */
function g2ml_backupStart(mysqli $db, string $copyRoot, string $kind, array $tables = array(), array $options = array()): array
{
    if (g2ml_backupRefusedHere($options)) // Not the live copy (D-106).
    {
        return g2ml_backupAnswer('refused', 'Only the live site can make a backup of the live data.');
    }

    if ($kind !== 'targeted' && $kind !== 'full') // Not a kind.
    {
        return g2ml_backupAnswer('refused', 'Choose a targeted or a full backup.');
    }

    g2ml_backupDeleteExpired($copyRoot); // Clear out old ones first.

    try
    {
        return g2ml_backupStrict(function () use ($db, $copyRoot, $kind, $tables): array
        {
            g2ml_backupSession($db);
            $rows     = g2ml_backupRows($db, 'SELECT `TABLE_NAME` AS `name`, `TABLE_TYPE` AS `type` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() ORDER BY `TABLE_NAME`');
            $present  = array(); // Every table's real name (two may differ only by capitals).
            $warnings = array(); // Things left out.

            foreach ($rows as $row) // Each table or view.
            {
                if ($row['type'] === 'BASE TABLE') // A table.
                {
                    $present[] = (string) $row['name'];
                }
                elseif ($kind === 'full') // Say what a full backup leaves out.
                {
                    $warnings[] = 'Not included, because it is not an ordinary table: ' . $row['name'];
                }
            }

            $wanted = $present; // Everything.

            if ($kind === 'targeted') // Only those named, and what hangs from them.
            {
                $chosen = array(); // Real name => true.

                foreach ($tables as $table) // Each name asked for.
                {
                    $found = false; // Whether it exists.

                    foreach ($present as $real) // Every table of that name, whatever its capitals.
                    {
                        if (strtolower($real) === strtolower((string) $table))
                        {
                            $chosen[$real] = true;
                            $found         = true;
                        }
                    }

                    if ($found === false) // The upgrade will create it: nothing to save.
                    {
                        $warnings[] = 'Not in the database yet, so there is nothing to save: ' . preg_replace('/[^A-Za-z0-9_]/', '', (string) $table);
                    }
                }

                // Add the tables that depend on the chosen ones to the list to save.
                $wanted = g2ml_backupWithChildren($db, array_keys($chosen), $present);
            }

            if (count($wanted) === 0) // Nothing to copy.
            {
                $answer             = g2ml_backupAnswer('not-needed', 'There is no table that needs backing up.');
                $answer['warnings'] = $warnings;
                return $answer;
            }

            foreach (g2ml_backupRows($db, 'SELECT `EVENT_OBJECT_TABLE` AS `name` FROM `information_schema`.`TRIGGERS` WHERE `TRIGGER_SCHEMA` = DATABASE()') as $trigger) // The site makes none.
            {
                $warnings[] = 'A trigger on this table is not included: ' . $trigger['name'];
            }

            $runID  = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(6)); // Unguessable.
            $folder = g2ml_backupRunFolder($copyRoot, $runID);

            // Stop with a failure when the folder for this backup cannot be made.
            if (g2ml_backupMakeFolder($folder) !== true)
            {
                return g2ml_backupAnswer('failed', 'The backup folder could not be made. Check that _backups can be written to.');
            }

            // The record of this backup, as it is at the start.
            $state = array(
                'runID'       => $runID,
                'kind'        => $kind,
                'status'      => 'running',
                'message'     => '',
                'startedAt'   => time(),
                'updatedAt'   => time(),
                'completedAt' => 0,
                'tries'       => 0,
                'warnings'    => $warnings,
                'tables'      => array(),
            );

            foreach ($wanted as $index => $table) // Number them for the file names.
            {
                if (preg_match('/^[A-Za-z0-9_$\-]{1,64}$/D', $table) !== 1) // Unsafe as a file name.
                {
                    @rmdir($folder);
                    return g2ml_backupAnswer('failed', 'A table has a name this tool cannot use in a file name. Export the database in phpMyAdmin instead.');
                }

                // Start a fresh record for this table, numbered from 1.
                $state['tables'][] = g2ml_backupResetTable($folder, array('name' => $table, 'number' => $index + 1));
            }

            // Write the record of the new backup to its folder.
            g2ml_backupSaveState($folder, $state);

            return g2ml_backupAnswer('running', 'The backup has started.', $state);
        });
    }
    catch (Throwable $problem)
    {
        g2ml_serverLog('[Go2My.Link] backup could not start, code ' . (int) $problem->getCode()); // No text: it may quote data.

        // Any failure above is reported without detail, because the text may quote data.
        return g2ml_backupAnswer('failed', 'The backup could not be started. Check the database connection and that _backups can be written to.');
    }
}

/**
 * Carry a backup on for a few seconds. Safe to call again after a request was
 * cut off at any point.
 *
 * @param  mysqli               $db       An open connection.
 * @param  string               $copyRoot The copy's top folder.
 * @param  string               $runID    From g2ml_backupStart().
 * @param  array<string, mixed> $options  See g2ml_backupOptions(); 'copyChannel'.
 * @return array<string, mixed>           See g2ml_backupAnswer().
 */
function g2ml_backupStep(mysqli $db, string $copyRoot, string $runID, array $options = array()): array
{
    $startedAt = microtime(true); // For the time allowance.

    if (g2ml_backupRefusedHere($options)) // Not the live copy (D-106).
    {
        return g2ml_backupAnswer('refused', 'Only the live site can make a backup of the live data.');
    }

    // Find the folder of this run.
    $folder = g2ml_backupRunFolder($copyRoot, $runID);

    // Refuse when the run has no folder.
    if ($folder === '' || !is_dir($folder))
    {
        return g2ml_backupAnswer('refused', 'There is no such backup.');
    }

    $lock = g2ml_backupLock($folder); // One request at a time.

    // Say so when another request holds the lock on this backup.
    if ($lock === null)
    {
        return g2ml_backupAnswer('busy', 'Another request is working on this backup. Try again in a moment.', g2ml_backupReadState($folder));
    }

    // Read the settings and the record of this backup.
    $opts  = g2ml_backupOptions($options);
    $state = g2ml_backupReadState($folder);

    // Do the work under the lock, and report a failure as a failed backup.
    try
    {
        if ($state === null)
        {
            return g2ml_backupAnswer('failed', 'The record of this backup cannot be read. Start a new backup.');
        }

        if ($state['status'] !== 'running') // Already finished or given up.
        {
            return g2ml_backupAnswer($state['status'], $state['message'], $state);
        }

        return g2ml_backupStrict(function () use ($db, $folder, &$state, $opts, $startedAt): array
        {
            g2ml_backupSession($db);
            $units  = 0; // Pieces done in this call.
            $server = g2ml_backupRows($db, 'SELECT @@max_allowed_packet AS `packet`'); // The most one statement may be.
            $limit  = (int) $server[0]['packet'] - 1024; // With room for what travels with it.

            if ($opts['maxStatementBytes'] === 0 || $opts['maxStatementBytes'] > $limit) // Never above the database's.
            {
                $opts['maxStatementBytes'] = $limit;
            }

            while (true)
            {
                $at = -1; // The first table not finished.

                // Find the first table that is not finished.
                foreach ($state['tables'] as $index => $table)
                {
                    if ($table['stage'] !== 'done')
                    {
                        $at = $index;
                        break;
                    }
                }

                if ($at === -1) // All done: check the files before saying so.
                {
                    foreach ($state['tables'] as $table)
                    {
                        foreach ($table['files'] as $file)
                        {
                            $path = $folder . DIRECTORY_SEPARATOR . $file['name'];
                            clearstatcache(true, $path);

                            // A file that is missing or the wrong size means the backup cannot be trusted.
                            if (!is_file($path) || filesize($path) !== $file['bytes'])
                            {
                                throw new RuntimeException('missing');
                            }
                        }
                    }

                    // A request stopped just after finishing a part can leave its unfinished file behind.
                    foreach (scandir($folder) as $entry) // Every file in the folder.
                    {
                        if (str_ends_with($entry, '.partial') || str_ends_with($entry, '.tmp')) // Unfinished.
                        {
                            @unlink($folder . DIRECTORY_SEPARATOR . $entry);
                        }
                    }

                    // Record the backup as complete.
                    $state['status']      = 'complete';
                    $state['message']     = 'The backup is complete. It is kept for seven days.';
                    $state['completedAt'] = time();
                    $state['updatedAt']   = time();
                    g2ml_backupSaveState($folder, $state);

                    // Give back the finished answer.
                    return g2ml_backupAnswer('complete', $state['message'], $state);
                }

                if ($units > 0 && (microtime(true) - $startedAt >= $opts['budgetSeconds'] || ($opts['maxUnits'] > 0 && $units >= $opts['maxUnits']))) // Enough for this request.
                {
                    return g2ml_backupAnswer('running', 'The backup is part way. Carry on.', $state);
                }

                // Count the attempt BEFORE the work, so a piece that always gets killed is noticed.
                $state['tries']++;
                $state['updatedAt'] = time();
                g2ml_backupSaveState($folder, $state);

                // Give up when the same piece has been cut off more than six times.
                if ($state['tries'] > 6)
                {
                    throw new RuntimeException('stuck');
                }

                // Start from the normal batch sizes.
                $unitOpts = $opts;

                if ($state['tries'] > 1) // It was cut off last time: try a smaller batch.
                {
                    $unitOpts['chunkRows']  = max(1, $opts['chunkRows'] >> ($state['tries'] - 1));
                    $unitOpts['chunkBytes'] = max(1, $opts['chunkBytes'] >> ($state['tries'] - 1));
                }

                // Do one piece of work on the table.
                g2ml_backupUnit($db, $folder, $state, $at, $unitOpts);

                if ($opts['faultHook'] !== null) // Tests stop the request here: work done, not yet recorded.
                {
                    call_user_func($opts['faultHook'], $state['tables'][$at]);
                }

                $remove = ''; // An unfinished file that is no longer needed.

                // Note any file that is no longer needed, and take it off the record.
                if (isset($state['remove']))
                {
                    $remove = $state['remove'];
                    unset($state['remove']);
                }

                $state['tries']     = 0; // Progress was made.
                $state['updatedAt'] = time();
                g2ml_backupSaveState($folder, $state);

                // Delete the file that is no longer needed, now that the record is saved.
                if ($remove !== '')
                {
                    @unlink($remove);
                }

                // Count the piece as done.
                $units++;
            }
        });
    }
    catch (Throwable $problem)
    {
        $reason   = $problem->getMessage();
        $messages = array(
            'keyless' => 'A table with no key is too large to copy this way. Export the database in phpMyAdmin instead.',
            'stuck'   => 'The backup keeps being cut off at the same place. Export the database in phpMyAdmin instead.',
            'packet'  => 'A row is too large to be imported again (it is over the database\'s max_allowed_packet). The backup is not complete. Export the database in phpMyAdmin instead.',
            'missing' => 'A backup file is missing or the wrong size, so the backup is not complete. Start a new backup.',
        );

        g2ml_serverLog('[Go2My.Link] backup step failed, code ' . (int) $problem->getCode()); // No text: it may quote data.

        if (isset($messages[$reason]) && $state !== null) // It will not get better by trying again.
        {
            $state['status']  = 'failed';
            $state['message'] = $messages[$reason];

            // Try to save the failed state; if that fails too, only say so in the server log.
            try
            {
                g2ml_backupSaveState($folder, $state);
            }
            catch (Throwable $second)
            {
                g2ml_serverLog('[Go2My.Link] backup failure could not be recorded');
            }

            // Give back the failed answer.
            return g2ml_backupAnswer('failed', $state['message'], $state);
        }

        // A full disk or a lost connection: the record is as last saved, so it can be tried again.
        $answer = g2ml_backupAnswer('failed', 'This piece of the backup could not be done (check free space and the database). The backup is NOT complete. You can try again.', g2ml_backupReadState($folder));

        return $answer;
    }
    finally
    {
        fclose($lock); // Releases the lock.
    }
}

/**
 * How one backup stands.
 *
 * @param  string $copyRoot The copy's top folder.
 * @param  string $runID    The backup.
 * @return array<string, mixed>
 */
function g2ml_backupStatus(string $copyRoot, string $runID): array
{
    $folder = g2ml_backupRunFolder($copyRoot, $runID);
    $state  = null;

    // Read the record only when the run has a folder.
    if ($folder !== '')
    {
        $state = g2ml_backupReadState($folder);
    }

    // Refuse when there is no record of this run.
    if ($state === null)
    {
        return g2ml_backupAnswer('refused', 'There is no such backup.');
    }

    return g2ml_backupAnswer($state['status'], $state['message'], $state);
}

/**
 * Every backup this copy keeps, newest first.
 *
 * @param  string $copyRoot The copy's top folder.
 * @return array<int, array<string, mixed>>
 */
function g2ml_backupList(string $copyRoot): array
{
    g2ml_backupDeleteExpired($copyRoot);
    $list  = array();
    $found = glob(g2ml_backupBaseFolder($copyRoot) . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR);

    // Give back an empty list when the folder could not be listed.
    if (!is_array($found))
    {
        return $list;
    }

    rsort($found, SORT_STRING); // The names start with the time.

    // Look at each backup folder, newest first.
    foreach ($found as $folder)
    {
        $status = g2ml_backupStatus($copyRoot, basename($folder));

        // Keep only backups that have a run number.
        if ($status['runID'] !== '')
        {
            $list[] = $status;
        }
    }

    return $list;
}

/**
 * PURE. Whether a wizard session may download: it must be a password sign-in,
 * typed within the last ten minutes. The caller passes the wizard's grant,
 * $_SESSION[G2ML_WIZARD_SESSION_KEY], after its own per-request access check.
 *
 * @param  mixed $grant The wizard session's grant.
 * @param  int   $now   The time.
 * @return bool
 */
function g2ml_backupDownloadAllowed(mixed $grant, int $now): bool
{
    if (!is_array($grant) || !isset($grant['mode'], $grant['password_typed_at']) || $grant['mode'] !== 'signin') // Codes are not passwords.
    {
        return false;
    }

    // How many seconds ago the password was typed.
    $age = $now - (int) $grant['password_typed_at'];

    return ((int) $grant['password_typed_at'] > 0 && $age >= 0 && $age <= G2ML_BACKUP_PASSWORD_SECONDS);
}

/**
 * One file of a COMPLETE backup, if this request may have it.
 *
 * @param  string               $copyRoot The copy's top folder.
 * @param  string               $runID    The backup.
 * @param  string               $name     A file name from the status answer.
 * @param  mixed                $grant    The wizard session's grant.
 * @param  array<string, mixed> $options  'copyChannel', 'now'.
 * @return array{ok: bool, message: string, path: string, name: string, bytes: int}
 */
function g2ml_backupDownloadFile(string $copyRoot, string $runID, string $name, mixed $grant, array $options = array()): array
{
    $answer = array('ok' => false, 'message' => 'That file cannot be downloaded.', 'path' => '', 'name' => '', 'bytes' => 0);
    $now    = time();

    // Use the time given in the options, when there is one, in place of the real time.
    if (isset($options['now']) && is_int($options['now']))
    {
        $now = $options['now'];
    }

    // Refuse on a site that is not the live one.
    if (g2ml_backupRefusedHere($options))
    {
        $answer['message'] = 'Only the live site can download a backup of the live data.';
        return $answer;
    }

    // Refuse when the password was not typed recently enough.
    if (g2ml_backupDownloadAllowed($grant, $now) !== true)
    {
        $answer['message'] = 'Type your password again to download a backup.';
        return $answer;
    }

    // Find the folder of this run and read its record when it has one.
    $folder = g2ml_backupRunFolder($copyRoot, $runID);
    $state  = null;

    // Read the record only when the run has a folder.
    if ($folder !== '')
    {
        $state = g2ml_backupReadState($folder);
    }

    if ($state === null || $state['status'] !== 'complete' || g2ml_backupExpiresAt($state) <= $now) // Unfinished or too old.
    {
        return $answer;
    }

    foreach ($state['tables'] as $table) // Only a name the record lists.
    {
        foreach ($table['files'] as $file)
        {
            $path = $folder . DIRECTORY_SEPARATOR . $file['name'];

            if ($file['name'] === $name && is_file($path) && hash_file('sha256', $path) === $file['sha256']) // Unchanged since made.
            {
                return array('ok' => true, 'message' => '', 'path' => $path, 'name' => $file['name'], 'bytes' => (int) $file['bytes']);
            }
        }
    }

    return $answer;
}

/**
 * Send a file that g2ml_backupDownloadFile() allowed. Nothing else may have
 * been printed first. The caller exits afterwards.
 *
 * @param  array{ok: bool, path: string, name: string, bytes: int} $file
 * @return void
 */
function g2ml_backupSendFile(array $file): void
{
    if ($file['ok'] !== true)
    {
        return;
    }

    header('Content-Type: application/gzip');
    header('Content-Disposition: attachment; filename="' . $file['name'] . '"'); // The name is one this file made.
    header('Content-Length: ' . $file['bytes']);
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');
    readfile($file['path']); // Sent in pieces by PHP.
}

/**
 * Delete backups whose seven days have passed (D-126). Only folders with this
 * file's own names are touched, and only the plain files inside them.
 *
 * @param  string   $copyRoot The copy's top folder.
 * @param  int|null $now      The time, for tests.
 * @return array{removed: int, failed: int}
 */
function g2ml_backupDeleteExpired(string $copyRoot, ?int $now = null): array
{
    if ($now === null)
    {
        $now = time();
    }

    // Count what is removed and what could not be.
    $report = array('removed' => 0, 'failed' => 0);
    $found  = glob(g2ml_backupBaseFolder($copyRoot) . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR);

    // Nothing to remove when the backup folders could not be listed.
    if (!is_array($found))
    {
        return $report;
    }

    foreach ($found as $folder)
    {
        if (g2ml_backupRunFolder($copyRoot, basename($folder)) === '' || is_link($folder)) // Not one of ours.
        {
            continue;
        }

        // Read the record of this backup.
        $state = g2ml_backupReadState($folder);

        if ($state !== null)
        {
            $expires = g2ml_backupExpiresAt($state);
        }
        else // No readable record: go by the folder's own age.
        {
            $expires = (int) filemtime($folder) + G2ML_BACKUP_KEEP_SECONDS;
        }

        // Leave the backup alone while it has not yet expired.
        if ($expires > $now)
        {
            continue;
        }

        $lock = g2ml_backupLock($folder); // Never under a working request.

        // Skip a backup that a working request is using.
        if ($lock === null)
        {
            continue;
        }

        foreach (scandir($folder) as $entry) // Every file, hidden ones too.
        {
            $path = $folder . DIRECTORY_SEPARATOR . $entry;

            if ($entry !== '.' && $entry !== '..' && (is_file($path) || is_link($path)))
            {
                @unlink($path); // A link is removed, never followed.
            }
        }

        // Release the lock before removing the folder.
        fclose($lock);

        // Remove the empty folder and count whether it worked.
        if (@rmdir($folder))
        {
            $report['removed']++;
        }
        else
        {
            $report['failed']++;
        }
    }

    return $report;
}
