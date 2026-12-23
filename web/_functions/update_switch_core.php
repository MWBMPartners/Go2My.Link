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
 * switch keeps copies of both files, and a small guard.php, in
 * _upgrade/escape/ before each job. Three things rely on that:
 *
 *   1. every page (web/_includes/page_init.php) and the setup wizard call
 *      g2ml_switchRecoverForRequest() first. If a swap was cut off part-way
 *      (the host stopped PHP, the power went), the next request finds the
 *      half-done swap and puts the old files back before anything else runs.
 *      Every page entry point loads guard.php even before page_init.php, so
 *      this works when _functions or _includes is the folder missing;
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

/** Requests that try to put right a swap left part-way before it is set aside for a person. */
const G2ML_SWITCH_MAX_RECOVERY_TRIES = 3;

/** The folder, inside _upgrade, where server files that exist nowhere else are kept rather than deleted. */
const G2ML_SWITCH_KEPT = 'kept-server-files';

/** The most entries a carry of server files looks at (far more than a site holds). */
const G2ML_SWITCH_CARRY_MAX_ENTRIES = 200000;

/** The most bytes a carry of server files copies in one go (512 MiB, as U6 allows). */
const G2ML_SWITCH_CARRY_MAX_BYTES = 536870912;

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
        'guard'       => $work . DIRECTORY_SEPARATOR . G2ML_SWITCH_ESCAPE . DIRECTORY_SEPARATOR . 'guard.php', // What every page loads first while a journal is there.
        'tries'       => $work . DIRECTORY_SEPARATOR . 'switch-tries.json', // How many requests tried to put right a swap left part-way.
        'kept'        => $work . DIRECTORY_SEPARATOR . G2ML_SWITCH_KEPT, // Server files kept rather than deleted.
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
 * The disk changes while a swap runs, so asking again can give another answer
 * (the analyser is told so, or it would assume the same answer each time).
 *
 * @phpstan-impure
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

    g2ml_switchForgetCompiledCode(); // The old code is back: PHP must read it again.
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

        // One previous release is kept: the one just moved out. Older ones go,
        // once any server file in them that exists nowhere else is kept aside.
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
 * Before one is removed, any server file in it that exists nowhere else (the
 * live site has no file there, or has an older one) is moved into
 * _upgrade/kept-server-files/ instead of being deleted. A kept release whose
 * note does not say where its server files are is not removed at all.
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

        $folder = $paths['previous'] . DIRECTORY_SEPARATOR . $name; // The old kept release.

        if (is_link($folder)) // A link (never followed).
        {
            @unlink($folder); // The link itself removed.
            continue; // Next.
        }

        $note = g2ml_switchReadRecord($folder . DIRECTORY_SEPARATOR . G2ML_SWITCH_NOTE); // Which version, and where its server files are.

        if (!is_array($note) || !isset($note['servers']) || !g2ml_switchServerRootsAreValid($note['servers'])) // Not known.
        {
            g2ml_switchLog('the kept release _upgrade/previous/' . $name . ' was not removed: it does not say where its server files are, so it may hold some that exist nowhere else. A person may delete it once they have checked.'); // Said.
            continue; // Kept.
        }

        $saved = g2ml_switchKeepUnique($paths, $paths['copy'], $folder, $note['servers'], 'from-' . $name); // Server files that exist nowhere else, kept.

        if (!$saved['ok']) // Not all of them could be kept.
        {
            g2ml_switchLog('the kept release _upgrade/previous/' . $name . ' was not removed: ' . $saved['message']); // Said.
            continue; // Kept.
        }

        g2ml_switchRemoveTree($folder); // Removed (a link inside is removed itself, never followed).
    }
}

// ============================================================================
// 🗄️ The server's own files inside the release folders
// ============================================================================

/**
 * Whether a server file is a PHP script, or a file of rules that changes how
 * the web server or PHP treat files (.htaccess or .user.ini), inside a public
 * web root (a "public_html" folder). Such a file is never carried: the release
 * never holds one among the server files, so one there was put on the server
 * by someone else. update_stage.php's g2ml_updateIsRefusedCarryPath() uses this
 * one rule.
 *
 * @param  string $relative
 * @return bool
 */
function g2ml_switchIsRefusedServerPath(string $relative): bool
{
    $parts = explode('/', strtolower($relative)); // Each part, in small letters.

    if (!in_array('public_html', array_slice($parts, 0, -1), true)) // Not inside a public web root.
    {
        return false; // Carried as usual.
    }

    $name = (string) end($parts); // The file's own name.

    // Apache reads .htaccess in every folder it serves, and PHP reads .user.ini
    // in every folder it runs a script from.
    // 📖 https://httpd.apache.org/docs/2.4/howto/htaccess.html
    // 📖 https://www.php.net/manual/en/configuration.file.per-user.php
    if ($name === '.htaccess' || $name === '.user.ini') // A file of rules.
    {
        return true; // Refused.
    }

    // Every name the web server may run as PHP.
    // 📖 https://www.php.net/manual/en/install.unix.apache2.php
    return (preg_match('/\.(php[0-9]*|phtml|pht|phar)$/D', $name) === 1); // A PHP script.
}

/**
 * Whether a server file is a log the site or PHP keeps writing (error_log, or
 * a name ending .log). update_stage.php's g2ml_updateIsLogPath() uses this.
 *
 * @param  string $relative
 * @return bool
 */
function g2ml_switchIsLogPath(string $relative): bool
{
    $name = strtolower(basename($relative)); // The file's own name.

    if ($name === 'error_log' || str_ends_with($name, '.log')) // A log.
    {
        return true; // Yes.
    }

    return false; // No.
}

/**
 * Whether a list of server items (the protected items found inside the
 * release folders, as U6's g2ml_updatePlanCarry() gives them in 'items') has
 * the expected form: relative paths inside a release folder, nothing odd.
 *
 * @param  mixed $roots
 * @return bool
 */
function g2ml_switchServerRootsAreValid(mixed $roots): bool
{
    if (!is_array($roots) || !array_is_list($roots) || count($roots) > 5000) // Not a list, or far too long.
    {
        return false; // Refused.
    }

    $folders = array_slice(g2ml_switchItemNames(), 0, -2); // The release folders (the two files last are not folders).

    foreach ($roots as $root) // Each item.
    {
        if (!is_array($root) || !isset($root['path'], $root['kind']) || !is_string($root['path']) || !in_array($root['kind'], array('file', 'folder'), true)) // Odd shape.
        {
            return false; // Refused.
        }

        $parts = explode('/', $root['path']); // Its parts.

        if (count($parts) < 2 || !in_array($parts[0], $folders, true)) // Not inside a release folder.
        {
            return false; // Refused.
        }

        foreach ($parts as $part) // Each part.
        {
            if ($part === '' || $part === '.' || $part === '..' || preg_match('/^[A-Za-z0-9._@+~ -]+$/D', $part) !== 1) // Empty, a step up, or an odd character.
            {
                return false; // Refused.
            }
        }
    }

    return true; // Fine.
}

/**
 * Both lists of server items as one, each path once (the first list wins).
 *
 * @param  array $first
 * @param  array $second
 * @return array
 */
function g2ml_switchMergeRoots(array $first, array $second): array
{
    $merged = array(); // Path => item.

    foreach (array($first, $second) as $list) // Each list, in order.
    {
        foreach ($list as $root) // Each item.
        {
            if (!isset($merged[$root['path']])) // Not seen yet.
            {
                $merged[$root['path']] = array('path' => $root['path'], 'kind' => $root['kind']); // Kept.
            }
        }
    }

    ksort($merged); // A fixed order (a folder before what is in it).

    return array_values($merged); // The list.
}

/**
 * Move one server file or folder into _upgrade/kept-server-files/<label>/,
 * where it is kept for a person rather than deleted.
 *
 * @param  array  $paths
 * @param  string $label     Which job or folder it came from.
 * @param  string $relative  Its path inside the copy.
 * @param  string $full      Where it is now.
 * @return bool  True when it was moved.
 */
function g2ml_switchKeepAside(array $paths, string $label, string $relative, string $full): bool
{
    $folder = $paths['kept'] . DIRECTORY_SEPARATOR . $label . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, dirname($relative)); // Its folder there.

    if (!g2ml_switchMakePrivate($paths['kept']) || !g2ml_switchMakeChain($paths['kept'], $label . '/' . dirname($relative))) // Could not be made safely.
    {
        return false; // Not moved.
    }

    $target = $folder . DIRECTORY_SEPARATOR . basename($relative); // Its new name.

    if (g2ml_switchExists($target)) // Already one of that name.
    {
        $target .= '.' . bin2hex(random_bytes(4)); // A name of its own.
    }

    return @rename($full, $target); // Moved.
}

/**
 * Make each folder of a relative path inside a top folder, never through a
 * link. New folders are private.
 *
 * @param  string $top       An existing folder.
 * @param  string $relative  Folders below it ('.' or '' for none).
 * @return bool
 */
function g2ml_switchMakeChain(string $top, string $relative): bool
{
    $place = $top; // Where we are.

    foreach (explode('/', $relative) as $part) // Each folder.
    {
        if ($part === '' || $part === '.') // Nothing.
        {
            continue; // Next.
        }

        if ($part === '..') // A step up.
        {
            return false; // Refused.
        }

        $place .= DIRECTORY_SEPARATOR . $part; // One deeper.

        if (is_link($place) || (file_exists($place) && !is_dir($place))) // A link, or a file in the way.
        {
            return false; // Refused.
        }

        if (!is_dir($place) && !@mkdir($place, 0700)) // Missing, and cannot be made.
        {
            return false; // Refused.
        }
    }

    return true; // Made.
}

/**
 * Bring the server files of one copy of the release folders up to date from
 * another: used before a rollback, so that what the live site wrote since the
 * install (uploads, certificate checks, logs, a changed .htpasswd) comes back
 * with the earlier release. The source is only read. A file is copied when it
 * differs; a file the source no longer has is moved aside into
 * _upgrade/kept-server-files/ rather than deleted; and a target file that is
 * newer than the source's is moved aside before it is replaced, so nothing
 * newer is ever lost. A PHP script or rule file in a public web root is never
 * copied. A link anywhere stops the job before anything is replaced.
 *
 * @param  array  $paths
 * @param  string $fromRoot  The copy read from (the live site).
 * @param  string $toRoot    The copy written to (the kept release).
 * @param  array  $roots     The server items (see g2ml_switchServerRootsAreValid()).
 * @param  string $label     Which job, for _upgrade/kept-server-files/.
 * @return array  A result. data has 'copied' and 'keptAside' counts.
 */
function g2ml_switchCarryServerFiles(array $paths, string $fromRoot, string $toRoot, array $roots, string $label): array
{
    $state = array('copied' => 0, 'keptAside' => 0, 'entries' => 0, 'bytes' => 0, 'error' => ''); // Progress.

    foreach ($roots as $root) // Each server item.
    {
        if (!g2ml_switchCarryOne($paths, $fromRoot, $toRoot, $root['path'], $root['kind'], $label, $state)) // Stopped.
        {
            return g2ml_switchResult(false, 'carry', 'The server files could not be brought back with the earlier version: ' . $state['error'], array('copied' => $state['copied'], 'keptAside' => $state['keptAside'])); // Refused.
        }
    }

    return g2ml_switchResult(true, '', 'Server files brought up to date: ' . $state['copied'] . ' copied, ' . $state['keptAside'] . ' kept aside.', array('copied' => $state['copied'], 'keptAside' => $state['keptAside'])); // Done.
}

/**
 * Carry one server item (a file, or a folder and everything in it). See
 * g2ml_switchCarryServerFiles().
 *
 * @param  array  $paths
 * @param  string $fromRoot
 * @param  string $toRoot
 * @param  string $relative
 * @param  string $kind      'file' or 'folder', as it was when listed.
 * @param  string $label
 * @param  array  $state     Progress (changed here); 'error' says why it stopped.
 * @return bool  False to stop.
 */
function g2ml_switchCarryOne(array $paths, string $fromRoot, string $toRoot, string $relative, string $kind, string $label, array &$state): bool
{
    $from = $fromRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative); // In the source.
    $to   = $toRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative); // In the target.

    $state['entries']++; // Counted.

    if ($state['entries'] > G2ML_SWITCH_CARRY_MAX_ENTRIES) // Far more than a site holds.
    {
        $state['error'] = 'there are far more server files than expected.'; // Why.
        return false; // Stopped.
    }

    clearstatcache(true, $from); // Ask the disk.
    clearstatcache(true, $to); // Ask the disk.

    if (is_link($from) || is_link($to)) // A link on either side.
    {
        $state['error'] = '"' . $relative . '" is a link. A person should look at it first.'; // Why.
        return false; // Stopped.
    }

    if (!file_exists($from)) // The source no longer has it.
    {
        if (!file_exists($to)) // Nor the target.
        {
            return true; // Nothing to do.
        }

        if (!g2ml_switchKeepAside($paths, $label, $relative, $to)) // Kept aside rather than deleted.
        {
            $state['error'] = '"' . $relative . '" could not be moved aside.'; // Why.
            return false; // Stopped.
        }

        $state['keptAside']++; // Counted.
        return true; // Done.
    }

    if (is_dir($from)) // A folder: make it, then everything in it.
    {
        return g2ml_switchCarryFolder($paths, $fromRoot, $toRoot, $relative, $label, $state); // Done (or stopped).
    }

    if (!is_file($from)) // Neither a file nor a folder (a socket, for example).
    {
        return true; // Left alone.
    }

    if (!g2ml_switchMakeChain($toRoot, dirname($relative))) // The folders it sits in, never through a link.
    {
        $state['error'] = 'the folder for "' . $relative . '" is not usable.'; // Why.
        return false; // Stopped.
    }

    return g2ml_switchCarryFileTo($paths, $from, $to, $relative, $label, $state); // Done (or stopped).
}

/**
 * Carry one server folder and everything in it. See g2ml_switchCarryServerFiles().
 *
 * @param  array  $paths
 * @param  string $fromRoot
 * @param  string $toRoot
 * @param  string $relative
 * @param  string $label
 * @param  array  $state
 * @return bool  False to stop.
 */
function g2ml_switchCarryFolder(array $paths, string $fromRoot, string $toRoot, string $relative, string $label, array &$state): bool
{
    $from = $fromRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative); // In the source.
    $to   = $toRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative); // In the target.

    if (file_exists($to) && !is_dir($to)) // A file where the folder goes.
    {
        if (!g2ml_switchKeepAside($paths, $label, $relative, $to)) // Kept aside rather than deleted.
        {
            $state['error'] = '"' . $relative . '" could not be moved aside.'; // Why.
            return false; // Stopped.
        }

        $state['keptAside']++; // Counted.
    }

    if (!g2ml_switchMakeChain($toRoot, $relative)) // Could not be made safely.
    {
        $state['error'] = 'the folder "' . $relative . '" could not be made.'; // Why.
        return false; // Stopped.
    }

    $names = @scandir($from); // What the source holds.

    if ($names === false) // Cannot be read.
    {
        $state['error'] = '"' . $relative . '" cannot be read.'; // Why.
        return false; // Stopped.
    }

    $there = array(); // Names the source holds.

    foreach ($names as $name) // Each entry.
    {
        if ($name === '.' || $name === '..') // The folder and its parent.
        {
            continue; // Skipped.
        }

        $there[$name] = true; // Noted.

        if (!g2ml_switchCarryOne($paths, $fromRoot, $toRoot, $relative . '/' . $name, 'file', $label, $state)) // Stopped.
        {
            return false; // Stopped.
        }
    }

    $targets = @scandir($to); // What the target holds now.

    if ($targets === false) // Cannot be read.
    {
        $state['error'] = 'the folder "' . $relative . '" in the kept copy cannot be read.'; // Why.
        return false; // Stopped.
    }

    foreach ($targets as $name) // Each entry.
    {
        if ($name === '.' || $name === '..' || isset($there[$name])) // The folder, its parent, or one the source holds.
        {
            continue; // Kept.
        }

        if (!g2ml_switchKeepAside($paths, $label, $relative . '/' . $name, $to . DIRECTORY_SEPARATOR . $name)) // The source no longer has it: kept aside rather than deleted.
        {
            $state['error'] = '"' . $relative . '/' . $name . '" could not be moved aside.'; // Why.
            return false; // Stopped.
        }

        $state['keptAside']++; // Counted.
    }

    $mode = @fileperms($from); // The source's permissions.

    if ($mode !== false) // Known.
    {
        @chmod($to, $mode & 0777); // The same.
    }

    return true; // Done.
}

/**
 * Carry one server file. See g2ml_switchCarryServerFiles().
 *
 * @param  array  $paths
 * @param  string $from
 * @param  string $to
 * @param  string $relative
 * @param  string $label
 * @param  array  $state
 * @return bool  False to stop.
 */
function g2ml_switchCarryFileTo(array $paths, string $from, string $to, string $relative, string $label, array &$state): bool
{
    if (g2ml_switchIsRefusedServerPath($relative)) // A PHP script or rule file in a public web root.
    {
        return true; // Never copied (the kept copy keeps whatever it had).
    }

    if (is_dir($to)) // A folder where the file goes.
    {
        if (!g2ml_switchKeepAside($paths, $label, $relative, $to)) // Kept aside rather than deleted.
        {
            $state['error'] = '"' . $relative . '" could not be moved aside.'; // Why.
            return false; // Stopped.
        }

        $state['keptAside']++; // Counted.
    }

    $size = (int) @filesize($from); // The source's size.

    if (is_file($to) && (int) @filesize($to) === $size && hash_equals((string) @hash_file('sha256', $from), (string) @hash_file('sha256', $to))) // The same already.
    {
        return true; // Nothing to do.
    }

    if (is_file($to) && (int) @filemtime($to) > (int) @filemtime($from)) // The target's copy is newer: never overwritten.
    {
        if (!g2ml_switchKeepAside($paths, $label, $relative, $to)) // Kept aside first.
        {
            $state['error'] = '"' . $relative . '" could not be moved aside.'; // Why.
            return false; // Stopped.
        }

        $state['keptAside']++; // Counted.
    }

    $state['bytes'] += $size; // Added up.

    if ($state['bytes'] > G2ML_SWITCH_CARRY_MAX_BYTES) // Far more than expected.
    {
        $state['error'] = 'the server files add up to more than ' . G2ML_SWITCH_CARRY_MAX_BYTES . ' bytes. A person should look at them.'; // Why.
        return false; // Stopped.
    }

    $temporary = $to . '.' . bin2hex(random_bytes(4)) . '.g2ml-carry'; // Written beside it first.

    if (!@copy($from, $temporary)) // Not copied.
    {
        @unlink($temporary); // Tidied.
        $state['error'] = '"' . $relative . '" could not be copied.'; // Why.
        return false; // Stopped.
    }

    $mode = @fileperms($from); // The source's permissions.

    if ($mode !== false) // Known.
    {
        @chmod($temporary, $mode & 0777); // The same.
    }

    @touch($temporary, (int) @filemtime($from)); // The same time, so it is not later taken for newer.

    if (!@rename($temporary, $to)) // Could not be put in place.
    {
        @unlink($temporary); // Tidied.
        $state['error'] = '"' . $relative . '" could not be put in place.'; // Why.
        return false; // Stopped.
    }

    $state['copied']++; // Counted.

    return true; // Done.
}

/**
 * Before a kept release is removed: move into _upgrade/kept-server-files/ any
 * of its server files that exist nowhere else, that is, the live site has no
 * file at that place, or has one that differs and is older.
 *
 * @param  array  $paths
 * @param  string $liveRoot
 * @param  string $folder  The kept release.
 * @param  array  $roots   Its server items (from its note).
 * @param  string $label
 * @return array  A result.
 */
function g2ml_switchKeepUnique(array $paths, string $liveRoot, string $folder, array $roots, string $label): array
{
    $work = array(); // Relative paths still to look at.

    foreach ($roots as $root) // Each server item.
    {
        $work[] = $root['path']; // To look at.
    }

    $seen = 0; // Entries looked at.

    while (count($work) > 0) // Until everything is looked at.
    {
        $relative = array_shift($work); // The next one.
        $here     = $folder . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative); // In the kept release.
        $live     = $liveRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative); // On the live site.

        $seen++; // Counted.

        if ($seen > G2ML_SWITCH_CARRY_MAX_ENTRIES) // Far too many.
        {
            return g2ml_switchResult(false, 'keep', 'it holds far more server files than expected.'); // Refused.
        }

        clearstatcache(true, $here); // Ask the disk.

        if (is_link($here)) // A link (never followed).
        {
            continue; // Removed with the folder.
        }

        if (is_dir($here)) // A folder: look inside.
        {
            $names = @scandir($here); // What it holds.

            if ($names === false) // Cannot be read.
            {
                return g2ml_switchResult(false, 'keep', '"' . $relative . '" in it cannot be read.'); // Refused.
            }

            foreach ($names as $name) // Each entry.
            {
                if ($name !== '.' && $name !== '..') // A real entry.
                {
                    $work[] = $relative . '/' . $name; // Looked at later.
                }
            }

            continue; // Next.
        }

        if (!is_file($here)) // Nothing there.
        {
            continue; // Next.
        }

        $unique = false; // Unless found to be.

        if (is_link($live) || !is_file($live)) // The live site has no file there.
        {
            $unique = true; // The only copy.
        }
        elseif ((int) @filemtime($here) > (int) @filemtime($live) && ((int) @filesize($here) !== (int) @filesize($live) || !hash_equals((string) @hash_file('sha256', $here), (string) @hash_file('sha256', $live)))) // Differs, and is newer.
        {
            $unique = true; // Newer than the live one.
        }

        if ($unique && !g2ml_switchKeepAside($paths, $label, $relative, $here)) // Could not be kept.
        {
            return g2ml_switchResult(false, 'keep', '"' . $relative . '" in it could not be moved to _upgrade/' . G2ML_SWITCH_KEPT . '/.'); // Refused.
        }
    }

    return g2ml_switchResult(true, '', 'Server files that exist nowhere else were kept.'); // Done.
}

/**
 * Ask PHP to read the code files again (after files were swapped, put back or
 * tidied), where the host allows it.
 *
 * @return void
 */
function g2ml_switchForgetCompiledCode(): void
{
    // 📖 https://www.php.net/manual/en/function.opcache-reset.php
    if (function_exists('opcache_reset')) // Allowed on this host.
    {
        @opcache_reset(); // Forget the old code.
    }
}

/**
 * Write the copies every page relies on while a swap is in progress, outside
 * the release folders: this file, the logger it loads, and guard.php (which
 * every page loads first while a journal is there). Written before every job,
 * so a journal is never there without them.
 *
 * @param  array $paths
 * @return bool
 */
function g2ml_switchWriteEscapeCopies(array $paths): bool
{
    if (!g2ml_switchMakePrivate($paths['escape'])) // Its own folder.
    {
        return false; // Refused.
    }

    if (realpath(__FILE__) === realpath($paths['hatchCode'])) // This is the kept copy already (the escape hatch is running).
    {
        return (is_file($paths['hatchLogger']) && g2ml_switchWriteFile($paths['guard'], g2ml_switchGuardText(), 0600)); // The copies are there; the guard written again.
    }

    $library = (string) @file_get_contents(__FILE__); // This file.
    $logger  = (string) @file_get_contents(__DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php'); // The logger this file loads.
    // The one line, at the start of a line, where this file loads the logger.
    $line    = "/^require_once __DIR__ \\. DIRECTORY_SEPARATOR \\. 'log_redaction\\.php'; \\/\\/ g2ml_serverLog\\(\\)\\.$/m"; // How this file loads it.
    $guarded = "if (!function_exists('g2ml_serverLog')) // The kept copy loads the logger only when it is not loaded yet, so it can never be declared twice.\n{\n    require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php'; // g2ml_serverLog().\n}"; // The guarded load.
    $found   = 0; // Lines replaced.

    if ($library !== '' && $logger !== '') // Both read.
    {
        $library = (string) preg_replace_callback($line, function (array $match) use ($guarded): string // The line found.
        {
            return $guarded; // Replaced by the guarded load.
        }, $library, -1, $found); // The kept copy's load, guarded.
    }

    if ($library === '' || $logger === '' || $found !== 1) // Not readable, or not in the expected form.
    {
        return false; // Refused.
    }

    return (g2ml_switchWriteFile($paths['hatchLogger'], $logger, 0600) && g2ml_switchWriteFile($paths['hatchCode'], $library, 0600) && g2ml_switchWriteFile($paths['guard'], g2ml_switchGuardText(), 0600)); // All three written.
}

/**
 * The text of guard.php. Every page entry point loads it first while a swap's
 * journal is there. When the shared folders a page needs are in place, it
 * does nothing, and page_init.php puts the swap right with the code in
 * _functions. When they are not (a swap was cut off while one was moved out),
 * it loads the kept copy of this file, puts the swap right, and always stops
 * the request with "try again in a moment".
 *
 * @return string
 */
function g2ml_switchGuardText(): string
{
    return "<?php\n"
        . "/**\n"
        . " * Go2My.Link update switch guard (#384, U7). Written by the update button; safe to\n"
        . " * delete when _upgrade/switch.json is not there. Needs no file of the release.\n"
        . " */\n"
        . "\n"
        . "\$g2mlGuardRoot  = dirname(__DIR__, 2); // The copy's top folder.\n"
        . "\$g2mlGuardReady = true; // Unless a shared file a page needs is missing.\n"
        . "\n"
        . "foreach (array('_functions/update_switch_core.php', '_functions/log_redaction.php', '_functions/request_input.php', '_includes/page_init.php') as \$g2mlGuardFile) // What every page loads before its own recovery step.\n"
        . "{\n"
        . "    if (!is_file(\$g2mlGuardRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, \$g2mlGuardFile))) // Missing: its folder is being swapped.\n"
        . "    {\n"
        . "        \$g2mlGuardReady = false; // The page cannot load.\n"
        . "    }\n"
        . "}\n"
        . "\n"
        . "if (!\$g2mlGuardReady && is_file(__DIR__ . DIRECTORY_SEPARATOR . 'switch_core.php')) // Put right here, with the kept copy.\n"
        . "{\n"
        . "    require_once __DIR__ . DIRECTORY_SEPARATOR . 'switch_core.php'; // The kept copy of the switch.\n"
        . "    g2ml_switchRecoverForRequest(\$g2mlGuardRoot, true); // Finished or reversed; this request always stops.\n"
        . "}\n"
        . "\n"
        . "unset(\$g2mlGuardRoot, \$g2mlGuardReady, \$g2mlGuardFile); // Tidy up.\n";
}

/**
 * Set a journal aside for a person (it cannot be read, or putting the swap
 * right failed too many times): it is renamed, so no request acts on it
 * again; while it is there no new swap or rollback starts (only the escape
 * hatch may try it again). A hold this swap put on the site is lifted.
 *
 * @param  array      $paths
 * @param  array|null $journal  The journal, when it could be read.
 * @param  string     $why      For the log.
 * @return string  The name it was given.
 */
function g2ml_switchSetAside(array $paths, ?array $journal, string $why): string
{
    $aside = $paths['work'] . DIRECTORY_SEPARATOR . 'switch-damaged-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(2)) . '.json'; // A name of its own.

    @rename($paths['journal'], $aside); // Set aside.
    @unlink($paths['tries']); // The count starts again for any later job.

    // A swap's own hold is lifted (one someone else made is left alone): no
    // request works on the folders now, as the caller holds the lock.
    g2ml_switchMaintenanceOff($paths); // Opened again.

    if (is_array($journal) && isset($journal['id'], $journal['kind'], $journal['from'], $journal['to'])) // Known.
    {
        g2ml_switchWriteRecord($paths['attempt'], array('id' => $journal['id'], 'kind' => $journal['kind'], 'outcome' => 'set-aside', 'from' => $journal['from'], 'to' => $journal['to'], 'why' => $why, 'at' => time())); // For the Updates screen.
    }

    g2ml_switchLog($why . ' The journal was kept as _upgrade/' . basename($aside) . '. A person should check the site\'s folders (docs/DEPLOYMENT.md, "If the update button stops part-way"), then delete it; the escape hatch, while it works, can try once more.'); // Loud, once.

    return basename($aside); // Its name.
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
        $aside = g2ml_switchSetAside($paths, null, 'a swap journal (_upgrade/switch.json) could not be read, so no site file was moved.'); // Set aside.
        return g2ml_switchResult(false, 'journal-damaged', 'A swap was left part-way and its journal cannot be read, so no site file was moved. A person must check the folders by hand (docs/DEPLOYMENT.md, "If the update button stops part-way").', array('acted' => false, 'aside' => $aside)); // When unsure, change nothing.
    }

    if ($journal['state'] === 'switched') // The check had passed; only tidying was left.
    {
        $finished = g2ml_switchFinish($paths, $journal); // Finished.
        g2ml_switchForgetCompiledCode(); // The code in place may have changed.
        $finished['data']['acted'] = true; // Something was done.
        return $finished; // The answer.
    }

    // Count the tries, so a swap that cannot be put right (a folder that may
    // not be written to, for example) does not close the site for ever.
    $tries = g2ml_switchReadRecord($paths['tries']); // Earlier tries.
    $count = 1; // This one.

    if (is_array($tries) && isset($tries['id'], $tries['count']) && $tries['id'] === $journal['id'] && is_int($tries['count'])) // Earlier tries at this job.
    {
        $count = $tries['count'] + 1; // One more.
    }

    g2ml_switchWriteRecord($paths['tries'], array('id' => $journal['id'], 'count' => $count)); // Counted first, in case this request is stopped too.

    // Any other state: the swap was not confirmed, so the old files go back.
    $undone = g2ml_switchUndo($paths, $journal, $options, 'the request doing it stopped part-way (state "' . $journal['state'] . '")'); // Put back.
    g2ml_switchForgetCompiledCode(); // The code in place may have changed.
    $undone['data']['acted'] = true; // Something was done (or tried).

    if ($undone['ok']) // Put right.
    {
        @unlink($paths['tries']); // The count is no longer needed.
        return $undone; // The answer.
    }

    if ($undone['reason'] !== 'stopped' && $count >= G2ML_SWITCH_MAX_RECOVERY_TRIES) // Tried enough: a person must look.
    {
        $aside = g2ml_switchSetAside($paths, $journal, 'a swap left part-way could not be put right after ' . $count . ' tries (' . $undone['message'] . '), so it is no longer tried on every request and the site is open again.'); // Set aside.

        $undone['reason']        = 'recovery-gave-up'; // Why.
        $undone['message']      .= ' After ' . $count . ' tries the journal was set aside as ' . $aside . ' for a person to look at.'; // Said.
        $undone['data']['aside'] = $aside; // Its name.
    }

    return $undone; // The answer.
}

/**
 * Try once more to put right each swap that was set aside because it could not
 * be put right (used by the escape hatch, after its code was checked, with the
 * lock held). A journal that cannot be read is never acted on.
 *
 * @param  string $copyRoot
 * @param  array  $options  Tests only.
 * @return array  A result: ok when none is left set aside.
 */
function g2ml_switchRetrySetAside(string $copyRoot, array $options = array()): array
{
    $paths = g2ml_switchPaths($copyRoot); // The places.

    foreach (g2ml_switchDamagedJournals($paths) as $name) // Each one set aside.
    {
        $file    = $paths['work'] . DIRECTORY_SEPARATOR . $name; // Where it is.
        $journal = g2ml_switchReadRecord($file); // Its contents.

        if (!is_array($journal) || !g2ml_switchJournalIsValid($journal) || g2ml_switchExists($paths['journal'])) // Cannot be read, or another journal is there.
        {
            return g2ml_switchResult(false, 'journal-damaged', 'An earlier swap left a journal that cannot be acted on (_upgrade/' . $name . ').'); // Refused.
        }

        if (!@rename($file, $paths['journal'])) // Not put back.
        {
            return g2ml_switchResult(false, 'journal-damaged', 'The journal of an earlier swap (_upgrade/' . $name . ') could not be picked up again.'); // Refused.
        }

        @unlink($paths['tries']); // A fresh count.

        $result = g2ml_switchRecoverLocked($copyRoot, $options); // Put right (or not).

        if (!$result['ok']) // Still not.
        {
            if (g2ml_switchExists($paths['journal'])) // Not set aside again yet.
            {
                g2ml_switchSetAside($paths, $journal, 'the escape hatch tried once more to put right a swap left part-way, and it still could not be done (' . $result['message'] . ').'); // Set aside again at once.
            }

            return g2ml_switchResult(false, 'still-stuck', 'An earlier update was left part-way and still cannot be put right: ' . $result['message']); // Said.
        }
    }

    return g2ml_switchResult(true, '', 'Nothing is left part-way.'); // Done.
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
 * guard.php passes $stopAlways: it runs only when the shared folders a page
 * needs are missing, so the request cannot carry on whatever happened (and the
 * kept copy of this file it loaded must not meet the site's own copy).
 *
 * @param  string $copyRoot    The copy's top folder.
 * @param  bool   $stopAlways  Stop the request even when nothing was done.
 * @return void
 */
function g2ml_switchRecoverForRequest(string $copyRoot, bool $stopAlways = false): void
{
    $journal = rtrim($copyRoot, '/' . DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . G2ML_SWITCH_JOURNAL; // The journal.

    if (!$stopAlways && !file_exists($journal) && !is_link($journal)) // No job: the usual case.
    {
        return; // Carry on.
    }

    $result = g2ml_switchRecover($copyRoot); // Finish or reverse it (nothing to do when there is no job).

    if (!$stopAlways && (!isset($result['data']['acted']) || $result['data']['acted'] !== true)) // Nothing done (none, busy, or damaged).
    {
        return; // Carry on with this request.
    }

    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') // Not a web request.
    {
        if (!$stopAlways) // The script may carry on.
        {
            return; // Nothing to send.
        }

        fwrite(STDERR, 'Go2My.Link: the site\'s folders are being swapped by the update button. Try again in a moment.' . PHP_EOL); // Said.
        exit(75); // "Try again later" (EX_TEMPFAIL).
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
 * Before anything moves, the server's own files inside the release folders
 * (uploads, certificate checks, logs, .htpasswd and the rest) are brought
 * from the live site into the kept release, so nothing the site wrote since
 * the install is lost (see g2ml_switchCarryServerFiles()). Which items those
 * are comes from the kept release's note, plus $extraRoots (the dashboard
 * measures the live site again with U6's code; the escape hatch cannot).
 *
 * @param  string        $copyRoot
 * @param  callable|null $check       A self-check after the moves, or null.
 * @param  array         $options     Tests only.
 * @param  array         $extraRoots  More server items (see g2ml_switchServerRootsAreValid()).
 * @return array  A result.
 */
function g2ml_switchRollbackLocked(string $copyRoot, ?callable $check, array $options = array(), array $extraRoots = array()): array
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

    $keptNote = g2ml_switchReadRecord($kept . DIRECTORY_SEPARATOR . G2ML_SWITCH_NOTE); // Which version it is, and where its server files are.

    if (!is_array($keptNote) || !isset($keptNote['servers']) || !g2ml_switchServerRootsAreValid($keptNote['servers']) || !g2ml_switchServerRootsAreValid($extraRoots)) // Not known: the server files could not be brought back.
    {
        return g2ml_switchResult(false, 'rollback-servers', 'The kept earlier version does not say where its server files are, so it is not put back automatically (files the site wrote since the install would be lost). Use "Going back by hand" in docs/DEPLOYMENT.md.'); // Refused.
    }

    $roots = g2ml_switchMergeRoots($extraRoots, $keptNote['servers']); // Every server item, each once.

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

    // The site is closed now, so the server files are brought into the kept
    // release as they are this moment.
    $carried = g2ml_switchCarryServerFiles($paths, $paths['copy'], $kept, $roots, 'rollback-' . $journal['id']); // Brought up to date.

    if (!$carried['ok']) // Stopped (nothing has moved yet).
    {
        return g2ml_switchFail($paths, $journal, $options, $carried); // Undone.
    }

    if (!g2ml_switchCarryOn($options, 'carried', 0)) // A test cut the power.
    {
        return g2ml_switchResult(false, 'stopped', 'Stopped after bringing the server files across (test).'); // Dead.
    }

    return g2ml_switchProceed($paths, $journal, $check, $options, array('version' => $last['to']['version'], 'build' => $last['to']['build'], 'servers' => $roots)); // Run it.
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

    if (g2ml_switchMaintenanceRead($paths['maintenance'], time()) === 'other') // Someone else closed the site (the setup wizard running steps, for example).
    {
        return g2ml_switchResult(false, 'site-held', 'The site is in maintenance mode for another reason (the setup wizard may be running database steps). Finish that first; nothing was changed.'); // Refused.
    }

    // The copies every page relies on while the journal is there, written first.
    if (!g2ml_switchWriteEscapeCopies($paths)) // Not written.
    {
        return g2ml_switchResult(false, 'escape', 'The copies of the switching code kept in _upgrade/escape/ could not be written, so nothing was moved.'); // Refused.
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

    if ($journal['maintenance'] === 'other') // Someone else closed it just now.
    {
        return g2ml_switchFail($paths, $journal, $options, g2ml_switchResult(false, 'site-held', 'The site was put into maintenance mode for another reason just now, so nothing was moved.')); // Undone.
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

    clearstatcache(true, $path); // PHP already forgets what it knew after the two changes above; this makes the look below certainly fresh.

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

    // The running copy of this file (the old, working code) and its logger
    // were kept beside the record when the job began (g2ml_switchBegin()).
    if (!is_file($paths['hatchCode']) || !is_file($paths['hatchLogger'])) // Not there.
    {
        return g2ml_switchResult(false, 'hatch', 'The escape hatch\'s own code is not there.'); // Refused.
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
        // A swap that could not be put right was set aside for a person. The
        // person may have fixed the cause (a folder's permissions, for
        // example), so the hatch tries once more to put it right first.
        $retried = g2ml_switchRetrySetAside($copyRoot, $options); // Tried again.

        if (!$retried['ok']) // Still not put right.
        {
            g2ml_switchEscapeSend(500, 'Not done', '<p>' . g2ml_switchHtml($retried['message']) . '</p><p>Nothing more was changed. Use the steps in the guide instead (docs/DEPLOYMENT.md, "Going back by hand").</p>'); // Said.
            return; // Done.
        }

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
