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
 * Go2My.Link — The plan engine of the install and upgrade wizard (piece W4 of
 * the install and upgrade plan, issue #383; decisions D-121, D-125 to D-135)
 * ============================================================================
 *
 * This file decides WHICH database steps still need to run on a database, and
 * runs them a few at a time. It has no web page and shows nothing: the wizard
 * (pieces W7a, W7b and W7c) calls it and shows what it returns. It uses the
 * three building blocks before it and changes none of them:
 *
 *   - web/_functions/setup/sql_runner.php (W1) reads each SQL file and runs its
 *     statements one at a time;
 *   - web/_functions/setup/steps_manifest.php (W2) and web/_sql/steps.json
 *     list every step, what kind it is and in which order it runs;
 *   - web/_functions/setup/ledger.php (W3) records which steps have run and
 *     holds the run lock that stops two people running steps at once.
 *
 * WHAT IT DOES, in the order the wizard needs it:
 *
 *   1. RECOGNISE THE DATABASE (g2ml_planDetectState): empty ("fresh"), holding
 *      the site's tables but no record of steps ("adoptable", a site installed
 *      before the ledger existed), holding the record ("tracked"), or holding
 *      tables that are not the site's ("other-tables"). It also says whether
 *      this copy of the code is a test copy (alpha, beta or rc), judged by the
 *      copy's folder and marker file exactly as web/_functions/environment.php
 *      does everywhere else (never by the web address).
 *
 *   2. MAKE THE PLAN (g2ml_planBuild): every step for the mode, in the order of
 *      the list, each with what the record says about it and what will happen
 *      to it. Making the plan only READS the database.
 *
 *   3. RUN THE PLAN (g2ml_planRun): take the run lock, then run the steps that
 *      are waiting, one file at a time, until the time allowed for one web
 *      request is used up (20 seconds unless the caller says otherwise). It
 *      then stops cleanly and says how much is left; the next request carries
 *      on, on a new database connection.
 *
 * THE THREE MODES:
 *
 *   'fresh'      a new installation into an empty database: schema files, then
 *                stored procedures, then seeds. When every one of them has
 *                run, every upgrade step that exists now is recorded as
 *                "baseline" (already contained in what was installed), so a
 *                later upgrade never runs it. Once that baseline is written
 *                the install has finished, and a new installation on that
 *                database is refused, so a step added later is never
 *                written off as baseline without running.
 *   'upgrade'    an existing database: migrations, then procedures, then
 *                seeds, only those the record does not show as applied.
 *   'test-copy'  the same list as 'upgrade', but a test copy shares the live
 *                database (D-029), so it runs ONLY the steps marked
 *                sharedSafe (they only add, never change a row that is
 *                there). Every other step is shown as waiting for the live
 *                copy. A test copy is never allowed a fresh install, and a
 *                test copy that asks for 'upgrade' is given 'test-copy'.
 *
 * Steps of kind "data-move" (the old MWlink data move) and "action" (for
 * example 052, which a person runs on purpose at launch) are NEVER run here.
 * They appear at the end of the plan as "needs a person", with the reason.
 * The old-data move has its own stage and its own access check
 * (web/_functions/setup/old_import_gate.php, D-134, D-135; wizard piece W8).
 *
 * ADOPTING A DATABASE THAT HAS NO RECORD. Each step's "probe" (a fixed,
 * read-only check such as "this column exists"; never free SQL, see
 * g2ml_stepsProbeChecks()) is asked. A step whose every check holds is
 * recorded as "adopted". A step that is not safe to run twice and whose
 * checks partly hold, or could not be asked, is shown as "needs a person":
 * the engine never runs a step to find out whether it has run.
 *
 * TWO PHASES IN AN UPGRADE. Some steps must run before the new code goes live
 * ("before-code") and some only once it is in place ("after-code"). A step that
 * must come after an after-code step is moved to the after-code phase with it.
 * Each call to g2ml_planRun runs ONE phase and says which phase comes next. A
 * fresh install has one phase, "install".
 *
 * WHAT THE WIZARD MUST DO ITSELF (not done here): set PHP's own time limit and
 * ignore_user_abort, switch maintenance mode on before a step marked
 * needsMaintenance (and pass 'maintenanceConfirmed'), check who the person is
 * (D-134, D-135), ask for a tick before taking over a stale run, keep the
 * run's secret between requests, and give the engine an ordinary (not a
 * persistent "p:") database connection.
 *
 * THE SESSION. At the start of every call, and before every step, the engine
 * gives its connection the settings the SQL files are written for, the ones
 * web/_sql/schema/000_create_database.sql sets (g2ml_planSetSession()).
 *
 * WHEN A STEP WAS CUT OFF. A web request can be stopped part way through a step
 * (PHP's time limit, or the browser closing). The record then still says
 * "started". The engine:
 *   - first asks the database server whether it may still be working on it.
 *     Every call to g2ml_planRun() holds a server "step lock" (GET_LOCK) on
 *     its connection while it works; the server keeps it until that
 *     connection ends, which for a request that was stopped is only once its
 *     last statement has finished. If another connection holds it, the engine
 *     waits. This works inside a stored procedure, where the process list
 *     shows only the statement inside it. As a second check, every statement
 *     the engine runs starts with a comment naming the step ("g2ml-upgrade
 *     step=..."), and one seen in the process list also counts as running.
 *     If either cannot be read, the engine does not guess: a person must
 *     check. See g2ml_planRunningSteps() for what this does not cover.
 *   - a step that is safe to run twice is then run again from its start, even
 *     when its probe holds: a probe looks at only some of a step's changes, so
 *     it cannot prove the step got to its last statement.
 *   - a step that is NOT safe to run twice is recorded as done when its probe
 *     shows its changes are all there; otherwise it is left for a person, with
 *     a plain sentence saying so.
 *
 * Nothing here reads $_POST, $_GET or $_SESSION, prints anything or writes a
 * file. Every answer is an array. Every sentence in it is plain English and
 * never holds statement text or a value from the database. The connection's
 * mysqli error-reporting mode is saved, set to "quiet" for the call (so that a
 * database warning can never be printed) and put back before returning.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #383 (W4)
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

require_once __DIR__ . DIRECTORY_SEPARATOR . 'sql_runner.php';           // W1: reading and running SQL files.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'steps_manifest.php';       // W2: the list of steps.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'ledger.php';               // W3: the record of steps and the run lock.
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'environment.php'; // Which copy of the site this is.

// The time one call may spend starting new work, in seconds (the default).
if (!defined('G2ML_PLAN_BUDGET_SECONDS'))
{
    define('G2ML_PLAN_BUDGET_SECONDS', 20); // Seconds.
}

// The most a caller may ask for, in seconds, whatever it passes.
if (!defined('G2ML_PLAN_BUDGET_MAX_SECONDS'))
{
    define('G2ML_PLAN_BUDGET_MAX_SECONDS', 300); // Five minutes.
}

// The word every statement's marker comment starts with (see the file header).
if (!defined('G2ML_PLAN_MARKER'))
{
    define('G2ML_PLAN_MARKER', 'g2ml-upgrade'); // Found again in the server's process list.
}

// ============================================================================
// 1. SMALL PURE HELPERS (no database)
// ============================================================================

/**
 * The modes the engine runs.
 *
 * @return array<int, string>
 */
function g2ml_planModes(): array
{
    return array('fresh', 'upgrade', 'test-copy'); // Fixed list.
}

/**
 * What can happen to a step in a plan, with a plain description of each. The
 * 'blocking' ones stop a run where they stand, because a later step could
 * depend on them.
 *
 * @return array<string, string>
 */
function g2ml_planActions(): array
{
    return array(
        'skip'                     => 'Already applied: nothing to do.',
        'report-changed'           => 'Applied, but its file changed afterwards. It is never run again; a fix must come as a new file.',
        'adopt'                    => 'Found already in place by its check: it is recorded as adopted and not run.',
        'record-done'              => 'It was cut off or failed, but its check shows its changes are all there: it is recorded as done.',
        'run'                      => 'Will be run.',
        'waits-for-live'           => 'A test copy cannot run it, because it changes rows the live site uses. It waits for the live copy.',
        'blocked'                  => 'It needs an earlier step that cannot run in this mode.',
        'needs-person'             => 'A person must decide (the reason says what to check).',
        'wait'                     => 'The database server is still working on it. Try again in a few minutes.',
        'in-progress'              => 'Another run is working on it now.',
        'waits-for-administrator'  => 'It does not apply by itself; an administrator must start it (D-129).',
    );
}

/**
 * The actions that are not finished business: something still has to happen
 * (or be decided) before the step counts as applied.
 *
 * @return array<int, string>
 */
function g2ml_planPendingActions(): array
{
    return array('run', 'needs-person', 'wait', 'in-progress', 'waits-for-administrator'); // Fixed list.
}

/**
 * Read a yes-or-no option.
 *
 * @param  array<string, mixed> $options The caller's options.
 * @param  string               $key     The option's name.
 * @param  bool                 $default The value when it is not given.
 * @return bool
 */
function g2ml_planOptionBool(array $options, string $key, bool $default): bool
{
    if (!isset($options[$key])) // Not given.
    {
        return $default;
    }

    return ($options[$key] === true); // Only a real true counts as yes.
}

/**
 * Read a whole-number option that may not be below zero.
 *
 * @param  array<string, mixed> $options The caller's options.
 * @param  string               $key     The option's name.
 * @return int                           0 when it is missing or not a number.
 */
function g2ml_planOptionCount(array $options, string $key): int
{
    if (!isset($options[$key]) || !is_numeric($options[$key])) // Missing or not a number.
    {
        return 0;
    }

    $value = (int) $options[$key]; // As a whole number.

    if ($value < 0) // Never below zero.
    {
        return 0;
    }

    return $value;
}

/**
 * Read and check every option a caller may pass, with safe defaults. Unknown
 * options are ignored.
 *
 *   'budgetSeconds'        seconds one call may spend STARTING new work
 *                          (default 20; at most G2ML_PLAN_BUDGET_MAX_SECONDS).
 *                          A statement that has started always finishes, and a
 *                          file that cannot be cut (see sql_runner.php) always
 *                          runs to its end, so a call can last longer than this.
 *   'maxSteps'             stop after running this many steps (0 = no limit).
 *   'maxStatements'        cut a file that can be cut after this many
 *                          statements in one call (0 = no limit). For tests and
 *                          very slow hosts.
 *   'phase'                '' (the next phase with work), 'before-code',
 *                          'after-code' or 'install'.
 *   'onlyAutomatic'        run only steps marked automaticallyApplicable (W9).
 *   'maintenanceConfirmed' the caller has paused link-making, so steps marked
 *                          needsMaintenance may run.
 *   'takeOverStale'        a person ticked "take over the stopped run".
 *   'runID', 'runToken'    the run lock this caller already holds (from the
 *                          last answer), to carry on the same run.
 *   'resume'               the 'progress' array of the last answer, to carry on
 *                          a file that was cut part way.
 *   'personDecisions'      step ID => 'done' (a person checked its changes are
 *                          there) or 'run-again' (a person checked it is safe
 *                          to run from its start). Used ONLY for a step the
 *                          plan says needs a person; ignored otherwise.
 *   'onRunLock'            called with (runID, runToken) as soon as this call
 *                          holds the run lock, before any step runs, so the
 *                          caller can keep them even if the host kills the
 *                          request part way.
 *   'context'              who is running it: 'userUID', 'via', 'copyName',
 *                          'codeVersion', 'codeCommit' (see ledger.php).
 *   'manifest', 'sqlRoot'  a list of steps (decoded) and its SQL folder, used
 *                          instead of web/_sql/steps.json. The list is checked
 *                          exactly like the real one. For tests.
 *   'copyChannel'          'alpha', 'beta' or 'rc': treat this copy as that
 *                          test copy. It can only make the engine STRICTER; it
 *                          can never make a test copy count as live.
 *
 * @param  array<string, mixed> $options What the caller gave.
 * @return array<string, mixed>
 */
function g2ml_planOptions(array $options): array
{
    $clean = array(
        'budgetSeconds'        => (float) G2ML_PLAN_BUDGET_SECONDS,
        'maxSteps'             => g2ml_planOptionCount($options, 'maxSteps'),
        'maxStatements'        => g2ml_planOptionCount($options, 'maxStatements'),
        'phase'                => '',
        'onlyAutomatic'        => g2ml_planOptionBool($options, 'onlyAutomatic', false),
        'maintenanceConfirmed' => g2ml_planOptionBool($options, 'maintenanceConfirmed', false),
        'takeOverStale'        => g2ml_planOptionBool($options, 'takeOverStale', false),
        'runID'                => g2ml_planOptionCount($options, 'runID'),
        'runToken'             => '',
        'resume'               => null,
        'personDecisions'      => array(),
        'context'              => array(),
        'manifest'             => null,
        'sqlRoot'              => '',
        'copyChannel'          => '',
        'onRunLock'            => null,
    ); // The defaults.

    if (isset($options['onRunLock']) && is_callable($options['onRunLock'])) // Somebody wants to know the run as soon as it is held.
    {
        $clean['onRunLock'] = $options['onRunLock']; // Told below.
    }

    // The time allowed: a positive number, never above the ceiling.
    if (isset($options['budgetSeconds']) && is_numeric($options['budgetSeconds']) && (float) $options['budgetSeconds'] > 0)
    {
        $clean['budgetSeconds'] = min((float) $options['budgetSeconds'], (float) G2ML_PLAN_BUDGET_MAX_SECONDS); // Capped.
    }

    // The phase: one of the known names, else the next one with work.
    if (isset($options['phase']) && in_array($options['phase'], array('before-code', 'after-code', 'install'), true))
    {
        $clean['phase'] = (string) $options['phase'];
    }

    // The run's secret: 64 hexadecimal characters, as ledger.php makes it.
    if (isset($options['runToken']) && is_string($options['runToken']) && preg_match('/^[0-9a-f]{64}$/', $options['runToken']) === 1)
    {
        $clean['runToken'] = $options['runToken'];
    }

    // Where a cut file stopped: only the fields this file wrote.
    if (isset($options['resume']) && is_array($options['resume']))
    {
        $resume = $options['resume']; // What the caller kept.

        if (isset($resume['runID'], $resume['stepID'], $resume['nextIndex'], $resume['heartbeatCount']) && is_string($resume['stepID']) && is_numeric($resume['runID']) && is_numeric($resume['nextIndex']) && is_numeric($resume['heartbeatCount']))
        {
            $clean['resume'] = array(
                'runID'          => (int) $resume['runID'],
                'stepID'         => $resume['stepID'],
                'nextIndex'      => (int) $resume['nextIndex'],
                'heartbeatCount' => (int) $resume['heartbeatCount'],
            ); // Only these four.
        }
    }

    // A person's decisions: step ID => 'done' or 'run-again' only.
    if (isset($options['personDecisions']) && is_array($options['personDecisions']))
    {
        foreach ($options['personDecisions'] as $stepID => $decision) // Each one.
        {
            if (is_string($stepID) && ($decision === 'done' || $decision === 'run-again')) // A known decision.
            {
                $clean['personDecisions'][$stepID] = $decision;
            }
        }
    }

    // Who is running it.
    if (isset($options['context']) && is_array($options['context']))
    {
        $clean['context'] = $options['context'];
    }

    // A list of steps in place of the real one (tests), with its folder.
    if (isset($options['manifest']) && is_array($options['manifest']))
    {
        $clean['manifest'] = $options['manifest'];

        // Keep the folder of the SQL files when one is given as text.
        if (isset($options['sqlRoot']) && is_string($options['sqlRoot']))
        {
            $clean['sqlRoot'] = $options['sqlRoot'];
        }
    }

    // A test copy named by the caller: only a test copy's name is accepted.
    if (isset($options['copyChannel']) && is_string($options['copyChannel']) && g2ml_isTestEnvironment($options['copyChannel']))
    {
        $clean['copyChannel'] = $options['copyChannel'];
    }

    return $clean;
}

/**
 * The copy's top folder (web/ in the repository, the copy's own folder on the
 * server): the folder that holds _sql/steps.json. A repository's top folder
 * (the one that holds web/) is accepted too.
 *
 * @param  string $root The folder the caller gave.
 * @return string       The copy's top folder, or '' if neither shape fits.
 */
function g2ml_planCopyRoot(string $root): string
{
    $root = rtrim($root, '/\\'); // No slash on the end.

    if ($root === '') // Nothing given.
    {
        return '';
    }

    if (is_file($root . DIRECTORY_SEPARATOR . '_sql' . DIRECTORY_SEPARATOR . 'steps.json')) // The copy's own folder.
    {
        return $root;
    }

    if (is_file($root . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . '_sql' . DIRECTORY_SEPARATOR . 'steps.json')) // A repository's top folder.
    {
        return $root . DIRECTORY_SEPARATOR . 'web';
    }

    return ''; // Not a copy of the site.
}

/**
 * Whether a call should START another step, given the time used so far. A
 * call always starts at least one step, so a very small time allowance still
 * makes progress; after that it starts another only while time remains and the
 * step limit is not reached.
 *
 * @param  float $elapsed      Seconds since the call began.
 * @param  float $budget       Seconds allowed.
 * @param  int   $stepsStarted Steps started so far in this call.
 * @param  int   $maxSteps     The most steps per call (0 = no limit).
 * @return bool
 */
function g2ml_planShouldStartStep(float $elapsed, float $budget, int $stepsStarted, int $maxSteps): bool
{
    if ($maxSteps > 0 && $stepsStarted >= $maxSteps) // The step limit is reached.
    {
        return false;
    }

    if ($stepsStarted === 0) // Always make some progress.
    {
        return true;
    }

    return ($elapsed < $budget); // Only while time remains.
}

/**
 * Put the marker comment in front of each statement, so the database server's
 * process list shows which step a running statement belongs to. A comment in
 * front of a statement changes nothing the server stores (it is not part of a
 * stored procedure's body) and the runner reads past it when it decides what
 * kind a statement is (g2ml_sqlReadAsServer()). An empty statement is left
 * empty. The step identity only ever holds letters, digits, underscores,
 * colons, dots and dashes (the list's file names are checked), so it cannot
 * end the comment early.
 *
 * @param  array<int, string> $statements The statements.
 * @param  string             $stepID     The step's identity.
 * @param  int                $runID      The run.
 * @return array<int, string>
 */
function g2ml_planMarkStatements(array $statements, string $stepID, int $runID): array
{
    $safeID = (string) preg_replace('/[^A-Za-z0-9_:.\-]/', '', $stepID); // Belt and braces: nothing that could close the comment.
    $prefix = '/* ' . G2ML_PLAN_MARKER . ' step=' . $safeID . ' run=' . $runID . " */\n"; // The marker.
    $marked = array(); // The answer.

    foreach (array_values($statements) as $sql) // Each statement, in order.
    {
        if (trim($sql) === '') // An empty statement stays empty, so the runner still reports it as empty.
        {
            $marked[] = $sql;
            continue;
        }

        $marked[] = $prefix . $sql; // Marker first.
    }

    return $marked;
}

/**
 * Find the step identities named by marker comments in the statement texts of
 * a process list.
 *
 * @param  array<int, string> $texts Statement texts.
 * @return array<string, bool>       Step identity => true.
 */
function g2ml_planMarkedSteps(array $texts): array
{
    $found = array(); // The answer.

    foreach ($texts as $text) // Each statement text.
    {
        if (preg_match_all('/' . preg_quote(G2ML_PLAN_MARKER, '/') . ' step=([A-Za-z0-9_:.\-]+) /', $text, $matches) > 0) // One or more markers.
        {
            foreach ($matches[1] as $stepID) // Each step named.
            {
                $found[$stepID] = true;
            }
        }
    }

    return $found;
}

/**
 * A short, plain name for a step in a sentence: its file, and "(second run)"
 * for the run after the code.
 *
 * @param  array<string, mixed> $step The step.
 * @return string
 */
function g2ml_planStepLabel(array $step): string
{
    $label = ''; // The answer.

    if (isset($step['file'])) // The list's file name.
    {
        $label = (string) $step['file'];
    }

    if (isset($step['run']) && (int) $step['run'] === 2) // The run after the code.
    {
        $label = $label . ' (second run, after the new code)';
    }

    return $label;
}

// ============================================================================
// 2. THE DECISION FOR EACH STEP (pure: no database)
// ============================================================================

/**
 * Fill in the facts a decision needs, with safe defaults.
 *
 * @param  array<string, mixed> $facts What the caller knows.
 * @return array<string, mixed>
 */
function g2ml_planFacts(array $facts): array
{
    $clean = array(
        'mode'                 => 'upgrade',
        'testCopy'             => false,
        'ownRunID'             => 0,
        'liveRunID'            => 0,
        'resumeStepID'         => '',
        'resumeIndex'          => 0,
        'maintenanceConfirmed' => false,
        'onlyAutomatic'        => false,
        'personDecisions'      => array(),
        'requestedPhase'       => '',
    ); // The defaults.

    foreach (array_keys($clean) as $key) // Each known fact.
    {
        if (array_key_exists($key, $facts)) // Given.
        {
            $clean[$key] = $facts[$key];
        }
    }

    return $clean;
}

/**
 * Make one decision entry.
 *
 * @param  string $action     One of g2ml_planActions().
 * @param  string $reason     A plain sentence.
 * @param  bool   $blocking   Whether it stops a run where it stands.
 * @param  int    $startIndex Where to start in the file (for 'run').
 * @param  bool   $recovery   True when it recovers from a failure or a cut-off.
 * @param  bool   $resumeOwn  True when it carries on this run's own cut file.
 * @return array<string, mixed>
 */
function g2ml_planDecision(string $action, string $reason, bool $blocking, int $startIndex = 0, bool $recovery = false, bool $resumeOwn = false): array
{
    return array(
        'action'     => $action,
        'reason'     => $reason,
        'blocking'   => $blocking,
        'startIndex' => $startIndex,
        'recovery'   => $recovery,
        'resumeOwn'  => $resumeOwn,
        'byPerson'   => false,
    );
}

/**
 * What to do with a step that FAILED or was CUT OFF ('interrupted'). See the
 * file header. Pure.
 *
 * @param  array<string, mixed> $step   The step, with the gathered facts.
 * @param  string               $status 'failed' or 'interrupted'.
 * @return array<string, mixed>         A decision (g2ml_planDecision()).
 */
function g2ml_planRecovery(array $step, string $status): array
{
    $label       = g2ml_planStepLabel($step);         // For the sentences.
    $rerunnable  = ($step['rerunnable'] === true);     // Safe to run twice.
    $probeResult = (string) $step['probeResult'];      // What its check says.

    if ($status === 'interrupted')
    {
        // The server may still be running its last statement after PHP stopped.
        if ($step['stillRunning'] === 'running')
        {
            return g2ml_planDecision('wait', 'The database server may still be running ' . $label . ' for an earlier request. Wait a few minutes and try again; do not start it twice. If it goes on for more than an hour, check in phpMyAdmin (the Processes tab) what is running for this database.', true);
        }

        // Without the process list there is no way to tell: never guess.
        if ($step['stillRunning'] !== 'not-running')
        {
            return g2ml_planDecision('needs-person', $label . ' was cut off, and the database server\'s list of running statements could not be read to see whether it is still working on it. Check in phpMyAdmin (the Processes tab) that nothing is running for this database, then choose "done" if its changes are all there or "run again".', true);
        }

        // Safe to run twice: run it again from its start. This comes BEFORE the
        // check, because a check looks at only some of a step's changes, so a
        // check that holds does not prove the step got to its last statement.
        if ($rerunnable === true)
        {
            return g2ml_planDecision('run', $label . ' was cut off part way. It is safe to run twice, so it runs again from its start.', false, 0, true);
        }

        // Not safe to run twice, and its check shows its changes are there: record it as done (the best evidence there is).
        if ($probeResult === 'applied')
        {
            return g2ml_planDecision('record-done', $label . ' was cut off, but its check shows its changes are all in place.', false, 0, true);
        }

        // The step is not safe to run twice and its check does not show it is done, so a person must look.
        return g2ml_planDecision('needs-person', $label . ' was cut off part way and is not safe to run twice. Check in phpMyAdmin which of its changes are there, then choose "done" or "run again".', true);
    }

    // A failed step: was the file changed since it failed?
    $rowChecksum = '';

    if (is_array($step['ledgerRow']) && isset($step['ledgerRow']['fileChecksum']))
    {
        $rowChecksum = (string) $step['ledgerRow']['fileChecksum']; // As it was when it ran.
    }

    $sameFile = ($rowChecksum !== '' && (string) $step['currentChecksum'] !== '' && hash_equals($rowChecksum, (string) $step['currentChecksum'])); // Unchanged since.

    if ($sameFile === false)
    {
        if ($rerunnable === true) // Safe to run twice: start again from the top of the new file.
        {
            return g2ml_planDecision('run', $label . ' failed before and its file has changed since. It is safe to run twice, so it runs again from its start.', false, 0, true);
        }

        // The step is not safe to run twice and its file has changed, so a person must look.
        return g2ml_planDecision('needs-person', $label . ' failed before, its file has changed since, and it is not safe to run twice. Check in phpMyAdmin which of its changes are there, then choose "done" or "run again".', true);
    }

    // A file that can be cut: the statements before the failed one are kept, so carry on from the failed one.
    if ($step['stateful'] === false)
    {
        $from = 0; // Where it stopped.

        // Take the number of statements already done from the record, when it has one.
        if (is_array($step['ledgerRow']) && isset($step['ledgerRow']['statementsDone']))
        {
            $from = (int) $step['ledgerRow']['statementsDone'];
        }

        // Out of range (the record does not fit the file): carry on only from the start, and only when that is safe.
        if ($from >= 0 && $from <= (int) $step['statementCount'])
        {
            return g2ml_planDecision('run', $label . ' failed before. It carries on from the statement that failed.', false, $from, true);
        }
    }

    // A file that runs whole: run it again only if that is safe.
    if ($rerunnable === true)
    {
        return g2ml_planDecision('run', $label . ' failed before. It is safe to run twice, so it runs again from its start.', false, 0, true);
    }

    // Its changes are all there after all.
    if ($probeResult === 'applied')
    {
        return g2ml_planDecision('record-done', $label . ' failed before, but its check shows its changes are all in place.', false, 0, true);
    }

    return g2ml_planDecision('needs-person', $label . ' failed part way, runs as one piece and is not safe to run twice. Check in phpMyAdmin which of its changes are there, then choose "done" or "run again".', true);
}

/**
 * Decide one step, before the phases and the test-copy and automatic limits
 * are applied. Pure.
 *
 * The step carries the list's entry plus: 'ledgerRow' (the record's row or
 * null), 'currentChecksum', 'probeResult' ('applied', 'not-applied',
 * 'partial', 'unknown', 'none' or 'not-checked'), 'stillRunning' ('running',
 * 'not-running', 'unknown' or 'not-checked'), 'stateful' (true, false or null
 * when not read), 'statementCount', 'readable' and 'infoOnly'.
 *
 * @param  array<string, mixed> $step  The step.
 * @param  array<string, mixed> $facts See g2ml_planFacts().
 * @return array<string, mixed>        A decision, plus 'ledgerState'.
 */
function g2ml_planDecideOne(array $step, array $facts): array
{
    $label = g2ml_planStepLabel($step); // For the sentences.

    // Only migrations are frozen once applied; a seed, procedure or schema file that may run twice is offered again when its file changes.
    $offerAgainAllowed = (in_array($step['kind'], array('schema', 'procedure', 'seed'), true) && $step['rerunnable'] === true);
    $state             = g2ml_ledgerClassify($step['ledgerRow'], (string) $step['currentChecksum'], $offerAgainAllowed); // What the record says.

    // A data move or an action is never run here; it is listed so nobody forgets it.
    if ($step['infoOnly'] === true)
    {
        if ($state === 'applied' || $state === 'changed') // Already done.
        {
            $decision = g2ml_planDecision('skip', 'Already done.', false);
        }
        elseif ($step['kind'] === 'data-move') // The old-data move.
        {
            $decision = g2ml_planDecision('needs-person', 'Part of the old-data move, which has its own stage in the wizard and its own access check (D-134). It is never run here.', false);
        }
        else // An action a person starts on purpose.
        {
            $decision = g2ml_planDecision('needs-person', $label . ' is run by a person on purpose (for example at launch), never automatically.', false);
        }

        $decision['ledgerState'] = $state; // What the record says.

        // Give back the decision.
        return $decision;
    }

    // Without its file nothing can be checked or run.
    if ($step['readable'] !== true && $state !== 'applied' && $state !== 'changed')
    {
        $decision                = g2ml_planDecision('needs-person', 'The file for ' . $label . ' could not be read. Check that the upload was complete.', true);
        $decision['ledgerState'] = $state;

        // Give back the decision that a person must check.
        return $decision;
    }

    if ($state === 'applied') // Nothing to do.
    {
        $decision = g2ml_planDecision('skip', 'Already applied.', false);
    }
    elseif ($state === 'changed') // A migration whose file changed after it ran: never again.
    {
        $decision = g2ml_planDecision('report-changed', 'The file of ' . $label . ' changed after it was applied. It is never run again; if something needs fixing, it must come as a new file.', false);
    }
    elseif ($state === 'new') // No record yet.
    {
        if ($step['probeResult'] === 'applied') // Its check says it is already there.
        {
            $decision = g2ml_planDecision('adopt', 'Its check shows ' . $label . ' is already in place.', false);
        }
        elseif ($step['rerunnable'] !== true && ($step['probeResult'] === 'partial' || $step['probeResult'] === 'unknown')) // Not safe to run twice, and maybe partly there.
        {
            $sentence = $label . ' is not safe to run twice and its check found only some of its changes. Check in phpMyAdmin, then choose "done" or "run again".';

            if ($step['probeResult'] === 'unknown') // The check itself failed.
            {
                $sentence = $label . ' is not safe to run twice and its check could not be completed. Check in phpMyAdmin, then choose "done" or "run again".';
            }

            $decision = g2ml_planDecision('needs-person', $sentence, true);
        }
        else // Not there yet, or safe to run twice anyway.
        {
            $decision = g2ml_planDecision('run', 'Not applied yet.', false);
        }
    }
    elseif ($state === 'offer-again') // A seed or procedure whose file changed: run it again.
    {
        $decision = g2ml_planDecision('run', 'Its file has changed since it last ran, and it is safe to run again.', false);
    }
    elseif ($state === 'in-progress') // Recorded as started.
    {
        $rowRun = 0; // The run that started it.

        // Take the number of the run that started the step from the record, when it has one.
        if (is_array($step['ledgerRow']) && isset($step['ledgerRow']['runID']))
        {
            $rowRun = (int) $step['ledgerRow']['runID'];
        }

        if ((int) $facts['ownRunID'] > 0 && $rowRun === (int) $facts['ownRunID'] && $facts['resumeStepID'] === $step['stepID']) // Our own file, cut cleanly last time.
        {
            $decision = g2ml_planDecision('run', 'Carries on where the last request stopped.', false, (int) $facts['resumeIndex'], false, true);
        }
        elseif ((int) $facts['liveRunID'] > 0 && $rowRun === (int) $facts['liveRunID']) // Someone else's run is alive and working on it.
        {
            $decision = g2ml_planDecision('in-progress', 'Another run is working on ' . $label . ' now.', true);
        }
        else // Nobody is working on it any more: it was cut off.
        {
            $decision = g2ml_planRecovery($step, 'interrupted');
        }
    }
    elseif ($state === 'interrupted') // Already found cut off.
    {
        $decision = g2ml_planRecovery($step, 'interrupted');
    }
    else // 'failed'
    {
        $decision = g2ml_planRecovery($step, 'failed');
    }

    // A person's decision counts only where the plan asks for one.
    if ($decision['action'] === 'needs-person' && $decision['blocking'] === true && isset($facts['personDecisions'][$step['stepID']]))
    {
        if ($facts['personDecisions'][$step['stepID']] === 'done') // A person checked its changes are there.
        {
            $action = 'record-done'; // A started, cut-off or failed record is finished as done.

            if ($state === 'new') // No record at all: it is recorded as adopted.
            {
                $action = 'adopt';
            }

            $decision = g2ml_planDecision($action, 'An administrator checked that the changes of ' . $label . ' are in place.', false, 0, true);
        }
        else // A person checked it may run again from its start.
        {
            $decision = g2ml_planDecision('run', 'An administrator asked for ' . $label . ' to run again from its start.', false, 0, true);
        }

        $decision['byPerson'] = true; // Recorded in the answer.
    }

    $decision['ledgerState'] = $state; // What the record says.

    return $decision;
}

/**
 * The phase every item starts in, before the dependencies are worked out and
 * the real phase is written. A function, so the checker knows the value is
 * changed later (it would otherwise treat the starting word as the only one).
 *
 * @return string  'install'.
 */
function g2ml_planStartingPhase(): string
{
    return 'install'; // The same word as before.
}

/**
 * Decide every step of a plan: the record and the probes (g2ml_planDecideOne),
 * then the test-copy limit, the maintenance and automatic limits, the
 * dependencies ('after') and the phases. Pure: give it the steps with their
 * gathered facts and it returns the plan's items in the same order.
 *
 * Each item: 'stepID', 'file', 'kind', 'run', 'phase' (from the list),
 * 'effectivePhase' ('install', 'before-code' or 'after-code'),
 * 'inCurrentPhase', 'ledgerState', 'action', 'reason', 'blocking',
 * 'startIndex', 'recovery', 'resumeOwn', 'byPerson', 'probeResult',
 * 'automatic', 'needsMaintenance', 'sharedSafe', 'existingData', 'touches',
 * 'after', 'infoOnly'.
 *
 * @param  array<int, array<string, mixed>> $steps The steps, in run order.
 * @param  array<string, mixed>             $facts See g2ml_planFacts().
 * @return array{items: array<int, array<string, mixed>>, currentPhase: string, nextPhase: string}
 */
function g2ml_planDecideItems(array $steps, array $facts): array
{
    $facts  = g2ml_planFacts($facts); // With the defaults.
    $items  = array();                // The answer.
    $byFile = array();                // File => position of its first run, for 'after'.

    foreach (array_values($steps) as $position => $step) // Each step, in order.
    {
        $step     = g2ml_planStepDefaults($step);          // Every field present.
        $decision = g2ml_planDecideOne($step, $facts);     // The record and the probe.
        $label    = g2ml_planStepLabel($step);             // For the sentences.

        // A test copy may only add (D-029): anything else waits for live.
        if ($facts['testCopy'] === true && $step['infoOnly'] !== true && ($step['sharedSafe'] !== true || $step['existingData'] !== 'untouched'))
        {
            $byPerson = (isset($decision['byPerson']) && $decision['byPerson'] === true); // Somebody's answer, not the step's own check.

            // Only recording what its check found is allowed. A person's "done" would make the live site skip the step.
            if ($byPerson === true || !in_array($decision['action'], array('skip', 'report-changed', 'adopt'), true))
            {
                $decision             = array_merge($decision, g2ml_planDecision('waits-for-live', $label . ' changes rows or objects the live site uses, so only the live copy may run it.', false));
                $decision['byPerson'] = false; // The answer was not used.
            }
        }

        // A step that needs link-making paused waits until the caller says it is.
        if ($decision['action'] === 'run' && $step['needsMaintenance'] === true && $facts['maintenanceConfirmed'] !== true)
        {
            $decision = array_merge($decision, g2ml_planDecision('needs-person', 'Link-making must be paused (maintenance mode) before ' . $label . ' runs, and stay paused until the new code is in place.', true));
        }

        // Only steps that may apply by themselves run in the automatic path (D-129).
        if ($facts['onlyAutomatic'] === true && $decision['action'] === 'run' && ($step['automaticallyApplicable'] !== true || $decision['recovery'] === true))
        {
            $decision = array_merge($decision, g2ml_planDecision('waits-for-administrator', $label . ' waits for an administrator to start it.', true));
        }

        $item = array(
            'stepID'           => (string) $step['stepID'],
            'file'             => (string) $step['file'],
            'kind'             => (string) $step['kind'],
            'run'              => (int) $step['run'],
            'phase'            => (string) $step['phase'],
            'effectivePhase'   => g2ml_planStartingPhase(), // Until the phases are settled below.
            'inCurrentPhase'   => false,
            'ledgerState'      => $decision['ledgerState'],
            'action'           => $decision['action'],
            'reason'           => $decision['reason'],
            'blocking'         => $decision['blocking'],
            'startIndex'       => $decision['startIndex'],
            'recovery'         => $decision['recovery'],
            'resumeOwn'        => $decision['resumeOwn'],
            'byPerson'         => $decision['byPerson'],
            'probeResult'      => (string) $step['probeResult'],
            'automatic'        => ($step['automaticallyApplicable'] === true),
            'needsMaintenance' => ($step['needsMaintenance'] === true),
            'sharedSafe'       => ($step['sharedSafe'] === true),
            'rerunnable'       => ($step['rerunnable'] === true),
            'existingData'     => (string) $step['existingData'],
            'touches'          => $step['touches'],
            'after'            => $step['after'],
            'infoOnly'         => ($step['infoOnly'] === true),
        ); // The plan's item.

        if ($item['infoOnly'] !== true && (int) $step['run'] === 1 && !isset($byFile[$item['file']])) // The first run of a file answers for it in 'after'.
        {
            $byFile[$item['file']] = $position;
        }

        $items[$position] = $item; // Keep it.
    }

    // Dependencies and phases, in list order (an item's 'after' always comes earlier).
    $pending = g2ml_planPendingActions(); // Actions that are not finished business.

    foreach ($items as $position => $item) // Each item.
    {
        if ($item['infoOnly'] === true) // Not part of the run.
        {
            $items[$position]['effectivePhase'] = '';
            continue;
        }

        $phase = 'install'; // A fresh install has one phase.

        if ($facts['mode'] !== 'fresh') // An upgrade has two.
        {
            $phase = 'before-code';

            if ($item['phase'] === 'after-code') // Its own phase.
            {
                $phase = 'after-code';
            }
        }

        foreach ($item['after'] as $needed) // Each file it needs first.
        {
            if (!isset($byFile[$needed]) || $byFile[$needed] === $position) // Not in this plan (assumed present), or itself.
            {
                continue;
            }

            $before = $items[$byFile[$needed]]; // The item it needs.

            // It needs something that will never run in this mode: it cannot run either.
            if (in_array($before['action'], array('waits-for-live', 'blocked'), true) && in_array($item['action'], $pending, true))
            {
                $items[$position]['action']   = 'blocked';
                $items[$position]['reason']   = g2ml_planStepLabel($item) . ' needs ' . $needed . ' first, which cannot run in this mode.';
                $items[$position]['blocking'] = false;
            }

            // It needs something still waiting in the after-code phase: it waits there too.
            if ($facts['mode'] !== 'fresh' && $before['effectivePhase'] === 'after-code' && in_array($before['action'], $pending, true))
            {
                $phase = 'after-code';
            }
        }

        $items[$position]['effectivePhase'] = $phase; // Settled.
    }

    // The phase with work now, and the one after it.
    $hasBefore = false; // Work waits in the before-code (or install) phase.
    $hasAfter  = false; // Work waits in the after-code phase.

    foreach ($items as $item) // Each item.
    {
        if ($item['infoOnly'] === true || !in_array($item['action'], $pending, true)) // Not waiting.
        {
            continue;
        }

        // Note whether any step belongs before the code is switched or after it.
        if ($item['effectivePhase'] === 'after-code')
        {
            $hasAfter = true;
        }
        else
        {
            $hasBefore = true;
        }
    }

    $currentPhase = ''; // Nothing waiting.
    $nextPhase    = '';

    if ($facts['mode'] === 'fresh') // One phase.
    {
        if ($hasBefore === true)
        {
            $currentPhase = 'install';
        }
    }
    elseif ($hasBefore === true) // The before-code phase first.
    {
        $currentPhase = 'before-code';

        if ($hasAfter === true)
        {
            $nextPhase = 'after-code';
        }
    }
    elseif ($hasAfter === true) // Then the after-code phase.
    {
        $currentPhase = 'after-code';
    }

    // Mark the items that belong to the phase with work now. Recording-only actions (adopt, record-done) belong to every phase.
    foreach ($items as $position => $item) // Each item.
    {
        if ($item['infoOnly'] === true)
        {
            continue;
        }

        // Mark an item as part of the current phase when it only needs recording or belongs to that phase.
        if ($item['action'] === 'adopt' || $item['action'] === 'record-done' || $item['effectivePhase'] === $currentPhase)
        {
            $items[$position]['inCurrentPhase'] = true;
        }
    }

    return array('items' => array_values($items), 'currentPhase' => $currentPhase, 'nextPhase' => $nextPhase);
}

/**
 * Give a step every field the decision reads, so a step that lacks one (a test,
 * or an entry of an unexpected shape) is treated safely: not safe to run
 * twice, not shared-safe, not automatic.
 *
 * @param  array<string, mixed> $step The step.
 * @return array<string, mixed>
 */
function g2ml_planStepDefaults(array $step): array
{
    $defaults = array(
        'stepID'                  => '',
        'file'                    => '',
        'kind'                    => 'migration',
        'run'                     => 1,
        'phase'                   => 'any',
        'rerunnable'              => false,
        'sharedSafe'              => false,
        'automaticallyApplicable' => false,
        'needsMaintenance'        => false,
        'existingData'            => 'changes',
        'touches'                 => array(),
        'after'                   => array(),
        'ledgerRow'               => null,
        'currentChecksum'         => '',
        'probeResult'             => 'not-checked',
        'stillRunning'            => 'not-checked',
        'stateful'                => null,
        'statementCount'          => 0,
        'readable'                => true,
        'infoOnly'                => false,
    ); // The safe values.

    foreach ($defaults as $key => $value) // Each field.
    {
        if (!array_key_exists($key, $step)) // Missing.
        {
            $step[$key] = $value;
        }
    }

    if (!is_array($step['touches'])) // Always a list.
    {
        $step['touches'] = array();
    }

    if (!is_array($step['after'])) // Always a list.
    {
        $step['after'] = array();
    }

    return $step;
}

/**
 * Sum up a plan's items for the wizard: counts, which steps could apply by
 * themselves and which wait for an administrator (D-129), which need a person,
 * whether maintenance is needed, which tables the pending steps that change
 * existing rows write to (for the backup, W6), and the step a run will stop at.
 * Pure.
 *
 * @param  array<int, array<string, mixed>> $items        The plan's items.
 * @param  string                           $currentPhase The phase with work now.
 * @return array<string, mixed>
 */
function g2ml_planSummarise(array $items, string $currentPhase): array
{
    $summary = array(
        'counts'           => array(),
        'toRun'            => array(),
        'automatic'        => array(),
        'administrator'    => array(),
        'needsPerson'      => array(),
        'waitsForLive'     => array(),
        'needsMaintenance' => false,
        'backupTables'     => array(),
        'stopsAt'          => '',
        'stopReason'       => '',
        'pending'          => 0,
    ); // The answer.
    $pending = g2ml_planPendingActions(); // Not finished business.

    foreach (array_keys(g2ml_planActions()) as $action) // Every action counted, even at zero.
    {
        $summary['counts'][$action] = 0;
    }

    foreach ($items as $item) // Each item.
    {
        $summary['counts'][$item['action']] = $summary['counts'][$item['action']] + 1; // Count it.

        if ($item['action'] === 'run') // Will run (in some phase).
        {
            $summary['toRun'][] = $item['stepID'];
        }

        if ($item['action'] === 'needs-person') // A person must act.
        {
            $summary['needsPerson'][] = array('stepID' => $item['stepID'], 'reason' => $item['reason'], 'blocking' => $item['blocking']);
        }

        if ($item['action'] === 'waits-for-live') // Only live may run it.
        {
            $summary['waitsForLive'][] = $item['stepID'];
        }

        if ($item['infoOnly'] === true || !in_array($item['action'], $pending, true)) // Not waiting.
        {
            continue;
        }

        $summary['pending'] = $summary['pending'] + 1; // Waiting.

        // A new step (not a recovery) that may apply by itself.
        if (($item['action'] === 'run' || $item['action'] === 'waits-for-administrator') && $item['automatic'] === true && $item['recovery'] !== true)
        {
            $summary['automatic'][] = $item['stepID'];
        }
        else // Everything else waits for an administrator.
        {
            $summary['administrator'][] = $item['stepID'];
        }

        if ($item['needsMaintenance'] === true) // Link-making must pause.
        {
            $summary['needsMaintenance'] = true;
        }

        if ($item['existingData'] !== 'untouched') // It changes rows: back up what it writes to.
        {
            foreach ($item['touches'] as $table) // Each table.
            {
                $summary['backupTables'][$table] = true;
            }
        }

        // The first item in this phase that a run cannot get past.
        if ($summary['stopsAt'] === '' && $item['inCurrentPhase'] === true && $item['blocking'] === true)
        {
            $summary['stopsAt']    = $item['stepID'];
            $summary['stopReason'] = $item['reason'];
        }
    }

    $summary['backupTables'] = array_keys($summary['backupTables']); // A plain list.
    sort($summary['backupTables'], SORT_STRING); // Stable order.
    $summary['currentPhase'] = $currentPhase; // For the caller.

    return $summary;
}

// ============================================================================
// 3. READING THE DATABASE (read-only)
// ============================================================================

/**
 * Run a function with mysqli's reporting mode set to "quiet" (no exceptions,
 * no printed warnings), and put the caller's mode back afterwards, whatever
 * happens.
 *
 * @param  callable $body The work.
 * @return mixed          What the work returns.
 */
function g2ml_planQuietly(callable $body)
{
    $driver = new mysqli_driver();   // The extension's settings.
    $saved  = $driver->report_mode;  // The caller's mode.
    $driver->report_mode = MYSQLI_REPORT_OFF; // Quiet for the call.

    try
    {
        return $body();
    }
    finally
    {
        $driver->report_mode = $saved; // Always put back.
    }
}

/**
 * The session settings every SQL file is written for. They are the ones
 * web/_sql/schema/000_create_database.sql sets, in the same order, so a step
 * run by the engine behaves as it does in the command-line import. The
 * character set comes first and is set with mysqli_set_charset() (the same as
 * SET NAMES utf8mb4, and PHP's side of the connection then knows it too).
 *
 * @return array<int, string> The statements, in order.
 */
function g2ml_planSessionStatements(): array
{
    return array(
        'SET CHARACTER SET utf8mb4',
        "SET time_zone = '+00:00'",
        'SET foreign_key_checks = 1',
        "SET sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'",
    );
}

/**
 * Give a connection the session the SQL files are written for (see
 * g2ml_planSessionStatements()). The engine does this at the start of every
 * call, on whatever connection it is given, and again before every step,
 * because a step's own SET statements stay on the connection after it (see
 * the header of sql_runner.php). It must never rely on a file to have done it.
 *
 * It changes the connection, and a step's own statements change it back, so
 * asking again later is not the same question (the analyser is told so).
 *
 * @phpstan-impure
 * @param  mysqli $db An open connection.
 * @return bool       False if any setting was refused: then nothing may run.
 */
function g2ml_planSetSession(mysqli $db): bool
{
    try
    {
        // https://www.php.net/manual/en/mysqli.set-charset.php
        if (mysqli_set_charset($db, 'utf8mb4') !== true) // SET NAMES utf8mb4, known to PHP as well.
        {
            return false;
        }

        foreach (g2ml_planSessionStatements() as $statement) // Each setting, in the order 000 sets them.
        {
            if (mysqli_query($db, $statement) !== true) // Refused.
            {
                return false;
            }
        }
    }
    catch (mysqli_sql_exception $exception)
    {
        return false; // Refused with an exception (the quiet mode should prevent it; this is the safety net).
    }

    return true;
}

/**
 * The name of the engine's STEP LOCK for the database the connection is on.
 * The lock is a server "user-level lock" (GET_LOCK), which belongs to one
 * connection and lasts until that connection lets it go or ENDS. The server
 * ends a connection whose PHP request was cut off only once it has finished
 * the statement it was running, so while the lock is held by another
 * connection, a step may still be running there. The name is made from the
 * database's name, because lock names are shared by the whole server, and
 * kept short (MySQL allows 64 characters).
 * https://dev.mysql.com/doc/refman/8.4/en/locking-functions.html
 * https://mariadb.com/kb/en/get_lock/
 *
 * @param  mysqli $db An open connection.
 * @return string     The name, or '' when no database is selected.
 */
function g2ml_planStepLockName(mysqli $db): string
{
    $here = g2ml_ledgerRun($db, 'SELECT DATABASE() AS `here`'); // The database the connection is on.

    if ($here['ok'] !== true || count($here['rows']) === 0 || $here['rows'][0]['here'] === null) // No database.
    {
        return '';
    }

    return 'g2ml-step-' . substr(hash('sha256', (string) $here['rows'][0]['here']), 0, 40); // 50 characters.
}

/**
 * Take the step lock on this connection without waiting. The engine holds it
 * for the whole of a call to g2ml_planRun(), so that a step it starts is seen
 * as possibly running for as long as the server is still working for that
 * request, even inside a stored procedure (where the server's process list
 * shows only the statement inside the procedure, not the marked CALL).
 *
 * @param  mysqli $db An open connection.
 * @return bool       True when this connection now holds it.
 */
function g2ml_planStepLockTake(mysqli $db): bool
{
    $name = g2ml_planStepLockName($db); // Which lock.

    if ($name === '') // No database: nothing can be locked.
    {
        return false;
    }

    $got = g2ml_ledgerRun($db, 'SELECT GET_LOCK(?, 0) AS `got`', 's', array($name)); // 0: do not wait.

    if ($got['ok'] !== true || count($got['rows']) === 0) // Could not ask.
    {
        return false;
    }

    return ((int) $got['rows'][0]['got'] === 1); // 1 means taken; 0 means another connection holds it.
}

/**
 * Let the step lock go on this connection. Safe to call when it is not held.
 *
 * @param  mysqli $db An open connection.
 * @return void
 */
function g2ml_planStepLockRelease(mysqli $db): void
{
    $name = g2ml_planStepLockName($db); // Which lock.

    if ($name !== '') // A database is selected.
    {
        g2ml_ledgerRun($db, 'SELECT RELEASE_LOCK(?) AS `released`', 's', array($name)); // NULL or 0 when it was not held: nothing to do.
    }
}

/**
 * Ask one probe check. Every name was checked when the list was read; it is
 * checked again here, because a name is put into the statement in backticks
 * and nothing that is not a plain name may get there.
 *
 * @param  mysqli               $db    An open connection.
 * @param  array<string, mixed> $check One check (see g2ml_stepsProbeChecks()).
 * @return bool|null                   True if it holds, false if not, null if it could not be asked.
 */
function g2ml_planProbeCheck(mysqli $db, array $check): ?bool
{
    if (!isset($check['check']) || !is_string($check['check'])) // Not a check.
    {
        return null;
    }

    foreach (array('table', 'column', 'index', 'name') as $field) // The name fields.
    {
        if (isset($check[$field]) && !g2ml_stepsIsName($check[$field])) // Never a name of another shape.
        {
            return null;
        }
    }

    $sql    = '';      // The question.
    $types  = '';      // Its value types.
    $values = array(); // Its values.

    // Choose the question to ask the database from the kind of check.
    switch ($check['check'])
    {
        case 'table':
            $sql    = 'SELECT COUNT(*) AS `found` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ?';
            $types  = 's';
            $values = array((string) $check['table']);
            break;

        // A column check asks about the column in the table.
        case 'column':
            $sql    = 'SELECT COUNT(*) AS `found` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `COLUMN_NAME` = ?';
            $types  = 'ss';
            $values = array((string) $check['table'], (string) $check['column']);
            break;

        // An index check asks about the index in the table.
        case 'index':
            $sql    = 'SELECT COUNT(*) AS `found` FROM `information_schema`.`STATISTICS` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `INDEX_NAME` = ?';
            $types  = 'ss';
            $values = array((string) $check['table'], (string) $check['index']);
            break;

        case 'indexColumn':
            $built = g2ml_stepsIndexColumnQuery($check); // The list's own question: does the index cover this column?

            if ($built === null) // Not a sound check.
            {
                return null;
            }

            // Use the question built for this check.
            $sql    = $built['sql'];
            $types  = $built['types'];
            $values = $built['values'];
            break;

        case 'columnLength':
            $built = g2ml_stepsColumnLengthQuery($check); // The list's own question: is the column at least this wide? (#402)

            if ($built === null) // Not a sound check.
            {
                return null;
            }

            $sql    = $built['sql'];    // The question.
            $types  = $built['types'];  // Its value types.
            $values = $built['values']; // Its values.
            break;

        case 'constraint': // A named rule on a table, such as a CHECK (#447).
            $sql    = 'SELECT COUNT(*) AS `found` FROM `information_schema`.`TABLE_CONSTRAINTS` WHERE `CONSTRAINT_SCHEMA` = DATABASE() AND `TABLE_NAME` = ? AND `CONSTRAINT_NAME` = ?'; // Is it there?
            $types  = 'ss'; // Two names.
            $values = array((string) $check['table'], (string) $check['name']); // Which rule.
            break;

        // A procedure check asks about the routine by name.
        case 'procedure':
            $sql    = 'SELECT COUNT(*) AS `found` FROM `information_schema`.`ROUTINES` WHERE `ROUTINE_SCHEMA` = DATABASE() AND `ROUTINE_NAME` = ? AND `ROUTINE_TYPE` = \'PROCEDURE\'';
            $types  = 's';
            $values = array((string) $check['name']);
            break;

        case 'setting':
            if (!isset($check['key']) || !is_string($check['key'])) // A key is needed.
            {
                return null;
            }

            // A settings check asks whether the setting row is there.
            $sql    = 'SELECT COUNT(*) AS `found` FROM `tblSettings` WHERE `settingID` = ?';
            $types  = 's';
            $values = array($check['key']);
            break;

        case 'wording':
            if (!isset($check['key'], $check['locale']) || !is_string($check['key']) || !is_string($check['locale'])) // Both are needed.
            {
                return null;
            }

            // A translation check asks whether the text is there for the locale.
            $sql    = 'SELECT COUNT(*) AS `found` FROM `tblTranslations` WHERE `localeCode` = ? AND `translationKey` = ?';
            $types  = 'ss';
            $values = array($check['locale'], $check['key']);
            break;

        case 'rowValue':
        case 'noRow': // The same question; the answer is turned round below.
            $built = g2ml_planRowValueQuery($check); // Built from plain names only.

            if ($built === null) // Not a sound check.
            {
                return null;
            }

            // Use the question built for this check.
            $sql    = $built['sql'];
            $types  = $built['types'];
            $values = $built['values'];
            break;

        default: // Not a known check: never guessed.
            return null;
    }

    $answer = g2ml_ledgerRun($db, $sql, $types, $values); // Ask.

    if ($answer['ok'] !== true)
    {
        // The table or column is not there at all: the check does not hold. Anything else could not be asked.
        if ($answer['errno'] === 1146 || $answer['errno'] === 1054)
        {
            return false;
        }

        // Any other failure means the check could not be asked.
        return null;
    }

    if (count($answer['rows']) === 0) // No answer row.
    {
        return null;
    }

    $found = ((int) $answer['rows'][0]['found'] > 0); // Found at least one.

    if ($check['check'] === 'noRow') // Holds only when NO such row is there.
    {
        return ($found === false);
    }

    return $found;
}

/**
 * Build the question for a 'rowValue' check: does a row exist whose columns
 * hold exactly these values? Text is compared byte for byte (CAST to BINARY),
 * so a value that differs only in capitals or trailing spaces does not count
 * as the same. This needs the connection to send text as utf8mb4, which the
 * engine checks before it asks anything.
 *
 * @param  array<string, mixed> $check The check.
 * @return array{sql: string, types: string, values: array<int, mixed>}|null Null when the check is not sound.
 */
function g2ml_planRowValueQuery(array $check): ?array
{
    if (!isset($check['table'], $check['where']) || !g2ml_stepsIsName($check['table']) || !is_array($check['where']) || count($check['where']) === 0)
    {
        return null;
    }

    $conditions = array(); // The WHERE parts.
    $types      = '';      // The value types.
    $values     = array(); // The values.

    foreach ($check['where'] as $column => $value) // Each column and value.
    {
        if (!g2ml_stepsIsName((string) $column)) // Never a name of another shape.
        {
            return null;
        }

        $name = '`' . (string) $column . '`'; // A plain name in backticks.

        if ($value === null) // "Is empty (NULL)".
        {
            $conditions[] = $name . ' IS NULL';
        }
        elseif (is_int($value)) // A whole number.
        {
            $conditions[] = $name . ' = ?';
            $types        = $types . 'i';
            $values[]     = $value;
        }
        elseif (is_string($value)) // Text, compared byte for byte.
        {
            $conditions[] = 'CAST(' . $name . ' AS BINARY) = CAST(? AS BINARY)';
            $types        = $types . 's';
            $values[]     = $value;
        }
        else // Anything else is not a sound check.
        {
            return null;
        }
    }

    return array(
        'sql'    => 'SELECT COUNT(*) AS `found` FROM (SELECT 1 FROM `' . (string) $check['table'] . '` WHERE ' . implode(' AND ', $conditions) . ' LIMIT 1) AS `probe`',
        'types'  => $types,
        'values' => $values,
    );
}

/**
 * Ask a step's probe: every check in turn.
 *
 *   'applied'      every check holds;
 *   'not-applied'  no check holds;
 *   'partial'      some hold and some do not;
 *   'unknown'      a check could not be asked;
 *   'none'         the step has no probe.
 *
 * @param  mysqli     $db    An open connection.
 * @param  mixed      $probe The step's 'probe' (null or a list of checks).
 * @return string
 */
function g2ml_planProbe(mysqli $db, $probe): string
{
    if ($probe === null || !is_array($probe) || count($probe) === 0) // No probe.
    {
        return 'none';
    }

    $held    = 0;     // Checks that hold.
    $unknown = false; // A check could not be asked.

    foreach ($probe as $check) // Each check.
    {
        if (!is_array($check)) // Not a check.
        {
            $unknown = true;
            continue;
        }

        $answer = g2ml_planProbeCheck($db, $check); // Ask it.

        // Count a check as unknown, as held, or as not held.
        if ($answer === null)
        {
            $unknown = true;
        }
        elseif ($answer === true)
        {
            $held = $held + 1;
        }
    }

    if ($unknown === true) // Never guess.
    {
        return 'unknown';
    }

    if ($held === count($probe)) // All hold.
    {
        return 'applied';
    }

    if ($held === 0) // None hold.
    {
        return 'not-applied';
    }

    return 'partial';
}

/**
 * Whether the database server may still be running a step, asked in two ways:
 *
 *   1. THE STEP LOCK (the main answer). Every call to g2ml_planRun() holds the
 *      step lock (g2ml_planStepLockTake()) on its connection from before its
 *      first step until it returns. If ANOTHER connection holds it, an engine
 *      request is still working on this database, or was cut off and the
 *      server has not finished its last statement yet: 'busy' is true, and any
 *      step recorded as started is treated as maybe still running. This works
 *      inside a stored procedure too, where the process list shows only the
 *      statement inside the procedure and not the marked CALL. The live
 *      site's own queries never take this lock, so they never make the engine
 *      wait, however busy the site is.
 *   2. THE MARKER COMMENT (a second check). Statements on this database, on
 *      other connections, whose text starts with the engine's marker comment
 *      name their step (see the file header). A database user without the
 *      PROCESS right sees only its own connections; the site and the wizard
 *      use the same user, so that is enough.
 *
 * If either question cannot be asked, 'ok' is false and the engine does not
 * guess: a person must check (fail closed).
 *
 * @param  mysqli $db An open connection.
 * @return array{ok: bool, busy: bool, steps: array<string, bool>} 'ok' false means it could not be told.
 */
function g2ml_planRunningSteps(mysqli $db): array
{
    $unknown = array('ok' => false, 'busy' => false, 'steps' => array()); // The answer when it cannot be told.
    $who     = g2ml_ledgerRun($db, 'SELECT CONNECTION_ID() AS `me`, DATABASE() AS `here`'); // This connection and database.

    // Say it cannot be told when the connection could not name itself.
    if ($who['ok'] !== true || count($who['rows']) === 0)
    {
        return $unknown;
    }

    $me   = (int) $who['rows'][0]['me'];      // This connection's number.
    $here = (string) $who['rows'][0]['here']; // This database's name.
    $name = g2ml_planStepLockName($db);       // The step lock's name.

    if ($name === '') // No database selected: nothing can be told.
    {
        return $unknown;
    }

    // 1. Who holds the step lock: NULL when nobody, otherwise the connection's number.
    $holder = g2ml_ledgerRun($db, 'SELECT IS_USED_LOCK(?) AS `holder`', 's', array($name));

    if ($holder['ok'] !== true || count($holder['rows']) === 0) // Could not be asked.
    {
        return $unknown;
    }

    $busy = false; // Nobody else holds it, so far.

    if ($holder['rows'][0]['holder'] !== null && (int) $holder['rows'][0]['holder'] !== $me) // Another connection holds it.
    {
        $busy = true;
    }

    // 2. The marker comments in the process list.
    $list = false; // The process list.

    try
    {
        // SHOW FULL PROCESSLIST works on MySQL and MariaDB alike and is not deprecated: https://dev.mysql.com/doc/refman/8.4/en/show-processlist.html
        $list = mysqli_query($db, 'SHOW FULL PROCESSLIST');
    }
    catch (mysqli_sql_exception $exception)
    {
        $list = false; // Refused.
    }

    if (!($list instanceof mysqli_result)) // Could not be read.
    {
        return $unknown;
    }

    $texts = array(); // Statement texts of other connections on this database.

    while (($row = mysqli_fetch_assoc($list)) !== null && $row !== false) // Each connection.
    {
        $row = array_change_key_case($row, CASE_LOWER); // Column names differ in capitals between servers.

        if (!isset($row['id'], $row['info']) || (int) $row['id'] === $me) // Idle, or this connection.
        {
            continue;
        }

        if (isset($row['db']) && (string) $row['db'] !== $here) // Another database.
        {
            continue;
        }

        $texts[] = (string) $row['info']; // Its statement.
    }

    mysqli_free_result($list); // Done with it.

    return array('ok' => true, 'busy' => $busy, 'steps' => g2ml_planMarkedSteps($texts));
}

/**
 * Recognise the state of the database the connection is on. Read-only.
 *
 * The answer:
 *   'ok'            false when the database could not be read at all;
 *   'state'         'fresh' (no tables of the site; the record's own two
 *                   tables may be there), 'adoptable' (the site's tables, with
 *                   tblSettings, but no record of steps), 'tracked' (the record
 *                   is there), 'other-tables' (tables, but not the site's) or
 *                   'unreadable';
 *   'database'      the database's name;
 *   'siteTableCount', 'hasLedger';
 *   'schemaRows'    how many schema steps the record holds (a fresh install
 *                   through the engine records them);
 *   'upgradeRows'   how many migration steps it holds (a finished fresh
 *                   install records them as baseline; an adopted database as
 *                   adopted or done);
 *   'installing'    true when a fresh install through the engine has started
 *                   and not finished;
 *   'channel'       'live', 'alpha', 'beta', 'rc' or 'unknown';
 *   'testCopy'      true for alpha, beta and rc;
 *   'suggestedMode' 'fresh', 'upgrade', 'test-copy' or 'none';
 *   'charsetOk'     whether the connection sends text as utf8mb4 (needed);
 *   'message'       a plain sentence.
 *
 * @param  mysqli               $db      An open connection to the site's database.
 * @param  string               $root    The copy's top folder, or the repository's.
 * @param  array<string, mixed> $options See g2ml_planOptions() ('copyChannel' only).
 * @return array<string, mixed>
 */
function g2ml_planDetectState(mysqli $db, string $root, array $options = array()): array
{
    $clean = g2ml_planOptions($options); // Checked options.

    return g2ml_planQuietly(function () use ($db, $root, $clean): array
    {
        return g2ml_planDetectInner($db, g2ml_planCopyRoot($root), $clean); // The work.
    });
}

/**
 * The work of g2ml_planDetectState(), with the reporting mode already quiet.
 *
 * @param  mysqli               $db       An open connection.
 * @param  string               $copyRoot The copy's top folder ('' if unknown).
 * @param  array<string, mixed> $opts     Checked options.
 * @return array<string, mixed>
 */
function g2ml_planDetectInner(mysqli $db, string $copyRoot, array $opts): array
{
    $answer = array(
        'ok'             => false,
        'state'          => 'unreadable',
        'database'       => '',
        'siteTableCount' => 0,
        'hasLedger'      => false,
        'schemaRows'     => 0,
        'upgradeRows'    => 0,
        'installing'     => false,
        'channel'        => 'unknown',
        'testCopy'       => false,
        'suggestedMode'  => 'none',
        'charsetOk'      => false,
        'message'        => '',
    ); // The answer so far.

    // Which copy this is: by its folder and marker file only (environment.php).
    if ($copyRoot !== '')
    {
        $answer['channel'] = g2ml_copyChannel($copyRoot);
    }

    // A page that set the copy's channel already (page_init.php) can only make it stricter.
    if (defined('G2ML_COPY_CHANNEL') && g2ml_isTestEnvironment((string) constant('G2ML_COPY_CHANNEL')))
    {
        $answer['channel'] = (string) constant('G2ML_COPY_CHANNEL');
    }

    // So can the caller (tests).
    if ($opts['copyChannel'] !== '')
    {
        $answer['channel'] = $opts['copyChannel'];
    }

    $answer['testCopy']  = g2ml_isTestEnvironment($answer['channel']); // alpha, beta or rc.
    $answer['charsetOk'] = (strtolower((string) mysqli_character_set_name($db)) === 'utf8mb4'); // Text must travel as utf8mb4.

    // The database the connection is on.
    $name = g2ml_ledgerRun($db, 'SELECT DATABASE() AS `here`');

    // Stop when no database is selected on the connection.
    if ($name['ok'] !== true || count($name['rows']) === 0 || $name['rows'][0]['here'] === null)
    {
        $answer['message'] = 'No database is selected on the connection, so nothing can be checked.';
        return $answer;
    }

    // Remember the database name.
    $answer['database'] = (string) $name['rows'][0]['here'];

    // Its tables.
    $tables = g2ml_ledgerRun($db, 'SELECT `TABLE_NAME` AS `name` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE()');

    // Stop when the list of tables could not be read.
    if ($tables['ok'] !== true)
    {
        $answer['message'] = 'The list of tables in the database could not be read.';
        return $answer;
    }

    $hasSettings = false; // The site's settings table.
    $ledgerFound = 0;     // The record's two tables.

    foreach ($tables['rows'] as $row) // Each table.
    {
        $table = (string) $row['name'];

        if ($table === 'tblUpgradeLedger' || $table === 'tblUpgradeRuns') // The record's own tables.
        {
            $ledgerFound = $ledgerFound + 1;
            continue;
        }

        $answer['siteTableCount'] = $answer['siteTableCount'] + 1; // Any other table.

        // Remember whether the settings table is there.
        if ($table === 'tblSettings')
        {
            $hasSettings = true;
        }
    }

    // Say whether both ledger tables are there, and that the look succeeded.
    $answer['hasLedger'] = ($ledgerFound === 2);
    $answer['ok']        = true;

    // What the record holds: has a fresh install started here, and has one finished?
    if ($answer['hasLedger'] === true)
    {
        $counts = g2ml_ledgerRun($db, 'SELECT SUM(`stepKind` = \'schema\') AS `schemaRows`, SUM(`stepKind` = \'migration\') AS `upgradeRows` FROM `tblUpgradeLedger`');

        // Stop when the record of steps could not be read.
        if ($counts['ok'] !== true || count($counts['rows']) === 0)
        {
            $answer['ok']      = false;
            $answer['state']   = 'unreadable';
            $answer['message'] = 'The record of steps could not be read.';
            return $answer;
        }

        $answer['schemaRows']  = (int) $counts['rows'][0]['schemaRows'];
        $answer['upgradeRows'] = (int) $counts['rows'][0]['upgradeRows'];
        $answer['installing']  = ($answer['schemaRows'] > 0 && $answer['upgradeRows'] === 0); // Started, and the baseline that ends it is not written yet.
    }

    if ($answer['siteTableCount'] === 0) // Nothing of the site yet.
    {
        $answer['state']   = 'fresh';
        $answer['message'] = 'The database is empty: a new installation can be made.';
    }
    elseif ($answer['hasLedger'] === true) // The record is there.
    {
        $answer['state']   = 'tracked';
        $answer['message'] = 'The database holds the site and a record of its steps.';
    }
    elseif ($hasSettings === true) // The site, installed before the record existed.
    {
        $answer['state']   = 'adoptable';
        $answer['message'] = 'The database holds the site but no record of its steps. Each step will be checked and recorded before anything runs.';
    }
    else // Tables that are not the site's.
    {
        $answer['state']   = 'other-tables';
        $answer['message'] = 'The database holds tables that are not this site\'s. Nothing will be installed into it; choose an empty database.';
    }

    // The mode that fits.
    if ($answer['state'] === 'fresh' || ($answer['state'] === 'tracked' && $answer['installing'] === true))
    {
        $answer['suggestedMode'] = 'fresh';
    }
    elseif ($answer['state'] === 'adoptable' || $answer['state'] === 'tracked')
    {
        $answer['suggestedMode'] = 'upgrade';
    }

    if ($answer['testCopy'] === true) // A test copy never installs and only adds.
    {
        if ($answer['suggestedMode'] === 'upgrade')
        {
            $answer['suggestedMode'] = 'test-copy';
        }
        else
        {
            $answer['suggestedMode'] = 'none';
        }
    }

    return $answer;
}

/**
 * Everything a plan needs before it can be made: the checked mode, the list of
 * steps (checked), the SQL folder and the state of the database. Read-only.
 *
 * @param  mysqli               $db   An open connection.
 * @param  string               $root The copy's top folder, or the repository's.
 * @param  string               $mode The mode asked for.
 * @param  array<string, mixed> $opts Checked options.
 * @return array<string, mixed> 'ok', 'status' ('ready', 'refused' or 'error'), 'message', 'mode', 'modeNote', 'manifest', 'sqlRoot', 'copyRoot', 'detect'.
 */
function g2ml_planPrepare(mysqli $db, string $root, string $mode, array $opts): array
{
    $answer = array('ok' => false, 'status' => 'error', 'message' => '', 'mode' => $mode, 'modeNote' => '', 'manifest' => array(), 'sqlRoot' => '', 'copyRoot' => '', 'detect' => array()); // So far.

    if ($mode === 'data-move') // The old-data move is not run here.
    {
        $answer['status']  = 'refused';
        $answer['message'] = 'The old-data move has its own stage in the wizard and its own access check (D-134); the plan engine does not run it.';
        return $answer;
    }

    if (!in_array($mode, g2ml_planModes(), true)) // Unknown mode.
    {
        $answer['status']  = 'refused';
        $answer['message'] = 'That is not a mode the plan engine knows (fresh, upgrade or test-copy).';
        return $answer;
    }

    $answer['copyRoot'] = g2ml_planCopyRoot($root); // The copy's top folder.

    // The list of steps: the real one, or the caller's (tests), checked the same way.
    if (is_array($opts['manifest']))
    {
        $answer['sqlRoot'] = $opts['sqlRoot'];
        $errors            = g2ml_stepsValidate($opts['manifest'], $opts['sqlRoot']);
        $manifest          = $opts['manifest'];

        if ($answer['copyRoot'] === '') // A test folder: the channel is read from the folder given.
        {
            $answer['copyRoot'] = rtrim($root, '/\\');
        }
    }
    else
    {
        if ($answer['copyRoot'] === '') // Not a copy of the site.
        {
            $answer['message'] = 'The folder given is not a copy of the site: it has no _sql/steps.json.';
            return $answer;
        }

        // Load the list of steps from the copy of the site.
        $answer['sqlRoot'] = $answer['copyRoot'] . DIRECTORY_SEPARATOR . '_sql';
        $loaded            = g2ml_stepsLoad($answer['sqlRoot'] . DIRECTORY_SEPARATOR . 'steps.json', $answer['sqlRoot']);
        $errors            = $loaded['errors'];
        $manifest          = $loaded['manifest'];
    }

    if (count($errors) > 0) // The list is not sound: nothing may run from it.
    {
        $answer['message'] = 'The list of database steps is not sound, so nothing will run: ' . $errors[0];
        return $answer;
    }

    $answer['manifest'] = $manifest; // Checked.

    $detect           = g2ml_planDetectInner($db, $answer['copyRoot'], $opts); // The database's state.
    $answer['detect'] = $detect;

    if ($detect['ok'] !== true) // Could not be read.
    {
        $answer['message'] = $detect['message'];
        return $answer;
    }

    if ($detect['charsetOk'] !== true) // The checks compare text byte for byte.
    {
        $answer['message'] = 'The database connection must use the utf8mb4 character set (mysqli_set_charset) before the steps can be checked.';
        return $answer;
    }

    // A test copy may only add: it never installs, and an upgrade becomes the test-copy mode.
    if ($detect['testCopy'] === true)
    {
        if ($mode === 'fresh')
        {
            $answer['status']  = 'refused';
            $answer['message'] = 'This is a test copy (' . $detect['channel'] . '). A test copy shares the live database and never makes a new installation.';
            return $answer;
        }

        // A test copy of the site uses the "test-copy" mode instead of "upgrade".
        if ($mode === 'upgrade')
        {
            $mode               = 'test-copy';
            $answer['mode']     = $mode;
            $answer['modeNote'] = 'This is a test copy, so only the steps that add (and change no existing row) are run.';
        }
    }

    // The mode must fit the database.
    if ($detect['state'] === 'other-tables')
    {
        $answer['status']  = 'refused';
        $answer['message'] = $detect['message'];
        return $answer;
    }

    // A new installation only into an empty database, or to finish one the engine started here and has not finished.
    // Once it has finished (its baseline is written), it is never "installed" again: that would write every upgrade step added since as baseline without running it.
    if ($mode === 'fresh' && !($detect['state'] === 'fresh' || ($detect['state'] === 'tracked' && $detect['installing'] === true)))
    {
        $answer['status']  = 'refused';
        $answer['message'] = 'This database already holds the site, so a new installation would treat its missing upgrades as done. Use the upgrade instead.';
        return $answer;
    }

    // Refuse a mode other than a new installation when the database is empty.
    if ($mode !== 'fresh' && $detect['state'] === 'fresh')
    {
        $answer['status']  = 'refused';
        $answer['message'] = 'The database is empty: make a new installation first.';
        return $answer;
    }

    // Refuse a mode other than a new installation when an installation was started and not finished.
    if ($mode !== 'fresh' && $detect['installing'] === true)
    {
        $answer['status']  = 'refused';
        $answer['message'] = 'A new installation was started here and has not finished. Finish it first.';
        return $answer;
    }

    // Everything checked out, so the plan is ready.
    $answer['ok']     = true;
    $answer['status'] = 'ready';

    return $answer;
}

/**
 * Gather the facts for every step of the mode and make the plan. Read-only.
 *
 * @param  mysqli               $db        An open connection.
 * @param  array<string, mixed> $prep      From g2ml_planPrepare().
 * @param  array<string, mixed> $opts      Checked options.
 * @param  array<string, mixed> $lockFacts 'ownRunID', 'liveRunID', 'resumeStepID', 'resumeIndex'.
 * @return array<string, mixed> 'items', 'currentPhase', 'nextPhase', 'summary', 'baselinePending', 'ledgerRows'.
 */
function g2ml_planCompute(mysqli $db, array $prep, array $opts, array $lockFacts): array
{
    $mode     = $prep['mode'];                   // The checked mode.
    $listMode = 'upgrade';                       // A test copy reads the upgrade list and marks what it may not run.

    // A new installation reads the "fresh" list.
    if ($mode === 'fresh')
    {
        $listMode = 'fresh';
    }

    $listed = g2ml_stepsForMode($prep['manifest'], $listMode, $prep['sqlRoot']); // The steps, in order.
    $steps  = $listed['steps'];

    // The data move and the actions, listed at the end so nobody forgets them.
    foreach ($prep['manifest']['steps'] as $entry) // Each entry.
    {
        if (is_array($entry) && isset($entry['kind'], $entry['file']) && ($entry['kind'] === 'data-move' || $entry['kind'] === 'action'))
        {
            $info             = $entry; // A copy.
            $info['stepID']   = g2ml_stepsStepID((string) $entry['kind'], (string) $entry['file']);
            $info['path']     = $prep['sqlRoot'] . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, (string) $entry['file']);
            $info['run']      = 1;
            $info['infoOnly'] = true;
            $steps[]          = $info;
        }
    }

    // The record, if it is there.
    $rows = array();

    // Read the ledger rows when the tables are there.
    if (g2ml_ledgerTablesExist($db))
    {
        $rows = g2ml_ledgerAll($db);
    }

    $state     = $prep['detect']['state'];    // As found before anything was written.
    $probeAll  = ($state === 'adoptable');    // No record: ask every probe.
    $probeNone = ($state === 'fresh');        // Empty: nothing can be there yet.
    $running   = null;                        // The process list, read only if needed.

    foreach ($steps as $position => $step) // Each step's facts.
    {
        $row                     = null; // Its record.
        $stepID                  = (string) $step['stepID'];

        // Take this step's record from the ledger, if it has one.
        if (isset($rows[$stepID]))
        {
            $row = $rows[$stepID];
        }

        // Add what the plan needs to know about the step: its record, its file checksum and what has not been checked yet.
        $step['ledgerRow']       = $row;
        $step['currentChecksum'] = g2ml_ledgerChecksumFile((string) $step['path']);
        $step['readable']        = ($step['currentChecksum'] !== '');
        $step['probeResult']     = 'not-checked';
        $step['stillRunning']    = 'not-checked';
        $step['stateful']        = null;
        $step['statementCount']  = 0;

        if (!isset($step['infoOnly'])) // A step of the mode.
        {
            $step['infoOnly'] = false;
        }

        $status = ''; // The record's status.

        // Take the status from the record, when it has one.
        if (is_array($row) && isset($row['stepStatus']))
        {
            $status = (string) $row['stepStatus'];
        }

        // Read the file's statements when the decision needs to know whether it can be cut.
        if ($step['readable'] === true && $step['infoOnly'] !== true && ($status === 'failed' || $status === 'started'))
        {
            $read = g2ml_sqlReadFile((string) $step['path']);

            // Read the file of a failed or started step, to know whether it can safely be run again and how many statements it has.
            if ($read['ok'] === true)
            {
                $step['stateful']       = g2ml_sqlClassify($read['statements'])['stateful'];
                $step['statementCount'] = count($read['statements']);
            }
        }

        // Ask the probe where it matters (see the file header).
        if ($step['infoOnly'] !== true && $probeNone === false)
        {
            $askProbe = false;

            if ($probeAll === true && $row === null) // Adopting.
            {
                $askProbe = true;
            }
            elseif ($row === null && $step['rerunnable'] !== true) // A new step that is not safe to run twice.
            {
                $askProbe = true;
            }
            elseif ($status === 'started' || $status === 'interrupted' || $status === 'failed') // Recovering.
            {
                $askProbe = true;
            }

            // Ask the step's check when one is needed.
            if ($askProbe === true)
            {
                $step['probeResult'] = g2ml_planProbe($db, $step['probe']);
            }
        }

        // Ask the server whether a started step is still running.
        if ($status === 'started' || $status === 'interrupted')
        {
            if ($running === null) // Read once.
            {
                $running = g2ml_planRunningSteps($db);
            }

            if ($running['ok'] !== true) // Could not be told: never guess.
            {
                $step['stillRunning'] = 'unknown';
            }
            elseif ($running['busy'] === true || isset($running['steps'][$stepID])) // Another engine connection is still working here, or its statement is seen.
            {
                $step['stillRunning'] = 'running';
            }
            else
            {
                $step['stillRunning'] = 'not-running';
            }
        }

        $steps[$position] = $step; // Keep the facts.
    }

    $facts = array(
        'mode'                 => $mode,
        'testCopy'             => ($mode === 'test-copy'),
        'ownRunID'             => (int) $lockFacts['ownRunID'],
        'liveRunID'            => (int) $lockFacts['liveRunID'],
        'resumeStepID'         => (string) $lockFacts['resumeStepID'],
        'resumeIndex'          => (int) $lockFacts['resumeIndex'],
        'maintenanceConfirmed' => $opts['maintenanceConfirmed'],
        'onlyAutomatic'        => $opts['onlyAutomatic'],
        'personDecisions'      => $opts['personDecisions'],
    ); // What the decisions need.

    $decided = g2ml_planDecideItems($steps, $facts); // The pure part.
    $summary = g2ml_planSummarise($decided['items'], $decided['currentPhase']);

    // A finished fresh install still has to record the upgrades it already contains.
    $baselinePending = false;

    if ($mode === 'fresh' && $summary['pending'] === 0 && g2ml_planStillInstalling($rows) === true) // Only while the install has not finished: the record holds no upgrade step yet.
    {
        $baselinePending = (count(g2ml_planBaselineSteps($prep, $rows)) > 0);
    }

    return array(
        'items'           => $decided['items'],
        'currentPhase'    => $decided['currentPhase'],
        'nextPhase'       => $decided['nextPhase'],
        'summary'         => $summary,
        'baselinePending' => $baselinePending,
        'ledgerRows'      => $rows,
    );
}

/**
 * Whether a fresh install is still going on, judged from the record as it is
 * now: no migration is recorded yet. The baseline that ends an install is
 * written only then, so it is written once and never again, even if the mode
 * check before it were ever got wrong.
 *
 * @param  array<string, array<string, mixed>> $rows The record, by step.
 * @return bool
 */
function g2ml_planStillInstalling(array $rows): bool
{
    foreach ($rows as $row) // Each recorded step.
    {
        if (isset($row['stepKind']) && (string) $row['stepKind'] === 'migration') // An upgrade step is recorded: the install has finished, or this is not an install.
        {
            return false;
        }
    }

    return true;
}

/**
 * The upgrade steps a finished fresh install must record as baseline: every
 * step of the upgrade list with no record yet (the migrations, and the second
 * run of 044). The data move and the actions are not in that list.
 *
 * @param  array<string, mixed>                $prep From g2ml_planPrepare().
 * @param  array<string, array<string, mixed>> $rows The record, by step.
 * @return array<int, array<string, string>>         In the shape g2ml_ledgerAdopt() takes.
 */
function g2ml_planBaselineSteps(array $prep, array $rows): array
{
    $listed = g2ml_stepsForMode($prep['manifest'], 'upgrade', $prep['sqlRoot']); // Every upgrade step.
    $todo   = array(); // The answer.

    foreach ($listed['steps'] as $step) // Each one.
    {
        if (isset($rows[$step['stepID']])) // Already recorded.
        {
            continue;
        }

        // Add the step to the list of steps to record.
        $todo[] = array(
            'stepID'   => (string) $step['stepID'],
            'kind'     => (string) $step['kind'],
            'fileName' => (string) $step['file'],
            'checksum' => g2ml_ledgerChecksumFile((string) $step['path']),
        );
    }

    return $todo;
}

// ============================================================================
// 4. THE PLAN (read-only) — called by the wizard
// ============================================================================

/**
 * Make the plan for a mode without changing anything. Show it before running.
 *
 * The answer:
 *   'ok'           true when a plan was made;
 *   'status'       'ready', 'refused' or 'error';
 *   'message'      a plain sentence;
 *   'mode'         the mode used (a test copy's 'upgrade' becomes 'test-copy');
 *   'modeNote'     a plain sentence when the mode was changed;
 *   'state'        the database's state (g2ml_planDetectState());
 *   'items'        one entry per step (see g2ml_planDecideItems());
 *   'currentPhase' the phase with work now ('' when nothing waits);
 *   'nextPhase'    the phase after it ('' when none);
 *   'summary'      see g2ml_planSummarise();
 *   'lockHolder'   the run that holds the lock now, or null.
 *
 * @param  mysqli               $db      An open connection to the site's database (utf8mb4).
 * @param  string               $root    The copy's top folder, or the repository's.
 * @param  string               $mode    'fresh', 'upgrade' or 'test-copy'.
 * @param  array<string, mixed> $options See g2ml_planOptions().
 * @return array<string, mixed>
 */
function g2ml_planBuild(mysqli $db, string $root, string $mode, array $options = array()): array
{
    $opts = g2ml_planOptions($options); // Checked options.

    return g2ml_planQuietly(function () use ($db, $root, $mode, $opts): array
    {
        $sessionSet = g2ml_planSetSession($db); // The session the SQL files are written for, before anything is read.
        $prep       = g2ml_planPrepare($db, $root, $mode, $opts); // Mode, list and state.
        $answer     = array(
            'ok'           => false,
            'status'       => $prep['status'],
            'message'      => $prep['message'],
            'mode'         => $prep['mode'],
            'modeNote'     => $prep['modeNote'],
            'state'        => $prep['detect'],
            'items'        => array(),
            'currentPhase' => '',
            'nextPhase'    => '',
            'summary'      => array(),
            'lockHolder'   => null,
        ); // So far.

        if ($sessionSet !== true) // The checks could not be trusted: say so instead of making a plan.
        {
            $answer['status']  = 'error';
            $answer['message'] = g2ml_planSessionSentence();
            return $answer;
        }

        if ($prep['ok'] !== true) // Refused or not readable.
        {
            return $answer;
        }

        $holder = null; // Who holds the lock.

        // Ask who holds the run lock, when its tables exist.
        if (g2ml_ledgerTablesExist($db))
        {
            $holder = g2ml_runLockHolder($db);
        }

        // A live run that is not the caller's own is "in progress"; the caller's own run is recognised by its number.
        $liveRun = 0;
        $ownRun  = 0;

        // Work out whether the lock is held by a live run of someone else or by the caller's own run.
        if (is_array($holder) && $holder['stale'] !== true)
        {
            if ($opts['runID'] > 0 && $opts['runID'] === (int) $holder['runID'])
            {
                $ownRun = $opts['runID'];
            }
            else
            {
                $liveRun = (int) $holder['runID'];
            }
        }

        $resumeStep  = ''; // A cut file of the caller's own run.
        $resumeIndex = 0;

        // Take the caller's own cut-off step and where to carry on, when the caller's own run is known.
        if ($ownRun > 0 && is_array($opts['resume']) && $opts['resume']['runID'] === $ownRun)
        {
            $resumeStep  = $opts['resume']['stepID'];
            $resumeIndex = $opts['resume']['nextIndex'];
        }

        $plan = g2ml_planCompute($db, $prep, $opts, array('ownRunID' => $ownRun, 'liveRunID' => $liveRun, 'resumeStepID' => $resumeStep, 'resumeIndex' => $resumeIndex)); // The plan.

        // Build the plan and put its parts into the answer.
        $answer['ok']           = true;
        $answer['status']       = 'ready';
        $answer['message']      = g2ml_planSentence($plan);
        $answer['items']        = $plan['items'];
        $answer['currentPhase'] = $plan['currentPhase'];
        $answer['nextPhase']    = $plan['nextPhase'];
        $answer['summary']      = $plan['summary'];
        $answer['lockHolder']   = $holder;

        return $answer;
    });
}

/**
 * One plain sentence about a plan.
 *
 * @param  array<string, mixed> $plan From g2ml_planCompute().
 * @return string
 */
function g2ml_planSentence(array $plan): string
{
    $summary = $plan['summary']; // The sums.

    if ($summary['pending'] === 0) // Nothing waits.
    {
        return g2ml_planDoneSentence($summary, 'There is nothing to do.');
    }

    $sentence = count($summary['toRun']) . ' step(s) will run'; // How many will run.

    if (count($summary['needsPerson']) > 0) // And how many need a person.
    {
        $sentence = $sentence . ', and ' . count($summary['needsPerson']) . ' need(s) a person';
    }

    // Finish the sentence.
    $sentence = $sentence . '.';

    if ($plan['currentPhase'] !== '' && $plan['currentPhase'] !== 'install') // In an upgrade, say which phase.
    {
        $sentence = $sentence . ' The next phase to run is ' . $plan['currentPhase'] . '.';
    }

    return $sentence;
}

// ============================================================================
// 5. RUNNING THE PLAN — called by the wizard
// ============================================================================

/**
 * Run one phase of the plan, within the time allowed for one request.
 *
 * What happens, in order:
 *   1. the mode, the list of steps and the database are checked (as for the
 *      plan); nothing is written if there is nothing to do;
 *   2. the record's two tables are made if they are missing;
 *   3. the run lock is taken (or the caller's own run is carried on with its
 *      'runID' and 'runToken'). If another run holds it, nothing is done;
 *   4. what is only recorded comes first: steps found in place by their check
 *      ('adopt'), steps whose changes are found in place after a cut-off or a
 *      failure ('record-done'), and a person's "done";
 *   5. then each step of the phase, in order: renew the lock, record
 *      "started", run the file's statements (each with its marker comment),
 *      record the progress, then "done" or "failed" with a plain sentence;
 *   6. a run stops cleanly: when the time allowed is used up (the next step
 *      is not started; a file that can be cut is cut, and 'progress' says
 *      where), at a failure (the step can be retried), or at a step that
 *      needs a person. When a fresh install's last step is done, every upgrade
 *      step is recorded as baseline.
 *
 * The answer:
 *   'ok'           false for 'refused', 'error', 'failed' and 'lost-lock';
 *   'status'       'finished' (nothing waits any more), 'phase-done' (this
 *                  phase is done; 'nextPhase' waits), 'paused' (time or step
 *                  limit: call again), 'failed', 'needs-person', 'waiting'
 *                  (the server is still running a step), 'in-progress'
 *                  (another run), 'waits-for-administrator', 'nothing-to-do',
 *                  'refused', 'lost-lock' or 'error';
 *   'message'      a plain sentence;
 *   'mode', 'modeNote', 'phase' (the phase run), 'nextPhase';
 *   'stepsRun'     one entry per step handled: 'stepID', 'file', 'outcome'
 *                  ('done', 'failed', 'cut', 'adopted' or 'recorded-done'),
 *                  'statementsRun', 'nextIndex', 'total', 'seconds', 'message';
 *   'remaining'    how many steps still wait;
 *   'progress'     null, or where a cut file stopped: pass it back as the
 *                  'resume' option with 'runID' and 'runToken';
 *   'runID', 'runToken'  the run lock, kept ONLY while 'status' is 'paused'
 *                  (keep the token secret, for example in the session);
 *   'lockReleased' true when the lock was given back;
 *   'holder'       the run that holds the lock, when refused;
 *   'plan'         the plan after the call (as g2ml_planBuild());
 *   'elapsedSeconds'.
 *
 * @param  mysqli               $db      An open connection to the site's database (utf8mb4).
 * @param  string               $root    The copy's top folder, or the repository's.
 * @param  string               $mode    'fresh', 'upgrade' or 'test-copy'.
 * @param  array<string, mixed> $options See g2ml_planOptions().
 * @return array<string, mixed>
 */
function g2ml_planRun(mysqli $db, string $root, string $mode, array $options = array()): array
{
    $startedAt = microtime(true);              // The clock for the time allowed.
    $opts      = g2ml_planOptions($options);   // Checked options.

    return g2ml_planQuietly(function () use ($db, $root, $mode, $opts, $startedAt): array
    {
        return g2ml_planRunInner($db, $root, $mode, $opts, $startedAt); // The work.
    });
}

/**
 * The answer of g2ml_planRun(), with every field present.
 *
 * @param  string $status  The status.
 * @param  string $message A plain sentence.
 * @return array<string, mixed>
 */
function g2ml_planRunAnswer(string $status, string $message): array
{
    $bad = array('refused', 'error', 'failed', 'lost-lock'); // Statuses that are not ok.

    return array(
        'ok'             => !in_array($status, $bad, true),
        'status'         => $status,
        'message'        => $message,
        'mode'           => '',
        'modeNote'       => '',
        'phase'          => '',
        'nextPhase'      => '',
        'stepsRun'       => array(),
        'remaining'      => 0,
        'progress'       => null,
        'runID'          => 0,
        'runToken'       => '',
        'lockReleased'   => false,
        'holder'         => null,
        'plan'           => array(),
        'elapsedSeconds' => 0.0,
    );
}

/**
 * Whether a plan has anything a run would write: something to record, a
 * person's decision to act on, a step of this phase that can run before the
 * first one that blocks, or a fresh install's baseline.
 *
 * @param  array<string, mixed> $plan From g2ml_planCompute().
 * @return bool
 */
function g2ml_planHasWork(array $plan): bool
{
    if ($plan['baselinePending'] === true) // A finished install still to record.
    {
        return true;
    }

    foreach ($plan['items'] as $item) // In order.
    {
        if ($item['action'] === 'adopt' || $item['action'] === 'record-done') // Something to record.
        {
            return true;
        }

        if ($item['action'] === 'needs-person' && $item['blocking'] === true && $item['ledgerState'] === 'in-progress') // A cut-off step still recorded as started: the record is put right.
        {
            return true;
        }
    }

    foreach ($plan['items'] as $item) // In order, this phase only.
    {
        if ($item['inCurrentPhase'] !== true)
        {
            continue;
        }

        if ($item['action'] === 'run') // A step that can run.
        {
            return true;
        }

        if ($item['blocking'] === true) // Nothing after this can run.
        {
            return false;
        }
    }

    return false;
}

/**
 * The status and sentence for a plan a run cannot (or need not) work on.
 *
 * @param  array<string, mixed> $plan From g2ml_planCompute().
 * @return array{status: string, message: string}
 */
function g2ml_planIdleStatus(array $plan): array
{
    if ($plan['summary']['pending'] === 0) // Nothing waits at all.
    {
        return array('status' => 'nothing-to-do', 'message' => g2ml_planDoneSentence($plan['summary'], 'There is nothing to do.'));
    }

    if ($plan['summary']['stopsAt'] !== '') // Something in this phase stops the run.
    {
        $status = 'needs-person'; // The usual reason.

        foreach ($plan['items'] as $item) // Find the item.
        {
            if ($item['stepID'] === $plan['summary']['stopsAt'])
            {
                if ($item['action'] === 'wait')
                {
                    $status = 'waiting';
                }
                elseif ($item['action'] === 'in-progress' || $item['action'] === 'waits-for-administrator')
                {
                    $status = $item['action'];
                }

                // Stop looking once the stopping item is found.
                break;
            }
        }

        // Give back the status and the reason the run stops.
        return array('status' => $status, 'message' => $plan['summary']['stopReason']);
    }

    return array('status' => 'nothing-to-do', 'message' => 'Nothing in this phase can run now.');
}

/**
 * The sentence for a plan with nothing waiting. On a test copy it also says
 * how many steps wait for the live copy, so "done" is never read as "the
 * database is up to date".
 *
 * @param  array<string, mixed> $summary From g2ml_planSummarise().
 * @param  string               $extra   A sentence to add ('' for none).
 * @return string
 */
function g2ml_planDoneSentence(array $summary, string $extra): string
{
    $waiting = count($summary['waitsForLive']) + (int) $summary['counts']['blocked']; // Steps only live can run, and steps that need them.

    if ($waiting > 0) // A test copy with steps left for live.
    {
        return 'Every step this test copy may run is done. ' . $waiting . ' step(s) wait for the live copy.';
    }

    $sentence = 'Every step is applied.'; // Nothing waits.

    // Add the extra words, when there are any.
    if ($extra !== '')
    {
        $sentence = $sentence . ' ' . $extra;
    }

    return $sentence;
}

/**
 * The run's heartbeat count (it goes up by one at every renewal), or -1 when
 * it cannot be read. Used to tell whether anything ran since a request
 * stopped cleanly (see g2ml_planResumeFacts()).
 *
 * @param  mysqli $db    An open connection.
 * @param  int    $runID The run.
 * @return int
 */
function g2ml_planHeartbeatCount(mysqli $db, int $runID): int
{
    $answer = g2ml_ledgerRun($db, 'SELECT `heartbeatCount` FROM `tblUpgradeRuns` WHERE `runID` = ? AND `lockSlot` = 1', 'i', array($runID));

    // Give back minus one when the run's lock row cannot be found.
    if ($answer['ok'] !== true || count($answer['rows']) === 0)
    {
        return -1;
    }

    return (int) $answer['rows'][0]['heartbeatCount'];
}

/**
 * Check a caller's 'resume' before it is trusted. A cut file is carried on
 * from where it stopped ONLY when all of these hold: it is this run's own
 * step; the heartbeat count is the one returned when the request stopped
 * cleanly (so no later request started running statements and then died);
 * the record still says "started" by this run, at the same statement; the
 * file is unchanged; and the file is one that can be cut. Otherwise the step
 * is treated as cut off (see the file header). Read-only.
 *
 * @param  mysqli                     $db             An open connection.
 * @param  array<string, mixed>       $prep           From g2ml_planPrepare().
 * @param  array<string, mixed>|null  $resume         The checked 'resume' option.
 * @param  int                        $ownRunID       The run this call holds.
 * @param  int                        $heartbeatCount The count read before this call renewed.
 * @return array{stepID: string, index: int}          '' and 0 when not trusted.
 */
function g2ml_planResumeFacts(mysqli $db, array $prep, ?array $resume, int $ownRunID, int $heartbeatCount): array
{
    $none = array('stepID' => '', 'index' => 0); // Not trusted.

    // Trust the resume facts only when they match this run and its heartbeat count.
    if ($resume === null || $resume['runID'] !== $ownRunID || $heartbeatCount < 0 || $resume['heartbeatCount'] !== $heartbeatCount)
    {
        return $none;
    }

    $row = g2ml_ledgerGet($db, $resume['stepID']); // The record of the step.

    // Trust the step's record only when it is still started, belongs to this run and matches the resume facts.
    if (!is_array($row) || (string) $row['stepStatus'] !== 'started' || (int) $row['runID'] !== $ownRunID || (int) $row['statementsDone'] !== $resume['nextIndex'])
    {
        return $none;
    }

    $listed = g2ml_stepsForMode($prep['manifest'], 'upgrade', $prep['sqlRoot']); // Find the step's file.

    // Find the step in the list for the mode.
    if ($prep['mode'] === 'fresh')
    {
        $listed = g2ml_stepsForMode($prep['manifest'], 'fresh', $prep['sqlRoot']);
    }

    foreach ($listed['steps'] as $step) // Each step.
    {
        if ($step['stepID'] !== $resume['stepID'])
        {
            continue;
        }

        $checksum = g2ml_ledgerChecksumFile((string) $step['path']); // The file now.

        if ($checksum === '' || !hash_equals((string) $row['fileChecksum'], $checksum)) // Changed since.
        {
            return $none;
        }

        $read = g2ml_sqlReadFile((string) $step['path']); // Its statements.

        if ($read['ok'] !== true || g2ml_sqlClassify($read['statements'])['stateful'] === true || $resume['nextIndex'] > count($read['statements']))
        {
            return $none; // A file that runs whole is never carried on part way.
        }

        // Carry on with the step part way.
        return array('stepID' => $resume['stepID'], 'index' => $resume['nextIndex']);
    }

    return $none;
}

/**
 * The work of g2ml_planRun(), with the reporting mode already quiet.
 *
 * @param  mysqli               $db        An open connection.
 * @param  string               $root      The copy's top folder, or the repository's.
 * @param  string               $mode      The mode asked for.
 * @param  array<string, mixed> $opts      Checked options.
 * @param  float                $startedAt When the call began (microtime).
 * @return array<string, mixed>
 */
function g2ml_planRunInner(mysqli $db, string $root, string $mode, array $opts, float $startedAt): array
{
    if (g2ml_planSetSession($db) !== true) // The session the SQL files are written for: without it, nothing runs.
    {
        return g2ml_planRunAnswer('error', g2ml_planSessionSentence());
    }

    $prep = g2ml_planPrepare($db, $root, $mode, $opts); // Mode, list and state.

    if ($prep['ok'] !== true) // Refused or not readable: nothing is written.
    {
        $answer         = g2ml_planRunAnswer($prep['status'], $prep['message']);
        $answer['mode'] = $prep['mode'];

        // Give back the answer for a plan that is not ready.
        return $answer;
    }

    $mode = $prep['mode']; // A test copy's upgrade became 'test-copy'.

    // 1. Look first, without writing: is there anything to do?
    $look = g2ml_planCompute($db, $prep, $opts, array('ownRunID' => $opts['runID'], 'liveRunID' => 0, 'resumeStepID' => '', 'resumeIndex' => 0));

    // A phase asked for by name must be the one with work now.
    if ($opts['phase'] !== '' && $look['currentPhase'] !== '' && $opts['phase'] !== $look['currentPhase'])
    {
        if ($opts['phase'] === 'before-code' && $look['currentPhase'] === 'after-code') // Nothing waits before the code any more.
        {
            $answer = g2ml_planRunAnswer('nothing-to-do', 'Nothing waits in the before-code phase. Next: the after-code phase.');
        }
        elseif ($opts['phase'] === 'after-code') // Too early.
        {
            $answer = g2ml_planRunAnswer('refused', 'The steps before the new code must be done first.');
        }
        else // A phase this mode does not have.
        {
            $answer = g2ml_planRunAnswer('refused', 'That phase is not part of this mode.');
        }

        // Add the mode and the next phase to the answer.
        $answer['mode']      = $mode;
        $answer['modeNote']  = $prep['modeNote'];
        $answer['nextPhase'] = $look['currentPhase'];

        // Give back the answer.
        return $answer;
    }

    // Report when there is nothing left to do and no run is in progress.
    if (g2ml_planHasWork($look) === false && ($opts['runID'] === 0 || !g2ml_ledgerTablesExist($db)))
    {
        $idle                = g2ml_planIdleStatus($look);
        $answer              = g2ml_planRunAnswer($idle['status'], $idle['message']);
        $answer['mode']      = $mode;
        $answer['modeNote']  = $prep['modeNote'];
        $answer['phase']     = $look['currentPhase'];
        $answer['nextPhase'] = $look['nextPhase'];
        $answer['remaining'] = $look['summary']['pending'];
        $answer['plan']      = g2ml_planPublic($prep, $look, null);

        // Give back the answer for an idle plan.
        return $answer;
    }

    // 2. The record's tables.
    if (g2ml_ledgerEnsureTables($db) !== true)
    {
        $answer         = g2ml_planRunAnswer('error', 'The record of steps (tblUpgradeLedger and tblUpgradeRuns) could not be made. Check that the database user may create tables.');
        $answer['mode'] = $mode;

        // Give back the failure to make the record of steps.
        return $answer;
    }

    // 3. The run lock.
    $context = g2ml_planContext($opts, $prep);  // Who is running it.
    $runID   = 0;                               // The run this call holds.
    $token   = '';                              // Its secret.
    $note    = '';                              // Anything worth saying about the lock.
    $count   = -1;                              // The heartbeat count before this call renewed.

    if ($opts['runID'] > 0 && $opts['runToken'] !== '') // The caller's own run.
    {
        $count = g2ml_planHeartbeatCount($db, $opts['runID']); // Read before renewing.

        if (g2ml_runLockRenew($db, $opts['runID'], $opts['runToken']) === true)
        {
            $runID = $opts['runID'];
            $token = $opts['runToken'];
        }
        else // The run ended or was taken over: start a new one if the lock is free.
        {
            $note  = 'The earlier run no longer held the lock, so a new run was started.';
            $count = -1;
        }
    }

    if ($runID === 0) // Take the lock.
    {
        $context['runID'] = 0;
        $lock             = g2ml_runLockAcquire($db, $context, $opts['takeOverStale']);

        // Refuse when the run lock could not be taken.
        if ($lock['acquired'] !== true)
        {
            $answer           = g2ml_planRunAnswer('refused', g2ml_planLockSentence($lock['reason']));
            $answer['mode']   = $mode;
            $answer['holder'] = $lock['holder'];

            // A failure of the lock itself is an error, not only a refusal.
            if ($lock['reason'] === 'error')
            {
                $answer['status'] = 'error';
            }

            // Give back the refusal.
            return $answer;
        }

        // Keep the run number and token of the lock just taken.
        $runID = (int) $lock['runID'];
        $token = (string) $lock['token'];

        // Note when the lock was taken over from a run that had stopped.
        if ($lock['reason'] === 'taken-over')
        {
            $note = 'The run lock was taken over from a run that had stopped saying it was working.';
        }
    }

    if ($opts['onRunLock'] !== null) // The caller keeps the run now, in case this request never returns.
    {
        call_user_func($opts['onRunLock'], $runID, $token); // Told.
    }

    // The step lock: held for the whole call, so that while the server still works for this request (even inside a stored procedure, and even after PHP was stopped), any other request sees it as busy (see g2ml_planRunningSteps()).
    if (g2ml_planStepLockTake($db) !== true)
    {
        $message = 'The database server is still working on a step for an earlier request (or the check for that could not be made), so nothing was started. Wait a few minutes and try again; if it goes on for more than an hour, check in phpMyAdmin (the Processes tab) what is running for this database.';
        g2ml_runLockRelease($db, $runID, $token, 'stopped', $message); // Nothing was done under the run lock: give it back.

        // Report that the run is waiting and that the lock was given back.
        $answer                 = g2ml_planRunAnswer('waiting', $message);
        $answer['mode']         = $mode;
        $answer['modeNote']     = $prep['modeNote'];
        $answer['lockReleased'] = true;

        // Give back the waiting answer.
        return $answer;
    }

    $context['runID'] = $runID; // Every record names the run.

    // 4. The plan under the lock.
    $resume = g2ml_planResumeFacts($db, $prep, $opts['resume'], $runID, $count);
    $plan   = g2ml_planCompute($db, $prep, $opts, array('ownRunID' => $runID, 'liveRunID' => 0, 'resumeStepID' => $resume['stepID'], 'resumeIndex' => $resume['index']));

    $answer              = g2ml_planRunAnswer('finished', ''); // Filled in below.
    $answer['mode']      = $mode;
    $answer['modeNote']  = $prep['modeNote'];
    $answer['phase']     = $plan['currentPhase'];
    $answer['runID']     = $runID;
    $answer['runToken']  = $token;
    $stop                = array('status' => '', 'message' => ''); // Why the run stopped, if it did.

    // 5. Recording only: adopt and record-done, whatever the phase.
    foreach ($plan['items'] as $item) // Each item.
    {
        if ($item['action'] === 'adopt')
        {
            $message = 'Found already in place by its check.';

            // Say who found the changes in place: the step's own check or an administrator.
            if ($item['byPerson'] === true)
            {
                $message = 'An administrator checked that its changes are in place.';
            }

            // Record the step as adopted and add it to the list of steps run.
            g2ml_ledgerRecordMarked($db, $item['stepID'], $item['kind'], $item['file'], g2ml_planChecksumOf($prep, $item), 'adopted', $context, $message);
            $answer['stepsRun'][] = g2ml_planStepResult($item, 'adopted', 0, 0, 0, 0.0, $message);
        }
        elseif ($item['action'] === 'record-done')
        {
            $message = 'Its check showed its changes in place after it was cut off or failed.';

            // Say who found the changes in place: the step's own check or an administrator.
            if ($item['byPerson'] === true)
            {
                $message = 'An administrator checked that its changes are in place.';
            }

            $done = 0; // Statements recorded so far.

            // Take the number of statements recorded so far from the ledger row, when there is one.
            if (isset($plan['ledgerRows'][$item['stepID']]['statementsDone']))
            {
                $done = (int) $plan['ledgerRows'][$item['stepID']]['statementsDone'];
            }

            // The ledger finishes only a row this run holds, so the failed or cut-off row is first taken over by this run ("started"), then finished as done, both under the lock.
            g2ml_ledgerRecordStart($db, $item['stepID'], $item['kind'], $item['file'], g2ml_planChecksumOf($prep, $item), $context, $runID, $token, ($item['rerunnable'] === true));
            g2ml_ledgerRecordFinish($db, $item['stepID'], 'done', $done, $message, $runID, $token);
            $answer['stepsRun'][] = g2ml_planStepResult($item, 'recorded-done', 0, $done, 0, 0.0, $message);
        }
        elseif ($item['action'] === 'needs-person' && $item['blocking'] === true && $item['ledgerState'] === 'in-progress')
        {
            g2ml_ledgerMarkInterrupted($db, $item['stepID'], 'Cut off part way; a person must check it.', $runID, $token); // So the record says what happened.
        }
    }

    // 6. The steps of this phase, in order.
    $applied      = g2ml_planAppliedFiles($plan['items']); // Files whose first run is applied, for the 'after' check.
    $stepsStarted = 0;                                      // Steps run in this call.

    foreach ($plan['items'] as $item) // In order.
    {
        if ($item['inCurrentPhase'] !== true || $item['infoOnly'] === true) // Another phase, or not part of the run.
        {
            continue;
        }

        if (in_array($item['action'], array('skip', 'report-changed', 'adopt', 'record-done', 'waits-for-live', 'blocked'), true)) // Nothing to run.
        {
            continue;
        }

        if ($item['action'] !== 'run') // A person, the server or another run must act first.
        {
            $idle = g2ml_planIdleStatus(array('summary' => array('pending' => 1, 'stopsAt' => $item['stepID'], 'stopReason' => $item['reason']), 'items' => array($item)));
            $stop = $idle;
            break;
        }

        // Everything it needs must be applied by now (the list's order makes sure of it; this is the safety check).
        foreach ($item['after'] as $needed)
        {
            if (g2ml_planFileInPlan($plan['items'], $needed) && !isset($applied[$needed]) && !($item['run'] === 2 && $needed === $item['file']))
            {
                $stop = array('status' => 'needs-person', 'message' => g2ml_planStepLabel($item) . ' needs ' . $needed . ' first, and it is not applied yet.');
                break 2;
            }
        }

        if ($item['run'] === 2 && !isset($applied[$item['file']])) // The second run needs the first.
        {
            $stop = array('status' => 'needs-person', 'message' => g2ml_planStepLabel($item) . ' needs its first run first.');
            break;
        }

        if (g2ml_planShouldStartStep(microtime(true) - $startedAt, $opts['budgetSeconds'], $stepsStarted, $opts['maxSteps']) === false) // Out of time or steps.
        {
            $stop = array('status' => 'paused', 'message' => 'Stopped to stay within the time allowed for one request. Continue to carry on.');
            break;
        }

        if (g2ml_planSetSession($db) !== true) // A step's own SET statements stay on the connection: start each step from the session the files are written for.
        {
            $stop = array('status' => 'error', 'message' => g2ml_planSessionSentence());
            break;
        }

        $stepsStarted = $stepsStarted + 1; // One more step this call.
        $ran          = g2ml_planRunStep($db, $prep, $item, $context, $runID, $token, $opts, $startedAt); // Run it.

        $answer['stepsRun'][] = $ran['result']; // What happened.

        if ($ran['status'] === 'done') // Finished: later steps may need it.
        {
            if ($item['run'] === 1)
            {
                $applied[$item['file']] = true;
            }

            // Go on to the next step.
            continue;
        }

        if ($ran['status'] === 'cut') // The file was cut: carry on next time.
        {
            $answer['progress'] = $ran['progress'];
            $stop               = array('status' => 'paused', 'message' => 'Stopped part way through ' . g2ml_planStepLabel($item) . ' to stay within the time allowed for one request. Continue to carry on.');
            break;
        }

        // Failed, or the lock was lost.
        $stop = array('status' => $ran['status'], 'message' => $ran['message']);
        break;
    }

    // 7. Finish: a fresh install records its baseline; the plan is made again.
    if ($stop['status'] === '' || $stop['status'] === 'needs-person' || $stop['status'] === 'waiting')
    {
        $after = g2ml_planCompute($db, $prep, $opts, array('ownRunID' => $runID, 'liveRunID' => 0, 'resumeStepID' => '', 'resumeIndex' => 0));

        if ($stop['status'] === '' && $after['baselinePending'] === true) // The install is complete: record what it contains.
        {
            g2ml_ledgerAdopt($db, g2ml_planBaselineSteps($prep, $after['ledgerRows']), $context, 'baseline');
            $after = g2ml_planCompute($db, $prep, $opts, array('ownRunID' => $runID, 'liveRunID' => 0, 'resumeStepID' => '', 'resumeIndex' => 0));
        }
    }
    else
    {
        $after = g2ml_planCompute($db, $prep, $opts, array('ownRunID' => $runID, 'liveRunID' => 0, 'resumeStepID' => (string) g2ml_planResumeField($answer['progress'], 'stepID'), 'resumeIndex' => (int) g2ml_planResumeField($answer['progress'], 'nextIndex')));
    }

    if ($stop['status'] === '') // Got through the phase.
    {
        if ($after['summary']['pending'] === 0)
        {
            $stop = array('status' => 'finished', 'message' => g2ml_planDoneSentence($after['summary'], ''));
        }
        elseif ($after['currentPhase'] !== '' && $after['currentPhase'] !== $plan['currentPhase'])
        {
            $stop = array('status' => 'phase-done', 'message' => 'The steps of this phase are done. Next: the ' . $after['currentPhase'] . ' phase.');
        }
        else
        {
            $idle = g2ml_planIdleStatus($after);
            $stop = $idle;
        }
    }

    // Put the final status, message, remaining steps and next phase into the answer.
    $answer['status']    = $stop['status'];
    $answer['message']   = $stop['message'];
    $answer['ok']        = !in_array($stop['status'], array('refused', 'error', 'failed', 'lost-lock'), true);
    $answer['remaining'] = $after['summary']['pending'];
    $answer['nextPhase'] = $after['nextPhase'];

    if ($stop['status'] === 'phase-done') // The phase that comes next.
    {
        $answer['nextPhase'] = $after['currentPhase'];
    }

    if ($note !== '') // Something about the lock.
    {
        $answer['message'] = $answer['message'] . ' ' . $note;
    }

    // 8. The lock: kept only while paused, so the next request carries on the same run.
    if ($stop['status'] === 'paused')
    {
        if ($answer['progress'] !== null) // The resume needs the heartbeat count as it is now.
        {
            g2ml_runLockRenew($db, $runID, $token);
            $answer['progress']['heartbeatCount'] = g2ml_planHeartbeatCount($db, $runID);
        }
    }
    elseif ($stop['status'] !== 'lost-lock')
    {
        $runStatus = 'stopped'; // Ended for a reason a person or a later call deals with.

        // Choose the status the run's record ends with.
        if ($stop['status'] === 'finished' || $stop['status'] === 'phase-done')
        {
            $runStatus = 'finished';
        }
        elseif ($stop['status'] === 'failed')
        {
            $runStatus = 'failed';
        }

        // Give back the lock and clear the run number and token from the answer.
        $answer['lockReleased'] = g2ml_runLockRelease($db, $runID, $token, $runStatus, $answer['message']);
        $answer['runID']        = 0;
        $answer['runToken']     = '';
    }
    else
    {
        $answer['runID']    = 0;
        $answer['runToken'] = '';
    }

    g2ml_planStepLockRelease($db); // This call is over: no step of it is running any more.

    // Add the public plan and the time taken to the answer.
    $answer['plan']           = g2ml_planPublic($prep, $after, null);
    $answer['elapsedSeconds'] = round(microtime(true) - $startedAt, 3);

    return $answer;
}

/**
 * The sentence when the connection's session could not be set.
 *
 * @return string
 */
function g2ml_planSessionSentence(): string
{
    return 'The database connection could not be given the settings the database steps are written for (utf8mb4 text, the UTC time zone and the strict SQL mode), so nothing was checked or run. Check that the database server is working, then try again.';
}

/**
 * Read one field of a 'progress' array, or null.
 *
 * @param  array<string, mixed>|null $progress The progress, or null.
 * @param  string                    $field    The field.
 * @return mixed
 */
function g2ml_planResumeField(?array $progress, string $field)
{
    if ($progress === null || !isset($progress[$field]))
    {
        return null;
    }

    return $progress[$field];
}

/**
 * A plan in the shape g2ml_planBuild() returns, for a run's answer.
 *
 * @param  array<string, mixed>      $prep   From g2ml_planPrepare().
 * @param  array<string, mixed>      $plan   From g2ml_planCompute().
 * @param  array<string, mixed>|null $holder The lock holder, if known.
 * @return array<string, mixed>
 */
function g2ml_planPublic(array $prep, array $plan, ?array $holder): array
{
    return array(
        'ok'           => true,
        'status'       => 'ready',
        'message'      => g2ml_planSentence($plan),
        'mode'         => $prep['mode'],
        'modeNote'     => $prep['modeNote'],
        'state'        => $prep['detect'],
        'items'        => $plan['items'],
        'currentPhase' => $plan['currentPhase'],
        'nextPhase'    => $plan['nextPhase'],
        'summary'      => $plan['summary'],
        'lockHolder'   => $holder,
    );
}

/**
 * The "who ran it" context for the record, with the copy's name filled in.
 *
 * @param  array<string, mixed> $opts Checked options.
 * @param  array<string, mixed> $prep From g2ml_planPrepare().
 * @return array<string, mixed>
 */
function g2ml_planContext(array $opts, array $prep): array
{
    $context = $opts['context']; // What the caller gave.

    if (!isset($context['via'])) // The wizard, unless the caller says otherwise.
    {
        $context['via'] = 'wizard';
    }

    if (!isset($context['copyName']) && $prep['detect']['channel'] !== 'unknown') // The copy, from its folder.
    {
        $context['copyName'] = $prep['detect']['channel'];
    }

    return $context;
}

/**
 * A plain sentence for a lock that could not be taken.
 *
 * @param  string $reason From g2ml_runLockAcquire().
 * @return string
 */
function g2ml_planLockSentence(string $reason): string
{
    if ($reason === 'held')
    {
        return 'Another administrator, or another browser tab, is running the steps now. Nothing was done; try again when it has finished.';
    }

    // Another run holds the lock but has gone quiet.
    if ($reason === 'stale')
    {
        return 'Another run holds the lock but has not said it is working for 10 minutes. Nothing was done. Tick "take over the stopped run" to carry on in its place.';
    }

    return 'The run lock could not be taken because the database refused. Nothing was done.';
}

/**
 * The checksum of an item's file now.
 *
 * @param  array<string, mixed> $prep From g2ml_planPrepare().
 * @param  array<string, mixed> $item The plan's item.
 * @return string
 */
function g2ml_planChecksumOf(array $prep, array $item): string
{
    return g2ml_ledgerChecksumFile($prep['sqlRoot'] . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $item['file']));
}

/**
 * The files whose first run counts as applied in a plan, for the 'after'
 * check.
 *
 * @param  array<int, array<string, mixed>> $items The plan's items.
 * @return array<string, bool>
 */
function g2ml_planAppliedFiles(array $items): array
{
    $applied = array(); // The answer.

    foreach ($items as $item) // Each item.
    {
        if ($item['infoOnly'] !== true && $item['run'] === 1 && in_array($item['action'], array('skip', 'report-changed', 'adopt', 'record-done'), true))
        {
            $applied[$item['file']] = true;
        }
    }

    return $applied;
}

/**
 * Whether a file is part of the plan (a file the mode does not list is taken
 * as already present).
 *
 * @param  array<int, array<string, mixed>> $items The plan's items.
 * @param  string                           $file  The file.
 * @return bool
 */
function g2ml_planFileInPlan(array $items, string $file): bool
{
    foreach ($items as $item) // Each item.
    {
        if ($item['infoOnly'] !== true && $item['file'] === $file)
        {
            return true;
        }
    }

    return false;
}

/**
 * One entry of a run's 'stepsRun'.
 *
 * @param  array<string, mixed> $item          The plan's item.
 * @param  string               $outcome       'done', 'failed', 'cut', 'adopted' or 'recorded-done'.
 * @param  int                  $statementsRun Statements run in this call.
 * @param  int                  $nextIndex     Where the file stands now.
 * @param  int                  $total         Statements in the file.
 * @param  float                $seconds       How long it took.
 * @param  string               $message       A plain sentence.
 * @return array<string, mixed>
 */
function g2ml_planStepResult(array $item, string $outcome, int $statementsRun, int $nextIndex, int $total, float $seconds, string $message): array
{
    return array(
        'stepID'        => $item['stepID'],
        'file'          => $item['file'],
        'outcome'       => $outcome,
        'statementsRun' => $statementsRun,
        'nextIndex'     => $nextIndex,
        'total'         => $total,
        'seconds'       => round($seconds, 3),
        'message'       => $message,
    );
}

/**
 * Run ONE step (or the next part of it): renew the lock, record "started"
 * (unless carrying on this run's own cut file), run the statements with their
 * marker comments, then record the progress and "done" or "failed".
 *
 * @param  mysqli               $db        An open connection.
 * @param  array<string, mixed> $prep      From g2ml_planPrepare().
 * @param  array<string, mixed> $item      The plan's item (action 'run').
 * @param  array<string, mixed> $context   Who is running it (with 'runID').
 * @param  int                  $runID     The run.
 * @param  string               $token     The run's secret.
 * @param  array<string, mixed> $opts      Checked options.
 * @param  float                $startedAt When the call began.
 * @return array{status: string, message: string, result: array<string, mixed>, progress: array<string, mixed>|null}
 */
function g2ml_planRunStep(mysqli $db, array $prep, array $item, array $context, int $runID, string $token, array $opts, float $startedAt): array
{
    $label    = g2ml_planStepLabel($item);                                                                   // For the sentences.
    $path     = $prep['sqlRoot'] . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $item['file']); // The file.
    $began    = microtime(true);                                                                             // This step's clock.
    $checksum = g2ml_ledgerChecksumFile($path);                                                              // The file as it is now.
    $read     = g2ml_sqlReadFile($path);                                                                     // Its statements.
    $start    = (int) $item['startIndex'];                                                                   // Where to begin.

    // Still ours? Renew before anything is written.
    if (g2ml_runLockRenew($db, $runID, $token) !== true)
    {
        $message = 'This run no longer holds the run lock (another run took it over), so it stopped before ' . $label . '.';

        // Report that this run lost the lock before the step.
        return array('status' => 'lost-lock', 'message' => $message, 'result' => g2ml_planStepResult($item, 'failed', 0, $start, 0, 0.0, $message), 'progress' => null);
    }

    if ($read['ok'] !== true || $checksum === '') // The file cannot be read.
    {
        $message = 'The file for ' . $label . ' could not be read, so it was not run.';
        g2ml_ledgerRecordStart($db, $item['stepID'], $item['kind'], $item['file'], $checksum, $context, $runID, $token, ($item['rerunnable'] === true));
        g2ml_ledgerRecordFinish($db, $item['stepID'], 'failed', 0, $message, $runID, $token);

        // Report that the step's file could not be read.
        return array('status' => 'failed', 'message' => $message, 'result' => g2ml_planStepResult($item, 'failed', 0, 0, 0, 0.0, $message), 'progress' => null);
    }

    $total = count($read['statements']); // Statements in the file.

    if ($start < 0 || $start > $total) // Never outside the file.
    {
        $start = 0;
    }

    // Record "started", unless this run is carrying on its own cut file (the record already says so, at this statement).
    if ($item['resumeOwn'] !== true)
    {
        // Under the lock, in the same statement; a finished step is started again only when it is safe to run twice.
        if (g2ml_ledgerRecordStart($db, $item['stepID'], $item['kind'], $item['file'], $checksum, $context, $runID, $token, ($item['rerunnable'] === true)) !== true)
        {
            $message = trim('The start of ' . $label . ' could not be recorded, so it was not run. ' . g2ml_ledgerLastRefusal()); // The ledger's own plain reason.

            // Report that the start of the step could not be recorded.
            return array('status' => 'error', 'message' => $message, 'result' => g2ml_planStepResult($item, 'failed', 0, $start, $total, 0.0, $message), 'progress' => null);
        }

        if ($start > 0) // Carrying on after the statements that ran before.
        {
            g2ml_ledgerRecordProgress($db, $item['stepID'], $start, $runID, $token);
        }
    }

    // The time left for this call; the runner always runs at least one statement.
    $left = $opts['budgetSeconds'] - (microtime(true) - $startedAt);

    // Never leave less than a thousandth of a second, so at least one statement runs.
    if ($left < 0.001)
    {
        $left = 0.001;
    }

    $runOptions = array('maxSeconds' => $left); // Stop a file that can be cut when time runs out.

    if ($opts['maxStatements'] > 0) // A limit on statements per call.
    {
        $runOptions['maxStatements'] = $opts['maxStatements'];
    }

    $marked = g2ml_planMarkStatements($read['statements'], $item['stepID'], $runID); // With the marker comment.
    $ran    = g2ml_sqlRunStatements($db, $marked, $start, $runOptions);              // Run them.
    $count  = 0;                                                                       // Statements run in this call.

    foreach ($ran['results'] as $result) // Count them.
    {
        if ($result['outcome'] === 'done')
        {
            $count = $count + 1;
        }
    }

    $seconds = microtime(true) - $began; // How long it took.

    // Still ours? If not, the other run decides what happened to this step.
    if (g2ml_runLockRenew($db, $runID, $token) !== true)
    {
        $message = 'This run lost the run lock while ' . $label . ' was running. The run that took over will check the step.';

        // Report that this run lost the lock while the step ran.
        return array('status' => 'lost-lock', 'message' => $message, 'result' => g2ml_planStepResult($item, 'failed', $count, (int) $ran['nextIndex'], $total, $seconds, $message), 'progress' => null);
    }

    if ($ran['failed'] === true) // A statement failed.
    {
        $message = 'A statement of ' . $label . ' failed.'; // The fallback sentence.

        foreach ($ran['results'] as $result) // The failure's own plain sentence.
        {
            if ($result['outcome'] === 'failed')
            {
                $message = 'Statement ' . ($result['index'] + 1) . ' of ' . $total . ' in ' . $label;

                if ($result['kind'] !== '') // What kind of statement.
                {
                    $message = $message . ' (' . $result['kind'] . ')';
                }

                // Complete the message with the reason.
                $message = $message . ' failed: ' . $result['error'] . ' Fix the cause, then run the steps again.';
            }
        }

        // Record the failure with how far the step got.
        g2ml_ledgerRecordFinish($db, $item['stepID'], 'failed', (int) $ran['nextIndex'], $message, $runID, $token);

        // Report the failure.
        return array('status' => 'failed', 'message' => $message, 'result' => g2ml_planStepResult($item, 'failed', $count, (int) $ran['nextIndex'], $total, $seconds, $message), 'progress' => null);
    }

    if ($ran['finished'] === true) // All of it ran.
    {
        g2ml_ledgerRecordFinish($db, $item['stepID'], 'done', $total, '', $runID, $token);

        // Report that the step is done.
        return array('status' => 'done', 'message' => '', 'result' => g2ml_planStepResult($item, 'done', $count, $total, $total, $seconds, ''), 'progress' => null);
    }

    // Cut part way (time or statement limit): record where, and tell the caller.
    g2ml_ledgerRecordProgress($db, $item['stepID'], (int) $ran['nextIndex'], $runID, $token);
    $message  = 'Stopped after statement ' . (int) $ran['nextIndex'] . ' of ' . $total . '.';
    $progress = array(
        'runID'          => $runID,
        'stepID'         => $item['stepID'],
        'nextIndex'      => (int) $ran['nextIndex'],
        'total'          => $total,
        'heartbeatCount' => -1,
    ); // The heartbeat count is filled in when the call ends.

    return array('status' => 'cut', 'message' => $message, 'result' => g2ml_planStepResult($item, 'cut', $count, (int) $ran['nextIndex'], $total, $seconds, $message), 'progress' => $progress);
}
