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
 * Go2My.Link — The setup wizard's upgrade and recovery screens (piece W7c of
 * the install and upgrade plan, issue #383)
 * ============================================================================
 *
 * For a site that is already installed, after new files have arrived:
 *
 *   what is waiting -> close the site (only if the steps change existing data
 *   or need it) -> back up (or export in phpMyAdmin) -> run the steps, one
 *   request at a time -> the site opens again.
 *
 * Which screen shows is worked out afresh on every request from the database
 * and the server's files, so closing the browser at any point is safe.
 * Nothing needs scripts: every step is a form with a button, and a request
 * that does part of the work asks the person to press "Continue".
 *
 * Who may be here is decided before this file is used (wizard_access.php). A
 * 'signin', 'unlocked' or 'recovery' session may run the steps. Only a
 * 'signin' session, with the password typed in the last ten minutes, may
 * download a backup.
 *
 * On a test copy (which shares the live database) only the adding steps run:
 * the plan engine sees to that. A test copy never closes the site and never
 * makes or hands out a backup.
 *
 * A BACKUP COUNTS only when it was made while the site has been closed without
 * a break. A small private note (web/_auth_keys/.upgrade_note) keeps which
 * closing that is, so a backup from before the site reopened is never relied
 * on again.
 *
 * Used only by setup/index.php, which provides g2ml_setupE(), g2ml_setupForm()
 * and g2ml_setupLimited().
 *
 * The plan engine is never given its manifest or sqlRoot options here (those
 * are for tests only and must never take anything a person sent).
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #383 (W7c)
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

require_once __DIR__ . DIRECTORY_SEPARATOR . 'install_screens.php'; // The kept run, the private-file writer and the plan engine.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'backup.php'; // Backups (W6).
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'test_gate.php'; // Which test copy an address names.
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'version.php'; // This code's version, and what the upload said.

// Seconds one request may spend starting upgrade steps or backup pieces.
if (!defined('G2ML_UPGRADE_BUDGET_SECONDS')) // Unless a test set it first.
{
    define('G2ML_UPGRADE_BUDGET_SECONDS', 10); // Well inside a shared host's limit.
}

// The most backup pieces one request may do (0: no limit). Tests set it to 1.
if (!defined('G2ML_UPGRADE_MAX_BACKUP_UNITS')) // Unless a test set it first.
{
    define('G2ML_UPGRADE_MAX_BACKUP_UNITS', 0); // No limit.
}

/**
 * One sentence of these screens.
 *
 * @param  string                $key          The last part of the translation key.
 * @param  string                $english      The English.
 * @param  array<string, string> $replacements Values for {names}.
 * @return string  Plain text, not yet escaped.
 */
function g2ml_upgradeText(string $key, string $english, array $replacements = array()): string
{
    return g2ml_wizardText('setup.upgrade_' . $key, $english, $replacements); // A translation when one is loaded.
}

/**
 * Say which code is on this copy: its version and build number, and, when the
 * GitHub upload left a note, when that upload arrived and from where (W9), or,
 * when the update button installed it, when that was (#384 U7).
 *
 * @param  string $copyRoot The copy's top folder.
 * @return string           HTML.
 */
function g2ml_upgradeCodeArrived(string $copyRoot): string
{
    $html  = g2ml_upgradeP(g2ml_upgradeText('code_version', 'Code on this copy: version {version}, build {build}.', array('version' => g2ml_currentVersion(), 'build' => (string) g2ml_currentBuild()))); // From the code itself.
    $stamp = g2ml_buildStampRead($copyRoot); // From the upload's note.

    if ($stamp['commit'] !== '' && $stamp['uploaded'] !== '' && $stamp['via'] === 'install-button') // The update button installed it (#384 U7).
    {
        $html .= g2ml_upgradeP(g2ml_upgradeText('code_installed', 'Last installed with the update button: {time}, commit {commit}.', array('time' => str_replace(array('T', 'Z'), array(' ', ' UTC'), $stamp['uploaded']), 'commit' => substr($stamp['commit'], 0, 12)))); // Said.
    }
    elseif ($stamp['commit'] !== '' && $stamp['branch'] !== '' && $stamp['uploaded'] !== '') // All three are told by the GitHub upload.
    {
        $html .= g2ml_upgradeP(g2ml_upgradeText('code_uploaded', 'Last complete upload from GitHub: {time}, branch {branch}, commit {commit}.', array('time' => str_replace(array('T', 'Z'), array(' ', ' UTC'), $stamp['uploaded']), 'branch' => $stamp['branch'], 'commit' => substr($stamp['commit'], 0, 12)))); // Said.
    }

    return $html; // One or two lines.
}

/**
 * A paragraph.
 *
 * @param  string $text Plain text.
 * @return string
 */
function g2ml_upgradeP(string $text): string
{
    return '<p>' . g2ml_setupE($text) . '</p>'; // Escaped.
}

// ============================================================================
// THE NOTE KEPT BETWEEN REQUESTS
// ============================================================================

/**
 * Where the note is.
 *
 * @param  string $copyRoot The copy's web folder.
 * @return string
 */
function g2ml_upgradeNotePath(string $copyRoot): string
{
    return $copyRoot . DIRECTORY_SEPARATOR . '_auth_keys' . DIRECTORY_SEPARATOR . '.upgrade_note'; // Private, never uploaded.
}

/**
 * The note, with every field present.
 *
 * @param  string $copyRoot The copy's web folder.
 * @return array{since: int, until: int, ours: bool, backup: string, full: bool, tables: array<int, string>, exported: int, removals: int}
 */
function g2ml_upgradeNoteRead(string $copyRoot): array
{
    $note = array('since' => 0, 'until' => 0, 'ours' => false, 'backup' => '', 'full' => false, 'tables' => array(), 'exported' => 0, 'removals' => 0); // Nothing noted.
    $path = g2ml_upgradeNotePath($copyRoot); // The file.

    clearstatcache(true, $path); // Ask the disk.

    if (!is_file($path) || is_link($path)) // No note.
    {
        return $note; // Empty.
    }

    $read = json_decode((string) @file_get_contents($path), true); // Its contents.

    if (!is_array($read)) // Damaged: nothing in it is trusted.
    {
        return $note; // Empty.
    }

    foreach ($note as $name => $empty) // Each field.
    {
        if (isset($read[$name]) && gettype($read[$name]) === gettype($empty)) // Of the right kind.
        {
            $note[$name] = $read[$name]; // Kept.
        }
    }

    return $note; // The note.
}

/**
 * Save the note.
 *
 * @param  string               $copyRoot The copy's web folder.
 * @param  array<string, mixed> $note     The note.
 * @return bool
 */
function g2ml_upgradeNoteSave(string $copyRoot, array $note): bool
{
    return g2ml_installWritePrivate(g2ml_upgradeNotePath($copyRoot), (string) json_encode($note)); // Whole, or not at all.
}

/**
 * Forget the note.
 *
 * @param  string $copyRoot The copy's web folder.
 * @return void
 */
function g2ml_upgradeNoteForget(string $copyRoot): void
{
    $path = g2ml_upgradeNotePath($copyRoot); // The file.

    if (is_file($path)) // There.
    {
        @unlink($path); // Gone.
    }
}

/**
 * Whether the site is closed to visitors now, by either switch.
 *
 * @param  array<string, mixed> $context Keys copyRoot, db, now.
 * @return bool
 */
function g2ml_upgradeClosed(array $context): bool
{
    if (g2ml_maintenanceFlagState(g2ml_maintenanceFlagPath($context['copyRoot']), $context['now'])['state'] === 'on') // The file says so.
    {
        return true; // Closed.
    }

    return (g2ml_maintenanceStoredOn($context['db'], $context['now']) === true); // Or the settings do.
}

/**
 * Whether the closing the note describes is still the same one: the site is
 * closed, and it has not run out since.
 *
 * @param  array<string, mixed> $context Keys copyRoot, db, now.
 * @param  array<string, mixed> $note    The note.
 * @return bool
 */
function g2ml_upgradeSameClosing(array $context, array $note): bool
{
    if ($note['since'] <= 0 || ($note['until'] > 0 && $note['until'] <= $context['now'])) // Never closed, or run out since.
    {
        return false; // Not the same.
    }

    return g2ml_upgradeClosed($context); // Still closed.
}

/**
 * Close the site, or keep it closed for another 30 minutes, and note it. When
 * the site had been open, anything relied on from before is dropped.
 *
 * @param  array<string, mixed> $context Keys copyRoot, db, now.
 * @return bool  False when the site could not be closed.
 */
function g2ml_upgradeClose(array $context): bool
{
    $note = g2ml_upgradeNoteRead($context['copyRoot']); // What was noted.
    $same = g2ml_upgradeSameClosing($context, $note); // Asked before closing.
    $done = g2ml_maintenanceUpgradeStart($context['copyRoot'], $context['db'], $context['now']); // #409.

    if ($done['ok'] !== true) // Not closed.
    {
        return false; // Said by the caller.
    }

    if ($same === false) // A new closing: an earlier backup or export no longer counts.
    {
        $note = array('since' => $context['now'], 'until' => 0, 'ours' => false, 'backup' => '', 'full' => false, 'tables' => array(), 'exported' => 0, 'removals' => 0); // A new note.
    }

    $note['until'] = $done['until']; // When it runs out.

    if ($done['ours'] === true) // Closed by this upgrade.
    {
        $note['ours'] = true; // So it may be opened again at the end.
    }

    return g2ml_upgradeNoteSave($context['copyRoot'], $note); // Kept.
}

// ============================================================================
// WHAT IS WAITING
// ============================================================================

/**
 * Whether these screens may be used here at all.
 *
 * @param  array<string, mixed> $context Keys copyRoot, lockFile, db, testCopy.
 * @return string  '' when they may, otherwise why not (a sentence).
 */
function g2ml_upgradeRefusal(array $context): string
{
    if (!($context['db'] instanceof mysqli)) // Nothing to upgrade.
    {
        return g2ml_upgradeText('no_database', 'The database cannot be reached, so nothing can be checked or run. Check with your host that the database server is working, and that the details in web/_auth_keys/auth_creds.php are right. Never delete that file: it holds the only copy of the keys that unlock the site\'s encrypted data. Then reload this page.'); // What to do.
    }

    if ($context['testCopy'] !== true && g2ml_oldImportLockState($context['lockFile']) !== 'present') // Not a finished installation.
    {
        return g2ml_upgradeText('not_installed', 'The installation on this site has not been finished, so there is nothing to upgrade yet.'); // Said.
    }

    $state = g2ml_planDetectState($context['db'], $context['copyRoot']); // Reads only.

    if ($state['ok'] !== true) // Not readable.
    {
        return $state['message']; // The engine's sentence.
    }

    if ($state['state'] === 'fresh') // Empty.
    {
        return g2ml_upgradeText('empty', 'The database is empty. The wizard will not install over a site that was already installed. Import a backup of the database in phpMyAdmin, then reload this page. Backups made by this wizard are in web/_backups/upgrade on the server for seven days.'); // The way back.
    }

    if (($state['state'] !== 'tracked' && $state['state'] !== 'adoptable') || $state['installing'] !== false) // Not the site, or half built.
    {
        return g2ml_upgradeText('not_built', 'The database does not hold a finished copy of the site, so the wizard will not run anything on it. {why}', array('why' => $state['message'])); // Why.
    }

    return ''; // Fine.
}

/**
 * What the plan engine is told on every call.
 *
 * @param  array<string, mixed> $context Keys copyRoot, testCopy, host.
 * @return array{mode: string, options: array<string, mixed>}
 */
function g2ml_upgradeEngine(array $context): array
{
    $answer = array('mode' => 'upgrade', 'options' => array('maintenanceConfirmed' => true)); // For looking: a pause would be made first.

    if ($context['testCopy'] === true) // Only the adding steps.
    {
        $channel = g2ml_copyChannel($context['copyRoot']); // By folder and marker.

        if (!g2ml_isTestEnvironment($channel)) // Known only by its address.
        {
            $named   = g2ml_testGateHostCopy($context['host']); // The copy the address names.
            $channel = 'alpha'; // Any test name makes the engine as strict.

            if ($named !== null) // Named.
            {
                $channel = $named; // It.
            }
        }

        $answer = array('mode' => 'test-copy', 'options' => array('copyChannel' => $channel)); // The engine then holds to it.
    }

    return $answer; // Both.
}

/**
 * Look at the database and say what is waiting. Changes nothing.
 *
 * @param  array<string, mixed> $context Keys copyRoot, db, testCopy, host.
 * @return array{plan: array<string, mixed>, ownRun: int, waiting: array<int, array<string, mixed>>, done: int, total: int, pending: int, backup: bool, full: bool, tables: array<int, string>, removes: bool, pause: bool}
 */
function g2ml_upgradeLook(array $context): array
{
    $engine  = g2ml_upgradeEngine($context); // The mode.
    $options = $engine['options']; // Its options.
    $kept    = g2ml_installKeptRun(); // What an earlier request left.
    $ownRun  = 0; // This browser's run.

    if ($kept !== null) // A run under way.
    {
        $ownRun            = (int) $kept['runID']; // Its number.
        $options['runID']  = $ownRun; // So it is not called somebody else's.
        $options['resume'] = $kept['resume']; // Where a cut file stopped.
    }

    $plan = g2ml_planBuild($context['db'], $context['copyRoot'], $engine['mode'], $options); // Reads only.
    $look = array('plan' => $plan, 'ownRun' => $ownRun, 'waiting' => array(), 'done' => 0, 'total' => 0, 'pending' => 0, 'backup' => false, 'full' => false, 'tables' => array(), 'removes' => false, 'pause' => false); // So far.

    if ($plan['ok'] !== true) // No plan.
    {
        return $look; // Said by the caller.
    }

    foreach ($plan['items'] as $item) // Each step.
    {
        if ($item['infoOnly'] === true) // Run by a person, never here.
        {
            continue; // Not counted.
        }

        $look['total'] = $look['total'] + 1; // One more.

        if ($item['action'] === 'skip' || $item['action'] === 'report-changed') // Applied.
        {
            $look['done'] = $look['done'] + 1; // One more done.
            continue; // Not waiting.
        }

        $look['waiting'][] = $item; // Listed.

        if (!in_array($item['action'], g2ml_planPendingActions(), true)) // Only recorded, or waiting for live.
        {
            continue; // Nothing of it runs.
        }

        if ($item['existingData'] !== 'untouched' && $context['testCopy'] !== true) // It changes rows that are there.
        {
            $look['backup'] = true; // So they are saved first.

            if (count($item['touches']) === 0) // Which tables is not said.
            {
                $look['full'] = true; // Then all of them.
            }
        }

        if ($item['existingData'] === 'removes' && $context['testCopy'] !== true) // It takes something away.
        {
            $look['removes'] = true; // Ticked for first.
        }
    }

    $look['pending'] = (int) $plan['summary']['pending']; // Waiting to run or be decided.
    $look['tables']  = g2ml_backupTablesForPlan($plan); // What a targeted backup saves.
    $look['pause']   = ($context['testCopy'] !== true && ($look['backup'] === true || $plan['summary']['needsMaintenance'] === true)); // Whether the site closes.

    return $look; // What was found.
}

/**
 * Whether the noted backup may be relied on for what is waiting now.
 *
 * @param  array<string, mixed> $context Keys copyRoot, db, now.
 * @param  array<string, mixed> $note    The note.
 * @param  array<string, mixed> $look    From g2ml_upgradeLook().
 * @return bool
 */
function g2ml_upgradeBackupGood(array $context, array $note, array $look): bool
{
    if ($note['backup'] === '' || g2ml_upgradeSameClosing($context, $note) !== true) // None, or the site was open since.
    {
        return false; // No.
    }

    if ($note['full'] !== true) // Only some tables.
    {
        if ($look['full'] === true || count(array_diff($look['tables'], $note['tables'])) > 0) // Not all that are needed now.
        {
            return false; // No.
        }
    }

    $status = g2ml_backupStatus($context['copyRoot'], $note['backup']); // The backup itself.

    return ($status['status'] === 'complete' && $status['startedAt'] >= $note['since'] && $status['expiresAt'] > $context['now']); // Whole, made since closing, and not old.
}

// ============================================================================
// THE FORMS' WORK
// ============================================================================

/**
 * What a form's handling gives back.
 *
 * @param  int                       $status The HTTP status.
 * @param  string                    $error  A sentence for the person ('' for none).
 * @param  string                    $done   A notice to show after a redirect ('' to stay).
 * @param  array<string, mixed>|null $file   A backup file to send.
 * @return array{status: int, error: string, done: string, file: array<string, mixed>|null}
 */
function g2ml_upgradeAnswer(int $status, string $error, string $done = '', ?array $file = null): array
{
    return array('status' => $status, 'error' => $error, 'done' => $done, 'file' => $file); // The answer.
}

/**
 * The time one request may spend starting work, and the settings that let a
 * piece already started finish.
 *
 * @return float  Seconds.
 */
function g2ml_upgradeBudget(): float
{
    $budget = (float) G2ML_UPGRADE_BUDGET_SECONDS; // Seconds to start new work in.
    $limit  = (int) ini_get('max_execution_time'); // The host's limit (0: none).

    if ($limit > 0 && $limit / 2 < $budget) // A short limit.
    {
        $budget = (float) max(1, intdiv($limit, 2)); // Half of it.
    }

    if (function_exists('set_time_limit')) // The host allows it.
    {
        @set_time_limit(300); // A long statement may finish.
    }

    ignore_user_abort(true); // Closing the page does not stop a piece half way.

    return $budget; // The budget.
}

/**
 * Do the next pieces of the noted backup, on a connection of its own.
 *
 * @param  array<string, mixed> $context Keys copyRoot, creds.
 * @param  string               $runID   The backup.
 * @return array{status: int, error: string, done: string, file: array<string, mixed>|null}
 */
function g2ml_upgradeBackupPiece(array $context, string $runID): array
{
    $own = g2ml_wizardConnect($context['creds']); // A backup changes its connection's settings, so it gets its own.

    if (!($own instanceof mysqli)) // Not reached.
    {
        return g2ml_upgradeAnswer(503, g2ml_upgradeText('backup_connect', 'The database could not be reached for the backup. Please try again.')); // Said.
    }

    $step = g2ml_backupStep($own, $context['copyRoot'], $runID, array('budgetSeconds' => g2ml_upgradeBudget(), 'maxUnits' => G2ML_UPGRADE_MAX_BACKUP_UNITS)); // The next pieces.
    $own->close(); // Done with it.

    if ($step['status'] === 'complete') // All of it.
    {
        g2ml_wizardLog('a database backup was completed'); // Logged.
        return g2ml_upgradeAnswer(200, '', $step['message']); // Said.
    }

    if ($step['status'] === 'running' || $step['status'] === 'busy') // More to do.
    {
        return g2ml_upgradeAnswer(200, '', g2ml_upgradeText('backup_part', 'The backup is part way. Press "Continue the backup".')); // Said.
    }

    return g2ml_upgradeAnswer(500, $step['message']); // Why not.
}

/**
 * Close the site, and start a backup if one was asked for.
 *
 * @param  array<string, mixed> $context Keys copyRoot, creds, db, now, post.
 * @param  array<string, mixed> $look    From g2ml_upgradeLook().
 * @return array{status: int, error: string, done: string, file: array<string, mixed>|null}
 */
function g2ml_upgradePostClose(array $context, array $look): array
{
    $kind = g2ml_installField($context['post'], 'backup'); // 'targeted', 'full' or 'none'.

    if (!in_array($kind, array('targeted', 'full', 'none'), true)) // Not one of these.
    {
        return g2ml_upgradeAnswer(400, g2ml_upgradeText('choose', 'Choose what to back up. Nothing was done.')); // Said.
    }

    if (g2ml_upgradeClose($context) !== true) // Not closed.
    {
        return g2ml_upgradeAnswer(503, g2ml_upgradeText('close_failed', 'The wizard could not close the site, so nothing was started. Check that PHP may write in web/_auth_keys and that the database can be reached, then try again.')); // Said.
    }

    g2ml_wizardLog('the site was closed for an upgrade'); // Logged.

    if ($kind === 'none') // Closed only.
    {
        return g2ml_upgradeAnswer(200, '', g2ml_upgradeText('closed_only', 'The site is closed. Export the database in phpMyAdmin now.')); // Said.
    }

    if ($look['full'] === true) // A step does not say which tables it changes.
    {
        $kind = 'full'; // All of them.
    }

    $own = g2ml_wizardConnect($context['creds']); // Its own connection.

    if (!($own instanceof mysqli)) // Not reached.
    {
        return g2ml_upgradeAnswer(503, g2ml_upgradeText('backup_connect', 'The database could not be reached for the backup. Please try again.')); // Said.
    }

    $started = g2ml_backupStart($own, $context['copyRoot'], $kind, $look['tables']); // Begun after closing.
    $own->close(); // Done with it.

    $note = g2ml_upgradeNoteRead($context['copyRoot']); // Saved by the closing.

    if ($started['status'] !== 'running' && $started['status'] !== 'not-needed') // Not begun.
    {
        return g2ml_upgradeAnswer(500, $started['message']); // Why.
    }

    $note['backup'] = $started['runID']; // Which backup ('' when none was needed).
    $note['full']   = ($kind === 'full'); // What it covers.
    $note['tables'] = $look['tables'];

    if ($started['status'] === 'not-needed') // No table to save yet: the same as saved.
    {
        $note['exported'] = $note['since']; // Nothing is lost by running.
    }

    if (g2ml_upgradeNoteSave($context['copyRoot'], $note) !== true) // Not kept.
    {
        return g2ml_upgradeAnswer(503, g2ml_upgradeText('note_failed', 'The wizard could not write in web/_auth_keys. Nothing was run.')); // Said.
    }

    if ($started['status'] === 'not-needed') // Said by the backup.
    {
        return g2ml_upgradeAnswer(200, '', $started['message']); // Said.
    }

    return g2ml_upgradeBackupPiece($context, $started['runID']); // The first pieces.
}

/**
 * Run the next part of the upgrade.
 *
 * @param  array<string, mixed> $context Keys copyRoot, db, testCopy, host, now, post.
 * @param  array<string, mixed> $look    From g2ml_upgradeLook().
 * @return array{status: int, error: string, done: string, file: array<string, mixed>|null}
 */
function g2ml_upgradePostRun(array $context, array $look): array
{
    $post   = $context['post']; // The form.
    $note   = g2ml_upgradeNoteRead($context['copyRoot']); // What was noted.
    $budget = g2ml_upgradeBudget(); // The time, and the settings.

    if ($look['pause'] === true && $look['backup'] === true && g2ml_upgradeSameClosing($context, $note) !== true) // Data would change on an open site.
    {
        if (g2ml_upgradeClose($context) !== true) // Not closed.
        {
            return g2ml_upgradeAnswer(503, g2ml_upgradeText('close_failed', 'The wizard could not close the site, so nothing was started. Check that PHP may write in web/_auth_keys and that the database can be reached, then try again.')); // Said.
        }

        return g2ml_upgradeAnswer(409, g2ml_upgradeText('closed_first', 'The site was open, so nothing was run. It is closed now. Make a backup (or export the database again), then run the upgrade.')); // Said.
    }

    if ($look['pause'] === true) // Closed for these steps, and kept closed while they run.
    {
        if (g2ml_upgradeClose($context) !== true) // Not closed.
        {
            return g2ml_upgradeAnswer(503, g2ml_upgradeText('close_failed', 'The wizard could not close the site, so nothing was started. Check that PHP may write in web/_auth_keys and that the database can be reached, then try again.')); // Said.
        }

        $note = g2ml_upgradeNoteRead($context['copyRoot']); // As saved.
    }

    // A tick speaks only for the closing its form was made for. A form made before the site was closed
    // (a double click, or one the browser sends again) names another closing, or none, so its ticks are not taken.
    $ticksCount = ($note['since'] > 0 && g2ml_installField($post, 'closing') === (string) $note['since']); // The same closing as now.

    if ($look['backup'] === true) // Saved data is needed first.
    {
        $exported = ($note['since'] > 0 && $note['exported'] === $note['since']); // Ticked already for this closing.

        if ($ticksCount === true && g2ml_installField($post, 'exported') === '1') // Ticked now, for this closing.
        {
            $exported         = true; // Accepted.
            $note['exported'] = $note['since']; // Remembered for "Continue".
        }

        if ($exported !== true && g2ml_upgradeBackupGood($context, $note, $look) !== true) // Neither.
        {
            return g2ml_upgradeAnswer(409, g2ml_upgradeText('need_backup', 'These steps change data that is already there. Make a backup first, or tick that you exported the database after the site was closed. Nothing was run.')); // Said.
        }
    }

    if ($look['removes'] === true) // Something is taken away.
    {
        $agreed = ($note['since'] > 0 && $note['removals'] === $note['since']); // Agreed already for this closing.

        if ($ticksCount === true && g2ml_installField($post, 'removals') === '1') // Ticked now, for this closing.
        {
            $agreed           = true; // Accepted.
            $note['removals'] = $note['since']; // Remembered.
        }

        if ($agreed !== true) // Not agreed.
        {
            return g2ml_upgradeAnswer(409, g2ml_upgradeText('need_removals', 'One of these steps removes data. Tick the box to say you want it to run. Nothing was run.')); // Said.
        }
    }

    if ($look['pause'] === true && g2ml_upgradeNoteSave($context['copyRoot'], $note) !== true) // The ticks, kept.
    {
        return g2ml_upgradeAnswer(503, g2ml_upgradeText('note_failed', 'The wizard could not write in web/_auth_keys. Nothing was run.')); // Said.
    }

    // A person's answers for steps that were cut off and cannot be checked by the wizard.
    $decisions = array(); // Step => decision.

    foreach ($post as $name => $value) // Each field.
    {
        $found = array(); // The match.

        if (preg_match('/^decision_(\d{1,4})$/', (string) $name, $found) === 1 && ($value === 'done' || $value === 'run-again')) // An answer.
        {
            $stepID = g2ml_installField($post, 'step_' . $found[1]); // Which step it is for.

            if ($stepID !== '') // Named.
            {
                $decisions[$stepID] = $value; // The engine uses it only for a step it says needs a person.
            }
        }
    }

    $engine  = g2ml_upgradeEngine($context); // The mode.
    $options = array_merge($engine['options'], array( // What the engine is told.
        'budgetSeconds'        => $budget,
        'maxSteps'             => G2ML_SETUP_MAX_STEPS,
        'maintenanceConfirmed' => ($look['pause'] === true), // True only because the site was closed just above.
        'takeOverStale'        => (g2ml_installField($post, 'take_over') === '1'),
        'personDecisions'      => $decisions,
        'context'              => array('via' => 'wizard'),
        'onRunLock'            => 'g2ml_installRunKeep', // Kept the moment it is held, in case the host kills this request.
    ));
    $kept    = g2ml_installKeptRun(); // What an earlier request left.

    if ($kept !== null) // A run to carry on.
    {
        $options['runID']    = $kept['runID']; // The run.
        $options['runToken'] = $kept['runToken']; // Its secret.
        $options['resume']   = $kept['resume']; // Where a cut file stopped.
    }

    // The session stays open while this runs, so a double click waits its turn (#399).
    $run = g2ml_planRun($context['db'], $context['copyRoot'], $engine['mode'], $options); // The engine.

    if ($run['runToken'] !== '') // The run is still ours.
    {
        g2ml_installRunKeep($run['runID'], $run['runToken'], $run['progress']); // Kept for the next request.
    }
    else
    {
        g2ml_installRunForget(); // Given back or lost.
    }

    if ($run['status'] === 'paused' || $run['status'] === 'phase-done') // More to do.
    {
        return g2ml_upgradeAnswer(200, '', g2ml_upgradeText('part', 'Part of the upgrade is done. Press "Continue the upgrade".')); // Said.
    }

    if (($run['status'] === 'finished' || $run['status'] === 'nothing-to-do') && $run['remaining'] === 0) // All done, and nothing left behind.
    {
        g2ml_wizardLog('the upgrade was finished'); // Logged.
        return g2ml_upgradeFinished($context, $run['message']); // Open again.
    }

    g2ml_wizardLog('the upgrade stopped: ' . $run['status']); // Logged.
    $statuses = array('failed' => 500, 'error' => 503, 'refused' => 409, 'waiting' => 409, 'in-progress' => 409, 'lost-lock' => 409, 'needs-person' => 409); // HTTP statuses.
    $status   = 409; // The usual.

    if (isset($statuses[$run['status']])) // A known one.
    {
        $status = $statuses[$run['status']]; // Its status.
    }

    return g2ml_upgradeAnswer($status, $run['message']); // The engine's plain sentence.
}

/**
 * Nothing waits: open the site again if this upgrade closed it.
 *
 * @param  array<string, mixed> $context Keys copyRoot, db, testCopy, now.
 * @param  string               $message What the engine said.
 * @return array{status: int, error: string, done: string, file: array<string, mixed>|null}
 */
function g2ml_upgradeFinished(array $context, string $message): array
{
    $note = g2ml_upgradeNoteRead($context['copyRoot']); // What was noted.

    if ($context['testCopy'] !== true && $note['ours'] === true) // Closed by this upgrade.
    {
        if (g2ml_maintenanceUpgradeEnd($context['copyRoot'], $context['db'], $context['now']) !== true) // Not opened.
        {
            return g2ml_upgradeAnswer(503, g2ml_upgradeText('open_failed', 'The upgrade is finished, but the wizard could not open the site again. Press "Open the site to visitors now".')); // Said.
        }

        $message = $message . ' ' . g2ml_upgradeText('opened', 'The main site and dashboard are open again.'); // Said.
    }

    g2ml_upgradeNoteForget($context['copyRoot']); // Nothing left to remember.

    return g2ml_upgradeAnswer(200, '', g2ml_upgradeText('finished', 'The upgrade is finished.') . ' ' . $message); // Said.
}

/**
 * The password typed again, so a backup can be downloaded.
 *
 * @param  array<string, mixed> $context Keys db, attemptsFile, address, now, post.
 * @param  array<string, mixed> $grant   The wizard's grant (a sign-in).
 * @return array{status: int, error: string, done: string, file: array<string, mixed>|null}
 */
function g2ml_upgradeReauth(array $context, array $grant): array
{
    $password = g2ml_installField($context['post'], 'admin_password'); // Never logged.

    if ($password === '' || strlen($password) > 4096) // Not filled in.
    {
        return g2ml_upgradeAnswer(400, g2ml_upgradeText('type_password', 'Type your password.')); // Said.
    }

    $reserved = g2ml_wizardAttemptsReserve($context['attemptsFile'], $context['address'], 'password', $context['now']); // Counted before it is checked.

    if ($reserved !== 'ok') // Too many, locked, or the count cannot be kept.
    {
        $message = g2ml_setupLimited($reserved); // The page's words; it sets the status.

        return g2ml_upgradeAnswer((int) http_response_code(), $message); // Said.
    }

    $account = g2ml_wizardAccountFacts($context['db'], (string) $grant['username'], $password, (int) $grant['user_uid']); // Look up and check.

    if ($account['error'] !== false) // The database failed.
    {
        return g2ml_upgradeAnswer(503, g2ml_upgradeText('password_unchecked', 'The password could not be checked just now. Please try again in a few minutes.')); // Said.
    }

    if (g2ml_wizardSignInDecide($account, true) !== '') // No.
    {
        g2ml_wizardLog('a password typed again for a backup was not accepted'); // Logged.

        return g2ml_upgradeAnswer(401, g2ml_upgradeText('password_wrong', 'That password is not right.')); // Said.
    }

    $address = $context['address']; // For the closure.

    g2ml_wizardAttemptsUpdate($context['attemptsFile'], function (array $record) use ($address): array // Under the file lock.
    {
        return g2ml_wizardAttemptsClear($record, $address, 'password'); // That was not a wrong guess.
    }, $context['now']);

    $_SESSION[G2ML_WIZARD_SESSION_KEY]['password_typed_at'] = $context['now']; // Ten minutes of downloads.

    return g2ml_upgradeAnswer(200, '', g2ml_upgradeText('password_ok', 'Password accepted. You can download backups for 10 minutes.')); // Said.
}

/**
 * Handle one of these screens' forms (actions starting "upgrade_"). The page
 * has already checked HTTPS, Origin, the CSRF code and the grant.
 *
 * @param  array<string, mixed> $context Keys copyRoot, lockFile, creds, db, testCopy, host, now, post, attemptsFile, address.
 * @param  array<string, mixed> $grant   The wizard's grant.
 * @param  string               $action  The action.
 * @return array{status: int, error: string, done: string, file: array<string, mixed>|null}
 */
function g2ml_upgradePost(array $context, array $grant, string $action): array
{
    if (!in_array($grant['mode'], array('signin', 'unlocked', 'recovery'), true)) // Not an installation session.
    {
        return g2ml_upgradeAnswer(409, g2ml_upgradeText('not_now', 'That cannot be done now. Nothing was done.')); // Said.
    }

    $refusal = g2ml_upgradeRefusal($context); // Whether this site can be upgraded.

    if ($refusal !== '') // No.
    {
        return g2ml_upgradeAnswer(409, $refusal); // Why.
    }

    if ($action !== 'upgrade_run' && $context['testCopy'] !== false) // Closing and backups belong to the live copy (D-029, D-106).
    {
        return g2ml_upgradeAnswer(403, g2ml_upgradeText('live_only', 'Only the live site can close the site or make and download backups. Nothing was done.')); // Said.
    }

    if ($action === 'upgrade_reauth' || $action === 'upgrade_download') // These need an account.
    {
        if ($grant['mode'] !== 'signin') // A recovery code has none.
        {
            return g2ml_upgradeAnswer(403, g2ml_upgradeText('download_signin', 'Only a signed-in global administrator can download a backup.')); // Said.
        }

        if ($action === 'upgrade_reauth') // The password again.
        {
            return g2ml_upgradeReauth($context, $grant); // Checked.
        }

        $file = g2ml_backupDownloadFile($context['copyRoot'], g2ml_installField($context['post'], 'run'), g2ml_installField($context['post'], 'file'), $grant, array('now' => $context['now'])); // It checks the password's age and the names.

        if ($file['ok'] !== true) // Refused.
        {
            return g2ml_upgradeAnswer(403, $file['message']); // Why.
        }

        g2ml_wizardLog('a backup file was downloaded'); // Logged.

        return g2ml_upgradeAnswer(200, '', '', $file); // Sent by the page.
    }

    $look = g2ml_upgradeLook($context); // What is waiting, read now.

    if ($look['plan']['ok'] !== true) // No plan.
    {
        return g2ml_upgradeAnswer(503, $look['plan']['message']); // Why.
    }

    if ($look['pending'] === 0 && count($look['waiting']) === 0) // Nothing left (a second press, or another tab).
    {
        return g2ml_upgradeFinished($context, ''); // Tidy up and say so.
    }

    if ($action === 'upgrade_run') // The steps.
    {
        return g2ml_upgradePostRun($context, $look);
    }

    if ($action === 'upgrade_close') // Close, perhaps with a backup.
    {
        return g2ml_upgradePostClose($context, $look);
    }

    if ($action === 'upgrade_backup') // The next pieces of a backup.
    {
        $note = g2ml_upgradeNoteRead($context['copyRoot']); // Which one.

        if ($note['backup'] === '' || g2ml_upgradeSameClosing($context, $note) !== true) // None that still counts.
        {
            return g2ml_upgradeAnswer(409, g2ml_upgradeText('backup_stale', 'The site has been open since that backup started, so it is not used. Start a new one.')); // Said.
        }

        if (g2ml_upgradeClose($context) !== true) // Kept closed while it runs.
        {
            return g2ml_upgradeAnswer(503, g2ml_upgradeText('close_failed', 'The wizard could not close the site, so nothing was started. Check that PHP may write in web/_auth_keys and that the database can be reached, then try again.')); // Said.
        }

        return g2ml_upgradeBackupPiece($context, $note['backup']); // Carried on.
    }

    return g2ml_upgradeAnswer(400, g2ml_upgradeText('not_now', 'That cannot be done now. Nothing was done.')); // Not a form of these screens.
}

// ============================================================================
// THE SCREENS
// ============================================================================

/**
 * What a waiting step will do, in a few words.
 *
 * @param  array<string, mixed> $item The plan's item.
 * @return string
 */
function g2ml_upgradeWhat(array $item): string
{
    if ($item['action'] === 'run') // Runs.
    {
        if ($item['existingData'] === 'removes') // Takes something away.
        {
            return g2ml_upgradeText('what_removes', 'Will run. It removes data.'); // Said in words.
        }

        if ($item['existingData'] !== 'untouched') // Changes rows.
        {
            return g2ml_upgradeText('what_changes', 'Will run. It changes data that is there.');
        }

        // A step that leaves the data already there untouched, so the plain "will run" wording is enough.
        return g2ml_upgradeText('what_adds', 'Will run.');
    }

    if ($item['action'] === 'adopt' || $item['action'] === 'record-done') // Only recorded.
    {
        return g2ml_upgradeText('what_record', 'Already in place. It will only be recorded.');
    }

    if ($item['action'] === 'waits-for-live' || $item['action'] === 'blocked') // A test copy.
    {
        return g2ml_upgradeText('what_live', 'Waits for the live site.');
    }

    return $item['reason']; // The engine's sentence.
}

/**
 * The list of backups this copy keeps, with download buttons for a signed-in
 * person.
 *
 * @param  array<string, mixed> $context Keys copyRoot, testCopy, now.
 * @param  array<string, mixed> $grant   The wizard's grant.
 * @return string
 */
function g2ml_upgradeBackupsList(array $context, array $grant): string
{
    if ($context['testCopy'] !== false) // Test copies keep none.
    {
        return ''; // Nothing.
    }

    $complete = array(); // Backups that can be used.

    foreach (g2ml_backupList($context['copyRoot']) as $backup) // Newest first; old ones are removed as it looks.
    {
        if ($backup['status'] === 'complete') // Whole.
        {
            $complete[] = $backup; // Listed.
        }
    }

    if (count($complete) === 0) // None.
    {
        return ''; // Nothing to show.
    }

    $html = '<h3>' . g2ml_setupE(g2ml_upgradeText('backups', 'Backups on the server')) . '</h3>'; // The heading.
    $html .= g2ml_upgradeP(g2ml_upgradeText('backups_about', 'They are in web/_backups/upgrade and are deleted after seven days. Each holds personal data, so keep any copy you download private. To put a table back, import its files in phpMyAdmin in number order.')); // What they are.

    $may = ($grant['mode'] === 'signin' && g2ml_backupDownloadAllowed($grant, $context['now'])); // Password typed recently.

    if ($grant['mode'] === 'signin' && $may !== true) // Signed in, but too long ago.
    {
        $html .= g2ml_setupForm('upgrade_reauth', '<label for="backup-password">' . g2ml_setupE(g2ml_upgradeText('password_label', 'Type your password again to download')) . '</label><input type="password" id="backup-password" name="admin_password" value="" required="required" autocomplete="current-password">', g2ml_upgradeText('password_button', 'Allow downloads'), 'secondary'); // Asked.
    }
    elseif ($grant['mode'] !== 'signin') // A recovery code.
    {
        $html .= g2ml_upgradeP(g2ml_upgradeText('download_by_sftp', 'To download them here, sign in as a global administrator. Otherwise copy them with SFTP or your host\'s file manager.')); // The other way.
    }

    foreach ($complete as $backup) // Each one.
    {
        $when  = gmdate('j F Y, H:i', (int) $backup['startedAt']) . ' UTC'; // When it was made.
        $label = g2ml_upgradeText('backup_of', 'Backup of {when} ({count} files)', array('when' => $when, 'count' => (string) count($backup['files']))); // Its name.
        $html .= '<details><summary>' . g2ml_setupE($label) . '</summary><ul>'; // Folded away: there can be many files.

        foreach ($backup['files'] as $file) // Each file.
        {
            $size  = number_format($file['bytes'] / 1024, 1) . ' KB'; // Its size.
            $html .= '<li>' . g2ml_setupE($file['name'] . ' (' . $size . ')'); // Its name.

            if ($may === true) // A button per file, each with its own words.
            {
                $html .= g2ml_setupForm('upgrade_download', '<input type="hidden" name="run" value="' . g2ml_setupE($backup['runID']) . '"><input type="hidden" name="file" value="' . g2ml_setupE($file['name']) . '">', g2ml_upgradeText('download', 'Download {file}', array('file' => $file['name'])), 'secondary');
            }

            $html .= '</li>'; // End of the file.
        }

        $html .= '</ul></details>'; // End of the backup.
    }

    return $html; // The list.
}

/**
 * The part of the screen that closes the site and saves the data first.
 *
 * @param  array<string, mixed> $context Keys copyRoot, db, now.
 * @param  array<string, mixed> $note    The note.
 * @param  array<string, mixed> $look    From g2ml_upgradeLook().
 * @return array{html: string, ready: bool}  ready: a good backup or an accepted export is there.
 */
function g2ml_upgradeSafetyPart(array $context, array $note, array $look): array
{
    $html   = '<h3>' . g2ml_setupE(g2ml_upgradeText('safety', 'First: close the site and save the data')) . '</h3>'; // The heading.
    $closed = g2ml_upgradeSameClosing($context, $note); // Whether this closing still stands.
    $good   = g2ml_upgradeBackupGood($context, $note, $look); // Whether a backup counts.

    if ($good === true) // Done.
    {
        $html .= g2ml_upgradeP(g2ml_upgradeText('backup_good', 'A backup made since the site was closed is complete. You can run the upgrade.')); // Said.

        return array('html' => $html, 'ready' => true); // Ready.
    }

    if ($closed === true && $note['exported'] === $note['since']) // Ticked before.
    {
        $html .= g2ml_upgradeP(g2ml_upgradeText('export_noted', 'You said the data is saved. You can run the upgrade.')); // Said.

        return array('html' => $html, 'ready' => true); // Ready.
    }

    if ($closed === true && $note['backup'] !== '') // A backup was started in this closing.
    {
        $status = g2ml_backupStatus($context['copyRoot'], $note['backup']); // How far.

        if ($status['status'] === 'running') // Part way.
        {
            $html .= g2ml_upgradeP(g2ml_upgradeText('backup_progress', 'Backup: {done} of {total} tables saved.', array('done' => (string) $status['tablesDone'], 'total' => (string) $status['tablesTotal']))); // In words.
            $html .= '<p><progress max="' . (int) $status['tablesTotal'] . '" value="' . (int) $status['tablesDone'] . '" aria-label="' . g2ml_setupE(g2ml_upgradeText('backup_bar', 'Tables saved')) . '"></progress></p>'; // As a bar.
            $html .= g2ml_setupForm('upgrade_backup', '', g2ml_upgradeText('backup_continue', 'Continue the backup')); // Carry on.

            return array('html' => $html, 'ready' => false); // Not yet.
        }

        $html .= g2ml_upgradeP($status['message']); // Failed, or gone.
    }

    $html .= g2ml_upgradeP(g2ml_upgradeText('safety_about', 'These steps change data that is already there. The main site and dashboard are closed while it is saved and changed. Short links keep working. If nothing happens for 30 minutes the site opens again by itself, and the backup then has to be made again.')); // What will happen.

    $checked = array('targeted' => ' checked="checked"', 'full' => ''); // Only what changes, by default.

    if ($look['plan']['state']['state'] === 'adoptable') // The first upgrade of an older site: everything is wiser.
    {
        $checked = array('targeted' => '', 'full' => ' checked="checked"'); // Full by default.
    }

    $fields = '<fieldset><legend>' . g2ml_setupE(g2ml_upgradeText('what_backup', 'What to back up')) . '</legend>' // The question.
        . '<label><input type="radio" name="backup" value="targeted"' . $checked['targeted'] . '> ' . g2ml_setupE(g2ml_upgradeText('targeted', 'Only the tables these steps change')) . '</label>' // One answer.
        . '<label><input type="radio" name="backup" value="full"' . $checked['full'] . '> ' . g2ml_setupE(g2ml_upgradeText('full', 'Every table (best before a first upgrade)')) . '</label>' // Another.
        . '<label><input type="radio" name="backup" value="none"> ' . g2ml_setupE(g2ml_upgradeText('none', 'Nothing here: close the site and I will export it in phpMyAdmin')) . '</label>' // The third.
        . '</fieldset>';

    if (g2ml_backupRefusedHere(array())) // This copy does not say it is the live one.
    {
        $html  .= g2ml_upgradeP(g2ml_upgradeText('no_backup_here', 'This copy does not say that it is the live site (it has no .g2ml-channel file saying "live"), so the wizard cannot make backups here. Close the site, then export the database in phpMyAdmin.')); // Why.
        $fields = '<input type="hidden" name="backup" value="none">'; // Closing only.
    }

    $html .= g2ml_setupForm('upgrade_close', $fields, g2ml_upgradeText('close_button', 'Close the site and save the data')); // The button.

    return array('html' => $html, 'ready' => false); // Not yet.
}

/**
 * The upgrade and recovery screen.
 *
 * @param  array<string, mixed> $context Keys copyRoot, lockFile, db, testCopy, host, now.
 * @param  array<string, mixed> $grant   The wizard's grant.
 * @return string  Escaped HTML.
 */
function g2ml_upgradeBody(array $context, array $grant): string
{
    $html    = '<h2>' . g2ml_setupE(g2ml_upgradeText('title', 'Upgrade the database')) . '</h2>'; // The heading.
    $html   .= g2ml_upgradeCodeArrived($context['copyRoot']); // Which code is here (W9).
    $refusal = g2ml_upgradeRefusal($context); // Whether it can be upgraded.

    if ($refusal !== '') // No.
    {
        return $html . '<div class="problem">' . g2ml_upgradeP($refusal) . '</div>' . g2ml_upgradeBackupsList($context, $grant); // Why, and any backups.
    }

    $look = g2ml_upgradeLook($context); // What is waiting.

    if ($look['plan']['ok'] !== true) // No plan.
    {
        return $html . '<div class="problem">' . g2ml_upgradeP($look['plan']['message']) . '</div>' . g2ml_upgradeBackupsList($context, $grant); // Why.
    }

    if ($context['testCopy'] === true) // Said first.
    {
        $html .= g2ml_upgradeP(g2ml_upgradeText('test_copy', 'This is a test copy, which shares the live database. It runs only the steps that add things. The rest wait for the live site.')); // The limit.
    }

    $html .= g2ml_upgradeP(g2ml_upgradeText('progress', '{done} of {total} database steps are applied.', array('done' => (string) $look['done'], 'total' => (string) $look['total']))); // In words.
    $html .= '<p><progress max="' . (int) $look['total'] . '" value="' . (int) $look['done'] . '" aria-label="' . g2ml_setupE(g2ml_upgradeText('bar', 'Database steps applied')) . '"></progress></p>'; // As a bar.

    // Steps a person runs on purpose are listed, so nobody forgets them.
    $byHand = array(); // Their files.

    foreach ($look['plan']['items'] as $item) // Each step.
    {
        if ($item['kind'] === 'action' && $item['action'] === 'needs-person') // Still to do by hand.
        {
            $byHand[] = $item['file']; // Named.
        }
    }

    $note = g2ml_upgradeNoteRead($context['copyRoot']); // What was noted.

    if (count($look['waiting']) === 0) // Nothing waits.
    {
        $html .= g2ml_upgradeP(g2ml_upgradeText('up_to_date', 'The database is up to date. There is nothing to run.')); // Said.
    }
    else
    {
        $html .= '<div class="scroll" tabindex="0" role="region" aria-labelledby="upgrade-steps"><table><caption id="upgrade-steps">' . g2ml_setupE(g2ml_upgradeText('waiting', 'Steps waiting')) . '</caption>'; // A table the keyboard can scroll.
        $html .= '<thead><tr><th scope="col">' . g2ml_setupE(g2ml_upgradeText('step', 'Step')) . '</th><th scope="col">' . g2ml_setupE(g2ml_upgradeText('happens', 'What will happen')) . '</th></tr></thead><tbody>'; // The headings.

        foreach ($look['waiting'] as $item) // Each step.
        {
            $html .= '<tr><th scope="row">' . g2ml_setupE($item['file']) . '</th><td>' . g2ml_setupE(g2ml_upgradeWhat($item)) . '</td></tr>'; // One line.
        }

        $html .= '</tbody></table></div>'; // The end.
    }

    $runs = 0; // Steps this copy can still run or record.

    foreach ($look['waiting'] as $item) // Each.
    {
        if ($item['action'] !== 'waits-for-live' && $item['action'] !== 'blocked') // Something to do here.
        {
            $runs = $runs + 1; // Counted.
        }
    }

    if ($runs > 0) // There is work.
    {
        $ready = true; // Unless data must be saved first.

        if ($look['backup'] === true) // It must.
        {
            $safety = g2ml_upgradeSafetyPart($context, $note, $look); // Close and save.
            $html  .= $safety['html'];
            $ready  = $safety['ready'];
        }

        $fields = ''; // The run form's fields.

        if (g2ml_upgradeSameClosing($context, $note)) // The site is closed: say for which closing this form is made.
        {
            $fields .= '<input type="hidden" name="closing" value="' . (int) $note['since'] . '">'; // Its start.
        }

        if ($look['backup'] === true && $ready === false && g2ml_upgradeSameClosing($context, $note)) // Closed, and exporting by hand.
        {
            $fields .= '<label><input type="checkbox" name="exported" value="1"> ' . g2ml_setupE(g2ml_upgradeText('exported', 'I exported the database in phpMyAdmin after the site was closed, and I have the file.')) . '</label>'; // The other route.
            $ready   = true; // The form may be shown.
        }

        if ($ready === true) // The steps may be run.
        {
            if ($look['removes'] === true && !($note['removals'] === $note['since'] && g2ml_upgradeSameClosing($context, $note))) // Not agreed yet.
            {
                $fields .= '<label><input type="checkbox" name="removals" value="1"> ' . g2ml_setupE(g2ml_upgradeText('removals', 'I understand that a step removes data, and I want it to run.')) . '</label>'; // Agreed here.
            }

            $number = 0; // Counts the questions.

            foreach ($look['plan']['summary']['needsPerson'] as $needed) // Steps only a person can settle.
            {
                if ($needed['blocking'] !== true) // Does not stop the run.
                {
                    continue; // Not asked.
                }

                $number  = $number + 1; // The next.
                $fields .= '<fieldset><legend>' . g2ml_setupE($needed['reason']) . '</legend>' // The question.
                    . '<input type="hidden" name="step_' . $number . '" value="' . g2ml_setupE($needed['stepID']) . '">' // Which step.
                    . '<label><input type="radio" name="decision_' . $number . '" value="done"> ' . g2ml_setupE(g2ml_upgradeText('answer_done', 'Done: I checked, and all its changes are there')) . '</label>' // One answer.
                    . '<label><input type="radio" name="decision_' . $number . '" value="run-again"> ' . g2ml_setupE(g2ml_upgradeText('answer_again', 'Run again: I checked, and it is safe to run from its start')) . '</label>' // The other.
                    . '</fieldset>';
            }

            $holder = $look['plan']['lockHolder']; // Who holds the run lock.

            if (is_array($holder) && (int) $holder['runID'] !== $look['ownRun']) // Another run.
            {
                if ($holder['stale'] === true) // It has stopped saying it is working.
                {
                    $fields .= '<label><input type="checkbox" name="take_over" value="1"> ' . g2ml_setupE(g2ml_upgradeText('take_over', 'An earlier run stopped without finishing. Take it over.')) . '</label>'; // A tick.
                }
                else
                {
                    $html .= g2ml_upgradeP(g2ml_upgradeText('other_run', 'A run was working a moment ago. It may be another administrator, or your own earlier try. If nothing else is running, wait 10 minutes and reload this page; you can then take it over.')); // What to do.
                }
            }

            $button = g2ml_upgradeText('run', 'Run the upgrade'); // To start.

            if ($look['ownRun'] > 0) // Under way.
            {
                $button = g2ml_upgradeText('continue', 'Continue the upgrade');
            }

            $html .= g2ml_upgradeP(g2ml_upgradeText('run_about', 'Each press does as much as fits in one request. You can close this page at any time and carry on later.')); // What to expect.
            $html .= g2ml_setupForm('upgrade_run', $fields, $button); // The button.
        }
    }

    if (count($byHand) > 0) // Said last.
    {
        $html .= g2ml_upgradeP(g2ml_upgradeText('by_hand', 'Run by a person on purpose, never by this wizard: {files}.', array('files' => implode(', ', $byHand)))); // Named.
    }

    return $html . g2ml_upgradeBackupsList($context, $grant); // And any backups.
}
