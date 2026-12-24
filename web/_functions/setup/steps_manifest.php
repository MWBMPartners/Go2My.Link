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
 * Go2My.Link — The list of database steps (piece W2 of the install and upgrade
 * plan, issue #383; decisions D-121, D-125 to D-130, D-133)
 * ============================================================================
 *
 * web/_sql/steps.json lists every SQL file the install and upgrade wizard may
 * run: the schema, stored procedure, seed and migration files, the old-data
 * move files and the two read-only checks of that move. Each file is listed
 * exactly once. This library has three jobs:
 *
 *   1. READ AND CHECK the list (g2ml_stepsLoad, g2ml_stepsValidate): every
 *      entry has every field with an allowed value, no file is listed twice,
 *      every file listed exists, every SQL file in the step folders is listed,
 *      and the order is the one the wizard needs.
 *
 *   2. GIVE THE ORDERED STEPS FOR A MODE (g2ml_stepsForMode):
 *        'fresh'      a new installation: schema, then procedures, then seeds;
 *        'upgrade'    an existing database: migrations, then procedures, then
 *                     seeds (each only if the entry says it is for upgrades);
 *        'test-copy'  the same as 'upgrade', but only the steps marked
 *                     sharedSafe, because a test copy shares the live database
 *                     (D-029) and may never change a live row;
 *        'data-move'  the old MWlink data move, in the order the command-line
 *                     program uses (D-128, D-134 decide who may start it).
 *      A step of kind 'action' (for example 052, which switches the clean-up
 *      on at launch, D-064) is in no mode: a person starts it on purpose.
 *
 *   3. LOOK AT A FILE WITHOUT RUNNING IT (g2ml_stepsScanFile) and compare what
 *      it does with what its entry claims (g2ml_stepsCheckEntryAgainstScan).
 *      This is what lets a test prove that a file marked sharedSafe holds no
 *      UPDATE, DELETE, REPLACE or "ON DUPLICATE KEY UPDATE" that changes a
 *      value, and that every dangerous statement is in a file whose entry
 *      allows it by name.
 *
 * NOTHING HERE RUNS SQL OR NEEDS A DATABASE. The reading of SQL text is done by
 * web/_functions/setup/sql_runner.php (piece W1), which is loaded here and
 * used as it is.
 *
 * WHAT THE SCAN CANNOT KNOW. It reads statements; it does not know the data.
 * So "rerunnable" is proved by the scan only for the shape of a file (no
 * CREATE TABLE without IF NOT EXISTS, no unguarded ALTER TABLE ... ADD, no
 * procedure created without first dropping it). Whenever a rerunnable file
 * also changes or removes rows, or adds rows with a plain INSERT, its entry
 * must say in words why a second run is still safe ('rerunnableBecause'),
 * and a person reviews that sentence. A statement built in a variable and run
 * with PREPARE is read only when its text is written out in the file in
 * quotes; anything built some other way is invisible to the scan, so every
 * file that uses PREPARE must allow 'dynamic_sql' by name.
 *
 * Each step's identity, used by the ledger (piece W3), is its kind, a colon and
 * its file name without the folder and without ".sql", for example
 * "migration:056_terms_acceptance". That is the same rule as
 * g2ml_ledgerStepID() in web/_functions/setup/ledger.php.
 *
 * TWO DIFFERENT QUESTIONS, TWO DIFFERENT FIELDS. Do not mix them up:
 *
 *   'sharedSafe' answers "does this step only ADD?": it adds tables, columns,
 *   indexes or rows and never changes or removes a row that is already
 *   there. It is the test for a test copy (D-029), which shares the live
 *   database and may never change a live row.
 *
 *   'automaticallyApplicable' answers "may this step be applied BY ITSELF,
 *   with no person choosing to?" (the optional automatic steps of piece W9).
 *   That needs more than adding: a step that only adds can still change what
 *   live visitors see or start something that cannot be undone. Seeds 098
 *   and 099 only add settings, but those settings start deletions; migration
 *   049 only adds plan rows, but the live site reads them at once. So it is
 *   true only for a step that is sharedSafe, leaves existing rows alone, and
 *   writes to no table except new ones it creates itself or the wording table
 *   (new wording only shows where code asks for that exact key). The scan
 *   checks that last part.
 *
 * WHAT ELSE EACH ENTRY SAYS (see g2ml_stepsValidateEntry for every rule):
 *
 *   'probe' is a read-only check that tells whether a step has already been
 *   applied to a database that has no ledger yet (adoption, and a step found
 *   stuck half-way). It is never free SQL: it is a list of one or more checks
 *   from the fixed set in g2ml_stepsProbeChecks(), and the step counts as
 *   applied only when EVERY check in the list holds. 'probeBecause' says in
 *   words what the probe proves, and why when there is none. A step that is
 *   not safe to repeat, or that changes or removes existing data, must have
 *   one. This file only checks the probe's shape; the plan engine (W4) runs it.
 *
 *   'touches' lists the tables the step writes to (adds to, changes, removes
 *   from, alters or creates), so the backup before it can be sized. The scan
 *   works it out from the SQL, and the entry must list at least those.
 *
 *   'rerunAfterCode' marks a step that must run a SECOND time once the new
 *   code is in place (migration 044: run it, upload the code, re-import the
 *   procedures, run it again, or links made in between answer "not found" on
 *   g2my.link). The upgrade list then holds that second run as a step of its
 *   own, in the after-code phase, with its own identity in the ledger.
 *
 *   'needsMaintenance' marks a step that needs link-making paused from its
 *   first run until the new code is in place.
 *
 *   'after' names files that must run first when both are in the same run.
 *   A file name in 'after' ALWAYS means the FIRST run of that file. A step
 *   that runs a second time (rerunAfterCode) has a second run with its own
 *   identity; no 'after' list can name it, because the list holds file names
 *   and the second run is not a file. The second run's own 'after' list names
 *   its first run and the procedures re-imported between (every one of them
 *   comes earlier in the list), so the order can never loop. The tests check
 *   that for every mode (g2ml_stepsAfterCycle()).
 *   A data-move file may also name an upgrade migration whose column it uses
 *   (for example data move 004 needs migration 044's sharedShortCode): on an
 *   existing database that migration must already be applied, which the plan
 *   engine (W4) checks in the ledger before the data move starts.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #383 (W2)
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

require_once __DIR__ . DIRECTORY_SEPARATOR . 'sql_runner.php'; // The SQL reader and the safety scan (W1).

// ============================================================================
// 0. THE ALLOWED VALUES
// ============================================================================

/**
 * The kinds of step. The same list as the ledger's (W3).
 *
 * @return array<int, string>
 */
function g2ml_stepsKinds(): array
{
    return array('schema', 'procedure', 'seed', 'migration', 'data-move', 'action'); // Fixed list.
}

/**
 * Which kind of database a step is for: a new one, an existing one, or both.
 *
 * @return array<int, string>
 */
function g2ml_stepsWhenValues(): array
{
    return array('fresh', 'upgrade', 'both'); // Fixed list.
}

/**
 * When, compared with the arrival of the new code, a step should run during
 * an upgrade. 'before-code': the new code needs it (it must be in place before
 * the new files go live). 'after-code': it would show or do something the old
 * code cannot handle, so it waits for the new code. 'any': either.
 *
 * @return array<int, string>
 */
function g2ml_stepsPhaseValues(): array
{
    return array('before-code', 'after-code', 'any'); // Fixed list.
}

/**
 * What a step does to rows that are already in the database.
 * 'untouched': nothing. 'changes': it changes values in existing rows (UPDATE,
 * REPLACE, or "ON DUPLICATE KEY UPDATE" that sets a value). 'removes': it
 * deletes rows or a column.
 *
 * @return array<int, string>
 */
function g2ml_stepsExistingDataValues(): array
{
    return array('untouched', 'changes', 'removes'); // Fixed list.
}

/**
 * The modes g2ml_stepsForMode() understands.
 *
 * @return array<int, string>
 */
function g2ml_stepsModes(): array
{
    return array('fresh', 'upgrade', 'test-copy', 'data-move'); // Fixed list.
}

/**
 * The folders under web/_sql whose .sql files are steps, and the kinds an entry
 * for a file in each may have. '' is web/_sql itself (the two read-only checks
 * of the old-data move). migrations_undo is NOT a step folder: undo files stay
 * off the server and are never run by the wizard (#340).
 *
 * @return array<string, array<int, string>>
 */
function g2ml_stepsFolderKinds(): array
{
    return array(
        'schema'     => array('schema'),                          // Tables for a new database.
        'procedures' => array('procedure'),                       // Stored procedures.
        'seeds'      => array('seed'),                            // Rows a database needs.
        'migrations' => array('migration', 'data-move', 'action'), // Changes to an existing database.
        ''           => array('data-move'),                       // The data move's two checks.
    );
}

/**
 * The scan's categories that CHANGE or REMOVE something that is already there,
 * or that the scan cannot see into. Every one found in a file must be named in
 * its entry's 'allows' list, and a file with any of them can never be
 * sharedSafe. Each name with a plain description.
 *
 * @return array<string, string>
 */
function g2ml_stepsChangeCategories(): array
{
    return array(
        'update'               => 'An UPDATE: changes values in existing rows.',
        'update_without_where' => 'An UPDATE with no WHERE: may change every row.',
        'delete'               => 'A DELETE: removes rows.',
        'delete_without_where' => 'A DELETE with no WHERE: may remove every row.',
        'replace'              => 'A REPLACE: deletes a row and writes a new one.',
        'on_duplicate_update'  => 'An INSERT whose ON DUPLICATE KEY UPDATE sets a value in a row that is already there.',
        'alter_drop_column'    => 'An ALTER TABLE that removes a column and everything in it.',
        'alter_drop_other'     => 'An ALTER TABLE or DROP INDEX that removes an index, key or check.',
        'alter_change'         => 'An ALTER TABLE that changes a column or the table itself (not only adds).',
        'alter_comment'        => 'An ALTER TABLE that changes only the description of a table.',
        'alter_database'       => 'An ALTER DATABASE: changes the database defaults.',
        'replace_view'         => 'A CREATE OR REPLACE VIEW: replaces a shared view.',
        'replace_routine'      => 'A stored procedure or function dropped and created again, and left in place: replaces the one the live site uses.',
        'drop_routine'         => 'A DROP of a stored procedure or function that this file did not create.',
        'drop_table'           => 'A DROP TABLE: removes a table and everything in it.',
        'drop_database'        => 'A DROP DATABASE: removes a whole database.',
        'truncate'             => 'A TRUNCATE: empties a table.',
        'dynamic_sql'          => 'A PREPARE: runs a statement built at run time, which the scan reads only when its text is written out in the file.',
        'unknown_statement'    => 'A statement the scan does not recognise.',
        'grant'                => 'A GRANT: gives a database user new rights.',
        'file_access'          => 'Reads a file on the database server.',
        'load_data'            => 'Reads rows from a file.',
        'select_into_outfile'  => 'Writes query results to a file on the database server.',
    );
}

/**
 * The scan's categories that make a file fail when it is run a second time. A
 * file with any of them can never be marked rerunnable.
 *
 * @return array<string, string>
 */
function g2ml_stepsNonRepeatableCategories(): array
{
    return array(
        'create_table_unguarded'   => 'A CREATE TABLE without IF NOT EXISTS.',
        'create_view_unguarded'    => 'A CREATE VIEW without OR REPLACE.',
        'add_unguarded'            => 'An ALTER TABLE ... ADD or CREATE INDEX that is not guarded by a check first.',
        'create_routine_unguarded' => 'A stored procedure or function created without first dropping it.',
    );
}

/**
 * Categories that are not dangerous but cannot be shown safe to repeat by the
 * shape of the file alone. A rerunnable file with one of them must say why in
 * 'rerunnableBecause'.
 *
 * @return array<string, string>
 */
function g2ml_stepsNeedsReasonCategories(): array
{
    return array(
        'insert_plain' => 'An INSERT with neither IGNORE nor ON DUPLICATE KEY UPDATE: a second run may add the rows again unless the statement checks first.',
    );
}

/**
 * The checks a probe may use, each with the fields it needs. This is the whole
 * set: a probe can never hold SQL of its own, only these read-only questions.
 *
 *   'table'     a table exists ('table');
 *   'column'    a column exists ('table', 'column');
 *   'index'     an index or key exists ('table', 'index');
 *   'constraint' a named rule on a table exists, such as a CHECK ('table',
 *               'name'). For a step that adds a rule after its column, where
 *               'column' would be true although the rule is missing (#447);
 *   'indexColumn' an index or key exists AND has this column in it
 *               ('table', 'index', 'column'). For a step that keeps the
 *               index's NAME but changes the columns it covers, where 'index'
 *               would be true before the step ran as well as after it;
 *   'columnLength' a text column exists and holds at least this many
 *               characters ('table', 'column', 'length': a whole number from 1
 *               to 65535). For a step that only widens a column, where
 *               'column' would be true before the step ran as well as after
 *               it (#402);
 *   'procedure' a stored procedure exists ('name');
 *   'setting'   a row in tblSettings has this settingID, in any scope ('key');
 *   'wording'   a row in tblTranslations has this locale and key ('locale', 'key');
 *   'rowValue'  a row exists in a table whose columns hold exactly these
 *               values ('table', and 'where': column => value, where a value
 *               is text, a whole number, or null for "is empty (NULL)");
 *   'noRow'     the opposite of 'rowValue': it holds when NO row of the table
 *               has exactly these values (same fields as 'rowValue'). For a step
 *               whose last statement changes rows and leaves no object behind
 *               that a probe could look for. It holds only while no such row
 *               exists, so it can stop holding later for a reason that has
 *               nothing to do with the step; the step's 'probeBecause' says so.
 *
 * @return array<string, array<int, string>>
 */
function g2ml_stepsProbeChecks(): array
{
    return array(
        'table'     => array('table'),
        'column'    => array('table', 'column'),
        'index'     => array('table', 'index'),
        'constraint' => array('table', 'name'), // A named rule on a table (#447).
        'indexColumn' => array('table', 'index', 'column'),
        'columnLength' => array('table', 'column', 'length'),
        'procedure' => array('name'),
        'setting'   => array('key'),
        'wording'   => array('locale', 'key'),
        'rowValue'  => array('table', 'where'),
        'noRow'     => array('table', 'where'),
    );
}

/**
 * Whether a value is a plain database name (table, column, index or
 * procedure): letters, digits and underscores, not starting with a digit, at
 * most 64 characters (MySQL's limit). Nothing else can reach a probe.
 *
 * @param  mixed $value The value to test.
 * @return bool
 */
function g2ml_stepsIsName($value): bool
{
    if (!is_string($value)) // Names are text.
    {
        return false;
    }

    return (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $value) === 1); // The safe shape only.
}

/**
 * The read-only question for an 'indexColumn' probe check: does this index of
 * this table have this column in it? The plan engine (W4) runs the question
 * with a prepared statement. Only plain names reach it.
 *
 * @param  array<string, mixed> $check A check with 'table', 'index' and 'column'.
 * @return array{sql: string, types: string, values: array<int, string>}|null Null when the check is not sound.
 */
function g2ml_stepsIndexColumnQuery(array $check): ?array
{
    if (!isset($check['table'], $check['index'], $check['column'])) // All three are needed.
    {
        return null;
    }

    if (!g2ml_stepsIsName($check['table']) || !g2ml_stepsIsName($check['index']) || !g2ml_stepsIsName($check['column'])) // Plain names only.
    {
        return null;
    }

    return array(
        'sql'    => 'SELECT COUNT(*) AS `found` FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `INDEX_NAME` = ? AND `COLUMN_NAME` = ?',
        'types'  => 'sss',
        'values' => array((string) $check['table'], (string) $check['index'], (string) $check['column']),
    );
}

/**
 * The read-only question for a 'columnLength' probe check: does this column of
 * this table hold at least this many characters? The plan engine (W4) runs the
 * question with a prepared statement. Only plain names and a whole number from
 * 1 to 65535 reach it (#402).
 *
 * @param  array<string, mixed> $check A check with 'table', 'column' and 'length'.
 * @return array{sql: string, types: string, values: array<int, string|int>}|null Null when the check is not sound.
 */
function g2ml_stepsColumnLengthQuery(array $check): ?array
{
    if (!isset($check['table'], $check['column'], $check['length'])) // All three are needed.
    {
        return null;
    }

    if (!g2ml_stepsIsName($check['table']) || !g2ml_stepsIsName($check['column'])) // Plain names only.
    {
        return null;
    }

    if (!is_int($check['length']) || $check['length'] < 1 || $check['length'] > 65535) // A sensible whole number only.
    {
        return null;
    }

    return array(
        'sql'    => 'SELECT COUNT(*) AS `found` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` = ? AND `CHARACTER_MAXIMUM_LENGTH` >= ?',
        'types'  => 'ssi',
        'values' => array((string) $check['table'], (string) $check['column'], $check['length']),
    );
}

/**
 * Check one probe's shape. Returns plain sentences; empty means sound.
 *
 * @param  mixed  $probe The 'probe' value: null, or a list of checks.
 * @param  string $label How to name the entry in a sentence.
 * @return array<int, string>
 */
function g2ml_stepsProbeProblems($probe, string $label): array
{
    $errors = array(); // Sentences found so far.

    if ($probe === null) // No probe: allowed, the caller checks when it is not.
    {
        return $errors;
    }

    if (!is_array($probe) || !array_is_list($probe) || count($probe) === 0) // Must be a non-empty list.
    {
        $errors[] = $label . ' must have null or a list of one or more checks for "probe".';
        return $errors;
    }

    $checks = g2ml_stepsProbeChecks(); // The allowed checks.

    foreach ($probe as $number => $check) // Each check in the list.
    {
        $where = $label . ', probe check ' . ($number + 1); // For the sentences.

        if (!is_array($check) || !isset($check['check']) || !is_string($check['check']) || !isset($checks[$check['check']])) // Unknown kind.
        {
            $errors[] = $where . ' is not one of the allowed checks (' . implode(', ', array_keys($checks)) . ').';
            continue;
        }

        $needed = $checks[$check['check']]; // Its fields.

        foreach (array_keys($check) as $field) // No extra fields.
        {
            if ($field !== 'check' && !in_array($field, $needed, true)) // Not one of its fields.
            {
                $errors[] = $where . ' has an unknown field "' . (string) $field . '".';
            }
        }

        foreach ($needed as $field) // Every field it needs.
        {
            if (!array_key_exists($field, $check)) // Missing.
            {
                $errors[] = $where . ' has no "' . $field . '".';
            }
        }

        if (count($errors) > 0) // The value checks need the fields.
        {
            continue;
        }

        foreach (array('table', 'column', 'index', 'name') as $field) // The name fields.
        {
            if (isset($check[$field]) && !g2ml_stepsIsName($check[$field])) // Not a plain name.
            {
                $errors[] = $where . ' has a "' . $field . '" that is not a plain name.';
            }
        }

        if (array_key_exists('key', $check) && (!is_string($check['key']) || preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.\-]{0,189}$/', $check['key']) !== 1)) // A setting or wording key.
        {
            $errors[] = $where . ' has a "key" that is not a plain key (letters, digits, underscores, dots and dashes).';
        }

        if (array_key_exists('locale', $check) && (!is_string($check['locale']) || preg_match('/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/', $check['locale']) !== 1)) // A locale such as en-GB.
        {
            $errors[] = $where . ' has a "locale" that is not a language code such as en-GB.';
        }

        if (array_key_exists('length', $check) && (!is_int($check['length']) || $check['length'] < 1 || $check['length'] > 65535)) // A column size.
        {
            $errors[] = $where . ' has a "length" that is not a whole number from 1 to 65535.';
        }

        if ($check['check'] === 'rowValue' || $check['check'] === 'noRow') // The column values.
        {
            $values = $check['where']; // Column => value.

            if (!is_array($values) || count($values) === 0 || count($values) > 4 || array_is_list($values)) // An object with 1 to 4 columns.
            {
                $errors[] = $where . ' must have "where": an object of one to four columns and their values.';
                continue;
            }

            foreach ($values as $column => $value) // Each column and value.
            {
                if (!g2ml_stepsIsName((string) $column)) // The column must be a plain name.
                {
                    $errors[] = $where . ' names a column in "where" that is not a plain name.';
                }

                if ($value !== null && !is_int($value) && !is_string($value)) // Only text, whole numbers or null.
                {
                    $errors[] = $where . ' has a value in "where" that is not text, a whole number or null.';
                }
                elseif (is_string($value) && strlen($value) > 10000) // Kept to a sane size.
                {
                    $errors[] = $where . ' has a value in "where" longer than 10000 bytes.';
                }
            }
        }
    }

    return $errors;
}

/**
 * The identity the ledger gives the SECOND run of a step marked
 * 'rerunAfterCode' (see the top of this file): the step's own identity with
 * ":again-after-code" on the end, so the two runs have a row each.
 *
 * @param  string $kind The step's kind.
 * @param  string $file The file, relative to web/_sql.
 * @return string
 */
function g2ml_stepsSecondRunStepID(string $kind, string $file): string
{
    return g2ml_stepsStepID($kind, $file) . ':again-after-code'; // For example "migration:044_shared_g2my_codes:again-after-code".
}

// ============================================================================
// 1. READ AND CHECK THE LIST
// ============================================================================

/**
 * The folder that holds the SQL files (web/_sql), with no slash on the end.
 *
 * @return string
 */
function g2ml_stepsSqlRoot(): string
{
    return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_sql'; // web/_functions/setup -> web/_sql.
}

/**
 * The path of the list itself.
 *
 * @return string
 */
function g2ml_stepsManifestPath(): string
{
    return g2ml_stepsSqlRoot() . DIRECTORY_SEPARATOR . 'steps.json'; // Beside the SQL folders.
}

/**
 * The identity of a step, as the ledger stores it: kind, a colon, and the file
 * name without its folder and without ".sql".
 *
 * @param  string $kind The step's kind.
 * @param  string $file The file, relative to web/_sql.
 * @return string
 */
function g2ml_stepsStepID(string $kind, string $file): string
{
    $name = basename(str_replace('\\', '/', $file)); // No folder.

    if (strlen($name) > 4 && strcasecmp(substr($name, -4), '.sql') === 0) // Ends in .sql.
    {
        $name = substr($name, 0, -4); // Leave it off.
    }

    return $kind . ':' . $name; // For example "seed:003_default_settings".
}

/**
 * Read the list from disk and check it. Never throws.
 *
 * The answer: 'ok' (true only when the file was read and every check passed),
 * 'manifest' (the decoded list, or an empty array when it could not be read)
 * and 'errors' (plain sentences; empty when ok).
 *
 * @param  string $path    The list's path; '' means the usual one.
 * @param  string $sqlRoot The SQL folder; '' means the usual one.
 * @return array{ok: bool, manifest: array<string, mixed>, errors: array<int, string>}
 */
function g2ml_stepsLoad(string $path = '', string $sqlRoot = ''): array
{
    if ($path === '') // No path given.
    {
        $path = g2ml_stepsManifestPath(); // Use the usual one.
    }

    if ($sqlRoot === '') // No folder given.
    {
        $sqlRoot = g2ml_stepsSqlRoot(); // Use the usual one.
    }

    if (!is_file($path) || !is_readable($path)) // Missing or unreadable.
    {
        return array('ok' => false, 'manifest' => array(), 'errors' => array('The list of database steps could not be read.'));
    }

    $text = file_get_contents($path); // The whole list.

    if ($text === false) // Reading failed after all.
    {
        return array('ok' => false, 'manifest' => array(), 'errors' => array('The list of database steps could not be read.'));
    }

    // https://www.php.net/manual/en/function.json-decode.php
    $decoded = json_decode($text, true, 32); // Objects become arrays.

    if (!is_array($decoded)) // Not JSON, or not an object.
    {
        return array('ok' => false, 'manifest' => array(), 'errors' => array('The list of database steps is not valid JSON.'));
    }

    $errors = g2ml_stepsValidate($decoded, $sqlRoot); // Every check below.

    return array('ok' => (count($errors) === 0), 'manifest' => $decoded, 'errors' => $errors);
}

/**
 * Check a decoded list. Returns plain sentences, one per problem; an empty
 * array means it is sound. Reads the folder to see which files exist; runs
 * nothing and does not read the SQL inside the files (the scan does that).
 *
 * @param  array<string, mixed> $manifest The decoded list.
 * @param  string               $sqlRoot  The SQL folder.
 * @return array<int, string>
 */
function g2ml_stepsValidate(array $manifest, string $sqlRoot): array
{
    $errors = array(); // Sentences found so far.

    if (!isset($manifest['manifestVersion']) || $manifest['manifestVersion'] !== 1) // Only version 1 is understood.
    {
        $errors[] = 'The list must say "manifestVersion": 1.';
    }

    if (!isset($manifest['steps']) || !is_array($manifest['steps']) || !array_is_list($manifest['steps'])) // Steps must be a list.
    {
        $errors[] = 'The list must have "steps", a list of entries.';
        return $errors; // Nothing more can be checked.
    }

    $folderKinds = g2ml_stepsFolderKinds(); // Which kinds each folder may hold.
    $seenFiles   = array();                 // File => position, to find repeats.
    $seenIDs     = array();                 // Step identity => file, to find clashes.

    foreach ($manifest['steps'] as $position => $entry) // Each entry in turn.
    {
        $label = 'Entry ' . ($position + 1); // Counted from 1 for people.

        if (!is_array($entry)) // Must be an object.
        {
            $errors[] = $label . ' is not an object.';
            continue;
        }

        $entryErrors = g2ml_stepsValidateEntry($entry, $label); // Field checks.

        foreach ($entryErrors as $sentence) // Keep each one.
        {
            $errors[] = $sentence;
        }

        if (!isset($entry['file']) || !is_string($entry['file'])) // Nothing more without a file name.
        {
            continue;
        }

        $file = $entry['file']; // Relative to web/_sql.

        if (isset($seenFiles[$file])) // Listed before.
        {
            $errors[] = 'The file ' . $file . ' is listed more than once.';
        }

        $seenFiles[$file] = $position; // Remember it.

        if (!is_file($sqlRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $file))) // Must exist.
        {
            $errors[] = 'The file ' . $file . ' is listed but does not exist.';
        }

        $folder = ''; // The folder part of the name.
        $slash  = strrpos($file, '/'); // Last slash, if any.

        if ($slash !== false) // In a folder.
        {
            $folder = substr($file, 0, $slash); // For example "seeds".
        }

        if (!isset($folderKinds[$folder])) // Not a step folder.
        {
            $errors[] = 'The file ' . $file . ' is not in a step folder (schema, procedures, seeds, migrations or web/_sql itself).';
        }
        elseif (isset($entry['kind']) && is_string($entry['kind']) && !in_array($entry['kind'], $folderKinds[$folder], true)) // Kind does not fit the folder.
        {
            $errors[] = 'The file ' . $file . ' has a kind its folder cannot hold.';
        }

        if (isset($entry['kind']) && is_string($entry['kind'])) // Identity needs the kind.
        {
            $stepID = g2ml_stepsStepID($entry['kind'], $file); // As the ledger stores it.

            if (isset($seenIDs[$stepID])) // Two files, one identity.
            {
                $errors[] = 'The files ' . $seenIDs[$stepID] . ' and ' . $file . ' would have the same step identity.';
            }

            $seenIDs[$stepID] = $file; // Remember it.
        }
    }

    // Every SQL file in a step folder must be listed.
    foreach (g2ml_stepsFilesOnDisk($sqlRoot) as $file) // Each file found.
    {
        if (!isset($seenFiles[$file])) // Not in the list.
        {
            $errors[] = 'The file ' . $file . ' is not in the list of database steps.';
        }
    }

    // Every "after" must name a listed file.
    foreach ($manifest['steps'] as $entry) // Each entry again.
    {
        if (!is_array($entry) || !isset($entry['after']) || !is_array($entry['after']) || !isset($entry['file']) || !is_string($entry['file'])) // Already reported.
        {
            continue;
        }

        foreach ($entry['after'] as $before) // Each file this one needs first.
        {
            if (!is_string($before) || !isset($seenFiles[$before])) // Unknown file.
            {
                $errors[] = 'The file ' . $entry['file'] . ' says it comes after a file that is not in the list.';
            }
            elseif ($before === $entry['file']) // Itself.
            {
                $errors[] = 'The file ' . $entry['file'] . ' says it comes after itself.';
            }
        }
    }

    if (count($errors) > 0) // The order checks need a sound list.
    {
        return $errors;
    }

    foreach (g2ml_stepsOrderProblems($manifest) as $sentence) // Order checks.
    {
        $errors[] = $sentence;
    }

    return $errors;
}

/**
 * Check one entry's fields. Every field is required, so a reader of the list
 * never has to guess a default.
 *
 * @param  array<string, mixed> $entry The entry.
 * @param  string               $label How to name it in a sentence.
 * @return array<int, string>
 */
function g2ml_stepsValidateEntry(array $entry, string $label): array
{
    $errors = array(); // Sentences found so far.
    $fields = array(
        'file', 'kind', 'when', 'rerunnable', 'rerunnableBecause', 'sharedSafe', 'automaticallyApplicable',
        'phase', 'rerunAfterCode', 'needsMaintenance', 'existingData', 'allows', 'allowsBecause',
        'probe', 'probeBecause', 'touches', 'after', 'note',
    ); // All required.

    foreach ($fields as $field) // Each required field.
    {
        if (!array_key_exists($field, $entry)) // Missing.
        {
            $errors[] = $label . ' has no "' . $field . '".';
        }
    }

    foreach (array_keys($entry) as $field) // Each field present.
    {
        if (!in_array($field, $fields, true)) // Not one we know.
        {
            $errors[] = $label . ' has an unknown field "' . (string) $field . '".';
        }
    }

    if (count($errors) > 0) // Value checks need every field.
    {
        return $errors;
    }

    if (isset($entry['file']) && is_string($entry['file']) && $entry['file'] !== '') // Name the file from now on.
    {
        $label = 'The entry for ' . $entry['file'];
    }

    if (!is_string($entry['file']) || preg_match('#^(?:[a-z_]+/)?[A-Za-z0-9_]+\.sql$#', $entry['file']) !== 1) // A plain relative name.
    {
        $errors[] = $label . ' must name a .sql file relative to web/_sql, with forward slashes.';
    }

    if (!is_string($entry['kind']) || !in_array($entry['kind'], g2ml_stepsKinds(), true)) // Known kind.
    {
        $errors[] = $label . ' has a kind that is not allowed.';
    }

    if (!is_string($entry['when']) || !in_array($entry['when'], g2ml_stepsWhenValues(), true)) // Known "when".
    {
        $errors[] = $label . ' has a "when" that is not allowed.';
    }

    if (!is_bool($entry['rerunnable'])) // true or false.
    {
        $errors[] = $label . ' must say true or false for "rerunnable".';
    }

    if (!is_string($entry['rerunnableBecause'])) // Text, maybe empty.
    {
        $errors[] = $label . ' must have text (maybe empty) for "rerunnableBecause".';
    }
    elseif ($entry['rerunnable'] === false && $entry['rerunnableBecause'] !== '') // A reason only makes sense for a yes.
    {
        $errors[] = $label . ' gives a reason it can run again but is marked not rerunnable.';
    }

    if (!is_bool($entry['sharedSafe'])) // true or false.
    {
        $errors[] = $label . ' must say true or false for "sharedSafe".';
    }

    if (!is_string($entry['phase']) || !in_array($entry['phase'], g2ml_stepsPhaseValues(), true)) // Known phase.
    {
        $errors[] = $label . ' has a phase that is not allowed.';
    }

    if (!is_string($entry['existingData']) || !in_array($entry['existingData'], g2ml_stepsExistingDataValues(), true)) // Known value.
    {
        $errors[] = $label . ' has an "existingData" that is not allowed.';
    }

    if (!is_array($entry['allows']) || !array_is_list($entry['allows'])) // A list.
    {
        $errors[] = $label . ' must have a list for "allows".';
    }
    else
    {
        // The list of kinds can grow (W1's scan may report new kinds), so any
        // name of the right shape is accepted here; the scan test then checks
        // that the names allowed are exactly the kinds the file holds.
        foreach ($entry['allows'] as $category) // Each allowed name.
        {
            if (!is_string($category) || preg_match('/^[a-z][a-z0-9_]*$/', $category) !== 1) // Not a kind name.
            {
                $errors[] = $label . ' allows something that is not a kind name.';
            }
        }

        if (count($entry['allows']) !== count(array_unique($entry['allows'], SORT_REGULAR))) // Repeats.
        {
            $errors[] = $label . ' names a category twice in "allows".';
        }

        if (!is_string($entry['allowsBecause'])) // Text, maybe empty.
        {
            $errors[] = $label . ' must have text (maybe empty) for "allowsBecause".';
        }
        elseif (count($entry['allows']) > 0 && trim($entry['allowsBecause']) === '') // Every allowance needs a reason.
        {
            $errors[] = $label . ' allows changing or dangerous statements, so it must say why in "allowsBecause".';
        }
        elseif (count($entry['allows']) === 0 && $entry['allowsBecause'] !== '') // A reason for nothing.
        {
            $errors[] = $label . ' gives a reason in "allowsBecause" but allows nothing.';
        }
    }

    if (!is_array($entry['after']) || !array_is_list($entry['after'])) // A list.
    {
        $errors[] = $label . ' must have a list for "after".';
    }

    if (!is_string($entry['note']) || trim($entry['note']) === '') // Something for a person to read.
    {
        $errors[] = $label . ' must have a note.';
    }

    // Combinations that can never be right.
    if (is_string($entry['kind']) && is_bool($entry['sharedSafe']) && $entry['sharedSafe'] === true && in_array($entry['kind'], array('procedure', 'data-move', 'action'), true)) // Never from a test copy.
    {
        $errors[] = $label . ' is a ' . $entry['kind'] . ' and so cannot be sharedSafe.';
    }

    if (is_string($entry['kind']) && $entry['kind'] === 'schema' && $entry['when'] !== 'fresh') // Schema files build a new database only.
    {
        $errors[] = $label . ' is a schema file, which is only for a new database ("when": "fresh").';
    }

    if (is_string($entry['kind']) && $entry['kind'] === 'migration' && $entry['when'] !== 'upgrade') // Migrations change an existing database.
    {
        $errors[] = $label . ' is a migration, which is only for an existing database ("when": "upgrade").';
    }

    if (is_string($entry['existingData']) && $entry['existingData'] !== 'untouched' && is_bool($entry['sharedSafe']) && $entry['sharedSafe'] === true) // Changes cannot be shared-safe.
    {
        $errors[] = $label . ' changes or removes existing data and so cannot be sharedSafe.';
    }

    foreach (array('automaticallyApplicable', 'rerunAfterCode', 'needsMaintenance') as $field) // The three yes-or-no marks.
    {
        if (!is_bool($entry[$field])) // true or false.
        {
            $errors[] = $label . ' must say true or false for "' . $field . '".';
        }
    }

    // A step may apply itself only when it adds and nothing more (see the top
    // of this file; the scan checks which tables it writes to).
    if ($entry['automaticallyApplicable'] === true)
    {
        if ($entry['sharedSafe'] !== true || $entry['existingData'] !== 'untouched') // Must only add.
        {
            $errors[] = $label . ' may only be automaticallyApplicable when it is sharedSafe and leaves existing data untouched.';
        }

        if (!in_array($entry['kind'], array('migration', 'seed'), true) || $entry['when'] === 'fresh') // Only upgrade steps apply themselves.
        {
            $errors[] = $label . ' may only be automaticallyApplicable when it is a migration or seed used on an existing database.';
        }

        if ($entry['rerunAfterCode'] === true || $entry['needsMaintenance'] === true) // Needs a person at the switch.
        {
            $errors[] = $label . ' needs a second run or a pause, so it cannot be automaticallyApplicable.';
        }
    }

    if ($entry['rerunAfterCode'] === true && ($entry['kind'] !== 'migration' || $entry['rerunnable'] !== true)) // A second run must be safe.
    {
        $errors[] = $label . ' runs again after the code, so it must be a migration marked rerunnable.';
    }

    // The probe: its shape, and whether one is needed.
    foreach (g2ml_stepsProbeProblems($entry['probe'], $label) as $sentence) // Shape problems.
    {
        $errors[] = $sentence;
    }

    if (!is_string($entry['probeBecause'])) // Text, maybe empty.
    {
        $errors[] = $label . ' must have text (maybe empty) for "probeBecause".';
    }
    elseif ($entry['probe'] === null && trim($entry['probeBecause']) === '') // No probe: say why.
    {
        $errors[] = $label . ' has no probe, so it must say why in "probeBecause".';
    }

    if ($entry['probe'] === null && ($entry['rerunnable'] === false || $entry['existingData'] !== 'untouched')) // Must be able to tell it has run.
    {
        $errors[] = $label . ' is not safe to repeat or changes existing data, so it must have a probe.';
    }

    // The tables it writes to: plain names, each once.
    if (!is_array($entry['touches']) || !array_is_list($entry['touches'])) // A list.
    {
        $errors[] = $label . ' must have a list for "touches".';
    }
    else
    {
        $seen = array(); // Lower-case names seen.

        foreach ($entry['touches'] as $table) // Each table.
        {
            if (!g2ml_stepsIsName($table)) // Not a plain name.
            {
                $errors[] = $label . ' names something in "touches" that is not a plain table name.';
                continue;
            }

            if (isset($seen[strtolower($table)])) // Twice (names are compared without regard to capitals).
            {
                $errors[] = $label . ' names the table ' . $table . ' twice in "touches".';
            }

            $seen[strtolower($table)] = true; // Remember it.
        }
    }

    return $errors;
}

/**
 * Every .sql file in the step folders, relative to web/_sql with forward
 * slashes, sorted. migrations_undo and any other folder are left out.
 *
 * @param  string $sqlRoot The SQL folder.
 * @return array<int, string>
 */
function g2ml_stepsFilesOnDisk(string $sqlRoot): array
{
    $found = array(); // Relative names.

    foreach (array_keys(g2ml_stepsFolderKinds()) as $folder) // Each step folder.
    {
        $directory = $sqlRoot; // web/_sql itself for ''.

        if ($folder !== '') // A subfolder.
        {
            $directory = $sqlRoot . DIRECTORY_SEPARATOR . $folder;
        }

        $files = glob($directory . DIRECTORY_SEPARATOR . '*.sql'); // Only this folder, not below it.

        if ($files === false) // Could not list it.
        {
            continue;
        }

        foreach ($files as $path) // Each file.
        {
            $prefix = ''; // No folder for web/_sql itself.

            if ($folder !== '') // A subfolder.
            {
                $prefix = $folder . '/';
            }

            $found[] = $prefix . basename($path); // For example "seeds/003_default_settings.sql".
        }
    }

    sort($found, SORT_STRING); // Stable order.

    return $found;
}

/**
 * The folder part of a relative file name ('' for web/_sql itself).
 *
 * @param  string $file The relative name.
 * @return string
 */
function g2ml_stepsFolderOf(string $file): string
{
    $slash = strrpos($file, '/'); // Last slash.

    if ($slash === false) // No folder.
    {
        return '';
    }

    return substr($file, 0, $slash); // Up to the slash.
}

/**
 * Check the order of the list. The list is kept in a fixed reading order, so
 * that a person can find a file and a new one has one right place:
 *
 *   1. schema/, then procedures/, then seeds/, then the migrations of kind
 *      migration or action, each in file-name order;
 *   2. then the data move (kind data-move), in the order it runs.
 *
 * And for every mode, each file named in an entry's "after" that is in the
 * same mode's list comes earlier in that list.
 *
 * @param  array<string, mixed> $manifest A list that passed the field checks.
 * @return array<int, string>
 */
function g2ml_stepsOrderProblems(array $manifest): array
{
    $errors   = array(); // Sentences found so far.
    $rank     = array('schema' => 1, 'procedures' => 2, 'seeds' => 3, 'migrations' => 4); // Group order.
    $lastRank = 0;  // The group of the previous entry.
    $lastFile = ''; // The previous entry's file, within the group.
    $inMove   = false; // True once the data-move group has started.

    foreach ($manifest['steps'] as $entry) // In list order.
    {
        $file = $entry['file']; // Relative name.

        if ($entry['kind'] === 'data-move') // The last group.
        {
            $inMove = true;
            continue; // Its own order is checked against the move program by the tests.
        }

        if ($inMove === true) // Something after the data move.
        {
            $errors[] = 'The file ' . $file . ' comes after the data-move files; the data move must be last in the list.';
            continue;
        }

        $folder = g2ml_stepsFolderOf($file); // Its group.
        $now    = 0; // Its group's position.

        if (isset($rank[$folder])) // A known group.
        {
            $now = $rank[$folder];
        }

        if ($now < $lastRank) // Groups out of order.
        {
            $errors[] = 'The file ' . $file . ' is in the wrong group: the list goes schema, procedures, seeds, migrations, then the data move.';
        }
        elseif ($now === $lastRank && strcmp($file, $lastFile) <= 0) // Names out of order within a group.
        {
            $errors[] = 'The file ' . $file . ' is out of file-name order; it belongs before ' . $lastFile . '.';
        }

        $lastRank = $now;  // Remember for the next one.
        $lastFile = $file; // Remember for the next one.
    }

    foreach (g2ml_stepsModes() as $mode) // Each mode's own order.
    {
        $answer = g2ml_stepsForMode($manifest, $mode); // The ordered steps.

        if ($answer['ok'] !== true) // Cannot happen for a checked list; reported anyway.
        {
            $errors[] = 'The steps for the mode ' . $mode . ' could not be listed.';
            continue;
        }

        $positions = array(); // File => position in this mode.

        foreach ($answer['steps'] as $index => $step) // Number them.
        {
            if (!isset($positions[$step['file']])) // The first run counts: a second run comes later on purpose.
            {
                $positions[$step['file']] = $index;
            }
        }

        foreach ($answer['steps'] as $index => $step) // Check each one's "after".
        {
            foreach ($step['after'] as $before) // Each file needed first.
            {
                if (isset($positions[$before]) && $positions[$before] > $index) // Present but later.
                {
                    $errors[] = 'In the mode ' . $mode . ', ' . $step['file'] . ' would run before ' . $before . ', which it needs first.';
                }
            }
        }
    }

    foreach (g2ml_stepsModes() as $mode) // No mode's order may loop.
    {
        $answer = g2ml_stepsForMode($manifest, $mode);

        // Only a mode whose steps could be put in order can be checked for a circle; report the one found.
        if ($answer['ok'] === true)
        {
            $loop = g2ml_stepsAfterCycle($answer['steps']);

            // A non-empty answer is the path of the circle, so report it.
            if ($loop !== '')
            {
                $errors[] = 'In the mode ' . $mode . ', the "after" lists go in a circle: ' . $loop . '.';
            }
        }
    }

    return $errors;
}

/**
 * Look for a circle in the "after" lists of one mode's steps. A file name in an
 * "after" list means the FIRST run of that file (see the top of this file), so
 * a second run never counts as the thing something else comes after. Every
 * step also has an edge to what it comes after; a circle is a step that, by
 * following those edges, comes back to itself.
 *
 * @param  array<int, array<string, mixed>> $steps The steps of one mode, from g2ml_stepsForMode().
 * @return string The step identities in the circle, or '' when there is none.
 */
function g2ml_stepsAfterCycle(array $steps): string
{
    $firstRun = array(); // File => identity of its first run.

    foreach ($steps as $step) // Find each file's first run.
    {
        if (!isset($firstRun[$step['file']])) // The first one seen is the first run.
        {
            $firstRun[$step['file']] = $step['stepID'];
        }
    }

    $edges = array(); // Identity => identities it comes after.

    // Build the edges: for each step, the identities of the steps its "after" list names that run in this mode.
    foreach ($steps as $step)
    {
        $edges[$step['stepID']] = array();

        foreach ($step['after'] as $before)
        {
            if (isset($firstRun[$before])) // Present in this mode.
            {
                $edges[$step['stepID']][] = $firstRun[$before];
            }
        }
    }

    $state = array(); // Identity => 1 while being followed, 2 when finished.

    foreach (array_keys($edges) as $start) // Follow from each step, depth first.
    {
        if (isset($state[$start])) // Already followed from an earlier start.
        {
            continue;
        }

        $stack = array(array($start, 0)); // Pairs: identity, next edge to try.
        $path  = array();                 // The identities being followed.

        // Work on the entry on top of the stack: reach it, finish it, or follow its next edge.
        while (count($stack) > 0)
        {
            $top  = count($stack) - 1;
            $node = $stack[$top][0];

            if (!isset($state[$node])) // Just reached.
            {
                $state[$node] = 1;
                $path[]       = $node;
            }

            if ($stack[$top][1] >= count($edges[$node])) // Every edge tried.
            {
                $state[$node] = 2;
                array_pop($stack);
                array_pop($path);
                continue;
            }

            $next             = $edges[$node][$stack[$top][1]]; // The next one to follow.
            $stack[$top][1]   = $stack[$top][1] + 1;

            if (isset($state[$next]) && $state[$next] === 1) // Back to one being followed: a circle.
            {
                return implode(' -> ', $path) . ' -> ' . $next;
            }

            if (!isset($state[$next])) // Not seen yet.
            {
                $stack[] = array($next, 0);
            }
        }
    }

    return '';
}

// ============================================================================
// 2. THE ORDERED STEPS FOR A MODE
// ============================================================================

/**
 * The steps to run for a mode, in order. Each step is the entry from the list
 * with two keys added: 'stepID' (as the ledger stores it) and 'path' (the full
 * path of the file). Never throws.
 *
 *   'fresh'      kinds schema, procedure, seed whose "when" is fresh or both;
 *                schema first, then procedures, then seeds.
 *   'upgrade'    kinds migration, procedure, seed whose "when" is upgrade or
 *                both; migrations first (a procedure may read a column a
 *                migration adds, and seeds may need a migration's table),
 *                then procedures, then seeds.
 *   'test-copy'  the 'upgrade' steps that are sharedSafe.
 *   'data-move'  the kind data-move, in list order.
 * Within a kind, the list order is kept. Steps of kind 'action' are never
 * returned: a person starts them on purpose.
 *
 * Every step also gets 'run': 1. In 'upgrade' and 'test-copy', a step marked
 * 'rerunAfterCode' appears a SECOND time, straight after the procedures, as
 * its own step: 'run' 2, phase 'after-code', its own ledger identity from
 * g2ml_stepsSecondRunStepID(), and 'after' naming the step itself and every
 * procedure that has to be re-imported after it (DEPLOYMENT.md, migration
 * 044: run it, upload the code, re-import the procedures, run it again).
 *
 * This only says which steps exist for a mode. Which of them still need to run
 * is decided by the ledger (W3) and the plan engine (W4).
 *
 * @param  array<string, mixed> $manifest A list that passed g2ml_stepsValidate().
 * @param  string               $mode     One of g2ml_stepsModes().
 * @param  string               $sqlRoot  The SQL folder; '' means the usual one.
 * @return array{ok: bool, steps: array<int, array<string, mixed>>, error: string}
 */
function g2ml_stepsForMode(array $manifest, string $mode, string $sqlRoot = ''): array
{
    if ($sqlRoot === '') // No folder given.
    {
        $sqlRoot = g2ml_stepsSqlRoot(); // Use the usual one.
    }

    if (!in_array($mode, g2ml_stepsModes(), true)) // Unknown mode.
    {
        return array('ok' => false, 'steps' => array(), 'error' => 'That is not a mode the list of database steps knows.');
    }

    if (!isset($manifest['steps']) || !is_array($manifest['steps'])) // No steps at all.
    {
        return array('ok' => false, 'steps' => array(), 'error' => 'The list of database steps has no steps.');
    }

    // Which kinds, in which order, and which "when" values each mode takes.
    $kindOrder = array();   // Kinds in run order.
    $whenTaken = array();   // Allowed "when" values.
    $onlyShared = false;    // True for a test copy.

    if ($mode === 'fresh') // A new database.
    {
        $kindOrder = array('schema', 'procedure', 'seed');
        $whenTaken = array('fresh', 'both');
    }
    elseif ($mode === 'upgrade') // An existing database.
    {
        $kindOrder = array('migration', 'procedure', 'seed');
        $whenTaken = array('upgrade', 'both');
    }
    elseif ($mode === 'test-copy') // A test copy of an existing database.
    {
        $kindOrder  = array('migration', 'procedure', 'seed');
        $whenTaken  = array('upgrade', 'both');
        $onlyShared = true;
    }
    else // The old-data move.
    {
        $kindOrder = array('data-move');
        $whenTaken = array('fresh', 'upgrade', 'both');
    }

    $steps = array(); // The answer.

    foreach ($kindOrder as $kind) // One kind at a time, in run order.
    {
        foreach ($manifest['steps'] as $entry) // In list order.
        {
            if (!is_array($entry) || !isset($entry['kind'], $entry['when'], $entry['file'])) // Not a usable entry.
            {
                continue;
            }

            if ($entry['kind'] !== $kind || !in_array($entry['when'], $whenTaken, true)) // Not for this mode.
            {
                continue;
            }

            if ($onlyShared === true && (!isset($entry['sharedSafe']) || $entry['sharedSafe'] !== true)) // A test copy takes shared-safe steps only.
            {
                continue;
            }

            $step           = $entry; // A copy of the entry.
            $step['stepID'] = g2ml_stepsStepID($entry['kind'], (string) $entry['file']); // Ledger identity.
            $step['path']   = $sqlRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, (string) $entry['file']); // Full path.
            $step['run']    = 1; // The first (usually only) run.

            if (!isset($step['after']) || !is_array($step['after'])) // Keep the shape fixed for callers.
            {
                $step['after'] = array();
            }

            $steps[] = $step; // Add it.
        }

        if ($kind === 'procedure' && $mode !== 'fresh') // After the procedures of an upgrade: the second runs.
        {
            foreach (g2ml_stepsSecondRuns($steps) as $again) // Each step that runs again.
            {
                $steps[] = $again; // Add it.
            }
        }
    }

    return array('ok' => true, 'steps' => $steps, 'error' => '');
}

/**
 * The second runs to add after the procedures of an upgrade: one for each step
 * in the list so far that is marked 'rerunAfterCode' (see g2ml_stepsForMode).
 *
 * @param  array<int, array<string, mixed>> $steps The steps listed so far (migrations, then procedures).
 * @return array<int, array<string, mixed>>
 */
function g2ml_stepsSecondRuns(array $steps): array
{
    $again = array(); // The answer.

    foreach ($steps as $step) // Each step so far.
    {
        if (!isset($step['rerunAfterCode']) || $step['rerunAfterCode'] !== true || $step['run'] !== 1) // Not one that runs again.
        {
            continue;
        }

        $after = array($step['file']); // The first run comes first.

        foreach ($steps as $other) // Procedures that must be re-imported after the first run.
        {
            if ($other['kind'] === 'procedure' && in_array($step['file'], $other['after'], true)) // It needs the first run.
            {
                $after[] = $other['file'];
            }
        }

        $second           = $step; // A copy of the first run.
        $second['run']    = 2; // The second run.
        $second['phase']  = 'after-code'; // Once the new code is in place.
        $second['stepID'] = g2ml_stepsSecondRunStepID($step['kind'], (string) $step['file']); // Its own row in the ledger.
        $second['after']  = $after; // What must have run first.
        $again[]          = $second; // Add it.
    }

    return $again;
}

// ============================================================================
// 3. LOOKING AT A FILE WITHOUT RUNNING IT
// ============================================================================

/**
 * Return the statement text with every quoted text emptied and every ordinary
 * comment removed, but with names in backticks KEPT (the scan of W1 empties
 * them too, which hides the name of a procedure or a column). Executable
 * comments keep their inside. Not upper-cased. Used to read routine names and
 * the columns an ON DUPLICATE KEY UPDATE sets.
 *
 * @param  string $sql One statement.
 * @return string
 */
function g2ml_stepsMaskKeepNames(string $sql): string
{
    return g2ml_sqlMaskKeepNames($sql); // The one copy lives in sql_runner.php (W1).
}

/**
 * Read a name that may be in backticks: `name`, or a bare name. Returns it
 * lower-cased without backticks, or '' when there is none.
 *
 * @param  string $text Text starting with the name (spaces allowed before it).
 * @return string
 */
function g2ml_stepsReadName(string $text): string
{
    if (preg_match('/^\s*(?:`((?:[^`]|``)+)`|([A-Za-z0-9_$]+))/', $text, $matches) !== 1) // A name at the start.
    {
        return '';
    }

    if (isset($matches[2])) // A bare name (a matched group is never empty here: the pattern needs one or more characters).
    {
        return strtolower($matches[2]);
    }

    return strtolower(str_replace('``', '`', $matches[1])); // A quoted name.
}

/**
 * The columns an INSERT's ON DUPLICATE KEY UPDATE really changes. An assignment
 * of a column to itself (`x` = `x`, or `x` = `table`.`x`, a common way to write
 * "do nothing") is not a change. Returns null when the statement has no ON
 * DUPLICATE KEY UPDATE.
 *
 * @param  string $sql One INSERT statement.
 * @return array<int, string>|null Lower-case column names, sorted.
 */
function g2ml_stepsDuplicateUpdateColumns(string $sql): ?array
{
    $text  = g2ml_stepsMaskKeepNames($sql); // Values gone, names kept.
    $found = preg_match('/\bON\s+DUPLICATE\s+KEY\s+UPDATE\b/i', $text, $matches, PREG_OFFSET_CAPTURE); // Where the clause starts.

    if ($found !== 1) // No such clause.
    {
        return null;
    }

    $clause = substr($text, $matches[0][1] + strlen($matches[0][0])); // The assignments.
    $parts  = array(); // Assignments split at top-level commas.
    $depth  = 0;       // Bracket depth.
    $piece  = '';      // The assignment being read.

    for ($index = 0; $index < strlen($clause); $index = $index + 1) // Each character.
    {
        $char = $clause[$index]; // This one.

        if ($char === '(') // Into brackets.
        {
            $depth = $depth + 1;
        }
        elseif ($char === ')') // Out of brackets.
        {
            $depth = $depth - 1;
        }

        if ($char === ',' && $depth === 0) // A top-level comma ends an assignment.
        {
            $parts[] = $piece;
            $piece   = '';
            continue;
        }

        $piece = $piece . $char; // Part of the assignment.
    }

    $parts[]  = $piece;   // The last assignment.
    $columns  = array();  // Columns really changed.

    foreach ($parts as $part) // Each "column = value".
    {
        $equals = strpos($part, '='); // The assignment sign.

        if ($equals === false) // Not an assignment: count it as a change, to be safe.
        {
            $columns[] = '?';
            continue;
        }

        $left  = g2ml_stepsLastName(substr($part, 0, $equals)); // The column set.
        $right = trim(substr($part, $equals + 1)); // The value.

        // "Itself": the value is just a name (perhaps with a table in front)
        // and it is the same column.
        if (preg_match('/^(?:(?:`(?:[^`]|``)+`|[A-Za-z0-9_$]+)\s*\.\s*)?(?:`(?:[^`]|``)+`|[A-Za-z0-9_$]+)$/', $right) === 1 && g2ml_stepsLastName($right) === $left && $left !== '')
        {
            continue; // Not a change.
        }

        $columns[] = $left; // A real change.
    }

    $columns = array_values(array_unique($columns)); // Each once.
    sort($columns, SORT_STRING); // Stable order.

    return $columns;
}

/**
 * The last name in a dotted name such as `table`.`column`, lower-cased, with no
 * backticks.
 *
 * @param  string $text The name text.
 * @return string
 */
function g2ml_stepsLastName(string $text): string
{
    $text = trim($text); // No spaces around it.

    if (preg_match('/(?:`((?:[^`]|``)+)`|([A-Za-z0-9_$]+))\s*$/', $text, $matches) !== 1) // The last name.
    {
        return '';
    }

    if (isset($matches[2])) // Bare (a matched group is never empty here).
    {
        return strtolower($matches[2]);
    }

    return strtolower(str_replace('``', '`', $matches[1])); // Quoted.
}

/**
 * Sort one statement (masked text from g2ml_sqlMaskLiterals: upper-case, names
 * and texts emptied) into the scan's categories.
 *
 * @param  string                $masked   The masked statement.
 * @param  string                $raw      The statement as written (for names and ON DUPLICATE KEY UPDATE).
 * @param  string                $context  'top' (a statement of the file), 'routine' (inside a
 *                                         procedure body) or 'dynamic' (text run by PREPARE).
 * @param  array<string, int>    $found    Category => count (added to).
 * @param  array<int, string>    $columns  Columns an ON DUPLICATE KEY UPDATE changes (added to).
 * @return void
 */
function g2ml_stepsClassifyStatement(string $masked, string $raw, string $context, array &$found, array &$columns): void
{
    $add = function (string $category) use (&$found): void // Count one finding.
    {
        if (!isset($found[$category])) // First of its kind.
        {
            $found[$category] = 0;
        }

        $found[$category] = $found[$category] + 1; // One more.
    };

    $text = ltrim($masked); // No spaces in front.

    if ($text === '') // Nothing to look at.
    {
        return;
    }

    // Harmless statements: they change nothing that is stored.
    if (preg_match('/^(?:USE|SET|SELECT|DO|SHOW|DESCRIBE|EXPLAIN|START\s+TRANSACTION|BEGIN|COMMIT|ROLLBACK|DEALLOCATE|EXECUTE|CALL|DECLARE|CREATE\s+(?:DATABASE|SCHEMA)\b|ANALYZE)\b/', $text) === 1)
    {
        return;
    }

    if (preg_match('/^PREPARE\b/', $text) === 1) // Runs text the scan may not see.
    {
        $add('dynamic_sql');
        return;
    }

    if (preg_match('/^INSERT\b/', $text) === 1) // Adds rows.
    {
        $changed = g2ml_stepsDuplicateUpdateColumns($raw); // What a duplicate would change.

        if ($changed === null) // No ON DUPLICATE KEY UPDATE.
        {
            if (preg_match('/^INSERT\s+(?:LOW_PRIORITY\s+|HIGH_PRIORITY\s+|DELAYED\s+)*IGNORE\b/', $text) !== 1) // Not IGNORE either.
            {
                $add('insert_plain');
            }

            // An insert with no ON DUPLICATE KEY UPDATE has nothing more to classify.
            return;
        }

        if (count($changed) > 0) // A duplicate's values are changed.
        {
            $add('on_duplicate_update');

            foreach ($changed as $column) // Keep each column's name.
            {
                $columns[] = $column;
            }
        }

        // An insert whose duplicate values are changed (or left alone) has nothing more to classify.
        return;
    }

    if (preg_match('/^UPDATE\b/', $text) === 1) // Changes rows.
    {
        $add('update');
        return;
    }

    if (preg_match('/^DELETE\b/', $text) === 1) // Removes rows.
    {
        $add('delete');
        return;
    }

    if (preg_match('/^REPLACE\b/', $text) === 1) // Deletes and writes rows.
    {
        $add('replace');
        return;
    }

    if (preg_match('/^TRUNCATE\b/', $text) === 1) // Empties a table.
    {
        $add('truncate');
        return;
    }

    if (preg_match('/^GRANT\b/', $text) === 1) // New rights.
    {
        $add('grant');
        return;
    }

    if (preg_match('/^DROP\s+(?:TEMPORARY\s+)?TABLE\b/', $text) === 1) // Removes a table.
    {
        $add('drop_table');
        return;
    }

    if (preg_match('/^DROP\s+(?:DATABASE|SCHEMA)\b/', $text) === 1) // Removes a database.
    {
        $add('drop_database');
        return;
    }

    if (preg_match('/^DROP\s+INDEX\b/', $text) === 1) // Removes an index.
    {
        $add('alter_drop_other');
        return;
    }

    if (preg_match('/^DROP\s+(?:PROCEDURE|FUNCTION|TRIGGER|EVENT)\b/', $text) === 1) // Routines are matched up by the caller.
    {
        return;
    }

    if (preg_match('/^CREATE\s+(?:OR\s+REPLACE\s+)?(?:DEFINER\s*=\s*\S+\s+)?(?:PROCEDURE|FUNCTION|TRIGGER|EVENT)\b/', $text) === 1) // Routines are matched up by the caller.
    {
        return;
    }

    if (preg_match('/^CREATE\s+(?:TEMPORARY\s+)?TABLE\b/', $text) === 1) // A new table.
    {
        if (preg_match('/^CREATE\s+TEMPORARY\b/', $text) === 1) // Lives only for the connection.
        {
            return;
        }

        if (preg_match('/^CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS\b/', $text) !== 1) // Fails if it is there.
        {
            $add('create_table_unguarded');
        }

        // A table creation is fully classified here.
        return;
    }

    if (preg_match('/^CREATE\s+(?:OR\s+REPLACE\s+)?(?:ALGORITHM\s*=\s*\w+\s+)?(?:DEFINER\s*=\s*\S+\s+)?(?:SQL\s+SECURITY\s+\w+\s+)?VIEW\b/', $text) === 1) // A view.
    {
        if (preg_match('/^CREATE\s+OR\s+REPLACE\b/', $text) === 1) // Replaces the shared one.
        {
            $add('replace_view');
        }
        else // Fails if it is there.
        {
            $add('create_view_unguarded');
        }

        // A view creation is fully classified here.
        return;
    }

    if (preg_match('/^CREATE\s+(?:UNIQUE\s+|FULLTEXT\s+|SPATIAL\s+)?INDEX\b/', $text) === 1) // A new index.
    {
        if (preg_match('/^CREATE\s+(?:UNIQUE\s+|FULLTEXT\s+|SPATIAL\s+)?INDEX\s+IF\s+NOT\s+EXISTS\b/', $text) === 1 || $context !== 'top') // Guarded.
        {
            return;
        }

        // An index creation that is not guarded is reported, and then it has nothing more to classify.
        $add('add_unguarded');
        return;
    }

    if (preg_match('/^ALTER\s+(?:DATABASE|SCHEMA)\b/', $text) === 1) // Database defaults.
    {
        $add('alter_database');
        return;
    }

    if (preg_match('/^ALTER\s+(?:ONLINE\s+|IGNORE\s+)*TABLE\b/', $text) === 1) // Table changes.
    {
        g2ml_stepsClassifyAlterTable($text, $context, $add);
        return;
    }

    if (preg_match('/^RENAME\s+TABLE\b/', $text) === 1) // Renames a table.
    {
        $add('alter_change');
        return;
    }

    $add('unknown_statement'); // Anything else: say so.
}

/**
 * Sort an ALTER TABLE (masked text) into categories: what it adds, removes and
 * changes. An ADD is "guarded" when it is inside a procedure body or in text
 * run by PREPARE (every such use in this project checks information_schema
 * first), or when it says IF NOT EXISTS (MariaDB only).
 *
 * @param  string   $text    The masked statement.
 * @param  string   $context 'top', 'routine' or 'dynamic'.
 * @param  callable $add     Adds one finding.
 * @return void
 */
function g2ml_stepsClassifyAlterTable(string $text, string $context, callable $add): void
{
    $any = false; // True once something was recognised.

    if (preg_match('/^ALTER\s+(?:ONLINE\s+|IGNORE\s+)*TABLE\s+(?:``|\w+)(?:\s*\.\s*(?:``|\w+))?\s*,?\s*COMMENT\b/', $text) === 1) // Only the table's description.
    {
        $add('alter_comment');
        $any = true;
    }

    if (preg_match('/\bADD\b/', $text) === 1) // Adds a column, index, key or check.
    {
        $guarded = ($context !== 'top' || preg_match('/\bADD\s+(?:COLUMN\s+|INDEX\s+|KEY\s+|UNIQUE\s+(?:INDEX\s+|KEY\s+)?|CONSTRAINT\s+)?IF\s+NOT\s+EXISTS\b/', $text) === 1); // Checked first.

        if ($guarded === false) // Fails if it is there.
        {
            $add('add_unguarded');
        }

        // Remember that something was recognised in this ALTER TABLE statement.
        $any = true;
    }

    if (preg_match('/\bDROP\s+(?:INDEX|KEY|FOREIGN\s+KEY|PRIMARY\s+KEY|CHECK|CONSTRAINT)\b/', $text) === 1) // Removes an index or rule.
    {
        $add('alter_drop_other');
        $any = true;
    }

    if (preg_match('/\bDROP\s+(?:COLUMN\s+)?(?:IF\s+EXISTS\s+)?``/', $text) === 1) // Removes a column and its data.
    {
        $add('alter_drop_column');
        $any = true;
    }

    // Changes something already there. A character set or collation written
    // inside a new column's definition is part of the ADD, so only the
    // table-level forms (straight after the table name, or CONVERT TO) count.
    if (preg_match('/\b(?:MODIFY|CHANGE|RENAME|CONVERT\s+TO|ALTER\s+(?:COLUMN\s+)?``|ENGINE\s*=|ORDER\s+BY|PARTITION\s+BY|REMOVE\s+PARTITIONING|FORCE)\b/', $text) === 1
        || preg_match('/^ALTER\s+(?:ONLINE\s+|IGNORE\s+)*TABLE\s+(?:``|\w+)(?:\s*\.\s*(?:``|\w+))?\s*,?\s*(?:DEFAULT\s+)?(?:CHARACTER\s+SET|CHARSET|COLLATE)\b/', $text) === 1)
    {
        $add('alter_change');
        $any = true;
    }

    if ($any === false) // Not understood: count it as a change, to be safe.
    {
        $add('alter_change');
    }
}

/**
 * The body of a CREATE PROCEDURE / FUNCTION / TRIGGER / EVENT (masked text):
 * everything after its first BEGIN, or, with no BEGIN, after its header.
 *
 * @param  string $masked The masked CREATE statement.
 * @return string
 */
function g2ml_stepsRoutineBody(string $masked): string
{
    if (preg_match('/\bBEGIN\b/', $masked, $matches, PREG_OFFSET_CAPTURE) === 1) // A BEGIN ... END body.
    {
        return substr($masked, $matches[0][1]);
    }

    $close = strpos($masked, ')'); // End of the parameter list.

    if ($close === false) // No parameters: nothing to read.
    {
        return '';
    }

    return substr($masked, $close + 1); // A single-statement body.
}

/**
 * The quoted texts in a statement that look like SQL statements, unescaped.
 * Used for SET @variable = '...' statements whose text is later run by
 * PREPARE, so the scan can look inside them.
 *
 * @param  string $sql One statement as written.
 * @return array<int, string>
 */
function g2ml_stepsQuotedStatements(string $sql): array
{
    $length   = strlen($sql); // Bytes to read.
    $position = 0;            // Where we are.
    $found    = array();      // Texts that look like statements.

    while ($position < $length) // Walk the statement.
    {
        $char = $sql[$position]; // The character here.

        if ($char === '`' || $char === '"' || $char === "'") // A quoted piece.
        {
            $end = g2ml_sqlFindQuoteEnd($sql, $position, $length); // Where it ends.

            if ($end === -1) // Never closed.
            {
                break;
            }

            if ($char === "'") // A text: look inside it.
            {
                $inner = substr($sql, $position + 1, $end - $position - 2); // Without the quotes.
                $inner = str_replace(array("''", "\\'"), array("'", "'"), $inner); // Undo the escapes.

                if (preg_match('/^\s*(?:ALTER|UPDATE|DELETE|INSERT|REPLACE|DROP|TRUNCATE|CREATE|RENAME|GRANT|LOAD)\b/i', $inner) === 1) // A statement.
                {
                    $found[] = $inner;
                }
            }

            $position = $end; // After the quoted piece.
            continue;
        }

        $position = $position + 1; // Next character.
    }

    return $found;
}

/**
 * A table name as written (`db`.`table`, `table` or table), without backticks
 * and without the database part, keeping its capitals. '' when it is not a
 * name.
 *
 * @param  string $text The name as written.
 * @return string
 */
function g2ml_stepsCleanTableName(string $text): string
{
    $name = '';  // The answer.
    $rest = $text; // What is still to read.

    // Read one name, then, while a dot follows, the next one: the last wins.
    while (preg_match('/^\s*(?:`((?:[^`]|``)+)`|([A-Za-z0-9_$]+))\s*/', $rest, $matches) === 1)
    {
        if (isset($matches[2])) // A bare name (a matched group is never empty here: the pattern needs one or more characters).
        {
            $name = $matches[2];
        }
        else // A name in backticks.
        {
            $name = str_replace('``', '`', $matches[1]);
        }

        $rest = substr($rest, strlen($matches[0])); // After the name.

        if (!str_starts_with($rest, '.')) // No dot: that was the last part.
        {
            break;
        }

        $rest = substr($rest, 1); // After the dot.
    }

    if (!g2ml_stepsIsName($name)) // Not a plain table name (for example a keyword or a number).
    {
        return '';
    }

    return $name;
}

/**
 * The tables named in a list of table references, such as the part of an
 * UPDATE between UPDATE and SET, or of a DELETE after FROM: the first name,
 * every name after a comma, and every name after JOIN, all outside brackets
 * (a name inside brackets belongs to a subquery, which only reads).
 *
 * @param  string $references The references, with quoted texts emptied and names kept.
 * @return array<int, string>
 */
function g2ml_stepsTableRefs(string $references): array
{
    $outside = ''; // The text outside brackets.
    $depth   = 0;  // Bracket depth.

    for ($index = 0; $index < strlen($references); $index = $index + 1) // Each character.
    {
        $char = $references[$index]; // This one.

        if ($char === '(') // Into brackets.
        {
            if ($depth === 0) // Keep the outer bracket, so "JOIN (subquery) alias" never reads the alias as a table.
            {
                $outside = $outside . '(';
            }

            // Count one level deeper into brackets and go on to the next character.
            $depth = $depth + 1;
            continue;
        }

        if ($char === ')') // Out of brackets.
        {
            $depth = $depth - 1;

            if ($depth === 0) // Back outside.
            {
                $outside = $outside . ')';
            }

            // Go on to the next character; the closing bracket itself has been handled.
            continue;
        }

        if ($depth === 0) // Outside: keep it.
        {
            $outside = $outside . $char;
        }
    }

    $names = array(); // The answer.
    $found = preg_match_all('/(?:^|,|\bJOIN\b)\s*((?:`(?:[^`]|``)+`|[A-Za-z0-9_$]+)(?:\s*\.\s*(?:`(?:[^`]|``)+`|[A-Za-z0-9_$]+))?)/i', $outside, $matches);

    if ($found === false || $found === 0) // Nothing named.
    {
        return $names;
    }

    foreach ($matches[1] as $written) // Each name as written.
    {
        $name = g2ml_stepsCleanTableName($written); // Plain name.

        if ($name !== '') // A table.
        {
            $names[] = $name;
        }
    }

    return $names;
}

/**
 * The tables one statement writes to. Reads the statement with quoted texts
 * emptied and names kept (g2ml_stepsMaskKeepNames). Returns 'changed' (every
 * table it adds to, changes, removes from, alters, empties, drops or
 * creates) and 'created' (the tables it creates). A view holds no rows of its
 * own and is not counted; a TEMPORARY table vanishes at the end of the
 * session and is not counted either.
 *
 * @param  string $kept The statement, quoted texts emptied, names kept.
 * @return array{changed: array<int, string>, created: array<int, string>}
 */
function g2ml_stepsTablesInStatement(string $kept): array
{
    $answer = array('changed' => array(), 'created' => array()); // Nothing yet.
    $name   = '(?:`(?:[^`]|``)+`|[A-Za-z0-9_$]+)(?:\s*\.\s*(?:`(?:[^`]|``)+`|[A-Za-z0-9_$]+))?'; // A name, maybe with its database.
    $text   = ltrim($kept); // No spaces in front.

    if (preg_match('/^CREATE\s+TEMPORARY\b/i', $text) === 1) // A table for this session only.
    {
        return $answer;
    }

    if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?(' . $name . ')/i', $text, $matches) === 1) // A new table.
    {
        $table = g2ml_stepsCleanTableName($matches[1]); // Its name.

        if ($table !== '') // A real name.
        {
            $answer['changed'][] = $table;
            $answer['created'][] = $table;
        }

        // Give back the name of the table the statement created.
        return $answer;
    }

    $single = array(
        '/^ALTER\s+(?:ONLINE\s+|IGNORE\s+)*TABLE\s+(?:IF\s+EXISTS\s+)?(' . $name . ')/i',                                     // ALTER TABLE t
        '/^(?:INSERT|REPLACE)\s+(?:(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE)\s+)*(?:INTO\s+)?(' . $name . ')/i',            // INSERT INTO t
        '/^TRUNCATE\s+(?:TABLE\s+)?(' . $name . ')/i',                                                                          // TRUNCATE t
        '/^(?:CREATE|DROP)\s+(?:(?:UNIQUE|FULLTEXT|SPATIAL|ONLINE|OFFLINE)\s+)*INDEX\s+(?:IF\s+(?:NOT\s+)?EXISTS\s+)?' . $name . '\s+ON\s+(' . $name . ')/i', // CREATE INDEX i ON t
    );

    foreach ($single as $pattern) // Statements that name one table.
    {
        if (preg_match($pattern, $text, $matches) === 1) // This form.
        {
            $table = g2ml_stepsCleanTableName($matches[1]); // Its name.

            if ($table !== '') // A real name.
            {
                $answer['changed'][] = $table;
            }

            // Give back the table the statement named.
            return $answer;
        }
    }

    if (preg_match('/^UPDATE\s+(?:(?:LOW_PRIORITY|IGNORE)\s+)*(.*?)\bSET\b/is', $text, $matches) === 1) // UPDATE t [JOIN ...] SET
    {
        $answer['changed'] = g2ml_stepsTableRefs($matches[1]); // Every table it may change.
        return $answer;
    }

    if (preg_match('/^DELETE\b.*?\bFROM\b(.*?)(?:\bWHERE\b|\bORDER\s+BY\b|\bLIMIT\b|\bUSING\b|$)/is', $text, $matches) === 1) // DELETE ... FROM t [JOIN ...]
    {
        $answer['changed'] = g2ml_stepsTableRefs($matches[1]); // Every table it may remove from.
        return $answer;
    }

    if (preg_match('/^DROP\s+(?:TEMPORARY\s+)?TABLES?\s+(?:IF\s+EXISTS\s+)?(.*)$/is', $text, $matches) === 1) // DROP TABLE a, b
    {
        if (preg_match('/^DROP\s+TEMPORARY\b/i', $text) !== 1) // Not a session-only table.
        {
            $answer['changed'] = g2ml_stepsTableRefs($matches[1]);
        }

        // Give back the answer for a DROP TABLE statement.
        return $answer;
    }

    if (preg_match('/^RENAME\s+TABLES?\s+(.*)$/is', $text, $matches) === 1) // RENAME TABLE a TO b, c TO d
    {
        $answer['changed'] = g2ml_stepsTableRefs((string) preg_replace('/\bTO\b/i', ',', $matches[1])); // Old and new names.
        return $answer;
    }

    return $answer;
}

/**
 * Add names to a list once each, comparing without regard to capitals (MySQL
 * table names on a case-insensitive server), keeping the first spelling.
 *
 * @param  array<int, string> $list  The list (added to).
 * @param  array<int, string> $names The names to add.
 * @return void
 */
function g2ml_stepsAddNames(array &$list, array $names): void
{
    foreach ($names as $name) // Each name.
    {
        $there = false; // Already in the list?

        foreach ($list as $existing) // Compare with each.
        {
            if (strcasecmp($existing, $name) === 0) // Same table.
            {
                $there = true;
                break;
            }
        }

        if ($there === false) // New.
        {
            $list[] = $name;
        }
    }
}

/**
 * Look at one SQL file without running it and say what it does. Never throws.
 *
 * The answer:
 *   'ok'          false when the file could not be read cleanly;
 *   'error'       a plain sentence when not ok, otherwise '';
 *   'statements'  how many statements the reader found;
 *   'categories'  category => how many times it was found: this file's own
 *                 categories (the three lists at the top of this file) and
 *                 every kind W1's g2ml_sqlSafetyScan() reported;
 *   'scanKinds'   kind => W1's plain sentence, for the kinds W1 reported
 *                 (kept apart, because W1's list of kinds can grow);
 *   'duplicateUpdateColumns'  the columns an ON DUPLICATE KEY UPDATE changes;
 *   'routines'    'created' (names left in place), 'helpers' (names created
 *                 and dropped again in the same file) and 'dropped' (names
 *                 dropped that the file did not create);
 *   'tablesChanged' the tables the file writes to, in the order first met,
 *                 inside procedure bodies and PREPARE texts too (see
 *                 g2ml_stepsTablesInStatement);
 *   'tablesCreated' the tables the file creates.
 *
 * @param  string $path The file.
 * @return array<string, mixed>
 */
function g2ml_stepsScanFile(string $path): array
{
    $answer = array(
        'ok'                     => false,
        'error'                  => '',
        'statements'             => 0,
        'categories'             => array(),
        'scanKinds'              => array(),
        'duplicateUpdateColumns' => array(),
        'routines'               => array('created' => array(), 'helpers' => array(), 'dropped' => array()),
        'tablesChanged'          => array(),
        'tablesCreated'          => array(),
    );

    $read = g2ml_sqlReadFile($path); // W1's reader.

    if ($read['ok'] !== true) // Unreadable, or an unclosed quote or comment.
    {
        $answer['error'] = $read['error'];
        return $answer;
    }

    $statements = $read['statements']; // The statement texts.
    $found      = array();              // Category => count.
    $columns    = array();              // Columns changed on a duplicate.
    $created    = array();              // Routine name => position created.
    $dropped    = array();              // Routine name => list of positions dropped.
    $dynamic    = array();              // Quoted statement texts run by PREPARE.
    $changedTables = array();           // Tables the file writes to.
    $createdTables = array();           // Tables the file creates.

    foreach ($statements as $index => $sql) // Each statement.
    {
        $masked = g2ml_sqlMaskLiterals($sql); // Upper-case, names and texts emptied.

        // Routines: note the name and look inside the body. Only the words that
        // may stand between CREATE and the routine word are allowed there.
        $keptNames = g2ml_stepsMaskKeepNames($sql); // Names kept, texts emptied.
        $routine   = '/^\s*(?:(CREATE)\s+(?:OR\s+REPLACE\s+)?(?:DEFINER\s*=\s*(?:`(?:[^`]|``)*`|\S+?)(?:@(?:`(?:[^`]|``)*`|\S+))?\s+)?(?:AGGREGATE\s+)?|(DROP)\s+)(PROCEDURE|FUNCTION|TRIGGER|EVENT)\s+(?:IF\s+(?:NOT\s+)?EXISTS\s+)?/i';

        if (preg_match($routine, $keptNames, $match, PREG_OFFSET_CAPTURE) === 1)
        {
            $name = g2ml_stepsReadName(substr($keptNames, $match[0][1] + strlen($match[0][0]))); // The routine's name.
            $verb = 'DROP'; // Which of the two it was.

            if ($match[1][0] !== '') // The CREATE group matched (group 1 is always listed; it is empty when DROP matched).
            {
                $verb = 'CREATE';
            }

            if ($verb === 'CREATE') // A new routine.
            {
                $created[$name] = $index; // Remember where.

                if (preg_match('/^\s*CREATE\s+OR\s+REPLACE\b/', $masked) === 1) // MariaDB's replace form.
                {
                    $dropped[$name][] = $index - 1; // Counts as dropped just before.
                }

                $body   = g2ml_stepsRoutineBody($masked); // Its statements.
                $pieces = explode(';', $body); // One piece per inner statement.

                foreach ($pieces as $piece) // Each inner statement.
                {
                    // The words that may come just before a statement in a body.
                    if (preg_match('/(?:^|\b(?:BEGIN|THEN|ELSE|DO|LOOP|REPEAT)\s+)((?:ALTER|UPDATE|DELETE|INSERT|REPLACE|DROP|TRUNCATE|CREATE|RENAME|GRANT|PREPARE|LOAD)\b.*)$/s', trim($piece), $inner) === 1)
                    {
                        g2ml_stepsClassifyStatement($inner[1], $inner[1], 'routine', $found, $columns);
                    }
                }

                // The same body with names kept, for the tables it writes to.
                foreach (explode(';', g2ml_stepsRoutineBody($keptNames)) as $piece) // Each inner statement.
                {
                    if (preg_match('/(?:^|\b(?:BEGIN|THEN|ELSE|DO|LOOP|REPEAT)\s+)((?:ALTER|UPDATE|DELETE|INSERT|REPLACE|DROP|TRUNCATE|CREATE|RENAME)\b.*)$/is', trim($piece), $inner) === 1)
                    {
                        $tables = g2ml_stepsTablesInStatement($inner[1]); // What it writes to.
                        g2ml_stepsAddNames($changedTables, $tables['changed']);
                        g2ml_stepsAddNames($createdTables, $tables['created']);
                    }
                }
            }
            else // A routine dropped.
            {
                $dropped[$name][] = $index; // Remember where.
            }

            // This routine statement is fully handled, so go on to the next statement.
            continue;
        }

        g2ml_stepsClassifyStatement($masked, $sql, 'top', $found, $columns); // An ordinary statement.

        $tables = g2ml_stepsTablesInStatement($keptNames); // The tables it writes to.
        g2ml_stepsAddNames($changedTables, $tables['changed']);
        g2ml_stepsAddNames($createdTables, $tables['created']);

        if (preg_match('/^\s*SET\b/', $masked) === 1) // A variable may hold a statement for PREPARE.
        {
            foreach (g2ml_stepsQuotedStatements($sql) as $text) // Each statement written in quotes.
            {
                $dynamic[] = $text; // Keep it for the safety scan too.
                g2ml_stepsClassifyStatement(g2ml_sqlMaskLiterals($text), $text, 'dynamic', $found, $columns);

                $tables = g2ml_stepsTablesInStatement(g2ml_stepsMaskKeepNames($text)); // The tables it writes to.
                g2ml_stepsAddNames($changedTables, $tables['changed']);
                g2ml_stepsAddNames($createdTables, $tables['created']);
            }
        }
    }

    // Match routines with their drops.
    $helpers = array(); // Created and dropped again later in the file.
    $kept    = array(); // Created and left in place.

    foreach ($created as $name => $at) // Each routine created.
    {
        $droppedAfter  = false; // A later drop makes it a throwaway helper.
        $droppedBefore = false; // An earlier drop makes it a replacement.

        if (isset($dropped[$name])) // Dropped somewhere.
        {
            foreach ($dropped[$name] as $where) // Each drop.
            {
                if ($where > $at) // After it was made.
                {
                    $droppedAfter = true;
                }
                else // Before it was made.
                {
                    $droppedBefore = true;
                }
            }
        }

        if ($droppedAfter === true) // A helper used once.
        {
            $helpers[] = $name;
        }
        elseif ($droppedBefore === true) // Replaces the one in the database.
        {
            $kept[] = $name;

            if (!isset($found['replace_routine'])) // First one.
            {
                $found['replace_routine'] = 0;
            }

            $found['replace_routine'] = $found['replace_routine'] + 1; // One more.
        }
        else // Fails if it is there already.
        {
            $kept[] = $name;

            if (!isset($found['create_routine_unguarded'])) // First one.
            {
                $found['create_routine_unguarded'] = 0;
            }

            $found['create_routine_unguarded'] = $found['create_routine_unguarded'] + 1; // One more.
        }
    }

    $droppedOther = array(); // Dropped but never made here.

    foreach ($dropped as $name => $positions) // Each name dropped.
    {
        if (!isset($created[$name])) // Not made in this file.
        {
            $droppedOther[] = $name;

            if (!isset($found['drop_routine'])) // First one.
            {
                $found['drop_routine'] = 0;
            }

            $found['drop_routine'] = $found['drop_routine'] + count($positions); // Each drop.
        }
    }

    // W1's own scan, on the statements and on any text run by PREPARE. Its
    // list of kinds can grow; EVERY kind it reports counts as dangerous here,
    // whatever its name, so a new kind must be allowed by name in the list.
    $scanKinds = array(); // Kind => W1's plain sentence for it.

    foreach (array_merge(g2ml_sqlSafetyScan($statements), g2ml_sqlSafetyScan($dynamic)) as $finding) // Each finding.
    {
        $kind = (string) $finding['kind']; // W1's name for it.

        if (!isset($found[$kind])) // First of its kind.
        {
            $found[$kind] = 0;
        }

        $found[$kind]     = $found[$kind] + 1;          // One more.
        $scanKinds[$kind] = (string) $finding['message']; // Keep W1's sentence.
    }

    ksort($scanKinds, SORT_STRING); // Stable order.
    $answer['scanKinds'] = $scanKinds; // Kept apart so the change list can grow.

    ksort($found, SORT_STRING); // Stable order.
    $columns = array_values(array_unique($columns)); // Each once.
    sort($columns, SORT_STRING); // Stable order.
    sort($helpers, SORT_STRING);
    sort($kept, SORT_STRING);
    sort($droppedOther, SORT_STRING);

    // Fill in the answer with everything found.
    $answer['ok']                     = true;
    $answer['statements']             = count($statements);
    $answer['categories']             = $found;
    $answer['duplicateUpdateColumns'] = $columns;
    $answer['routines']               = array('created' => $kept, 'helpers' => $helpers, 'dropped' => $droppedOther);
    $answer['tablesChanged']          = $changedTables;
    $answer['tablesCreated']          = $createdTables;

    return $answer;
}

/**
 * The categories in a scan that are change categories (must be allowed).
 *
 * @param  array<string, mixed> $scan From g2ml_stepsScanFile().
 * @return array<int, string> Sorted.
 */
function g2ml_stepsFoundChangeCategories(array $scan): array
{
    $list = array(); // The answer.

    foreach (array_keys(g2ml_stepsChangeCategories()) as $category) // Each of this file's change categories.
    {
        if (isset($scan['categories'][$category])) // Found.
        {
            $list[] = $category;
        }
    }

    if (isset($scan['scanKinds']) && is_array($scan['scanKinds'])) // Every kind W1's scan reported, whatever its name.
    {
        foreach (array_keys($scan['scanKinds']) as $kind) // Each one.
        {
            if (!in_array($kind, $list, true)) // Not already there.
            {
                $list[] = (string) $kind;
            }
        }
    }

    sort($list, SORT_STRING); // Stable order.

    return $list;
}

/**
 * W1's kinds for dropping a stored routine. A drop of this kind is harmless
 * when the file leaves no routine behind and drops none it did not make: the
 * drop is then only the file tidying away its own throwaway helper procedure
 * (the guarded migrations make one, call it and drop it). The names are W1's;
 * a name W1 does not use simply never matches.
 *
 * @return array<int, string>
 */
function g2ml_stepsHelperDropKinds(): array
{
    return array('drop_procedure', 'drop_function', 'drop_trigger', 'drop_event'); // W1's names.
}

/**
 * Describe a kind in a plain sentence, from this file's list or from W1's scan.
 *
 * @param  string               $kind The kind.
 * @param  array<string, mixed> $scan From g2ml_stepsScanFile().
 * @return string
 */
function g2ml_stepsDescribeKind(string $kind, array $scan): string
{
    $mine = g2ml_stepsChangeCategories(); // This file's descriptions.

    if (isset($mine[$kind])) // One of ours.
    {
        return $mine[$kind];
    }

    if (isset($scan['scanKinds'][$kind])) // One of W1's.
    {
        return (string) $scan['scanKinds'][$kind];
    }

    return 'A kind the scan reported.'; // Should not happen.
}

/**
 * The allowed kinds that stop a file being sharedSafe and that a rerunnable
 * file must explain: every changing or dangerous kind found, except W1's
 * routine drops when they only tidy away the file's own helper procedures.
 *
 * @param  array<string, mixed> $scan From g2ml_stepsScanFile().
 * @return array<int, string> Sorted.
 */
function g2ml_stepsBlockingCategories(array $scan): array
{
    $helpersOnly = (count($scan['routines']['created']) === 0 && count($scan['routines']['dropped']) === 0); // Nothing left behind, nothing foreign dropped.
    $list        = array(); // The answer.

    foreach (g2ml_stepsFoundChangeCategories($scan) as $kind) // Each kind found.
    {
        if ($helpersOnly === true && in_array($kind, g2ml_stepsHelperDropKinds(), true)) // Only tidying its own helpers.
        {
            continue;
        }

        $list[] = $kind; // It counts.
    }

    return $list;
}

/**
 * What a scan says the file does to existing rows: 'removes', 'changes' or
 * 'untouched'.
 *
 * @param  array<string, mixed> $scan From g2ml_stepsScanFile().
 * @return string
 */
function g2ml_stepsExistingDataFromScan(array $scan): string
{
    $removes = array('delete', 'delete_without_where', 'truncate', 'drop_table', 'drop_database', 'alter_drop_column'); // Take rows or data away.
    $changes = array('update', 'update_without_where', 'replace', 'on_duplicate_update', 'alter_change'); // Change stored values.

    foreach ($removes as $category) // Worst first.
    {
        if (isset($scan['categories'][$category])) // Found.
        {
            return 'removes';
        }
    }

    foreach ($changes as $category) // Then changes.
    {
        if (isset($scan['categories'][$category])) // Found.
        {
            return 'changes';
        }
    }

    return 'untouched';
}

/**
 * Compare what an entry claims with what its file does. Returns plain
 * sentences, one per mismatch; empty means the entry is consistent.
 *
 *   1. Every changing or dangerous kind found (this file's categories and
 *      EVERY kind W1's scan reports, so the list can grow) is in 'allows', and
 *      'allows' names nothing that is not found (so it never goes stale).
 *      'allowsBecause' must then give the reason (checked by the validator).
 *   2. sharedSafe: true only when no such kind is found, apart from a file
 *      tidying away its own throwaway helper procedures.
 *   3. rerunnable: true never with a category that fails on a second run; and
 *      with a changing kind (the same exception) or a plain INSERT, only with
 *      a written reason.
 *   4. 'existingData' is what the scan finds.
 *   5. 'touches' lists every table the file writes to.
 *   6. automaticallyApplicable: true only when every table the file writes to
 *      is one it creates itself, or the wording table.
 *
 * @param  array<string, mixed> $entry The entry from the list.
 * @param  array<string, mixed> $scan  From g2ml_stepsScanFile() for its file.
 * @return array<int, string>
 */
function g2ml_stepsCheckEntryAgainstScan(array $entry, array $scan): array
{
    $file   = (string) $entry['file']; // For the sentences.
    $errors = array(); // Sentences found so far.

    if ($scan['ok'] !== true) // Could not read it.
    {
        return array('The file ' . $file . ' could not be read: ' . (string) $scan['error']);
    }

    $foundChanges = g2ml_stepsFoundChangeCategories($scan); // Dangerous or changing kinds found.
    $blocking     = g2ml_stepsBlockingCategories($scan);     // The ones that matter for rules 2 and 3.
    $allowed      = $entry['allows']; // What the entry allows.
    sort($allowed, SORT_STRING); // Compare sorted.

    foreach ($foundChanges as $category) // Rule 1, one way.
    {
        if (!in_array($category, $allowed, true)) // Found but not allowed.
        {
            $errors[] = 'The file ' . $file . ' has ' . $category . ' (' . g2ml_stepsDescribeKind($category, $scan) . ') but its entry does not allow it.';
        }
    }

    foreach ($allowed as $category) // Rule 1, the other way.
    {
        if (!in_array($category, $foundChanges, true)) // Allowed but not there.
        {
            $errors[] = 'The entry for ' . $file . ' allows ' . $category . ', which the file does not have; take it out of "allows".';
        }
    }

    if ($entry['sharedSafe'] === true && count($blocking) > 0) // Rule 2.
    {
        $errors[] = 'The file ' . $file . ' is marked sharedSafe but changes, removes or cannot be fully read: ' . implode(', ', $blocking) . '.';
    }

    if ($entry['rerunnable'] === true) // Rule 3.
    {
        foreach (array_keys(g2ml_stepsNonRepeatableCategories()) as $category) // Fails on a second run.
        {
            if (isset($scan['categories'][$category])) // Found.
            {
                $errors[] = 'The file ' . $file . ' is marked rerunnable but has ' . $category . ' (' . g2ml_stepsNonRepeatableCategories()[$category] . ').';
            }
        }

        $needsReason = (count($blocking) > 0); // Changes need a reason.

        foreach (array_keys(g2ml_stepsNeedsReasonCategories()) as $category) // So does a plain INSERT.
        {
            if (isset($scan['categories'][$category])) // Found.
            {
                $needsReason = true;
            }
        }

        if ($needsReason === true && trim((string) $entry['rerunnableBecause']) === '') // No reason written.
        {
            $errors[] = 'The file ' . $file . ' is marked rerunnable and changes rows or adds them with a plain INSERT, so its entry must say why a second run is safe ("rerunnableBecause").';
        }

        if ($needsReason === false && trim((string) $entry['rerunnableBecause']) !== '') // A reason with nothing to explain.
        {
            $errors[] = 'The entry for ' . $file . ' gives a reason it can run again, but the scan proves that from its shape alone; leave "rerunnableBecause" empty.';
        }
    }

    $existing = g2ml_stepsExistingDataFromScan($scan); // Rule 4.

    if ($entry['existingData'] !== $existing) // Claim differs from the file.
    {
        $errors[] = 'The entry for ' . $file . ' says existingData is ' . (string) $entry['existingData'] . ' but the file ' . $existing . ' existing data.';
    }

    // Rule 5: 'touches' names at least every table the file writes to, so a
    // backup sized from it misses nothing. (A table the scan cannot see, for
    // example one named in SQL built at run time, may be added by hand.)
    $touches = array(); // Lower-case names listed.

    if (isset($entry['touches']) && is_array($entry['touches'])) // The list, if well formed.
    {
        foreach ($entry['touches'] as $table) // Each one.
        {
            $touches[] = strtolower((string) $table);
        }
    }

    $changedTables = array(); // The tables the scan found written to.
    $createdTables = array(); // The tables the scan found created.

    if (isset($scan['tablesChanged']) && is_array($scan['tablesChanged'])) // Present in a full scan.
    {
        $changedTables = $scan['tablesChanged'];
    }

    if (isset($scan['tablesCreated']) && is_array($scan['tablesCreated'])) // Present in a full scan.
    {
        $createdTables = $scan['tablesCreated'];
    }

    foreach ($changedTables as $table) // Each table written to.
    {
        if (!in_array(strtolower($table), $touches, true)) // Not listed.
        {
            $errors[] = 'The file ' . $file . ' writes to ' . $table . ', which its entry does not list in "touches".';
        }
    }

    // Rule 6: a step that may apply itself writes only to tables it creates
    // itself, or adds new wording (see the top of this file).
    if (isset($entry['automaticallyApplicable']) && $entry['automaticallyApplicable'] === true)
    {
        $own = array('tbltranslations'); // The wording table is allowed.

        foreach ($createdTables as $table) // And every table the file creates.
        {
            $own[] = strtolower($table);
        }

        foreach ($changedTables as $table) // Each table written to.
        {
            if (!in_array(strtolower($table), $own, true)) // An existing table other than the wording.
            {
                $errors[] = 'The entry for ' . $file . ' is automaticallyApplicable but the file writes to ' . $table . ', an existing table other than the wording table.';
            }
        }
    }

    return $errors;
}
