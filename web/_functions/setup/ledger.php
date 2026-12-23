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
 * Go2My.Link — The upgrade ledger and the run lock (piece W3 of the install
 * and upgrade plan, issue #383; decisions D-121, D-125 to D-130, D-133)
 * ============================================================================
 *
 * Two jobs, kept apart on purpose:
 *
 *   1. THE LEDGER (tblUpgradeLedger). A record of which SQL steps (files)
 *      have been applied to this database, with the SHA-256 of each file, who
 *      ran it, when, how many statements ran and how it ended. A step is
 *      recorded as "started" BEFORE it runs and "done" or "failed" after it.
 *      A step still "started" when nothing is running any more was cut off:
 *      it is "interrupted" (PHP can be stopped by its time limit, or the
 *      browser closed). An existing database is adopted by recording its
 *      steps as "baseline" (taken as already applied) or "adopted" (found
 *      already in place by a probe). The ledger NEVER stores statement text or
 *      data values: the only free text is one short sentence, which is cleaned
 *      first (quoted pieces, e-mail addresses and IP addresses are masked).
 *
 *   2. THE RUN LOCK (tblUpgradeRuns). Stops two administrators, or two
 *      browser tabs, running the steps at once. One row of tblUpgradeRuns per
 *      run; the row that holds lockSlot = 1 is the lock.
 *
 *      WHY A TABLE ROW AND NOT GET_LOCK. GET_LOCK ends with the connection
 *      (every web request is a new connection, so it could not span a run that
 *      continues over many requests), and a shared host may refuse it or run
 *      behind a proxy that changes connections. A row works wherever the
 *      database works. How it stays safe with two callers at once:
 *
 *        - Taking it: INSERT a row with lockSlot = 1. The unique key on
 *          lockSlot lets only one row hold 1, so the database itself picks the
 *          winner; the loser gets a duplicate-key error (1062).
 *        - Keeping it: the holder renews with an UPDATE that names its run and
 *          the SHA-256 of its secret token and adds one to heartbeatCount, so a
 *          renewal always changes the row and a stranger cannot renew it.
 *        - Two callers can also make the database stop one of them with a
 *          deadlock error (1213) or a lock wait timeout (1205). Nothing was
 *          changed, so the caller waits a moment and tries again.
 *        - Losing it: if the holder stops renewing for the stale time
 *          (G2ML_LEDGER_STALE_SECONDS, 600 = 10 minutes) another caller may
 *          take it over, but only when asked to. The takeover is a
 *          compare-and-swap: an UPDATE ... WHERE runID = the seen row AND
 *          lockSlot = 1 AND the heartbeat still stale. Of two
 *          callers racing, exactly one sees one row changed; the other sees
 *          none. A renewal that arrives first makes the heartbeat fresh, so
 *          the takeover changes nothing. The winner then INSERTs its own row.
 *        - All times come from the DATABASE clock (UTC_TIMESTAMP()), never the
 *          web server's, so two servers with different clocks agree.
 *
 *      The wizard (a later piece) asks for a tick and a password before it
 *      calls the lock with takeOverStale = true; this file only provides the
 *      mechanism.
 *
 *      WHICH CONNECTION TO USE (IMPORTANT). The ledger and the lock MUST be
 *      written on their OWN connection, one that is in autocommit mode (every
 *      statement saved at once) and is NOT the connection a step's statements
 *      run on. A step may open a transaction, and a ledger or lock write made
 *      inside it would report success and then vanish on a rollback (or be held
 *      back from the other connections until the commit). So every write
 *      function here first checks that its connection is not inside a
 *      transaction, and if it is, it does nothing and says so (false, or the
 *      reason 'in-transaction' from the lock; g2ml_ledgerLastRefusal() gives the
 *      sentence). The check sees autocommit being off, and any open transaction
 *      (a savepoint can only be rolled back to inside one). It is a safety net:
 *      using a separate connection is still the caller's job.
 *
 *      LOSING THE LOCK STOPS THE WRITES. The step writes (start, progress,
 *      finish, mark interrupted) accept the run number and the lock token as
 *      two optional last parameters. When they are given, the write is made
 *      only if that run still holds the lock, decided inside the SAME SQL
 *      statement, so a run that was taken over cannot change the ledger even in
 *      the instant between a check and a write. Without them the write behaves
 *      as before (the installer and the adoption of an existing database have
 *      no run).
 *
 * Nothing here runs any SQL file: sql_runner.php (W1) does that. This file
 * only writes down what happened. It uses prepared statements throughout and
 * works whether mysqli is set to throw exceptions or to return false.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #383 (W3)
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

// How long a lock holder may be silent before another run may take over: 10 minutes (the plan, section 2).
if (!defined('G2ML_LEDGER_STALE_SECONDS'))
{
    define('G2ML_LEDGER_STALE_SECONDS', 600); // Seconds.
}

// ============================================================================
// 1. PURE PARTS (no database)
// ============================================================================

/**
 * The statuses a step can have.
 *
 *   started      about to run, or running
 *   done         ran to the end
 *   failed       stopped on an error
 *   interrupted  was started, and nothing is running it any more
 *   baseline     an existing database was taken as already having it
 *   adopted      found already in place (by a probe)
 *   skipped      deliberately not run
 *
 * @return array<int, string>
 */
function g2ml_ledgerStatuses(): array
{
    return array('started', 'done', 'failed', 'interrupted', 'baseline', 'adopted', 'skipped');
}

/**
 * The kinds of step (the same names as the steps list of piece W2).
 *
 * @return array<int, string>
 */
function g2ml_ledgerKinds(): array
{
    return array('schema', 'procedure', 'seed', 'migration', 'data-move', 'action');
}

/**
 * The ways a run or a step can have been started.
 *
 * @return array<int, string>
 */
function g2ml_ledgerVias(): array
{
    return array('installer', 'wizard', 'token', 'command_line', 'manual');
}

/**
 * The SHA-256 of an SQL file's text, with line endings and a byte-order mark
 * made the same first, so the same file saved on Windows or on Unix gives the
 * same answer.
 *
 * @param  string $text The file's text.
 * @return string       64 hexadecimal characters.
 */
function g2ml_ledgerChecksumText(string $text): string
{
    if (strncmp($text, "\xEF\xBB\xBF", 3) === 0) // A byte-order mark.
    {
        $text = substr($text, 3); // Leave it out.
    }

    $text = str_replace("\r\n", "\n", $text); // Windows line endings.
    $text = str_replace("\r", "\n", $text);   // Old Mac line endings.

    return hash('sha256', $text);
}

/**
 * The checksum of a file on disk.
 *
 * @param  string $path The file's path.
 * @return string       64 hexadecimal characters, or '' if it cannot be read.
 */
function g2ml_ledgerChecksumFile(string $path): string
{
    if (!is_file($path) || !is_readable($path)) // Nothing to read.
    {
        return '';
    }

    $text = file_get_contents($path); // The whole file.

    // No checksum when the file could not be read.
    if ($text === false)
    {
        return '';
    }

    return g2ml_ledgerChecksumText($text);
}

/**
 * The step's identifier: the kind, a colon, and the file name without folder
 * or .sql, for example migration:060_upgrade_ledger.
 *
 * @param  string $kind     One of g2ml_ledgerKinds().
 * @param  string $fileName The file name (a folder in front is ignored).
 * @return string
 */
function g2ml_ledgerStepID(string $kind, string $fileName): string
{
    $name = basename(str_replace('\\', '/', $fileName)); // No folder.

    if (strlen($name) > 4 && strcasecmp(substr($name, -4), '.sql') === 0) // Ends in .sql.
    {
        $name = substr($name, 0, -4); // Leave it off.
    }

    return $kind . ':' . $name;
}

/**
 * Make a sentence safe to store: no control characters, every quoted piece,
 * e-mail address, IPv4 address and IPv6 address masked, everything after a
 * quote mark that has no partner cut off, and no longer than 500 characters. The ledger is
 * meant to hold plain sentences from the runner (g2ml_sqlPlainError() already
 * gives such sentences); this is the second guard in case a caller passes
 * something with a value in it.
 *
 * @param  string $message Whatever the caller wants to say.
 * @return string
 */
function g2ml_ledgerCleanMessage(string $message): string
{
    $message = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $message); // One line.
    $message = (string) preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9\-]+(?:\.[A-Za-z0-9\-]+)*/', '[email]', $message); // E-mail addresses.
    // IPv6 addresses (also the forms with an IPv4 address on the end). Done before IPv4 so the end of "::ffff:10.0.0.1" is not left behind.
    $message = (string) preg_replace('/(?<![\w:.])(?=[0-9A-Fa-f:]*[0-9A-Fa-f])(?=[0-9A-Fa-f:]*:[0-9A-Fa-f:]*:)(?:[0-9A-Fa-f]{0,4}:){2,7}[0-9A-Fa-f]{0,4}(?:(?:\.\d{1,3}){3})?(?![\w:])/', '[address]', $message);
    $message = (string) preg_replace('/\b\d{1,3}(?:\.\d{1,3}){3}\b/', '[address]', $message); // IPv4 addresses.
    // Matched quote pairs become markers first (the marker bytes cannot be in the text: control characters were removed above).
    $message = (string) preg_replace("/'[^']*'/", "\x01S\x02", $message);  // Quoted values.
    $message = (string) preg_replace('/"[^"]*"/', "\x01D\x02", $message);  // Quoted values.
    $message = (string) preg_replace('/`[^`]*`/', "\x01B\x02", $message);  // Quoted names.
    // A quote mark still left has no partner: what follows it may be a value, so cut it off.
    $message = (string) preg_replace('/[\'"`].*$/s', '[removed]', $message);
    $message = str_replace(array("\x01S\x02", "\x01D\x02", "\x01B\x02"), array("'[removed]'", '"[removed]"', '`[removed]`'), $message); // Markers back.
    $message = trim($message); // No stray spaces.

    if (function_exists('mb_substr'))
    {
        return mb_substr($message, 0, 500, 'UTF-8'); // Cut on a character.
    }

    return substr($message, 0, 500); // Without the extension, on a byte.
}

/**
 * What the wizard should do about one step, given its ledger row and the file
 * as it is now. A pure decision table, so it can be tested with no database.
 *
 *   'new'           no row: the step has never been recorded; plan it.
 *   'applied'       done, baseline, adopted or skipped, file unchanged: leave it.
 *   'changed'       a migration (not re-runnable) that already ran, and the file
 *                   has changed since: report "this file changed after it was
 *                   applied"; NEVER run it again.
 *   'offer-again'   a re-runnable step (seed or procedure) that ran, and the
 *                   file has changed: offer it again.
 *   'in-progress'   started: a run may still be working on it (the caller must
 *                   check the run lock before treating it as interrupted).
 *   'interrupted'   was cut off: decide by the step's probe, or ask a person.
 *   'failed'        stopped on an error: run again after the fault is fixed.
 *
 * A baseline or adopted row with an empty stored checksum (the file could not
 * be read at the time) is never reported as changed.
 *
 * @param  array<string, mixed>|null $row             The ledger row, or null.
 * @param  string                    $currentChecksum The file's checksum now ('' if unreadable).
 * @param  bool                      $reRunnable      True for a step that may safely be run again.
 * @return string
 */
function g2ml_ledgerClassify(?array $row, string $currentChecksum, bool $reRunnable): string
{
    if ($row === null) // Never recorded.
    {
        return 'new';
    }

    // Read the step's status from the row, or leave it empty when the row has none.
    $status = '';

    // Take the status from the row when it has one.
    if (isset($row['stepStatus']))
    {
        $status = (string) $row['stepStatus'];
    }

    // A step that was started and not finished is still in progress.
    if ($status === 'started')
    {
        return 'in-progress';
    }

    // A step that was stopped part way is reported as interrupted.
    if ($status === 'interrupted')
    {
        return 'interrupted';
    }

    // A step that failed is reported as failed.
    if ($status === 'failed')
    {
        return 'failed';
    }

    // Read the stored checksum from the row, or leave it empty when the row has none.
    $stored = '';

    // Take the stored checksum from the row when it has one.
    if (isset($row['fileChecksum']))
    {
        $stored = (string) $row['fileChecksum'];
    }

    // The file is unreadable now, or was then: there is nothing to compare.
    if ($stored === '' || $currentChecksum === '' || hash_equals($stored, $currentChecksum))
    {
        return 'applied';
    }

    if ($reRunnable === true) // A seed or procedure may run again.
    {
        return 'offer-again';
    }

    return 'changed'; // A migration is never run again.
}

// ============================================================================
// 2. SMALL DATABASE HELPER (private to this file)
// ============================================================================

/**
 * Run ONE prepared statement and say what happened. Works whether mysqli
 * throws exceptions or returns false. Never throws.
 *
 * The answer:
 *   'ok'       true if the statement ran.
 *   'errno'    the database's error number (0 if ok).
 *   'affected' rows changed by an INSERT, UPDATE or DELETE.
 *   'rows'     the rows of a SELECT (empty otherwise), each as an array by column name.
 *   'insertID' the new auto number after an INSERT.
 *
 * @param  mysqli             $db     An open connection to the right database.
 * @param  string             $sql    The statement, with ? where values go.
 * @param  string             $types  The bind types, for example 'si' (empty if no values).
 * @param  array<int, mixed>  $values The values, in order.
 * @return array<string, mixed>
 */
function g2ml_ledgerRun(mysqli $db, string $sql, string $types = '', array $values = array()): array
{
    $answer = array('ok' => false, 'errno' => 0, 'affected' => 0, 'rows' => array(), 'insertID' => 0);

    try
    {
        $statement = mysqli_prepare($db, $sql); // Send the statement without values.

        if ($statement === false) // Refused (for example a missing table).
        {
            $answer['errno'] = mysqli_errno($db);
            return $answer;
        }

        if ($types !== '') // Put the values in.
        {
            mysqli_stmt_bind_param($statement, $types, ...$values);
        }

        if (!mysqli_stmt_execute($statement)) // Refused when run (for example a duplicate key).
        {
            $answer['errno'] = mysqli_stmt_errno($statement);
            mysqli_stmt_close($statement);
            return $answer;
        }

        $answer['ok']       = true;
        $answer['affected'] = (int) mysqli_stmt_affected_rows($statement);
        $answer['insertID'] = (int) mysqli_stmt_insert_id($statement);
        $result             = mysqli_stmt_get_result($statement); // False for statements with no rows.

        if ($result instanceof mysqli_result)
        {
            $answer['rows'] = mysqli_fetch_all($result, MYSQLI_ASSOC); // Every row.
            mysqli_free_result($result);
        }

        // Close the statement now that its rows have been read.
        mysqli_stmt_close($statement);
    }
    catch (mysqli_sql_exception $exception)
    {
        $answer['ok']    = false;
        $answer['errno'] = (int) $exception->getCode();
    }

    return $answer;
}

/**
 * The reason the last write function refused to run (see
 * g2ml_ledgerGuard()), or '' if the last one was not refused.
 *
 * @param  string|null $set A new reason to remember (only this file passes it); null to just read.
 * @return string
 */
function g2ml_ledgerLastRefusal(?string $set = null): string
{
    static $reason = ''; // Remembered between calls.

    if ($set !== null)
    {
        $reason = $set; // Remember the new one.
    }

    return $reason;
}

/**
 * Whether this connection is inside a transaction. Two signs are read:
 * autocommit switched off, and a savepoint test. A savepoint made while a
 * transaction is open can be rolled back to; made in autocommit mode with no
 * transaction it is gone as soon as its own statement ends, so rolling back to
 * it fails. This sees a bare START TRANSACTION too. (The InnoDB transaction list
 * is not used: the server refreshes it at most every tenth of a second, so it
 * can be out of date.)
 *
 * @param  mysqli $db An open connection.
 * @return bool
 */
function g2ml_ledgerInTransaction(mysqli $db): bool
{
    $auto = g2ml_ledgerRun($db, 'SELECT @@autocommit AS `auto`');

    if ($auto['ok'] === true && count($auto['rows']) > 0 && (int) $auto['rows'][0]['auto'] === 0) // Autocommit is off: every write waits for a COMMIT.
    {
        return true;
    }

    $inside = false; // Not in a transaction, until the test says so.

    try
    {
        // Plain statements, not prepared ones: a savepoint is not something the prepared protocol is made for.
        if (mysqli_query($db, 'SAVEPOINT `g2ml_probe`') !== false)
        {
            if (mysqli_query($db, 'ROLLBACK TO SAVEPOINT `g2ml_probe`') !== false) // Only works if a transaction is open.
            {
                $inside = true;
                mysqli_query($db, 'RELEASE SAVEPOINT `g2ml_probe`'); // Tidy up.
            }
        }
    }
    catch (mysqli_sql_exception $exception)
    {
        // The statement was refused: no transaction is open (the same answer as a false return).
    }

    return $inside;
}

/**
 * The check every write function starts with: refuse when the connection is
 * inside a transaction (a write made there could vanish on a rollback).
 *
 * @param  mysqli $db An open connection.
 * @return bool       True if the write may go ahead.
 */
function g2ml_ledgerGuard(mysqli $db): bool
{
    if (g2ml_ledgerInTransaction($db))
    {
        g2ml_ledgerLastRefusal('The ledger and the run lock need their own connection in autocommit mode; this connection is inside a transaction, so nothing was written.');
        return false;
    }

    g2ml_ledgerLastRefusal(''); // Not refused.

    return true;
}

/**
 * Check a value is one of a list; if not, use a safe fallback.
 *
 * @param  string             $value    What was given.
 * @param  array<int, string> $allowed  The allowed values.
 * @param  string             $fallback What to use otherwise.
 * @return string
 */
function g2ml_ledgerPick(string $value, array $allowed, string $fallback): string
{
    if (in_array($value, $allowed, true))
    {
        return $value;
    }

    return $fallback;
}

/**
 * Read the "who ran it" context a caller passes, with safe defaults.
 *
 * Keys read: 'runID' (int), 'userUID' (int), 'via' (see g2ml_ledgerVias()),
 * 'copyName' (text), 'codeVersion' (text), 'codeCommit' (text).
 *
 * @param  array<string, mixed> $context What the caller gave.
 * @return array<string, mixed>
 */
function g2ml_ledgerContext(array $context): array
{
    $clean = array('runID' => null, 'userUID' => null, 'via' => 'manual', 'copyName' => '', 'codeVersion' => null, 'codeCommit' => null);

    // Keep the run number only when it is a positive whole number.
    if (isset($context['runID']) && (int) $context['runID'] > 0)
    {
        $clean['runID'] = (int) $context['runID'];
    }

    // Keep the user number only when it is a positive whole number.
    if (isset($context['userUID']) && (int) $context['userUID'] > 0)
    {
        $clean['userUID'] = (int) $context['userUID'];
    }

    // Keep the way the step was started, falling back to "manual" for an unknown word.
    if (isset($context['via']))
    {
        $clean['via'] = g2ml_ledgerPick((string) $context['via'], g2ml_ledgerVias(), 'manual');
    }

    // Keep the copy name, cut to 20 characters.
    if (isset($context['copyName']))
    {
        $clean['copyName'] = substr((string) $context['copyName'], 0, 20);
    }

    // Keep the code version when one is given, cut to 50 characters.
    if (isset($context['codeVersion']) && (string) $context['codeVersion'] !== '')
    {
        $clean['codeVersion'] = substr((string) $context['codeVersion'], 0, 50);
    }

    // Keep the code commit when one is given, cut to 64 characters.
    if (isset($context['codeCommit']) && (string) $context['codeCommit'] !== '')
    {
        $clean['codeCommit'] = substr((string) $context['codeCommit'], 0, 64);
    }

    return $clean;
}

// ============================================================================
// 3. THE TABLES
// ============================================================================

/**
 * Create the two tables if they are not there, by running the statements of
 * web/_sql/schema/060_upgrade_ledger.sql (the one place they are written), so
 * the wizard can start on a database that has not had migration 060. Safe to
 * call again: the statements are CREATE TABLE IF NOT EXISTS. Needs
 * sql_runner.php.
 *
 * @param  mysqli $db An open connection to the right database.
 * @return bool       True if both tables are there afterwards.
 */
function g2ml_ledgerEnsureTables(mysqli $db): bool
{
    if (!function_exists('g2ml_sqlReadFile') || !function_exists('g2ml_sqlRunStatements'))
    {
        require_once __DIR__ . '/sql_runner.php'; // The reader and the runner.
    }

    $path = dirname(__DIR__, 2) . '/_sql/schema/060_upgrade_ledger.sql'; // web/_sql/schema/...
    $read = g2ml_sqlReadFile($path); // The statements.

    if (count($read['statements']) === 0) // The reader always gives the list, empty when the file is missing.
    {
        return false; // The file is missing or empty.
    }

    $ran = g2ml_sqlRunStatements($db, $read['statements']); // USE is skipped by the runner.

    // Report failure when any statement of the ledger's table file failed.
    if ($ran['failed'] === true)
    {
        return false;
    }

    return g2ml_ledgerTablesExist($db);
}

/**
 * Whether both tables exist.
 *
 * @param  mysqli $db An open connection to the right database.
 * @return bool
 */
function g2ml_ledgerTablesExist(mysqli $db): bool
{
    $answer = g2ml_ledgerRun(
        $db,
        'SELECT COUNT(*) AS `found` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` IN (?, ?)',
        'ss',
        array('tblUpgradeLedger', 'tblUpgradeRuns')
    );

    // Report failure when the check could not be run or found nothing.
    if ($answer['ok'] !== true || count($answer['rows']) === 0)
    {
        return false;
    }

    return ((int) $answer['rows'][0]['found'] === 2);
}

// ============================================================================
// 4. THE LEDGER
// ============================================================================

/**
 * The SQL piece that says "this run still holds the lock", used inside the same
 * statement as a ledger write. Private to this file.
 *
 * @return string An EXISTS test with two ? places: the run number, the token hash.
 */
function g2ml_ledgerLockTest(): string
{
    return 'EXISTS (SELECT 1 FROM `tblUpgradeRuns` AS `r` WHERE `r`.`runID` = ? AND `r`.`lockSlot` = 1 AND `r`.`lockTokenHash` = ?)';
}

/**
 * Record that a step is about to run: "started". Call it BEFORE running the
 * step's statements.
 *
 * A step that already has a row is reset to started only when that is safe:
 *   - a failed or interrupted step: yes (a retry);
 *   - a step that is started, by no run, by the same run, or by a run that is no
 *     longer alive: yes;
 *   - a step that is started by ANOTHER run that is still alive: no;
 *   - a step that is done, baseline or adopted: only when $reRunnable is true
 *     (a seed or procedure). A migration that ran is never started again.
 *   - a step that is 'skipped': yes.
 * A refusal gives false, and g2ml_ledgerLastRefusal() says why.
 *
 * With $lockRunID and $lockToken the row is written only if that run still
 * holds the run lock, decided in the same statement (INSERT ... SELECT from the
 * lock row), and the row is stamped with that run number. Without them it
 * behaves as it always did.
 *
 * @param  mysqli               $db        An open connection (autocommit, not the step's connection).
 * @param  string               $stepID    See g2ml_ledgerStepID().
 * @param  string               $kind      One of g2ml_ledgerKinds().
 * @param  string               $fileName  The file name.
 * @param  string               $checksum  The file's checksum now.
 * @param  array<string, mixed> $context   See g2ml_ledgerContext().
 * @param  int                  $lockRunID The run that must hold the lock (0 for no lock check).
 * @param  string               $lockToken Its token ('' for no lock check).
 * @param  bool                 $reRunnable True when a finished row of this step may be started again.
 * @return bool                            True if it was recorded.
 */
function g2ml_ledgerRecordStart(mysqli $db, string $stepID, string $kind, string $fileName, string $checksum, array $context = array(), int $lockRunID = 0, string $lockToken = '', bool $reRunnable = false): bool
{
    if (!g2ml_ledgerGuard($db))
    {
        return false; // Inside a transaction.
    }

    // Clean up the details of the step and take the run number from the context.
    $c        = g2ml_ledgerContext($context);
    $kind     = g2ml_ledgerPick($kind, g2ml_ledgerKinds(), 'migration');
    $name     = basename($fileName);
    $locked   = ($lockRunID > 0 && $lockToken !== '');
    $runForRow = $c['runID'];

    if ($locked)
    {
        $runForRow = $lockRunID; // The row belongs to the run that holds the lock.
    }

    $again = 0; // 1 when a finished row may be started again.

    // A finished step may be started again only when the caller says so.
    if ($reRunnable === true)
    {
        $again = 1;
    }

    // May an existing row be reset? Read from the row as it is BEFORE this statement changes it (the status and the run are assigned last for that reason).
    $mayReset = '(`tblUpgradeLedger`.`stepStatus` IN (\'failed\', \'interrupted\', \'skipped\')'
        . ' OR (`tblUpgradeLedger`.`stepStatus` IN (\'done\', \'baseline\', \'adopted\') AND ? = 1)'
        . ' OR (`tblUpgradeLedger`.`stepStatus` = \'started\' AND (`tblUpgradeLedger`.`runID` IS NULL OR `tblUpgradeLedger`.`runID` <=> ?'
        . '   OR NOT EXISTS (SELECT 1 FROM `tblUpgradeRuns` AS `old` WHERE `old`.`runID` = `tblUpgradeLedger`.`runID` AND `old`.`lockSlot` = 1'
        . '   AND TIMESTAMPDIFF(SECOND, `old`.`heartbeatAt`, UTC_TIMESTAMP()) < ' . (int) G2ML_LEDGER_STALE_SECONDS . '))))';
    $set = '';

    // Build the list of columns that may be overwritten when the row is reset.
    foreach (array('stepKind', 'fileName', 'fileChecksum', 'startedAt', 'finishedAt', 'durationMs', 'statementsDone', 'appliedByUserUID', 'appliedVia', 'copyName', 'codeVersion', 'codeCommit', 'outcomeMessage', 'recordedAt', 'runID', 'stepStatus') as $column)
    {
        if ($set !== '')
        {
            $set = $set . ', ';
        }

        // Add this column, which keeps its old value unless the row may be reset.
        $set = $set . '`' . $column . '` = IF(' . $mayReset . ', VALUES(`' . $column . '`), `tblUpgradeLedger`.`' . $column . '`)';
    }

    // Build the insert statement for the new "started" row with its types and values.
    $columns = '(`stepID`, `stepKind`, `fileName`, `fileChecksum`, `stepStatus`, `startedAt`, `finishedAt`, `durationMs`, `statementsDone`,'
        . '  `appliedByUserUID`, `appliedVia`, `copyName`, `runID`, `codeVersion`, `codeCommit`, `outcomeMessage`, `recordedAt`)';
    $fields  = '?, ?, ?, ?, \'started\', UTC_TIMESTAMP(), NULL, NULL, 0, ?, ?, ?, ?, ?, ?, NULL, UTC_TIMESTAMP()';
    $types   = 'ssssississ';
    $values  = array($stepID, $kind, $name, $checksum, $c['userUID'], $c['via'], $c['copyName'], $runForRow, $c['codeVersion'], $c['codeCommit']);

    if ($locked)
    {
        // The row is only made if the lock row still matches; the SELECT gives no row (so nothing is written) when the lock has been lost.
        $sql    = 'INSERT INTO `tblUpgradeLedger` ' . $columns . ' SELECT ' . $fields . ' FROM `tblUpgradeRuns` WHERE `runID` = ? AND `lockSlot` = 1 AND `lockTokenHash` = ? ON DUPLICATE KEY UPDATE ' . $set;
        $types  = $types . 'is';
        $values = array_merge($values, array($lockRunID, hash('sha256', $lockToken)));
    }
    else
    {
        $sql = 'INSERT INTO `tblUpgradeLedger` ' . $columns . ' VALUES (' . $fields . ') ON DUPLICATE KEY UPDATE ' . $set;
    }

    // The reset test appears once per column: its two ? places (the re-run flag, the run) are bound each time.
    $columnsCount = 16;

    // Add the two values of the reset test once for each column.
    for ($index = 0; $index < $columnsCount; $index = $index + 1)
    {
        $types  = $types . 'ii';
        $values = array_merge($values, array($again, $runForRow));
    }

    // Run the insert.
    $answer = g2ml_ledgerRun($db, $sql, $types, $values);

    // Report that the database refused to start the step.
    if ($answer['ok'] !== true)
    {
        g2ml_ledgerLastRefusal('The database refused the start of the step.');
        return false;
    }

    if ($answer['affected'] > 0)
    {
        return true; // A new row, or a changed row.
    }

    // Nothing changed: either the reset was refused, the lock was lost, or the row already said exactly this. Look.
    $check = 'SELECT `l`.`stepStatus` FROM `tblUpgradeLedger` AS `l` WHERE `l`.`stepID` = ? AND `l`.`stepStatus` = \'started\' AND `l`.`fileChecksum` = ? AND `l`.`runID` <=> ?';
    $ctypes  = 'ssi';
    $cvalues = array($stepID, $checksum, $runForRow);

    // When the run holds the lock, also require that the lock is still ours.
    if ($locked)
    {
        $check   = $check . ' AND ' . g2ml_ledgerLockTest();
        $ctypes  = $ctypes . 'is';
        $cvalues = array_merge($cvalues, array($lockRunID, hash('sha256', $lockToken)));
    }

    // Run the check.
    $look = g2ml_ledgerRun($db, $check, $ctypes, $cvalues);

    if ($look['ok'] === true && count($look['rows']) > 0)
    {
        return true; // Already exactly this.
    }

    // Say why nothing was recorded: the lock was lost, or the step is finished or belongs to another live run.
    if ($locked)
    {
        g2ml_ledgerLastRefusal('The step was not recorded: the run no longer holds the lock, or the step is protected (finished, or started by another live run).');
    }
    else
    {
        g2ml_ledgerLastRefusal('The step was not recorded: it is finished and not re-runnable, or started by another live run.');
    }

    return false;
}

/**
 * Record how many of the step's statements have run so far (for resuming a
 * step the time limit cut short). Only a step that is still started changes.
 *
 * With $lockRunID and $lockToken the change is made only if that run still holds
 * the lock AND the row belongs to that run, decided in the same statement.
 *
 * @param  mysqli $db             An open connection (autocommit, not the step's connection).
 * @param  string $stepID         The step.
 * @param  int    $statementsDone How many statements have run.
 * @param  int    $lockRunID      The run that must hold the lock (0 for no lock check).
 * @param  string $lockToken      Its token ('' for no lock check).
 * @return bool                   True if the row was changed.
 */
function g2ml_ledgerRecordProgress(mysqli $db, string $stepID, int $statementsDone, int $lockRunID = 0, string $lockToken = ''): bool
{
    if (!g2ml_ledgerGuard($db))
    {
        return false; // Inside a transaction.
    }

    // A count below zero is stored as zero.
    if ($statementsDone < 0)
    {
        $statementsDone = 0;
    }

    // Build the update that stores how many statements are done.
    $sql    = 'UPDATE `tblUpgradeLedger` SET `statementsDone` = ?, `recordedAt` = UTC_TIMESTAMP() WHERE `stepID` = ? AND `stepStatus` = \'started\'';
    $types  = 'is';
    $values = array($statementsDone, $stepID);

    // When the run holds the lock, only update while the lock is still ours.
    if ($lockRunID > 0 && $lockToken !== '')
    {
        $sql    = $sql . ' AND `runID` = ? AND ' . g2ml_ledgerLockTest();
        $types  = $types . 'iis';
        $values = array_merge($values, array($lockRunID, $lockRunID, hash('sha256', $lockToken)));
    }

    // Run the update.
    $answer = g2ml_ledgerRun($db, $sql, $types, $values);

    return ($answer['ok'] === true && $answer['affected'] === 1);
}

/**
 * Record how a step ended: "done" or "failed". The step must be started (or
 * interrupted); a row already done is never changed.
 *
 * With $lockRunID and $lockToken the change is made only if that run still holds
 * the lock AND the row belongs to that run, decided in the same statement.
 *
 * @param  mysqli $db             An open connection (autocommit, not the step's connection).
 * @param  string $stepID         The step.
 * @param  string $status         'done' or 'failed'.
 * @param  int    $statementsDone How many statements ran.
 * @param  string $message        A plain sentence (cleaned before it is stored); '' for none.
 * @param  int    $lockRunID      The run that must hold the lock (0 for no lock check).
 * @param  string $lockToken      Its token ('' for no lock check).
 * @return bool                   True if the row was changed.
 */
function g2ml_ledgerRecordFinish(mysqli $db, string $stepID, string $status, int $statementsDone, string $message = '', int $lockRunID = 0, string $lockToken = ''): bool
{
    if (!g2ml_ledgerGuard($db))
    {
        return false; // Inside a transaction.
    }

    $status = g2ml_ledgerPick($status, array('done', 'failed'), 'failed'); // Anything else counts as failed.
    $clean  = g2ml_ledgerCleanMessage($message);
    $stored = null; // Stays NULL when there is nothing to say.

    // Store a message only when there is one to store.
    if ($clean !== '')
    {
        $stored = $clean;
    }

    // A count below zero is stored as zero.
    if ($statementsDone < 0)
    {
        $statementsDone = 0;
    }

    // Build the update that closes the step with its final status, count and time taken.
    $sql = 'UPDATE `tblUpgradeLedger` SET `stepStatus` = ?, `finishedAt` = UTC_TIMESTAMP(), `statementsDone` = ?, `outcomeMessage` = ?,'
        . ' `durationMs` = CASE WHEN `startedAt` IS NULL THEN NULL ELSE LEAST(TIMESTAMPDIFF(MICROSECOND, `startedAt`, UTC_TIMESTAMP()) DIV 1000, 4294967295) END,'
        . ' `recordedAt` = UTC_TIMESTAMP()'
        . ' WHERE `stepID` = ? AND `stepStatus` IN (\'started\', \'interrupted\')';
    $types  = 'siss';
    $values = array($status, $statementsDone, $stored, $stepID);

    // When the run holds the lock, only update while the lock is still ours.
    if ($lockRunID > 0 && $lockToken !== '')
    {
        $sql    = $sql . ' AND `runID` = ? AND ' . g2ml_ledgerLockTest();
        $types  = $types . 'iis';
        $values = array_merge($values, array($lockRunID, $lockRunID, hash('sha256', $lockToken)));
    }

    // Run the update.
    $answer = g2ml_ledgerRun($db, $sql, $types, $values);

    return ($answer['ok'] === true && $answer['affected'] === 1);
}

/**
 * Record a step as not run but accounted for: 'baseline', 'adopted' or
 * 'skipped'. A step that already has a row is NOT changed (a database that
 * really ran a step keeps that record). Use it one step at a time; for a whole
 * list use g2ml_ledgerAdopt().
 *
 * @param  mysqli               $db       An open connection.
 * @param  string               $stepID   The step.
 * @param  string               $kind     One of g2ml_ledgerKinds().
 * @param  string               $fileName The file name.
 * @param  string               $checksum The file's checksum now ('' if unreadable).
 * @param  string               $status   'baseline', 'adopted' or 'skipped'.
 * @param  array<string, mixed> $context  See g2ml_ledgerContext().
 * @param  string               $message  A plain sentence; '' for none.
 * @return bool                           True if a new row was written.
 */
function g2ml_ledgerRecordMarked(mysqli $db, string $stepID, string $kind, string $fileName, string $checksum, string $status, array $context = array(), string $message = ''): bool
{
    if (!g2ml_ledgerGuard($db))
    {
        return false; // Inside a transaction.
    }

    // Clean up the details of the entry.
    $c      = g2ml_ledgerContext($context);
    $kind   = g2ml_ledgerPick($kind, g2ml_ledgerKinds(), 'migration');
    $status = g2ml_ledgerPick($status, array('baseline', 'adopted', 'skipped'), 'baseline');
    $clean  = g2ml_ledgerCleanMessage($message);
    $stored = null;

    // Store a message only when there is one to store.
    if ($clean !== '')
    {
        $stored = $clean;
    }

    // Insert the row; a row that is already there is left as it is.
    $answer = g2ml_ledgerRun(
        $db,
        'INSERT IGNORE INTO `tblUpgradeLedger`'
        . ' (`stepID`, `stepKind`, `fileName`, `fileChecksum`, `stepStatus`, `startedAt`, `finishedAt`, `durationMs`, `statementsDone`,'
        . '  `appliedByUserUID`, `appliedVia`, `copyName`, `runID`, `codeVersion`, `codeCommit`, `outcomeMessage`, `recordedAt`)'
        . ' VALUES (?, ?, ?, ?, ?, NULL, NULL, NULL, 0, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())',
        'sssssississs',
        array($stepID, $kind, basename($fileName), $checksum, $status, $c['userUID'], $c['via'], $c['copyName'], $c['runID'], $c['codeVersion'], $c['codeCommit'], $stored)
    );

    return ($answer['ok'] === true && $answer['affected'] === 1);
}

/**
 * Adopt an existing database: record every step in a list as 'baseline' (or
 * 'adopted'), skipping any that already have a row. Nothing is run and
 * nothing that is already recorded is changed.
 *
 * Each item: array('stepID' => ..., 'kind' => ..., 'fileName' => ...,
 * 'checksum' => ...).
 *
 * @param  mysqli                            $db      An open connection.
 * @param  array<int, array<string, string>> $steps   The steps to record.
 * @param  array<string, mixed>              $context See g2ml_ledgerContext().
 * @param  string                            $status  'baseline' (the default) or 'adopted'.
 * @return int                                        How many new rows were written.
 */
function g2ml_ledgerAdopt(mysqli $db, array $steps, array $context = array(), string $status = 'baseline'): int
{
    $written = 0;

    foreach ($steps as $step)
    {
        if (!isset($step['stepID'], $step['kind'], $step['fileName']))
        {
            continue; // Not a step.
        }

        // Start with no checksum.
        $checksum = '';

        // Take the checksum from the step when it has one.
        if (isset($step['checksum']))
        {
            $checksum = (string) $step['checksum'];
        }

        // Count the step as written when its row was recorded.
        if (g2ml_ledgerRecordMarked($db, (string) $step['stepID'], (string) $step['kind'], (string) $step['fileName'], $checksum, $status, $context))
        {
            $written = $written + 1;
        }
    }

    return $written;
}

/**
 * One step's row, or null if it has none (or the table is missing).
 *
 * @param  mysqli $db     An open connection.
 * @param  string $stepID The step.
 * @return array<string, mixed>|null
 */
function g2ml_ledgerGet(mysqli $db, string $stepID): ?array
{
    $answer = g2ml_ledgerRun($db, 'SELECT * FROM `tblUpgradeLedger` WHERE `stepID` = ?', 's', array($stepID));

    // Give back nothing when the query failed or found no row.
    if ($answer['ok'] !== true || count($answer['rows']) === 0)
    {
        return null;
    }

    return $answer['rows'][0];
}

/**
 * Every row, keyed by step ID. Empty if the table is missing.
 *
 * @param  mysqli $db An open connection.
 * @return array<string, array<string, mixed>>
 */
function g2ml_ledgerAll(mysqli $db): array
{
    $answer = g2ml_ledgerRun($db, 'SELECT * FROM `tblUpgradeLedger` ORDER BY `stepID`');
    $byID   = array();

    // Index the rows by step identity.
    foreach ($answer['rows'] as $row)
    {
        $byID[(string) $row['stepID']] = $row;
    }

    return $byID;
}

/**
 * The steps that were cut off: still 'started' (or already 'interrupted') and
 * with nobody working on them. "Nobody working" means the step belongs to no
 * run, or to a run that has ended, or to a run whose lock has gone stale. A
 * step whose run is alive (fresh heartbeat) is NOT interrupted; it is still
 * running.
 *
 * This only reads. It cannot tell whether the DATABASE SERVER is still running
 * the step's last statement after PHP was stopped; the plan engine (W4)
 * checks the server's process list before it acts.
 *
 * @param  mysqli $db           An open connection.
 * @param  int    $staleSeconds The silence after which a run is not alive.
 * @return array<int, array<string, mixed>>
 */
function g2ml_ledgerFindInterrupted(mysqli $db, int $staleSeconds = G2ML_LEDGER_STALE_SECONDS): array
{
    $answer = g2ml_ledgerRun(
        $db,
        'SELECT `l`.* FROM `tblUpgradeLedger` AS `l`'
        . ' LEFT JOIN `tblUpgradeRuns` AS `r` ON `r`.`runID` = `l`.`runID`'
        . ' WHERE `l`.`stepStatus` IN (\'started\', \'interrupted\')'
        . ' AND (`l`.`runID` IS NULL OR `r`.`runID` IS NULL OR `r`.`lockSlot` IS NULL'
        . '      OR TIMESTAMPDIFF(SECOND, `r`.`heartbeatAt`, UTC_TIMESTAMP()) >= ?)'
        . ' ORDER BY `l`.`stepID`',
        'i',
        array($staleSeconds)
    );

    return $answer['rows'];
}

/**
 * Mark one step 'interrupted'. A compare-and-swap: it changes the row only if
 * it is still 'started', so two callers cannot both claim it and a step that
 * finished meanwhile is left alone.
 *
 * With $lockRunID and $lockToken it is done only if that run holds the lock
 * (decided in the same statement). The step may belong to a different, dead
 * run: the caller is the new lock holder cleaning up after it.
 *
 * @param  mysqli $db        An open connection (autocommit, not the step's connection).
 * @param  string $stepID    The step.
 * @param  string $message   A plain sentence; '' for none.
 * @param  int    $lockRunID The run that must hold the lock (0 for no lock check).
 * @param  string $lockToken Its token ('' for no lock check).
 * @return bool              True if this call changed it.
 */
function g2ml_ledgerMarkInterrupted(mysqli $db, string $stepID, string $message = '', int $lockRunID = 0, string $lockToken = ''): bool
{
    if (!g2ml_ledgerGuard($db))
    {
        return false; // Inside a transaction.
    }

    // Clean up the message and keep it only when there is one.
    $clean  = g2ml_ledgerCleanMessage($message);
    $stored = null;

    // Store a message only when there is one to store.
    if ($clean !== '')
    {
        $stored = $clean;
    }

    // Build the update that marks a started step as interrupted.
    $sql = 'UPDATE `tblUpgradeLedger` SET `stepStatus` = \'interrupted\', `outcomeMessage` = ?, `recordedAt` = UTC_TIMESTAMP()'
        . ' WHERE `stepID` = ? AND `stepStatus` = \'started\'';
    $types  = 'ss';
    $values = array($stored, $stepID);

    // When the run holds the lock, only update while the lock is still ours.
    if ($lockRunID > 0 && $lockToken !== '')
    {
        $sql    = $sql . ' AND ' . g2ml_ledgerLockTest();
        $types  = $types . 'is';
        $values = array_merge($values, array($lockRunID, hash('sha256', $lockToken)));
    }

    // Run the update.
    $answer = g2ml_ledgerRun($db, $sql, $types, $values);

    return ($answer['ok'] === true && $answer['affected'] === 1);
}

// ============================================================================
// 5. THE RUN LOCK
// ============================================================================

/**
 * The run that holds the lock now, with how long it has been silent. Never
 * includes the token hash.
 *
 * Returns null when nobody holds it. Otherwise: 'runID', 'runStatus',
 * 'startedByUserUID', 'startedVia', 'copyName', 'startedAt', 'heartbeatAt',
 * 'secondsSinceHeartbeat' (int), 'stale' (bool).
 *
 * @param  mysqli $db           An open connection.
 * @param  int    $staleSeconds The silence after which the holder is stale.
 * @return array<string, mixed>|null
 */
function g2ml_runLockHolder(mysqli $db, int $staleSeconds = G2ML_LEDGER_STALE_SECONDS): ?array
{
    $lookup = g2ml_runLockHolderLookup($db, $staleSeconds);

    return $lookup['holder'];
}

/**
 * Like g2ml_runLockHolder(), but says whether the question could be asked at
 * all, so "nobody holds it" and "the database refused" are not mixed up.
 *
 * @param  mysqli $db           An open connection.
 * @param  int    $staleSeconds The silence after which the holder is stale.
 * @return array{ok: bool, holder: array<string, mixed>|null}
 */
function g2ml_runLockHolderLookup(mysqli $db, int $staleSeconds = G2ML_LEDGER_STALE_SECONDS): array
{
    $answer = g2ml_ledgerRun(
        $db,
        'SELECT `runID`, `runStatus`, `startedByUserUID`, `startedVia`, `copyName`, `startedAt`, `heartbeatAt`,'
        . ' TIMESTAMPDIFF(SECOND, `heartbeatAt`, UTC_TIMESTAMP()) AS `silent`'
        . ' FROM `tblUpgradeRuns` WHERE `lockSlot` = 1 LIMIT 1'
    );

    if ($answer['ok'] !== true) // The database refused the question.
    {
        return array('ok' => false, 'holder' => null);
    }

    if (count($answer['rows']) === 0) // Nobody holds it.
    {
        return array('ok' => true, 'holder' => null);
    }

    // Take the holder's row and the number of seconds since its last sign of life.
    $row    = $answer['rows'][0];
    $silent = (int) $row['silent'];

    if ($silent < 0)
    {
        $silent = 0; // A clock step must not look like the future.
    }

    return array('ok' => true, 'holder' => array(
        'runID'                 => (int) $row['runID'],
        'runStatus'             => (string) $row['runStatus'],
        'startedByUserUID'      => $row['startedByUserUID'],
        'startedVia'            => (string) $row['startedVia'],
        'copyName'              => (string) $row['copyName'],
        'startedAt'             => (string) $row['startedAt'],
        'heartbeatAt'           => (string) $row['heartbeatAt'],
        'secondsSinceHeartbeat' => $silent,
        'stale'                 => ($silent >= $staleSeconds),
    ));
}

/**
 * Try to INSERT a new run row that holds the lock. Private to this file.
 *
 * @param  mysqli               $db        An open connection.
 * @param  string               $tokenHash SHA-256 of the holder's secret.
 * @param  array<string, mixed> $c         A cleaned context.
 * @param  string               $fromVersion The code version the run starts from ('' for none).
 * @param  string               $toVersion   The code version it goes to ('' for none).
 * @return array<string, mixed>            The g2ml_ledgerRun() answer.
 */
function g2ml_runLockInsert(mysqli $db, string $tokenHash, array $c, string $fromVersion, string $toVersion): array
{
    $from = null; // NULL when not given.
    $to   = null;

    // Cut the version the run starts from to 50 characters, when one is given.
    if ($fromVersion !== '')
    {
        $from = substr($fromVersion, 0, 50);
    }

    // Cut the version the run goes to to 50 characters, when one is given.
    if ($toVersion !== '')
    {
        $to = substr($toVersion, 0, 50);
    }

    return g2ml_ledgerRun(
        $db,
        'INSERT INTO `tblUpgradeRuns`'
        . ' (`lockSlot`, `lockTokenHash`, `runStatus`, `startedByUserUID`, `startedVia`, `copyName`, `startedAt`, `heartbeatAt`, `heartbeatCount`, `fromVersion`, `toVersion`)'
        . ' VALUES (1, ?, \'running\', ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), 0, ?, ?)',
        'sissss',
        array($tokenHash, $c['userUID'], $c['via'], $c['copyName'], $from, $to)
    );
}

/**
 * Take the run lock.
 *
 * The answer always has 'acquired' (bool) and 'reason':
 *
 *   'acquired'     it is yours: 'runID' and 'token' are given. KEEP THE TOKEN
 *                  (it is shown once and only its hash is stored) and pass it to
 *                  g2ml_runLockRenew() and g2ml_runLockRelease().
 *   'taken-over'   as 'acquired', after taking the lock from a stale holder
 *                  (only with takeOverStale = true): 'takenOverRunID' says whose.
 *   'held'         another run holds it and is alive: 'holder' describes it.
 *   'stale'        another run holds it but has been silent for the stale time;
 *                  nothing was changed. 'holder' describes it. Call again with
 *                  takeOverStale = true, after asking a person.
 *   'error'        the database refused (for example the tables are missing;
 *                  call g2ml_ledgerEnsureTables() first), or the retries for a
 *                  busy database used up about 30 seconds in all.
 *   'in-transaction' the connection is inside a transaction (see the file
 *                  header); nothing was done. Use the ledger's own connection.
 *
 * @param  mysqli               $db            An open connection.
 * @param  array<string, mixed> $context       See g2ml_ledgerContext() (userUID, via, copyName are used).
 * @param  bool                 $takeOverStale Whether a stale holder may be replaced.
 * @param  int                  $staleSeconds  The silence after which a holder is stale.
 * @param  string               $fromVersion   The code version the run starts from ('' for none).
 * @param  string               $toVersion     The code version it goes to ('' for none).
 * @return array<string, mixed>
 */
function g2ml_runLockAcquire(mysqli $db, array $context = array(), bool $takeOverStale = false, int $staleSeconds = G2ML_LEDGER_STALE_SECONDS, string $fromVersion = '', string $toVersion = ''): array
{
    $c         = g2ml_ledgerContext($context);
    $token     = bin2hex(random_bytes(32)); // The holder's secret.
    $tokenHash = hash('sha256', $token);
    $result    = array('acquired' => false, 'reason' => 'error', 'runID' => 0, 'token' => '', 'holder' => null, 'takenOverRunID' => 0);
    $takenOver = 0;

    if (!g2ml_ledgerGuard($db))
    {
        $result['reason'] = 'in-transaction'; // Nothing was done.
        return $result;
    }

    $startedAt = microtime(true); // For the overall time cap.

    // A few tries: the lock can be released or taken between our steps.
    for ($attempt = 0; $attempt < 8; $attempt = $attempt + 1)
    {
        if ((microtime(true) - $startedAt) > 30.0) // One call never goes on for much more than 30 seconds, however long each refused statement waited.
        {
            $result['reason'] = 'error';
            return $result;
        }

        // Try to take the lock.
        $insert = g2ml_runLockInsert($db, $tokenHash, $c, $fromVersion, $toVersion);

        if ($insert['ok'] === true) // The unique key chose us.
        {
            $result['acquired'] = true;
            $result['runID']    = $insert['insertID'];
            $result['token']    = $token;

            // Say whether the lock was taken over from a stale run or freshly acquired.
            if ($takenOver > 0)
            {
                $result['reason']         = 'taken-over';
                $result['takenOverRunID'] = $takenOver;
            }
            else
            {
                $result['reason'] = 'acquired';
            }

            // Give back the successful result.
            return $result;
        }

        // 1213 (deadlock) and 1205 (waited too long): the database picked another caller to go first. Nothing was changed; wait a moment and look again.
        if ($insert['errno'] === 1213 || $insert['errno'] === 1205)
        {
            usleep(20000 + (random_int(0, 30) * 1000)); // 20 to 50 milliseconds, so callers do not collide again together.
            continue;
        }

        if ($insert['errno'] !== 1062) // Anything but "someone holds it".
        {
            $result['reason'] = 'error';
            return $result;
        }

        $lookup = g2ml_runLockHolderLookup($db, $staleSeconds); // Who holds it.

        if ($lookup['ok'] !== true) // The question itself failed: that is not "released".
        {
            $result['reason'] = 'error';
            return $result;
        }

        // Remember who holds the lock now.
        $holder = $lookup['holder'];

        if ($holder === null)
        {
            continue; // Released between our two steps: try again.
        }

        // Report the holder in the result.
        $result['holder'] = $holder;

        // A holder that is still alive keeps the lock.
        if ($holder['stale'] !== true)
        {
            $result['reason'] = 'held';
            return $result;
        }

        // A stale holder is only taken over when the caller allows it.
        if ($takeOverStale !== true)
        {
            $result['reason'] = 'stale';
            return $result;
        }

        // Compare-and-swap: end exactly the row we saw, only if it is still held and still silent (a holder that renewed meanwhile makes this change nothing).
        $swap = g2ml_ledgerRun(
            $db,
            'UPDATE `tblUpgradeRuns` SET `lockSlot` = NULL, `runStatus` = \'taken_over\', `finishedAt` = UTC_TIMESTAMP(),'
            . ' `outcomeMessage` = \'Taken over by a later run after the heartbeat went quiet.\''
            . ' WHERE `runID` = ? AND `lockSlot` = 1'
            . ' AND TIMESTAMPDIFF(SECOND, `heartbeatAt`, UTC_TIMESTAMP()) >= ?',
            'ii',
            array($holder['runID'], $staleSeconds)
        );

        if ($swap['ok'] === true && $swap['affected'] === 1)
        {
            $takenOver = (int) $holder['runID']; // This call ended it; now insert our own row.
        }
        // Otherwise someone else got there first, or the holder woke up: look again.
    }

    // Lost every round to other callers: someone else holds it now.
    $lookup = g2ml_runLockHolderLookup($db, $staleSeconds);

    // Report an error when the question about the holder failed.
    if ($lookup['ok'] !== true)
    {
        $result['reason'] = 'error';
        return $result;
    }

    // Report that someone else holds the lock now.
    $result['reason'] = 'held';
    $result['holder'] = $lookup['holder'];

    return $result;
}

/**
 * Say "still working": renew the lock. Only the holder (the run and the token
 * from g2ml_runLockAcquire()) can renew it, and only while it still holds it.
 * Call it every minute or so, and between steps.
 *
 * The answer can change from one call to the next (another run may take the
 * lock over), so the analyser is told not to assume it stays the same.
 *
 * @phpstan-impure
 * @param  mysqli $db    An open connection.
 * @param  int    $runID The run from g2ml_runLockAcquire().
 * @param  string $token The token from g2ml_runLockAcquire().
 * @return bool          False means the lock is no longer yours (it was taken
 *                       over, or released): stop at once.
 */
function g2ml_runLockRenew(mysqli $db, int $runID, string $token): bool
{
    if (!g2ml_ledgerGuard($db))
    {
        return false; // Inside a transaction.
    }

    // Record a sign of life for this run, only while it still holds the lock with this token.
    $answer = g2ml_ledgerRun(
        $db,
        'UPDATE `tblUpgradeRuns` SET `heartbeatAt` = UTC_TIMESTAMP(), `heartbeatCount` = `heartbeatCount` + 1'
        . ' WHERE `runID` = ? AND `lockSlot` = 1 AND `lockTokenHash` = ?',
        'is',
        array($runID, hash('sha256', $token))
    );

    return ($answer['ok'] === true && $answer['affected'] === 1);
}

/**
 * Give the lock back and record how the run ended. Only the holder can.
 *
 * @param  mysqli $db      An open connection.
 * @param  int    $runID   The run.
 * @param  string $token   The token from g2ml_runLockAcquire().
 * @param  string $status  'finished', 'failed' or 'stopped'.
 * @param  string $message A plain sentence (cleaned before it is stored); '' for none.
 * @return bool            True if the lock was released by this call.
 */
function g2ml_runLockRelease(mysqli $db, int $runID, string $token, string $status = 'finished', string $message = ''): bool
{
    if (!g2ml_ledgerGuard($db))
    {
        return false; // Inside a transaction.
    }

    // Clean up the final status and the message.
    $status = g2ml_ledgerPick($status, array('finished', 'failed', 'stopped'), 'finished');
    $clean  = g2ml_ledgerCleanMessage($message);
    $stored = null;

    // Store a message only when there is one to store.
    if ($clean !== '')
    {
        $stored = $clean;
    }

    // Release the lock slot and record how the run ended.
    $answer = g2ml_ledgerRun(
        $db,
        'UPDATE `tblUpgradeRuns` SET `lockSlot` = NULL, `runStatus` = ?, `finishedAt` = UTC_TIMESTAMP(), `outcomeMessage` = ?'
        . ' WHERE `runID` = ? AND `lockSlot` = 1 AND `lockTokenHash` = ?',
        'ssis',
        array($status, $stored, $runID, hash('sha256', $token))
    );

    return ($answer['ok'] === true && $answer['affected'] === 1);
}
