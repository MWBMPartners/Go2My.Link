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
 *                        organisation, and the links of any organisation that
 *                        has no administrator (see migration 004). Owner
 *                        decisions D-028 and D-140: use --links-owner=Salem874.
 *                        Without it those links have no owner and the
 *                        verification says NEEDS YOUR DECISION. A link of an
 *                        organisation with an administrator goes to them.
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
 * COPYING FROM AN OLD SERVER (back-up route 2)
 *   The old database may be on ANOTHER server. Then the move cannot read it
 *   directly, so the program first copies the old tables it needs into a
 *   temporary database on the NEW server (--temp-db), read through a
 *   read-only, encrypted connection, and then the move and the check run on
 *   that copy. Nothing is written to a file. Two more options:
 *     --copy-from-old      connect to the old server, check it fits (the
 *                          tables and columns, then that every old value fits
 *                          its new column, #402), and copy.
 *     --finish             empty the temporary database afterwards (it connects
 *                          to the old server again, read-only, because the
 *                          copier needs the list of columns it made the copy with).
 *   Only with --copy-from-old: --then-move (runs check, move and verify on the
 *   temporary database, with the options above).
 *   Old server options (with --copy-from-old or --finish):
 *     --old-host=HOST      the old server's name (a public name, not localhost).
 *     --old-port=PORT      default 3306.
 *     --old-user=USER      a read-only database user on the old server.
 *     --old-db=OLD_NAME    the old database's name on the old server.
 *     --temp-db=NAME       the temporary database on the NEW server (must be
 *                          empty or already hold an earlier copy).
 *     --old-encryption=verify|noverify|none   default verify (checked). The
 *                          only "none" needs --old-private-network; "noverify" does not.
 *     --old-ca-file=PATH   a certificate file for the old server, if needed.
 *     --new-encryption=verify|noverify|none  how the NEW server connection is
 *                          encrypted. Default: verify on a remote host, none on
 *                          this computer (localhost, 127.0.0.1, ::1 or a socket).
 *                          "none" on a remote host prints a warning.
 *     --new-ca-file=PATH   a certificate file for the new server (with verify).
 *     --old-private-network  tick this only if the old server is on the same
 *                          private network as the new one.
 *   The OLD PASSWORD is never taken from the command line. It comes from the
 *   environment variable G2ML_OLD_PASSWORD, or the program asks for it with
 *   the typing hidden when it runs in a terminal. It is never printed or kept.
 *   Exit codes: 1 = FAIL (the copy did not fit or did not finish), 2 = used
 *   wrongly, 3 = NEEDS YOUR DECISION (an old column needs --accept-columns),
 *   4 = REFUSED (not a first install and no global administrator, D-134).
 *
 * WHO MAY RUN THE IMPORT (owner decision D-134)
 *   The steps that write into the site (--step=move, --step=all or no --step,
 *   --copy-from-old, --then-move and --finish) run only (a) on a first install:
 *   web/_auth_keys/.installed is not there and the users table holds only
 *   global administrators and accounts the import itself brought in, or (b) for
 *   a global administrator on a site in use. For (b) the program needs their
 *   user name and password: environment variables G2ML_ADMIN_USER and
 *   G2ML_ADMIN_PASSWORD, or typed when a terminal is attached (the password
 *   with the typing hidden). Any option with "pass" in its name is still
 *   refused. --step=check and --step=verify only read, so they stay open. The
 *   connection must be on the --new-db database. A refusal changes nothing and
 *   exits with 4. This is a second line of defence: anyone who can run the
 *   program already holds the database credentials.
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

// How long one run of the copy may go on before it stops and saves where it
// has got to (seconds). The copy is then carried on by the next run, so a
// long history never has to finish in one go.
const G2ML_MOVE_COPY_SLICE_SECONDS = 60.0;

// The environment variable that may hold the old database's password (the
// only place it may come from besides being typed when asked).
const G2ML_MOVE_OLD_PASSWORD_VARIABLE = 'G2ML_OLD_PASSWORD';

// The copy from an old server (back-up route 2, work item L8 of
// docs/plans/2026-12-08-installer-live-import-from-old-database.md). The
// copier and its checks live in the setup folder, beside the wizard.
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'setup' . DIRECTORY_SEPARATOR . 'old_source_copy.php';

// Who may run the import (owner decision D-134): a first install, or a global administrator.
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'setup' . DIRECTORY_SEPARATOR . 'old_import_gate.php';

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
 * @param  string|null   $linksOwner   Username for links with no organisation or administrator.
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

    // The owner of the links with no organisation or administrator, for migration 004. Set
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
 * administrator has no owner, D-028 and D-140) unless $acceptLinkDecisions, and history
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

    // The whole file, every row: the ranges the setup wizard uses for its
    // pieces (#389) are emptied, so a connection used for them before
    // cannot cut this run short.
    mysqli_query($db, 'SET @g2ml_verify_accept_links = ' . $acceptLinks . ', @g2ml_verify_accept_history = ' . $acceptHistory
        . ', @g2ml_verify_old_from = NULL, @g2ml_verify_old_to = NULL, @g2ml_verify_new_from = NULL, @g2ml_verify_new_to = NULL');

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
    $known   = ['old-db', 'new-db', 'step', 'links-owner', 'accept-link-decisions', 'accept-history-decisions', 'accept-columns', 'accept-request-data', 'write-sql', 'creds', 'help', 'copy-from-old', 'finish', 'then-move', 'temp-db', 'old-host', 'old-port', 'old-user', 'old-encryption', 'old-ca-file', 'old-private-network', 'new-encryption', 'new-ca-file'];
    $flags   = ['copy-from-old', 'finish', 'then-move', 'old-private-network'];
    $options = [];

    foreach ($arguments as $argument)
    {
        if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $argument, $matches) !== 1)
        {
            // Never show a value. A single-dash argument (for example -pSecret) is never shown either.
            if (str_starts_with($argument, '--'))
            {
                $namePart = explode('=', $argument, 2)[0];
                return ['options' => [], 'error' => 'Not understood: ' . $namePart];
            }

            if (str_starts_with($argument, '-'))
            {
                return ['options' => [], 'error' => 'An option was not understood.'];
            }

            return ['options' => [], 'error' => 'Not understood: ' . $argument];
        }

        // A password is never taken from the command line: it would stay in
        // the shell's history and be visible to other users of the machine.
        // The message does not repeat what was typed.
        if (preg_match('/pass/i', $matches[1]) === 1)
        {
            return ['options' => [], 'error' => 'A password is never taken from the command line. Set the environment variable G2ML_OLD_PASSWORD (old database) or G2ML_ADMIN_PASSWORD (global administrator), or leave the password out so the program asks you to type it.'];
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

        if (in_array($matches[1], $flags, true) && $value !== '')
        {
            return ['options' => [], 'error' => 'Option --' . $matches[1] . ' does not take a value.'];
        }

        $options[$matches[1]] = $value;
    }

    return ['options' => $options, 'error' => ''];
}

/**
 * The old-server options: the settings for the old server, checked. Nothing
 * is connected and no password is read here. The check is the same one the
 * old-source library uses (names, port, encryption); the error sentences are
 * its plain sentences.
 *
 * @param  array<string, string> $options
 * @return array{ok: bool, message: string, settings: array<string, mixed>}
 */
function g2ml_move_old_settings(array $options): array
{
    $settings = [
        'host'            => g2ml_move_option($options, 'old-host'),
        'port'            => g2ml_move_option($options, 'old-port', '3306'),
        'database'        => g2ml_move_option($options, 'old-db'),
        'user'            => g2ml_move_option($options, 'old-user'),
        'encryption'      => g2ml_move_option($options, 'old-encryption', G2ML_OLD_SOURCE_ENCRYPTION_VERIFY),
        'private_network' => isset($options['old-private-network']),
        'ca_file'         => g2ml_move_option($options, 'old-ca-file'),
    ];

    $checked = g2ml_oldSourceCheckSettings($settings);
    $lines   = [];

    if ($checked['ok'] !== true)
    {
        foreach ($checked['errors'] as $code)
        {
            $lines[] = g2ml_oldSourceRuleSentence($code);
        }
    }

    if ($settings['ca_file'] !== '' && !is_file($settings['ca_file']))
    {
        $lines[] = 'The certificate file ' . $settings['ca_file'] . ' cannot be found.';
    }

    if (count($lines) > 0)
    {
        return ['ok' => false, 'message' => implode(PHP_EOL, $lines), 'settings' => []];
    }

    return ['ok' => true, 'message' => '', 'settings' => $settings];
}

/**
 * One option's value, or the default when it was not given (or was empty).
 *
 * @param  array<string, string> $options
 * @param  string                $name
 * @param  string                $default
 * @return string
 */
function g2ml_move_option(array $options, string $name, string $default = ''): string
{
    $value = $default;

    if (isset($options[$name]) && $options[$name] !== '')
    {
        $value = $options[$name];
    }

    return $value;
}

/**
 * Whether any option that only makes sense with --copy-from-old or --finish
 * was given.
 *
 * @param  array<string, string> $options
 * @return bool
 */
function g2ml_move_has_old_source_options(array $options): bool
{
    $names = ['temp-db', 'old-host', 'old-port', 'old-user', 'old-encryption', 'old-ca-file', 'old-private-network', 'then-move', 'new-encryption', 'new-ca-file'];

    foreach ($names as $name)
    {
        if (isset($options[$name]))
        {
            return true;
        }
    }

    return false;
}

/**
 * Read the settings for the NEW server: from the environment (G2ML_MOVE_DB_*)
 * or from the credentials file, then the --new-db override. The name must be
 * a plain name. Nothing is connected here.
 *
 * @param  array<string, string> $options
 * @return array{ok: bool, message: string, host: string, port: int, user: string, pass: string, socket: string, name: string}
 */
function g2ml_move_new_settings(array $options): array
{
    $settings = ['ok' => false, 'message' => '', 'host' => '', 'port' => 3306, 'user' => '', 'pass' => '', 'socket' => '', 'name' => ''];

    $environmentUser = getenv('G2ML_MOVE_DB_USER');

    if (is_string($environmentUser) && $environmentUser !== '')
    {
        $settings['user']   = $environmentUser;
        $settings['host']   = (string) getenv('G2ML_MOVE_DB_HOST');
        $settings['pass']   = (string) getenv('G2ML_MOVE_DB_PASS');
        $settings['socket'] = (string) getenv('G2ML_MOVE_DB_SOCKET');
        $portText           = (string) getenv('G2ML_MOVE_DB_PORT');

        if ($portText !== '')
        {
            $settings['port'] = (int) $portText;
        }

        if ($settings['host'] === '')
        {
            $settings['host'] = '127.0.0.1';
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
            $settings['message'] = 'No credentials file at ' . $credsPath . ' (or set G2ML_MOVE_DB_USER and the others).';

            return $settings;
        }

        require_once $credsPath;

        if (!defined('DB_HOST') || !defined('DB_USER') || !defined('DB_PASS'))
        {
            $settings['message'] = 'The credentials file does not define DB_HOST, DB_USER and DB_PASS.';

            return $settings;
        }

        $settings['host'] = (string) constant('DB_HOST');
        $settings['user'] = (string) constant('DB_USER');
        $settings['pass'] = (string) constant('DB_PASS');

        if (defined('DB_PORT'))
        {
            $settings['port'] = (int) constant('DB_PORT');
        }

        if (defined('DB_NAME'))
        {
            $settings['name'] = (string) constant('DB_NAME');
        }
    }

    if (isset($options['new-db']) && $options['new-db'] !== '')
    {
        $settings['name'] = $options['new-db'];
    }

    if (!g2ml_move_valid_name($settings['name']))
    {
        $settings['message'] = 'Give the new database with --new-db=NAME (letters, digits and _ only).';

        return $settings;
    }

    $settings['ok'] = true;

    return $settings;
}

/**
 * Open the NEW database with the settings from g2ml_move_new_settings().
 * Prints the reason and returns false when it cannot connect.
 *
 * @param  array<string, mixed> $settings
 * @return mysqli|false
 */
function g2ml_move_connect(array $settings): mysqli|false
{
    mysqli_report(MYSQLI_REPORT_OFF);
    $db = mysqli_init();

    if ($db === false)
    {
        fwrite(STDERR, 'mysqli is not available.' . PHP_EOL);
        return false;
    }

    $socketArgument = null;

    if ((string) $settings['socket'] !== '')
    {
        $socketArgument = (string) $settings['socket'];
    }

    if (@mysqli_real_connect($db, (string) $settings['host'], (string) $settings['user'], (string) $settings['pass'], (string) $settings['name'], (int) $settings['port'], $socketArgument) === false)
    {
        fwrite(STDERR, 'Could not connect to the new database ' . (string) $settings['name'] . ': ' . mysqli_connect_error() . PHP_EOL);
        return false;
    }

    mysqli_set_charset($db, 'utf8mb4');

    return $db;
}

/**
 * Where the old password comes from: the environment variable when it is set
 * and not empty; otherwise a hidden prompt when a terminal is attached; otherwise
 * nowhere (the program then refuses). It never comes from the command line.
 *
 * @param  string $fromEnvironment  The value of G2ML_OLD_PASSWORD ('' when unset).
 * @param  bool   $terminal         Whether a terminal is attached to the input.
 * @return string  'environment', 'prompt' or 'none'.
 */
function g2ml_move_password_source(string $fromEnvironment, bool $terminal): string
{
    if ($fromEnvironment !== '')
    {
        return 'environment';
    }

    if ($terminal)
    {
        return 'prompt';
    }

    return 'none';
}

/**
 * The terminal settings that must be put back if the program stops while the
 * typing is hidden. Kept here so the shutdown and interrupt handlers can reach
 * it. Pass a string to set it; pass '' to clear it. Returns what is held.
 *
 * @param  string|null $setTo
 * @return string
 */
function g2ml_move_terminal_pending(?string $setTo = null): string
{
    static $pending = '';

    if ($setTo !== null)
    {
        $pending = $setTo;
    }

    return $pending;
}

/**
 * Put the terminal back the way it was, if the typing was hidden. Safe to call
 * more than once: it does nothing after the first time.
 *
 * @return void
 */
function g2ml_move_terminal_restore(): void
{
    $saved = g2ml_move_terminal_pending();

    if ($saved === '')
    {
        return;
    }

    g2ml_move_terminal_pending('');
    shell_exec('stty ' . escapeshellarg($saved) . ' 2>/dev/null');
}

/**
 * Handler for Ctrl+C and kill signals while the typing is hidden: put the
 * terminal back, then stop with code 130 (the usual code for Ctrl+C).
 *
 * @param  int $signal
 * @return void
 */
function g2ml_move_on_interrupt(int $signal): void
{
    g2ml_move_terminal_restore();
    exit(130);
}

/**
 * Read one line from the terminal with the typing hidden. The terminal's
 * settings are saved first and put back afterwards, even when the read fails.
 * If the program is stopped with Ctrl+C (or a kill signal) the settings are
 * put back too, when the PHP "pcntl" extension is present. Without that
 * extension, a program killed with the KILL signal cannot put them back; the
 * owner then runs "stty echo" in the same terminal. Returns false when the
 * typing cannot be hidden (no "stty"), so nothing is shown on the screen.
 *
 * @param  string $prompt  The words shown before the typing.
 * @return string|false
 */
function g2ml_move_read_hidden_line(string $prompt = 'Old database password (typing is hidden): '): string|false
{
    static $registered = false;

    // Save the terminal's settings so they can be put back exactly.
    $saved = shell_exec('stty -g 2>/dev/null');

    if (!is_string($saved) || trim($saved) === '')
    {
        return false;
    }

    g2ml_move_terminal_pending(trim($saved));

    if ($registered === false)
    {
        // Runs on every normal exit, including a stop that is not a signal.
        register_shutdown_function('g2ml_move_terminal_restore');
        $registered = true;
    }

    $signals = function_exists('pcntl_signal') && function_exists('pcntl_async_signals');

    if ($signals)
    {
        // Deliver signals between PHP statements, so the handler can run while waiting for a line.
        pcntl_async_signals(true);
        pcntl_signal(SIGINT, 'g2ml_move_on_interrupt');
        pcntl_signal(SIGTERM, 'g2ml_move_on_interrupt');
    }

    $line = false;

    try
    {
        shell_exec('stty -echo 2>/dev/null'); // Stop the typed letters from showing.
        fwrite(STDERR, $prompt);
        $line = fgets(STDIN);
    }
    finally
    {
        g2ml_move_terminal_restore(); // Put the terminal back, even if reading failed.

        if ($signals)
        {
            pcntl_signal(SIGINT, SIG_DFL);
            pcntl_signal(SIGTERM, SIG_DFL);
        }

        fwrite(STDERR, PHP_EOL);
    }

    if (!is_string($line))
    {
        return false;
    }

    return rtrim($line, "\r\n");
}

/**
 * The name of the connection-tries file for this user. The user's number is
 * in the name, so two users of a shared temporary folder never share a file.
 *
 * @return string
 */
function g2ml_move_tries_file_path(): string
{
    $who = 'user';

    if (function_exists('posix_geteuid'))
    {
        $who = (string) posix_geteuid();
    }
    else
    {
        $name = (string) get_current_user();
        $safe = (string) preg_replace('/[^A-Za-z0-9]/', '', $name);

        if ($safe !== '')
        {
            $who = $safe;
        }
    }

    return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml-old-copy-tries-' . $who . '.txt';
}

/**
 * Say whether the connection-tries file may be used. It must not be a
 * symbolic link (a link could send the count somewhere else), and when it
 * already exists it must belong to this user (another user could have made it).
 *
 * @param  string $path      The file's path.
 * @return string  '' when it may be used, otherwise a plain sentence.
 */
function g2ml_move_tries_file_problem(string $path): string
{
    if (is_link($path))
    {
        return 'The file that counts connection tries is a link, so it is not used. Remove that link and run the command again.';
    }

    if (!file_exists($path))
    {
        return '';
    }

    if (function_exists('posix_geteuid') && fileowner($path) !== posix_geteuid())
    {
        return 'The file that counts connection tries belongs to another user, so it is not used. Remove it and run the command again.';
    }

    return '';
}

/**
 * Say whether a host means this computer: localhost, 127.0.0.1 or ::1, or a
 * local socket (which never leaves the computer).
 *
 * @param  string $host
 * @param  string $socket
 * @return bool
 */
function g2ml_move_is_local_host(string $host, string $socket): bool
{
    if ($socket !== '')
    {
        return true;
    }

    return in_array(strtolower($host), ['localhost', '127.0.0.1', '::1', '[::1]'], true);
}

/**
 * Work out how the NEW server connection is encrypted. The default is
 * "verify" (the certificate is checked), except for a local host, where the
 * default is "none" (nothing leaves this computer). "none" for a remote host
 * is allowed only when it is asked for by name, and it prints a warning.
 *
 * @param  array<string, string> $options
 * @param  string                $host
 * @param  string                $socket
 * @return array{ok: bool, message: string, encryption: string, ca_file: string, warning: string}
 */
function g2ml_move_new_encryption(array $options, string $host, string $socket): array
{
    $local   = g2ml_move_is_local_host($host, $socket);
    $default = 'verify';

    if ($local)
    {
        $default = 'none';
    }

    $encryption = g2ml_move_option($options, 'new-encryption', $default);
    $caFile     = g2ml_move_option($options, 'new-ca-file');
    $failure    = ['ok' => false, 'message' => '', 'encryption' => '', 'ca_file' => '', 'warning' => ''];

    if (!in_array($encryption, ['verify', 'noverify', 'none'], true))
    {
        $failure['message'] = 'Choose one of --new-encryption=verify, --new-encryption=noverify or --new-encryption=none.';
        return $failure;
    }

    if ($socket !== '' && $encryption !== 'none')
    {
        $failure['message'] = 'A connection through a local socket is not encrypted, because it never leaves this computer. Use --new-encryption=none with the socket.';
        return $failure;
    }

    if ($caFile !== '' && $encryption !== 'verify')
    {
        $failure['message'] = 'The certificate file is used only with --new-encryption=verify.';
        return $failure;
    }

    if ($caFile !== '' && !is_file($caFile))
    {
        $failure['message'] = 'The certificate file ' . $caFile . ' cannot be found.';
        return $failure;
    }

    $warning = '';

    if ($encryption === 'none' && $local === false)
    {
        $warning = 'WARNING: the connection to the NEW server is not encrypted, and that server is not this computer. The database password and every copied record cross the network readable by anyone who can see the traffic. Use this only if you understand that risk.';
    }

    if ($encryption === 'noverify')
    {
        $warning = 'WARNING: the certificate of the NEW server is not checked, so a fake server could receive the data. Use verify when the server supports it.';
    }

    return ['ok' => true, 'message' => '', 'encryption' => $encryption, 'ca_file' => $caFile, 'warning' => $warning];
}

/**
 * Say whether the session really is encrypted, from its cipher name (the value
 * of "SHOW SESSION STATUS LIKE 'Ssl_cipher'"). No encryption is needed for "none".
 *
 * @param  string $encryption  none, noverify or verify.
 * @param  string $cipher      The cipher name the server reported ('' when none).
 * @return bool
 */
function g2ml_move_cipher_ok(string $encryption, string $cipher): bool
{
    if ($encryption === 'none')
    {
        return true;
    }

    return $cipher !== '';
}

/**
 * Connect to the NEW server for the copy and the emptying. Encrypted with
 * the chosen setting; for "verify" the certificate is checked against the
 * given file or the system's list, through g2ml_oldSourceOpenEncrypted(). "noverify"
 * and "none" are handled in this file. After connecting, the session is checked to be encrypted. Prints the reason and
 * returns false when it cannot connect. The step route still uses
 * g2ml_move_connect(), unchanged.
 *
 * @param  array<string, mixed> $settings  From g2ml_move_new_settings(), with 'encryption' and 'ca_file'.
 * @return mysqli|false
 */
function g2ml_move_connect_copy(array $settings): mysqli|false
{
    $encryption = (string) $settings['encryption'];
    $socket     = (string) $settings['socket'];

    // The certificate-checked connection is the library's one implementation (old_source.php).
    if ($encryption === 'verify')
    {
        $opened = g2ml_oldSourceOpenEncrypted((string) $settings['host'], (int) $settings['port'], (string) $settings['user'], (string) $settings['pass'], (string) $settings['name'], (string) $settings['ca_file']);

        if ($opened['ok'] !== true || !($opened['link'] instanceof mysqli))
        {
            fwrite(STDERR, 'Could not connect to the new database ' . (string) $settings['name'] . ' with a checked certificate: ' . $opened['message'] . PHP_EOL);
            return false;
        }

        return $opened['link'];
    }

    // "noverify" and "none" are handled here: the library's helper only offers the checked connection.
    mysqli_report(MYSQLI_REPORT_OFF);
    $db = mysqli_init();

    if ($db === false)
    {
        fwrite(STDERR, 'mysqli is not available.' . PHP_EOL);
        return false;
    }

    $flags = 0;

    if ($encryption === 'noverify')
    {
        $flags = MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_DONT_VERIFY_SERVER_CERT;
    }

    $db->options(MYSQLI_OPT_CONNECT_TIMEOUT, G2ML_OLD_SOURCE_CONNECT_SECONDS);
    $db->options(MYSQLI_OPT_READ_TIMEOUT, G2ML_OLD_SOURCE_READ_SECONDS);

    $socketArgument = null;

    if ($socket !== '')
    {
        $socketArgument = $socket;
    }

    if (@mysqli_real_connect($db, (string) $settings['host'], (string) $settings['user'], (string) $settings['pass'], (string) $settings['name'], (int) $settings['port'], $socketArgument, $flags) === false)
    {
        fwrite(STDERR, 'Could not connect to the new database ' . (string) $settings['name'] . ' (the connection was ' . $encryption . '): ' . mysqli_connect_error() . PHP_EOL);
        return false;
    }

    if ($encryption === 'noverify' && $socket === '')
    {
        $cipher = '';
        $status = $db->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'");

        if ($status instanceof mysqli_result)
        {
            $row = $status->fetch_row();

            if (is_array($row) && isset($row[1]))
            {
                $cipher = (string) $row[1];
            }

            $status->free();
        }

        if (g2ml_move_cipher_ok($encryption, $cipher) === false)
        {
            fwrite(STDERR, 'The new server did not give an encrypted connection, so nothing was copied. Check the server before trying again.' . PHP_EOL);
            $db->close();
            return false;
        }
    }

    $db->set_charset('utf8mb4');

    return $db;
}

/**
 * Get the old password, from the environment or by asking. The password is
 * returned to the caller only; it is never printed, logged or put in a message.
 *
 * @return array{ok: bool, password: string, message: string}
 */
function g2ml_move_old_password(): array
{
    $fromEnvironment = '';
    $value           = getenv('G2ML_OLD_PASSWORD');

    if (is_string($value))
    {
        $fromEnvironment = $value;
    }

    $terminal = false;

    if (function_exists('stream_isatty') && stream_isatty(STDIN))
    {
        $terminal = true;
    }

    $source = g2ml_move_password_source($fromEnvironment, $terminal);

    if ($source === 'environment')
    {
        return ['ok' => true, 'password' => $fromEnvironment, 'message' => ''];
    }

    if ($source === 'prompt')
    {
        $typed = g2ml_move_read_hidden_line();

        if (!is_string($typed))
        {
            return ['ok' => false, 'password' => '', 'message' => 'The password could not be typed in with the typing hidden, so nothing was connected. Set G2ML_OLD_PASSWORD instead.'];
        }

        if ($typed === '')
        {
            return ['ok' => false, 'password' => '', 'message' => 'No old database password was typed, so nothing was connected.'];
        }

        return ['ok' => true, 'password' => $typed, 'message' => ''];
    }

    return ['ok' => false, 'password' => '', 'message' => 'No old database password was given, so nothing was connected. Set the environment variable G2ML_OLD_PASSWORD, or run this in a terminal so the program asks you to type it.'];
}

/**
 * The full path of the install lock file that marks a finished install.
 *
 * @return string
 */
function g2ml_move_lock_file_path(): string
{
    // The folder is named first, then the file in it: the file is absent on a site not yet installed.
    $authFolder = dirname(__DIR__) . DIRECTORY_SEPARATOR . '_auth_keys';

    return $authFolder . DIRECTORY_SEPARATOR . '.installed';
}

/**
 * Get a global administrator's user name and password for the import gate
 * (owner decision D-134). The user name comes from G2ML_ADMIN_USER or is typed
 * when a terminal is attached; the password comes from G2ML_ADMIN_PASSWORD or
 * is typed with the typing hidden. Neither is ever taken from the command
 * line, printed or kept.
 *
 * @return array{ok: bool, username: string, password: string, message: string}
 */
function g2ml_move_admin_credentials(): array
{
    $username = '';
    $password = '';
    $fromUser = getenv('G2ML_ADMIN_USER');
    $fromPass = getenv('G2ML_ADMIN_PASSWORD');

    if (is_string($fromUser))
    {
        $username = $fromUser;
    }

    if (is_string($fromPass))
    {
        $password = $fromPass;
    }

    $terminal = false;

    if (function_exists('stream_isatty') && stream_isatty(STDIN))
    {
        $terminal = true;
    }

    if ($username === '' && $terminal)
    {
        fwrite(STDERR, 'Global administrator user name: ');
        $typedName = fgets(STDIN);

        if (is_string($typedName))
        {
            $username = trim($typedName);
        }
    }

    if ($password === '' && $terminal)
    {
        $typed = g2ml_move_read_hidden_line('Global administrator password (typing is hidden): ');

        if (is_string($typed))
        {
            $password = $typed;
        }
    }

    if ($username === '' || $password === '')
    {
        return ['ok' => false, 'username' => '', 'password' => '', 'message' => 'This site is already installed, so a global administrator must prove who they are. Set G2ML_ADMIN_USER and G2ML_ADMIN_PASSWORD, or run this in a terminal so the program asks.'];
    }

    return ['ok' => true, 'username' => $username, 'password' => $password, 'message' => ''];
}

/**
 * The import gate for the command line (owner decision D-134). On a first
 * install (no global administrator yet, no install lock file) nothing is asked.
 * On an installed site a global administrator's user name and password are
 * needed. Reads only: a refusal leaves the database as it was.
 *
 * @param  mysqli $db            The NEW site's database.
 * @param  string $siteDatabase  The site database being written (--new-db); the connection must be on it.
 * @return int  0 when allowed, 4 when refused (the reason is written to the error output).
 */
function g2ml_move_gate(mysqli $db, string $siteDatabase): int
{
    $lockFile = g2ml_move_lock_file_path();
    $first    = g2ml_oldImportAllowed($db, $lockFile, ['site_database' => $siteDatabase, 'channel' => 'command_line']);

    if ($first['allowed'] === true)
    {
        return 0;
    }

    $credentials = g2ml_move_admin_credentials();

    if ($credentials['ok'] !== true)
    {
        fwrite(STDERR, $credentials['message'] . PHP_EOL);
        return 4;
    }

    $decision = g2ml_oldImportAllowed($db, $lockFile, ['site_database' => $siteDatabase, 'channel' => 'command_line', 'username' => $credentials['username'], 'password' => $credentials['password']]);

    if ($decision['allowed'] !== true)
    {
        fwrite(STDERR, $decision['message'] . PHP_EOL);
        return 4;
    }

    echo 'Signed in as a global administrator for this import.' . PHP_EOL;

    return 0;
}

/**
 * Run the check, the move and the verification the way --step asks.
 *
 * @param  mysqli               $db
 * @param  string               $sqlDir
 * @param  string               $oldDatabase  The database the move reads from.
 * @param  string               $step         check, move, verify or all.
 * @param  array<string, string> $options     The command-line options (already checked).
 * @return int  The exit code (see g2ml_move_main()).
 */
function g2ml_move_run_steps(mysqli $db, string $sqlDir, string $oldDatabase, string $step, array $options): int
{
    $acceptColumns = g2ml_move_option($options, 'accept-columns');
    $acceptRequest = isset($options['accept-request-data']);
    $linksOwner    = null;

    if (g2ml_move_option($options, 'links-owner') !== '')
    {
        $linksOwner = g2ml_move_option($options, 'links-owner');
    }

    $exitCode = 0;

    if ($step === 'check')
    {
        $check = g2ml_move_check($db, $sqlDir, $oldDatabase, $acceptColumns, $acceptRequest);
        g2ml_move_print_result($check);

        if (!$check['ok'])
        {
            $exitCode = 1;
        }
    }

    if ($step === 'move' || $step === 'all')
    {
        $moved = g2ml_move_move($db, $sqlDir, $oldDatabase, $linksOwner, 'g2ml_move_print_result', $acceptColumns, $acceptRequest);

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

    return $exitCode;
}

/**
 * Copy every old table into the temporary database until the copy is
 * finished, a step fails, or the run has gone on for too long. Each run of
 * g2ml_oldCopyRun() carries on from the saved point, so a stop is safe.
 *
 * @param  mysqli $old
 * @param  mysqli $new
 * @param  string $oldDatabase
 * @param  string $tempDb
 * @param  string $newName     The new site's own database name (never touched).
 * @param  array<string, mixed> $allow
 * @return bool  True when the copy is finished.
 */
function g2ml_move_copy_all(mysqli $old, mysqli $new, string $oldDatabase, string $tempDb, string $newName, array $allow): bool
{
    $runs = 0;

    while (true)
    {
        $run  = g2ml_oldCopyRun($old, $new, $oldDatabase, $tempDb, $newName, $allow, G2ML_MOVE_COPY_SLICE_SECONDS);
        $runs = $runs + 1;

        if ($run['ok'] !== true)
        {
            fwrite(STDERR, 'THE COPY STOPPED: ' . $run['message'] . PHP_EOL);
            return false;
        }

        if ($run['done'] === true)
        {
            echo 'The copy is finished (100% done).' . PHP_EOL;
            return true;
        }

        echo 'Copying... ' . (string) $run['percent'] . '% done so far.' . PHP_EOL;

        if ($runs >= G2ML_MOVE_MAX_BATCHES)
        {
            fwrite(STDERR, 'The copy has not finished after many runs. Run the same command again to carry on.' . PHP_EOL);
            return false;
        }
    }
}

/**
 * The work of --copy-from-old and --finish once the old server is connected:
 * the fit check, then the copy (and the move, with --then-move), or the
 * emptying of the temporary database.
 *
 * @param  mysqli               $old
 * @param  string               $oldDatabase
 * @param  string               $sqlDir
 * @param  array<string, string> $options
 * @param  array<string, mixed>  $newSettings  From g2ml_move_new_settings().
 * @param  bool                 $copying       --copy-from-old was given.
 * @param  bool                 $finishing     --finish was given.
 * @return int  The exit code (see g2ml_move_main()).
 */
function g2ml_move_old_work(mysqli $old, string $oldDatabase, string $sqlDir, array $options, array $newSettings, bool $copying, bool $finishing): int
{
    $tempDb   = g2ml_move_option($options, 'temp-db');
    $newName  = (string) $newSettings['name'];
    $accepted = [];

    if (g2ml_move_option($options, 'accept-columns') !== '')
    {
        $accepted = explode(',', g2ml_move_option($options, 'accept-columns'));
    }

    // Does the old database fit the move? Reads only; changes nothing.
    $fit = g2ml_oldSourceFitRun($old, $oldDatabase, $accepted);

    if ($fit['ok'] !== true)
    {
        fwrite(STDERR, $fit['message'] . PHP_EOL);
        return 1;
    }

    $check = $fit['check'];

    foreach ($check['sentences'] as $sentence)
    {
        echo $sentence . PHP_EOL;
    }

    if ($check['database_found'] !== true)
    {
        return 1;
    }

    if ($check['ok'] !== true)
    {
        $blocking = count($check['missing_tables']) + count($check['missing_columns']) + count($check['wrong_columns']);

        if ($blocking > 0)
        {
            fwrite(STDERR, 'The old database does not fit the move, so nothing was copied.' . PHP_EOL);
            return 1;
        }

        echo 'Nothing was copied. Look at the columns listed above. If they are harmless, run the same command again with --accept-columns=TABLE.COLUMN,... (the names listed).' . PHP_EOL;
        return 3;
    }

    echo 'The old database fits the move.' . PHP_EOL;

    $new = g2ml_move_connect_copy($newSettings);

    if ($new === false)
    {
        return 1;
    }

    $exitCode = 0;

    // Before the long copy: does every old value fit its new column? (#402)
    // The dry run checks this too, but only after the copy, which takes
    // minutes on the real export.
    if ($copying)
    {
        // Reads only, on both sides.
        $lengths = g2ml_oldSourceFitLengthsRun($old, $oldDatabase, $new);

        // The check could not be made at all.
        if ($lengths['ok'] !== true)
        {
            // Say why, and copy nothing.
            fwrite(STDERR, $lengths['message'] . ' Nothing was copied.' . PHP_EOL);
            mysqli_close($new);
            return 1;
        }

        // Each sentence: names and numbers only, never a value.
        foreach ($lengths['check']['sentences'] as $sentence)
        {
            // To the error stream when it is a problem, otherwise to the normal output.
            if ($lengths['check']['ok'] === true)
            {
                echo $sentence . PHP_EOL;
            }
            else
            {
                fwrite(STDERR, $sentence . PHP_EOL);
            }
        }

        // A value would not fit: stop before copying anything.
        if ($lengths['check']['ok'] !== true)
        {
            mysqli_close($new);
            return 1;
        }
    }

    if ($copying)
    {
        if (!g2ml_move_copy_all($old, $new, $oldDatabase, $tempDb, $newName, $check['allow_list']))
        {
            mysqli_close($new);
            return 1;
        }

        if (isset($options['then-move']))
        {
            $exitCode = g2ml_move_run_steps($new, $sqlDir, $tempDb, 'all', $options);
        }
    }

    if ($finishing)
    {
        $emptied = g2ml_oldCopyEmpty($new, $tempDb, $newName, $oldDatabase, $check['allow_list']);
        echo $emptied['message'] . PHP_EOL;

        if ($emptied['ok'] !== true)
        {
            $exitCode = 1;
        }
    }

    mysqli_close($new);

    return $exitCode;
}

/**
 * --copy-from-old and --finish: the copy from the OLD server (which may be on
 * another server) into the temporary database on the NEW server, and the
 * emptying of that temporary database. Both connect to the old server
 * read-only, with the password from G2ML_OLD_PASSWORD or typed when asked.
 *
 * @param  array<string, string> $options    The checked command-line options.
 * @param  string                $oldDatabase  The old database's name on the old server.
 * @param  string                $sqlDir    The web/_sql folder.
 * @return int  The exit code (see g2ml_move_main()).
 */
function g2ml_move_old_source_main(array $options, string $oldDatabase, string $sqlDir): int
{
    $copying   = isset($options['copy-from-old']);
    $finishing = isset($options['finish']);

    if ($copying && $finishing)
    {
        fwrite(STDERR, '--copy-from-old and --finish cannot be used together. Copy first, then run --finish on its own.' . PHP_EOL);
        return 2;
    }

    if (isset($options['step']) || isset($options['write-sql']))
    {
        fwrite(STDERR, '--step and --write-sql are not used with --copy-from-old or --finish.' . PHP_EOL);
        return 2;
    }

    if ($finishing && isset($options['then-move']))
    {
        fwrite(STDERR, '--then-move is used only with --copy-from-old (it runs after the copy).' . PHP_EOL);
        return 2;
    }

    $oldSettings = g2ml_move_old_settings($options);

    if ($oldSettings['ok'] !== true)
    {
        fwrite(STDERR, $oldSettings['message'] . PHP_EOL);
        return 2;
    }

    $tempDb = g2ml_move_option($options, 'temp-db');

    if (!g2ml_move_valid_name($tempDb))
    {
        fwrite(STDERR, 'Give the temporary database with --temp-db=NAME (letters, digits and _ only).' . PHP_EOL);
        return 2;
    }

    if (strcasecmp($tempDb, $oldDatabase) === 0)
    {
        fwrite(STDERR, 'The temporary and old databases must be different.' . PHP_EOL);
        return 2;
    }

    $newSettings = g2ml_move_new_settings($options);

    if ($newSettings['ok'] !== true)
    {
        fwrite(STDERR, $newSettings['message'] . PHP_EOL);
        return 2;
    }

    if (strcasecmp((string) $newSettings['name'], $tempDb) === 0)
    {
        fwrite(STDERR, 'The temporary database must not be the new site\'s own database.' . PHP_EOL);
        return 2;
    }

    if (!g2ml_move_valid_column_list(g2ml_move_option($options, 'accept-columns')))
    {
        fwrite(STDERR, 'Give --accept-columns as TABLE.COLUMN names separated by commas.' . PHP_EOL);
        return 2;
    }

    // How the NEW server connection is encrypted (the default depends on whether the host is this computer).
    $newEncryption = g2ml_move_new_encryption($options, (string) $newSettings['host'], (string) $newSettings['socket']);

    if ($newEncryption['ok'] !== true)
    {
        fwrite(STDERR, $newEncryption['message'] . PHP_EOL);
        return 2;
    }

    if ($newEncryption['warning'] !== '')
    {
        fwrite(STDERR, $newEncryption['warning'] . PHP_EOL);
    }

    $newSettings['encryption'] = $newEncryption['encryption'];
    $newSettings['ca_file']    = $newEncryption['ca_file'];

    // The connection-tries file: one per user, and never a link.
    $dailyFile = g2ml_move_tries_file_path();
    $problem   = g2ml_move_tries_file_problem($dailyFile);

    if ($problem !== '')
    {
        fwrite(STDERR, $problem . PHP_EOL);
        return 1;
    }

    // The password is asked for only now, when every name has been checked.
    $password = g2ml_move_old_password();

    if ($password['ok'] !== true)
    {
        fwrite(STDERR, $password['message'] . PHP_EOL);
        return 2;
    }

    // Who may run the import (D-134): checked before the old server is connected to.
    $gateLink = g2ml_move_connect_copy($newSettings);

    if ($gateLink === false)
    {
        return 1;
    }

    $gate = g2ml_move_gate($gateLink, (string) $newSettings['name']);
    mysqli_close($gateLink);

    if ($gate !== 0)
    {
        return $gate;
    }

    echo 'Old database: ' . $oldDatabase . PHP_EOL . 'Temporary database (on the new server): ' . $tempDb . PHP_EOL;

    // The tries file holds only a count per day.
    $session = [];
    $opened    = g2ml_oldSourceOpen($oldSettings['settings'], $password['password'], $session, $dailyFile);

    if ($opened['ok'] !== true || !($opened['link'] instanceof mysqli))
    {
        fwrite(STDERR, $opened['message'] . PHP_EOL);
        return 1;
    }

    echo 'Connected to the old database (read-only).' . PHP_EOL;

    $exitCode = g2ml_move_old_work($opened['link'], $oldDatabase, $sqlDir, $options, $newSettings, $copying, $finishing);

    mysqli_close($opened['link']);

    return $exitCode;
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
            . '       [--copy-from-old [--then-move] | --finish] [--temp-db=NAME]' . PHP_EOL
            . '       [--old-host=HOST] [--old-port=PORT] [--old-user=USER]' . PHP_EOL
            . '       [--old-encryption=verify|noverify|none] [--old-ca-file=PATH]' . PHP_EOL
            . '       [--old-private-network]   (the old password: G2ML_OLD_PASSWORD, or typed)' . PHP_EOL
            . '       (an installed site also needs a global administrator: G2ML_ADMIN_USER and G2ML_ADMIN_PASSWORD, or typed)' . PHP_EOL
            . '       [--new-encryption=verify|noverify|none] [--new-ca-file=PATH]' . PHP_EOL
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

    // The copy from an old server and the emptying of its copy are their own runs.
    if (isset($options['copy-from-old']) || isset($options['finish']))
    {
        return g2ml_move_old_source_main($options, $oldDatabase, $sqlDir);
    }

    if (g2ml_move_has_old_source_options($options))
    {
        fwrite(STDERR, 'The --old-... options, --temp-db and --then-move are used only with --copy-from-old or --finish.' . PHP_EOL);
        return 2;
    }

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

    $newSettings = g2ml_move_new_settings($options);

    if ($newSettings['ok'] !== true)
    {
        fwrite(STDERR, $newSettings['message'] . PHP_EOL);
        return 2;
    }

    $name = (string) $newSettings['name'];

    if (strcasecmp($name, $oldDatabase) === 0)
    {
        fwrite(STDERR, 'The old and new databases must be different.' . PHP_EOL);
        return 2;
    }

    if (!g2ml_move_valid_column_list(g2ml_move_option($options, 'accept-columns')))
    {
        fwrite(STDERR, 'Give --accept-columns as TABLE.COLUMN names separated by commas.' . PHP_EOL);
        return 2;
    }

    $db = g2ml_move_connect($newSettings);

    if ($db === false)
    {
        return 1;
    }

    // The steps that write into the new site need the gate; the read-only checks stay open.
    if ($step === 'move' || $step === 'all')
    {
        $gate = g2ml_move_gate($db, $name);

        if ($gate !== 0)
        {
            mysqli_close($db);
            return $gate;
        }
    }

    echo 'New database: ' . $name . PHP_EOL . 'Old database: ' . $oldDatabase . PHP_EOL;

    $exitCode = g2ml_move_run_steps($db, $sqlDir, $oldDatabase, $step, $options);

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
