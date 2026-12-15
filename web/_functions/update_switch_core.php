<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * ============================================================================
 * 🔀 Go2My.Link — Swapping a prepared release into place, and back (#384, U7)
 * ============================================================================
 *
 * Piece U7 of the update plan (docs/plans/2026-12-01-install-upgrade-and-updater.md,
 * decisions D-103, D-123 to D-129, D-139). This file is the part that must keep
 * working when anything else is broken, so it loads only one other file of the
 * site, log_redaction.php beside it (which masks e-mail addresses in the log
 * and itself needs nothing); otherwise it uses only PHP's own functions. The
 * escape hatch keeps copies of both files in _upgrade/escape/. Three things
 * rely on that:
 *
 *   1. every page (web/_includes/page_init.php) and the setup wizard call
 *      g2ml_switchRecoverForRequest() first. If a swap was cut off part-way
 *      (the host stopped PHP, the power went), the next request finds the
 *      half-done swap and puts the old files back before anything else runs;
 *   2. the "escape hatch" page loads a COPY of this file kept outside the
 *      release folders, so it can put the previous version back even when the
 *      new code is broken;
 *   3. web/_functions/update_switch.php (the checks before and after) calls
 *      the functions here to do the actual moving.
 *
 * HOW A SWAP WORKS (no command line is needed, D-103: only PHP's rename())
 *
 * A copy of the site has the release's own folders at its top (Go2My.Link,
 * G2My.Link, Lnks.page, _functions, _includes, _libraries, _schemas, _sql,
 * assets) beside the server's own folders (_auth_keys, _uploads and the rest),
 * which are never moved. A swap moves, one at a time:
 *
 *   the live <name>            -> _upgrade/previous/<old release>/<name>
 *   _upgrade/<incoming>/<name> -> the live <name>
 *
 * for each release folder, shared code first and the web folders last, then
 * the test copy's hidden-pass file (.g2ml-static-pass, which must match the
 * four .htaccess files that just arrived) and the note of what arrived
 * (.g2ml-build). Every move is one rename inside the same disk, so it is
 * instant and either happens completely or not at all.
 *
 * Before the first move a JOURNAL (_upgrade/switch.json) records the whole
 * plan. Whatever happens next, the journal and the folders themselves are
 * enough to put everything back: a move is undone when its result is there
 * and its source is empty. That rule gives the same answer however many moves
 * were done, so undoing can itself be cut off and simply run again.
 *
 * The journal moves through these states:
 *
 *   prepared  -> switching -> checking -> switched -> (closed)
 *                    \______________\___-> reversing -> (closed)
 *
 * Anything found in "prepared", "switching", "checking" or "reversing" by a
 * later request is REVERSED (the old files are put back): a swap is only kept
 * once its self-check has passed. Anything found in "switched" is FINISHED
 * (the after-steps are only tidying up, and each can safely run twice).
 *
 * A rollback (putting the previous version back) is the same job with the
 * kept previous release as the incoming folder.
 *
 * ONLY ONE AT A TIME. Every job holds the lock file _upgrade/.stage.lock,
 * which preparing a release (U6) also holds, so a swap never overlaps the
 * staging of a release, another swap, or a recovery. The operating system
 * lets go of the lock by itself when the request that held it ends in any
 * way, so a lock that is free while a journal says "switching" means the
 * request doing it has stopped.
 *
 * TESTING. Every function takes the copy's top folder as an argument; nothing
 * here works out the real site folder by itself. The jobs accept an $options
 * array that only the tests fill in: 'rename' replaces PHP's rename() so a
 * failure can be forced, and 'afterStep' is called after each step and can
 * return false to stop dead, as a power cut would. No request ever passes
 * either.
 *
 * Every result has the shape of update_verify.php's results: 'ok', 'reason'
 * (a short code), 'message' (plain English, safe to log) and 'data'.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @since      #384 (U7)
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// The real paths are compared, not just the file names (#198).
$g2mlGuardScriptPath = ''; // The script being run, when the server says.

if (isset($_SERVER['SCRIPT_FILENAME'])) // The server named it.
{
    $g2mlGuardScriptPath = (string) $_SERVER['SCRIPT_FILENAME']; // Its path.
}

if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__)) // Opened directly.
{
    header('Location: https://go2my.link'); // Send the visitor to the site.
    exit; // Run nothing else.
}
unset($g2mlGuardScriptPath); // Tidy up.

// The site's logger, which masks e-mail addresses (#347). It needs no other
// file, so the escape hatch keeps a copy of it beside its copy of this file.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php'; // g2ml_serverLog().

/** The journal of a swap that has started and not yet been closed. */
const G2ML_SWITCH_JOURNAL = 'switch.json';

/** The record of the last swap or rollback that completed (what a rollback goes back to). */
const G2ML_SWITCH_LAST = 'last-switch.json';

/** The record of the last attempt that was reversed (for the Updates screen, U8). */
const G2ML_SWITCH_LAST_ATTEMPT = 'last-attempt.json';

/** The folder, inside _upgrade, that keeps the previous release. */
const G2ML_SWITCH_PREVIOUS = 'previous';

/** The folder, inside _upgrade, that keeps the escape hatch's own code and record. */
const G2ML_SWITCH_ESCAPE = 'escape';

/** The note written into a kept release's folder, saying which version it is. */
const G2ML_SWITCH_NOTE = 'release.json';

/** How long the escape hatch works after a swap: one hour. */
const G2ML_SWITCH_HATCH_SECONDS = 3600;

/** Wrong codes the escape hatch accepts before it removes itself. */
const G2ML_SWITCH_HATCH_MAX_FAILURES = 5;

/** The reason written into the maintenance file while a swap runs (W5's file). */
const G2ML_SWITCH_MAINTENANCE_REASON = 'update-switch';

/** How long the site stays closed without news (D-127: never more than 30 minutes). */
const G2ML_SWITCH_MAINTENANCE_SECONDS = 1800;

/** The largest journal or record this code reads, in bytes. */
const G2ML_SWITCH_MAX_RECORD_BYTES = 65536;

// ============================================================================
// 📋 Small helpers (copies of U6's, so this file does not need update_stage.php)
// ============================================================================

/**
 * A result in the shared shape.
 *
 * @param  bool   $ok
 * @param  string $reason   A short code ('' when ok).
 * @param  string $message  Plain English, safe to log and show.
 * @param  array  $data
 * @return array{ok: bool, reason: string, message: string, data: array}
 */
function g2ml_switchResult(bool $ok, string $reason, string $message, array $data = array()): array
{
    return array('ok' => $ok, 'reason' => $reason, 'message' => $message, 'data' => $data); // The result.
}

/**
 * One line in the server's error log, through the site's masking logger
 * (log_redaction.php, loaded at the top of this file).
 *
 * @param  string $line
 * @return void
 */
function g2ml_switchLog(string $line): void
{
    $text = 'Go2My.Link update switch: ' . str_replace(array("\r", "\n"), ' ', $line); // One line, always.

    g2ml_serverLog($text); // Masked and written.
}

/**
 * The places the swap uses, all inside the copy's top folder.
 *
 * @param  string $copyRoot  The copy's top folder.
 * @return array<string, string>
 */
function g2ml_switchPaths(string $copyRoot): array
{
    $root = rtrim($copyRoot, '/' . DIRECTORY_SEPARATOR); // No slash at the end.
    $work = $root . DIRECTORY_SEPARATOR . '_upgrade'; // The updater's work folder (U6).

    return array( // Every place.
        'copy'        => $root, // The copy's top folder.
        'work'        => $work, // _upgrade.
        'staging'     => $work . DIRECTORY_SEPARATOR . 'staging', // Prepared releases (U6).
        'record'      => $work . DIRECTORY_SEPARATOR . 'staged.json', // Which prepared release is ready (U6).
        'previous'    => $work . DIRECTORY_SEPARATOR . G2ML_SWITCH_PREVIOUS, // Kept releases.
        'journal'     => $work . DIRECTORY_SEPARATOR . G2ML_SWITCH_JOURNAL, // The swap in progress.
        'last'        => $work . DIRECTORY_SEPARATOR . G2ML_SWITCH_LAST, // The last completed swap.
        'attempt'     => $work . DIRECTORY_SEPARATOR . G2ML_SWITCH_LAST_ATTEMPT, // The last reversed attempt.
        'lock'        => $work . DIRECTORY_SEPARATOR . '.stage.lock', // The one lock (shared with U6).
        'escape'      => $work . DIRECTORY_SEPARATOR . G2ML_SWITCH_ESCAPE, // The escape hatch's own folder.
        'hatch'       => $work . DIRECTORY_SEPARATOR . G2ML_SWITCH_ESCAPE . DIRECTORY_SEPARATOR . 'hatch.json', // The escape hatch's record.
        'hatchCode'   => $work . DIRECTORY_SEPARATOR . G2ML_SWITCH_ESCAPE . DIRECTORY_SEPARATOR . 'switch_core.php', // The kept copy of this file.
        'hatchLogger' => $work . DIRECTORY_SEPARATOR . G2ML_SWITCH_ESCAPE . DIRECTORY_SEPARATOR . 'log_redaction.php', // The kept copy of the logger it loads.
        'maintenance' => $root . DIRECTORY_SEPARATOR . '_auth_keys' . DIRECTORY_SEPARATOR . '.maintenance', // W5's maintenance file.
    ); // The places.
}

/**
 * The names a swap moves, in the order it moves them: shared code first, the
 * web folders last, then the hidden-pass file (which must match the web
 * folders' .htaccess files) and the note of what arrived. The release folders
 * are the same list as g2ml_updateReleaseTopFolders() in update_stage.php; a
 * unit test keeps the two the same.
 *
 * @return array<int, string>
 */
function g2ml_switchItemNames(): array
{
    return array( // In order.
        '_libraries',        // Third-party code.
        '_schemas',          // Data descriptions.
        '_sql',              // Database steps.
        '_functions',        // Shared code.
        '_includes',         // Shared page parts.
        'assets',            // Brand pictures.
        'Lnks.page',         // LinksPage.
        'G2My.Link',         // Short links.
        'Go2My.Link',        // The main site, the dashboard and the setup wizard.
        '.g2ml-static-pass', // A test copy's hidden-pass code, matching the new .htaccess files.
        '.g2ml-build',       // What arrived, and when.
    ); // The names.
}

/**
 * Whether a folder name is one the updater gives a prepared or kept release:
 * <version>-build<N>-<8 hexadecimal characters> (the same shape as U6's).
 *
 * @param  string $name
 * @return bool
 */
function g2ml_switchIsReleaseName(string $name): bool
{
    return (preg_match('/^[0-9A-Za-z.\-]{1,64}-build[0-9]{1,9}-[0-9a-f]{8}$/D', $name) === 1); // The shape.
}

/**
 * Write a small file in one step (a new name, then renamed into place), so a
 * reader never sees half a file. Never writes through a link.
 *
 * @param  string $path
 * @param  string $text
 * @param  int    $mode
 * @return bool
 */
function g2ml_switchWriteFile(string $path, string $text, int $mode): bool
{
    if (is_link($path) || is_dir($path)) // Never through a link, never over a folder.
    {
        return false; // Refused.
    }

    $temporary = $path . '.' . bin2hex(random_bytes(4)) . '.tmp'; // A name of its own.
    $handle    = @fopen($temporary, 'xb'); // A new file ("x" refuses any existing name, link or not).

    if ($handle === false) // Could not be made.
    {
        return false; // Refused.
    }

    $written = fwrite($handle, $text); // Write it.
    fclose($handle); // Close it.

    if ($written !== strlen($text)) // Not all of it (a full disk).
    {
        @unlink($temporary); // Tidy up.
        return false; // Refused.
    }

    @chmod($temporary, $mode); // Its permissions.

    if (!@rename($temporary, $path)) // Could not be put in place.
    {
        @unlink($temporary); // Tidy up.
        return false; // Refused.
    }

    return true; // Written.
}

/**
 * Remove a folder and everything in it, never following a link: a link is
 * removed itself, never what it points at.
 *
 * @param  string $path
 * @return bool  True when nothing is left.
 */
function g2ml_switchRemoveTree(string $path): bool
{
    if (is_link($path) || is_file($path)) // A link or a file.
    {
        return @unlink($path); // Removed itself.
    }

    if (!is_dir($path)) // Nothing there.
    {
        return true; // Nothing to do.
    }

    $names = @scandir($path); // What is inside.

    if ($names === false) // Cannot be read.
    {
        return false; // Left alone.
    }

    foreach ($names as $name) // Each entry.
    {
        if ($name === '.' || $name === '..') // The folder itself and its parent.
        {
            continue; // Skipped.
        }

        if (!g2ml_switchRemoveTree($path . DIRECTORY_SEPARATOR . $name)) // Could not be removed.
        {
            return false; // Stop.
        }
    }

    return @rmdir($path); // The folder, now empty.
}

/**
 * Read a small JSON record this code wrote.
 *
 * @param  string $path
 * @return array|null  Null when there is none, it is a link, too big, or not a JSON object.
 */
function g2ml_switchReadRecord(string $path): ?array
{
    clearstatcache(true, $path); // Ask the disk, not PHP's memory.

    if (is_link($path) || !is_file($path)) // None, or a link.
    {
        return null; // Nothing.
    }

    if ((int) @filesize($path) > G2ML_SWITCH_MAX_RECORD_BYTES) // Far bigger than a record.
    {
        return null; // Not trusted.
    }

    $data = json_decode((string) @file_get_contents($path), true); // Its fields.

    if (!is_array($data)) // Not an object.
    {
        return null; // Not trusted.
    }

    return $data; // The record.
}

/**
 * Write a small JSON record, privately and in one step.
 *
 * @param  string $path
 * @param  array  $data
 * @return bool
 */
function g2ml_switchWriteRecord(string $path, array $data): bool
{
    // JSON_INVALID_UTF8_SUBSTITUTE: a name that is not valid UTF-8 can never stop the record being written.
    $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE); // As text.

    if ($json === false) // Could not be made.
    {
        return false; // Refused.
    }

    return g2ml_switchWriteFile($path, $json, 0600); // Written, private.
}

// ============================================================================
// 🔒 The one lock
// ============================================================================

/**
 * Take the lock without waiting.
 *
 * @param  array $paths  From g2ml_switchPaths().
 * @return array{handle: mixed, reason: string}  handle is the open lock file,
 *               or null with reason 'busy' (another request holds it) or
 *               'work-folder' (the folder or lock file is missing or a link).
 */
function g2ml_switchLockTake(array $paths): array
{
    if (is_link($paths['work']) || !is_dir($paths['work'])) // No work folder, or a link.
    {
        return array('handle' => null, 'reason' => 'work-folder'); // Refused.
    }

    if (is_link($paths['lock'])) // Never open a link.
    {
        return array('handle' => null, 'reason' => 'work-folder'); // Refused.
    }

    $handle = @fopen($paths['lock'], 'cb'); // The lock file (made if missing, never emptied).

    if ($handle === false) // Cannot be opened.
    {
        return array('handle' => null, 'reason' => 'work-folder'); // Refused.
    }

    // LOCK_NB: give up at once rather than wait for another request.
    // 📖 https://www.php.net/manual/en/function.flock.php
    if (!flock($handle, LOCK_EX | LOCK_NB)) // Held by another request.
    {
        fclose($handle); // Let go of the file.
        return array('handle' => null, 'reason' => 'busy'); // Busy.
    }

    return array('handle' => $handle, 'reason' => ''); // Ours.
}

/**
 * Let go of the lock.
 *
 * @param  mixed $handle  From g2ml_switchLockTake().
 * @return void
 */
function g2ml_switchLockRelease(mixed $handle): void
{
    if (is_resource($handle)) // An open lock file.
    {
        flock($handle, LOCK_UN); // Let go.
        fclose($handle); // Close it.
    }
}

// ============================================================================
// 📓 The journal
// ============================================================================

/**
 * Whether a place inside _upgrade is one a swap may use: "staging/<name>" or
 * "previous/<name>" with a name this code gives.
 *
 * @param  mixed $slot
 * @return bool
 */
function g2ml_switchSlotIsValid(mixed $slot): bool
{
    if (!is_string($slot)) // Not text.
    {
        return false; // No.
    }

    $parts = explode('/', $slot); // Its two parts.

    if (count($parts) !== 2) // Not two.
    {
        return false; // No.
    }

    if ($parts[0] !== 'staging' && $parts[0] !== G2ML_SWITCH_PREVIOUS) // Not one of the two folders.
    {
        return false; // No.
    }

    return g2ml_switchIsReleaseName($parts[1]); // A name this code gives.
}

/**
 * Whether a version-and-build pair read from a record has the right shape.
 *
 * @param  mixed $pair
 * @return bool
 */
function g2ml_switchPairIsValid(mixed $pair): bool
{
    if (!is_array($pair) || !isset($pair['version'], $pair['build'])) // Missing.
    {
        return false; // No.
    }

    if (!is_string($pair['version']) || preg_match('/^[0-9]{1,9}\.[0-9]{1,9}\.[0-9]{1,9}(-(alpha|beta|rc)\.[0-9]{1,9})?$/D', $pair['version']) !== 1) // Not a version.
    {
        return false; // No.
    }

    return (is_int($pair['build']) && $pair['build'] >= 1); // A whole number of 1 or more.
}

/**
 * Whether a journal read from disk is one this code wrote and can act on.
 * Anything else is left exactly as it is (when unsure, change nothing).
 *
 * @param  array $journal
 * @return bool
 */
function g2ml_switchJournalIsValid(array $journal): bool
{
    $states = array('prepared', 'switching', 'checking', 'switched', 'reversing'); // Every state.

    if (!isset($journal['schema'], $journal['id'], $journal['kind'], $journal['state'], $journal['in'], $journal['out'], $journal['items'], $journal['from'], $journal['to'], $journal['maintenance'], $journal['hatch'], $journal['stamp'])) // A field is missing.
    {
        return false; // No.
    }

    if ($journal['schema'] !== 1 || !is_string($journal['id']) || preg_match('/^[0-9a-f]{16}$/D', $journal['id']) !== 1) // Unknown form, or an odd identity.
    {
        return false; // No.
    }

    if (($journal['kind'] !== 'switch' && $journal['kind'] !== 'rollback') || !in_array($journal['state'], $states, true)) // Unknown kind or state.
    {
        return false; // No.
    }

    if (!g2ml_switchSlotIsValid($journal['in']) || !g2ml_switchSlotIsValid($journal['out']) || strpos($journal['out'], G2ML_SWITCH_PREVIOUS . '/') !== 0 || $journal['in'] === $journal['out']) // Odd places.
    {
        return false; // No.
    }

    if (!g2ml_switchPairIsValid($journal['from']) || !g2ml_switchPairIsValid($journal['to'])) // Odd versions.
    {
        return false; // No.
    }

    if (!in_array($journal['maintenance'], array('', 'ours', 'other'), true) || !is_bool($journal['stamp']) || !is_string($journal['hatch'])) // Odd flags.
    {
        return false; // No.
    }

    if ($journal['hatch'] !== '' && preg_match('#^Go2My\.Link/_admin/public_html/recover-[0-9a-f]{32}\.php$#D', $journal['hatch']) !== 1) // Not where this code writes the hatch.
    {
        return false; // No.
    }

    if (!is_array($journal['items']) || !array_is_list($journal['items'])) // Not a list.
    {
        return false; // No.
    }

    $allowed = g2ml_switchItemNames(); // The names that may move.
    $seen    = array(); // Names met so far.

    foreach ($journal['items'] as $item) // Each item.
    {
        if (!is_array($item) || !isset($item['name'], $item['old'], $item['new']) || !is_string($item['name']) || !is_bool($item['old']) || !is_bool($item['new'])) // Odd item.
        {
            return false; // No.
        }

        if (!in_array($item['name'], $allowed, true) || isset($seen[$item['name']])) // Not a name that may move, or twice.
        {
            return false; // No.
        }

        $seen[$item['name']] = true; // Remember it.
    }

    return true; // Yes.
}

/**
 * Write the journal (privately, in one step).
 *
 * @param  array $paths    From g2ml_switchPaths().
 * @param  array $journal
 * @param  int   $now
 * @return bool
 */
function g2ml_switchSaveJournal(array $paths, array &$journal, int $now): bool
{
    $journal['updatedAt'] = $now; // When it last changed.

    return g2ml_switchWriteRecord($paths['journal'], $journal); // Written.
}

/**
 * The full path of a place a step uses.
 *
 * @param  array  $paths    From g2ml_switchPaths().
 * @param  array  $journal
 * @param  string $where    'live', 'in' or 'out'.
 * @param  string $name     The item's name.
 * @return string
 */
function g2ml_switchPlace(array $paths, array $journal, string $where, string $name): string
{
    if ($where === 'live') // The copy's top folder.
    {
        return $paths['copy'] . DIRECTORY_SEPARATOR . $name; // The live item.
    }

    $slot = $journal['out']; // The outgoing folder, unless...

    if ($where === 'in') // ...the incoming one.
    {
        $slot = $journal['in']; // The incoming folder.
    }

    return $paths['work'] . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $slot) . DIRECTORY_SEPARATOR . $name; // Inside _upgrade.
}

/**
 * The moves of a job, in the order they are done: for each item, the live one
 * out (when there is one), then the incoming one in (when there is one).
 *
 * @param  array $paths
 * @param  array $journal
 * Each "in" move also carries 'after': the place the live item was moved
 * to first ('' when the copy had none), which tells an undo whether the item
 * now live is the incoming one or still the old one.
 *
 * @return array<int, array{name: string, from: string, to: string, after: string}>
 */
function g2ml_switchSteps(array $paths, array $journal): array
{
    $steps = array(); // The moves.

    foreach ($journal['items'] as $item) // Each item, in order.
    {
        $outPlace = ''; // Where the live one goes, when there is one.

        if ($item['old']) // The copy has one now.
        {
            $outPlace = g2ml_switchPlace($paths, $journal, 'out', $item['name']); // Its place in the outgoing folder.
            $steps[]  = array('name' => $item['name'], 'from' => g2ml_switchPlace($paths, $journal, 'live', $item['name']), 'to' => $outPlace, 'after' => ''); // Out of the way.
        }

        if ($item['new']) // The incoming release has one.
        {
            $steps[] = array('name' => $item['name'], 'from' => g2ml_switchPlace($paths, $journal, 'in', $item['name']), 'to' => g2ml_switchPlace($paths, $journal, 'live', $item['name']), 'after' => $outPlace); // Into place.
        }
    }

    return $steps; // The moves.
}

/**
 * Whether anything (a file, a folder or a link) has this name.
 *
 * @param  string $path
 * @return bool
 */
function g2ml_switchExists(string $path): bool
{
    clearstatcache(true, $path); // Ask the disk.

    return (file_exists($path) || is_link($path)); // Anything at all.
}

/**
 * Move one thing, through the tests' replacement when one is given.
 *
 * @param  array  $options
 * @param  string $from
 * @param  string $to
 * @return bool
 */
function g2ml_switchRename(array $options, string $from, string $to): bool
{
    if (isset($options['rename']) && is_callable($options['rename'])) // A test's replacement.
    {
        return (bool) call_user_func($options['rename'], $from, $to); // Used instead.
    }

    // 📖 https://www.php.net/manual/en/function.rename.php — one step on the same disk.
    return @rename($from, $to); // Moved, or not.
}

/**
 * Whether a test asked to stop dead here (a power cut).
 *
 * @param  array  $options
 * @param  string $phase  Where the job is.
 * @param  int    $index  Which step.
 * @return bool  True to carry on.
 */
function g2ml_switchCarryOn(array $options, string $phase, int $index): bool
{
    if (isset($options['afterStep']) && is_callable($options['afterStep'])) // A test watching.
    {
        return (call_user_func($options['afterStep'], $phase, $index) !== false); // Its answer.
    }

    return true; // Always, in a real request.
}

// ============================================================================
// ➡️ Moving forwards, and back
// ============================================================================

/**
 * Do the moves of a job. A move is done only when its source is there and its
 * target is not; anything else stops the job so it can be reversed.
 *
 * @param  array $paths
 * @param  array $journal
 * @param  array $options  Tests only.
 * @return array  A result. reason 'stopped' means a test cut the power.
 */
function g2ml_switchForward(array $paths, array $journal, array $options): array
{
    $index = 0; // Moves done.

    foreach (g2ml_switchSteps($paths, $journal) as $step) // Each move, in order.
    {
        if (!g2ml_switchExists($step['from'])) // Its source vanished.
        {
            return g2ml_switchResult(false, 'switch-missing', '"' . $step['name'] . '" was not where the plan expected it, so the swap was stopped.'); // Stopped.
        }

        if (g2ml_switchExists($step['to'])) // Something is already in the way.
        {
            return g2ml_switchResult(false, 'switch-in-the-way', 'Something is already where "' . $step['name'] . '" had to go, so the swap was stopped.'); // Stopped.
        }

        if (!g2ml_switchRename($options, $step['from'], $step['to'])) // The move failed (permissions, a locked folder).
        {
            return g2ml_switchResult(false, 'switch-rename', '"' . $step['name'] . '" could not be moved, so the swap was stopped.'); // Stopped.
        }

        $index++; // One more done.

        if (!g2ml_switchCarryOn($options, 'forward', $index)) // A test cut the power.
        {
            return g2ml_switchResult(false, 'stopped', 'Stopped after move ' . $index . ' (test).'); // Dead.
        }
    }

    return g2ml_switchResult(true, '', 'Every move was done (' . $index . ').', array('moves' => $index)); // Done.
}

/**
 * Undo the moves of a job, last first. A move is undone only when its target
 * is there and its source is empty, so this gives the right answer however
 * many moves were done, and can itself be cut off and run again.
 *
 * @param  array $paths
 * @param  array $journal
 * @param  array $options  Tests only.
 * @return array  A result.
 */
function g2ml_switchBackward(array $paths, array $journal, array $options): array
{
    $index = 0; // Moves undone.

    foreach (array_reverse(g2ml_switchSteps($paths, $journal)) as $step) // Each move, last first.
    {
        if (!g2ml_switchExists($step['to']) || g2ml_switchExists($step['from'])) // Not done (or already undone).
        {
            continue; // Nothing to undo.
        }

        // An item the copy had is only replaced once the old one was moved out.
        // If the old one is not in the outgoing folder, the item now live is
        // still the old one (for example, the incoming note of what arrived
        // was never written because the request stopped first): leave it.
        if ($step['after'] !== '' && !g2ml_switchExists($step['after'])) // The old one never left.
        {
            continue; // Nothing to undo.
        }

        if (!g2ml_switchRename($options, $step['to'], $step['from'])) // Could not be moved back.
        {
            return g2ml_switchResult(false, 'reverse-rename', '"' . $step['name'] . '" could not be moved back.'); // Stopped; the next request tries again.
        }

        $index++; // One more undone.

        if (!g2ml_switchCarryOn($options, 'backward', $index)) // A test cut the power.
        {
            return g2ml_switchResult(false, 'stopped', 'Stopped after undoing move ' . $index . ' (test).'); // Dead.
        }
    }

    // Every live item that was there before must be back.
    foreach ($journal['items'] as $item) // Each item.
    {
        if ($item['old'] && !g2ml_switchExists(g2ml_switchPlace($paths, $journal, 'live', $item['name']))) // Still missing.
        {
            return g2ml_switchResult(false, 'reverse-incomplete', '"' . $item['name'] . '" is still not back in place.'); // Not finished.
        }
    }

    return g2ml_switchResult(true, '', 'Every move was undone (' . $index . ').', array('undone' => $index)); // Done.
}

// ============================================================================
// 🚧 Maintenance mode for the swap (W5's file, never its database settings)
// ============================================================================

/**
 * Close the main site and the dashboard for the swap, by writing W5's
 * maintenance file for this copy only (a test copy's swap must never pause
 * the live site, so the shared database settings are not used). Short links
 * and LinksPage pages are never paused (W5). A hold someone else made is left
 * exactly as it is, and is not lifted afterwards.
 *
 * @param  array $paths
 * @param  int   $now
 * @return string  'ours' (closed by this swap), 'other' (already closed by
 *                 someone else) or 'failed'.
 */
function g2ml_switchMaintenanceOn(array $paths, int $now): string
{
    $flag  = $paths['maintenance']; // W5's file.
    $state = g2ml_switchMaintenanceRead($flag, $now); // What it says.

    if ($state === 'other') // Someone else's hold.
    {
        return 'other'; // Left alone.
    }

    $folder = dirname($flag); // _auth_keys.

    if (is_link($folder) || !is_dir($folder)) // No private folder to write in.
    {
        return 'failed'; // Not closed.
    }

    $text = (string) json_encode(array('until' => $now + G2ML_SWITCH_MAINTENANCE_SECONDS, 'reason' => G2ML_SWITCH_MAINTENANCE_REASON, 'started' => $now)); // W5's form.

    if (!g2ml_switchWriteFile($flag, $text, 0600)) // Not written.
    {
        return 'failed'; // Not closed.
    }

    return 'ours'; // Closed by us.
}

/**
 * What W5's maintenance file says, as far as the swap cares.
 *
 * @param  string $flag
 * @param  int    $now
 * @return string  'off', 'ours' (written by a swap) or 'other'.
 */
function g2ml_switchMaintenanceRead(string $flag, int $now): string
{
    clearstatcache(true, $flag); // Ask the disk.

    if (!file_exists($flag) && !is_link($flag)) // No file.
    {
        return 'off'; // Open.
    }

    $data = g2ml_switchReadRecord($flag); // Its contents.

    if (is_array($data) && isset($data['reason']) && $data['reason'] === G2ML_SWITCH_MAINTENANCE_REASON) // A swap's.
    {
        return 'ours'; // Ours (perhaps from a swap that stopped).
    }

    if (is_array($data) && isset($data['until']) && is_int($data['until']) && $data['until'] > 0 && $data['until'] <= $now) // Someone else's, run out.
    {
        return 'off'; // Open again (W5 believes it no longer).
    }

    return 'other'; // Someone else's hold (or a file nobody can read: when unsure, change nothing).
}

/**
 * Open the site again, but only when the maintenance file is a swap's own.
 *
 * @param  array $paths
 * @return bool  True when the swap's hold is gone (or was never there).
 */
function g2ml_switchMaintenanceOff(array $paths): bool
{
    $flag = $paths['maintenance']; // W5's file.

    if (g2ml_switchMaintenanceRead($flag, time()) !== 'ours') // Not ours, or none.
    {
        return true; // Nothing of ours to lift.
    }

    return @unlink($flag); // Lifted.
}

// ============================================================================
// 🧭 A whole job: forwards, check, finish — or back
// ============================================================================

/**
 * Run the moves of a job whose journal is already written ('prepared'), then
 * the self-check, then the after-steps. Anything that fails is reversed
 * before this returns.
 *
 * @param  array         $paths
 * @param  array         $journal  Written already; changed here as the job goes.
 * @param  callable|null $check    The self-check after the moves: function (): array (a result). Null for none.
 * @param  array         $options  Tests only.
 * @return array  A result. When it failed, data['reversed'] says whether the
 *                old files are back.
 */
function g2ml_switchRunJob(array $paths, array &$journal, ?callable $check, array $options): array
{
    $journal['state'] = 'switching'; // The moves start.

    if (!g2ml_switchSaveJournal($paths, $journal, time())) // Not written (a full disk).
    {
        return g2ml_switchFail($paths, $journal, $options, g2ml_switchResult(false, 'journal', 'The swap\'s journal could not be written, so nothing was moved.')); // Undone.
    }

    if (!g2ml_switchCarryOn($options, 'journal', 0)) // A test cut the power.
    {
        return g2ml_switchResult(false, 'stopped', 'Stopped before the first move (test).'); // Dead.
    }

    $moved = g2ml_switchForward($paths, $journal, $options); // The moves.

    if ($moved['reason'] === 'stopped') // A test cut the power.
    {
        return $moved; // Dead: the next request finds the journal.
    }

    if (!$moved['ok']) // A move failed.
    {
        return g2ml_switchFail($paths, $journal, $options, $moved); // Undone.
    }

    $journal['state'] = 'checking'; // The moves are done; the check starts.

    if (!g2ml_switchSaveJournal($paths, $journal, time())) // Not written.
    {
        return g2ml_switchFail($paths, $journal, $options, g2ml_switchResult(false, 'journal', 'The swap\'s journal could not be updated after the moves.')); // Undone.
    }

    // The host may keep compiled copies of PHP files; ask it to look at the
    // files again so the new code is what runs.
    // 📖 https://www.php.net/manual/en/function.opcache-reset.php
    if (function_exists('opcache_reset')) // Allowed on this host.
    {
        @opcache_reset(); // Forget the old code.
    }

    if (!g2ml_switchCarryOn($options, 'moved', 0)) // A test cut the power.
    {
        return g2ml_switchResult(false, 'stopped', 'Stopped after the moves, before the check (test).'); // Dead.
    }

    if ($check !== null) // A self-check was given.
    {
        $checked = $check(); // Run it.

        if (!is_array($checked) || !isset($checked['ok']) || $checked['ok'] !== true) // Failed (or gave nothing sensible).
        {
            $why = g2ml_switchResult(false, 'self-check', 'The self-check after the swap failed, so the old files were put back.'); // The reason.

            if (is_array($checked) && isset($checked['message']) && is_string($checked['message'])) // It said why.
            {
                $why['message'] = 'The self-check after the swap failed, so the old files were put back: ' . $checked['message']; // With its words.
                $why['data']    = array('check' => $checked); // And its details.
            }

            return g2ml_switchFail($paths, $journal, $options, $why); // Undone.
        }
    }

    $journal['state'] = 'switched'; // Kept.

    if (!g2ml_switchSaveJournal($paths, $journal, time())) // Not written.
    {
        return g2ml_switchFail($paths, $journal, $options, g2ml_switchResult(false, 'journal', 'The swap\'s journal could not be updated after the check.')); // Undone.
    }

    if (!g2ml_switchCarryOn($options, 'switched', 0)) // A test cut the power.
    {
        return g2ml_switchResult(false, 'stopped', 'Stopped after the check, before tidying up (test).'); // Dead.
    }

    return g2ml_switchFinish($paths, $journal); // The after-steps.
}

/**
 * A job failed: put everything back, then say why, adding whether that worked.
 *
 * @param  array $paths
 * @param  array $journal
 * @param  array $options
 * @param  array $why  The failure.
 * @return array  The failure, with data['reversed'].
 */
function g2ml_switchFail(array $paths, array &$journal, array $options, array $why): array
{
    $undone = g2ml_switchUndo($paths, $journal, $options, $why['message']); // Put back.

    $why['data']['reversed'] = $undone['ok']; // Whether the old files are back.

    if (!$undone['ok']) // Not all of them.
    {
        $why['message'] .= ' Putting the old files back did not finish either (' . $undone['message'] . '); the next page request tries again. See "If the update button stops part-way" in docs/DEPLOYMENT.md.'; // Said plainly.
    }

    return $why; // The answer.
}

/**
 * Put everything back after a job that did not finish, tidy what the job
 * added, open the site again (when the swap closed it) and close the journal.
 *
 * @param  array  $paths
 * @param  array  $journal
 * @param  array  $options  Tests only.
 * @param  string $why      Why, for the record.
 * @return array  A result.
 */
function g2ml_switchUndo(array $paths, array &$journal, array $options, string $why): array
{
    $journal['state'] = 'reversing'; // Going back.

    // If this cannot be written the journal still says a state that is
    // reversed, so carrying on is safe.
    g2ml_switchSaveJournal($paths, $journal, time()); // Noted.

    if (!g2ml_switchCarryOn($options, 'reversing', 0)) // A test cut the power.
    {
        return g2ml_switchResult(false, 'stopped', 'Stopped before undoing (test).'); // Dead.
    }

    $back = g2ml_switchBackward($paths, $journal, $options); // The moves undone.

    if (!$back['ok']) // Not all of them.
    {
        g2ml_switchLog('putting the old files back did not finish (' . $back['message'] . '). The journal is kept, so the next request tries again.'); // Loud.
        return $back; // The next request tries again.
    }

    g2ml_switchTidyIncoming($paths, $journal); // The hatch and the note this job added.

    $out = $paths['work'] . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $journal['out']); // The outgoing folder, now empty.
    @unlink($out . DIRECTORY_SEPARATOR . G2ML_SWITCH_NOTE); // Its note.
    @rmdir($out); // Removed when empty (anything else in it is left for a person to see).

    if ($journal['maintenance'] === 'ours') // The swap closed the site.
    {
        g2ml_switchMaintenanceOff($paths); // Opened again.
    }

    g2ml_switchWriteRecord($paths['attempt'], array('id' => $journal['id'], 'kind' => $journal['kind'], 'outcome' => 'reversed', 'from' => $journal['from'], 'to' => $journal['to'], 'why' => $why, 'at' => time())); // What happened, for the Updates screen.

    @unlink($paths['journal']); // The job is closed.

    g2ml_switchLog('a ' . $journal['kind'] . ' from ' . $journal['from']['version'] . ' build ' . $journal['from']['build'] . ' to ' . $journal['to']['version'] . ' build ' . $journal['to']['build'] . ' was reversed: ' . $why); // Recorded.

    return g2ml_switchResult(true, '', 'The old files are back in place.', array('undone' => $back['data']['undone'])); // Done.
}

/**
 * Remove what a swap added to the incoming release (its note of what arrived
 * and the escape hatch), so a reversed release is exactly as it was prepared.
 *
 * @param  array $paths
 * @param  array $journal
 * @return void
 */
function g2ml_switchTidyIncoming(array $paths, array $journal): void
{
    if ($journal['kind'] === 'switch' && $journal['stamp'] === true) // The swap wrote a fresh note into the prepared release.
    {
        $stamp = g2ml_switchPlace($paths, $journal, 'in', '.g2ml-build'); // Where it is now.

        if (is_file($stamp) || is_link($stamp)) // There.
        {
            @unlink($stamp); // Removed.
        }
    }

    if ($journal['hatch'] !== '') // The swap wrote an escape hatch.
    {
        // Every move is undone, so the hatch's folder is back in the incoming release.
        $place = g2ml_switchPlace($paths, $journal, 'in', str_replace('/', DIRECTORY_SEPARATOR, $journal['hatch'])); // The hatch there.

        if (is_file($place) || is_link($place)) // There.
        {
            @unlink($place); // Removed.
        }

        $record = g2ml_switchReadRecord($paths['hatch']); // The hatch's record.

        if (is_array($record) && isset($record['switchId']) && $record['switchId'] === $journal['id']) // This job's hatch.
        {
            @unlink($paths['hatch']); // Removed.
        }
    }
}

/**
 * The after-steps of a job whose check passed: tidy what is no longer needed,
 * open the site again and close the journal. Each step can safely run twice.
 *
 * @param  array $paths
 * @param  array $journal
 * @return array  A result.
 */
function g2ml_switchFinish(array $paths, array $journal): array
{
    $in = $paths['work'] . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $journal['in']); // The incoming folder, now holding only its manifest.

    if ($journal['kind'] === 'switch') // A new release went live.
    {
        g2ml_switchRemoveTree($in); // Its prepared folder is spent.

        // staged.json described the copy that is now live: it and every other
        // prepared copy it listed are of no further use (all older or equal).
        $record = g2ml_switchReadRecord($paths['record']); // U6's record.

        if (is_array($record) && isset($record['kept']) && is_array($record['kept'])) // It listed kept copies.
        {
            foreach ($record['kept'] as $name) // Each one.
            {
                if (is_string($name) && g2ml_switchIsReleaseName($name)) // A name this code gives.
                {
                    g2ml_switchRemoveTree($paths['staging'] . DIRECTORY_SEPARATOR . $name); // Removed.
                }
            }
        }

        @unlink($paths['record']); // Nothing is prepared now.

        // One previous release is kept: the one just moved out. Older ones go.
        g2ml_switchRemoveOtherPrevious($paths, basename($journal['out'])); // Tidied.
    }
    else // A rollback: the kept release is live again.
    {
        @unlink($in . DIRECTORY_SEPARATOR . G2ML_SWITCH_NOTE); // Its note.
        g2ml_switchRemoveTree($in); // Its folder, now empty.
    }

    if ($journal['maintenance'] === 'ours') // The swap closed the site.
    {
        g2ml_switchMaintenanceOff($paths); // Opened again.
    }

    $last = array( // What a later rollback needs.
        'id'       => $journal['id'], // Which job.
        'kind'     => $journal['kind'], // A swap or a rollback.
        'from'     => $journal['from'], // What was live before.
        'to'       => $journal['to'], // What is live now.
        'previous' => basename($journal['out']), // The kept release, in _upgrade/previous/.
        'at'       => time(), // When.
    ); // The record.

    if (!g2ml_switchWriteRecord($paths['last'], $last)) // Not written.
    {
        g2ml_switchLog('the record of the finished ' . $journal['kind'] . ' could not be written; a rollback from the dashboard will not be offered.'); // Said.
    }

    @unlink($paths['journal']); // The job is closed.

    g2ml_switchLog('a ' . $journal['kind'] . ' from ' . $journal['from']['version'] . ' build ' . $journal['from']['build'] . ' to ' . $journal['to']['version'] . ' build ' . $journal['to']['build'] . ' finished.'); // Recorded.

    return g2ml_switchResult(true, '', 'Version ' . $journal['to']['version'] . ' build ' . $journal['to']['build'] . ' is now in place.', array('previous' => basename($journal['out']))); // Done.
}

/**
 * Remove every kept release in _upgrade/previous/ except one. Only names
 * this code gives are removed; anything else is left for a person to see.
 *
 * @param  array  $paths
 * @param  string $keep  The folder to keep.
 * @return void
 */
function g2ml_switchRemoveOtherPrevious(array $paths, string $keep): void
{
    $names = @scandir($paths['previous']); // What is there.

    if ($names === false) // Cannot be read.
    {
        return; // Nothing to do.
    }

    foreach ($names as $name) // Each entry.
    {
        if ($name === $keep || !g2ml_switchIsReleaseName($name)) // The one kept, or not a name this code gives.
        {
            continue; // Left alone.
        }

        g2ml_switchRemoveTree($paths['previous'] . DIRECTORY_SEPARATOR . $name); // Removed (a link is removed itself, never followed).
    }
}

// ============================================================================
// 🩹 Recovery: the next request finds a half-done job
// ============================================================================

/**
 * Finish or reverse a job left by a request that stopped. Call with the lock
 * held.
 *
 * @param  string $copyRoot
 * @param  array  $options  Tests only.
 * @return array  A result. data['acted'] says whether anything was done.
 */
function g2ml_switchRecoverLocked(string $copyRoot, array $options = array()): array
{
    $paths = g2ml_switchPaths($copyRoot); // The places.

    if (!g2ml_switchExists($paths['journal'])) // No job.
    {
        return g2ml_switchResult(true, '', 'No swap was left part-way.', array('acted' => false)); // Nothing to do.
    }

    $journal = g2ml_switchReadRecord($paths['journal']); // The journal.

    if (!is_array($journal) || !g2ml_switchJournalIsValid($journal)) // Not one this code can act on.
    {
        // When unsure, change nothing: no site file is moved. The journal is
        // set aside under a new name (kept for a person to read), so this is
        // said once in the log rather than on every request.
        $aside = $paths['work'] . DIRECTORY_SEPARATOR . 'switch-damaged-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(2)) . '.json'; // A name of its own.
        @rename($paths['journal'], $aside); // Set aside.
        g2ml_switchLog('a swap journal (_upgrade/switch.json) could not be read, so no site file was moved. It was kept as ' . basename($aside) . '. A person should check the site\'s folders (docs/DEPLOYMENT.md, "If the update button stops part-way").'); // Loud, once.
        return g2ml_switchResult(false, 'journal-damaged', 'A swap was left part-way and its journal cannot be read, so no site file was moved. A person must check the folders by hand (docs/DEPLOYMENT.md, "If the update button stops part-way").', array('acted' => false, 'aside' => basename($aside))); // When unsure, change nothing.
    }

    if ($journal['state'] === 'switched') // The check had passed; only tidying was left.
    {
        $finished = g2ml_switchFinish($paths, $journal); // Finished.
        $finished['data']['acted'] = true; // Something was done.
        return $finished; // The answer.
    }

    // Any other state: the swap was not confirmed, so the old files go back.
    $undone = g2ml_switchUndo($paths, $journal, $options, 'the request doing it stopped part-way (state "' . $journal['state'] . '")'); // Put back.
    $undone['data']['acted'] = true; // Something was done (or tried).

    return $undone; // The answer.
}

/**
 * The damaged journals set aside by g2ml_switchRecoverLocked(). While any is
 * there, no new swap or rollback starts: the folders may be half swapped, and
 * a person must look first (then delete the file).
 *
 * @param  array $paths
 * @return array<int, string>  Their names.
 */
function g2ml_switchDamagedJournals(array $paths): array
{
    $found = array(); // Names found.
    $names = @scandir($paths['work']); // What is in _upgrade.

    if ($names === false) // Cannot be read.
    {
        return $found; // Nothing known.
    }

    foreach ($names as $name) // Each entry.
    {
        if (preg_match('/^switch-damaged-[0-9]{8}-[0-9]{6}-[0-9a-f]{4}\.json$/D', $name) === 1) // One set aside.
        {
            $found[] = $name; // Noted.
        }
    }

    return $found; // The names.
}

/**
 * Finish or reverse a job left part-way, taking the lock first. When another
 * request holds the lock (the job is still running), nothing is done.
 *
 * @param  string $copyRoot
 * @param  array  $options  Tests only.
 * @return array  A result. reason 'busy' when another request holds the lock.
 */
function g2ml_switchRecover(string $copyRoot, array $options = array()): array
{
    $paths = g2ml_switchPaths($copyRoot); // The places.

    if (!g2ml_switchExists($paths['journal'])) // No job (the common case: one look at the disk).
    {
        return g2ml_switchResult(true, '', 'No swap was left part-way.', array('acted' => false)); // Nothing to do.
    }

    $lock = g2ml_switchLockTake($paths); // The lock.

    if ($lock['handle'] === null) // Busy, or no work folder.
    {
        return g2ml_switchResult(false, $lock['reason'], 'Another request is working on an update; nothing was changed.', array('acted' => false)); // Left alone.
    }

    try // The lock is let go however this ends.
    {
        $result = g2ml_switchRecoverLocked($copyRoot, $options); // The work.
    }
    finally
    {
        g2ml_switchLockRelease($lock['handle']); // Let go.
    }

    return $result; // The answer.
}

/**
 * Called first by every page and by the setup wizard. Almost always it only
 * looks for one file. When it finds a job left part-way and finishes or
 * reverses it, this request stops with "try again in a moment" (503), because
 * the files it had already started to use may just have changed.
 *
 * @param  string $copyRoot  The copy's top folder.
 * @return void
 */
function g2ml_switchRecoverForRequest(string $copyRoot): void
{
    $journal = rtrim($copyRoot, '/' . DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . G2ML_SWITCH_JOURNAL; // The journal.

    if (!file_exists($journal) && !is_link($journal)) // No job: the usual case.
    {
        return; // Carry on.
    }

    $result = g2ml_switchRecover($copyRoot); // Finish or reverse it.

    if (!isset($result['data']['acted']) || $result['data']['acted'] !== true) // Nothing done (none, busy, or damaged).
    {
        return; // Carry on with this request.
    }

    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') // Not a web request.
    {
        return; // Nothing to send.
    }

    if (!headers_sent()) // Nothing sent yet.
    {
        http_response_code(503); // Try again.
        header('Retry-After: 5'); // In five seconds.
        header('Cache-Control: no-store, private'); // Never kept.
        header('Content-Type: text/plain; charset=UTF-8'); // A line of text.
    }

    echo 'This site has just finished some work on its files. Please try again in a moment.'; // Plain words.
    exit; // Nothing else runs on files that may just have changed.
}

// ============================================================================
// ⏪ Rollback (shared by the dashboard and the escape hatch)
// ============================================================================

/**
 * Put the kept previous release back. Call with the lock held. The caller
 * makes any checks first (the dashboard checks the live code is still what
 * the swap installed; the escape hatch checks its own record).
 *
 * @param  string        $copyRoot
 * @param  callable|null $check    A self-check after the moves, or null.
 * @param  array         $options  Tests only.
 * @return array  A result.
 */
function g2ml_switchRollbackLocked(string $copyRoot, ?callable $check, array $options = array()): array
{
    $paths = g2ml_switchPaths($copyRoot); // The places.

    $leftover = g2ml_switchRecoverLocked($copyRoot, $options); // A job left part-way is dealt with first.

    if (!$leftover['ok']) // It could not be.
    {
        return $leftover; // Said why.
    }

    if (count(g2ml_switchDamagedJournals($paths)) > 0) // A swap whose journal could not be read.
    {
        return g2ml_switchResult(false, 'journal-damaged', 'An earlier swap left a journal that could not be read, so the folders may be half swapped. A person must check them by hand first (docs/DEPLOYMENT.md, "If the update button stops part-way").'); // Refused.
    }

    $last = g2ml_switchReadRecord($paths['last']); // The last finished job.

    if (!is_array($last) || !isset($last['kind'], $last['id'], $last['previous'], $last['from'], $last['to']) || $last['kind'] !== 'switch' || !is_string($last['previous']) || !g2ml_switchIsReleaseName($last['previous']) || !g2ml_switchPairIsValid($last['from']) || !g2ml_switchPairIsValid($last['to'])) // No swap to go back from.
    {
        return g2ml_switchResult(false, 'rollback-none', 'There is no earlier version to go back to: the last change was not an update made with the install button, or it was already rolled back.'); // Refused.
    }

    $kept = $paths['previous'] . DIRECTORY_SEPARATOR . $last['previous']; // The kept release.

    if (is_link($kept) || !is_dir($kept)) // Gone, or a link.
    {
        return g2ml_switchResult(false, 'rollback-missing', 'The kept earlier version is no longer there.'); // Refused.
    }

    $journal = array( // The plan.
        'schema'      => 1, // This form.
        'id'          => bin2hex(random_bytes(8)), // Its identity.
        'kind'        => 'rollback', // Going back.
        'state'       => 'prepared', // Nothing moved yet.
        'in'          => G2ML_SWITCH_PREVIOUS . '/' . $last['previous'], // The kept release comes in.
        'out'         => G2ML_SWITCH_PREVIOUS . '/' . $last['to']['version'] . '-build' . $last['to']['build'] . '-' . bin2hex(random_bytes(4)), // The current one is kept in its turn.
        'items'       => array(), // Filled in below.
        'from'        => $last['to'], // What is live now.
        'to'          => $last['from'], // What comes back.
        'maintenance' => '', // Not closed yet.
        'hatch'       => '', // No new hatch.
        'stamp'       => false, // The kept note of what arrived comes back with it.
        'startedAt'   => time(), // When.
        'updatedAt'   => time(), // When.
    ); // The plan.

    foreach (g2ml_switchItemNames() as $name) // Each name that may move.
    {
        $old = g2ml_switchExists(g2ml_switchPlace($paths, $journal, 'live', $name)); // Live now?
        $new = g2ml_switchExists(g2ml_switchPlace($paths, $journal, 'in', $name)); // In the kept release?

        if ($old || $new) // Either.
        {
            $journal['items'][] = array('name' => $name, 'old' => $old, 'new' => $new); // It moves.
        }
    }

    $begun = g2ml_switchBegin($paths, $journal, $options); // The journal written and the site closed.

    if (!$begun['ok']) // Not begun (already undone).
    {
        return $begun; // Said why.
    }

    if (!g2ml_switchCarryOn($options, 'begun', 0)) // A test cut the power.
    {
        return g2ml_switchResult(false, 'stopped', 'Stopped after closing the site (test).'); // Dead.
    }

    return g2ml_switchProceed($paths, $journal, $check, $options, array('version' => $last['to']['version'], 'build' => $last['to']['build'])); // Run it.
}

/**
 * Begin a job: write its journal (state 'prepared') and close the site. From
 * here on, a stop of any kind is put right by the next request.
 *
 * @param  array $paths
 * @param  array $journal  State 'prepared'; its 'maintenance' is filled in here.
 * @param  array $options  Tests only.
 * @return array  A result. When it failed, anything done is already undone.
 */
function g2ml_switchBegin(array $paths, array &$journal, array $options): array
{
    if (!g2ml_switchJournalIsValid($journal)) // A plan this code would not accept back.
    {
        return g2ml_switchResult(false, 'journal', 'The swap\'s plan is not valid, so nothing was moved.'); // Refused.
    }

    if (g2ml_switchExists($paths['journal'])) // Another job's journal (the caller deals with leftovers first).
    {
        return g2ml_switchResult(false, 'journal', 'A journal of another swap is still there, so nothing was moved.'); // Refused.
    }

    if (!g2ml_switchSaveJournal($paths, $journal, time())) // Not written.
    {
        @unlink($paths['journal']); // Nothing half-written left behind.
        return g2ml_switchResult(false, 'journal', 'The swap\'s journal could not be written, so nothing was moved.'); // Refused.
    }

    $journal['maintenance'] = g2ml_switchMaintenanceOn($paths, time()); // The site closed.

    if ($journal['maintenance'] === 'failed') // Could not be closed.
    {
        $journal['maintenance'] = ''; // Nothing of ours to lift.
        return g2ml_switchFail($paths, $journal, $options, g2ml_switchResult(false, 'maintenance', 'The site could not be put into maintenance mode, so nothing was moved.')); // Undone.
    }

    if (!g2ml_switchSaveJournal($paths, $journal, time())) // Not written.
    {
        return g2ml_switchFail($paths, $journal, $options, g2ml_switchResult(false, 'journal', 'The swap\'s journal could not be updated, so nothing was moved.')); // Undone.
    }

    return g2ml_switchResult(true, '', 'Begun.'); // Begun.
}

/**
 * Carry on with a begun job: make the outgoing folder with its note, then run
 * the moves, the self-check and the after-steps.
 *
 * @param  array         $paths
 * @param  array         $journal  Begun (g2ml_switchBegin()).
 * @param  callable|null $check
 * @param  array         $options  Tests only.
 * @param  array         $note     The version and build of what goes out.
 * @return array  A result.
 */
function g2ml_switchProceed(array $paths, array &$journal, ?callable $check, array $options, array $note): array
{
    $out = $paths['work'] . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $journal['out']); // The outgoing folder.

    if (!g2ml_switchMakePrivate($paths['previous']) || g2ml_switchExists($out) || !@mkdir($out, 0700)) // Its parent is odd, or it cannot be made new.
    {
        return g2ml_switchFail($paths, $journal, $options, g2ml_switchResult(false, 'previous-folder', 'The folder for keeping the current version could not be made, so nothing was moved.')); // Undone.
    }

    @chmod($out, 0700); // Private.

    if (!g2ml_switchWriteRecord($out . DIRECTORY_SEPARATOR . G2ML_SWITCH_NOTE, $note)) // Which version it keeps.
    {
        return g2ml_switchFail($paths, $journal, $options, g2ml_switchResult(false, 'previous-folder', 'The note of the version being kept could not be written, so nothing was moved.')); // Undone.
    }

    return g2ml_switchRunJob($paths, $journal, $check, $options); // The moves, the check and the after-steps.
}

/**
 * Make sure a folder exists, is a real folder (not a link) and is private.
 *
 * @param  string $path
 * @return bool
 */
function g2ml_switchMakePrivate(string $path): bool
{
    if (is_link($path) || (file_exists($path) && !is_dir($path))) // A link, or a file in the way.
    {
        return false; // Refused.
    }

    if (!is_dir($path) && !@mkdir($path, 0700)) // Missing, and cannot be made.
    {
        return false; // Refused.
    }

    @chmod($path, 0700); // Only the site's own user may look inside.

    return (is_dir($path) && !is_link($path)); // A real folder now.
}

// ============================================================================
// 🚪 The escape hatch
// ============================================================================

/**
 * Write the escape hatch: a small page in the new dashboard's web folder that
 * can put the previous version back without the dashboard working. It loads
 * only a copy of THIS file, kept in _upgrade/escape/, so it does not depend on
 * the new release's code at all.
 *
 * It needs a one-time code (returned here, shown once to the administrator,
 * and stored only as its SHA-256 fingerprint), works for one hour, accepts at
 * most five wrong codes, can only put the previous version back, and then
 * removes itself.
 *
 * @param  array  $paths
 * @param  string $dashboardFolder  The incoming release's Go2My.Link/_admin/public_html.
 * @param  string $relative         Where the hatch will be once live (Go2My.Link/_admin/public_html/recover-<hex>.php).
 * @param  string $switchId         The swap's identity.
 * @param  int    $now
 * @return array  A result. data has 'code' and 'expires'.
 */
function g2ml_switchWriteHatch(array $paths, string $dashboardFolder, string $relative, string $switchId, int $now): array
{
    if (is_link($dashboardFolder) || !is_dir($dashboardFolder)) // No dashboard folder in the release.
    {
        return g2ml_switchResult(false, 'hatch', 'The new release has no dashboard folder for the escape hatch.'); // Refused.
    }

    if (!g2ml_switchMakePrivate($paths['escape'])) // Its own folder.
    {
        return g2ml_switchResult(false, 'hatch', 'The escape hatch\'s folder could not be made.'); // Refused.
    }

    // The running copy of this file (the old, working code) is kept beside the record.
    $library = (string) @file_get_contents(__FILE__); // This file.
    $logger  = (string) @file_get_contents(__DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php'); // The logger this file loads.

    if ($library === '' || $logger === '' || !g2ml_switchWriteFile($paths['hatchLogger'], $logger, 0600) || !g2ml_switchWriteFile($paths['hatchCode'], $library, 0600)) // Not copied.
    {
        return g2ml_switchResult(false, 'hatch', 'The escape hatch\'s own code could not be kept.'); // Refused.
    }

    $code    = bin2hex(random_bytes(16)); // 128 random bits, shown once.
    $expires = $now + G2ML_SWITCH_HATCH_SECONDS; // One hour.
    $record  = array( // What the hatch checks.
        'switchId'   => $switchId, // The swap it belongs to.
        'file'       => $relative, // Where it is once live.
        'codeSha256' => hash('sha256', $code), // Only the fingerprint of the code.
        'expires'    => $expires, // When it stops working.
        'failures'   => 0, // Wrong codes so far.
    ); // The record.

    if (!g2ml_switchWriteRecord($paths['hatch'], $record)) // Not written.
    {
        return g2ml_switchResult(false, 'hatch', 'The escape hatch\'s record could not be written.'); // Refused.
    }

    $page = "<?php\n"
        . "/**\n"
        . " * Go2My.Link escape hatch (#384, U7). Written by the update button on " . gmdate('Y-m-d H:i', $now) . " UTC.\n"
        . " * It can only put the previous version back. It needs the one-time code shown\n"
        . " * when the update was installed, stops working one hour after it was written,\n"
        . " * and removes itself once used. It is safe to delete by hand.\n"
        . " */\n"
        . "\$g2mlEscapeLibrary = " . var_export($paths['hatchCode'], true) . "; // The updater's own code, kept outside the release.\n"
        . "\n"
        . "if (!is_file(\$g2mlEscapeLibrary)) // Gone.\n"
        . "{\n"
        . "    http_response_code(404); // Nothing here.\n"
        . "    exit; // Stop.\n"
        . "}\n"
        . "\n"
        . "require \$g2mlEscapeLibrary; // Load it.\n"
        . "g2ml_switchEscapePage(" . var_export($paths['copy'], true) . ", " . var_export($switchId, true) . "); // Show the page.\n"; // The page.

    $target = $dashboardFolder . DIRECTORY_SEPARATOR . basename($relative); // Where it goes.

    if (g2ml_switchExists($target) || !g2ml_switchWriteFile($target, $page, 0644)) // Taken, or not written.
    {
        @unlink($paths['hatch']); // No record without a page.
        return g2ml_switchResult(false, 'hatch', 'The escape hatch page could not be written.'); // Refused.
    }

    return g2ml_switchResult(true, '', 'The escape hatch is ready.', array('code' => $code, 'expires' => $expires)); // Ready.
}

/**
 * Remove the escape hatch: its page (wherever its folder is now) and record.
 *
 * @param  array  $paths
 * @param  array  $record  The hatch's record.
 * @return void
 */
function g2ml_switchRemoveHatch(array $paths, array $record): void
{
    if (isset($record['file']) && is_string($record['file']) && preg_match('#^Go2My\.Link/_admin/public_html/recover-[0-9a-f]{32}\.php$#D', $record['file']) === 1) // Its place, in the expected shape.
    {
        $candidates = array($paths['copy'] . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $record['file'])); // The live place.
        $names      = @scandir($paths['previous']); // Kept releases (after a rollback its folder is there).

        if ($names !== false) // Readable.
        {
            foreach ($names as $name) // Each one.
            {
                if (g2ml_switchIsReleaseName($name)) // A name this code gives.
                {
                    $candidates[] = $paths['previous'] . DIRECTORY_SEPARATOR . $name . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $record['file']); // The place there.
                }
            }
        }

        foreach ($candidates as $place) // Each place.
        {
            if (is_file($place) || is_link($place)) // There.
            {
                @unlink($place); // Removed.
            }
        }
    }

    @unlink($paths['hatch']); // The record.
}

/**
 * Escape text for a web page.
 *
 * @param  string $text
 * @return string
 */
function g2ml_switchHtml(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); // Safe in a page.
}

/**
 * Send the escape hatch's page and stop.
 *
 * @param  int    $status
 * @param  string $title
 * @param  string $body   HTML, already escaped.
 * @return void
 */
function g2ml_switchEscapeSend(int $status, string $title, string $body): void
{
    if (!headers_sent()) // Nothing sent yet.
    {
        http_response_code($status); // The status.
        header('Content-Type: text/html; charset=UTF-8'); // A page.
        header('Cache-Control: no-store, private'); // Never kept.
        header('X-Robots-Tag: noindex, nofollow'); // Never indexed.
        header('X-Content-Type-Options: nosniff'); // Never guessed as anything else.
        header('X-Frame-Options: DENY'); // Never inside another page.
        header('Referrer-Policy: no-referrer'); // The address is never passed on.
        header("Content-Security-Policy: default-src 'none'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'"); // Nothing loads; forms only here.
    }

    echo '<!DOCTYPE html>' . "\n"; // The page.
    // "color-scheme" lets the browser draw this unstyled page dark on a dark device (#354).
    echo '<html lang="en-GB"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light dark"><meta name="robots" content="noindex, nofollow"><title>' . g2ml_switchHtml($title) . ' - Go2My.Link</title></head>' . "\n"; // Its head.
    echo '<body><main><h1>' . g2ml_switchHtml($title) . '</h1>' . "\n" . $body . "\n" . '</main></body></html>' . "\n"; // Its body.
}

/**
 * The escape hatch's page: a form for the one-time code, and the rollback.
 * Uses only this file. Ends the request.
 *
 * @param  string $copyRoot  The copy's top folder (written into the page).
 * @param  string $switchId  The swap the hatch belongs to (written into the page).
 * @param  array  $options   Tests only.
 * @return void
 */
function g2ml_switchEscapePage(string $copyRoot, string $switchId, array $options = array()): void
{
    $paths  = g2ml_switchPaths($copyRoot); // The places.
    $record = g2ml_switchReadRecord($paths['hatch']); // The hatch's record.
    $now    = time(); // The time.

    if (!is_array($record) || !isset($record['switchId'], $record['codeSha256'], $record['expires'], $record['failures']) || $record['switchId'] !== $switchId || !is_int($record['expires']) || !is_int($record['failures']) || !is_string($record['codeSha256'])) // Not this hatch's record.
    {
        g2ml_switchEscapeSend(404, 'Not available', '<p>This page is no longer available.</p>'); // Nothing here.
        return; // Done.
    }

    if ($record['expires'] <= $now) // Its hour is over.
    {
        g2ml_switchRemoveHatch($paths, $record); // Removed.
        g2ml_switchEscapeSend(404, 'Not available', '<p>This page stopped working one hour after the update and has now been removed. Use the steps in the guide instead (docs/DEPLOYMENT.md, "Going back by hand").</p>'); // Said.
        return; // Done.
    }

    $method = ''; // The request's method.

    if (isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD'])) // Sent.
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD']); // Read it.
    }

    $form = '<p>The update installed at most an hour ago can be undone here: the previous version\'s files are put back. The database is not changed.</p>'
        . '<form method="post" action=""><p><label for="code">The one-time code shown when the update was installed</label><br>'
        . '<input type="text" id="code" name="code" autocomplete="off" spellcheck="false" required="required" size="40"></p>'
        . '<p><button type="submit">Put the previous version back</button></p></form>'; // The form.

    if ($method !== 'POST') // Looking, not asking.
    {
        g2ml_switchEscapeSend(200, 'Go back to the previous version', $form); // The form.
        return; // Done.
    }

    $code = ''; // The code sent.

    if (isset($_POST['code']) && is_string($_POST['code'])) // Sent as text.
    {
        $code = strtolower(trim(substr($_POST['code'], 0, 100))); // Tidied.
    }

    if (!hash_equals($record['codeSha256'], hash('sha256', $code))) // Wrong.
    {
        $record['failures']++; // Counted.

        if ($record['failures'] >= G2ML_SWITCH_HATCH_MAX_FAILURES) // Too many.
        {
            g2ml_switchRemoveHatch($paths, $record); // Removed.
            g2ml_switchLog('the escape hatch removed itself after ' . G2ML_SWITCH_HATCH_MAX_FAILURES . ' wrong codes.'); // Recorded.
            g2ml_switchEscapeSend(403, 'Removed', '<p>Too many wrong codes. This page has removed itself. Use the steps in the guide instead (docs/DEPLOYMENT.md, "Going back by hand").</p>'); // Said.
            return; // Done.
        }

        g2ml_switchWriteRecord($paths['hatch'], $record); // Counted on disk.
        g2ml_switchEscapeSend(403, 'Wrong code', '<p>That code is not right. Nothing was changed.</p>' . $form); // Again.
        return; // Done.
    }

    $lock = g2ml_switchLockTake($paths); // The lock.

    if ($lock['handle'] === null) // Busy.
    {
        g2ml_switchEscapeSend(503, 'Busy', '<p>Another request is working on the site\'s files. Nothing was changed. Try again in a minute.</p>'); // Said.
        return; // Done.
    }

    try // The lock is let go however this ends.
    {
        $last = g2ml_switchReadRecord($paths['last']); // The last finished job.

        if (!is_array($last) || !isset($last['id'], $last['kind']) || $last['id'] !== $switchId || $last['kind'] !== 'switch') // The swap this hatch belongs to is not the last one any more.
        {
            g2ml_switchRemoveHatch($paths, $record); // Of no further use.
            g2ml_switchEscapeSend(409, 'Not available', '<p>The site has changed since this update (another update or a rollback), so this page cannot be used. It has removed itself.</p>'); // Said.
            return; // Done.
        }

        $result = g2ml_switchRollbackLocked($copyRoot, null, $options); // Put the previous version back.
    }
    finally
    {
        g2ml_switchLockRelease($lock['handle']); // Let go.
    }

    if (!$result['ok']) // It did not work.
    {
        g2ml_switchLog('the escape hatch could not put the previous version back: ' . $result['message']); // Recorded.
        g2ml_switchEscapeSend(500, 'Not done', '<p>' . g2ml_switchHtml($result['message']) . '</p><p>Use the steps in the guide instead (docs/DEPLOYMENT.md, "Going back by hand").</p>'); // Said.
        return; // Done.
    }

    g2ml_switchRemoveHatch($paths, $record); // Used: removed.
    g2ml_switchLog('the escape hatch put the previous version back.'); // Recorded.
    g2ml_switchEscapeSend(200, 'Done', '<p>The previous version is back. Sign in to the dashboard to check the site. The database was not changed.</p>'); // Said.
}
