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
 * Go2My.Link — The setup wizard's install screens (piece W7b of the install
 * and upgrade plan, issue #383)
 * ============================================================================
 *
 * The first installation, in this order, one screen at a time:
 *
 *   requirements -> database details -> build the database (many requests, run
 *   by the plan engine) -> first administrator -> [old-data stage, piece W8]
 *   -> finish (the lock file).
 *
 * Which screen shows is worked out afresh on every request from the server's
 * files and the database, so closing the browser at any point is safe. Nothing
 * needs scripts: every step is a form with a button.
 *
 * Who may be here is decided before this file is used (wizard_access.php):
 * the install code gives an 'install' session, which lasts until the first
 * administrator exists. Making that account signs the person in as them, and
 * the last screens then belong to a 'signin' session (or 'unlocked', D-137).
 * An 'unlocked' session has no account: nothing here reads its account number.
 *
 * Used only by setup/index.php, which provides g2ml_setupE() and
 * g2ml_setupForm().
 *
 * The plan engine is always called with the phase named ('install'), and never
 * with its manifest or sqlRoot options (those are for tests only and must
 * never take anything a person sent).
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #383 (W7b)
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

require_once __DIR__ . DIRECTORY_SEPARATOR . 'install_steps.php'; // What each screen does.
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'maintenance.php'; // Closing the site during an installation that brings old data (W5).

// Seconds one request may spend starting database steps.
if (!defined('G2ML_SETUP_BUDGET_SECONDS')) // Unless a test set it first.
{
    define('G2ML_SETUP_BUDGET_SECONDS', 10); // Well inside a shared host's limit.
}

// The most steps one request may run (0: no limit). Tests set it to 1.
if (!defined('G2ML_SETUP_MAX_STEPS')) // Unless a test set it first.
{
    define('G2ML_SETUP_MAX_STEPS', 0); // No limit.
}

// Where the running build is remembered between requests.
if (!defined('G2ML_SETUP_RUN_KEY')) // Unless a test set it first.
{
    define('G2ML_SETUP_RUN_KEY', 'g2ml_wizard_run'); // In the session.
}

/**
 * The file beside this browser's session that remembers its build. The session
 * itself is only saved when a request ends, which a killed request never does.
 *
 * @return string  '' when there is no session or no folder to keep it in.
 */
function g2ml_installRunFile(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) // No session.
    {
        return ''; // Nowhere.
    }

    $folder = (string) session_save_path(); // Where sessions are kept.

    if ($folder === '' || !is_dir($folder)) // No plain folder.
    {
        return ''; // Nowhere.
    }

    return $folder . DIRECTORY_SEPARATOR . 'run_' . hash('sha256', (string) session_id()); // This session's own file.
}

/**
 * Keep the run this browser holds, in its session and at once on disk.
 *
 * @param  int                       $runID  The run.
 * @param  string                    $token  Its secret.
 * @param  array<string, mixed>|null $resume Where a cut file stopped.
 * @return void
 */
function g2ml_installRunKeep(int $runID, #[\SensitiveParameter] string $token, ?array $resume = null): void
{
    $_SESSION[G2ML_SETUP_RUN_KEY] = array('runID' => $runID, 'runToken' => $token, 'resume' => $resume); // For the next request.
    $file = g2ml_installRunFile(); // The copy on disk.

    if ($file !== '' && g2ml_installWritePrivate($file, (string) json_encode($_SESSION[G2ML_SETUP_RUN_KEY])) !== true) // Could not be written.
    {
        g2ml_wizardLog('the running build could not be noted on disk'); // The session copy still works.
    }
}

/**
 * The run this browser holds, or null.
 *
 * @return array{runID: int, runToken: string, resume: array<string, mixed>|null}|null
 */
function g2ml_installKeptRun(): ?array
{
    $kept = null; // Nothing yet.

    if (isset($_SESSION[G2ML_SETUP_RUN_KEY])) // The last request finished and saved it.
    {
        $kept = $_SESSION[G2ML_SETUP_RUN_KEY]; // It.
    }
    else
    {
        $file = g2ml_installRunFile(); // Perhaps a request was killed.

        if ($file !== '' && is_file($file) && !is_link($file)) // Noted on disk.
        {
            $kept = json_decode((string) file_get_contents($file), true); // Read it.
        }
    }

    if (!is_array($kept) || !isset($kept['runID'], $kept['runToken'])) // Nothing usable.
    {
        return null; // None.
    }

    if (!isset($kept['resume'])) // No file was cut part way.
    {
        $kept['resume'] = null; // Said.
    }

    return $kept; // The run.
}

/**
 * Forget the run.
 *
 * @return void
 */
function g2ml_installRunForget(): void
{
    unset($_SESSION[G2ML_SETUP_RUN_KEY]); // From the session.
    $file = g2ml_installRunFile(); // And from disk.

    if ($file !== '' && is_file($file)) // There.
    {
        @unlink($file); // Removed.
    }
}

/**
 * One typed field, or ''.
 *
 * @param  array<string, mixed> $post The form.
 * @param  string               $name The field.
 * @return string
 */
function g2ml_installField(array $post, string $name): string
{
    if (isset($post[$name]) && is_string($post[$name])) // Sent as text.
    {
        return $post[$name]; // It.
    }

    return ''; // Not sent.
}

/**
 * Which install screen fits the server and the database now. Reads only.
 *
 * @param  array<string, mixed> $context Keys copyRoot, creds (from g2ml_wizardCredentials()), db.
 * @return array{stage: string, checks: array<int, array<string, mixed>>, problem: string}
 *         stage: 'requirements', 'database', 'blocked', 'build' or 'admin'.
 */
function g2ml_installStage(array $context): array
{
    $checks = g2ml_installRequirements($context['copyRoot']); // The server.
    $answer = array('stage' => 'requirements', 'checks' => $checks, 'problem' => ''); // Until they pass.

    if (g2ml_installRequirementsMet($checks) !== true) // Something is missing.
    {
        return $answer; // Shown first.
    }

    $answer['stage'] = 'database'; // Next, the details.

    if ($context['creds']['state'] !== 'ready' || !($context['db'] instanceof mysqli)) // No details yet.
    {
        return $answer; // Ask for them.
    }

    if (g2ml_installKeysUsable() !== true) // A file made by hand without real keys.
    {
        $answer['problem'] = 'The credentials file on the server has no encryption keys (or still holds the example ones). Type the database details again and tick the box to replace them; keys will be added.'; // Said.
        return $answer;
    }

    $problem = g2ml_installDatabaseProblem($context['db'], $context['copyRoot'], false); // Look only.

    if ($problem !== '') // Cannot install into it.
    {
        $answer['stage']   = 'blocked'; // Said, with the form to change database.
        $answer['problem'] = $problem; // Why.
        return $answer;
    }

    $state = g2ml_planDetectState($context['db'], $context['copyRoot']); // How far it has got.

    if ($state['state'] === 'fresh' || $state['installing'] === true) // Not finished.
    {
        $answer['stage'] = 'build'; // Build it.
    }
    else
    {
        $answer['stage'] = 'admin'; // Built: make the administrator.
    }

    return $answer;
}

/**
 * Whether the last step (the lock file) is what is left: a built database, no
 * lock, on a live copy. The caller has already checked who is asking.
 *
 * @param  array<string, mixed> $context Keys copyRoot, lockFile, db, testCopy.
 * @return bool
 */
function g2ml_installCanFinish(array $context): bool
{
    if ($context['testCopy'] !== false || !($context['db'] instanceof mysqli)) // Never on a test copy.
    {
        return false; // No.
    }

    if (g2ml_oldImportLockState($context['lockFile']) !== 'absent') // Locked already, or not known.
    {
        return false; // No.
    }

    $state = g2ml_planDetectState($context['db'], $context['copyRoot']); // The database.

    return ($state['ok'] === true && ($state['state'] === 'tracked' || $state['state'] === 'adoptable') && $state['installing'] === false); // Built.
}

/**
 * What a form's handling gives back.
 *
 * @param  int    $status The HTTP status.
 * @param  string $error  A sentence for the person ('' for none).
 * @param  string $done   A notice to show after a redirect ('' to stay on this answer).
 * @return array{status: int, error: string, done: string}
 */
function g2ml_installAnswer(int $status, string $error, string $done = ''): array
{
    return array('status' => $status, 'error' => $error, 'done' => $done); // The answer.
}

/**
 * Save the database details.
 *
 * @param  array<string, mixed> $context Keys copyRoot, credsFile, creds, now.
 * @param  array<string, mixed> $post    The form.
 * @return array{status: int, error: string, done: string}
 */
function g2ml_installPostDatabase(array $context, array $post): array
{
    if (g2ml_installRequirementsMet(g2ml_installRequirements($context['copyRoot'])) !== true) // The server is not ready.
    {
        return g2ml_installAnswer(400, 'The server does not meet the requirements yet. Nothing was saved.'); // Said.
    }

    $typed = array( // The details.
        'host'     => trim(g2ml_installField($post, 'db_host')),
        'port'     => trim(g2ml_installField($post, 'db_port')),
        'name'     => trim(g2ml_installField($post, 'db_name')),
        'user'     => trim(g2ml_installField($post, 'db_user')),
        'password' => g2ml_installField($post, 'db_password'),
    ); // Never logged.

    if ($typed['host'] === '' || $typed['name'] === '' || $typed['user'] === '') // Missing.
    {
        return g2ml_installAnswer(400, 'Fill in the database server, the database name and the user name.'); // Said.
    }

    // A host name, an IP address or "localhost": never a socket path or a "p:" persistent connection.
    if (preg_match('/^[A-Za-z0-9_.-]{1,255}$/', $typed['host']) !== 1 || preg_match('/^[^\x00-\x1F\/\\\\]{1,64}$/', $typed['name']) !== 1 || strlen($typed['user']) > 128 || strlen($typed['password']) > 1024)
    {
        return g2ml_installAnswer(400, 'One of the details has characters that cannot be right. Copy them exactly from your hosting panel.'); // Said.
    }

    if (preg_match('/^[1-9][0-9]{0,4}$/', $typed['port']) !== 1 || (int) $typed['port'] > 65535) // Not a port.
    {
        return g2ml_installAnswer(400, 'The port is a number, usually 3306.'); // Said.
    }

    $typed['port'] = (int) $typed['port']; // As a number.
    $connection    = g2ml_installConnect($typed); // Try them.

    if (!($connection['db'] instanceof mysqli)) // Refused.
    {
        return g2ml_installAnswer(422, $connection['error']); // Said plainly.
    }

    $problem = g2ml_installDatabaseProblem($connection['db'], $context['copyRoot'], true); // Fit to install into?
    $connection['db']->close(); // Done with it.

    if ($problem !== '') // No.
    {
        return g2ml_installAnswer(422, $problem); // Why. Nothing was saved.
    }

    $saved = g2ml_installCredsSave($context['credsFile'], $context['creds'], $typed, g2ml_installField($post, 'replace') === '1', $context['now']); // #324.

    if ($saved['ok'] !== true) // Not saved.
    {
        return g2ml_installAnswer(409, $saved['error']); // Why.
    }

    if ($saved['changed'] !== true) // The file already named this database.
    {
        return g2ml_installAnswer(200, '', 'The credentials file on the server already names that database, so it was left exactly as it was.'); // Said.
    }

    g2ml_wizardLog('the database details were saved'); // Logged.

    $notice = 'The database details are right and have been saved on the server.'; // Said.

    if ($saved['copy'] !== '') // The old file was replaced.
    {
        $notice = $notice . ' The old file was kept as web/_auth_keys/' . $saved['copy'] . '. Once the site works, you can delete that copy (only the copy: never auth_creds.php itself).'; // Where it is.
    }

    return g2ml_installAnswer(200, '', $notice); // Said.
}

/**
 * Run the next part of the database build.
 *
 * @param  array<string, mixed> $context Keys copyRoot, creds, db.
 * @param  array<string, mixed> $post    The form.
 * @return array{status: int, error: string, done: string}
 */
function g2ml_installPostBuild(array $context, array $post): array
{
    $stage = g2ml_installStage($context); // Where things are.

    if ($stage['stage'] === 'admin') // Already built (a second press, or another tab).
    {
        g2ml_installRunForget(); // No run to carry on.
        return g2ml_installAnswer(200, '', 'The database is built.'); // Said.
    }

    if ($stage['stage'] !== 'build') // Something comes first.
    {
        return g2ml_installAnswer(409, 'The database cannot be built yet. Nothing was run.'); // Said.
    }

    $problem = g2ml_installDatabaseProblem($context['db'], $context['copyRoot'], true); // With the text rule put right.

    if ($problem !== '') // Not fit.
    {
        return g2ml_installAnswer(409, $problem); // Why.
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

    $budget = (float) G2ML_SETUP_BUDGET_SECONDS; // Seconds to start new work in.
    $limit  = (int) ini_get('max_execution_time'); // The host's limit (0: none).

    if ($limit > 0 && $limit / 2 < $budget) // A short limit.
    {
        $budget = (float) max(1, intdiv($limit, 2)); // Half of it.
    }

    if (function_exists('set_time_limit')) // The host allows it.
    {
        @set_time_limit(300); // A long statement may finish.
    }

    ignore_user_abort(true); // Closing the page does not stop a step half way.

    // Closed before the first table exists; the file needs no database.
    if (g2ml_installField($post, 'hold_site') === '1' && g2ml_maintenanceStart($context['copyRoot'], null, 'old-import', 0, time()) !== true) // Asked for, and not done.
    {
        return g2ml_installAnswer(503, 'The wizard could not close the site, because it cannot write in web/_auth_keys. Nothing was run.'); // Said.
    }

    // The box was left unticked (or unticked on purpose): do not tick it again by itself on the next screen.
    if (g2ml_installField($post, 'hold_site') === '1') // Ticked.
    {
        unset($_SESSION[G2ML_MAINTENANCE_DECLINED_KEY]); // Wanted.
    }
    elseif (g2ml_maintenanceFlagState(g2ml_maintenanceFlagPath($context['copyRoot']), time())['state'] !== 'on') // Offered and not ticked.
    {
        $_SESSION[G2ML_MAINTENANCE_DECLINED_KEY] = true; // Not wanted.
    }

    $options = array( // What the engine is told.
        'budgetSeconds'        => $budget,
        'maxSteps'             => G2ML_SETUP_MAX_STEPS,
        'phase'                => 'install',
        'maintenanceConfirmed' => true, // There is no site running yet to pause.
        'takeOverStale'        => (g2ml_installField($post, 'take_over') === '1'),
        'personDecisions'      => $decisions,
        'context'              => array('via' => 'installer'),
    );

    $options['onRunLock'] = 'g2ml_installRunKeep'; // Kept the moment it is held, in case the host kills this request.
    $kept                 = g2ml_installKeptRun(); // What an earlier request left.

    if ($kept !== null) // A run to carry on.
    {
        $options['runID']    = $kept['runID']; // The run.
        $options['runToken'] = $kept['runToken']; // Its secret.
        $options['resume']   = $kept['resume']; // Where a cut file stopped.
    }

    // The session stays open while this runs, so a double click waits its turn instead of running beside it (#399).
    $run = g2ml_planRun($context['db'], $context['copyRoot'], 'fresh', $options); // The engine.

    if ($run['runToken'] !== '') // The run is still ours.
    {
        g2ml_installRunKeep($run['runID'], $run['runToken'], $run['progress']); // Kept for the next request.
    }
    else
    {
        g2ml_installRunForget(); // Given back or lost.
    }

    if ($run['status'] === 'paused') // More to do.
    {
        return g2ml_installAnswer(200, '', 'Part of the database is built. Press "Continue" to carry on.'); // Said.
    }

    if ($run['status'] === 'finished' || $run['status'] === 'nothing-to-do') // All done.
    {
        g2ml_wizardLog('the database was built'); // Logged.
        return g2ml_installAnswer(200, '', 'The database is built.'); // Said.
    }

    g2ml_wizardLog('the database build stopped: ' . $run['status']); // Logged.
    $statuses = array('failed' => 500, 'error' => 503, 'refused' => 409, 'waiting' => 409, 'in-progress' => 409, 'lost-lock' => 409); // HTTP statuses.
    $status   = 200; // The usual.

    if (isset($statuses[$run['status']])) // A known one.
    {
        $status = $statuses[$run['status']]; // Its status.
    }

    $message = $run['message']; // The engine's plain sentence.

    // During an installation there is hardly ever anybody else: a build still recorded as running is most likely this person's own.
    if ($run['status'] === 'refused' && is_array($run['holder']) && $run['holder']['stale'] !== true)
    {
        $message = 'A build is still recorded as running. It is most likely your own earlier try (in another window, or before your session ended). Nothing was done. Wait 10 minutes, reload this page, then tick the box to take it over.'; // Said.
    }

    return g2ml_installAnswer($status, $message); // Said.
}

/**
 * Make the first administrator, then sign the person in as them.
 *
 * @param  array<string, mixed> $context Keys copyRoot, creds, db, host, now.
 * @param  array<string, mixed> $post    The form.
 * @return array{status: int, error: string, done: string}
 */
function g2ml_installPostAdmin(array $context, array $post): array
{
    $stage = g2ml_installStage($context); // Where things are.

    if ($stage['stage'] !== 'admin') // The database is not built.
    {
        return g2ml_installAnswer(409, 'The administrator cannot be made yet. Nothing was saved.'); // Said.
    }

    $admin = array( // The details.
        'username'  => trim(g2ml_installField($post, 'admin_username')),
        'email'     => trim(g2ml_installField($post, 'admin_email')),
        'firstName' => trim(g2ml_installField($post, 'admin_first')),
        'lastName'  => trim(g2ml_installField($post, 'admin_last')),
        'password'  => g2ml_installField($post, 'admin_password'),
        'confirm'   => g2ml_installField($post, 'admin_password_confirm'),
    ); // Never logged.

    $problems = g2ml_installAdminProblems($admin); // What is wrong.

    if (count($problems) > 0) // Something.
    {
        return g2ml_installAnswer(422, implode(' ', $problems)); // Said.
    }

    $leakError = g2ml_installLeakedPasswordError($context['db'], $admin['password']); // A leaked password is refused (#351, D-120).

    if ($leakError !== '') // On the list.
    {
        return g2ml_installAnswer(422, $leakError); // Said. Nothing was written or made.
    }

    $files = g2ml_installWriteFiles($context['copyRoot'], $context['host']); // The files first, so the account is never made without them.

    if ($files['ok'] !== true) // A folder is not writable.
    {
        return g2ml_installAnswer(503, implode(' ', $files['errors'])); // Said.
    }

    $made = g2ml_installCreateAdmin($context['db'], $admin); // The account.

    if ($made['ok'] !== true) // Not made.
    {
        return g2ml_installAnswer(409, $made['error']); // Why.
    }

    g2ml_wizardLog('the first global administrator was made (account ' . (string) $made['userUID'] . ')'); // Logged.

    // The password was typed just now, so this is a sign-in; without it the install session would end here.
    if (g2ml_wizardGrant('signin', $made['userUID'], $admin['username'], $context['now'], true) !== true)
    {
        return g2ml_installAnswer(503, 'The account was made, but the wizard could not sign you in. Reload this page and sign in with it.'); // Said.
    }

    return g2ml_installAnswer(200, '', implode(' ', array_merge(array('The administrator account was made, and you are signed in with it. One step is left.'), $files['notices']))); // Said.
}

/**
 * The last step: the lock file.
 *
 * @param  array<string, mixed> $context Keys copyRoot, lockFile, db, testCopy, host, now.
 * @return array{status: int, error: string, done: string}
 */
function g2ml_installPostFinish(array $context): array
{
    if (g2ml_installCanFinish($context) !== true) // Not at this point.
    {
        return g2ml_installAnswer(409, 'That cannot be done now. Nothing was done.'); // Said.
    }

    $files = g2ml_installWriteFiles($context['copyRoot'], $context['host']); // Again, in case one was removed.

    if ($files['ok'] !== true) // A folder is not writable.
    {
        return g2ml_installAnswer(503, implode(' ', $files['errors'])); // Said; no lock.
    }

    if (g2ml_installWriteLock($context['copyRoot'], $context['now']) !== true) // The lock.
    {
        return g2ml_installAnswer(503, 'The lock file could not be written in web/_auth_keys. Check that PHP may write there, then press the button again.'); // Said.
    }

    g2ml_wizardLog('the installation was finished'); // Logged.

    // A site still held for old data: open it when that stage was never started (it is being skipped), or say it is closed.
    $held = g2ml_maintenanceFlagState(g2ml_maintenanceFlagPath($context['copyRoot']), time()); // The switch.

    if ($held['state'] === 'on' && $held['reason'] === 'old-import') // Held by this installation.
    {
        $closed = ' The main site and dashboard are still closed to visitors until the old data passes its check. To open them now, press "Open the site to visitors now".'; // The usual case.

        if (g2ml_installOldImportStarted($context['copyRoot']) === false && g2ml_maintenanceEndImportHold($context['copyRoot'], $context['db']) === true) // Skipped, and opened.
        {
            $closed = ' No old data was being brought across, so the main site and dashboard are now open to visitors.'; // Said.
        }

        $files['notices'][] = trim($closed); // Shown with the rest.
    }

    return g2ml_installAnswer(200, '', implode(' ', array_merge(array('Installation complete. Keep a private copy of web/_auth_keys/auth_creds.php on your own computer.'), $files['notices']))); // Said.
}

/**
 * Whether the old-data stage has been started: it keeps a note once its first
 * test has passed, and Discard removes it.
 *
 * @param  string $copyRoot The copy's web folder.
 * @return bool
 */
function g2ml_installOldImportStarted(string $copyRoot): bool
{
    $note = $copyRoot . DIRECTORY_SEPARATOR . '_auth_keys' . DIRECTORY_SEPARATOR . G2ML_OLD_STAGE_STATE_FILE; // The stage's note.
    clearstatcache(true, $note); // Ask the disk.

    return (file_exists($note) || is_link($note)); // There or not.
}

// ============================================================================
// THE SCREENS
// ============================================================================

/**
 * A labelled field.
 *
 * @param  string $id           The field's id and name.
 * @param  string $label        Its label.
 * @param  string $type         Its type.
 * @param  string $value        Its value ('' for none; never used for passwords).
 * @param  string $autocomplete The browser's hint.
 * @param  bool   $required     Whether it must be filled in.
 * @return string
 */
function g2ml_installInput(string $id, string $label, string $type, string $value, string $autocomplete, bool $required = true): string
{
    $extra = ''; // Extra attributes.

    if ($required === true) // Must be filled in.
    {
        $extra = ' required="required"'; // Said to the browser.
    }

    if ($type === 'password') // Never filled in again.
    {
        $value = ''; // Empty.
    }

    return '<label for="' . g2ml_setupE($id) . '">' . g2ml_setupE($label) . '</label>' // The label.
        . '<input type="' . g2ml_setupE($type) . '" id="' . g2ml_setupE($id) . '" name="' . g2ml_setupE($id) . '" value="' . g2ml_setupE($value) . '" autocomplete="' . g2ml_setupE($autocomplete) . '" spellcheck="false" autocapitalize="off"' . $extra . '>'; // The field.
}

/**
 * The list of what the server has.
 *
 * @param  array<int, array<string, mixed>> $checks From g2ml_installRequirements().
 * @return string
 */
function g2ml_installChecksList(array $checks): string
{
    $html = '<ul>'; // The list.

    foreach ($checks as $check) // Each line.
    {
        $word = 'Missing'; // Said in words, not colour alone.

        if ($check['ok'] === true) // Passed.
        {
            $word = 'OK';
        }
        elseif ($check['required'] !== true) // Advice only.
        {
            $word = 'Note';
        }

        $html = $html . '<li><strong>' . $word . ':</strong> ' . g2ml_setupE($check['label']) . '</li>'; // The line.
    }

    return $html . '</ul>'; // The end.
}

/**
 * The database details form.
 *
 * @param  array<string, mixed> $context Keys creds, post.
 * @return string
 */
function g2ml_installDatabaseForm(array $context): string
{
    $creds  = $context['creds']; // The file, if any.
    $values = array('db_host' => 'localhost', 'db_port' => '3306', 'db_name' => '', 'db_user' => ''); // To start with.

    if ($creds['state'] === 'ready') // Show what the file names (never the password).
    {
        $values = array('db_host' => $creds['host'], 'db_port' => (string) $creds['port'], 'db_name' => $creds['name'], 'db_user' => $creds['user']);
    }

    foreach (array_keys($values) as $name) // What was just typed wins.
    {
        $typed = g2ml_installField($context['post'], $name); // Typed.

        if ($typed !== '') // Given.
        {
            $values[$name] = $typed;
        }
    }

    $fields = g2ml_installInput('db_host', 'Database server', 'text', $values['db_host'], 'off') // Where.
        . g2ml_installInput('db_port', 'Port', 'text', $values['db_port'], 'off') // Which port.
        . g2ml_installInput('db_name', 'Database name', 'text', $values['db_name'], 'off') // Which database.
        . g2ml_installInput('db_user', 'Database user name', 'text', $values['db_user'], 'off') // Who.
        . g2ml_installInput('db_password', 'Database password', 'password', '', 'off', false); // Their password.

    if ($creds['state'] !== 'none') // A file is there already.
    {
        $fields = $fields . '<label for="replace"><input type="checkbox" id="replace" name="replace" value="1"> Replace the details in the existing file (its keys and the lines you added are kept)</label>'; // #324.
    }

    return g2ml_setupForm('setup_database', $fields, 'Check and save'); // The form.
}

/**
 * The build screen: how far it has got, anything a person must decide, and the
 * button.
 *
 * @param  array<string, mixed> $context Keys copyRoot, db.
 * @return string
 */
function g2ml_installBuildScreen(array $context): string
{
    $options = array(); // What the plan is told.
    $ownRun  = 0; // This browser's run.

    $kept = g2ml_installKeptRun(); // What an earlier request left.

    if ($kept !== null) // A run under way.
    {
        $ownRun              = (int) $kept['runID']; // Its number.
        $options['runID']    = $ownRun; // So it is not called somebody else's.
        $options['resume']   = $kept['resume']; // Where a cut file stopped.
    }

    $plan = g2ml_planBuild($context['db'], $context['copyRoot'], 'fresh', $options); // Reads only.

    if ($plan['ok'] !== true) // No plan.
    {
        return '<div class="problem" role="alert"><p>' . g2ml_setupE($plan['message']) . '</p></div>'; // Why.
    }

    $total = 0; // Steps of an installation.
    $done  = 0; // Steps done.

    foreach ($plan['items'] as $item) // Each step.
    {
        if ($item['infoOnly'] === true) // Not part of the build.
        {
            continue;
        }

        $total = $total + 1; // One more.

        if ($item['action'] === 'skip' || $item['action'] === 'report-changed') // Applied.
        {
            $done = $done + 1; // One more done.
        }
    }

    $html = '<h2>Build the database</h2>' // The heading.
        . '<p>' . g2ml_setupE($done . ' of ' . $total . ' steps are done.') . '</p>' // How far.
        . '<p><progress max="' . (int) $total . '" value="' . (int) $done . '" aria-label="Database steps done">' . g2ml_setupE($done . ' of ' . $total) . '</progress></p>' // The same as a bar.
        . '<p>Each press of the button does as much as fits in one request. You can close this page at any time and carry on later.</p>'; // What to expect.

    $fields = ''; // The form's fields.
    $number = 0; // Counts the questions.

    foreach ($plan['summary']['needsPerson'] as $needed) // Steps only a person can settle.
    {
        if ($needed['blocking'] !== true) // Does not stop the build.
        {
            continue;
        }

        $number = $number + 1; // The next.
        $fields = $fields . '<fieldset><legend>' . g2ml_setupE($needed['reason']) . '</legend>' // The question.
            . '<input type="hidden" name="step_' . $number . '" value="' . g2ml_setupE($needed['stepID']) . '">' // Which step.
            . '<label><input type="radio" name="decision_' . $number . '" value="done"> Done: I checked, and all its changes are there</label>' // One answer.
            . '<label><input type="radio" name="decision_' . $number . '" value="run-again"> Run again: I checked, and it is safe to run from its start</label>' // The other.
            . '</fieldset>';
    }

    $holder = $plan['lockHolder']; // Who holds the run lock.

    if (is_array($holder) && (int) $holder['runID'] !== $ownRun) // Another run.
    {
        if ($holder['stale'] === true) // It has stopped saying it is working.
        {
            $fields = $fields . '<label for="take_over"><input type="checkbox" id="take_over" name="take_over" value="1"> An earlier build stopped without finishing. Take it over.</label>'; // A tick.
        }
        else
        {
            $html = $html . '<p>A build was working a moment ago. It is most likely your own earlier try (in another window, or before your session ended). If nothing else is running, wait 10 minutes and reload this page; you can then take it over.</p>'; // What to do.
        }
    }

    $button = 'Build the database'; // To start.

    if ($done > 0) // Already started.
    {
        $button = 'Continue';
    }

    // An installation that brings old data keeps the site closed until the data is in (live-import plan, section 5).
    if (g2ml_maintenanceFlagState(g2ml_maintenanceFlagPath($context['copyRoot']), time())['state'] !== 'on') // Not closed yet.
    {
        $checked = ' checked="checked"'; // Ticked to start with (live-import plan, section 12.7).

        if (isset($_SESSION[G2ML_MAINTENANCE_DECLINED_KEY])) // This person said no already.
        {
            $checked = ''; // Left as they left it.
        }

        $fields = $fields . '<label><input type="checkbox" name="hold_site" value="1"' . $checked . '> ' . g2ml_setupE(g2ml_wizardText('setup.hold_at_build', 'Keep the main site and dashboard closed to visitors until the data from the old service is in. Untick this if you are bringing no old data. Short links are not affected.')) . '</label>'; // A tick.
    }

    return $html . g2ml_setupForm('setup_build', $fields, $button); // The form.
}

/**
 * The first administrator's form.
 *
 * @param  array<string, mixed> $context Keys post.
 * @return string
 */
function g2ml_installAdminScreen(array $context): string
{
    $post   = $context['post']; // What was typed, to fill the form again.
    $fields = g2ml_installInput('admin_username', 'User name', 'text', g2ml_installField($post, 'admin_username'), 'username') // The name.
        . g2ml_installInput('admin_email', 'E-mail address', 'email', g2ml_installField($post, 'admin_email'), 'email') // The address.
        . g2ml_installInput('admin_first', 'First name (optional)', 'text', g2ml_installField($post, 'admin_first'), 'given-name', false) // Names.
        . g2ml_installInput('admin_last', 'Last name (optional)', 'text', g2ml_installField($post, 'admin_last'), 'family-name', false)
        . g2ml_installInput('admin_password', 'Password (at least ' . G2ML_INSTALL_PASSWORD_MIN . ' characters)', 'password', '', 'new-password') // The password.
        . g2ml_installInput('admin_password_confirm', 'The same password again', 'password', '', 'new-password'); // Twice.

    return '<h2>Make the first administrator</h2>' // The heading.
        . '<p>The database is built. This account can do everything on the site. If you will move data from the old service, use the user name your old links are to belong to.</p>' // Why it matters (D-028).
        . g2ml_setupForm('setup_admin', $fields, 'Create the administrator'); // The form.
}

/**
 * The install screens for an 'install' session.
 *
 * @param  array<string, mixed> $context Keys copyRoot, creds, db, post.
 * @return string  Escaped HTML.
 */
function g2ml_installBody(array $context): string
{
    $stage = g2ml_installStage($context); // Which screen.
    $html  = ''; // The page.

    if ($stage['problem'] !== '') // Something stands in the way.
    {
        $html = '<div class="problem" role="alert"><p>' . g2ml_setupE($stage['problem']) . '</p></div>'; // Said.
    }

    if ($stage['stage'] === 'requirements') // The server is not ready.
    {
        return $html . '<h2>Check the server</h2><p>Put right every line marked "Missing", then reload this page.</p>' . g2ml_installChecksList($stage['checks']) . '<p><a href="./">Check again</a></p>';
    }

    if ($stage['stage'] === 'database' || $stage['stage'] === 'blocked') // The details.
    {
        return $html . '<h2>The database</h2><p>Make an empty database and a new database user in your hosting panel, then type their details here.</p>' . g2ml_installDatabaseForm($context) . '<details><summary>What the server has</summary>' . g2ml_installChecksList($stage['checks']) . '</details>';
    }

    $using = '<p>' . g2ml_setupE('Database "' . $context['creds']['name'] . '" on "' . $context['creds']['host'] . '" (from web/_auth_keys/auth_creds.php).') . '</p>'; // Which database.

    if ($stage['stage'] === 'build') // Build it.
    {
        return $html . $using . g2ml_installBuildScreen($context) . '<details><summary>Use a different database</summary>' . g2ml_installDatabaseForm($context) . '</details>';
    }

    return $html . $using . g2ml_installAdminScreen($context); // The administrator.
}

/**
 * The last screen, for a signed-in (or unlocked) person on a built site with
 * no lock file yet.
 *
 * @param  array<string, mixed> $context Keys copyRoot.
 * @return string
 */
function g2ml_installFinishBody(array $context): string
{
    $closed = ''; // What finishing does to a closed site.
    $held   = g2ml_maintenanceFlagState(g2ml_maintenanceFlagPath($context['copyRoot']), time()); // The switch.

    if ($held['state'] === 'on' && $held['reason'] === 'old-import') // Held for old data.
    {
        $sentence = 'The old data is not in yet, so finishing leaves the main site and dashboard closed to visitors until it passes its check, or until you press "Open the site to visitors now".'; // Started.

        if (g2ml_installOldImportStarted($context['copyRoot']) === false) // Never started.
        {
            $sentence = 'The main site and dashboard are closed to visitors. You have not started bringing old data across, so finishing now opens them.'; // Skipped.
        }

        $closed = '<p>' . g2ml_setupE($sentence) . '</p>'; // A paragraph.
    }

    // The old-data stage (old_stage_screens.php) is shown above this by the page.
    return '<h2>Finish the installation</h2>' // The heading.
        . '<p>The database is built and an administrator exists. Finishing writes the lock file, after which this site can no longer be installed again. If you are leaving the old data for later, you can finish now.</p>' // What it does.
        . $closed // Whether the site opens.
        . g2ml_setupForm('setup_finish', '', 'Finish the installation'); // The button.
}
