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
 * Unit tests — the plan engine, the parts with no database (piece W4, #383;
 * web/_functions/setup/plan_engine.php)
 * ============================================================================
 *
 * The plan is decided from a table of facts about each step (what the record
 * says, what its check found, whether the server is still running it), so it
 * can be tested with no database. This file checks that decision across:
 * a fresh install, every state the record can hold, adoption by checks, a
 * step that was cut off or failed, a migration whose file changed after it ran,
 * a test copy, the two phases of an upgrade, maintenance, the automatic subset
 * against the steps that wait for an administrator (D-129), the data move and
 * the actions, the time allowance, the marker comment (which must not change
 * how the runner reads any real statement), the options, and the house rules
 * on the engine's own source. It also makes plans from the REAL list of steps.
 *
 * The database side is tests/integration/plan_engine_test.php.
 *
 * Helper names start g2ml_w4u_ so they cannot clash with other test files.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (W4)
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/setup/plan_engine.php';

/**
 * A made-up step, with facts that can be changed per test.
 *
 * @param  string               $name      The file name without folder or .sql.
 * @param  array<string, mixed> $overrides Fields to change.
 * @return array<string, mixed>
 */
function g2ml_w4u_step(string $name, array $overrides = array()): array
{
    $kind = 'migration'; // The usual kind.

    // The kind the test asks for replaces the usual one.
    if (isset($overrides['kind']))
    {
        $kind = (string) $overrides['kind'];
    }

    // Build the step with a safe default for every field, in the folder that fits its kind.
    $folders = array('migration' => 'migrations', 'seed' => 'seeds', 'procedure' => 'procedures', 'schema' => 'schema', 'data-move' => 'migrations', 'action' => 'migrations');
    $step    = array(
        'stepID'                  => $kind . ':' . $name,
        'file'                    => $folders[$kind] . '/' . $name . '.sql',
        'kind'                    => $kind,
        'run'                     => 1,
        'phase'                   => 'any',
        'rerunnable'              => true,
        'sharedSafe'              => true,
        'automaticallyApplicable' => false,
        'needsMaintenance'        => false,
        'existingData'            => 'untouched',
        'touches'                 => array(),
        'after'                   => array(),
        'ledgerRow'               => null,
        'currentChecksum'         => str_repeat('a', 64),
        'probeResult'             => 'not-checked',
        'stillRunning'            => 'not-checked',
        'stateful'                => false,
        'statementCount'          => 10,
        'readable'                => true,
        'infoOnly'                => false,
    );

    // Apply the changes the test asks for.
    foreach ($overrides as $key => $value)
    {
        $step[$key] = $value;
    }

    return $step;
}

/**
 * A made-up record row.
 *
 * @param  string $status         The step status.
 * @param  string $checksum       The stored checksum ('' means the file as it is now).
 * @param  int    $runID          The run that wrote it.
 * @param  int    $statementsDone Statements done.
 * @return array<string, mixed>
 */
function g2ml_w4u_row(string $status, string $checksum = '', int $runID = 0, int $statementsDone = 0): array
{
    if ($checksum === '')
    {
        $checksum = str_repeat('a', 64);
    }

    return array('stepStatus' => $status, 'fileChecksum' => $checksum, 'runID' => $runID, 'statementsDone' => $statementsDone);
}

/**
 * Decide a list of steps and return the items keyed by step ID, plus the phases.
 *
 * @param  array<int, array<string, mixed>> $steps The steps.
 * @param  array<string, mixed>             $facts The facts.
 * @return array<string, mixed>
 */
function g2ml_w4u_decide(array $steps, array $facts = array()): array
{
    $decided = g2ml_planDecideItems($steps, $facts);
    $byID    = array();

    // Key each decided item by its step identity.
    foreach ($decided['items'] as $item)
    {
        $byID[$item['stepID']] = $item;
    }

    return array('items' => $byID, 'list' => $decided['items'], 'currentPhase' => $decided['currentPhase'], 'nextPhase' => $decided['nextPhase']);
}

/**
 * The steps of the REAL list for a mode, each with the facts of a database
 * that has never seen them (no record, no checks asked).
 *
 * @param  string $mode 'fresh' or 'upgrade'.
 * @return array<int, array<string, mixed>>
 */
function g2ml_w4u_realSteps(string $mode): array
{
    $loaded = g2ml_stepsLoad();
    assert_true($loaded['ok'], 'the real list of steps loads: ' . implode(' ', $loaded['errors']));
    $listed = g2ml_stepsForMode($loaded['manifest'], $mode);
    assert_true($listed['ok']);

    return $listed['steps'];
}

// Test: plan engine (W4): a fresh install runs every step, in one phase called install
test('plan engine (W4): a fresh install runs every step, in one phase called install', function (): void
{
    $plan = g2ml_w4u_decide(array(
        g2ml_w4u_step('010_core', array('kind' => 'schema')),
        g2ml_w4u_step('sp_lookup', array('kind' => 'procedure', 'sharedSafe' => false)),
        g2ml_w4u_step('001_tiers', array('kind' => 'seed', 'rerunnable' => false, 'phase' => 'after-code')),
    ), array('mode' => 'fresh'));

    // A fresh install must be in the install phase with no next phase.
    assert_same('install', $plan['currentPhase']);
    assert_same('', $plan['nextPhase']);

    // Every step must run from the start, in the single install phase.
    foreach ($plan['items'] as $item)
    {
        assert_same('run', $item['action'], $item['stepID']);
        assert_same(0, $item['startIndex']);
        assert_same('install', $item['effectivePhase'], 'an after-code seed is still in the one install phase');
        assert_true($item['inCurrentPhase']);
        assert_same('new', $item['ledgerState']);
    }
});

test('plan engine (W4): each state the record can hold gives the right action', function (): void
{
    $changed = str_repeat('b', 64); // A different checksum: the file changed since.

    // Build one step for each state a record can be in, with its record, and decide them.
    $plan = g2ml_w4u_decide(array(
        g2ml_w4u_step('101_done', array('ledgerRow' => g2ml_w4u_row('done'))),
        g2ml_w4u_step('102_baseline_changed', array('ledgerRow' => g2ml_w4u_row('baseline', $changed))),
        g2ml_w4u_step('103_adopted', array('ledgerRow' => g2ml_w4u_row('adopted'))),
        g2ml_w4u_step('104_skipped', array('ledgerRow' => g2ml_w4u_row('skipped'))),
        g2ml_w4u_step('105_frozen', array('ledgerRow' => g2ml_w4u_row('done', $changed))),
        g2ml_w4u_step('106_words', array('kind' => 'seed', 'ledgerRow' => g2ml_w4u_row('done', $changed))),
        g2ml_w4u_step('107_replaces', array('kind' => 'seed', 'rerunnable' => false, 'sharedSafe' => false, 'existingData' => 'changes', 'ledgerRow' => g2ml_w4u_row('done', $changed))),
        g2ml_w4u_step('sp_x', array('kind' => 'procedure', 'sharedSafe' => false, 'ledgerRow' => g2ml_w4u_row('done', $changed))),
        g2ml_w4u_step('108_unreadable_now', array('ledgerRow' => g2ml_w4u_row('done'), 'currentChecksum' => '', 'readable' => false)),
        g2ml_w4u_step('109_new'),
    ), array('mode' => 'upgrade'));

    // Take the decided items.
    $items = $plan['items'];

    // Recorded steps are skipped, and a migration whose file changed after it ran is reported as changed instead of being run again.
    assert_same('skip', $items['migration:101_done']['action']);
    assert_same('report-changed', $items['migration:102_baseline_changed']['action'], 'a migration is frozen once recorded, even as baseline');
    assert_same('skip', $items['migration:103_adopted']['action']);
    assert_same('skip', $items['migration:104_skipped']['action']);
    assert_same('report-changed', $items['migration:105_frozen']['action'], 'a migration whose file changed after it ran is never run again');
    assert_false($items['migration:105_frozen']['blocking'], 'a changed file is reported but does not stop the run');
    assert_contains('changed after it was applied', $items['migration:105_frozen']['reason']);
    assert_same('run', $items['seed:106_words']['action'], 'a seed that may run twice is offered again when its file changes');
    assert_same('offer-again', $items['seed:106_words']['ledgerState']);
    assert_same('report-changed', $items['seed:107_replaces']['action'], 'a seed that may NOT run twice is frozen like a migration');
    assert_same('run', $items['procedure:sp_x']['action'], 'a changed procedure is re-imported');
    assert_same('skip', $items['migration:108_unreadable_now']['action'], 'an applied step whose file cannot be read now is still applied');
    assert_same('run', $items['migration:109_new']['action']);
});

// Test: plan engine (W4): adopting a database with no record follows the checks and never runs a step to find out
test('plan engine (W4): adopting a database with no record follows the checks and never runs a step to find out', function (): void
{
    $plan = g2ml_w4u_decide(array(
        g2ml_w4u_step('201_found', array('rerunnable' => false, 'probeResult' => 'applied')),
        g2ml_w4u_step('202_found_rerunnable', array('probeResult' => 'applied')),
        g2ml_w4u_step('203_missing', array('rerunnable' => false, 'probeResult' => 'not-applied')),
        g2ml_w4u_step('204_partly', array('rerunnable' => false, 'probeResult' => 'partial')),
        g2ml_w4u_step('205_unknown', array('rerunnable' => false, 'probeResult' => 'unknown')),
        g2ml_w4u_step('206_partly_rerunnable', array('probeResult' => 'partial')),
        g2ml_w4u_step('207_no_probe', array('probeResult' => 'none')),
    ), array('mode' => 'upgrade'));

    // Take the decided items.
    $items = $plan['items'];

    // A step whose check holds is adopted, one with no trace is run, and a half-there step that is unsafe to repeat is left for a person and blocks.
    assert_same('adopt', $items['migration:201_found']['action']);
    assert_same('adopt', $items['migration:202_found_rerunnable']['action']);
    assert_same('run', $items['migration:203_missing']['action']);
    assert_same('needs-person', $items['migration:204_partly']['action'], 'partly there and not safe to repeat: a person decides');
    assert_true($items['migration:204_partly']['blocking']);
    assert_same('needs-person', $items['migration:205_unknown']['action'], 'a check that could not be asked is never taken as an answer');
    assert_contains('could not be completed', $items['migration:205_unknown']['reason']);
    assert_same('run', $items['migration:206_partly_rerunnable']['action'], 'safe to repeat: it simply runs');
    assert_same('run', $items['migration:207_no_probe']['action']);
});

test('plan engine (W4): a step that was cut off is decided by the server, then the check, then whether it may run twice', function (): void
{
    $dead = g2ml_w4u_row('started', '', 3, 4); // Started by run 3, which is not alive.

    // Build cut-off steps whose server process is still running, cannot be told, or has stopped, each with its own check result.
    $plan = g2ml_w4u_decide(array(
        g2ml_w4u_step('301_still_running', array('ledgerRow' => $dead, 'stillRunning' => 'running')),
        g2ml_w4u_step('302_cannot_tell', array('ledgerRow' => $dead, 'stillRunning' => 'unknown')),
        g2ml_w4u_step('303_complete', array('ledgerRow' => $dead, 'stillRunning' => 'not-running', 'rerunnable' => false, 'probeResult' => 'applied')),
        g2ml_w4u_step('304_rerunnable', array('ledgerRow' => $dead, 'stillRunning' => 'not-running', 'probeResult' => 'partial')),
        g2ml_w4u_step('305_not_rerunnable', array('ledgerRow' => $dead, 'stillRunning' => 'not-running', 'rerunnable' => false, 'probeResult' => 'not-applied')),
        g2ml_w4u_step('306_marked', array('ledgerRow' => g2ml_w4u_row('interrupted', '', 3, 2), 'stillRunning' => 'not-running', 'probeResult' => 'none')),
    ), array('mode' => 'upgrade', 'ownRunID' => 9));

    // Take the decided items.
    $items = $plan['items'];

    // A step still running must wait; when the server cannot tell, a person decides (nobody guesses); a finished one is recorded done, and a cut-off one that may run twice starts again from its top.
    assert_same('wait', $items['migration:301_still_running']['action'], 'never started twice while the server works on it');
    assert_true($items['migration:301_still_running']['blocking']);
    assert_same('needs-person', $items['migration:302_cannot_tell']['action'], 'no process list: never guess');
    assert_contains('Processes tab', $items['migration:302_cannot_tell']['reason']);
    assert_same('record-done', $items['migration:303_complete']['action']);
    assert_same('run', $items['migration:304_rerunnable']['action']);
    assert_same(0, $items['migration:304_rerunnable']['startIndex'], 'a cut-off step that may run twice starts again from its top');
    assert_true($items['migration:304_rerunnable']['recovery']);
    assert_same('needs-person', $items['migration:305_not_rerunnable']['action'], 'never re-run blindly');
    assert_same('run', $items['migration:306_marked']['action']);
});

test('plan engine (W4): a cut-off step that is safe to run twice runs again from its top even when its check holds (it may have stopped part way)', function (): void
{
    $dead = g2ml_w4u_row('started', '', 3, 4); // Started by run 3, which is not alive.

    // Build cut-off steps that are safe or unsafe to repeat, with checks that hold.
    $plan = g2ml_w4u_decide(array(
        g2ml_w4u_step('307_safe_check_holds', array('ledgerRow' => $dead, 'stillRunning' => 'not-running', 'probeResult' => 'applied')),
        g2ml_w4u_step('308_safe_marked_check_holds', array('ledgerRow' => g2ml_w4u_row('interrupted', '', 3, 2), 'stillRunning' => 'not-running', 'probeResult' => 'applied')),
        g2ml_w4u_step('309_unsafe_check_holds', array('ledgerRow' => $dead, 'stillRunning' => 'not-running', 'rerunnable' => false, 'probeResult' => 'applied')),
    ), array('mode' => 'upgrade', 'ownRunID' => 9));

    // Take the decided items.
    $items = $plan['items'];

    // A probe checks only some of a step's changes, so "the check holds" does not prove the step ran to its end.
    assert_same('run', $items['migration:307_safe_check_holds']['action'], $items['migration:307_safe_check_holds']['reason']);
    assert_same(0, $items['migration:307_safe_check_holds']['startIndex'], 'it starts again from its first statement');
    assert_true($items['migration:307_safe_check_holds']['recovery']);
    assert_same('run', $items['migration:308_safe_marked_check_holds']['action'], $items['migration:308_safe_marked_check_holds']['reason']);
    assert_same(0, $items['migration:308_safe_marked_check_holds']['startIndex']);

    // A step that is NOT safe to run twice keeps the old answer: its check holding is the best evidence there is.
    assert_same('record-done', $items['migration:309_unsafe_check_holds']['action']);
});

test('plan engine (W4): a run is started only when it will write something, including putting right a cut-off step that needs a person', function (): void
{
    $dead = g2ml_w4u_row('started', '', 3, 1); // Started by run 3, which is not alive.

    // A cut-off step still recorded as "started" that needs a person: the run marks it as cut off.
    $started = g2ml_w4u_decide(array(
        g2ml_w4u_step('311_started_needs_person', array('ledgerRow' => $dead, 'stillRunning' => 'not-running', 'rerunnable' => false, 'probeResult' => 'not-applied')),
    ), array('mode' => 'upgrade'));
    assert_true(g2ml_planHasWork(array('baselinePending' => false, 'items' => $started['items'])));

    // Already marked as cut off: nothing to write until a person decides.
    $marked = g2ml_w4u_decide(array(
        g2ml_w4u_step('312_marked_needs_person', array('ledgerRow' => g2ml_w4u_row('interrupted', '', 3, 1), 'stillRunning' => 'not-running', 'rerunnable' => false, 'probeResult' => 'not-applied')),
    ), array('mode' => 'upgrade'));
    assert_false(g2ml_planHasWork(array('baselinePending' => false, 'items' => $marked['items'])));

    // Waiting for the server: nothing is written either.
    $busy = g2ml_w4u_decide(array(
        g2ml_w4u_step('313_still_running', array('ledgerRow' => $dead, 'stillRunning' => 'running')),
    ), array('mode' => 'upgrade'));
    assert_false(g2ml_planHasWork(array('baselinePending' => false, 'items' => $busy['items'])));

    // A finished install whose upgrade steps are still to be recorded as baseline.
    assert_true(g2ml_planHasWork(array('baselinePending' => true, 'items' => array())));
});

// Test: plan engine (W4): a started step is carried on only by its own run with a resume, and left alone while another live run works on it
test('plan engine (W4): a started step is carried on only by its own run with a resume, and left alone while another live run works on it', function (): void
{
    $mine  = g2ml_w4u_row('started', '', 7, 25);
    $other = g2ml_w4u_row('started', '', 8, 3);

    // Build steps started by this run, by this run without a resume, and by another live run.
    $plan = g2ml_w4u_decide(array(
        g2ml_w4u_step('401_mine_resumed', array('ledgerRow' => $mine)),
        g2ml_w4u_step('402_mine_no_resume', array('ledgerRow' => $mine, 'stillRunning' => 'not-running', 'rerunnable' => false, 'probeResult' => 'not-applied')),
        g2ml_w4u_step('403_other_live', array('ledgerRow' => $other)),
    ), array('mode' => 'upgrade', 'ownRunID' => 7, 'liveRunID' => 8, 'resumeStepID' => 'migration:401_mine_resumed', 'resumeIndex' => 25));

    // Take the decided items.
    $items = $plan['items'];

    // Only its own step with a resume carries on; without a resume it needs a person; another live run's step is left alone.
    assert_same('run', $items['migration:401_mine_resumed']['action']);
    assert_same(25, $items['migration:401_mine_resumed']['startIndex']);
    assert_true($items['migration:401_mine_resumed']['resumeOwn']);
    assert_same('needs-person', $items['migration:402_mine_no_resume']['action'], 'without a matching resume the own step is treated as cut off');
    assert_same('in-progress', $items['migration:403_other_live']['action']);
    assert_true($items['migration:403_other_live']['blocking']);
});

// Test: plan engine (W4): a failed step is retried from the right place, or left for a person
test('plan engine (W4): a failed step is retried from the right place, or left for a person', function (): void
{
    $changed = str_repeat('c', 64);

    // Build failed steps that can be cut, can be run whole again, are done after all, and cannot be run whole again.
    $plan = g2ml_w4u_decide(array(
        g2ml_w4u_step('501_cuttable', array('rerunnable' => false, 'ledgerRow' => g2ml_w4u_row('failed', '', 2, 6), 'stateful' => false, 'statementCount' => 10)),
        g2ml_w4u_step('502_whole_rerunnable', array('ledgerRow' => g2ml_w4u_row('failed', '', 2, 0), 'stateful' => true)),
        g2ml_w4u_step('503_whole_done_after_all', array('rerunnable' => false, 'ledgerRow' => g2ml_w4u_row('failed', '', 2, 0), 'stateful' => true, 'probeResult' => 'applied')),
        g2ml_w4u_step('504_whole_not_rerunnable', array('rerunnable' => false, 'ledgerRow' => g2ml_w4u_row('failed', '', 2, 0), 'stateful' => true, 'probeResult' => 'partial')),
        g2ml_w4u_step('505_file_fixed_rerunnable', array('ledgerRow' => g2ml_w4u_row('failed', $changed, 2, 6), 'stateful' => false)),
        g2ml_w4u_step('506_file_fixed_not_rerunnable', array('rerunnable' => false, 'ledgerRow' => g2ml_w4u_row('failed', $changed, 2, 6), 'stateful' => false)),
        g2ml_w4u_step('507_record_past_end', array('rerunnable' => false, 'ledgerRow' => g2ml_w4u_row('failed', '', 2, 99), 'stateful' => false, 'statementCount' => 10, 'probeResult' => 'not-applied')),
    ), array('mode' => 'upgrade'));

    // Take the decided items.
    $items = $plan['items'];

    // A cuttable file carries on from the failed statement, and a whole rerunnable one starts from the top; one done after all is recorded as done.
    assert_same('run', $items['migration:501_cuttable']['action']);
    assert_same(6, $items['migration:501_cuttable']['startIndex'], 'a file that can be cut carries on from the statement that failed');
    assert_same('run', $items['migration:502_whole_rerunnable']['action']);
    assert_same(0, $items['migration:502_whole_rerunnable']['startIndex']);
    assert_same('record-done', $items['migration:503_whole_done_after_all']['action']);
    assert_same('needs-person', $items['migration:504_whole_not_rerunnable']['action']);
    assert_same('run', $items['migration:505_file_fixed_rerunnable']['action']);
    assert_same(0, $items['migration:505_file_fixed_rerunnable']['startIndex'], 'a changed file starts again from its top');
    assert_same('needs-person', $items['migration:506_file_fixed_not_rerunnable']['action']);
    assert_same('needs-person', $items['migration:507_record_past_end']['action'], 'a record that does not fit the file is never trusted');
});

// Test: plan engine (W4): a person's decision counts only where the plan asks for one
test('plan engine (W4): a person\'s decision counts only where the plan asks for one', function (): void
{
    $dead  = g2ml_w4u_row('started', '', 3, 4);
    $steps = array(
        g2ml_w4u_step('601_partly_new', array('rerunnable' => false, 'probeResult' => 'partial')),
        g2ml_w4u_step('602_cut_off', array('rerunnable' => false, 'ledgerRow' => $dead, 'stillRunning' => 'not-running', 'probeResult' => 'not-applied')),
        g2ml_w4u_step('603_runs_anyway'),
        g2ml_w4u_step('604_still_running', array('ledgerRow' => $dead, 'stillRunning' => 'running')),
    );

    // Build the decisions a person made for several steps.
    $plan = g2ml_w4u_decide($steps, array('mode' => 'upgrade', 'personDecisions' => array(
        'migration:601_partly_new'     => 'done',
        'migration:602_cut_off'        => 'run-again',
        'migration:603_runs_anyway'    => 'done',
        'migration:604_still_running'  => 'run-again',
    )));

    // Take the decided items.
    $items = $plan['items'];

    // A person's decision counts only where the plan asked for one.
    assert_same('adopt', $items['migration:601_partly_new']['action'], 'a step with no record that a person checked is adopted');
    assert_true($items['migration:601_partly_new']['byPerson']);
    assert_same('run', $items['migration:602_cut_off']['action']);
    assert_same(0, $items['migration:602_cut_off']['startIndex']);
    assert_true($items['migration:602_cut_off']['byPerson']);
    assert_same('run', $items['migration:603_runs_anyway']['action'], 'a step that can simply run is not marked done by a person');
    assert_false($items['migration:603_runs_anyway']['byPerson']);
    assert_same('wait', $items['migration:604_still_running']['action'], 'a person cannot start a step the server is still running');

    // A person's answer of done on a cut-off step must record it as done.
    $done = g2ml_w4u_decide(array($steps[1]), array('mode' => 'upgrade', 'personDecisions' => array('migration:602_cut_off' => 'done')));
    assert_same('record-done', $done['items']['migration:602_cut_off']['action']);
});

// Test: plan engine (W4): a test copy runs only the steps that add, and never one that changes existing rows
test('plan engine (W4): a test copy runs only the steps that add, and never one that changes existing rows', function (): void
{
    $plan = g2ml_w4u_decide(array(
        g2ml_w4u_step('701_changes', array('sharedSafe' => false, 'existingData' => 'changes', 'touches' => array('tblUsers'))),
        g2ml_w4u_step('702_needs_701', array('after' => array('migrations/701_changes.sql'))),
        g2ml_w4u_step('703_needs_702', array('after' => array('migrations/702_needs_701.sql'))),
        g2ml_w4u_step('704_adds'),
        g2ml_w4u_step('705_changes_but_found', array('sharedSafe' => false, 'existingData' => 'changes', 'rerunnable' => false, 'probeResult' => 'applied')),
        g2ml_w4u_step('706_changes_failed', array('sharedSafe' => false, 'existingData' => 'changes', 'ledgerRow' => g2ml_w4u_row('failed', '', 1, 0), 'stateful' => true, 'probeResult' => 'applied')),
        g2ml_w4u_step('sp_lookup', array('kind' => 'procedure', 'sharedSafe' => false)),
    ), array('mode' => 'test-copy', 'testCopy' => true));

    // Take the decided items.
    $items = $plan['items'];

    // On a test copy a step that changes rows waits for the live copy, blocks nothing that only adds, and blocks the steps that need it.
    assert_same('waits-for-live', $items['migration:701_changes']['action']);
    assert_false($items['migration:701_changes']['blocking'], 'it does not stop the steps that only add');
    assert_same('blocked', $items['migration:702_needs_701']['action'], 'a step that needs it cannot run either');
    assert_same('blocked', $items['migration:703_needs_702']['action'], 'and so on down the chain');
    assert_same('run', $items['migration:704_adds']['action']);
    assert_same('adopt', $items['migration:705_changes_but_found']['action'], 'recording what is already there is allowed');
    assert_same('waits-for-live', $items['migration:706_changes_failed']['action'], 'recovering a live step is for live');
    assert_same('waits-for-live', $items['procedure:sp_lookup']['action'], 'a test copy never replaces the procedure live short links use');

    // Summarise the plan.
    $summary = g2ml_planSummarise($plan['list'], $plan['currentPhase']);
    assert_same(array('migration:704_adds'), $summary['toRun']);
    assert_same(3, count($summary['waitsForLive']));
    assert_contains('wait for the live copy', g2ml_planDoneSentence(array_merge($summary, array('pending' => 0)), ''));
});

// Test: plan engine (W4): an upgrade runs before-code steps first and moves dependent steps to after-code
test('plan engine (W4): an upgrade runs before-code steps first and moves dependent steps to after-code', function (): void
{
    $plan = g2ml_w4u_decide(array(
        g2ml_w4u_step('801_before', array('phase' => 'before-code')),
        g2ml_w4u_step('802_any'),
        g2ml_w4u_step('803_after', array('kind' => 'seed', 'phase' => 'after-code')),
        g2ml_w4u_step('804_needs_after', array('kind' => 'seed', 'after' => array('seeds/803_after.sql'))),
        g2ml_w4u_step('805_after_done', array('kind' => 'seed', 'phase' => 'after-code', 'ledgerRow' => g2ml_w4u_row('done'))),
        g2ml_w4u_step('806_needs_done_after', array('kind' => 'seed', 'after' => array('seeds/805_after_done.sql'))),
    ), array('mode' => 'upgrade'));

    // Take the decided items.
    $items = $plan['items'];

    // Before-code steps come first, dependent steps move to the after-code phase and "any" runs in the first phase.
    assert_same('before-code', $plan['currentPhase']);
    assert_same('after-code', $plan['nextPhase']);
    assert_same('before-code', $items['migration:801_before']['effectivePhase']);
    assert_same('before-code', $items['migration:802_any']['effectivePhase'], '"any" runs in the first phase');
    assert_same('after-code', $items['seed:803_after']['effectivePhase']);
    assert_false($items['seed:803_after']['inCurrentPhase']);
    assert_same('after-code', $items['seed:804_needs_after']['effectivePhase'], 'a step that needs an after-code step waits with it');
    assert_same('before-code', $items['seed:806_needs_done_after']['effectivePhase'], 'a step whose after-code need is already applied does not wait');

    // Once the before-code steps are applied, the after-code phase is the one with work.
    $later = g2ml_w4u_decide(array(
        g2ml_w4u_step('801_before', array('phase' => 'before-code', 'ledgerRow' => g2ml_w4u_row('done'))),
        g2ml_w4u_step('803_after', array('kind' => 'seed', 'phase' => 'after-code')),
    ), array('mode' => 'upgrade'));

    // After the first phase, the later phase must be current with nothing after it.
    assert_same('after-code', $later['currentPhase']);
    assert_same('', $later['nextPhase']);
    assert_true($later['items']['seed:803_after']['inCurrentPhase']);
});

// Test: plan engine (W4): a step that needs link-making paused waits until the caller says it is paused
test('plan engine (W4): a step that needs link-making paused waits until the caller says it is paused', function (): void
{
    $step = g2ml_w4u_step('044_shared', array('needsMaintenance' => true, 'sharedSafe' => false, 'existingData' => 'changes', 'touches' => array('tblShortURLs')));

    // Without confirmation the step that needs link-making paused must wait for a person and block.
    $without = g2ml_w4u_decide(array($step), array('mode' => 'upgrade'));
    assert_same('needs-person', $without['items']['migration:044_shared']['action']);
    assert_contains('maintenance', $without['items']['migration:044_shared']['reason']);
    assert_true($without['items']['migration:044_shared']['blocking']);

    // With confirmation the step must run.
    $with = g2ml_w4u_decide(array($step), array('mode' => 'upgrade', 'maintenanceConfirmed' => true));
    assert_same('run', $with['items']['migration:044_shared']['action']);

    // The summary must say maintenance is needed and name the tables to back up.
    $summary = g2ml_planSummarise($with['list'], $with['currentPhase']);
    assert_true($summary['needsMaintenance']);
    assert_same(array('tblShortURLs'), $summary['backupTables'], 'a step that changes rows names its tables for the backup');
});

// Test: plan engine (W4): steps that may apply by themselves are kept apart from those that wait for an administrator (D-129)
test('plan engine (W4): steps that may apply by themselves are kept apart from those that wait for an administrator (D-129)', function (): void
{
    $steps = array(
        g2ml_w4u_step('901_words', array('kind' => 'seed', 'automaticallyApplicable' => true)),
        g2ml_w4u_step('902_settings', array('kind' => 'seed')),
        g2ml_w4u_step('903_words_failed', array('kind' => 'seed', 'automaticallyApplicable' => true, 'ledgerRow' => g2ml_w4u_row('failed', '', 1, 2), 'stateful' => false)),
        g2ml_w4u_step('904_words_later', array('kind' => 'seed', 'automaticallyApplicable' => true)),
    );

    // Decide the steps and summarise the plan.
    $plan    = g2ml_w4u_decide($steps, array('mode' => 'upgrade'));
    $summary = g2ml_planSummarise($plan['list'], $plan['currentPhase']);

    // Steps that may apply themselves are kept apart from those that wait for an administrator, and a recovery always waits.
    assert_same(array('seed:901_words', 'seed:904_words_later'), $summary['automatic']);
    assert_same(array('seed:902_settings', 'seed:903_words_failed'), $summary['administrator'], 'a recovery always waits for an administrator');
    assert_same(4, $summary['pending']);

    // When only automatic steps may run, the plan must stop at the first step it may not run.
    $automatic = g2ml_w4u_decide($steps, array('mode' => 'upgrade', 'onlyAutomatic' => true));
    assert_same('run', $automatic['items']['seed:901_words']['action']);
    assert_same('waits-for-administrator', $automatic['items']['seed:902_settings']['action']);
    assert_true($automatic['items']['seed:902_settings']['blocking'], 'the automatic path stops at the first step it may not run');
    assert_same('waits-for-administrator', $automatic['items']['seed:903_words_failed']['action']);

    // The summary must say where the run stops.
    $autoSummary = g2ml_planSummarise($automatic['list'], $automatic['currentPhase']);
    assert_same('seed:902_settings', $autoSummary['stopsAt']);
});

// Test: plan engine (W4): the data move and the actions are listed for a person and never run
test('plan engine (W4): the data move and the actions are listed for a person and never run', function (): void
{
    $plan = g2ml_w4u_decide(array(
        g2ml_w4u_step('100_adds'),
        g2ml_w4u_step('001_migrate_users', array('kind' => 'data-move', 'infoOnly' => true, 'rerunnable' => true)),
        g2ml_w4u_step('052_retention', array('kind' => 'action', 'infoOnly' => true, 'rerunnable' => false)),
        g2ml_w4u_step('002_migrate_done', array('kind' => 'data-move', 'infoOnly' => true, 'ledgerRow' => g2ml_w4u_row('done'))),
    ), array('mode' => 'upgrade'));

    // Take the decided items.
    $items = $plan['items'];

    // The data move and the actions are listed for a person but never block or run.
    assert_same('needs-person', $items['data-move:001_migrate_users']['action']);
    assert_false($items['data-move:001_migrate_users']['blocking'], 'it does not stop the upgrade');
    assert_contains('D-134', $items['data-move:001_migrate_users']['reason']);
    assert_same('needs-person', $items['action:052_retention']['action']);
    assert_contains('on purpose', $items['action:052_retention']['reason']);
    assert_same('skip', $items['data-move:002_migrate_done']['action']);
    assert_false($items['action:052_retention']['inCurrentPhase'], 'never part of a phase');

    // Only the real step may be pending, and nothing may stop the run.
    $summary = g2ml_planSummarise($plan['list'], $plan['currentPhase']);
    assert_same(1, $summary['pending'], 'only the real step waits');
    assert_same(2, count($summary['needsPerson']));
    assert_same('', $summary['stopsAt']);
});

// Test: plan engine (W4): the run stops at the first step it cannot get past, and a step whose file is missing needs a person
test('plan engine (W4): the run stops at the first step it cannot get past, and a step whose file is missing needs a person', function (): void
{
    $plan = g2ml_w4u_decide(array(
        g2ml_w4u_step('110_ok'),
        g2ml_w4u_step('111_missing_file', array('readable' => false, 'currentChecksum' => '')),
        g2ml_w4u_step('112_after'),
    ), array('mode' => 'upgrade'));

    // A step whose file is missing needs a person, with a reason.
    assert_same('needs-person', $plan['items']['migration:111_missing_file']['action']);
    assert_contains('could not be read', $plan['items']['migration:111_missing_file']['reason']);

    // The run stops at that step, and the steps before it are still to run.
    $summary = g2ml_planSummarise($plan['list'], $plan['currentPhase']);
    assert_same('migration:111_missing_file', $summary['stopsAt']);
    assert_same(2, count($summary['toRun']));
});

// Test: plan engine (W4): the time allowance: always some progress, never a new step after the time is used
test('plan engine (W4): the time allowance: always some progress, never a new step after the time is used', function (): void
{
    assert_true(g2ml_planShouldStartStep(0.0, 20.0, 0, 0));
    assert_true(g2ml_planShouldStartStep(99.0, 20.0, 0, 0), 'the first step always starts');
    assert_true(g2ml_planShouldStartStep(19.9, 20.0, 5, 0));
    assert_false(g2ml_planShouldStartStep(20.0, 20.0, 5, 0), 'no new step once the time is used');
    assert_false(g2ml_planShouldStartStep(25.0, 20.0, 1, 0));
    assert_false(g2ml_planShouldStartStep(0.0, 20.0, 3, 3), 'the step limit');
    assert_true(g2ml_planShouldStartStep(0.0, 20.0, 2, 3));
    assert_false(g2ml_planShouldStartStep(0.0, 20.0, 0, 0) === false);
});

// Test: plan engine (W4): the options are checked and the time allowance is capped
test('plan engine (W4): the options are checked and the time allowance is capped', function (): void
{
    $defaults = g2ml_planOptions(array());
    assert_same(20.0, $defaults['budgetSeconds']);
    assert_same(0, $defaults['maxSteps']);
    assert_same(null, $defaults['resume']);
    assert_same('', $defaults['copyChannel']);
    assert_false($defaults['maintenanceConfirmed']);

    // The time allowance must be capped, kept above a floor and kept when sensible; the step limit and the maintenance flag must be checked.
    assert_same(300.0, g2ml_planOptions(array('budgetSeconds' => 9999))['budgetSeconds']);
    assert_same(20.0, g2ml_planOptions(array('budgetSeconds' => -5))['budgetSeconds']);
    assert_same(0.5, g2ml_planOptions(array('budgetSeconds' => 0.5))['budgetSeconds']);
    assert_same(0, g2ml_planOptions(array('maxSteps' => -3))['maxSteps']);
    assert_false(g2ml_planOptions(array('maintenanceConfirmed' => 'yes'))['maintenanceConfirmed'], 'only a real true counts');
    assert_same('', g2ml_planOptions(array('copyChannel' => 'live'))['copyChannel'], 'the option can never say "live"');
    assert_same('beta', g2ml_planOptions(array('copyChannel' => 'beta'))['copyChannel']);
    assert_same('', g2ml_planOptions(array('runToken' => 'not-a-token'))['runToken']);
    assert_same(str_repeat('f', 64), g2ml_planOptions(array('runToken' => str_repeat('f', 64)))['runToken']);
    assert_same(array('migration:1' => 'done'), g2ml_planOptions(array('personDecisions' => array('migration:1' => 'done', 'migration:2' => 'delete', 3 => 'done')))['personDecisions']);
    assert_same(null, g2ml_planOptions(array('resume' => array('stepID' => 'x')))['resume'], 'a resume without every field is not used');
    assert_same(
        array('runID' => 4, 'stepID' => 'seed:1', 'nextIndex' => 7, 'heartbeatCount' => 12),
        g2ml_planOptions(array('resume' => array('runID' => '4', 'stepID' => 'seed:1', 'nextIndex' => 7, 'heartbeatCount' => 12, 'extra' => 'dropped')))['resume']
    );
});

// Test: plan engine (W4): the copy's folder is found from the copy or from the repository
test('plan engine (W4): the copy\'s folder is found from the copy or from the repository', function (): void
{
    $repository = dirname(__DIR__, 2);

    // The copy's web folder must be found from the copy or the repository, and an unrelated folder gives nothing.
    assert_same($repository . DIRECTORY_SEPARATOR . 'web', g2ml_planCopyRoot($repository));
    assert_same($repository . '/web', g2ml_planCopyRoot($repository . '/web/'));
    assert_same('', g2ml_planCopyRoot($repository . '/tests'));
    assert_same('', g2ml_planCopyRoot(''));
});

// Test: plan engine (W4): the marker comment is found again, and changes nothing the runner decides about any real statement
test('plan engine (W4): the marker comment is found again, and changes nothing the runner decides about any real statement', function (): void
{
    $marked = g2ml_planMarkStatements(array('SELECT 1', '   ', 'CREATE TABLE `x` (`a` INT)'), 'migration:044_shared_g2my_codes:again-after-code', 12);

    // The marker comment must be found again, an empty statement stays empty, and a broken marker is ignored.
    assert_same('   ', $marked[1], 'an empty statement stays empty');
    assert_same(0, strpos($marked[0], '/* g2ml-upgrade step=migration:044_shared_g2my_codes:again-after-code run=12 */'));
    assert_same(array('migration:044_shared_g2my_codes:again-after-code' => true), g2ml_planMarkedSteps(array($marked[0], 'SELECT 2', '')));
    assert_same(array(), g2ml_planMarkedSteps(array('/* g2ml-upgrade step= */ SELECT 1')));

    // A step identity can never close the comment early.
    $hostile = g2ml_planMarkStatements(array('SELECT 1'), 'x */ DROP TABLE y; /*', 1);
    assert_same(1, substr_count($hostile[0], '*/'), 'a step identity can never close the comment early');

    // Every statement of every real SQL file: the kind, the session-setting test,
    // the stateful reason and the whole file's sorting are the same with the marker.
    $root    = dirname(__DIR__, 2) . '/web/_sql';
    $checked = 0;

    // Check every real SQL file in the step folders.
    foreach (array('schema', 'procedures', 'seeds', 'migrations', 'migrations_undo') as $folder)
    {
        foreach (glob($root . '/' . $folder . '/*.sql') as $path)
        {
            $read = g2ml_sqlReadFile($path);
            assert_true($read['ok'], basename($path));
            $with = g2ml_planMarkStatements($read['statements'], 'migration:' . basename($path, '.sql'), 99);

            // Marking a statement must change neither its kind, its session setting nor its reason for being stateful.
            foreach ($read['statements'] as $index => $sql)
            {
                assert_same(g2ml_sqlStatementKind($sql), g2ml_sqlStatementKind($with[$index]), $folder . '/' . basename($path) . ' statement ' . $index . ' kind');
                assert_same(g2ml_sqlPlainSessionSet($sql), g2ml_sqlPlainSessionSet($with[$index]), $folder . '/' . basename($path) . ' statement ' . $index . ' session setting');
                assert_same(g2ml_sqlStatefulReason($sql), g2ml_sqlStatefulReason($with[$index]), $folder . '/' . basename($path) . ' statement ' . $index . ' stateful reason');
                $checked = $checked + 1;
            }

            // Marking the statements must also change neither the file's sorting nor its session replay.
            assert_same(g2ml_sqlClassify($read['statements']), g2ml_sqlClassify($with), basename($path) . ' sorting');
            assert_same(g2ml_sqlSessionReplay($read['statements'], count($read['statements'])), g2ml_sqlSessionReplay($with, count($with)), basename($path) . ' replay');
        }
    }

    // A good number of statements must have been checked.
    assert_true($checked > 1000, 'too few statements were checked: ' . $checked);
});

test('plan engine (W4): plans from the REAL list: a fresh install runs every step, and a fully recorded database has nothing to do', function (): void
{
    // A fresh install: every step new, nothing left for a person.
    $fresh   = g2ml_w4u_decide(g2ml_w4u_realSteps('fresh'), array('mode' => 'fresh'));
    $summary = g2ml_planSummarise($fresh['list'], $fresh['currentPhase']);

    // A fresh install of the real list must run every step with nothing for a person.
    assert_same('install', $fresh['currentPhase']);
    assert_same(count($fresh['list']), count($summary['toRun']), 'every fresh step runs');
    assert_same(0, count($summary['needsPerson']));
    assert_same('', $summary['stopsAt']);

    // An upgrade on a database where everything is recorded: nothing waits.
    $recorded = array();

    // Record every real upgrade step as done.
    foreach (g2ml_w4u_realSteps('upgrade') as $step)
    {
        $step['ledgerRow']       = g2ml_w4u_row('done', hash('sha256', $step['stepID']));
        $step['currentChecksum'] = hash('sha256', $step['stepID']);
        $recorded[]              = $step;
    }

    // Decide the list and summarise it.
    $upgrade = g2ml_w4u_decide($recorded, array('mode' => 'upgrade'));
    $summary = g2ml_planSummarise($upgrade['list'], $upgrade['currentPhase']);

    // Nothing may be pending and no phase may be current.
    assert_same(0, $summary['pending']);
    assert_same('', $upgrade['currentPhase']);
});

// Test: plan engine (W4): plans from the REAL list: an upgrade that needs migration 044 pauses link-making and runs it twice, in two phases
test('plan engine (W4): plans from the REAL list: an upgrade that needs migration 044 pauses link-making and runs it twice, in two phases', function (): void
{
    $steps = array();

    // Build the real upgrade list with each file's check value.
    foreach (g2ml_w4u_realSteps('upgrade') as $step)
    {
        $step['currentChecksum'] = hash('sha256', $step['stepID']);

        if (strpos($step['stepID'], 'migration:044_shared_g2my_codes') !== 0) // Everything else is recorded as done.
        {
            $step['ledgerRow'] = g2ml_w4u_row('done', $step['currentChecksum']);
        }

        // Keep the step.
        $steps[] = $step;
    }

    // Without confirmation migration 044 needs a person.
    $without = g2ml_w4u_decide($steps, array('mode' => 'upgrade'));
    assert_same('needs-person', $without['items']['migration:044_shared_g2my_codes']['action']);

    // With confirmation 044 runs in the first phase and again in the after-code phase.
    $with = g2ml_w4u_decide($steps, array('mode' => 'upgrade', 'maintenanceConfirmed' => true));
    assert_same('run', $with['items']['migration:044_shared_g2my_codes']['action']);
    assert_same('before-code', $with['items']['migration:044_shared_g2my_codes']['effectivePhase']);
    assert_same('run', $with['items']['migration:044_shared_g2my_codes:again-after-code']['action']);
    assert_same('after-code', $with['items']['migration:044_shared_g2my_codes:again-after-code']['effectivePhase']);
    assert_same('before-code', $with['currentPhase']);
    assert_same('after-code', $with['nextPhase']);

    // A test copy may run neither: 044 changes rows live short links use.
    $copy = g2ml_w4u_decide($steps, array('mode' => 'test-copy', 'testCopy' => true, 'maintenanceConfirmed' => true));
    assert_same('waits-for-live', $copy['items']['migration:044_shared_g2my_codes']['action']);
    assert_same('waits-for-live', $copy['items']['migration:044_shared_g2my_codes:again-after-code']['action']);
});

// Test: plan engine (W4): the engine file follows the house rules and never touches request data, prints or writes files
test('plan engine (W4): the engine file follows the house rules and never touches request data, prints or writes files', function (): void
{
    $path   = dirname(__DIR__, 2) . '/web/_functions/setup/plan_engine.php';
    $source = (string) file_get_contents($path);
    $tokens = token_get_all($source);
    $prev   = '';

    // Look at every token in the engine file.
    foreach ($tokens as $token)
    {
        if (is_array($token))
        {
            assert_false(in_array($token[0], array(T_COALESCE, T_COALESCE_EQUAL, T_MATCH, T_OPEN_TAG_WITH_ECHO, T_ECHO, T_PRINT, T_INLINE_HTML), true), 'banned or printing token ' . token_name($token[0]) . ' on line ' . $token[2]);

            // Request data must never be read.
            if ($token[0] === T_VARIABLE)
            {
                assert_false(in_array($token[1], array('$_POST', '$_GET', '$_REQUEST', '$_SESSION', '$_COOKIE', '$_FILES'), true), 'request data ' . $token[1] . ' on line ' . $token[2]);
            }

            // Writing, printing and similar functions must never be called.
            if ($token[0] === T_STRING)
            {
                assert_false(in_array(strtolower($token[1]), array('file_put_contents', 'fopen', 'fwrite', 'unlink', 'rename', 'mkdir', 'printf', 'var_dump', 'print_r', 'error_log', 'mysqli_multi_query'), true), 'forbidden call ' . $token[1] . ' on line ' . $token[2]);
            }

            // Remember the last token that is not a space or comment.
            if ($token[0] !== T_WHITESPACE && $token[0] !== T_COMMENT && $token[0] !== T_DOC_COMMENT)
            {
                $prev = $token[1];
            }

            // Move on to the next token.
            continue;
        }

        if ($token === '?') // Only a nullable type may use a question mark: after "(", "," or ":".
        {
            assert_true(in_array($prev, array('(', ',', ':'), true), 'a question mark that is not a nullable type (a ternary?) after ' . $prev);
        }

        // Remember the last plain character.
        $prev = $token;
    }

    // The guard against being opened directly in a browser.
    assert_contains('realpath($g2mlGuardScriptPath) === realpath(__FILE__)', $source);
});
