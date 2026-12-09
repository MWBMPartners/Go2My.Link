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
 * 🚚 Go2My.Link — Move the old MWlink data into the new database (#317)
 * ============================================================================
 *
 * A command-line program (it refuses to run from a web page). It runs the
 * old data move from start to finish, in the documented order, with both
 * database names given in ONE place: its own options. Nothing has to be
 * edited by hand. Owner decisions D-002, D-010 and D-018; the full steps are
 * in docs/MIGRATION_PLAN.md ("Phase D").
 *
 *   php web/_sql/move_old_data.php --old-db=OLD_NAME [options]
 *
 * WHAT IT DOES, IN ORDER (--step picks one; the default "all" does them all)
 *   check   web/_sql/dry_run.sql. Changes nothing. Stops the program when the
 *           old tables are not shaped as the move needs.
 *   move    the check first (always), then migrations 000, 001, 002, 003,
 *           004, 006 and 008, then 007 again and again until the whole
 *           activity history is copied. Each file is one transaction: a file
 *           that fails changes nothing, and everything before it stays.
 *   verify  web/_sql/verify_old_data_move.sql. Changes nothing. The program
 *           exits with 1 when it says FAIL, and with 3 when it says NEEDS
 *           YOUR DECISION.
 * Every step is safe to run again.
 *
 * OPTIONS
 *   --old-db=NAME        the old database (required). Letters, digits and _
 *   --new-db=NAME        the new database. Default: DB_NAME from the
 *                        credentials file.
 *   --links-owner=USER   the account that owns the old links with no
 *                        organisation (see migration 004). Owner decision
 *                        D-028: use --links-owner=Salem874. Without it those
 *                        links have no owner and the verification says NEEDS
 *                        YOUR DECISION.
 *   --accept-columns=TABLE.COLUMN,...  old columns that look like on/off or
 *                        confirmation flags, which a person has looked at and
 *                        accepts as harmless; the check then does not stop
 *                        for them (dry_run.sql section 2; accounts arrive
 *                        switched on whatever they say, D-034).
 *   --accept-request-data  the owner has read the check's count of old history
 *                        rows whose request data (logReqData, copied exactly
 *                        into the new history's extra data, D-018) holds a
 *                        password-like word (dry_run.sql section 5), and
 *                        accepts that they are copied. Without it the check
 *                        stops when the count is above 0. The check only
 *                        ever shows the COUNT, never the values.
 *   --accept-link-decisions  the owner has read the verification's link lists
 *                        (old links that do not work here, links with no
 *                        owner; sections 2 and 3) and accepts them as they
 *                        are.
 *   --accept-history-decisions  the owner has read the history questions
 *                        (rows that look cleaned by the age clean-up while
 *                        it is switched off, copied rows that are gone;
 *                        section 4) and accepts them as they are.
 *                        The verification says PASS (accepted) only when
 *                        every kind that has questions is accepted.
 *   --step=check|move|verify|all
 *   --write-sql=FOLDER   write copies of every file with the old database's
 *                        name filled in, for running by hand (for example in
 *                        phpMyAdmin), and do nothing else.
 *   --creds=PATH         the credentials file to read DB_HOST, DB_PORT,
 *                        DB_USER, DB_PASS and DB_NAME from. Default:
 *                        web/_auth_keys/auth_creds.php (the shared file the
 *                        installer writes).
 *
 * The connection can come from the environment instead of a credentials
 * file (used on a throwaway local database, D-010): G2ML_MOVE_DB_HOST,
 * G2ML_MOVE_DB_PORT, G2ML_MOVE_DB_USER, G2ML_MOVE_DB_PASS and
 * G2ML_MOVE_DB_SOCKET. When G2ML_MOVE_DB_USER is set, these are used. The
 * password is never printed.
 *
 * BOTH DATABASES MUST BE REACHABLE THROUGH ONE CONNECTION: the same server,
 * and one database user allowed to read the old database and change the new
 * one. On Dreamhost that means both databases on the same database host name,
 * with the same user added to both. No other privilege is needed (no stored
 * procedures, no triggers, no special rights).
 *
 * The functions below are also loaded by the tests
 * (tests/integration/legacy_data_move_test.php), with
 * G2ML_MOVE_FUNCTIONS_ONLY defined so that the program itself does not run.
 *
 * @package    Go2My.Link
 * @subpackage Database
 * @since      #317
 * ============================================================================
 */

declare(strict_types=1);

// The old database's name as it is written in the SQL files. The program
// swaps it for the real one, so the files can still be run by hand when the
// old database has this name.
const G2ML_MOVE_OLD_NAME_IN_FILES = 'mwtools_mwlink';

// The most batches of the activity history one run will copy before giving
// up (10,000 rows each, so 100 million rows). It only stops a loop that can
// never end; the 2026-12-08 export's history is about 63 batches.
const G2ML_MOVE_MAX_BATCHES = 10000;

/**
 * The files of the move, in order, relative to web/_sql.
 *
 * @return array<int, string>
 */
function g2ml_move_files(): array
{
    return [
        'migrations/000_prepare_old_data_move.sql',
        'migrations/001_migrate_organisations.sql',
        'migrations/002_migrate_users.sql',
        'migrations/003_migrate_categories.sql',
        'migrations/004_migrate_shorturls.sql',
        'migrations/006_migrate_settings.sql',
        'migrations/008_migrate_account_types.sql',
        'migrations/007_migrate_activity_log.sql',
    ];
}

/**
 * Say whether a database name is safe to put into the SQL: letters, digits
 * and underscores only, at most 64 characters (MySQL's limit). Nothing else
 * is accepted, so a name can never break out of its quotes.
 *
 * @param  string $name
 * @return bool
 */
function g2ml_move_valid_name(string $name): bool
{
    return preg_match('/^[A-Za-z0-9_]{1,64}$/', $name) === 1;
}

/**
 * Put the real old database's name into a file's SQL.
 *
 * @param  string $sql
 * @param  string $oldDatabase  Already checked with g2ml_move_valid_name().
 * @return string
 */
function g2ml_move_fill_names(string $sql, string $oldDatabase): string
{
    $filled = preg_replace('/\b' . G2ML_MOVE_OLD_NAME_IN_FILES . '\b/', $oldDatabase, $sql);

    if (!is_string($filled))
    {
        throw new RuntimeException('Could not fill in the old database name.');
    }

    return $filled;
}

/**
 * Run a whole SQL text (no DELIMITER lines) on the connection and collect
 * every result set. Stops at the first statement the database refuses; any
 * transaction that statement was part of is then rolled back.
 *
 * @param  mysqli $db
 * @param  string $sql
 * @return array{ok: bool, error: string, resultSets: array<int, array<int, array<string, mixed>>>}
 */
function g2ml_move_run_sql(mysqli $db, string $sql): array
{
    $resultSets = [];
    $error      = '';

    try
    {
        $started = mysqli_multi_query($db, $sql);

        if ($started === false)
        {
            $error = mysqli_error($db);
        }
        else
        {
            while (true)
            {
                $result = mysqli_store_result($db);

                if ($result instanceof mysqli_result)
                {
                    $rows = [];

                    while (true)
                    {
                        $row = mysqli_fetch_assoc($result);

                        if (!is_array($row))
                        {
                            break;
                        }

                        $rows[] = $row;
                    }

                    $resultSets[] = $rows;
                    mysqli_free_result($result);
                }

                if (mysqli_more_results($db) === false)
                {
                    break;
                }

                if (mysqli_next_result($db) === false)
                {
                    $error = mysqli_error($db);
                    break;
                }
            }

            if ($error === '' && mysqli_errno($db) !== 0)
            {
                $error = mysqli_error($db);
            }
        }
    }
    catch (mysqli_sql_exception $exception)
    {
        $error = $exception->getMessage();
    }

    if ($error !== '')
    {
        // A file that stops part-way must not leave half its work behind.
        try
        {
            mysqli_query($db, 'ROLLBACK');
        }
        catch (mysqli_sql_exception $exception)
        {
            // The connection may already be unusable; the error above is the one to report.
        }

        return ['ok' => false, 'error' => $error, 'resultSets' => $resultSets];
    }

    return ['ok' => true, 'error' => '', 'resultSets' => $resultSets];
}

/**
 * Run one file of the move, with the old database's name filled in.
 *
 * @param  mysqli $db
 * @param  string $sqlDir       The web/_sql folder.
 * @param  string $relative     A path from g2ml_move_files(), or dry_run.sql
 *                              or verify_old_data_move.sql.
 * @param  string $oldDatabase
 * @return array{ok: bool, error: string, resultSets: array<int, array<int, array<string, mixed>>>, file: string}
 */
function g2ml_move_run_file(mysqli $db, string $sqlDir, string $relative, string $oldDatabase): array
{
    $path = $sqlDir . DIRECTORY_SEPARATOR . $relative;
    $sql  = @file_get_contents($path);

    if (!is_string($sql))
    {
        return ['ok' => false, 'error' => 'Could not read ' . $path, 'resultSets' => [], 'file' => $relative];
    }

    $result         = g2ml_move_run_sql($db, g2ml_move_fill_names($sql, $oldDatabase));
    $result['file'] = $relative;

    return $result;
}

/**
 * Find the result set whose first row's first column starts with a label.
 *
 * @param  array<int, array<int, array<string, mixed>>> $resultSets
 * @param  string                                       $labelStart
 * @return array<int, array<string, mixed>>|null  null when there is none (an
 *                                                empty list has no row to
 *                                                carry the label).
 */
function g2ml_move_find(array $resultSets, string $labelStart): ?array
{
    foreach ($resultSets as $rows)
    {
        if (count($rows) === 0)
        {
            continue;
        }

        $first = reset($rows[0]);

        if (is_string($first) && str_starts_with($first, $labelStart))
        {
            return $rows;
        }
    }

    return null;
}

/**
 * Say whether a list of old columns to accept is safe to use:
 * TABLE.COLUMN names (letters, digits and _) separated by commas.
 *
 * @param  string $list
 * @return bool
 */
function g2ml_move_valid_column_list(string $list): bool
{
    if ($list === '')
    {
        return true;
    }

    return preg_match('/^[A-Za-z0-9_]+\.[A-Za-z0-9_]+(,[A-Za-z0-9_]+\.[A-Za-z0-9_]+)*$/', $list) === 1;
}

/**
 * Step "check": the dry run.
 *
 * @param  mysqli $db
 * @param  string $sqlDir
 * @param  string $oldDatabase
 * @param  string $acceptColumns  Old columns that look like on/off or
 *                                confirmation flags and that a person has
 *                                looked at and accepts (TABLE.COLUMN, comma
 *                                separated; see dry_run.sql section 2).
 * @param  bool   $acceptRequestData  The owner has read the count of old
 *                                history rows whose request data holds
 *                                password-like words and accepts that they
 *                                are copied (dry_run.sql section 5).
 * @return array{ok: bool, error: string, resultSets: array<int, array<int, array<string, mixed>>>, file: string}
 */
function g2ml_move_check(mysqli $db, string $sqlDir, string $oldDatabase, string $acceptColumns = '', bool $acceptRequestData = false): array
{
    if (!g2ml_move_valid_column_list($acceptColumns))
    {
        return ['ok' => false, 'error' => 'The columns to accept must be TABLE.COLUMN names separated by commas', 'resultSets' => [], 'file' => 'dry_run.sql'];
    }

    $statement = mysqli_prepare($db, 'SET @g2ml_dry_accept_columns = ?');

    if ($statement === false)
    {
        return ['ok' => false, 'error' => 'Could not prepare the accepted columns: ' . mysqli_error($db), 'resultSets' => [], 'file' => 'dry_run.sql'];
    }

    mysqli_stmt_bind_param($statement, 's', $acceptColumns);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);

    $acceptRequestDataValue = 0;

    if ($acceptRequestData)
    {
        $acceptRequestDataValue = 1;
    }

    mysqli_query($db, 'SET @g2ml_dry_accept_request_data = ' . $acceptRequestDataValue);

    return g2ml_move_run_file($db, $sqlDir, 'dry_run.sql', $oldDatabase);
}

/**
 * Step "move": the check, then every file of the move, then the activity
 * history batch by batch until none is left.
 *
 * @param  mysqli        $db
 * @param  string        $sqlDir
 * @param  string        $oldDatabase
 * @param  string|null   $linksOwner   Username for links with no organisation.
 * @param  callable|null $progress     Called with each file's result, if given.
 * @param  string        $acceptColumns  As for g2ml_move_check().
 * @param  bool          $acceptRequestData  As for g2ml_move_check().
 * @return array{ok: bool, error: string, results: array<int, array<string, mixed>>, batches: int}
 */
function g2ml_move_move(mysqli $db, string $sqlDir, string $oldDatabase, ?string $linksOwner, ?callable $progress = null, string $acceptColumns = '', bool $acceptRequestData = false): array
{
    $results = [];
    $check   = g2ml_move_check($db, $sqlDir, $oldDatabase, $acceptColumns, $acceptRequestData);
    $results[] = $check;

    if ($progress !== null)
    {
        $progress($check);
    }

    if (!$check['ok'])
    {
        return ['ok' => false, 'error' => 'The check before moving stopped: ' . $check['error'], 'results' => $results, 'batches' => 0];
    }

    // The owner of the links with no organisation, for migration 004. Set
    // through a prepared statement, so the name is never part of the SQL.
    $owner = mysqli_prepare($db, 'SET @g2ml_move_links_owner = ?');

    if ($owner === false)
    {
        return ['ok' => false, 'error' => 'Could not prepare the links owner: ' . mysqli_error($db), 'results' => $results, 'batches' => 0];
    }

    mysqli_stmt_bind_param($owner, 's', $linksOwner);
    mysqli_stmt_execute($owner);
    mysqli_stmt_close($owner);

    $batches = 0;

    foreach (g2ml_move_files() as $relative)
    {
        if ($relative !== 'migrations/007_migrate_activity_log.sql')
        {
            $result    = g2ml_move_run_file($db, $sqlDir, $relative, $oldDatabase);
            $results[] = $result;

            if ($progress !== null)
            {
                $progress($result);
            }

            if (!$result['ok'])
            {
                return ['ok' => false, 'error' => $relative . ' stopped: ' . $result['error'], 'results' => $results, 'batches' => $batches];
            }

            continue;
        }

        // The activity history: one batch per run of the file.
        while (true)
        {
            $result    = g2ml_move_run_file($db, $sqlDir, $relative, $oldDatabase);
            $results[] = $result;
            $batches   = $batches + 1;

            if ($progress !== null)
            {
                $progress($result);
            }

            if (!$result['ok'])
            {
                return ['ok' => false, 'error' => $relative . ' stopped: ' . $result['error'], 'results' => $results, 'batches' => $batches];
            }

            $report = g2ml_move_find($result['resultSets'], 'Old data move 007');

            if ($report === null)
            {
                return ['ok' => false, 'error' => $relative . ' did not print its report', 'results' => $results, 'batches' => $batches];
            }

            if ((int) $report[0]['rowsLeft'] === 0)
            {
                break;
            }

            if ((int) $report[0]['rowsCopied'] === 0)
            {
                return ['ok' => false, 'error' => $relative . ' copied nothing but says rows are left', 'results' => $results, 'batches' => $batches];
            }

            if ($batches >= G2ML_MOVE_MAX_BATCHES)
            {
                return ['ok' => false, 'error' => 'Stopped after ' . $batches . ' batches of the activity history', 'results' => $results, 'batches' => $batches];
            }
        }
    }

    return ['ok' => true, 'error' => '', 'results' => $results, 'batches' => $batches];
}

/**
 * Step "verify": the check after moving. ok is true when its overall line
 * says PASS (or PASS (accepted)). needsDecision is true when every old row is
 * accounted for but questions are left that the owner has not accepted: link
 * questions (old links that worked do not work here, or a link with no
 * organisation has no owner, D-028) unless $acceptLinkDecisions, and history
 * questions (section 4) unless $acceptHistoryDecisions.
 *
 * @param  mysqli $db
 * @param  string $sqlDir
 * @param  string $oldDatabase
 * @param  bool   $acceptLinkDecisions     The owner has read the link lists and
 *                                         accepts them as they are.
 * @param  bool   $acceptHistoryDecisions  The same for the history questions.
 * @return array{ok: bool, error: string, resultSets: array<int, array<int, array<string, mixed>>>, file: string, needsDecision: bool}
 */
function g2ml_move_verify(mysqli $db, string $sqlDir, string $oldDatabase, bool $acceptLinkDecisions = false, bool $acceptHistoryDecisions = false): array
{
    $acceptLinks   = 0;
    $acceptHistory = 0;

    if ($acceptLinkDecisions)
    {
        $acceptLinks = 1;
    }

    if ($acceptHistoryDecisions)
    {
        $acceptHistory = 1;
    }

    mysqli_query($db, 'SET @g2ml_verify_accept_links = ' . $acceptLinks . ', @g2ml_verify_accept_history = ' . $acceptHistory);

    $result                  = g2ml_move_run_file($db, $sqlDir, 'verify_old_data_move.sql', $oldDatabase);
    $result['needsDecision'] = false;

    if (!$result['ok'])
    {
        return $result;
    }

    $overall = g2ml_move_find($result['resultSets'], '5. Overall');

    if ($overall === null)
    {
        $result['ok']    = false;
        $result['error'] = 'The verification did not print its overall line';

        return $result;
    }

    $verdict = (string) $overall[0]['result'];

    if ($verdict === 'NEEDS YOUR DECISION')
    {
        $result['ok']            = false;
        $result['needsDecision'] = true;
        $result['error']         = 'NEEDS YOUR DECISION: ' . (string) $overall[0]['linkQuestions'] . ' link question(s) (sections 2 and 3) and '
            . (string) $overall[0]['historyQuestions'] . ' history question(s) (section 4). Decide each one; to accept them as they are, '
            . 'run again with --accept-link-decisions and/or --accept-history-decisions';

        return $result;
    }

    if ($verdict !== 'PASS' && $verdict !== 'PASS (accepted)')
    {
        $result['ok']    = false;
        $result['error'] = 'The verification says FAIL (see the lists above)';
    }

    return $result;
}

/**
 * Write copies of every file with the old database's name filled in, for
 * running by hand. Returns the paths written.
 *
 * @param  string $sqlDir
 * @param  string $oldDatabase
 * @param  string $outDir
 * @return array<int, string>
 */
function g2ml_move_write_sql(string $sqlDir, string $oldDatabase, string $outDir): array
{
    if (!is_dir($outDir) && !mkdir($outDir, 0700, true))
    {
        throw new RuntimeException('Could not make the folder ' . $outDir);
    }

    $written = [];
    $files   = array_merge(['dry_run.sql'], g2ml_move_files(), ['verify_old_data_move.sql']);
    $number  = 0;

    foreach ($files as $relative)
    {
        $sql = file_get_contents($sqlDir . DIRECTORY_SEPARATOR . $relative);

        if (!is_string($sql))
        {
            throw new RuntimeException('Could not read ' . $relative);
        }

        // Numbered in the order they must be run.
        $number = $number + 1;
        $target = $outDir . DIRECTORY_SEPARATOR . sprintf('%02d_', $number) . basename($relative);

        if (file_put_contents($target, g2ml_move_fill_names($sql, $oldDatabase)) === false)
        {
            throw new RuntimeException('Could not write ' . $target);
        }

        $written[] = $target;
    }

    return $written;
}

/**
 * Turn result rows into a plain text table.
 *
 * @param  array<int, array<string, mixed>> $rows
 * @return string
 */
function g2ml_move_format_rows(array $rows): string
{
    if (count($rows) === 0)
    {
        return '';
    }

    $columns = array_keys($rows[0]);
    $widths  = [];

    foreach ($columns as $column)
    {
        $widths[$column] = mb_strlen((string) $column);
    }

    $cells = [];

    foreach ($rows as $row)
    {
        $line = [];

        foreach ($columns as $column)
        {
            if ($row[$column] === null)
            {
                $text = '(none)';
            }
            else
            {
                $text = str_replace(["\r", "\n"], ' ', (string) $row[$column]);
            }

            if (mb_strlen($text) > 80)
            {
                $text = mb_substr($text, 0, 77) . '...';
            }

            $line[$column] = $text;

            if (mb_strlen($text) > $widths[$column])
            {
                $widths[$column] = mb_strlen($text);
            }
        }

        $cells[] = $line;
    }

    $output = '';
    $header = [];

    foreach ($columns as $column)
    {
        $header[] = str_pad((string) $column, $widths[$column] + (strlen((string) $column) - mb_strlen((string) $column)));
    }

    $output = $output . '  ' . implode(' | ', $header) . PHP_EOL;

    foreach ($cells as $line)
    {
        $parts = [];

        foreach ($columns as $column)
        {
            $parts[] = str_pad($line[$column], $widths[$column] + (strlen($line[$column]) - mb_strlen($line[$column])));
        }

        $output = $output . '  ' . implode(' | ', $parts) . PHP_EOL;
    }

    return $output;
}

/**
 * Print one file's outcome and its result tables.
 *
 * @param  array<string, mixed> $result
 * @return void
 */
function g2ml_move_print_result(array $result): void
{
    echo PHP_EOL . '--- ' . $result['file'] . PHP_EOL;

    foreach ($result['resultSets'] as $rows)
    {
        echo g2ml_move_format_rows($rows);
    }

    if ($result['ok'])
    {
        echo 'OK' . PHP_EOL;
    }
    else
    {
        echo 'STOPPED: ' . $result['error'] . PHP_EOL;
    }
}

/**
 * Read the command-line options. Every option must be one the program knows:
 * a misspelt one (for example --stpe=check) is refused, because ignoring it
 * would run the whole move instead of the one step that was meant (#317
 * review).
 *
 * @param  array<int, string> $arguments  $argv without the program name.
 * @return array{options: array<string, string>, error: string}  error is ''
 *                                                               when all is well.
 */
function g2ml_move_parse_options(array $arguments): array
{
    $known   = ['old-db', 'new-db', 'step', 'links-owner', 'accept-link-decisions', 'accept-history-decisions', 'accept-columns', 'accept-request-data', 'write-sql', 'creds', 'help'];
    $options = [];

    foreach ($arguments as $argument)
    {
        if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $argument, $matches) !== 1)
        {
            return ['options' => [], 'error' => 'Not understood: ' . $argument];
        }

        if (!in_array($matches[1], $known, true))
        {
            return ['options' => [], 'error' => 'Unknown option: --' . $matches[1]];
        }

        $value = '';

        if (isset($matches[2]))
        {
            $value = $matches[2];
        }

        $options[$matches[1]] = $value;
    }

    return ['options' => $options, 'error' => ''];
}

/**
 * The program itself.
 *
 * @param  array<int, string> $arguments  $argv without the program name.
 * @return int  The exit code: 0 done, 1 failed, 2 used wrongly, 3 needs the
 *              owner's decision (see --accept-link-decisions and
 *              --accept-history-decisions).
 */
function g2ml_move_main(array $arguments): int
{
    // Checked before anything else, and long before any connection.
    $parsed = g2ml_move_parse_options($arguments);

    if ($parsed['error'] !== '')
    {
        fwrite(STDERR, $parsed['error'] . ' (see --help)' . PHP_EOL);
        return 2;
    }

    $options = $parsed['options'];

    if (isset($options['help']) || !isset($options['old-db']))
    {
        echo 'Usage: php web/_sql/move_old_data.php --old-db=OLD_NAME [--new-db=NEW_NAME]' . PHP_EOL
            . '       [--step=check|move|verify|all] [--links-owner=Salem874]' . PHP_EOL
            . '       [--accept-link-decisions] [--accept-history-decisions]' . PHP_EOL
            . '       [--accept-columns=TABLE.COLUMN,...] [--accept-request-data]' . PHP_EOL
            . '       [--write-sql=FOLDER] [--creds=PATH]' . PHP_EOL
            . 'See the top of this file and docs/MIGRATION_PLAN.md.' . PHP_EOL;

        if (isset($options['help']))
        {
            return 0;
        }

        return 2;
    }

    $oldDatabase = $options['old-db'];

    if (!g2ml_move_valid_name($oldDatabase))
    {
        fwrite(STDERR, 'The old database name may only hold letters, digits and _.' . PHP_EOL);
        return 2;
    }

    $sqlDir = __DIR__;

    if (isset($options['write-sql']))
    {
        if ($options['write-sql'] === '')
        {
            fwrite(STDERR, 'Give a folder: --write-sql=FOLDER' . PHP_EOL);
            return 2;
        }

        foreach (g2ml_move_write_sql($sqlDir, $oldDatabase, $options['write-sql']) as $path)
        {
            echo $path . PHP_EOL;
        }

        echo 'Run them in that order with the NEW database selected. Run 09_007_migrate_activity_log.sql again until its rowsLeft is 0.' . PHP_EOL;
        return 0;
    }

    $step = 'all';

    if (isset($options['step']))
    {
        $step = $options['step'];
    }

    if (!in_array($step, ['check', 'move', 'verify', 'all'], true))
    {
        fwrite(STDERR, 'Unknown step: ' . $step . PHP_EOL);
        return 2;
    }

    // Where to connect.
    $host   = '';
    $port   = 3306;
    $user   = '';
    $pass   = '';
    $socket = '';
    $name   = '';

    $environmentUser = getenv('G2ML_MOVE_DB_USER');

    if (is_string($environmentUser) && $environmentUser !== '')
    {
        $user = $environmentUser;
        $host = (string) getenv('G2ML_MOVE_DB_HOST');
        $pass = (string) getenv('G2ML_MOVE_DB_PASS');
        $socket = (string) getenv('G2ML_MOVE_DB_SOCKET');
        $portText = (string) getenv('G2ML_MOVE_DB_PORT');

        if ($portText !== '')
        {
            $port = (int) $portText;
        }

        if ($host === '')
        {
            $host = '127.0.0.1';
        }
    }
    else
    {
        // The shared credentials file the installer writes (web/_auth_keys
        // is in every checkout; the file itself is never committed).
        $authFolder = dirname(__DIR__) . DIRECTORY_SEPARATOR . '_auth_keys';
        $credsPath  = $authFolder . DIRECTORY_SEPARATOR . 'auth_creds.php';

        if (isset($options['creds']) && $options['creds'] !== '')
        {
            $credsPath = $options['creds'];
        }

        if (!is_file($credsPath))
        {
            fwrite(STDERR, 'No credentials file at ' . $credsPath . ' (or set G2ML_MOVE_DB_USER and the others).' . PHP_EOL);
            return 2;
        }

        require_once $credsPath;

        if (!defined('DB_HOST') || !defined('DB_USER') || !defined('DB_PASS'))
        {
            fwrite(STDERR, 'The credentials file does not define DB_HOST, DB_USER and DB_PASS.' . PHP_EOL);
            return 2;
        }

        $host = (string) constant('DB_HOST');
        $user = (string) constant('DB_USER');
        $pass = (string) constant('DB_PASS');

        if (defined('DB_PORT'))
        {
            $port = (int) constant('DB_PORT');
        }

        if (defined('DB_NAME'))
        {
            $name = (string) constant('DB_NAME');
        }
    }

    if (isset($options['new-db']) && $options['new-db'] !== '')
    {
        $name = $options['new-db'];
    }

    if (!g2ml_move_valid_name($name))
    {
        fwrite(STDERR, 'Give the new database with --new-db=NAME (letters, digits and _ only).' . PHP_EOL);
        return 2;
    }

    if (strcasecmp($name, $oldDatabase) === 0)
    {
        fwrite(STDERR, 'The old and new databases must be different.' . PHP_EOL);
        return 2;
    }

    $acceptColumns = '';

    if (isset($options['accept-columns']))
    {
        $acceptColumns = $options['accept-columns'];
    }

    if (!g2ml_move_valid_column_list($acceptColumns))
    {
        fwrite(STDERR, 'Give --accept-columns as TABLE.COLUMN names separated by commas.' . PHP_EOL);
        return 2;
    }

    $linksOwner = null;

    if (isset($options['links-owner']) && $options['links-owner'] !== '')
    {
        $linksOwner = $options['links-owner'];
    }

    mysqli_report(MYSQLI_REPORT_OFF);
    $db = mysqli_init();

    if ($db === false)
    {
        fwrite(STDERR, 'mysqli is not available.' . PHP_EOL);
        return 1;
    }

    $socketArgument = null;

    if ($socket !== '')
    {
        $socketArgument = $socket;
    }

    if (@mysqli_real_connect($db, $host, $user, $pass, $name, $port, $socketArgument) === false)
    {
        fwrite(STDERR, 'Could not connect to the new database ' . $name . ': ' . mysqli_connect_error() . PHP_EOL);
        return 1;
    }

    mysqli_set_charset($db, 'utf8mb4');

    echo 'New database: ' . $name . PHP_EOL . 'Old database: ' . $oldDatabase . PHP_EOL;

    $exitCode = 0;

    if ($step === 'check')
    {
        $check = g2ml_move_check($db, $sqlDir, $oldDatabase, $acceptColumns, isset($options['accept-request-data']));
        g2ml_move_print_result($check);

        if (!$check['ok'])
        {
            $exitCode = 1;
        }
    }

    if ($step === 'move' || $step === 'all')
    {
        $moved = g2ml_move_move($db, $sqlDir, $oldDatabase, $linksOwner, 'g2ml_move_print_result', $acceptColumns, isset($options['accept-request-data']));

        if (!$moved['ok'])
        {
            echo PHP_EOL . 'THE MOVE STOPPED: ' . $moved['error'] . PHP_EOL;
            $exitCode = 1;
        }
        else
        {
            echo PHP_EOL . 'The move finished (' . $moved['batches'] . ' batches of activity history).' . PHP_EOL;
        }
    }

    if ($exitCode === 0 && ($step === 'verify' || $step === 'all'))
    {
        $verify = g2ml_move_verify($db, $sqlDir, $oldDatabase, isset($options['accept-link-decisions']), isset($options['accept-history-decisions']));
        g2ml_move_print_result($verify);

        if ($verify['needsDecision'])
        {
            $exitCode = 3;
        }
        elseif (!$verify['ok'])
        {
            $exitCode = 1;
        }
    }

    mysqli_close($db);

    return $exitCode;
}

if (!defined('G2ML_MOVE_FUNCTIONS_ONLY'))
{
    if (PHP_SAPI !== 'cli')
    {
        http_response_code(404);
        exit;
    }

    exit(g2ml_move_main(array_slice($argv, 1)));
}
