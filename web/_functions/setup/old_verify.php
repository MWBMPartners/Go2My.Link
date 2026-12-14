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
 * Go2My.Link — The check after moving, in short pieces (#389)
 * ============================================================================
 *
 * WHY. web/_sql/verify_old_data_move.sql checks the whole old-data move in one
 * go. On a large history that takes minutes (16 seconds on 620,000 invented
 * rows, up to three minutes on the real export on MariaDB), and a web request
 * on shared hosting may be stopped after 30 seconds. So the setup wizard runs
 * the same file in pieces: the file is cut where a line starts
 * "-- @@piece NAME", and the history pieces are run on ranges of history
 * numbers. Each piece is a few seconds at most.
 *
 * HOW THE ANSWER STAYS THE SAME. The pieces are the file's own text. The
 * history pieces leave their counts in variables; this file adds up the
 * counts of every range and puts the totals back into the same variables
 * before it runs the last piece (overall), which works out the result. The
 * result is therefore worked out by the same text as when the file is run
 * whole by hand or from the command line. The tests compare the two ways on
 * planted faults of every kind the file finds.
 *
 * WHAT IS KEPT, AND WHERE. Every piece's answers (its counts and its lists)
 * are saved as soon as the piece has run, in a table of their own in the
 * TEMPORARY database (g2ml_verify_results), beside the copy of the old data
 * they describe. A request that is stopped part way loses at most the piece it
 * was running; the next press carries on. The lists stay there, so they can be
 * read again on every visit, until the import is finished or thrown away
 * (both empty the temporary database).
 *
 * ONE COPY. A check is a "run" with its own number. When it starts, it notes a
 * fingerprint of what it checks: the copier's progress table (which changes
 * whenever the copy changes) and the move's record tables. If the fingerprint
 * is different later, the run is thrown away and starts again, so a result is
 * never put together from pieces that looked at different data.
 *
 * Nothing here changes the site's records: it only reads them, and writes in
 * its own results table.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #389
 * ============================================================================
 */

// Direct access guard: compare the real resolved paths (#198).
$g2mlGuardScriptPath = ''; // No script path yet.

if (isset($_SERVER['SCRIPT_FILENAME']) && is_string($_SERVER['SCRIPT_FILENAME'])) // The server names the script being run.
{
    $g2mlGuardScriptPath = $_SERVER['SCRIPT_FILENAME']; // Its path.
}

// https://www.php.net/manual/en/function.realpath.php
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__)) // This file was asked for itself.
{
    header('Location: https://go2my.link'); // Send the visitor to the site.
    exit; // Run nothing.
}

unset($g2mlGuardScriptPath); // Not needed again.

if (!defined('G2ML_MOVE_FUNCTIONS_ONLY')) // The move program must not run itself.
{
    define('G2ML_MOVE_FUNCTIONS_ONLY', true); // Only its functions are wanted.
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'old_source_copy.php'; // Quoting and prepared statements on the new server.
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . '_sql' . DIRECTORY_SEPARATOR . 'move_old_data.php'; // Running SQL text and finding its lists.

// The table, in the temporary database, that keeps each piece's answers (named in old_source_copy.php, which owns the copy's tables).
const G2ML_OLD_VERIFY_TABLE = G2ML_OLD_COPY_RESULTS_TABLE;

// How many history numbers the first range of a run covers.
if (!defined('G2ML_OLD_VERIFY_FIRST_SIZE'))
{
    define('G2ML_OLD_VERIFY_FIRST_SIZE', 5000); // Small, so the first piece is quick on any server.
}

// How long one history piece should take; the next range is sized to match.
if (!defined('G2ML_OLD_VERIFY_TARGET_SECONDS'))
{
    define('G2ML_OLD_VERIFY_TARGET_SECONDS', 2.0); // Seconds.
}

// The smallest and largest range of history numbers.
const G2ML_OLD_VERIFY_MIN_SIZE = 100;
const G2ML_OLD_VERIFY_MAX_SIZE = 2000000;

// The pieces of the SQL file, in the order the file has them and the order they run.
const G2ML_OLD_VERIFY_FILE_PIECES = array('counts', 'lists', 'look', 'history_old', 'history_twice', 'history_new', 'overall');

// The order of the whole run: the file's pieces, with the wizard's own lists ("taken") before the overall line.
const G2ML_OLD_VERIFY_ORDER = array('counts', 'lists', 'look', 'history_old', 'history_twice', 'history_new', 'taken', 'overall');

// The variables each history piece leaves, which are added up over every range.
const G2ML_OLD_VERIFY_SUMS = array(
    'history_old'   => array('old_rows', 'old_recorded', 'recorded_past_purge'),
    'history_twice' => array('new_rows', 'new_distinct'),
    'history_new'   => array('matched', 'different', 'cleaned_erasure', 'cleaned_other', 'cleaned_by_clean_up', 'matched_past_purge', 'erased_address_rows'),
);

// The counts the file makes with IFNULL(SUM(...), 0), which the database keeps as DECIMAL; the others come from
// COUNT(*) and are whole-number (BIGINT) values. The totals are set back with the same type, because the last piece
// subtracts them and the engines turn a negative DECIMAL and a negative BIGINT into different unsigned numbers.
const G2ML_OLD_VERIFY_DECIMALS = array('old_recorded', 'different', 'cleaned_erasure', 'cleaned_other', 'cleaned_by_clean_up', 'matched_past_purge');

/**
 * An answer of this file.
 *
 * @param  bool                 $ok      Whether it worked.
 * @param  string               $message A plain sentence ('' when there is nothing to say).
 * @param  array<string, mixed> $more    Anything else to return.
 * @return array<string, mixed>
 */
function g2ml_oldVerifyAnswer(bool $ok, string $message, array $more = array()): array
{
    return array_merge(array('ok' => $ok, 'message' => $message), $more); // Together.
}

/**
 * Cut web/_sql/verify_old_data_move.sql into its setup and its pieces.
 *
 * @param  string $sqlDir     The web/_sql folder.
 * @param  string $oldDatabase The database holding the old tables (the temporary copy), already a plain name.
 * @return array{ok: bool, message: string, setup: string, pieces: array<string, string>}
 */
function g2ml_oldVerifyReadPieces(string $sqlDir, string $oldDatabase): array
{
    $failure = g2ml_oldVerifyAnswer(false, 'The check of the result could not be read from web/_sql/verify_old_data_move.sql.', array('setup' => '', 'pieces' => array())); // Until it is read.
    $text    = @file_get_contents($sqlDir . DIRECTORY_SEPARATOR . 'verify_old_data_move.sql'); // The file (a missing file is reported below, not as a warning).

    if (!is_string($text)) // Not there or not readable.
    {
        return $failure; // Said.
    }

    $text  = g2ml_move_fill_names($text, $oldDatabase); // The real name of the copy in place of the name in the file.
    $parts = preg_split('/^-- @@piece ([a-z_]+)[ \t]*\r?$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE); // Setup, then name and text, name and text...

    if (!is_array($parts) || count($parts) !== 1 + 2 * count(G2ML_OLD_VERIFY_FILE_PIECES)) // Not the pieces this file knows.
    {
        return $failure; // Said.
    }

    $pieces = array(); // Name => text.

    for ($index = 1; $index < count($parts); $index = $index + 2) // Each name and its text.
    {
        $pieces[$parts[$index]] = $parts[$index + 1]; // Kept.
    }

    if (array_keys($pieces) !== G2ML_OLD_VERIFY_FILE_PIECES) // Other names, or another order.
    {
        return $failure; // Said.
    }

    return g2ml_oldVerifyAnswer(true, '', array('setup' => $parts[0], 'pieces' => $pieces)); // Ready.
}

/**
 * The results table's name, quoted, in the temporary database.
 *
 * @param  string $tempDb Already a plain name.
 * @return string
 */
function g2ml_oldVerifyTableSql(string $tempDb): string
{
    return g2ml_oldCopyQuoteDatabase($tempDb) . '.' . g2ml_oldCopyQuote(G2ML_OLD_VERIFY_TABLE); // `temp`.`g2ml_verify_results`.
}

/**
 * Make the results table if it is not there.
 *
 * @param  mysqli $site   A connection to the new server.
 * @param  string $tempDb The temporary database.
 * @return array{ok: bool, message: string}
 */
function g2ml_oldVerifyMakeTable(mysqli $site, string $tempDb): array
{
    $sql = 'CREATE TABLE IF NOT EXISTS ' . g2ml_oldVerifyTableSql($tempDb) . " (\n" // One row per piece of a run.
        . "    `runID`      char(32)       NOT NULL,\n"   // The run it belongs to.
        . "    `pieceKind`  varchar(20)    NOT NULL,\n"   // Which piece ('plan' for the run's own facts).
        . "    `rangeFrom`  decimal(20, 0) NOT NULL,\n"   // The first history number of its range (0 when it has none).
        . "    `rangeTo`    decimal(20, 0) NOT NULL,\n"   // The last history number of its range.
        . "    `seconds`    decimal(10, 3) NOT NULL,\n"   // How long it took.
        . "    `nextSize`   bigint         NOT NULL,\n"   // The size of the next range.
        . "    `sums`       mediumtext     NOT NULL,\n"   // Its counts (JSON).
        . "    `resultSets` longtext       NOT NULL,\n"   // Its lists (JSON).
        . "    `savedAt`    datetime       NOT NULL,\n"   // When (UTC).
        . "    PRIMARY KEY (`runID`, `pieceKind`, `rangeFrom`)\n" // Saving a piece twice replaces it.
        . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin'; // Exact text.
    $done = g2ml_oldCopyNewQuery($site, $sql); // Made.

    if ($done['ok'] !== true) // Refused.
    {
        return g2ml_oldVerifyAnswer(false, g2ml_oldCopyErrorSentence($done['errno']) . '.'); // Why.
    }

    return g2ml_oldVerifyAnswer(true, ''); // Ready.
}

/**
 * The first and last history numbers of a table (null when it is empty).
 *
 * @param  mysqli $site
 * @param  string $tableSql The table, quoted.
 * @return array{ok: bool, message: string, min: int|null, max: int|null}
 */
function g2ml_oldVerifyBounds(mysqli $site, string $tableSql): array
{
    $read = g2ml_oldCopyNewQuery($site, 'SELECT CAST(MIN(`logUID`) AS CHAR) AS `low`, CAST(MAX(`logUID`) AS CHAR) AS `high` FROM ' . $tableSql); // From the key, quickly.

    if ($read['ok'] !== true || count($read['rows']) !== 1) // Could not be read.
    {
        return g2ml_oldVerifyAnswer(false, g2ml_oldCopyErrorSentence($read['errno']) . '.', array('min' => null, 'max' => null)); // Why.
    }

    $low  = $read['rows'][0]['low']; // The first number.
    $high = $read['rows'][0]['high']; // The last.

    if ($low === null || $high === null) // An empty table.
    {
        return g2ml_oldVerifyAnswer(true, '', array('min' => null, 'max' => null)); // No range.
    }

    if (!g2ml_oldVerifyWholeNumber((string) $low) || !g2ml_oldVerifyWholeNumber((string) $high)) // Not numbers PHP can hold.
    {
        return g2ml_oldVerifyAnswer(false, 'The history numbers are too large to check in pieces.', array('min' => null, 'max' => null)); // Why.
    }

    return g2ml_oldVerifyAnswer(true, '', array('min' => (int) $low, 'max' => (int) $high)); // The range.
}

/**
 * Whether a text is a whole number that fits PHP's integer, exactly.
 *
 * @param  string $text
 * @return bool
 */
function g2ml_oldVerifyWholeNumber(string $text): bool
{
    if (preg_match('/^-?[0-9]{1,19}$/', $text) !== 1) // Not digits.
    {
        return false; // No.
    }

    return ((string) (int) $text === $text); // Unchanged by the conversion, so it fits.
}

/**
 * A fingerprint of what the check reads: the copier's progress (any change to
 * the copy changes it) and the move's record tables. Cheap to work out.
 *
 * @param  mysqli $site   Connected to the site's database.
 * @param  string $tempDb The temporary database.
 * @return array{ok: bool, message: string, value: string}
 */
function g2ml_oldVerifyFingerprint(mysqli $site, string $tempDb): array
{
    $parts = array(); // What goes into it.
    $found = g2ml_oldCopyNewQuery($site, 'SELECT COUNT(*) AS `found` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = ? AND `TABLE_NAME` = ?', array($tempDb, G2ML_OLD_COPY_STATE_TABLE)); // Is there a copier's progress table?

    if ($found['ok'] !== true) // Could not be asked.
    {
        return g2ml_oldVerifyAnswer(false, g2ml_oldCopyErrorSentence($found['errno']) . '.', array('value' => '')); // Why.
    }

    if ((int) $found['rows'][0]['found'] > 0) // A copy made by the copier.
    {
        $states = g2ml_oldCopyNewQuery($site, 'SELECT `tableName`, `phase`, `rowsCopied`, `lastKey`, `changedKey`, `sourceRows`, `takenAt`, `changedSince`, `finishedAt`, `passNumber` FROM '
            . g2ml_oldCopyQuoteDatabase($tempDb) . '.' . g2ml_oldCopyQuote(G2ML_OLD_COPY_STATE_TABLE) . ' ORDER BY `tableName`'); // Its progress, every table.

        if ($states['ok'] !== true) // Could not be read.
        {
            return g2ml_oldVerifyAnswer(false, g2ml_oldCopyErrorSentence($states['errno']) . '.', array('value' => '')); // Why.
        }

        $parts[] = $states['rows']; // Kept.
    }

    // The move's record of what it brought across and what it left behind.
    $map = g2ml_oldCopyNewQuery($site, 'SELECT COUNT(*) AS `rowsFound`, CAST(MAX(`movedAt`) AS CHAR) AS `latest` FROM `tblLegacyImportMap`');
    $skipped = g2ml_oldCopyNewQuery($site, 'SELECT COUNT(*) AS `rowsFound`, CAST(MAX(`skippedUID`) AS CHAR) AS `highest`, CAST(MAX(`checkedAt`) AS CHAR) AS `latest` FROM `tblLegacyImportSkipped`');

    if ($map['ok'] !== true || $skipped['ok'] !== true) // Could not be read.
    {
        return g2ml_oldVerifyAnswer(false, 'The record of what the move brought across could not be read.', array('value' => '')); // Why.
    }

    $parts[] = $map['rows']; // Kept.
    $parts[] = $skipped['rows']; // Kept.

    return g2ml_oldVerifyAnswer(true, '', array('value' => sha1((string) json_encode($parts)))); // The fingerprint.
}

/**
 * Start a new run of the check: forget any earlier run's answers, note the
 * history ranges and the fingerprint.
 *
 * @param  mysqli $site   Connected to the site's database.
 * @param  string $sqlDir The web/_sql folder.
 * @param  string $tempDb The temporary database (holds the old tables and the answers).
 * @return array{ok: bool, message: string, runID: string}
 */
function g2ml_oldVerifyStart(mysqli $site, string $sqlDir, string $tempDb): array
{
    $failure = array('runID' => ''); // Added to a refusal.

    if (!g2ml_move_valid_name($tempDb)) // Never an odd name in SQL.
    {
        return g2ml_oldVerifyAnswer(false, 'The temporary database name is not a plain name.', $failure); // Said.
    }

    $file = g2ml_oldVerifyReadPieces($sqlDir, $tempDb); // The file can be cut as expected.

    if ($file['ok'] !== true) // It cannot.
    {
        return g2ml_oldVerifyAnswer(false, $file['message'], $failure); // Said.
    }

    $made = g2ml_oldVerifyMakeTable($site, $tempDb); // Somewhere to keep the answers.

    if ($made['ok'] !== true) // Not made.
    {
        return g2ml_oldVerifyAnswer(false, $made['message'], $failure); // Why.
    }

    $old = g2ml_oldVerifyBounds($site, g2ml_oldCopyQuoteDatabase($tempDb) . '.`tblActivityLog`'); // The old history's numbers.
    $new = g2ml_oldVerifyBounds($site, '`tblActivityLog`'); // This site's history numbers.

    if ($old['ok'] !== true || $new['ok'] !== true) // Not read.
    {
        return g2ml_oldVerifyAnswer(false, 'The history could not be read: ' . $old['message'] . ' ' . $new['message'], $failure); // Why.
    }

    $print = g2ml_oldVerifyFingerprint($site, $tempDb); // What the run checks, as it is now.

    if ($print['ok'] !== true) // Not read.
    {
        return g2ml_oldVerifyAnswer(false, $print['message'], $failure); // Why.
    }

    $cleared = g2ml_oldCopyNewQuery($site, 'DELETE FROM ' . g2ml_oldVerifyTableSql($tempDb)); // Only one run is kept.

    if ($cleared['ok'] !== true) // Refused.
    {
        return g2ml_oldVerifyAnswer(false, g2ml_oldCopyErrorSentence($cleared['errno']) . '.', $failure); // Why.
    }

    $runID = bin2hex(random_bytes(16)); // The run's own number.
    $plan  = array( // The run's facts.
        'fingerprint' => $print['value'],
        'oldMin'      => $old['min'],
        'oldMax'      => $old['max'],
        'newMin'      => $new['min'],
        'newMax'      => $new['max'],
        'startedAt'   => gmdate('Y-m-d H:i:s'),
    );
    $saved = g2ml_oldVerifySavePiece($site, $tempDb, $runID, 'plan', 0, 0, 0.0, 0, $plan, array()); // Kept.

    if ($saved['ok'] !== true) // Not kept.
    {
        return g2ml_oldVerifyAnswer(false, $saved['message'], $failure); // Why.
    }

    return g2ml_oldVerifyAnswer(true, '', array('runID' => $runID)); // Started.
}

/**
 * Save one piece's answers (replacing it if it was saved before).
 *
 * @param  mysqli                $site
 * @param  string                $tempDb
 * @param  string                $runID
 * @param  string                $kind       The piece.
 * @param  int                   $from       Its first history number (0 when none).
 * @param  int                   $to         Its last history number.
 * @param  float                 $seconds    How long it took.
 * @param  int                   $nextSize   The size of the next range.
 * @param  array<string, mixed>  $sums       Its counts.
 * @param  array<int, mixed>     $resultSets Its lists.
 * @return array{ok: bool, message: string}
 */
function g2ml_oldVerifySavePiece(mysqli $site, string $tempDb, string $runID, string $kind, int $from, int $to, float $seconds, int $nextSize, array $sums, array $resultSets): array
{
    $sumsText = json_encode($sums, JSON_INVALID_UTF8_SUBSTITUTE); // As text.
    $setsText = json_encode($resultSets, JSON_INVALID_UTF8_SUBSTITUTE); // As text.

    if (!is_string($sumsText) || !is_string($setsText)) // Could not be written as text.
    {
        return g2ml_oldVerifyAnswer(false, 'The answers of the check could not be kept.'); // Said.
    }

    $sql  = 'REPLACE INTO ' . g2ml_oldVerifyTableSql($tempDb) . ' (`runID`, `pieceKind`, `rangeFrom`, `rangeTo`, `seconds`, `nextSize`, `sums`, `resultSets`, `savedAt`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())'; // One row.
    $done = g2ml_oldCopyNewQuery($site, $sql, array($runID, $kind, (string) $from, (string) $to, sprintf('%.3F', $seconds), (string) $nextSize, $sumsText, $setsText)); // Values as data.

    if ($done['ok'] !== true) // Refused.
    {
        return g2ml_oldVerifyAnswer(false, g2ml_oldCopyErrorSentence($done['errno']) . '.'); // Why.
    }

    return g2ml_oldVerifyAnswer(true, ''); // Kept.
}

/**
 * Read a run: its facts and every piece saved so far.
 *
 * @param  mysqli $site
 * @param  string $tempDb
 * @param  string $runID
 * @return array{ok: bool, message: string, plan: array<string, mixed>, pieces: array<int, array<string, mixed>>}
 */
function g2ml_oldVerifyLoad(mysqli $site, string $tempDb, string $runID): array
{
    $failure = array('plan' => array(), 'pieces' => array()); // Added to a refusal.

    if (!g2ml_move_valid_name($tempDb) || preg_match('/^[0-9a-f]{32}$/', $runID) !== 1) // Odd names are never used.
    {
        return g2ml_oldVerifyAnswer(false, 'There is no check of the result to carry on.', $failure); // Said.
    }

    $read = g2ml_oldCopyNewQuery($site, 'SELECT `pieceKind`, CAST(`rangeFrom` AS CHAR) AS `rangeFrom`, CAST(`rangeTo` AS CHAR) AS `rangeTo`, CAST(`seconds` AS CHAR) AS `seconds`, `nextSize`, `sums`, `resultSets` FROM '
        . g2ml_oldVerifyTableSql($tempDb) . ' WHERE `runID` = ? ORDER BY `pieceKind`, `rangeFrom`', array($runID)); // Every piece of the run.

    if ($read['ok'] !== true) // Not read (the table may be gone).
    {
        return g2ml_oldVerifyAnswer(false, 'The answers of the check could not be read. ' . g2ml_oldCopyErrorSentence($read['errno']) . '.', $failure); // Why.
    }

    $plan   = null; // The run's facts.
    $pieces = array(); // Its pieces.

    foreach ($read['rows'] as $row) // Each.
    {
        $sums = json_decode((string) $row['sums'], true); // Its counts.
        $sets = json_decode((string) $row['resultSets'], true); // Its lists.

        if (!is_array($sums) || !is_array($sets)) // Damaged.
        {
            return g2ml_oldVerifyAnswer(false, 'The answers of the check are damaged. Run the check again.', $failure); // Said.
        }

        if ($row['pieceKind'] === 'plan') // The run's facts.
        {
            $plan = $sums; // Kept.
            continue;
        }

        $pieces[] = array( // One piece.
            'kind'       => (string) $row['pieceKind'],
            'from'       => (int) $row['rangeFrom'],
            'to'         => (int) $row['rangeTo'],
            'seconds'    => (float) $row['seconds'],
            'nextSize'   => (int) $row['nextSize'],
            'sums'       => $sums,
            'resultSets' => $sets,
        );
    }

    if (!is_array($plan) || !isset($plan['fingerprint'])) // Not a run (or another run replaced it).
    {
        return g2ml_oldVerifyAnswer(false, 'There is no check of the result to carry on.', $failure); // Said.
    }

    return g2ml_oldVerifyAnswer(true, '', array('plan' => $plan, 'pieces' => $pieces)); // The run.
}

/**
 * The pieces of one kind, in range order.
 *
 * @param  array<int, array<string, mixed>> $pieces
 * @param  string                           $kind
 * @return array<int, array<string, mixed>>
 */
function g2ml_oldVerifyOfKind(array $pieces, string $kind): array
{
    $found = array(); // The pieces.

    foreach ($pieces as $piece) // Each.
    {
        if ($piece['kind'] === $kind) // This kind.
        {
            $found[] = $piece; // Kept.
        }
    }

    usort($found, function (array $first, array $second): int // By the start of the range.
    {
        return $first['from'] <=> $second['from']; // Lowest first.
    });

    return $found; // In order.
}

/**
 * Whether the ranges of one kind cover every history number of the run, with
 * no gap and no overlap.
 *
 * @param  array<int, array<string, mixed>> $pieces The pieces of that kind, in order.
 * @param  int|null                         $min    The first number (null: an empty table).
 * @param  int|null                         $max    The last number.
 * @return bool
 */
function g2ml_oldVerifyCovered(array $pieces, ?int $min, ?int $max): bool
{
    if ($min === null || $max === null) // An empty table: one piece is all.
    {
        return (count($pieces) === 1); // One.
    }

    $next = $min; // Where the next range must start.

    foreach ($pieces as $piece) // Each range.
    {
        if ($piece['from'] !== $next || $piece['to'] < $piece['from']) // A gap, an overlap or a broken range.
        {
            return false; // Not covered.
        }

        $next = $piece['to'] + 1; // After it.
    }

    return ($next === $max + 1); // Up to the last number exactly.
}

/**
 * What the run should do next.
 *
 * @param  array<string, mixed>             $plan
 * @param  array<int, array<string, mixed>> $pieces
 * @param  int                              $firstSize The size of a kind's first range.
 * @return array{kind: string, from: int, to: int, size: int}  kind 'done' when every piece is saved.
 */
function g2ml_oldVerifyNext(array $plan, array $pieces, int $firstSize): array
{
    $ranges = array('history_old' => array('oldMin', 'oldMax'), 'history_new' => array('newMin', 'newMax')); // The pieces run on ranges, and their bounds.

    foreach (G2ML_OLD_VERIFY_ORDER as $kind) // In order.
    {
        $done = g2ml_oldVerifyOfKind($pieces, $kind); // Saved so far.

        if (!isset($ranges[$kind])) // A piece run once.
        {
            if (count($done) === 0) // Not yet.
            {
                return array('kind' => $kind, 'from' => 0, 'to' => 0, 'size' => 0); // This one.
            }

            continue; // Done.
        }

        $min = $plan[$ranges[$kind][0]]; // The first number.
        $max = $plan[$ranges[$kind][1]]; // The last.

        if ($min === null || $max === null) // An empty table: one piece reads nothing and counts 0.
        {
            if (count($done) === 0) // Not yet.
            {
                return array('kind' => $kind, 'from' => 0, 'to' => -1, 'size' => 0); // One empty range.
            }

            continue; // Done.
        }

        $from = (int) $min; // From the start.
        $size = $firstSize; // At first.

        if (count($done) > 0) // Carry on after the last range.
        {
            $last = $done[count($done) - 1]; // The highest.
            $from = $last['to'] + 1; // After it.
            $size = $last['nextSize']; // As it advised.
        }

        if ($from > (int) $max) // Every number is covered.
        {
            continue; // Done.
        }

        $to = $from + max(1, $size) - 1; // The end of the range.

        if ($to > (int) $max) // Not past the last number.
        {
            $to = (int) $max; // The last.
        }

        return array('kind' => $kind, 'from' => $from, 'to' => $to, 'size' => max(1, $size)); // This range.
    }

    return array('kind' => 'done', 'from' => 0, 'to' => 0, 'size' => 0); // Everything is saved.
}

/**
 * The size of the next range, from how long this one took.
 *
 * @param  int   $size    This range's size.
 * @param  float $seconds How long it took.
 * @param  float $target  How long a piece should take.
 * @return int
 */
function g2ml_oldVerifyNextSize(int $size, float $seconds, float $target): int
{
    $wanted = (int) floor($size * $target / max($seconds, 0.05)); // In proportion.
    $wanted = max($wanted, intdiv($size, 4)); // Not much smaller at once.
    $wanted = min($wanted, $size * 2); // Nor much larger: MariaDB's time grows faster than the range, so a large step overshoots.

    return max(G2ML_OLD_VERIFY_MIN_SIZE, min(G2ML_OLD_VERIFY_MAX_SIZE, $wanted)); // Within the limits.
}

/**
 * Read session variables the file left, as whole numbers.
 *
 * @param  mysqli        $site
 * @param  array<int, string> $names Without "@g2ml_verify_".
 * @return array{ok: bool, message: string, values: array<string, int>}
 */
function g2ml_oldVerifyReadVariables(mysqli $site, array $names): array
{
    $parts = array(); // The select list.

    foreach ($names as $name) // Each.
    {
        $parts[] = 'CAST(@g2ml_verify_' . $name . ' AS CHAR) AS `' . $name . '`'; // Fixed names from this file only (empty, and so refused below, if the piece did not set it).
    }

    $result = g2ml_oldVerifyQuery($site, 'SELECT ' . implode(', ', $parts)); // Read.

    if (!($result instanceof mysqli_result)) // Refused.
    {
        return g2ml_oldVerifyAnswer(false, 'The counts of the check could not be read.', array('values' => array())); // Said.
    }

    $row = $result->fetch_assoc(); // The one row.
    $result->free(); // Freed.
    $values = array(); // Name => number.

    foreach ($names as $name) // Each.
    {
        if (!is_array($row) || !isset($row[$name]) || !g2ml_oldVerifyWholeNumber((string) $row[$name])) // Not a whole number.
        {
            return g2ml_oldVerifyAnswer(false, 'The counts of the check could not be read.', array('values' => array())); // Said.
        }

        $values[$name] = (int) $row[$name]; // Kept.
    }

    return g2ml_oldVerifyAnswer(true, '', array('values' => $values)); // Read.
}

/**
 * Set session variables to whole numbers (or empty them with null).
 *
 * @param  mysqli                  $site
 * @param  array<string, int|null> $values Without "@g2ml_verify_".
 * @return bool
 */
function g2ml_oldVerifySetVariables(mysqli $site, array $values): bool
{
    $parts = array(); // The assignments.

    foreach ($values as $name => $value) // Each.
    {
        if (preg_match('/^[a-z_]+$/', (string) $name) !== 1) // Only this file's own names.
        {
            return false; // Refused.
        }

        if ($value === null) // Emptied.
        {
            $parts[] = '@g2ml_verify_' . $name . ' = NULL'; // Empty.
        }
        elseif (in_array($name, G2ML_OLD_VERIFY_DECIMALS, true)) // A count the file keeps as DECIMAL.
        {
            $parts[] = '@g2ml_verify_' . $name . ' = CAST(' . (int) $value . ' AS DECIMAL(65, 0))'; // The same type as the file run whole gives it.
        }
        else
        {
            $parts[] = '@g2ml_verify_' . $name . ' = ' . (int) $value; // A whole number, written by PHP.
        }
    }

    return (g2ml_oldVerifyQuery($site, 'SET ' . implode(', ', $parts)) === true); // Set.
}

/**
 * The wizard's own lists after the check (docs/INSTALL.md steps 38 and 39):
 * old links and accounts left behind, read with their old details, and ten
 * moved links beside their old values.
 *
 * @param  string $tempDb Already a plain name.
 * @return array<string, string> Heading => fixed statement.
 */
function g2ml_oldVerifyTakenQueries(string $tempDb): array
{
    $temp = g2ml_oldCopyQuoteDatabase($tempDb); // The copy.

    return array( // Heading => fixed statement.
        'Old links left behind'    => 'SELECT `o`.`urlID` AS `oldCode`, `o`.`urlOrgID` AS `oldOrganisation`, `o`.`urlLong` AS `oldDestination`, `s`.`reason` FROM `tblLegacyImportSkipped` AS `s` INNER JOIN ' . $temp . '.`tblShortURLs` AS `o` ON CONVERT(`o`.`urlUID` USING utf8mb4) = `s`.`legacyKey` WHERE `s`.`legacyTable` = \'tblShortURLs\' LIMIT 2000',
        'Old accounts left behind' => 'SELECT `o`.`custUsername`, `o`.`custContactEmail`, `s`.`reason`, `s`.`detail` FROM `tblLegacyImportSkipped` AS `s` INNER JOIN ' . $temp . '.`tblCustomers` AS `o` ON SHA2(CONVERT(IFNULL(`o`.`custUsername`, \'\') USING utf8mb4), 256) = `s`.`legacyKey` WHERE `s`.`legacyTable` = \'tblCustomers\' LIMIT 2000',
        'Ten moved links, chosen at random: check they match the old service' => 'SELECT `n`.`shortCode`, `n`.`orgHandle`, `n`.`destinationURL`, `o`.`urlID` AS `oldCode`, `o`.`urlLong` AS `oldDestination` FROM `tblLegacyImportMap` AS `m` INNER JOIN `tblShortURLs` AS `n` ON CAST(`n`.`urlUID` AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_bin = `m`.`newKey` COLLATE utf8mb4_bin INNER JOIN ' . $temp . '.`tblShortURLs` AS `o` ON CONVERT(`o`.`urlUID` USING utf8mb4) COLLATE utf8mb4_bin = `m`.`legacyKey` WHERE `m`.`legacyTable` = \'tblShortURLs\' ORDER BY RAND() LIMIT 10',
    );
}

/**
 * Run one statement and return all its rows, as text.
 *
 * @param  mysqli $site
 * @param  string $sql A fixed statement.
 * @return array<int, array<string, mixed>>|null null when it was refused.
 */
function g2ml_oldVerifyRows(mysqli $site, string $sql): ?array
{
    $result = g2ml_oldVerifyQuery($site, $sql); // Reads only.

    if (!($result instanceof mysqli_result)) // Refused.
    {
        return null; // Said by the caller.
    }

    $rows = $result->fetch_all(MYSQLI_ASSOC); // All.
    $result->free(); // Freed.

    return $rows; // The rows.
}


/**
 * Run one statement that reads, whatever mysqli's error setting is.
 *
 * @param  mysqli $site
 * @param  string $sql A fixed statement.
 * @return mysqli_result|bool false when it was refused.
 */
function g2ml_oldVerifyQuery(mysqli $site, string $sql): mysqli_result|bool
{
    try
    {
        return $site->query($sql); // Its answer.
    }
    catch (mysqli_sql_exception $exception)
    {
        return false; // Refused.
    }
}

/**
 * Run the next piece of a run and save its answers. Call it again and again
 * (each call is one piece, a few seconds at most) until it says done.
 *
 * @param  mysqli               $site    Connected to the site's database.
 * @param  string               $sqlDir  The web/_sql folder.
 * @param  string               $tempDb  The temporary database.
 * @param  string               $runID   From g2ml_oldVerifyStart().
 * @param  array<string, mixed> $options acceptLinks, acceptHistory (bool); firstSize (int) and targetSeconds (float), for tests.
 * @return array{ok: bool, message: string, done: bool, changed: bool, kind: string, from: int, to: int, seconds: float}
 */
function g2ml_oldVerifyStep(mysqli $site, string $sqlDir, string $tempDb, string $runID, array $options = array()): array
{
    $answer = array('done' => false, 'changed' => false, 'kind' => '', 'from' => 0, 'to' => 0, 'seconds' => 0.0); // What is returned.
    $run    = g2ml_oldVerifyLoad($site, $tempDb, $runID); // The run so far.

    if ($run['ok'] !== true) // None.
    {
        return g2ml_oldVerifyAnswer(false, $run['message'], $answer); // Why.
    }

    $firstSize = G2ML_OLD_VERIFY_FIRST_SIZE; // The size of a first range.

    if (isset($options['firstSize']) && is_int($options['firstSize']) && $options['firstSize'] > 0) // A test asked for smaller pieces.
    {
        $firstSize = $options['firstSize']; // Used.
    }

    $next = g2ml_oldVerifyNext($run['plan'], $run['pieces'], $firstSize); // What is next.
    $answer['kind'] = $next['kind']; // Said.
    $answer['from'] = $next['from']; // Said.
    $answer['to']   = $next['to']; // Said.

    if ($next['kind'] === 'done') // Nothing left.
    {
        $answer['done'] = true; // Finished.

        return g2ml_oldVerifyAnswer(true, '', $answer); // Said.
    }

    if ($next['kind'] === 'taken') // The wizard's own lists.
    {
        return g2ml_oldVerifyRunTaken($site, $tempDb, $runID, $answer); // Read and kept.
    }

    return g2ml_oldVerifyRunPiece($site, $sqlDir, $tempDb, $runID, $run, $next, $options, $answer); // One piece of the file.
}

/**
 * Read the wizard's own lists and keep them as the run's "taken" piece.
 *
 * @param  mysqli               $site
 * @param  string               $tempDb
 * @param  string               $runID
 * @param  array<string, mixed> $answer What the step returns, filled in so far.
 * @return array<string, mixed>
 */
function g2ml_oldVerifyRunTaken(mysqli $site, string $tempDb, string $runID, array $answer): array
{
    $started = microtime(true); // The piece's clock.
    $sets    = array(); // Heading and rows, per list.

    foreach (g2ml_oldVerifyTakenQueries($tempDb) as $heading => $sql) // Each.
    {
        $rows = g2ml_oldVerifyRows($site, $sql); // Reads only.

        if ($rows === null) // Refused.
        {
            return g2ml_oldVerifyAnswer(false, 'The list "' . $heading . '" could not be read. Nothing was changed; press the button again.', $answer); // Said.
        }

        $sets[] = array('heading' => $heading, 'rows' => $rows); // Kept.
    }

    $answer['seconds'] = microtime(true) - $started; // How long.
    $saved = g2ml_oldVerifySavePiece($site, $tempDb, $runID, 'taken', 0, 0, $answer['seconds'], 0, array(), $sets); // Kept.

    return g2ml_oldVerifyAnswer($saved['ok'], $saved['message'], $answer); // Done, or why not.
}

/**
 * Run one piece of the SQL file (for a history piece, on one range) and keep
 * its answers. For the overall piece, first check every range is there and the
 * data has not changed, then put the totals into the file's own variables.
 *
 * @param  mysqli               $site
 * @param  string               $sqlDir
 * @param  string               $tempDb
 * @param  string               $runID
 * @param  array<string, mixed> $run     From g2ml_oldVerifyLoad().
 * @param  array<string, mixed> $next    From g2ml_oldVerifyNext().
 * @param  array<string, mixed> $options As for g2ml_oldVerifyStep().
 * @param  array<string, mixed> $answer  What the step returns, filled in so far.
 * @return array<string, mixed>
 */
function g2ml_oldVerifyRunPiece(mysqli $site, string $sqlDir, string $tempDb, string $runID, array $run, array $next, array $options, array $answer): array
{
    $target = (float) G2ML_OLD_VERIFY_TARGET_SECONDS; // How long a piece should take.

    if (isset($options['targetSeconds']) && is_float($options['targetSeconds']) && $options['targetSeconds'] > 0) // A test asked for another speed.
    {
        $target = $options['targetSeconds']; // Used.
    }

    $file = g2ml_oldVerifyReadPieces($sqlDir, $tempDb); // The file, cut.

    if ($file['ok'] !== true) // Not readable.
    {
        return g2ml_oldVerifyAnswer(false, $file['message'], $answer); // Said.
    }

    // The ranges: every row by default; the run's range for a history piece.
    $settings = array('old_from' => null, 'old_to' => null, 'new_from' => null, 'new_to' => null);

    if ($next['kind'] === 'history_old') // The old history, by old number.
    {
        $settings['old_from'] = $next['from']; // From.
        $settings['old_to']   = $next['to']; // To.
    }

    if ($next['kind'] === 'history_new') // This site's history, by its number.
    {
        $settings['new_from'] = $next['from']; // From.
        $settings['new_to']   = $next['to']; // To.
    }

    if (isset(G2ML_OLD_VERIFY_SUMS[$next['kind']])) // A history piece: its counts are emptied first...
    {
        foreach (G2ML_OLD_VERIFY_SUMS[$next['kind']] as $name) // ...every one...
        {
            $settings[$name] = null; // ...so a count the piece did not set is never one left by an earlier piece.
        }
    }

    if ($next['kind'] === 'overall') // The last piece: every range must be there, and the data the same.
    {
        $totals = g2ml_oldVerifyTotals($run['plan'], $run['pieces']); // The counts of every range, added up.

        if ($totals['ok'] !== true) // A range is missing.
        {
            return g2ml_oldVerifyAnswer(false, $totals['message'], $answer); // Said.
        }

        $same = g2ml_oldVerifySame($site, $tempDb, $run['plan']); // Still the same data?

        if ($same['ok'] !== true) // Changed, or not readable.
        {
            $answer['changed'] = $same['changed']; // Which.

            return g2ml_oldVerifyAnswer(false, $same['message'], $answer); // Said.
        }

        $settings = array_merge($settings, $totals['values']); // The totals, in the file's own variables.
        $settings['accept_links']   = 0; // Not accepted...
        $settings['accept_history'] = 0; // ...unless the person said so.

        if (isset($options['acceptLinks']) && $options['acceptLinks'] === true) // The link lists were read and accepted.
        {
            $settings['accept_links'] = 1; // Accepted.
        }

        if (isset($options['acceptHistory']) && $options['acceptHistory'] === true) // The history questions were read and accepted.
        {
            $settings['accept_history'] = 1; // Accepted.
        }
    }

    $started = microtime(true); // The piece's clock.

    if (!g2ml_oldVerifySetVariables($site, $settings)) // Not set.
    {
        return g2ml_oldVerifyAnswer(false, 'The check of the result could not be started on the database.', $answer); // Said.
    }

    $result = g2ml_move_run_sql($site, $file['setup'] . "\n" . $file['pieces'][$next['kind']]); // The setup, then the piece.

    if ($result['ok'] !== true) // Stopped.
    {
        $answer['databaseError'] = true; // The message is the database's own words, which may quote a stored value...

        return g2ml_oldVerifyAnswer(false, $result['error'], $answer); // ...so the caller shows only a "STOP:" line of them.
    }

    $sums = array(); // The piece's counts.

    if (isset(G2ML_OLD_VERIFY_SUMS[$next['kind']])) // A history piece leaves counts.
    {
        $read = g2ml_oldVerifyReadVariables($site, G2ML_OLD_VERIFY_SUMS[$next['kind']]); // Read them.

        if ($read['ok'] !== true) // Not read.
        {
            return g2ml_oldVerifyAnswer(false, $read['message'], $answer); // Said.
        }

        $sums = $read['values']; // Kept.
    }

    $answer['seconds'] = microtime(true) - $started; // How long.
    $nextSize = 0; // Only a range has a next size.

    if ($next['kind'] === 'history_old' || $next['kind'] === 'history_new') // A range.
    {
        $nextSize = g2ml_oldVerifyNextSize($next['size'], $answer['seconds'], $target); // Sized to the time it took.
    }

    $saved = g2ml_oldVerifySavePiece($site, $tempDb, $runID, $next['kind'], $next['from'], $next['to'], $answer['seconds'], $nextSize, $sums, $result['resultSets']); // Kept at once.

    return g2ml_oldVerifyAnswer($saved['ok'], $saved['message'], $answer); // Done, or why not.
}

/**
 * Add up the counts of every range, after checking every range is there.
 *
 * @param  array<string, mixed>             $plan
 * @param  array<int, array<string, mixed>> $pieces
 * @return array{ok: bool, message: string, values: array<string, int>}
 */
function g2ml_oldVerifyTotals(array $plan, array $pieces): array
{
    $bounds = array('history_old' => array('oldMin', 'oldMax'), 'history_new' => array('newMin', 'newMax'), 'history_twice' => null); // Which pieces have ranges.
    $values = array(); // Name => total.

    foreach (G2ML_OLD_VERIFY_SUMS as $kind => $names) // Each history piece.
    {
        $found = g2ml_oldVerifyOfKind($pieces, $kind); // Its ranges.

        if ($bounds[$kind] === null && count($found) !== 1) // A piece run once.
        {
            return g2ml_oldVerifyAnswer(false, 'A part of the check is missing. Run the check again.', array('values' => array())); // Said.
        }

        if ($bounds[$kind] !== null && !g2ml_oldVerifyCovered($found, $plan[$bounds[$kind][0]], $plan[$bounds[$kind][1]])) // A range is missing or repeated.
        {
            return g2ml_oldVerifyAnswer(false, 'A part of the check is missing. Run the check again.', array('values' => array())); // Said.
        }

        foreach ($names as $name) // Each count.
        {
            $values[$name] = 0; // From nothing.

            foreach ($found as $piece) // Each range.
            {
                if (!isset($piece['sums'][$name]) || !is_int($piece['sums'][$name])) // Missing.
                {
                    return g2ml_oldVerifyAnswer(false, 'A part of the check is damaged. Run the check again.', array('values' => array())); // Said.
                }

                $values[$name] = $values[$name] + $piece['sums'][$name]; // Added.
            }
        }
    }

    return g2ml_oldVerifyAnswer(true, '', array('values' => $values)); // The totals.
}

/**
 * Whether what the run checks is still as it was when the run started.
 *
 * @param  mysqli               $site
 * @param  string               $tempDb
 * @param  array<string, mixed> $plan
 * @return array{ok: bool, message: string, changed: bool}
 */
function g2ml_oldVerifySame(mysqli $site, string $tempDb, array $plan): array
{
    $print = g2ml_oldVerifyFingerprint($site, $tempDb); // As it is now.

    if ($print['ok'] !== true) // Not read.
    {
        return g2ml_oldVerifyAnswer(false, $print['message'], array('changed' => false)); // Why.
    }

    if ($print['value'] !== $plan['fingerprint']) // Something changed since the run started.
    {
        return g2ml_oldVerifyAnswer(false, 'The copy or the moved records changed while the check was running, so its parts no longer belong together.', array('changed' => true)); // Said.
    }

    return g2ml_oldVerifyAnswer(true, '', array('changed' => false)); // The same.
}

/**
 * Work out the overall line again with other acceptances, from the saved
 * counts (the lists do not change). Only for a finished run whose data has not
 * changed. The new overall line replaces the old one in one statement, so a
 * stop part way leaves the run whole.
 *
 * @param  mysqli $site
 * @param  string $sqlDir
 * @param  string $tempDb
 * @param  string $runID
 * @param  bool   $acceptLinks
 * @param  bool   $acceptHistory
 * @return array{ok: bool, message: string, changed: bool}
 */
function g2ml_oldVerifyAccept(mysqli $site, string $sqlDir, string $tempDb, string $runID, bool $acceptLinks, bool $acceptHistory): array
{
    $run = g2ml_oldVerifyLoad($site, $tempDb, $runID); // The run.

    if ($run['ok'] !== true) // None.
    {
        return g2ml_oldVerifyAnswer(false, $run['message'], array('changed' => false)); // Why.
    }

    if (g2ml_oldVerifyNext($run['plan'], $run['pieces'], G2ML_OLD_VERIFY_FIRST_SIZE)['kind'] !== 'done') // Not finished.
    {
        return g2ml_oldVerifyAnswer(false, 'The check is not finished, so there is nothing to accept yet.', array('changed' => false)); // Said.
    }

    $next    = array('kind' => 'overall', 'from' => 0, 'to' => 0, 'size' => 0); // Only the overall piece, again.
    $answer  = array('done' => false, 'changed' => false, 'kind' => 'overall', 'from' => 0, 'to' => 0, 'seconds' => 0.0); // What it returns.
    $options = array('acceptLinks' => $acceptLinks, 'acceptHistory' => $acceptHistory); // The person's answers.
    $step    = g2ml_oldVerifyRunPiece($site, $sqlDir, $tempDb, $runID, $run, $next, $options, $answer); // Run and kept (it replaces the earlier line).

    return g2ml_oldVerifyAnswer($step['ok'], $step['message'], array('changed' => $step['changed'])); // Done, or why not.
}


/**
 * The answers of a run, ready to show: every list in the order the file run
 * whole prints them (the history rows that differ, from every range, merged
 * into one list of the first 20), the wizard's own lists, and the overall line.
 *
 * @param  mysqli $site
 * @param  string $tempDb
 * @param  string $runID
 * @return array{ok: bool, message: string, complete: bool, done: int, verdict: string, resultSets: array<int, array<int, array<string, mixed>>>, taken: array<int, array{heading: string, rows: array<int, array<string, mixed>>}>, overall: array<string, mixed>|null}
 */
function g2ml_oldVerifyReport(mysqli $site, string $tempDb, string $runID): array
{
    $empty = array('complete' => false, 'done' => 0, 'verdict' => '', 'resultSets' => array(), 'taken' => array(), 'overall' => null); // Added to a refusal.
    $run   = g2ml_oldVerifyLoad($site, $tempDb, $runID); // The run.

    if ($run['ok'] !== true) // None.
    {
        return g2ml_oldVerifyAnswer(false, $run['message'], $empty); // Why.
    }

    $empty['done'] = count($run['pieces']); // Pieces saved so far.

    if (g2ml_oldVerifyNext($run['plan'], $run['pieces'], G2ML_OLD_VERIFY_FIRST_SIZE)['kind'] !== 'done') // Not finished.
    {
        return g2ml_oldVerifyAnswer(true, '', $empty); // Not yet.
    }

    $sets    = array(); // The lists, in order.
    $differ  = array(); // The history rows that differ, from every range.
    $overall = g2ml_oldVerifyOfKind($run['pieces'], 'overall'); // The last piece.
    $taken   = g2ml_oldVerifyOfKind($run['pieces'], 'taken'); // The wizard's lists.

    foreach (array('counts', 'lists', 'look') as $kind) // The lists of sections 1 to 3.
    {
        foreach (g2ml_oldVerifyOfKind($run['pieces'], $kind) as $piece) // The one piece.
        {
            foreach ($piece['resultSets'] as $set) // Each list.
            {
                $sets[] = $set; // In order.
            }
        }
    }

    foreach (g2ml_oldVerifyOfKind($run['pieces'], 'history_new') as $piece) // Each range.
    {
        $rows = g2ml_move_find($piece['resultSets'], '4. History rows that differ'); // Its rows that differ (at most 20).

        if ($rows !== null) // Some.
        {
            $differ = array_merge($differ, $rows); // Gathered.
        }
    }

    usort($differ, function (array $first, array $second): int // By old number, as the file sorts them.
    {
        return ((int) $first['oldNumber']) <=> ((int) $second['oldNumber']); // Lowest first.
    });

    $differ = array_slice($differ, 0, 20); // The first 20, as the file shows.

    $sets[] = $differ; // The rows that differ, where the file run whole prints them: before section 4's lines.

    foreach ($overall[0]['resultSets'] as $set) // Section 4's lines and section 5.
    {
        $sets[] = $set; // In order.
    }

    $line    = g2ml_move_find($overall[0]['resultSets'], '5. Overall'); // The overall line.
    $verdict = 'FAIL'; // Unless it says otherwise.

    if ($line !== null) // It is there.
    {
        $verdict = (string) $line[0]['result']; // Its word.
    }

    $overallLine = null; // The overall line's row, if there is one.

    if ($line !== null) // There is.
    {
        $overallLine = $line[0]; // Its row.
    }

    $lists = array(); // The wizard's lists.

    if (count($taken) > 0) // Saved.
    {
        $lists = $taken[0]['resultSets']; // Heading and rows each.
    }

    return g2ml_oldVerifyAnswer(true, '', array( // The report.
        'complete'   => true,
        'done'       => count($run['pieces']),
        'verdict'    => $verdict,
        'resultSets' => $sets,
        'taken'      => $lists,
        'overall'    => $overallLine,
    ));
}

/**
 * Run a whole check in pieces, start to end (for tests and for comparing with
 * the file run whole).
 *
 * @param  mysqli               $site
 * @param  string               $sqlDir
 * @param  string               $tempDb
 * @param  array<string, mixed> $options As for g2ml_oldVerifyStep().
 * @return array{ok: bool, message: string, runID: string, steps: int, report: array<string, mixed>}
 */
function g2ml_oldVerifyRunAll(mysqli $site, string $sqlDir, string $tempDb, array $options = array()): array
{
    $start = g2ml_oldVerifyStart($site, $sqlDir, $tempDb); // A new run.

    if ($start['ok'] !== true) // Not started.
    {
        return g2ml_oldVerifyAnswer(false, $start['message'], array('runID' => '', 'steps' => 0, 'report' => array())); // Why.
    }

    $steps = 0; // Pieces run.

    while (true) // Until done.
    {
        $step = g2ml_oldVerifyStep($site, $sqlDir, $tempDb, $start['runID'], $options); // One piece.

        if ($step['ok'] !== true) // Stopped.
        {
            return g2ml_oldVerifyAnswer(false, $step['message'], array('runID' => $start['runID'], 'steps' => $steps, 'report' => array())); // Why.
        }

        if ($step['done'] === true) // Finished.
        {
            break; // Stop.
        }

        $steps = $steps + 1; // Counted.
    }

    return g2ml_oldVerifyAnswer(true, '', array('runID' => $start['runID'], 'steps' => $steps, 'report' => g2ml_oldVerifyReport($site, $tempDb, $start['runID']))); // The result.
}
