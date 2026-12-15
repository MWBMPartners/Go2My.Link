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

    // A failed replacement is an error, so stop instead of running unfilled SQL.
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

    // Run the whole text. A failure shows as a false return or, when mysqli is set to
    // report errors as exceptions, as an exception caught below.
    try
    {
        $started = mysqli_multi_query($db, $sql);

        // The database refused to start the statements, so keep its message.
        if ($started === false)
        {
            $error = mysqli_error($db);
        }
        else
        {
            while (true)
            {
                $result = mysqli_store_result($db);

                // A statement that returns rows: read them all into a list.
                if ($result instanceof mysqli_result)
                {
                    $rows = [];

                    // Read the rows one at a time.
                    while (true)
                    {
                        $row = mysqli_fetch_assoc($result);

                        // No more rows: stop reading.
                        if (!is_array($row))
                        {
                            break;
                        }

                        // Keep the row.
                        $rows[] = $row;
                    }

                    // Keep this result set and free the database's copy of it.
                    $resultSets[] = $rows;
                    mysqli_free_result($result);
                }

                // Stop when there are no more result sets.
                if (mysqli_more_results($db) === false)
                {
                    break;
                }

                // Move on to the next result set; if that fails, keep the message and stop.
                if (mysqli_next_result($db) === false)
                {
                    $error = mysqli_error($db);
                    break;
                }
            }

            // A statement that failed after the last result set still leaves an error number to report.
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

        // Something failed: report the error with the result sets read before it.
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

    // The file could not be read, so report that.
    if (!is_string($sql))
    {
        return ['ok' => false, 'error' => 'Could not read ' . $path, 'resultSets' => [], 'file' => $relative];
    }

    // Run the file with the old database's name filled in, and note which file it was.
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

        // The first column of the first row carries the label.
        $first = reset($rows[0]);

        // This is the wanted result set.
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

    // Pass the list of accepted columns to the SQL as a prepared value, never as SQL text.
    $statement = mysqli_prepare($db, 'SET @g2ml_dry_accept_columns = ?');

    // Preparing the statement failed.
    if ($statement === false)
    {
        return ['ok' => false, 'error' => 'Could not prepare the accepted columns: ' . mysqli_error($db), 'resultSets' => [], 'file' => 'dry_run.sql'];
    }

    // Give the database the list and close the statement.
    mysqli_stmt_bind_param($statement, 's', $acceptColumns);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);

    // The check reads 1 when the owner has accepted the request-data count, else 0.
    $acceptRequestDataValue = 0;

    // The owner accepted it.
    if ($acceptRequestData)
    {
        $acceptRequestDataValue = 1;
    }

    // Hand the choice to the check's SQL through a session variable.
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

    // Tell the caller about the check's result, when it asked to hear.
    if ($progress !== null)
    {
        $progress($check);
    }

    // A failed check stops the move before anything is changed.
    if (!$check['ok'])
    {
        return ['ok' => false, 'error' => 'The check before moving stopped: ' . $check['error'], 'results' => $results, 'batches' => 0];
    }

    // The owner of the links with no organisation or administrator, for migration 004. Set
    // through a prepared statement, so the name is never part of the SQL.
    $owner = mysqli_prepare($db, 'SET @g2ml_move_links_owner = ?');

    // The prepared statement could not be made.
    if ($owner === false)
    {
        return ['ok' => false, 'error' => 'Could not prepare the links owner: ' . mysqli_error($db), 'results' => $results, 'batches' => 0];
    }

    // Hand the links owner to the SQL through the session variable, then close the statement.
    mysqli_stmt_bind_param($owner, 's', $linksOwner);
    mysqli_stmt_execute($owner);
    mysqli_stmt_close($owner);

    // No activity-history batches have run yet.
    $batches = 0;

    // Run each file of the move in order.
    foreach (g2ml_move_files() as $relative)
    {
        if ($relative !== 'migrations/007_migrate_activity_log.sql')
        {
            $result    = g2ml_move_run_file($db, $sqlDir, $relative, $oldDatabase);
            $results[] = $result;

            // Tell the caller about this file's result, when it asked to hear.
            if ($progress !== null)
            {
                $progress($result);
            }

            // A file that failed stops the move; what ran before stays.
            if (!$result['ok'])
            {
                return ['ok' => false, 'error' => $relative . ' stopped: ' . $result['error'], 'results' => $results, 'batches' => $batches];
            }

            // This file is done; go to the next one.
            continue;
        }

        // The activity history: one batch per run of the file.
        while (true)
        {
            $result    = g2ml_move_run_file($db, $sqlDir, $relative, $oldDatabase);
            $results[] = $result;
            $batches   = $batches + 1;

            // Tell the caller about this batch, when it asked to hear.
            if ($progress !== null)
            {
                $progress($result);
            }

            // A batch that failed stops the move.
            if (!$result['ok'])
            {
                return ['ok' => false, 'error' => $relative . ' stopped: ' . $result['error'], 'results' => $results, 'batches' => $batches];
            }

            // Read the file's own report of how many rows it copied and how many are left.
            $report = g2ml_move_find($result['resultSets'], 'Old data move 007');

            // No report means the batch cannot be trusted, so stop.
            if ($report === null)
            {
                return ['ok' => false, 'error' => $relative . ' did not print its report', 'results' => $results, 'batches' => $batches];
            }

            // Nothing is left: the whole history is copied.
            if ((int) $report[0]['rowsLeft'] === 0)
            {
                break;
            }

            // Rows are left but none were copied, so another run would loop for ever; stop.
            if ((int) $report[0]['rowsCopied'] === 0)
            {
                return ['ok' => false, 'error' => $relative . ' copied nothing but says rows are left', 'results' => $results, 'batches' => $batches];
            }

            // Give up after the largest number of batches allowed.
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

    // The verification SQL reads 1 when link decisions are accepted, else 0.
    if ($acceptLinkDecisions)
    {
        $acceptLinks = 1;
    }

    // The same for the history decisions.
    if ($acceptHistoryDecisions)
    {
        $acceptHistory = 1;
    }

    // The whole file, every row: the ranges the setup wizard uses for its
    // pieces (#389) are emptied, so a connection used for them before
    // cannot cut this run short.
    mysqli_query($db, 'SET @g2ml_verify_accept_links = ' . $acceptLinks . ', @g2ml_verify_accept_history = ' . $acceptHistory
        . ', @g2ml_verify_old_from = NULL, @g2ml_verify_old_to = NULL, @g2ml_verify_new_from = NULL, @g2ml_verify_new_to = NULL');

    // Run the verification file; assume no decision is needed until its overall line says so.
    $result                  = g2ml_move_run_file($db, $sqlDir, 'verify_old_data_move.sql', $oldDatabase);
    $result['needsDecision'] = false;

    // The file itself failed to run, so hand that back.
    if (!$result['ok'])
    {
        return $result;
    }

    // Find the overall result set.
    $overall = g2ml_move_find($result['resultSets'], '5. Overall');

    // No overall line means the result cannot be judged.
    if ($overall === null)
    {
        $result['ok']    = false;
        $result['error'] = 'The verification did not print its overall line';

        // Hand back the failure.
        return $result;
    }

    // The overall line's verdict.
    $verdict = (string) $overall[0]['result'];

    // Everything is accounted for, but some questions still wait for the owner.
    if ($verdict === 'NEEDS YOUR DECISION')
    {
        $result['ok']            = false;
        $result['needsDecision'] = true;
        $result['error']         = 'NEEDS YOUR DECISION: ' . (string) $overall[0]['linkQuestions'] . ' link question(s) (sections 2 and 3) and '
            . (string) $overall[0]['historyQuestions'] . ' history question(s) (section 4). Decide each one; to accept them as they are, '
            . 'run again with --accept-link-decisions and/or --accept-history-decisions';

        // Hand back the result with the message about what to decide.
        return $result;
    }

    // Any verdict other than a pass is a failure.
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

    // The list of paths written, the files to write, and a counter for the file numbers.
    $written = [];
    $files   = array_merge(['dry_run.sql'], g2ml_move_files(), ['verify_old_data_move.sql']);
    $number  = 0;

    // Write each file in turn.
    foreach ($files as $relative)
    {
        $sql = file_get_contents($sqlDir . DIRECTORY_SEPARATOR . $relative);

        // A file that cannot be read stops the writing.
        if (!is_string($sql))
        {
            throw new RuntimeException('Could not read ' . $relative);
        }

        // Numbered in the order they must be run.
        $number = $number + 1;
        $target = $outDir . DIRECTORY_SEPARATOR . sprintf('%02d_', $number) . basename($relative);

        // Write the copy; a failed write stops the program.
        if (file_put_contents($target, g2ml_move_fill_names($sql, $oldDatabase)) === false)
        {
            throw new RuntimeException('Could not write ' . $target);
        }

        // Remember where this copy went.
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

    // The columns come from the first row.
    $columns = array_keys($rows[0]);
    $widths  = [];

    // Each column starts as wide as its heading.
    foreach ($columns as $column)
    {
        $widths[$column] = mb_strlen((string) $column);
    }

    // The text of every cell, row by row.
    $cells = [];

    // Go through each row.
    foreach ($rows as $row)
    {
        $line = [];

        // Go through each column of the row.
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

            // Cut a long cell short so the table stays readable.
            if (mb_strlen($text) > 80)
            {
                $text = mb_substr($text, 0, 77) . '...';
            }

            // Keep the text for this cell.
            $line[$column] = $text;

            // Widen the column to fit the longest cell.
            if (mb_strlen($text) > $widths[$column])
            {
                $widths[$column] = mb_strlen($text);
            }
        }

        // Keep the finished row.
        $cells[] = $line;
    }

    // The text so far, and the column headings.
    $output = '';
    $header = [];

    // Pad each heading to its column's width (multi-byte letters count as one).
    foreach ($columns as $column)
    {
        $header[] = str_pad((string) $column, $widths[$column] + (strlen((string) $column) - mb_strlen((string) $column)));
    }

    // Add the heading line.
    $output = $output . '  ' . implode(' | ', $header) . PHP_EOL;

    // Build one line of text for each row.
    foreach ($cells as $line)
    {
        $parts = [];

        // Pad each cell to its column's width.
        foreach ($columns as $column)
        {
            $parts[] = str_pad($line[$column], $widths[$column] + (strlen($line[$column]) - mb_strlen($line[$column])));
        }

        // Add the row's line.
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

    // Print each result set as a table.
    foreach ($result['resultSets'] as $rows)
    {
        echo g2ml_move_format_rows($rows);
    }

    // Say whether the file finished or stopped, and why.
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

            // A single dash is not a known form, so say only that.
            if (str_starts_with($argument, '-'))
            {
                return ['options' => [], 'error' => 'An option was not understood.'];
            }

            // Anything else that is not an option is not understood.
            return ['options' => [], 'error' => 'Not understood: ' . $argument];
        }

        // A password is never taken from the command line: it would stay in
        // the shell's history and be visible to other users of the machine.
        // The message does not repeat what was typed.
        if (preg_match('/pass/i', $matches[1]) === 1)
        {
            return ['options' => [], 'error' => 'A password is never taken from the command line. Set the environment variable G2ML_OLD_PASSWORD (old database) or G2ML_ADMIN_PASSWORD (global administrator), or leave the password out so the program asks you to type it.'];
        }

        // Only the listed options are accepted.
        if (!in_array($matches[1], $known, true))
        {
            return ['options' => [], 'error' => 'Unknown option: --' . $matches[1]];
        }

        // An option without "=" has an empty value.
        $value = '';

        // Take the text after the equals sign.
        if (isset($matches[2]))
        {
            $value = $matches[2];
        }

        // Switches that stand alone must not be given a value.
        if (in_array($matches[1], $flags, true) && $value !== '')
        {
            return ['options' => [], 'error' => 'Option --' . $matches[1] . ' does not take a value.'];
        }

        // Keep the option and its value.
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

    // Check the old server's settings against the program's rules and collect the sentences to show.
    $checked = g2ml_oldSourceCheckSettings($settings);
    $lines   = [];

    // Add a sentence for each rule that was broken.
    if ($checked['ok'] !== true)
    {
        foreach ($checked['errors'] as $code)
        {
            $lines[] = g2ml_oldSourceRuleSentence($code);
        }
    }

    // A named certificate file must exist.
    if ($settings['ca_file'] !== '' && !is_file($settings['ca_file']))
    {
        $lines[] = 'The certificate file ' . $settings['ca_file'] . ' cannot be found.';
    }

    // Any broken rule means the settings cannot be used.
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

    // Use the given value when it is not empty.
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

    // Report whether any of the old-server options was given.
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

    // The connection may come from the environment, for a throwaway local database.
    $environmentUser = getenv('G2ML_MOVE_DB_USER');

    // A user name in the environment means every setting comes from the environment.
    if (is_string($environmentUser) && $environmentUser !== '')
    {
        $settings['user']   = $environmentUser;
        $settings['host']   = (string) getenv('G2ML_MOVE_DB_HOST');
        $settings['pass']   = (string) getenv('G2ML_MOVE_DB_PASS');
        $settings['socket'] = (string) getenv('G2ML_MOVE_DB_SOCKET');
        $portText           = (string) getenv('G2ML_MOVE_DB_PORT');

        // A port in the environment replaces the default.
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

        // A credentials file given on the command line replaces the shared one.
        if (isset($options['creds']) && $options['creds'] !== '')
        {
            $credsPath = $options['creds'];
        }

        // The credentials file must exist.
        if (!is_file($credsPath))
        {
            $settings['message'] = 'No credentials file at ' . $credsPath . ' (or set G2ML_MOVE_DB_USER and the others).';

            // Report that no file was found.
            return $settings;
        }

        require_once $credsPath;

        // The file must define the host, user and password.
        if (!defined('DB_HOST') || !defined('DB_USER') || !defined('DB_PASS'))
        {
            $settings['message'] = 'The credentials file does not define DB_HOST, DB_USER and DB_PASS.';

            // Report what is missing.
            return $settings;
        }

        // Read the host, user and password the file defines.
        $settings['host'] = (string) constant('DB_HOST');
        $settings['user'] = (string) constant('DB_USER');
        $settings['pass'] = (string) constant('DB_PASS');

        // The port is optional in the file.
        if (defined('DB_PORT'))
        {
            $settings['port'] = (int) constant('DB_PORT');
        }

        // So is the database name.
        if (defined('DB_NAME'))
        {
            $settings['name'] = (string) constant('DB_NAME');
        }
    }

    // The --new-db option overrides the name in the file.
    if (isset($options['new-db']) && $options['new-db'] !== '')
    {
        $settings['name'] = $options['new-db'];
    }

    // The name must be safe to put into SQL.
    if (!g2ml_move_valid_name($settings['name']))
    {
        $settings['message'] = 'Give the new database with --new-db=NAME (letters, digits and _ only).';

        // Report the bad name.
        return $settings;
    }

    // All settings are good.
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

    // Without the mysqli extension nothing can connect.
    if ($db === false)
    {
        fwrite(STDERR, 'mysqli is not available.' . PHP_EOL);
        return false;
    }

    // A socket is used only when one was given.
    $socketArgument = null;

    // A socket given in the settings replaces host and port.
    if ((string) $settings['socket'] !== '')
    {
        $socketArgument = (string) $settings['socket'];
    }

    // Connect with the settings; a failure is reported on the error stream.
    if (@mysqli_real_connect($db, (string) $settings['host'], (string) $settings['user'], (string) $settings['pass'], (string) $settings['name'], (int) $settings['port'], $socketArgument) === false)
    {
        fwrite(STDERR, 'Could not connect to the new database ' . (string) $settings['name'] . ': ' . mysqli_connect_error() . PHP_EOL);
        return false;
    }

    // Use the full Unicode character set.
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

    // With no environment variable, a terminal can be asked.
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

    // A new value replaces what is saved.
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

    // Nothing saved means the terminal needs no restoring.
    if ($saved === '')
    {
        return;
    }

    // Forget the saved settings and put the terminal back as it was.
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

    // No saved settings means this is not a terminal that can hide typing.
    if (!is_string($saved) || trim($saved) === '')
    {
        return false;
    }

    // Remember the settings so they can be restored on any way out.
    g2ml_move_terminal_pending(trim($saved));

    if ($registered === false)
    {
        // Runs on every normal exit, including a stop that is not a signal.
        register_shutdown_function('g2ml_move_terminal_restore');
        $registered = true;
    }

    // Signals can be handled only when both signal functions exist.
    $signals = function_exists('pcntl_signal') && function_exists('pcntl_async_signals');

    if ($signals)
    {
        // Deliver signals between PHP statements, so the handler can run while waiting for a line.
        pcntl_async_signals(true);
        pcntl_signal(SIGINT, 'g2ml_move_on_interrupt');
        pcntl_signal(SIGTERM, 'g2ml_move_on_interrupt');
    }

    // Nothing has been read yet.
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

        // Put the default signal handling back.
        if ($signals)
        {
            pcntl_signal(SIGINT, SIG_DFL);
            pcntl_signal(SIGTERM, SIG_DFL);
        }

        // Move to a new line, because the typed Enter was not shown.
        fwrite(STDERR, PHP_EOL);
    }

    // Nothing could be read.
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

    // Use the numeric user id when the function exists, else the account name.
    if (function_exists('posix_geteuid'))
    {
        $who = (string) posix_geteuid();
    }
    else
    {
        $name = (string) get_current_user();
        $safe = (string) preg_replace('/[^A-Za-z0-9]/', '', $name);

        // Use the name only when something is left after removing odd characters.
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

    // No file yet is fine.
    if (!file_exists($path))
    {
        return '';
    }

    // A file owned by another user must not be trusted.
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

    // A local server needs no encryption by default.
    if ($local)
    {
        $default = 'none';
    }

    // Read the options and prepare the answer to give when they are wrong.
    $encryption = g2ml_move_option($options, 'new-encryption', $default);
    $caFile     = g2ml_move_option($options, 'new-ca-file');
    $failure    = ['ok' => false, 'message' => '', 'encryption' => '', 'ca_file' => '', 'warning' => ''];

    // Only the three listed settings are known.
    if (!in_array($encryption, ['verify', 'noverify', 'none'], true))
    {
        $failure['message'] = 'Choose one of --new-encryption=verify, --new-encryption=noverify or --new-encryption=none.';
        return $failure;
    }

    // A socket never leaves the computer, so it cannot be encrypted.
    if ($socket !== '' && $encryption !== 'none')
    {
        $failure['message'] = 'A connection through a local socket is not encrypted, because it never leaves this computer. Use --new-encryption=none with the socket.';
        return $failure;
    }

    // A certificate file means nothing unless the certificate is checked.
    if ($caFile !== '' && $encryption !== 'verify')
    {
        $failure['message'] = 'The certificate file is used only with --new-encryption=verify.';
        return $failure;
    }

    // The named certificate file must exist.
    if ($caFile !== '' && !is_file($caFile))
    {
        $failure['message'] = 'The certificate file ' . $caFile . ' cannot be found.';
        return $failure;
    }

    // No warning unless one of the cases below applies.
    $warning = '';

    // An unencrypted connection to another computer is risky, so warn.
    if ($encryption === 'none' && $local === false)
    {
        $warning = 'WARNING: the connection to the NEW server is not encrypted, and that server is not this computer. The database password and every copied record cross the network readable by anyone who can see the traffic. Use this only if you understand that risk.';
    }

    // An unchecked certificate is risky, so warn.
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

        // The checked connection failed.
        if ($opened['ok'] !== true || !($opened['link'] instanceof mysqli))
        {
            fwrite(STDERR, 'Could not connect to the new database ' . (string) $settings['name'] . ' with a checked certificate: ' . $opened['message'] . PHP_EOL);
            return false;
        }

        // Hand back the open connection.
        return $opened['link'];
    }

    // "noverify" and "none" are handled here: the library's helper only offers the checked connection.
    mysqli_report(MYSQLI_REPORT_OFF);
    $db = mysqli_init();

    // Without the mysqli extension nothing can connect.
    if ($db === false)
    {
        fwrite(STDERR, 'mysqli is not available.' . PHP_EOL);
        return false;
    }

    // No special connection flags unless the certificate is not to be checked.
    $flags = 0;

    // Encrypt but do not check the server's certificate.
    if ($encryption === 'noverify')
    {
        $flags = MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_DONT_VERIFY_SERVER_CERT;
    }

    // Set how long to wait to connect and to read.
    $db->options(MYSQLI_OPT_CONNECT_TIMEOUT, G2ML_OLD_SOURCE_CONNECT_SECONDS);
    $db->options(MYSQLI_OPT_READ_TIMEOUT, G2ML_OLD_SOURCE_READ_SECONDS);

    // A socket is used only when one was given.
    $socketArgument = null;

    // Use the socket given in the settings.
    if ($socket !== '')
    {
        $socketArgument = $socket;
    }

    // Connect with the flags; a failure is reported on the error stream.
    if (@mysqli_real_connect($db, (string) $settings['host'], (string) $settings['user'], (string) $settings['pass'], (string) $settings['name'], (int) $settings['port'], $socketArgument, $flags) === false)
    {
        fwrite(STDERR, 'Could not connect to the new database ' . (string) $settings['name'] . ' (the connection was ' . $encryption . '): ' . mysqli_connect_error() . PHP_EOL);
        return false;
    }

    // With an unchecked certificate, confirm that the connection is encrypted anyway.
    if ($encryption === 'noverify' && $socket === '')
    {
        $cipher = '';
        $status = $db->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'");

        // Ask the server which cipher this connection uses.
        if ($status instanceof mysqli_result)
        {
            $row = $status->fetch_row();

            // The second column holds the cipher name.
            if (is_array($row) && isset($row[1]))
            {
                $cipher = (string) $row[1];
            }

            // Release the result.
            $status->free();
        }

        // Stop when the server did not give an encrypted connection.
        if (g2ml_move_cipher_ok($encryption, $cipher) === false)
        {
            fwrite(STDERR, 'The new server did not give an encrypted connection, so nothing was copied. Check the server before trying again.' . PHP_EOL);
            $db->close();
            return false;
        }
    }

    // Use the full Unicode character set.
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

    // Use the password from the environment when it is set.
    if (is_string($value))
    {
        $fromEnvironment = $value;
    }

    // Find out whether this program is run from a terminal.
    $terminal = false;

    // A terminal can ask for the password.
    if (function_exists('stream_isatty') && stream_isatty(STDIN))
    {
        $terminal = true;
    }

    // Decide where the password comes from.
    $source = g2ml_move_password_source($fromEnvironment, $terminal);

    // It came from the environment.
    if ($source === 'environment')
    {
        return ['ok' => true, 'password' => $fromEnvironment, 'message' => ''];
    }

    // Ask for it with the typing hidden.
    if ($source === 'prompt')
    {
        $typed = g2ml_move_read_hidden_line();

        // The typing could not be hidden, so do not ask.
        if (!is_string($typed))
        {
            return ['ok' => false, 'password' => '', 'message' => 'The password could not be typed in with the typing hidden, so nothing was connected. Set G2ML_OLD_PASSWORD instead.'];
        }

        // Nothing was typed.
        if ($typed === '')
        {
            return ['ok' => false, 'password' => '', 'message' => 'No old database password was typed, so nothing was connected.'];
        }

        // A password was typed.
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

    // Use the administrator's name from the environment when it is set.
    if (is_string($fromUser))
    {
        $username = $fromUser;
    }

    // Use the administrator's password from the environment when it is set.
    if (is_string($fromPass))
    {
        $password = $fromPass;
    }

    // Find out whether this program is run from a terminal.
    $terminal = false;

    // A terminal can ask for what is missing.
    if (function_exists('stream_isatty') && stream_isatty(STDIN))
    {
        $terminal = true;
    }

    // Ask for the user name when none was given.
    if ($username === '' && $terminal)
    {
        fwrite(STDERR, 'Global administrator user name: ');
        $typedName = fgets(STDIN);

        // Use what was typed, without surrounding blank characters.
        if (is_string($typedName))
        {
            $username = trim($typedName);
        }
    }

    // Ask for the password with the typing hidden when none was given.
    if ($password === '' && $terminal)
    {
        $typed = g2ml_move_read_hidden_line('Global administrator password (typing is hidden): ');

        // Use what was typed.
        if (is_string($typed))
        {
            $password = $typed;
        }
    }

    // Both are needed; a missing one means the administrator cannot be checked.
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

    // A first install, or an import the gate allows without credentials, may go on.
    if ($first['allowed'] === true)
    {
        return 0;
    }

    // Otherwise a global administrator must give their name and password.
    $credentials = g2ml_move_admin_credentials();

    // Without them the import is refused.
    if ($credentials['ok'] !== true)
    {
        fwrite(STDERR, $credentials['message'] . PHP_EOL);
        return 4;
    }

    // Ask the gate again, this time with the administrator's details.
    $decision = g2ml_oldImportAllowed($db, $lockFile, ['site_database' => $siteDatabase, 'channel' => 'command_line', 'username' => $credentials['username'], 'password' => $credentials['password']]);

    // The gate said no, so report why and refuse.
    if ($decision['allowed'] !== true)
    {
        fwrite(STDERR, $decision['message'] . PHP_EOL);
        return 4;
    }

    // The gate said yes.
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

    // A links owner given on the command line is used.
    if (g2ml_move_option($options, 'links-owner') !== '')
    {
        $linksOwner = g2ml_move_option($options, 'links-owner');
    }

    // Success unless a step below says otherwise.
    $exitCode = 0;

    // The check step runs the dry run and prints it.
    if ($step === 'check')
    {
        $check = g2ml_move_check($db, $sqlDir, $oldDatabase, $acceptColumns, $acceptRequest);
        g2ml_move_print_result($check);

        // A failed check makes the program exit with 1.
        if (!$check['ok'])
        {
            $exitCode = 1;
        }
    }

    // The move step (also part of "all") runs the whole move.
    if ($step === 'move' || $step === 'all')
    {
        $moved = g2ml_move_move($db, $sqlDir, $oldDatabase, $linksOwner, 'g2ml_move_print_result', $acceptColumns, $acceptRequest);

        // A stopped move makes the program exit with 1.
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

    // The verify step runs only when nothing failed before it.
    if ($exitCode === 0 && ($step === 'verify' || $step === 'all'))
    {
        $verify = g2ml_move_verify($db, $sqlDir, $oldDatabase, isset($options['accept-link-decisions']), isset($options['accept-history-decisions']));
        g2ml_move_print_result($verify);

        // Questions the owner has not accepted make the program exit with 3.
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

    // Copy one slice at a time until the copier says it is finished.
    while (true)
    {
        $run  = g2ml_oldCopyRun($old, $new, $oldDatabase, $tempDb, $newName, $allow, G2ML_MOVE_COPY_SLICE_SECONDS);
        $runs = $runs + 1;

        // A failed slice stops the copy.
        if ($run['ok'] !== true)
        {
            fwrite(STDERR, 'THE COPY STOPPED: ' . $run['message'] . PHP_EOL);
            return false;
        }

        // The last slice finished the copy.
        if ($run['done'] === true)
        {
            echo 'The copy is finished (100% done).' . PHP_EOL;
            return true;
        }

        // Say how far the copy has got.
        echo 'Copying... ' . (string) $run['percent'] . '% done so far.' . PHP_EOL;

        // Give up after the largest number of runs allowed.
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

    // Old columns the owner accepted, as a list.
    if (g2ml_move_option($options, 'accept-columns') !== '')
    {
        $accepted = explode(',', g2ml_move_option($options, 'accept-columns'));
    }

    // Does the old database fit the move? Reads only; changes nothing.
    $fit = g2ml_oldSourceFitRun($old, $oldDatabase, $accepted);

    // The old database could not be examined.
    if ($fit['ok'] !== true)
    {
        fwrite(STDERR, $fit['message'] . PHP_EOL);
        return 1;
    }

    // The result of the examination.
    $check = $fit['check'];

    // Print what the examination found, one sentence each.
    foreach ($check['sentences'] as $sentence)
    {
        echo $sentence . PHP_EOL;
    }

    // A missing old database cannot be copied.
    if ($check['database_found'] !== true)
    {
        return 1;
    }

    // Something is wrong with the old database's shape.
    if ($check['ok'] !== true)
    {
        $blocking = count($check['missing_tables']) + count($check['missing_columns']) + count($check['wrong_columns']);

        // Missing tables or wrong columns stop the copy for good.
        if ($blocking > 0)
        {
            fwrite(STDERR, 'The old database does not fit the move, so nothing was copied.' . PHP_EOL);
            return 1;
        }

        // Only columns that need the owner's say-so are left.
        echo 'Nothing was copied. Look at the columns listed above. If they are harmless, run the same command again with --accept-columns=TABLE.COLUMN,... (the names listed).' . PHP_EOL;
        return 3;
    }

    // The old database fits the move.
    echo 'The old database fits the move.' . PHP_EOL;

    // Connect to the new server for the copy.
    $new = g2ml_move_connect_copy($newSettings);

    // Could not connect.
    if ($new === false)
    {
        return 1;
    }

    // Success unless a step below says otherwise.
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

    // Copy the old tables into the temporary database.
    if ($copying)
    {
        if (!g2ml_move_copy_all($old, $new, $oldDatabase, $tempDb, $newName, $check['allow_list']))
        {
            mysqli_close($new);
            return 1;
        }

        // Carry on with the move when --then-move was given.
        if (isset($options['then-move']))
        {
            $exitCode = g2ml_move_run_steps($new, $sqlDir, $tempDb, 'all', $options);
        }
    }

    // Empty the temporary database.
    if ($finishing)
    {
        $emptied = g2ml_oldCopyEmpty($new, $tempDb, $newName, $oldDatabase, $check['allow_list']);
        echo $emptied['message'] . PHP_EOL;

        // A failed emptying makes the program exit with 1.
        if ($emptied['ok'] !== true)
        {
            $exitCode = 1;
        }
    }

    // Done with the new server connection.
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

    // Copy and finish are separate runs.
    if ($copying && $finishing)
    {
        fwrite(STDERR, '--copy-from-old and --finish cannot be used together. Copy first, then run --finish on its own.' . PHP_EOL);
        return 2;
    }

    // These options belong to the other kind of run.
    if (isset($options['step']) || isset($options['write-sql']))
    {
        fwrite(STDERR, '--step and --write-sql are not used with --copy-from-old or --finish.' . PHP_EOL);
        return 2;
    }

    // --then-move runs after a copy only.
    if ($finishing && isset($options['then-move']))
    {
        fwrite(STDERR, '--then-move is used only with --copy-from-old (it runs after the copy).' . PHP_EOL);
        return 2;
    }

    // The old server's settings, checked against the program's rules.
    $oldSettings = g2ml_move_old_settings($options);

    // Bad settings stop the run.
    if ($oldSettings['ok'] !== true)
    {
        fwrite(STDERR, $oldSettings['message'] . PHP_EOL);
        return 2;
    }

    // The temporary database's name must be safe to put into SQL.
    $tempDb = g2ml_move_option($options, 'temp-db');

    // Reject an unsafe name.
    if (!g2ml_move_valid_name($tempDb))
    {
        fwrite(STDERR, 'Give the temporary database with --temp-db=NAME (letters, digits and _ only).' . PHP_EOL);
        return 2;
    }

    // The temporary database must not be the old one.
    if (strcasecmp($tempDb, $oldDatabase) === 0)
    {
        fwrite(STDERR, 'The temporary and old databases must be different.' . PHP_EOL);
        return 2;
    }

    // The new database's settings.
    $newSettings = g2ml_move_new_settings($options);

    // Bad settings stop the run.
    if ($newSettings['ok'] !== true)
    {
        fwrite(STDERR, $newSettings['message'] . PHP_EOL);
        return 2;
    }

    // The temporary database must not be the new site's own database.
    if (strcasecmp((string) $newSettings['name'], $tempDb) === 0)
    {
        fwrite(STDERR, 'The temporary database must not be the new site\'s own database.' . PHP_EOL);
        return 2;
    }

    // The list of accepted columns must have the right shape.
    if (!g2ml_move_valid_column_list(g2ml_move_option($options, 'accept-columns')))
    {
        fwrite(STDERR, 'Give --accept-columns as TABLE.COLUMN names separated by commas.' . PHP_EOL);
        return 2;
    }

    // How the NEW server connection is encrypted (the default depends on whether the host is this computer).
    $newEncryption = g2ml_move_new_encryption($options, (string) $newSettings['host'], (string) $newSettings['socket']);

    // A bad encryption choice stops the run.
    if ($newEncryption['ok'] !== true)
    {
        fwrite(STDERR, $newEncryption['message'] . PHP_EOL);
        return 2;
    }

    // Show a warning when the choice is risky.
    if ($newEncryption['warning'] !== '')
    {
        fwrite(STDERR, $newEncryption['warning'] . PHP_EOL);
    }

    // Keep the chosen encryption for the connection.
    $newSettings['encryption'] = $newEncryption['encryption'];
    $newSettings['ca_file']    = $newEncryption['ca_file'];

    // The connection-tries file: one per user, and never a link.
    $dailyFile = g2ml_move_tries_file_path();
    $problem   = g2ml_move_tries_file_problem($dailyFile);

    // A bad tries file stops the run.
    if ($problem !== '')
    {
        fwrite(STDERR, $problem . PHP_EOL);
        return 1;
    }

    // The password is asked for only now, when every name has been checked.
    $password = g2ml_move_old_password();

    // Without the old password nothing can connect.
    if ($password['ok'] !== true)
    {
        fwrite(STDERR, $password['message'] . PHP_EOL);
        return 2;
    }

    // Who may run the import (D-134): checked before the old server is connected to.
    $gateLink = g2ml_move_connect_copy($newSettings);

    // Could not connect to the new server.
    if ($gateLink === false)
    {
        return 1;
    }

    // Check whether this person may run the import, then close the connection used for the check.
    $gate = g2ml_move_gate($gateLink, (string) $newSettings['name']);
    mysqli_close($gateLink);

    // Refused: stop with the gate's exit code.
    if ($gate !== 0)
    {
        return $gate;
    }

    // Say which databases are used.
    echo 'Old database: ' . $oldDatabase . PHP_EOL . 'Temporary database (on the new server): ' . $tempDb . PHP_EOL;

    // The tries file holds only a count per day.
    $session = [];
    $opened    = g2ml_oldSourceOpen($oldSettings['settings'], $password['password'], $session, $dailyFile);

    // The old server could not be reached.
    if ($opened['ok'] !== true || !($opened['link'] instanceof mysqli))
    {
        fwrite(STDERR, $opened['message'] . PHP_EOL);
        return 1;
    }

    // Connected: say so.
    echo 'Connected to the old database (read-only).' . PHP_EOL;

    // Do the copy or the emptying.
    $exitCode = g2ml_move_old_work($opened['link'], $oldDatabase, $sqlDir, $options, $newSettings, $copying, $finishing);

    // Done with the old server connection.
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

    // Bad options stop the run.
    if ($parsed['error'] !== '')
    {
        fwrite(STDERR, $parsed['error'] . ' (see --help)' . PHP_EOL);
        return 2;
    }

    // The options that were understood.
    $options = $parsed['options'];

    // Show the usage text when asked, or when the old database was not named.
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

        // Asked for help: success. Otherwise the call was wrong.
        if (isset($options['help']))
        {
            return 0;
        }

        // The old database was not named: report a wrong call.
        return 2;
    }

    // The old database's name.
    $oldDatabase = $options['old-db'];

    // The name must be safe to put into SQL.
    if (!g2ml_move_valid_name($oldDatabase))
    {
        fwrite(STDERR, 'The old database name may only hold letters, digits and _.' . PHP_EOL);
        return 2;
    }

    // The folder that holds the SQL files.
    $sqlDir = __DIR__;

    // The copy from an old server and the emptying of its copy are their own runs.
    if (isset($options['copy-from-old']) || isset($options['finish']))
    {
        return g2ml_move_old_source_main($options, $oldDatabase, $sqlDir);
    }

    // The old-server options mean nothing without a copy or finish run.
    if (g2ml_move_has_old_source_options($options))
    {
        fwrite(STDERR, 'The --old-... options, --temp-db and --then-move are used only with --copy-from-old or --finish.' . PHP_EOL);
        return 2;
    }

    // Write the SQL files for running by hand, then stop.
    if (isset($options['write-sql']))
    {
        if ($options['write-sql'] === '')
        {
            fwrite(STDERR, 'Give a folder: --write-sql=FOLDER' . PHP_EOL);
            return 2;
        }

        // Print where each file was written.
        foreach (g2ml_move_write_sql($sqlDir, $oldDatabase, $options['write-sql']) as $path)
        {
            echo $path . PHP_EOL;
        }

        // Say in which order to run them.
        echo 'Run them in that order with the NEW database selected. Run 09_007_migrate_activity_log.sql again until its rowsLeft is 0.' . PHP_EOL;
        return 0;
    }

    // Run every step unless one was chosen.
    $step = 'all';

    // Use the chosen step.
    if (isset($options['step']))
    {
        $step = $options['step'];
    }

    // Only the listed steps exist.
    if (!in_array($step, ['check', 'move', 'verify', 'all'], true))
    {
        fwrite(STDERR, 'Unknown step: ' . $step . PHP_EOL);
        return 2;
    }

    // The new database's settings.
    $newSettings = g2ml_move_new_settings($options);

    // Bad settings stop the run.
    if ($newSettings['ok'] !== true)
    {
        fwrite(STDERR, $newSettings['message'] . PHP_EOL);
        return 2;
    }

    // The new database's name.
    $name = (string) $newSettings['name'];

    // Both databases must be different.
    if (strcasecmp($name, $oldDatabase) === 0)
    {
        fwrite(STDERR, 'The old and new databases must be different.' . PHP_EOL);
        return 2;
    }

    // The list of accepted columns must have the right shape.
    if (!g2ml_move_valid_column_list(g2ml_move_option($options, 'accept-columns')))
    {
        fwrite(STDERR, 'Give --accept-columns as TABLE.COLUMN names separated by commas.' . PHP_EOL);
        return 2;
    }

    // Connect to the new database.
    $db = g2ml_move_connect($newSettings);

    // Could not connect.
    if ($db === false)
    {
        return 1;
    }

    // The steps that write into the new site need the gate; the read-only checks stay open.
    if ($step === 'move' || $step === 'all')
    {
        $gate = g2ml_move_gate($db, $name);

        // Refused: close the connection and stop with the gate's exit code.
        if ($gate !== 0)
        {
            mysqli_close($db);
            return $gate;
        }
    }

    // Say which databases are used.
    echo 'New database: ' . $name . PHP_EOL . 'Old database: ' . $oldDatabase . PHP_EOL;

    // Run the chosen step or steps.
    $exitCode = g2ml_move_run_steps($db, $sqlDir, $oldDatabase, $step, $options);

    // Done with the database connection.
    mysqli_close($db);

    return $exitCode;
}

// Run only from the command line, and only when not loaded just for its functions.
if (!defined('G2ML_MOVE_FUNCTIONS_ONLY'))
{
    if (PHP_SAPI !== 'cli')
    {
        http_response_code(404);
        exit;
    }

    // Run the program with the arguments after the script name and use its result as the exit code.
    exit(g2ml_move_main(array_slice($argv, 1)));
}
