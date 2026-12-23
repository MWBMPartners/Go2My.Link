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
 * Go2My.Link — Reading and running SQL files (piece W1 of the install and
 * upgrade plan, issue #383; decisions D-121, D-125 to D-130, D-133)
 * ============================================================================
 *
 * This file replaces the old line-by-line splitter in the installer. It has
 * three jobs, kept apart on purpose:
 *
 *   1. THE READER (g2ml_sqlParse, g2ml_sqlReadStatements, g2ml_sqlReadFile).
 *      It reads the text of an SQL file one character at a time and returns the
 *      list of statements. It understands single, double and backtick quotes
 *      (with backslash escapes and doubled quotes), the comment kinds `--`,
 *      `#` and block comments, MySQL's "executable" comments (the kind that
 *      starts with a slash, a star and an exclamation mark, which the server
 *      RUNS, so they are kept; MariaDB's `/*M!` form too) and optimiser hints
 *      (slash, star, plus), DELIMITER lines (used by the stored procedure
 *      files), a semicolon inside a string, a comment or a procedure body,
 *      empty statements, a missing final semicolon, Windows line endings and a
 *      byte-order mark. THE READER NEVER RUNS ANYTHING. It needs no database
 *      connection.
 *
 *   2. THE RUNNER (g2ml_sqlRunStatements). It runs a list of statements on a
 *      mysqli connection ONE AT A TIME (never several in one call). It writes
 *      no files and keeps no state of its own: the caller holds the state. For
 *      each statement it returns the position, what happened and, if it
 *      failed, a plain sentence. The sentence never contains a value from the
 *      statement or the database's own error text, because both can carry
 *      personal data or a password.
 *
 *      STATELESS AND STATEFUL LISTS. A web request that resumes a run uses a
 *      NEW connection, and some things live only in the connection: an open
 *      transaction, session settings, user variables (@x), prepared
 *      statements, locks and temporary tables. The runner does not try to
 *      work out which statement leaves what behind. Instead it sorts the whole
 *      list, conservatively, with g2ml_sqlClassify():
 *
 *        - STATEFUL if ANY statement starts a transaction (START TRANSACTION,
 *          BEGIN, COMMIT, ROLLBACK, SAVEPOINT, XA), mentions autocommit, uses a
 *          @user variable, uses PREPARE, EXECUTE or DEALLOCATE, takes or
 *          releases a lock (LOCK TABLES, GET_LOCK ...), FLUSHes, SLEEPs,
 *          makes or drops a TEMPORARY table, changes a GLOBAL or PERSIST
 *          setting, sets anything that is not a plain session setting with a
 *          fixed value, is a CALL, or is of a kind the runner does not know.
 *        - STATELESS otherwise: only CREATE, ALTER, DROP, INSERT, UPDATE,
 *          DELETE, REPLACE, TRUNCATE, RENAME, SELECT and USE statements and
 *          plain session settings such as SET NAMES utf8mb4 or
 *          SET sql_mode = 'x' (an allowed session variable, a quoted text or a
 *          number as the value, no brackets, no @variable).
 *
 *      A STATELESS list may be cut after any statement (by maxStatements or
 *      maxSeconds) and resumed on a fresh connection; on resume the runner
 *      first runs the list's plain session settings that come before the start
 *      position again, in order. A STATEFUL list is NEVER cut: it is run to the
 *      end in one call, whatever maxStatements and maxSeconds say (maxSeconds is
 *      therefore only a soft limit, and a statement already started always
 *      finishes). So that one call cannot run away, a stateful list with more
 *      statements than the option 'hardCap' (default 200) is refused with a
 *      plain failure ("too many statements to run in one request"). The
 *      real migration and data-move files are stateful (they use
 *      transactions, @variables, and the 00x_migrate_* files build
 *      "SET SESSION optimizer_switch" through PREPARE and EXECUTE), so the
 *      wizard runs each of them whole, in ONE request. The files are small.
 *      Schema, procedure and seed files are mostly stateless and can be cut.
 *      If a stateful run fails half way, nothing about the connection can be
 *      rebuilt: the answer's 'nextIndex' and 'lastSafeIndex' are 0, the runner
 *      ends any open transaction (ROLLBACK) and lets go of named locks on the
 *      caller's connection, and the caller must decide (the files are written so
 *      that a rerun is safe, or the wizard stops and says so). 'done' results
 *      after 'lastSafeIndex' are not durable. A stateful list is also refused if
 *      it is started at any position other than 0.
 *
 *      WHAT THE SORTING CAN AND CANNOT SEE. It reads the text of each statement
 *      only. It CAN see: transactions, autocommit, @variables (also written
 *      @`x`, @'x' and @"x"), prepared statements, lock functions (also written
 *      in backticks), the connection's last-inserted and row counts
 *      (LAST_INSERT_ID, ROW_COUNT, FOUND_ROWS, LASTVAL), temporary tables,
 *      GLOBAL settings, a USE that will be run, and an executable comment a
 *      different server version would read as another kind of statement. It
 *      CANNOT see inside a stored function, procedure or trigger: one that sets
 *      an @variable or opens a transaction when it runs is invisible, because
 *      only its CREATE is read. Session settings that a file makes (SET ...)
 *      stay on the caller's connection after the run; the plan engine (W4) must
 *      set the session it wants on EVERY connection it opens, and must not rely
 *      on a file to have done it. When in doubt a statement counts as stateful:
 *      so does one whose check fails inside the pattern engine.
 *
 *   3. THE SAFETY SCAN (g2ml_sqlSafetyScan). A static look at a list of
 *      statements that reports the dangerous kinds: dropping, renaming or
 *      emptying things, removing a column or index, DELETE or UPDATE with no
 *      WHERE, REPLACE, GRANT, REVOKE and user, role and plugin changes,
 *      dynamic SQL, global settings, reading or writing server files, and
 *      LOAD DATA. It runs nothing. The later piece W2 reuses it.
 *
 *      THE SCAN IS AN ADVISORY CHECK ON FILES THE PROJECT ITSELF CONTROLS. It is
 *      not a defence against hostile SQL: someone who can write the SQL file
 *      can hide a harmful statement from a pattern check. Known limits, kept
 *      on purpose: it does not understand NO_BACKSLASH_ESCAPES mode (a
 *      backslash is always an escape in quoted text); it cannot see what a
 *      stored routine does when called (a CALL is not searched, only the
 *      routine's own CREATE); and it cannot read SQL that is built as text
 *      and run (it reports dynamic_sql and stops there, including nested
 *      dynamic SQL). When a pattern fails inside the engine the statement is
 *      reported as scan_failed, never passed as clean.
 *
 * Statement text is never altered except for the spaces around a statement
 * and comments that come BEFORE a statement starts (those are dropped, so no
 * statement begins with a stray comment). A comment INSIDE a statement is kept
 * exactly as written, because the mysql command-line client sends it too and
 * the server stores it in a stored procedure's body; keeping it makes the
 * result identical to a client import. Line endings are made the same ("\n").
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #383 (W1)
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

// ============================================================================
// 1. THE READER
// ============================================================================

/**
 * The characters at which the reader must stop copying a plain run of text and
 * look more closely: white space, the three quotes, the comment starters and
 * the first character of the delimiter in force.
 *
 * @param  string $delimiter The delimiter in force.
 * @return string
 */
function g2ml_sqlReaderStops(string $delimiter): string
{
    return " \t\n\f\v'\"`#-/" . $delimiter[0];
}

/**
 * Say whether a block comment that starts at a position is one the server
 * RUNS or reads (slash star bang, MariaDB's slash star M bang, or an optimiser
 * hint, slash star plus), so the reader and the scan keep it.
 *
 * @param  string $text     The text.
 * @param  int    $position The position of the slash.
 * @param  int    $length   The length of the text.
 * @return int    0 for an ordinary comment, otherwise the number of characters
 *                 after the slash and star before the comment's inside starts
 *                 (1 for "!" and "+", 2 for "M!").
 */
function g2ml_sqlKeptCommentPrefix(string $text, int $position, int $length): int
{
    if ($position + 2 >= $length)
    {
        return 0;
    }

    // Read the character after the slash and star.
    $third = $text[$position + 2];

    // A "!" or "+" after the star keeps the comment, with one character in front of its inside.
    if ($third === '!' || $third === '+')
    {
        return 1;
    }

    // An "M!" after the star keeps the comment, with two characters in front of its inside.
    if ($third === 'M' && $position + 3 < $length && $text[$position + 3] === '!')
    {
        return 2;
    }

    return 0;
}

/**
 * Say whether two dashes at a position start a comment. In MySQL they do only
 * when white space, a control character or the end of the text follows.
 *
 * @param  string $text     The text.
 * @param  int    $position The position of the first dash.
 * @param  int    $length   The length of the text.
 * @return bool
 */
function g2ml_sqlIsDashComment(string $text, int $position, int $length): bool
{
    if ($position + 1 >= $length || $text[$position] !== '-' || $text[$position + 1] !== '-')
    {
        return false;
    }

    // A dash comment at the very end of the text counts as a comment.
    if ($position + 2 >= $length)
    {
        return true;
    }

    // Look at the character after the two dashes.
    $after = $text[$position + 2];

    // Two dashes followed by a space, a tab, a new line or a control character start a comment.
    if ($after === ' ' || $after === "\t" || $after === "\n" || ord($after) < 32)
    {
        return true;
    }

    return false;
}

/**
 * Read SQL text and split it into statements. Runs nothing.
 *
 * Each statement in the answer is an array with these keys:
 *   'sql'        the statement text, comments before it dropped, trimmed, and
 *                WITHOUT its closing delimiter;
 *   'line'       the line (counting from 1) where the statement starts;
 *   'delimiter'  the delimiter that was in force when it ended (";" or
 *                whatever a DELIMITER line set);
 *   'terminated' false only for a last statement that had no closing
 *                delimiter (a missing final semicolon).
 *
 * The answer also has 'problem': an empty string when the text read cleanly,
 * or a plain sentence when a quote or a block comment is never closed or a
 * DELIMITER line names nothing. Text after such a problem is still returned
 * as the last statement, so the caller can show it, but the caller should not
 * run a list that has a problem. g2ml_sqlReadStatements() and
 * g2ml_sqlReadFile() refuse such a list for that reason.
 *
 * @param  string $text The whole text of the SQL file.
 * @return array{statements: array<int, array{sql: string, line: int, delimiter: string, terminated: bool}>, problem: string}
 */
function g2ml_sqlParse(string $text): array
{
    // A byte-order mark (the three bytes some editors put at the start of a
    // file) is not SQL.
    if (strncmp($text, "\xEF\xBB\xBF", 3) === 0)
    {
        $text = substr($text, 3);
    }

    // One kind of line ending, so a file saved on Windows reads the same.
    $text = str_replace(array("\r\n", "\r"), "\n", $text);

    $length         = strlen($text);
    $delimiter      = ';';
    $delimiterLen   = 1;
    $stops          = g2ml_sqlReaderStops($delimiter);
    $buffer         = '';
    $hasContent     = false; // True once the buffer holds something other than spaces.
    $startOffset    = 0;     // Where the current statement's first real character is.
    $statements     = array();
    $problem        = '';
    $position       = 0;
    $countedOffset  = 0;     // Newlines have been counted up to here ...
    $countedLines   = 1;     // ... and this is the line number there.

    // Read the text one character at a time until all of it has been read.
    while ($position < $length)
    {
        $char = $text[$position];

        // ---- A DELIMITER line, only at the start of a statement. -----------
        if ($hasContent === false && ($char === 'D' || $char === 'd'))
        {
            if (preg_match('/\GDELIMITER[ \t]+([^\s]+)[^\n]*/Ai', $text, $matches, 0, $position) === 1)
            {
                $newDelimiter = $matches[1];
                $first        = substr($newDelimiter, 0, 1);
                $last         = substr($newDelimiter, -1);

                // The mysql client lets the new delimiter be quoted.
                if (strlen($newDelimiter) >= 2 && ($first === "'" || $first === '"') && $last === $first)
                {
                    $newDelimiter = substr($newDelimiter, 1, -1);
                }

                // A DELIMITER line with no new delimiter is a problem, which is reported once; otherwise the new delimiter and its stop characters are used.
                if ($newDelimiter === '')
                {
                    if ($problem === '')
                    {
                        $problem = 'A DELIMITER line names no delimiter.';
                    }
                }
                else
                {
                    $delimiter    = $newDelimiter;
                    $delimiterLen = strlen($delimiter);
                    $stops        = g2ml_sqlReaderStops($delimiter);
                }

                // Skip the DELIMITER line itself and go on.
                $position = $position + strlen($matches[0]);
                continue;
            }
        }

        // ---- White space. ----------------------------------------------------
        if ($char === ' ' || $char === "\t" || $char === "\n" || $char === "\f" || $char === "\v")
        {
            if ($hasContent === true)
            {
                $buffer .= $char;
            }

            // Step past the character and go on.
            $position = $position + 1;
            continue;
        }

        // ---- Quoted text: single, double or backtick. -----------------------
        if ($char === "'" || $char === '"' || $char === '`')
        {
            if ($hasContent === false)
            {
                $hasContent  = true;
                $startOffset = $position;
            }

            // Find where this quoted piece of text ends.
            $end = g2ml_sqlFindQuoteEnd($text, $position, $length);

            if ($end === -1)
            {
                // Never closed. Keep the rest so it can be shown, and say so.
                if ($problem === '')
                {
                    $problem = 'A quoted piece of text that starts on line ' . g2ml_sqlLineAt($text, $position, $countedOffset, $countedLines) . ' is never closed.';
                }

                // An unfinished quote takes the rest of the text.
                $buffer  .= substr($text, $position);
                $position = $length;
                continue;
            }

            // Keep the quoted text as it is and go on after it.
            $buffer  .= substr($text, $position, $end - $position);
            $position = $end;
            continue;
        }

        // ---- A "#" comment runs to the end of the line. ---------------------
        // ---- A "--" comment, only when followed by white space or the end. ---
        if ($char === '#' || ($char === '-' && g2ml_sqlIsDashComment($text, $position, $length)))
        {
            $newline = strpos($text, "\n", $position);

            // A comment runs to the end of the line, or to the end of the text.
            if ($newline === false)
            {
                $commentEnd = $length;
            }
            else
            {
                $commentEnd = $newline;
            }

            // Inside a statement the comment is kept (see the file header).
            if ($hasContent === true)
            {
                $buffer .= substr($text, $position, $commentEnd - $position);
            }

            // Go on after the comment.
            $position = $commentEnd;
            continue;
        }

        // ---- A block comment. -------------------------------------------------
        if ($char === '/' && $position + 1 < $length && $text[$position + 1] === '*')
        {
            // "/*!" and "/*M!" are run by the server; "/*+" is an optimiser hint.
            $isKept = (g2ml_sqlKeptCommentPrefix($text, $position, $length) > 0);

            // Look for the end of the block comment.
            $close = strpos($text, '*/', $position + 2);

            // An unfinished block comment is a problem, which is reported once.
            if ($close === false)
            {
                if ($problem === '')
                {
                    $problem = 'A comment that starts on line ' . g2ml_sqlLineAt($text, $position, $countedOffset, $countedLines) . ' is never closed.';
                }

                // Nothing after an unclosed comment can be read as SQL.
                $position = $length;
                continue;
            }

            // A comment that the server runs is kept as the start of a statement.
            if ($isKept === true)
            {
                if ($hasContent === false)
                {
                    $hasContent  = true;
                    $startOffset = $position;
                }

                $buffer .= substr($text, $position, $close + 2 - $position);
            }
            elseif ($hasContent === true)
            {
                // Inside a statement the comment is kept as written.
                $buffer .= substr($text, $position, $close + 2 - $position);
            }

            // Go on after the comment.
            $position = $close + 2;
            continue;
        }

        // ---- The delimiter ends the statement. ------------------------------
        if ($char === $delimiter[0] && substr_compare($text, $delimiter, $position, $delimiterLen) === 0)
        {
            if ($hasContent === true)
            {
                $statements[] = array(
                    'sql'        => rtrim($buffer),
                    'line'       => g2ml_sqlLineAt($text, $startOffset, $countedOffset, $countedLines),
                    'delimiter'  => $delimiter,
                    'terminated' => true,
                );
            }

            // The statement is complete: start a new one and skip the delimiter.
            $buffer     = '';
            $hasContent = false;
            $position   = $position + $delimiterLen;
            continue;
        }

        // ---- Any other character is part of the statement. -------------------
        // The character, and then the whole run of ordinary characters after
        // it, is copied in one go (copying one character at a time is slow on a
        // very large statement).
        if ($hasContent === false)
        {
            $hasContent  = true;
            $startOffset = $position;
        }

        // Take the plain run up to the next character that needs a look.
        $run       = strcspn($text, $stops, $position + 1);
        $buffer   .= substr($text, $position, $run + 1);
        $position  = $position + $run + 1;
    }

    // A last statement with no closing delimiter is still a statement.
    if ($hasContent === true)
    {
        $statements[] = array(
            'sql'        => rtrim($buffer),
            'line'       => g2ml_sqlLineAt($text, $startOffset, $countedOffset, $countedLines),
            'delimiter'  => $delimiter,
            'terminated' => false,
        );
    }

    return array('statements' => $statements, 'problem' => $problem);
}

/**
 * Find where a quoted piece of text ends. A single or double quote can hold a
 * backslash escape (the backslash and the next character belong to the text)
 * and a doubled quote (two quotes in a row are one quote inside the text). A
 * backtick quote has only the doubled form.
 *
 * @param  string $text     The whole text.
 * @param  int    $start    The position of the opening quote.
 * @param  int    $length   The length of the text.
 * @return int    The position just after the closing quote, or -1 if there is none.
 */
function g2ml_sqlFindQuoteEnd(string $text, int $start, int $length): int
{
    $quote    = $text[$start];
    $position = $start + 1;

    // A backtick quote ends at the next backtick; the other quotes also stop at a backslash.
    if ($quote === '`')
    {
        $stops = '`';
    }
    else
    {
        $stops = $quote . '\\';
    }

    while ($position < $length)
    {
        // Jump over the plain text to the next quote or backslash.
        $position = $position + strcspn($text, $stops, $position);

        // Stop when the end of the text was reached without a closing quote.
        if ($position >= $length)
        {
            break;
        }

        // Look at the character found.
        $char = $text[$position];

        if ($char === '\\')
        {
            // The next character is escaped, whatever it is.
            $position = $position + 2;
            continue;
        }

        if ($position + 1 < $length && $text[$position + 1] === $quote)
        {
            // A doubled quote is one quote inside the text.
            $position = $position + 2;
            continue;
        }

        // The closing quote is found; give back the position after it.
        return $position + 1;
    }

    return -1;
}

/**
 * The line number (counting from 1) at a position in the text. The count is
 * kept between calls so reading a long file stays quick; positions asked for
 * must not go backwards by more than one statement, but a smaller position
 * is handled by counting again from the start.
 *
 * @param  string $text           The whole text.
 * @param  int    $offset         The position asked about.
 * @param  int    $countedOffset  Newlines have been counted up to here (updated).
 * @param  int    $countedLines   The line number at that position (updated).
 * @return int
 */
function g2ml_sqlLineAt(string $text, int $offset, int &$countedOffset, int &$countedLines): int
{
    if ($offset < $countedOffset)
    {
        $countedOffset = 0;
        $countedLines  = 1;
    }

    // Count the new lines between the last counted position and this one.
    $countedLines  = $countedLines + substr_count($text, "\n", $countedOffset, $offset - $countedOffset);
    $countedOffset = $offset;

    return $countedLines;
}

/**
 * Read SQL text and return just the statements, as a list of strings. Runs
 * nothing. If the text has a problem (an unclosed quote or comment) this
 * throws, so a half-read file is never handed to the runner by accident.
 * Use g2ml_sqlParse() to see the problem without an exception.
 *
 * @param  string $text The whole text of the SQL file.
 * @return array<int, string>
 * @throws InvalidArgumentException With a plain sentence when the text cannot be read cleanly.
 */
function g2ml_sqlReadStatements(string $text): array
{
    $parsed = g2ml_sqlParse($text);

    // Refuse text that could not be read.
    if ($parsed['problem'] !== '')
    {
        throw new InvalidArgumentException($parsed['problem']);
    }

    // Collect the SQL of each statement.
    $list = array();

    // Keep the SQL of each statement.
    foreach ($parsed['statements'] as $statement)
    {
        $list[] = $statement['sql'];
    }

    return $list;
}

/**
 * Read an SQL file from disk and return its statements. Runs nothing.
 *
 * @param  string $path The file.
 * @return array{ok: bool, statements: array<int, string>, error: string}
 */
function g2ml_sqlReadFile(string $path): array
{
    if (!is_file($path) || !is_readable($path))
    {
        return array('ok' => false, 'statements' => array(), 'error' => 'The SQL file could not be read.');
    }

    // Read the file.
    $text = file_get_contents($path);

    // Report when the file could not be read.
    if ($text === false)
    {
        return array('ok' => false, 'statements' => array(), 'error' => 'The SQL file could not be read.');
    }

    // Split the text into statements.
    $parsed = g2ml_sqlParse($text);

    // Report the problem when the text could not be split.
    if ($parsed['problem'] !== '')
    {
        return array('ok' => false, 'statements' => array(), 'error' => $parsed['problem']);
    }

    // Collect the SQL of each statement.
    $list = array();

    // Keep the SQL of each statement.
    foreach ($parsed['statements'] as $statement)
    {
        $list[] = $statement['sql'];
    }

    return array('ok' => true, 'statements' => $list, 'error' => '');
}

/**
 * When a statement is wholly one executable comment (for example
 * slash-star-bang-40000 USE x star-slash, or MariaDB's slash-star-M-bang
 * form), return what is inside it, because that is what the server runs. Any
 * other statement is returned unchanged.
 *
 * @param  string $sql One statement.
 * @return string
 */
function g2ml_sqlUnwrapExecutableComment(string $sql): string
{
    $trimmed = trim($sql);

    // Only a comment is unwrapped; any other text is given back unchanged.
    if (strncmp($trimmed, '/*', 2) !== 0)
    {
        return $sql;
    }

    // Give back what is inside a "run by the server" comment, when it is a single one.
    if (preg_match('~^/\*M?!\d*\s*(.*?)\s*\*/$~s', $trimmed, $matches) === 1 && strpos($matches[1], '*/') === false)
    {
        return $matches[1];
    }

    return $sql;
}

/**
 * Read the start of a statement the way the SERVER reads it: ordinary comments
 * and optimiser hints are removed (each becomes one space), and an executable
 * comment (slash-star-bang followed by a version number, or MariaDB's
 * slash-star-M-bang form) is replaced by what is inside it, because that is
 * what the server runs. Quoted text is kept exactly. A "--" counts as a
 * comment only where the reader counts it. Used to tell what kind a statement
 * is, including mysqldump-style statements split across executable comments.
 *
 * @param  string $sql              The statement, or the start of one.
 * @param  bool   $readExecutable   False drops executable comments instead (the
 *                                  reading of a server too old to run them).
 * @return string
 */
function g2ml_sqlReadAsServer(string $sql, bool $readExecutable = true): string
{
    $length   = strlen($sql);
    $position = 0;
    $out      = '';
    $stops    = "'\"`#-/";

    // Read the SQL one piece at a time.
    while ($position < $length)
    {
        $run = strcspn($sql, $stops, $position);

        // Copy the plain run up to the next character that needs a look.
        if ($run > 0)
        {
            $out      .= substr($sql, $position, $run);
            $position += $run;
            continue;
        }

        // Look at the character found.
        $char = $sql[$position];

        // A quote is copied whole, up to its closing quote or the end of the text.
        if ($char === "'" || $char === '"' || $char === '`')
        {
            $end = g2ml_sqlFindQuoteEnd($sql, $position, $length);

            // An unfinished quote runs to the end of the text.
            if ($end === -1)
            {
                $end = $length;
            }

            // Keep the quoted text and go on after it.
            $out     .= substr($sql, $position, $end - $position);
            $position = $end;
            continue;
        }

        // A comment that runs to the end of the line is replaced by a space.
        if ($char === '#' || ($char === '-' && g2ml_sqlIsDashComment($sql, $position, $length)))
        {
            $newline = strpos($sql, "\n", $position);

            // Stop when there is no end of the line.
            if ($newline === false)
            {
                break;
            }

            // Put a space in the comment's place and go on at the end of the line.
            $out     .= ' ';
            $position = $newline;
            continue;
        }

        // A block comment is dropped, or read as SQL when the server would run it.
        if ($char === '/' && $position + 1 < $length && $sql[$position + 1] === '*')
        {
            $prefix     = g2ml_sqlKeptCommentPrefix($sql, $position, $length);
            $executable = ($prefix > 0 && $sql[$position + 2] !== '+');
            $close      = strpos($sql, '*/', $position + 2);

            // An unfinished block comment stops the reading, unless it is a kind the server runs.
            if ($close === false)
            {
                if ($executable === false)
                {
                    break;
                }

                // An executable comment cut short (the start of a long
                // statement was handed over): read what there is of it.
                $close = $length;
                $after = $length;
            }
            else
            {
                $after = $close + 2;
            }

            // Read what is inside a comment the server runs, as SQL of its own.
            if ($executable === true && $readExecutable === true)
            {
                $inside = substr($sql, $position + 2 + $prefix, $close - $position - 2 - $prefix);
                $inside = preg_replace('/^\d*/', '', $inside);

                // Use an empty text when the digits could not be removed.
                if ($inside === null)
                {
                    $inside = '';
                }

                // Add the inside of the comment, read the same way.
                $out .= ' ' . g2ml_sqlReadAsServer($inside, true) . ' ';
            }
            else
            {
                $out .= ' ';
            }

            // Go on after the comment.
            $position = $after;
            continue;
        }

        // Copy the character and go on.
        $out     .= $char;
        $position += 1;
    }

    return $out;
}

/**
 * Return the statement text with every quoted text emptied and every ordinary
 * comment removed, but with names in backticks KEPT (g2ml_sqlMaskLiterals()
 * empties them too, which hides the name of a procedure, a column or a quoted
 * function such as `GET_LOCK`). Executable comments (and optimiser hints) keep
 * their inside. Not upper-cased and white space is not collapsed. Used to read
 * routine names, the columns an ON DUPLICATE KEY UPDATE sets, and to catch lock
 * functions written in backticks.
 *
 * @param  string $sql One statement.
 * @return string
 */
function g2ml_sqlMaskKeepNames(string $sql): string
{
    $length   = strlen($sql); // Bytes to read.
    $position = 0;            // Where we are.
    $masked   = '';           // The answer so far.

    while ($position < $length) // One character or piece at a time.
    {
        $char = $sql[$position]; // The character here.

        if ($char === "'" || $char === '"') // A quoted text: keep only the quotes.
        {
            $end = g2ml_sqlFindQuoteEnd($sql, $position, $length); // Where it ends.

            if ($end === -1) // Never closed: the rest is text.
            {
                $end = $length;
            }

            $masked   = $masked . $char . $char; // Empty text.
            $position = $end;                    // Skip it.
            continue;
        }

        if ($char === '`') // A name: keep it whole.
        {
            $end = g2ml_sqlFindQuoteEnd($sql, $position, $length); // Where it ends.

            if ($end === -1) // Never closed.
            {
                $end = $length;
            }

            $masked   = $masked . substr($sql, $position, $end - $position); // The name with its backticks.
            $position = $end;                                                // Skip it.
            continue;
        }

        if ($char === '#' || ($char === '-' && $position + 1 < $length && $sql[$position + 1] === '-')) // A comment to the end of the line.
        {
            $newline = strpos($sql, "\n", $position); // End of the line.

            if ($newline === false) // Comment to the end.
            {
                break;
            }

            $position = $newline; // Keep the newline itself.
            continue;
        }

        if ($char === '/' && $position + 1 < $length && $sql[$position + 1] === '*') // A block comment.
        {
            $close = strpos($sql, '*/', $position + 2); // Its end.

            if ($close === false) // Never closed.
            {
                break;
            }

            $third = ''; // The character after "/*".

            if ($position + 2 < $length) // There is one.
            {
                $third = $sql[$position + 2];
            }

            if ($third === '!' || $third === '+') // Executable: keep what is inside.
            {
                $inside = (string) preg_replace('/^\d*/', '', substr($sql, $position + 3, $close - $position - 3)); // Without version digits.
                $masked = $masked . ' ' . g2ml_sqlMaskKeepNames($inside) . ' ';
            }
            elseif ($third === 'M' && $position + 3 < $length && $sql[$position + 3] === '!') // MariaDB's executable form.
            {
                $inside = (string) preg_replace('/^\d*/', '', substr($sql, $position + 4, $close - $position - 4)); // Without version digits.
                $masked = $masked . ' ' . g2ml_sqlMaskKeepNames($inside) . ' ';
            }
            else // Ordinary comment: a space.
            {
                $masked = $masked . ' ';
            }

            $position = $close + 2; // After the comment.
            continue;
        }

        $masked   = $masked . $char; // Ordinary character.
        $position = $position + 1;   // Next one.
    }

    return $masked;
}

/**
 * Say what kind a statement is, from its first words, for example "CREATE
 * TABLE", "CREATE PROCEDURE", "INSERT", "SET". Only the kind is returned, never
 * any value from the statement, so it is safe to show. The statement is read as
 * the server reads it (see g2ml_sqlReadAsServer()), so one that is wholly an
 * executable comment, or a mysqldump-style CREATE split across executable
 * comments, is read by what is inside.
 *
 * @param  string $sql            One statement.
 * @param  bool   $readExecutable False reads it as a server that ignores executable comments it does not know (an old one, or MySQL for MariaDB's /*M! form).
 * @return string Upper-case words, or "" when there is nothing readable.
 */
function g2ml_sqlStatementKind(string $sql, bool $readExecutable = true): string
{
    // Only the first part of the statement is needed to tell what it is.
    $rest = ltrim(g2ml_sqlReadAsServer(substr(ltrim($sql), 0, 20000), $readExecutable));
    $rest = substr($rest, 0, 600);

    // "CREATE DEFINER=`x`@`y` PROCEDURE" and "CREATE OR REPLACE ..." and
    // "CREATE TEMPORARY TABLE" and "CREATE UNIQUE INDEX" reduce to their object.
    $rest = preg_replace('/^(CREATE)\s+(?:OR\s+REPLACE\s+)?(?:DEFINER\s*=\s*(?:`[^`]*`|\'[^\']*\'|"[^"]*"|\S+)(?:\s*@\s*(?:`[^`]*`|\'[^\']*\'|"[^"]*"|\S+))?\s+)?/i', '$1 ', $rest);

    // Give nothing when the start of the statement could not be read.
    if ($rest === null)
    {
        return '';
    }

    // Give nothing when no word starts the statement.
    if (preg_match('/^([A-Za-z]+)(?:\s+([A-Za-z]+))?/', $rest, $matches) !== 1)
    {
        return '';
    }

    // Take the first word, and the second word when there is one.
    $first  = strtoupper($matches[1]);
    $second = '';

    // Take the second word when there is one.
    if (isset($matches[2]))
    {
        $second = strtoupper($matches[2]);
    }

    // A word such as TEMPORARY or UNIQUE after CREATE is part of the kind, so find the object after it.
    if ($first === 'CREATE' && ($second === 'TEMPORARY' || $second === 'UNIQUE' || $second === 'FULLTEXT' || $second === 'SPATIAL'))
    {
        $object = '';

        // Read the word that follows.
        if (preg_match('/^CREATE\s+' . $second . '\s+([A-Za-z]+)/i', $rest, $more) === 1)
        {
            $object = strtoupper($more[1]);
        }

        // Give back the kind with its extra word and its object.
        return 'CREATE ' . $second . ' ' . $object;
    }

    // The kinds that are a single word.
    $oneWord = array('SELECT', 'INSERT', 'UPDATE', 'DELETE', 'REPLACE', 'SET', 'CALL', 'USE', 'TRUNCATE', 'GRANT', 'REVOKE', 'COMMIT', 'ROLLBACK', 'START', 'BEGIN', 'DO', 'LOAD', 'LOCK', 'UNLOCK', 'ANALYZE', 'OPTIMIZE', 'RENAME', 'SHOW', 'PREPARE', 'EXECUTE', 'DEALLOCATE');

    // Give back a one-word kind; LOAD and START are given with their second word below.
    if (in_array($first, $oneWord, true) && $first !== 'LOAD' && $first !== 'START')
    {
        return $first;
    }

    return trim($first . ' ' . $second);
}

// ============================================================================
// 2. THE RUNNER
// ============================================================================

/**
 * A plain sentence for a database error number. The database's own message is
 * NOT used, because it can contain a value from the statement (an e-mail
 * address in a duplicate-entry error, for example) or a host or user name.
 *
 * @param  int $errorNumber The MySQL or MariaDB error number.
 * @return string
 */
function g2ml_sqlPlainError(int $errorNumber): string
{
    switch ($errorNumber)
    {
        case 1007:
            return 'The database already exists.';
        case 1044:
        case 1142:
        case 1143:
        case 1227:
        case 1370:
            return 'The database user is not allowed to do this. Check its rights.';
        case 1045:
            return 'The database refused the user name or password.';
        case 1046:
            return 'No database is selected.';
        case 1050:
            return 'A table with this name already exists.';
        case 1054:
            return 'A column named in the statement does not exist.';
        case 1060:
            return 'A column with this name already exists.';
        case 1061:
            return 'An index with this name already exists.';
        case 1062:
            return 'A row with the same unique value already exists.';
        case 1064:
            return 'The database could not understand the statement (a syntax error).';
        case 1067:
            return 'A column has a default value that is not allowed.';
        case 1068:
            return 'The table already has a primary key.';
        case 1071:
        case 1074:
        case 1118:
            return 'A column or key is too large for the database settings.';
        case 1091:
            return 'The statement removes a column, index or key that does not exist.';
        case 1146:
            return 'A table named in the statement does not exist.';
        case 1205:
            return 'The statement waited too long for another one to finish (a lock timeout).';
        case 1213:
            return 'The database stopped the statement to avoid a deadlock. Try again.';
        case 1215:
        case 1216:
        case 1217:
        case 1451:
        case 1452:
        case 1822:
            return 'A foreign key rule stopped the statement.';
        case 1264:
        case 1265:
        case 1366:
        case 1406:
            return 'A value does not fit the column it is going into.';
        case 1304:
            return 'A stored routine with this name already exists.';
        case 1305:
            return 'A stored routine named in the statement does not exist.';
        case 1364:
        case 1048:
            return 'A column that must have a value was left empty.';
        case 1286:
            return 'The database does not know the storage engine named.';
        case 1471:
            return 'The statement is not allowed on this table.';
        case 1827:
            return 'A password hash in the statement is not valid.';
        case 2002:
        case 2003:
            return 'The connection to the database could not be made.';
        case 2006:
        case 2013:
            return 'The connection to the database was lost while the statement was running, so the statement may already have run. Check the database before trying again, because running it twice could repeat its changes.';
        case 3819:
        case 4025:
            return 'A check rule on the table stopped the statement.';
        case 1075:
            return 'The table has more than one automatic column.';
    }

    // An error number of zero means the database did not explain it.
    if ($errorNumber === 0)
    {
        return 'The statement failed for a reason the database did not explain.';
    }

    return 'The database rejected the statement (error number ' . $errorNumber . ').';
}

/**
 * Say whether a statement is a PLAIN SESSION SETTING: SET NAMES, SET CHARACTER
 * SET, or SET of one or more allowed session variables (sql_mode, time_zone,
 * foreign_key_checks, unique_checks, sql_notes, sql_safe_updates, the
 * character set and collation variables, group_concat_max_len and a few more)
 * to a FIXED value: a quoted text, a number, DEFAULT, ON, OFF, TRUE or FALSE.
 * Never GLOBAL or PERSIST, never autocommit, never brackets, a function call or
 * an @variable. Only these are safe to run again on a new connection.
 *
 * @param  string $sql One statement.
 * @return bool
 */
function g2ml_sqlPlainSessionSet(string $sql): bool
{
    if (strlen($sql) > 5000)
    {
        return false;
    }

    // Read the statement the way the server does, without comments.
    $text = trim(g2ml_sqlReadAsServer($sql));

    // Only a SET statement can be a plain session setting.
    if (preg_match('/^SET\s/i', $text) !== 1)
    {
        return false;
    }

    // A "SET NAMES" statement is plain.
    if (preg_match('/^SET\s+NAMES\s+(?:[A-Za-z0-9_]+|\'[^\']*\')(?:\s+COLLATE\s+(?:[A-Za-z0-9_]+|\'[^\']*\'))?\s*$/i', $text) === 1)
    {
        return true;
    }

    // A "SET CHARACTER SET" statement is plain.
    if (preg_match('/^SET\s+CHARACTER\s+SET\s+(?:[A-Za-z0-9_]+|\'[^\']*\')\s*$/i', $text) === 1)
    {
        return true;
    }

    // Describe a setting with a known name and a fixed value.
    $name   = '(?:SQL_MODE|TIME_ZONE|FOREIGN_KEY_CHECKS|UNIQUE_CHECKS|SQL_NOTES|SQL_SAFE_UPDATES|SQL_AUTO_IS_NULL|GROUP_CONCAT_MAX_LEN|MAX_SP_RECURSION_DEPTH|LOCK_WAIT_TIMEOUT|INNODB_LOCK_WAIT_TIMEOUT|WAIT_TIMEOUT|CHARACTER_SET_(?:CLIENT|CONNECTION|RESULTS|DATABASE|SERVER)|COLLATION_(?:CONNECTION|DATABASE|SERVER)|LC_TIME_NAMES|DIV_PRECISION_INCREMENT|OPTIMIZER_SWITCH|SQL_BIG_SELECTS|SQL_SELECT_LIMIT)';
    $const  = '(?:\'(?>[^\'\\\\]|\\\\.|\'\')*+\'|"(?>[^"\\\\]|\\\\.|"")*+"|[-+]?\d+(?:\.\d+)?|DEFAULT|ON|OFF|TRUE|FALSE)';
    $assign = '(?:(?:SESSION|LOCAL)\s+|@@(?:(?:SESSION|LOCAL)\.)?)?' . $name . '\s*(?::?=)\s*' . $const;

    return (preg_match('/^SET\s+' . $assign . '(?:\s*,\s*' . $assign . ')*\s*$/i', $text) === 1);
}

/**
 * The plain-English reason a statement makes a list STATEFUL (see the file
 * header), or "" when the statement is stateless. The sentence never repeats a
 * value from the statement.
 *
 * When in doubt the answer is "stateful": a pattern check that fails inside the
 * engine (for example it hits a limit on a huge statement) counts as stateful,
 * and so does a statement the server could read two ways (an executable comment
 * that only some servers run).
 *
 * @param  string $sql                 One statement.
 * @param  bool   $skipDatabaseSwitch  True (the default) when the runner will skip USE; false when it will run it, which changes the connection's current database.
 * @return string
 */
function g2ml_sqlStatefulReason(string $sql, bool $skipDatabaseSwitch = true): string
{
    $kind = g2ml_sqlStatementKind($sql);

    // An unrecognised kind of statement is treated as stateful.
    if ($kind === '')
    {
        return 'A statement of a kind the runner does not recognise.';
    }

    // A server that ignores an executable comment it does not know reads the statement differently: if the kind changes, the statement is not predictable.
    $otherKind = g2ml_sqlStatementKind($sql, false);

    // A different reading by another server version is treated as stateful.
    if ($otherKind !== '' && $otherKind !== $kind)
    {
        return 'A statement that a different server version would read as another kind (it uses an executable comment).';
    }

    $masked = g2ml_sqlMaskLiterals($sql);
    // The same text with the names in backticks kept, so a lock or session function written in backticks is still seen.
    $kept   = strtoupper(str_replace('`', '', g2ml_sqlMaskKeepNames($sql)));

    // Each check: the text it reads, the pattern and the sentence. Order matters only for which sentence is given first.
    $checks = array(
        array($masked, '/^(?:START\s+TRANSACTION\b|BEGIN\b|COMMIT\b|ROLLBACK\b|SAVEPOINT\b|RELEASE\s+SAVEPOINT\b|XA\b)/', 'A statement that starts or ends a transaction.'),
        array($masked, '/\bAUTOCOMMIT\b/', 'A statement that uses autocommit.'),
        // A user variable: @name, or @ followed by a quote (@`k`, @'k', @"k"). The quote cases are not counted when the @ follows a quoted name, which is an account name such as `a`@`b` or 'u'@'h'.
        array($masked, '/(?<![@\w])@(?!@)[\w$.]/', 'A statement that uses a user variable (a name starting with @).'),
        array($masked, '/(?<![@\w])(?<![\'"`])(?<![\'"`] )@(?!@)\s*[\'"`]/', 'A statement that uses a user variable (a name starting with @).'),
        array($masked, '/\b(?:PREPARE|EXECUTE|DEALLOCATE)\b/', 'A statement that builds or runs a prepared statement.'),
        array($masked, '/\b(?:LOCK|UNLOCK)\s+TABLES?\b|\bFLUSH\b/', 'A statement that takes or releases a lock, flushes, or waits.'),
        array($kept, '/\bGET_LOCK\b|\bRELEASE_(?:ALL_)?LOCKS?\b|\bIS_(?:USED|FREE)_LOCK\b|\bSLEEP\s*\(/', 'A statement that takes or releases a lock, flushes, or waits.'),
        array($kept, '/\b(?:LAST_INSERT_ID|ROW_COUNT|FOUND_ROWS|LASTVAL)\s*\(|\bPREVIOUS\s+VALUE\s+FOR\b/', 'A statement that reads a value kept by the connection (such as the last inserted number).'),
        array($masked, '/\b(?:CREATE|DROP)\s+(?:OR\s+REPLACE\s+)?TEMPORARY\b/', 'A statement that makes or drops a temporary table.'),
        array($masked, '/\bSET\s+(?:GLOBAL|PERSIST(?:_ONLY)?)\b|@@(?:GLOBAL|PERSIST(?:_ONLY)?)\./', 'A statement that changes a global setting.'),
    );

    // Look at each check in turn.
    foreach ($checks as $check)
    {
        $found = preg_match($check[1], $check[0]);

        if ($found === false) // The engine could not run the pattern: when in doubt, stateful.
        {
            return 'A check on the statement failed inside the engine, so it is treated as stateful.';
        }

        // Give the reason for the first check that matches.
        if ($found === 1)
        {
            return $check[2];
        }
    }

    if ($kind === 'USE' && $skipDatabaseSwitch === false) // USE changes the connection's current database, which a new connection would not have.
    {
        return 'A USE statement that will be run, which changes the connection\'s current database.';
    }

    // A SET is stateless only when it is a plain session setting with a fixed value.
    if ($kind === 'SET')
    {
        if (g2ml_sqlPlainSessionSet($sql) === false)
        {
            return 'A SET that is not a plain session setting with a fixed value.';
        }

        // A plain session setting is stateless.
        return '';
    }

    // The kinds of statement that are safe to cut between.
    $known = array(
        'CREATE TABLE', 'CREATE INDEX', 'CREATE UNIQUE INDEX', 'CREATE FULLTEXT INDEX', 'CREATE SPATIAL INDEX',
        'CREATE DATABASE', 'CREATE SCHEMA', 'CREATE PROCEDURE', 'CREATE FUNCTION', 'CREATE TRIGGER', 'CREATE VIEW', 'CREATE EVENT',
        'ALTER TABLE', 'ALTER DATABASE', 'ALTER SCHEMA', 'ALTER VIEW', 'ALTER EVENT', 'ALTER PROCEDURE', 'ALTER FUNCTION',
        'DROP TABLE', 'DROP INDEX', 'DROP VIEW', 'DROP PROCEDURE', 'DROP FUNCTION', 'DROP TRIGGER', 'DROP EVENT', 'DROP DATABASE', 'DROP SCHEMA',
        'INSERT', 'UPDATE', 'DELETE', 'REPLACE', 'SELECT', 'USE', 'TRUNCATE', 'RENAME',
    );

    // A kind that is not on the list is treated as stateful.
    if (!in_array($kind, $known, true))
    {
        return 'A statement of a kind the runner does not treat as safe to cut (' . $kind . ').';
    }

    return '';
}

/**
 * Sort a whole list of statements into STATELESS (may be cut anywhere and
 * resumed on a new connection) or STATEFUL (must run whole in one call). See
 * the file header for the rule. The test is deliberately conservative: when in
 * doubt a list is stateful.
 *
 * @param  array<int, string> $statements         The statements.
 * @param  bool               $skipDatabaseSwitch True (the default) when the runner skips USE; false makes a USE statement stateful.
 * @return array{stateful: bool, reason: string, index: int} The first statement
 *         that makes the list stateful and why ('' and -1 when stateless).
 */
function g2ml_sqlClassify(array $statements, bool $skipDatabaseSwitch = true): array
{
    foreach (array_values($statements) as $index => $sql)
    {
        $reason = g2ml_sqlStatefulReason($sql, $skipDatabaseSwitch);

        // Stop at the first statement that is stateful.
        if ($reason !== '')
        {
            return array('stateful' => true, 'reason' => $reason, 'index' => $index);
        }
    }

    return array('stateful' => false, 'reason' => '', 'index' => -1);
}

/**
 * The positions (below a given one) of the plain session settings, in order,
 * so a run that resumes on a new connection can run them again first. Only a
 * plain setting with a fixed value is returned (see g2ml_sqlPlainSessionSet());
 * anything else is never replayed. Runs nothing.
 *
 * @param  array<int, string> $statements The statements.
 * @param  int                $upTo       Only positions below this are looked at.
 * @return array<int, int>
 */
function g2ml_sqlSessionReplay(array $statements, int $upTo): array
{
    $statements = array_values($statements);
    $found      = array();
    $limit      = min($upTo, count($statements));

    // Collect the plain session settings among the statements before this point.
    for ($index = 0; $index < $limit; $index = $index + 1)
    {
        if (g2ml_sqlPlainSessionSet($statements[$index]) === true)
        {
            $found[] = $index;
        }
    }

    return $found;
}

/**
 * For every position in a list of statements, whether a run may stop there and
 * carry on later on a NEW connection. Position k means "statements 0 to k-1
 * have run, statement k is next". The answer comes from the simple sorting in
 * g2ml_sqlClassify(): in a stateless list every position is safe; in a stateful
 * list only the start (0) and the end are. Runs nothing.
 *
 * @param  array<int, string> $statements         The statements.
 * @param  bool               $skipDatabaseSwitch As for g2ml_sqlClassify().
 * @return array<int, bool> Keyed 0 to count($statements).
 */
function g2ml_sqlSafePoints(array $statements, bool $skipDatabaseSwitch = true): array
{
    $count    = count($statements);
    $stateful = g2ml_sqlClassify($statements, $skipDatabaseSwitch)['stateful'];
    $safe     = array();

    // Mark each position the run can carry on from; every position is safe when nothing is stateful, and otherwise only the start and the end.
    for ($position = 0; $position <= $count; $position = $position + 1)
    {
        if ($stateful === false || $position === 0 || $position === $count)
        {
            $safe[$position] = true;
        }
        else
        {
            $safe[$position] = false;
        }
    }

    return $safe;
}

/**
 * Run statements on a mysqli connection, one at a time, from a given position.
 *
 * Nothing is written to disk. The caller keeps the state. For a STATELESS list
 * the answer's 'nextIndex' is the number to pass as $startIndex next time, on
 * the same or on a NEW connection; after a failure it is the failed statement
 * itself, so asking again retries it. A STATEFUL list is never cut and runs
 * whole in this one call, and it is never resumed half-way: a $startIndex
 * other than 0 (or the end) is refused with a plain failure, and after a
 * stateful list fails 'nextIndex' is 0 (start it again from the beginning, on a
 * connection that has been reset or is new). Read the file header first.
 *
 * The connection's own error-reporting mode is saved, switched to "no
 * exceptions, no warnings" for the run (a warning can carry text from the
 * server) and put back before this function returns.
 *
 * Options (all optional):
 *   'maxStatements'      stop after running this many (0 = no limit). A
 *                        statement skipped by 'skipDatabaseSwitch' does not count.
 *                        IGNORED for a stateful list.
 *   'maxSeconds'         stop before starting a new statement once this many
 *                        seconds have passed since the call began (0 = no limit).
 *                        A statement already started always finishes, and at least one statement
 *                        is always run so a caller never makes no progress. A SOFT
 *                        limit: IGNORED for a stateful list, which always runs
 *                        to its end.
 *   'hardCap'            the most statements a STATEFUL list may have (default
 *                        200; the migration files are small). A longer stateful
 *                        list is refused with a plain failure and nothing is
 *                        run, because it cannot be cut. Has no effect on a
 *                        stateless list.
 *   'skipDatabaseSwitch' true (the default): CREATE DATABASE, CREATE SCHEMA and
 *                        USE are not run, because the caller connected to the
 *                        right database already. The old installer did the same.
 *   'stopOnError'        true (the default): stop at the first failure. Setting
 *                        false (carry on after a failure) is REFUSED, with an
 *                        InvalidArgumentException, unless 'seedsOnly' is also
 *                        true: migration and data-move files rely on stopping at
 *                        the first error.
 *   'seedsOnly'          true only for content where carrying on after a failure
 *                        is acceptable (wording rows, for example).
 *
 * The answer:
 *   'results'    one entry per statement handled in this call, each with
 *                'index' (position in the list, from 0), 'outcome' ("done",
 *                "skipped" or "failed"), 'kind' (for example "CREATE TABLE"),
 *                'error' (a plain sentence, "" unless failed), 'errorNumber'
 *                (0 unless failed). No statement text and no database
 *                message is ever included.
 *   'nextIndex'  where to start next time.
 *   'total'      how many statements the list has.
 *   'remaining'  how many are still to run from 'nextIndex'.
 *   'finished'   true when 'remaining' is 0 and nothing failed.
 *   'failed'     true when any statement in this call failed.
 *   'replayed'   how many session-setting statements were run again first.
 *   'stateful'   true when the list was sorted as stateful.
 *   'statefulReason'  a plain sentence naming why ('' when stateless).
 *   'resumeIsSafe'    true when 'nextIndex' is a position a new connection can
 *                     carry on from (always for a stateless list; only the
 *                     start and the end for a stateful one).
 *   'lastSafeIndex'   the largest safe position at or below 'nextIndex'. The
 *                     'done' results AFTER this position are NOT durable: a
 *                     stateful run that failed part-way can only be started
 *                     again from here, which is 0.
 *   'stoppedAtUnsafePoint'  always false (kept so existing callers still read
 *                     a value); a stateful list is not cut at all.
 *
 * @param  mysqli                       $db          An open connection to the right database.
 * @param  array<int, string>           $statements  The statements, from g2ml_sqlReadStatements().
 * @param  int                          $startIndex  The position to start from (0 = the beginning).
 * @param  array<string, mixed>         $options     See above.
 * @return array<string, mixed>
 * @throws InvalidArgumentException When 'stopOnError' is false without 'seedsOnly'.
 */
function g2ml_sqlRunStatements(mysqli $db, array $statements, int $startIndex = 0, array $options = array()): array
{
    if (isset($options['stopOnError']) && (bool) $options['stopOnError'] === false)
    {
        if (!isset($options['seedsOnly']) || (bool) $options['seedsOnly'] !== true)
        {
            throw new InvalidArgumentException('Carrying on after a failed statement is only allowed for seed content (pass seedsOnly). Migration and data-move files must stop at the first error.');
        }
    }

    // Save the connection's reporting mode and take the quiet one for the run.
    $driver     = new mysqli_driver();
    $savedMode  = $driver->report_mode;
    $driver->report_mode = MYSQLI_REPORT_OFF;

    // Switch the database driver's own errors off while the statements run, and put the old mode back at the end.
    try
    {
        return g2ml_sqlRunInner($db, $statements, $startIndex, $options);
    }
    finally
    {
        $driver->report_mode = $savedMode;
    }
}

/**
 * Run one statement and drain every result it leaves, so a CALL that returns
 * several result sets does not leave the connection out of step, and a CALL
 * that fails after its first result set is reported as the failure it is.
 *
 * @param  mysqli $db  The connection.
 * @param  string $sql The statement.
 * @return int    0 when the statement and everything it returned succeeded, else the error number (never 0 for a failure; an unexplained failure is -1).
 */
function g2ml_sqlRunOne(mysqli $db, string $sql): int
{
    try
    {
        $outcome = mysqli_query($db, $sql);

        // A failed query gives its error number.
        if ($outcome === false)
        {
            $number = mysqli_errno($db);

            // Say "unknown" (minus one) when the error number is zero.
            if ($number === 0)
            {
                return -1;
            }

            // Give back the error number.
            return $number;
        }

        // Free the result of a query that gave rows.
        if ($outcome instanceof mysqli_result)
        {
            mysqli_free_result($outcome);
        }

        // A CALL can return several result sets. Each one has to be taken and
        // released (mysqli_next_result only moves on to it), and an error in a
        // later one is the statement's error.
        while (mysqli_more_results($db))
        {
            if (mysqli_next_result($db) === false)
            {
                $number = mysqli_errno($db);

                // Say "unknown" (minus one) when the error number is zero.
                if ($number === 0)
                {
                    return -1;
                }

                // Give back the error number.
                return $number;
            }

            // Fetch the next result, if there is one.
            $more = mysqli_store_result($db);

            // Free the next result.
            if ($more instanceof mysqli_result)
            {
                mysqli_free_result($more);
            }
        }

        // An error that came with the last part of a CALL.
        if (mysqli_errno($db) !== 0)
        {
            return mysqli_errno($db);
        }
    }
    catch (mysqli_sql_exception $exception)
    {
        $number = (int) $exception->getCode();

        // An error that carries no number is reported as unknown (minus one).
        if ($number === 0)
        {
            return -1;
        }

        // Give back the error number.
        return $number;
    }
    catch (ValueError $exception)
    {
        return -1;
    }

    return 0;
}

/**
 * After a STATEFUL run failed part-way, make the connection safe to leave: end
 * any open transaction (ROLLBACK) and let go of any named locks the file took
 * (DO RELEASE_ALL_LOCKS()). Errors from these are ignored (an old server may
 * not have the lock function; there may be nothing to undo). Other state a file
 * built (session settings, @variables, prepared statements, temporary tables)
 * stays on the connection: the caller should close it or not reuse it.
 *
 * @param  mysqli $db The connection the run used.
 * @return void
 */
function g2ml_sqlAbandonConnectionState(mysqli $db): void
{
    g2ml_sqlRunOne($db, 'ROLLBACK'); // End any open transaction.
    g2ml_sqlRunOne($db, 'DO RELEASE_ALL_LOCKS()'); // Let go of named locks.
}

/**
 * The working part of g2ml_sqlRunStatements(), called with the reporting mode
 * already set. Do not call it directly.
 *
 * @param  mysqli               $db
 * @param  array<int, string>   $statements
 * @param  int                  $startIndex
 * @param  array<string, mixed> $options
 * @return array<string, mixed>
 */
function g2ml_sqlRunInner(mysqli $db, array $statements, int $startIndex, array $options): array
{
    $maxStatements = 0;
    $maxSeconds    = 0.0;
    $hardCap       = 200;
    $skipSwitch    = true;
    $stopOnError   = true;

    // Use the limit for the number of statements when one is given.
    if (isset($options['maxStatements']))
    {
        $maxStatements = (int) $options['maxStatements'];
    }

    // Use the limit for the time when one is given.
    if (isset($options['maxSeconds']))
    {
        $maxSeconds = (float) $options['maxSeconds'];
    }

    // Use the cap for a stateful list when one is given.
    if (isset($options['hardCap']))
    {
        $hardCap = (int) $options['hardCap'];
    }

    // Use the setting for skipping database switches when one is given.
    if (isset($options['skipDatabaseSwitch']))
    {
        $skipSwitch = (bool) $options['skipDatabaseSwitch'];
    }

    // Use the setting for stopping on an error when one is given.
    if (isset($options['stopOnError']))
    {
        $stopOnError = (bool) $options['stopOnError'];
    }

    // Count the statements and start at the position given.
    $statements = array_values($statements);
    $total      = count($statements);
    $index      = $startIndex;

    // A start position below zero is the start.
    if ($index < 0)
    {
        $index = 0;
    }

    // Find out whether the list is stateful.
    $classified = g2ml_sqlClassify($statements, $skipSwitch);
    $stateful   = $classified['stateful'];

    // A stateful list is never resumed half-way: a new connection has none of the state the first part built up (transactions, variables, locks), so carrying on would run the rest against the wrong state.
    if ($stateful === true && $index !== 0 && $index < $total)
    {
        return array(
            'results'              => array(array(
                'index'       => $index,
                'outcome'     => 'failed',
                'kind'        => '',
                'error'       => 'This file needs one connection from its start to its end, so it cannot be started part-way. Run it again from the beginning.',
                'errorNumber' => 0,
            )),
            'nextIndex'            => 0,
            'total'                => $total,
            'remaining'            => $total,
            'finished'             => false,
            'failed'               => true,
            'replayed'             => 0,
            'stateful'             => true,
            'statefulReason'       => $classified['reason'],
            'resumeIsSafe'         => true,
            'lastSafeIndex'        => 0,
            'stoppedAtUnsafePoint' => false,
        );
    }

    // A stateful list is never cut, so it must be short enough to run whole.
    if ($stateful === true && $total > $hardCap)
    {
        return array(
            'results'              => array(array(
                'index'       => $index,
                'outcome'     => 'failed',
                'kind'        => '',
                'error'       => 'This file has ' . $total . ' statements, more than the ' . $hardCap . ' that can be run in one request, and it cannot be cut because it needs one connection from start to end.',
                'errorNumber' => 0,
            )),
            'nextIndex'            => 0,
            'total'                => $total,
            'remaining'            => max(0, $total - $index),
            'finished'             => false,
            'failed'               => true,
            'replayed'             => 0,
            'stateful'             => true,
            'statefulReason'       => $classified['reason'],
            'resumeIsSafe'         => ($index === 0 || $index === $total),
            'lastSafeIndex'        => 0,
            'stoppedAtUnsafePoint' => false,
        );
    }

    // The positions a new connection can carry on from.
    $isSafe = function (int $position) use ($stateful, $total): bool
    {
        return ($stateful === false || $position === 0 || $position === $total);
    };

    // Start with no results and note the time.
    $results   = array();
    $ranCount  = 0;
    $failed    = false;
    $startedAt = microtime(true);
    $replayed  = 0;

    // A new connection has forgotten the plain session settings: run the ones
    // before the start position again, in order.
    if ($index > 0)
    {
        foreach (g2ml_sqlSessionReplay($statements, min($index, $total)) as $replayIndex)
        {
            $replayError = g2ml_sqlRunOne($db, $statements[$replayIndex]);

            // A failed replay of an earlier session setting stops the run before it resumes.
            if ($replayError !== 0)
            {
                if ($replayError < 0)
                {
                    $replayError = 0;
                }

                // Record the failed replay.
                $results[] = array(
                    'index'       => $replayIndex,
                    'outcome'     => 'failed',
                    'kind'        => g2ml_sqlStatementKind($statements[$replayIndex]),
                    'error'       => 'A session setting from earlier in the file could not be set again before resuming. ' . g2ml_sqlPlainError($replayError),
                    'errorNumber' => $replayError,
                );

                // Find the largest safe position at or below where the run stands.
                $lastSafe = 0;

                // The position the run stands at is itself safe.
                if ($isSafe($index) === true)
                {
                    $lastSafe = $index;
                }

                // Give back the answer with the failure.
                return array(
                    'results'              => $results,
                    'nextIndex'            => $index,
                    'total'                => $total,
                    'remaining'            => max(0, $total - $index),
                    'finished'             => false,
                    'failed'               => true,
                    'replayed'             => $replayed,
                    'stateful'             => $stateful,
                    'statefulReason'       => $classified['reason'],
                    'resumeIsSafe'         => $isSafe($index),
                    'lastSafeIndex'        => $lastSafe,
                    'stoppedAtUnsafePoint' => false,
                );
            }

            // Count this setting as replayed.
            $replayed = $replayed + 1;
        }
    }

    while ($index < $total)
    {
        // The limits only apply to a stateless list. A stateful one runs to its end.
        if ($stateful === false)
        {
            if ($maxStatements > 0 && $ranCount >= $maxStatements)
            {
                break;
            }

            // Stop when the time allowed is used up.
            if ($maxSeconds > 0.0 && $ranCount > 0 && (microtime(true) - $startedAt) >= $maxSeconds)
            {
                break;
            }
        }

        // Take the next statement and its kind.
        $sql  = $statements[$index];
        $kind = g2ml_sqlStatementKind($sql);

        // An empty statement is a failure.
        if (trim($sql) === '')
        {
            $failed    = true;
            $results[] = array('index' => $index, 'outcome' => 'failed', 'kind' => '', 'error' => 'The statement is empty, so there is nothing to run.', 'errorNumber' => 0);
            $ranCount  = $ranCount + 1;

            // Stop on the empty statement, if the options say so.
            if ($stopOnError === true)
            {
                break;
            }

            // Go on to the next statement.
            $index = $index + 1;
            continue;
        }

        // A statement that switches database is skipped.
        if ($skipSwitch === true && ($kind === 'USE' || $kind === 'CREATE DATABASE' || $kind === 'CREATE SCHEMA'))
        {
            $results[] = array('index' => $index, 'outcome' => 'skipped', 'kind' => $kind, 'error' => '', 'errorNumber' => 0);
            $index     = $index + 1;
            continue;
        }

        // Run the statement.
        $errorNumber = g2ml_sqlRunOne($db, $sql);
        $ranCount    = $ranCount + 1;

        // A statement that ran without error is done.
        if ($errorNumber === 0)
        {
            $results[] = array('index' => $index, 'outcome' => 'done', 'kind' => $kind, 'error' => '', 'errorNumber' => 0);
            $index     = $index + 1;
            continue;
        }

        // An unknown error is recorded as zero.
        if ($errorNumber < 0)
        {
            $errorNumber = 0;
        }

        // Record the failed statement and stop or go on.
        $failed    = true;
        $results[] = array(
            'index'       => $index,
            'outcome'     => 'failed',
            'kind'        => $kind,
            'error'       => g2ml_sqlPlainError($errorNumber),
            'errorNumber' => $errorNumber,
        );

        if ($stopOnError === true)
        {
            // Stay on the failed statement, so asking again retries it.
            break;
        }

        // Go on to the next statement.
        $index = $index + 1;
    }

    // A stateful run that failed leaves a connection that cannot be rebuilt: end any open transaction and let go of any named locks, and say the only safe place to start again is the beginning.
    if ($stateful === true && $failed === true)
    {
        g2ml_sqlAbandonConnectionState($db);
        $index = 0;
    }

    // Count what is left.
    $remaining = $total - $index;

    // Never report a negative number left.
    if ($remaining < 0)
    {
        $remaining = 0;
    }

    // The largest safe position at or below where the run ended.
    $lastSafe = 0;

    // Note the position the run can carry on from.
    if ($isSafe($index) === true)
    {
        $lastSafe = $index;
    }

    return array(
        'results'              => $results,
        'nextIndex'            => $index,
        'total'                => $total,
        'remaining'            => $remaining,
        'finished'             => ($remaining === 0 && $failed === false),
        'failed'               => $failed,
        'replayed'             => $replayed,
        'stateful'             => $stateful,
        'statefulReason'       => $classified['reason'],
        'resumeIsSafe'         => $isSafe($index),
        'lastSafeIndex'        => $lastSafe,
        'stoppedAtUnsafePoint' => false,
    );
}

// ============================================================================
// 3. THE SAFETY SCAN (advisory: see the file header)
// ============================================================================

/**
 * Return the statement text with every quoted piece emptied and every ordinary
 * comment removed, so a word inside a string, an identifier or a comment cannot
 * be mistaken for SQL. Quoted pieces become '' , "" or `` with a space each
 * side (so UPDATE`t`SET reads as UPDATE `` SET). Two dashes count as a comment
 * only where the reader counts them (white space or the end after them).
 * Executable comments are read INSIDE (the reader keeps them, the server runs
 * them) unless $readExecutable is false, which gives the reading of a server
 * too old to run them. White space is collapsed to single spaces and the text
 * is upper-cased. Used by the scan.
 *
 * @param  string $sql            One statement.
 * @param  bool   $readExecutable Read inside executable comments (the default).
 * @return string
 */
function g2ml_sqlMaskLiterals(string $sql, bool $readExecutable = true): string
{
    $length   = strlen($sql);
    $position = 0;
    $masked   = '';
    $stops    = "'\"`#-/";

    while ($position < $length)
    {
        // Copy the plain run up to the next character that needs a look.
        $run = strcspn($sql, $stops, $position);

        // Copy the plain run up to the next character that needs a look.
        if ($run > 0)
        {
            $masked   .= substr($sql, $position, $run);
            $position += $run;
            continue;
        }

        // Look at the character found.
        $char = $sql[$position];

        // A quote is masked whole.
        if ($char === "'" || $char === '"' || $char === '`')
        {
            $end = g2ml_sqlFindQuoteEnd($sql, $position, $length);

            // An unfinished quote runs to the end of the text.
            if ($end === -1)
            {
                $end = $length;
            }

            // Keep a marker so the shape stays, but none of the content.
            $masked   .= ' ' . $char . $char . ' ';
            $position  = $end;
            continue;
        }

        // A comment that runs to the end of the line is dropped.
        if ($char === '#' || ($char === '-' && g2ml_sqlIsDashComment($sql, $position, $length)))
        {
            $newline = strpos($sql, "\n", $position);

            // Stop when there is no end of the line.
            if ($newline === false)
            {
                break;
            }

            // Go on at the end of the line.
            $position = $newline;
            continue;
        }

        // A block comment is dropped, or kept when the server would run it.
        if ($char === '/' && $position + 1 < $length && $sql[$position + 1] === '*')
        {
            $close = strpos($sql, '*/', $position + 2);

            // Stop when the block comment is unfinished.
            if ($close === false)
            {
                break;
            }

            // Find out whether the comment is one the server runs.
            $prefix = g2ml_sqlKeptCommentPrefix($sql, $position, $length);

            if ($prefix > 0 && $readExecutable === true)
            {
                // An executable comment is real SQL. Keep its inside (without
                // the opening version digits) so it is scanned like the rest.
                $inside = substr($sql, $position + 2 + $prefix, $close - $position - 2 - $prefix);

                // Remove the version digits from the comment's inside, except for a hint.
                if ($sql[$position + 2] !== '+')
                {
                    $inside = preg_replace('/^\d*/', '', $inside);

                    // Use an empty text when the digits could not be removed.
                    if ($inside === null)
                    {
                        $inside = '';
                    }
                }

                // Add the inside of the comment, masked the same way.
                $masked .= ' ' . g2ml_sqlMaskLiterals($inside, true) . ' ';
            }
            else
            {
                $masked .= ' ';
            }

            // Go on after the comment.
            $position = $close + 2;
            continue;
        }

        // A dash or a slash that starts no comment.
        $masked   .= $char;
        $position += 1;
    }

    // Make every run of blanks a single space.
    $collapsed = preg_replace('/\s+/', ' ', $masked);

    // Keep the text as it is when that could not be done.
    if ($collapsed === null)
    {
        $collapsed = $masked;
    }

    return strtoupper(trim($collapsed));
}

/**
 * Keep only the part of a masked statement that is outside every bracket, so a
 * WHERE inside a sub-query is not counted as the statement's own.
 *
 * @param  string $masked The masked text from g2ml_sqlMaskLiterals().
 * @return string
 */
function g2ml_sqlOutsideBrackets(string $masked): string
{
    $length   = strlen($masked);
    $depth    = 0;
    $out      = '';
    $position = 0;

    // Go through the text, keeping only what is outside brackets.
    while ($position < $length)
    {
        $run = strcspn($masked, '()', $position);

        // Copy the plain run up to the next bracket, when outside brackets.
        if ($run > 0)
        {
            if ($depth === 0)
            {
                $out .= substr($masked, $position, $run);
            }

            // Go on after the run.
            $position += $run;
            continue;
        }

        // An opening bracket goes one level deeper; a closing one goes one level up.
        if ($masked[$position] === '(')
        {
            if ($depth === 0)
            {
                $out .= '(';
            }

            // Count the new level.
            $depth = $depth + 1;
        }
        else
        {
            if ($depth > 0)
            {
                $depth = $depth - 1;
            }

            // Keep the closing bracket when back outside brackets.
            if ($depth === 0)
            {
                $out .= ')';
            }
        }

        // Go on to the next character.
        $position += 1;
    }

    return $out;
}

/**
 * For a masked statement that starts with WITH (a common table expression),
 * return the statement that follows the list of expressions, so a DELETE or an
 * UPDATE behind a WITH is still looked at. Returns "" when none is found.
 *
 * @param  string $masked The masked text.
 * @return string
 */
function g2ml_sqlSkipWith(string $masked): string
{
    $length   = strlen($masked);
    $depth    = 0;
    $position = 4;

    // Look for the word that starts the main statement, outside brackets.
    while ($position < $length)
    {
        $char = $masked[$position];

        // Count the bracket level.
        if ($char === '(')
        {
            $depth = $depth + 1;
        }
        elseif ($char === ')')
        {
            if ($depth > 0)
            {
                $depth = $depth - 1;
            }
        }
        elseif ($depth === 0 && ctype_alpha($char) && !ctype_alnum($masked[$position - 1]) && $masked[$position - 1] !== '_')
        {
            if (preg_match('/\G(?:DELETE|UPDATE|INSERT|REPLACE|SELECT)\b/', $masked, $found, 0, $position) === 1)
            {
                return substr($masked, $position);
            }
        }

        // Go on to the next character.
        $position = $position + 1;
    }

    return '';
}

/**
 * Take off the front of a masked statement that does not change what it does:
 * SET STATEMENT ... FOR (MariaDB), ANALYZE or EXPLAIN ANALYZE in front of a
 * statement that really runs, and WITH ... (common table expressions).
 *
 * @param  string $masked The masked text.
 * @return string
 */
function g2ml_sqlStripPrefixes(string $masked): string
{
    for ($round = 0; $round < 5; $round = $round + 1)
    {
        if (preg_match('/^SET\s+STATEMENT\b/', $masked) === 1)
        {
            $at = strpos($masked, ' FOR ');

            // A statement with no FOR to follow is given back as it is.
            if ($at === false)
            {
                return $masked;
            }

            // Skip over the prefix and look again.
            $masked = ltrim(substr($masked, $at + 5));
            continue;
        }

        // Skip an ANALYZE or EXPLAIN ANALYZE prefix and look again.
        if (preg_match('/^(?:EXPLAIN\s+)?ANALYZE\s+(?:FORMAT\s*=\s*\w+\s+)?(?=(?:DELETE|UPDATE|INSERT|REPLACE|WITH|SELECT)\b)/', $masked, $found) === 1)
        {
            $masked = substr($masked, strlen($found[0]));
            continue;
        }

        // Skip over a WITH clause to the main statement.
        if (preg_match('/^WITH\b/', $masked) === 1)
        {
            $main = g2ml_sqlSkipWith($masked);

            // A WITH clause whose main statement was not found is given back as it is.
            if ($main === '')
            {
                return $masked;
            }

            // Look again at the main statement.
            $masked = $main;
            continue;
        }

        // No prefix is left, so give back the statement.
        return $masked;
    }

    return $masked;
}

/**
 * The kinds of dangerous statement the scan can report that are decided by one
 * pattern, and the plain sentence for each. The patterns start with the words
 * of the statement itself (they are anchored for a top-level statement and
 * searched anywhere inside a routine body). The kinds decided another way are
 * listed by g2ml_sqlScanKinds().
 *
 * @return array<string, array{0: string, 1: string}> kind => [pattern, sentence]
 */
function g2ml_sqlScanRules(): array
{
    return array(
        'drop_database'       => array('DROP\s+(?:DATABASE|SCHEMA)\b', 'Removes a whole database.'),
        'drop_table'          => array('(?:DROP\s+(?:TEMPORARY\s+)?TABLES?\b|CREATE\s+OR\s+REPLACE\s+(?:TEMPORARY\s+)?TABLE\b)', 'Removes one or more tables and everything in them (or replaces a table).'),
        'truncate'            => array('TRUNCATE\s+(?:TABLE\s+)?[`\w]', 'Empties a table.'),
        'grant'               => array('GRANT\s', 'Gives a database user new rights.'),
        'revoke'              => array('REVOKE\s', 'Takes rights away from a database user.'),
        'create_user'         => array('CREATE\s+(?:OR\s+REPLACE\s+)?USER\b', 'Creates a database user.'),
        'drop_user'           => array('DROP\s+USER\b', 'Removes a database user.'),
        'alter_user'          => array('ALTER\s+USER\b', 'Changes a database user.'),
        'rename_user'         => array('RENAME\s+USER\b', 'Renames a database user.'),
        'set_password'        => array('SET\s+PASSWORD\b', 'Sets a database user\'s password.'),
        'create_role'         => array('CREATE\s+(?:OR\s+REPLACE\s+)?ROLE\b', 'Creates a database role.'),
        'drop_role'           => array('DROP\s+ROLE\b', 'Removes a database role.'),
        'set_default_role'    => array('SET\s+DEFAULT\s+ROLE\b', 'Changes a database user\'s default role.'),
        'install_plugin'      => array('(?:INSTALL|UNINSTALL)\s+(?:PLUGIN|COMPONENT|SONAME)\b', 'Installs or removes a server plugin or component.'),
        'set_global'          => array('SET\s+(?:GLOBAL|PERSIST(?:_ONLY)?)\b', 'Changes a server-wide setting.'),
        'create_server'       => array('(?:CREATE\s+(?:OR\s+REPLACE\s+)?|ALTER\s+|DROP\s+)SERVER\b', 'Creates, changes or removes a federated server definition.'),
        'drop_view'           => array('DROP\s+VIEW\b', 'Removes a view.'),
        'drop_sequence'       => array('DROP\s+SEQUENCE\b', 'Removes a sequence.'),
        'drop_tablespace'     => array('DROP\s+(?:UNDO\s+)?TABLESPACE\b', 'Removes a tablespace.'),
        'rename_table'        => array('RENAME\s+TABLES?\b', 'Renames a table, so code that uses the old name breaks.'),
        'replace'             => array('REPLACE\s+(?:(?:LOW_PRIORITY|DELAYED)\s+)?(?:INTO\b|[`\w])', 'REPLACE deletes an existing row with the same key and puts a new one in its place.'),
        'drop_procedure'      => array('DROP\s+PROCEDURE\b', 'Removes a stored procedure.'),
        'drop_function'       => array('DROP\s+FUNCTION\b', 'Removes a stored function.'),
        'drop_trigger'        => array('DROP\s+TRIGGER\b', 'Removes a trigger.'),
        'drop_event'          => array('DROP\s+EVENT\b', 'Removes a scheduled event.'),
        'dynamic_sql'         => array('(?:PREPARE\s+[`\w]+\s+FROM\b|EXECUTE\s+IMMEDIATE\b)', 'Builds a statement as text and runs it, so what it does cannot be read from the file.'),
        'load_data'           => array('LOAD\s+(?:DATA|XML)\b', 'Reads rows from a file.'),
    );
}

/**
 * Every kind name the scan can report, in one list (for the manifest builder
 * and for tests). g2ml_sqlScanRules() holds the ones decided by one pattern;
 * the rest are decided by a closer look: delete_without_where,
 * update_without_where, file_access, select_into_outfile, alter_drop,
 * alter_engine, truncate_partition, discard_tablespace (all ALTER TABLE
 * clauses) and scan_failed.
 *
 * @return array<int, string>
 */
function g2ml_sqlScanKinds(): array
{
    return array_merge(
        array_keys(g2ml_sqlScanRules()),
        array('delete_without_where', 'update_without_where', 'file_access', 'select_into_outfile', 'alter_drop', 'alter_engine', 'truncate_partition', 'discard_tablespace', 'scan_failed')
    );
}

/**
 * The name part of a CREATE or DROP of a stored routine, trigger, event or
 * temporary table: an optional database name and a name, quoted or not.
 *
 * @return string
 */
function g2ml_sqlObjectNamePattern(): string
{
    return '(?:(?:`[^`]*`|\w+)\s*\.\s*)?(?:`([^`]+)`|(\w+))';
}

/**
 * Work out what a DROP statement removes, when it is a DROP IF EXISTS of a
 * stored routine, trigger, event or temporary table. Returns null for any
 * other statement.
 *
 * @param  string $sql One statement.
 * @return array{type: string, name: string, ifExists: bool}|null
 */
function g2ml_sqlDropTarget(string $sql): ?array
{
    $inline  = ltrim(g2ml_sqlReadAsServer(substr(ltrim($sql), 0, 2000)));
    $pattern = g2ml_sqlObjectNamePattern();

    // Read the name of a DROP of a routine, trigger or event.
    if (preg_match('/^DROP\s+(PROCEDURE|FUNCTION|TRIGGER|EVENT)\s+(IF\s+EXISTS\s+)?' . $pattern . '/i', $inline, $found) === 1)
    {
        $name = $found[3];

        // Use the name after the schema, when the name has two parts.
        if (isset($found[4]) && $found[4] !== '')
        {
            $name = $found[4];
        }

        // Give back the type, the name and whether IF EXISTS was given.
        return array('type' => strtoupper($found[1]), 'name' => strtolower($name), 'ifExists' => ($found[2] !== ''));
    }

    // Read the name of a DROP of a temporary table.
    if (preg_match('/^DROP\s+TEMPORARY\s+TABLE\s+(IF\s+EXISTS\s+)?' . $pattern . '/i', $inline, $found) === 1)
    {
        $name = $found[2];

        // Use the name after the schema, when the name has two parts.
        if (isset($found[3]) && $found[3] !== '')
        {
            $name = $found[3];
        }

        // Give back the type, the name and whether IF EXISTS was given.
        return array('type' => 'TEMPORARY', 'name' => strtolower($name), 'ifExists' => ($found[1] !== ''));
    }

    return null;
}

/**
 * The stored routines, triggers, events and temporary tables that a list of
 * statements creates, as "TYPE:name" keys (name in lower case).
 *
 * @param  array<int, string> $statements The statements.
 * @return array<string, bool>
 */
function g2ml_sqlCreatedObjects(array $statements): array
{
    $created = array();
    $pattern = g2ml_sqlObjectNamePattern();

    // Look at each statement to find what it creates.
    foreach ($statements as $sql)
    {
        $kind = g2ml_sqlStatementKind($sql);

        // A routine, trigger or event is noted by its type and its name.
        if ($kind === 'CREATE PROCEDURE' || $kind === 'CREATE FUNCTION' || $kind === 'CREATE TRIGGER' || $kind === 'CREATE EVENT')
        {
            $type   = substr($kind, 7);
            $inline = g2ml_sqlReadAsServer(substr(ltrim($sql), 0, 2000));

            // Read the name of the routine.
            if (preg_match('/\b' . $type . '\s+(?:IF\s+NOT\s+EXISTS\s+)?' . $pattern . '/i', $inline, $found) === 1)
            {
                $name = $found[1];

                // Use the name after the schema, when the name has two parts.
                if (isset($found[2]) && $found[2] !== '')
                {
                    $name = $found[2];
                }

                // Note what was created.
                $created[$type . ':' . strtolower($name)] = true;
            }
        }
        elseif ($kind === 'CREATE TEMPORARY TABLE')
        {
            $inline = g2ml_sqlReadAsServer(substr(ltrim($sql), 0, 2000));

            // Read the name of the temporary table.
            if (preg_match('/\bTEMPORARY\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?' . $pattern . '/i', $inline, $found) === 1)
            {
                $name = $found[1];

                // Use the name after the schema, when the name has two parts.
                if (isset($found[2]) && $found[2] !== '')
                {
                    $name = $found[2];
                }

                // Note what was created.
                $created['TEMPORARY:' . strtolower($name)] = true;
            }
        }
    }

    return $created;
}

/**
 * Look through a list of statements for dangerous kinds and say what was
 * found. Runs nothing and needs no database. It is an ADVISORY check on files
 * the project controls (see the file header for its limits).
 *
 * Each finding has 'index' (the statement's position, from 0), 'kind' (one of
 * the names in g2ml_sqlScanKinds()) and 'message' (a plain sentence that never
 * repeats any value). A statement gets each kind at most once. The kinds:
 *   drop_database        DROP DATABASE or DROP SCHEMA
 *   drop_table           DROP TABLE or DROP TABLES, CREATE OR REPLACE TABLE
 *   truncate             TRUNCATE
 *   delete_without_where DELETE with no WHERE of its own (a WHERE inside
 *                        brackets or a sub-query does not count)
 *   update_without_where UPDATE with no WHERE of its own (same rule)
 *   grant, revoke        GRANT, REVOKE
 *   file_access          LOAD_FILE(), or anything that reads a server file
 *   load_data            LOAD DATA or LOAD XML
 *   select_into_outfile  SELECT ... INTO OUTFILE or INTO DUMPFILE
 *   alter_drop           ALTER TABLE ... DROP column, index, key, foreign key,
 *                        primary key, partition or constraint; also DROP INDEX
 *   alter_engine         ALTER TABLE ... ENGINE
 *   truncate_partition   ALTER TABLE ... TRUNCATE PARTITION
 *   discard_tablespace   ALTER TABLE ... DISCARD TABLESPACE or PARTITION
 *   rename_table         RENAME TABLE, ALTER TABLE ... RENAME (TO or AS optional)
 *   create_user, drop_user, alter_user, rename_user, set_password,
 *   create_role, drop_role, set_default_role   changing users and roles
 *   install_plugin       INSTALL or UNINSTALL PLUGIN, COMPONENT, SONAME
 *   set_global           SET GLOBAL or PERSIST, or an @@GLOBAL variable
 *   create_server        CREATE, ALTER or DROP SERVER
 *   drop_view, drop_sequence, drop_tablespace
 *   replace              REPLACE INTO or a REPLACE statement
 *   drop_procedure, drop_function, drop_trigger, drop_event   (not reported for
 *                        a DROP ... IF EXISTS of something the same list
 *                        creates; the same for DROP TEMPORARY TABLE IF EXISTS)
 *   dynamic_sql          PREPARE ... FROM, EXECUTE IMMEDIATE
 *   scan_failed          the pattern engine gave up on the statement (it is too
 *                        complicated), so it must be checked by hand
 *
 * Reading is done the way the server reads. A statement with an executable
 * comment (a version-gated comment) is scanned BOTH with the comment's content
 * and without it, and flagged if either reading is dangerous. A WITH list,
 * SET STATEMENT ... FOR and ANALYZE or EXPLAIN ANALYZE in front of a statement
 * are looked past. Inside a CREATE or ALTER of a PROCEDURE, FUNCTION, TRIGGER
 * or EVENT the whole body is searched for every kind anywhere in it, piece by
 * piece between semicolons. Outside a body, a kind is reported when the
 * statement itself is of that kind. A word inside quoted text, a name in
 * backticks or a comment is not counted. The scan is deliberately cautious: it
 * may flag a statement that is in fact fine, and the person reading the result
 * decides.
 *
 * @param  array<int, string> $statements The statements to look at.
 * @return array<int, array{index: int, kind: string, message: string}>
 */
function g2ml_sqlSafetyScan(array $statements): array
{
    $findings   = array();
    $rules      = g2ml_sqlScanRules();
    $statements = array_values($statements);
    $created    = g2ml_sqlCreatedObjects($statements);

    // Look at each statement.
    foreach ($statements as $index => $sql)
    {
        $kind      = g2ml_sqlStatementKind($sql);
        $isRoutine = in_array($kind, array('CREATE PROCEDURE', 'CREATE FUNCTION', 'CREATE TRIGGER', 'CREATE EVENT', 'CREATE AGGREGATE', 'ALTER EVENT', 'ALTER PROCEDURE', 'ALTER FUNCTION'), true);

        // Read the statement as a server that runs its executable comments does.
        $readings = array(g2ml_sqlMaskLiterals($sql, true));

        // A version-gated comment is read both ways.
        if (strpos($sql, '/*!') !== false || strpos($sql, '/*M!') !== false)
        {
            $readings[] = g2ml_sqlMaskLiterals($sql, false);
        }

        // Collect the findings of this statement.
        $found      = array();
        $scanFailed = false;

        // A pattern test that says so when the pattern engine fails.
        $test = function (string $pattern, string $subject) use (&$scanFailed): bool
        {
            $result = preg_match($pattern, $subject);

            // A pattern that could not be run marks the scan as failed.
            if ($result === false)
            {
                $scanFailed = true;
                return false;
            }

            return ($result === 1);
        };

        // Look at each reading of the statement.
        foreach ($readings as $masked)
        {
            if ($masked === '')
            {
                continue;
            }

            // A top-level statement is checked as a whole and must BE the kind. A
            // routine body is split into its pieces, and each piece is searched
            // for the kind anywhere in it.
            $pieces = array($masked);
            $before = '^\s*';

            // A routine is looked at piece by piece; any other statement is looked at as a whole after its prefixes.
            if ($isRoutine === true)
            {
                $pieces = explode(';', $masked);
                $before = '(?<![\w`])';
            }
            else
            {
                $pieces = array(g2ml_sqlStripPrefixes($masked));
            }

            // Look at each piece.
            foreach ($pieces as $piece)
            {
                $piece = trim($piece);

                // Skip an empty piece.
                if ($piece === '')
                {
                    continue;
                }

                // Apply each rule that has not already matched.
                foreach ($rules as $ruleKind => $rule)
                {
                    if (!isset($found[$ruleKind]) && $test('/' . $before . '(?:' . $rule[0] . ')/', $piece))
                    {
                        $found[$ruleKind] = $rule[1];
                    }
                }

                // ALTER TABLE: what the clauses do. Each clause is its own short test,
                // so a very long ALTER TABLE is read in one pass for each.
                if ($test('/' . $before . 'ALTER\s+(?:IGNORE\s+)?TABLE\b/', $piece))
                {
                    if (!isset($found['alter_drop']) && $test('/\bDROP\s+(?!DEFAULT\b|VISIBLE\b|INVISIBLE\b)[`\w]/', $piece))
                    {
                        $found['alter_drop'] = 'Removes a column, index, key, partition or constraint.';
                    }

                    // A RENAME of a table.
                    if (!isset($found['rename_table']) && $test('/\bRENAME\s+(?!COLUMN\b|INDEX\b|KEY\b|CONSTRAINT\b)[`\w]/', $piece))
                    {
                        $found['rename_table'] = 'Renames a table, so code that uses the old name breaks.';
                    }

                    // A change of the storage engine.
                    if (!isset($found['alter_engine']) && $test('/\bENGINE\s*=?\s*[`\w]/', $piece))
                    {
                        $found['alter_engine'] = 'Rebuilds a table with another storage engine.';
                    }

                    // A TRUNCATE of a partition.
                    if (!isset($found['truncate_partition']) && $test('/\bTRUNCATE\s+PARTITION\b/', $piece))
                    {
                        $found['truncate_partition'] = 'Empties one or more partitions of a table.';
                    }

                    // A DISCARD of a partition or tablespace.
                    if (!isset($found['discard_tablespace']) && $test('/\bDISCARD\s+(?:PARTITION|TABLESPACE)\b/', $piece))
                    {
                        $found['discard_tablespace'] = 'Discards a table\'s data file.';
                    }
                }

                // A DROP INDEX is a removal.
                if (!isset($found['alter_drop']) && $test('/' . $before . 'DROP\s+INDEX\b/', $piece))
                {
                    $found['alter_drop'] = 'Removes a column, index, key, partition or constraint.';
                }

                // DELETE with no WHERE of its own.
                if (!isset($found['delete_without_where']) && $test('/' . $before . '(?<!ON )\bDELETE\b(?!\s+ON\b)/', $piece) && $test('/\bFROM\b/', $piece) && !$test('/\bWHERE\b/', g2ml_sqlOutsideBrackets($piece)))
                {
                    $found['delete_without_where'] = 'Deletes rows with no WHERE, so it may delete every row.';
                }

                // UPDATE with no WHERE of its own.
                if (!isset($found['update_without_where']) && $test('/' . $before . '(?<!KEY )(?<!FOR )(?<!ON )\bUPDATE\b(?!\s+ON\b)(?:\s++(?:LOW_PRIORITY|IGNORE))*+\s*+[`\w]/', $piece) && $test('/\bSET\b/', $piece) && !$test('/\bWHERE\b/', g2ml_sqlOutsideBrackets($piece)))
                {
                    $found['update_without_where'] = 'Changes rows with no WHERE, so it may change every row.';
                }

                // Reading and writing server files, and global variables, can hide anywhere in a statement.
                if (!isset($found['select_into_outfile']) && $test('/\bINTO\s+(?:OUTFILE|DUMPFILE)\b/', $piece))
                {
                    $found['select_into_outfile'] = 'Writes query results to a file on the database server.';
                }

                // A call of LOAD_FILE reads a file on the server.
                if (!isset($found['file_access']) && $test('/\bLOAD_FILE\s*\(/', $piece))
                {
                    $found['file_access'] = 'Reads a file on the database server.';
                }

                // A setting at the server level.
                if (!isset($found['set_global']) && $test('/@@(?:GLOBAL|PERSIST(?:_ONLY)?)\./', $piece))
                {
                    $found['set_global'] = 'Changes a server-wide setting.';
                }
            }
        }

        // A DROP IF EXISTS of something this same list creates is not news.
        $target = g2ml_sqlDropTarget($sql);

        // Leave out a DROP of something that this same list creates.
        if ($target !== null && $target['ifExists'] === true && isset($created[$target['type'] . ':' . $target['name']]))
        {
            $dropKinds = array('PROCEDURE' => 'drop_procedure', 'FUNCTION' => 'drop_function', 'TRIGGER' => 'drop_trigger', 'EVENT' => 'drop_event', 'TEMPORARY' => 'drop_table');
            unset($found[$dropKinds[$target['type']]]);
        }

        // Say so when the scan could not read the statement.
        if ($scanFailed === true)
        {
            $found['scan_failed'] = 'The scan could not read this statement, so it must be checked by hand.';
        }

        // Add each finding with the statement's position.
        foreach ($found as $foundKind => $message)
        {
            $findings[] = array('index' => $index, 'kind' => $foundKind, 'message' => $message);
        }
    }

    return $findings;
}
