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
 * 🤖 May this Dependabot pull request merge itself? (D-143) — functions only
 * ============================================================================
 *
 * .github/workflows/dependabot-auto-merge.yml asks GitHub about one pull
 * request and saves the answers as JSON files. These functions read those
 * answers and list every reason NOT to merge. An empty list is the only
 * answer that lets the merge go ahead; anything missing, unreadable, still
 * running or failed is a reason. scripts/ci-dependabot-merge.php runs them.
 *
 * The rules, in plain words:
 *   0. There are merge rules for the branch the pull request goes into, and
 *      that branch's workflow files are exactly the ones those rules were
 *      written for (the table in g2mlDependabotMerge_branchRules()). A branch
 *      with no entry always waits for a person.
 *   1. The pull request is open, not a draft, opened by Dependabot itself,
 *      from a branch of this repository named dependabot/github_actions/...,
 *      into main, alpha, beta or release-candidate, and its newest commit is
 *      the one the checks ran on.
 *   2. Every commit in it was made by Dependabot and signed by GitHub. A
 *      commit anybody else added stops the merge.
 *   3. It only changes workflow files, and in them only "uses:" lines that
 *      point at an action by its full commit fingerprint (SHA).
 *   4. The workflows the branch's entry lists all ran on that commit as a
 *      pull request and passed, and EVERY other run on that commit (a push
 *      run on Dependabot's branch, CodeQL's own run...) has finished and
 *      passed. "No checks" is never a pass.
 *   5. The named checks the branch's entry lists each ran and every copy
 *      passed, every other check has finished, and any check or status not
 *      made by GitHub Actions (CodeQL's summary, for example) passed too.
 *   6. The pull request already contains the newest commit of its branch, so
 *      two update pull requests for one branch cannot both merge on checks
 *      that each ran without the other.
 *
 * Warning-only jobs (those with continue-on-error) may show red without
 * stopping the merge, because their workflow still counts as passed. That
 * matches what a person merging by hand is asked to accept.
 *
 * @package    Go2My.Link
 * @since      D-143
 * ============================================================================
 */

declare(strict_types=1);

/**
 * The four branches Dependabot pull requests may merge into by themselves.
 *
 * @return array<int, string>
 */
function g2mlDependabotMerge_branches(): array
{
    return array('main', 'alpha', 'beta', 'release-candidate'); // The four protected branches (D-143).
}

/**
 * The merge rules for each branch: the workflow files the branch has, the
 * workflows that must have passed (their "name:" lines) and the checks that
 * must have passed (by the exact name GitHub shows).
 *
 * These are each branch's real checks as measured on 2026-12-14. When a branch
 * gains or loses a workflow file, nothing merges into it until this table is
 * updated on main. That is deliberate: the merge never runs on fewer checks
 * than the branch really has. Every entry must contain at least
 * "Frontend (ubuntu-latest)", "Backend (ubuntu-latest)" and "actionlint".
 *
 * A branch with no entry here always waits for a person.
 *
 * @return array<string, array{workflowFiles: array<int, string>, workflows: array<int, string>, checks: array<int, string>}>
 */
function g2mlDependabotMerge_branchRules(): array
{
    return array(
        'main' => array(
            'workflowFiles' => array('backport-dependencies.yml', 'ci.yml', 'dependabot-auto-merge.yml', 'lint.yml', 'php-lint.yml', 'release.yml', 'security-scan.yml', 'sftp-deploy.yml'), // Sorted by name.
            'workflows'     => array('CI', 'Lint Workflows'),       // ci.yml and lint.yml.
            'checks'        => array(
                'Frontend (ubuntu-latest)',                         // ci.yml, required by the ruleset.
                'Backend (ubuntu-latest)',                          // ci.yml, required by the ruleset.
                'actionlint',                                       // lint.yml, checks the workflow files themselves.
            ),
        ),
        'alpha' => array(
            'workflowFiles' => array('backport-dependencies.yml', 'ci.yml', 'lint.yml', 'php-lint.yml', 'release.yml', 'sftp-deploy.yml'), // Sorted by name.
            'workflows'     => array('CI', 'Lint Workflows'),       // ci.yml and lint.yml.
            'checks'        => array(
                'Frontend (ubuntu-latest)',                         // ci.yml.
                'Backend (ubuntu-latest)',                          // ci.yml.
                'Tests (Integration) (ubuntu-latest)',              // ci.yml, the database tests (stricter than the branch asks).
                'actionlint',                                       // lint.yml.
            ),
        ),
        'beta' => array(
            'workflowFiles' => array('ci.yml', 'lint.yml', 'php-lint.yml', 'release.yml', 'sftp-deploy.yml'), // Sorted by name.
            'workflows'     => array('CI', 'Lint Workflows'),       // ci.yml and lint.yml.
            'checks'        => array(
                'Frontend (ubuntu-latest)',                         // ci.yml.
                'Backend (ubuntu-latest)',                          // ci.yml.
                'actionlint',                                       // lint.yml.
            ),
        ),
        'release-candidate' => array(
            'workflowFiles' => array('ci.yml', 'lint.yml', 'php-lint.yml', 'release.yml', 'sftp-deploy.yml'), // Sorted by name.
            'workflows'     => array('CI', 'Lint Workflows'),       // ci.yml and lint.yml.
            'checks'        => array(
                'Frontend (ubuntu-latest)',                         // ci.yml.
                'Backend (ubuntu-latest)',                          // ci.yml.
                'Tests (Integration) (ubuntu-latest)',              // ci.yml, the database tests.
                'actionlint',                                       // lint.yml.
            ),
        ),
    );
}

/**
 * The workflows that must have run and passed for a pull request into a branch.
 *
 * @param  string $base The branch.
 * @return array<int, string> Empty when the branch has no merge rules.
 */
function g2mlDependabotMerge_requiredWorkflows(string $base): array
{
    $rules = g2mlDependabotMerge_branchRules(); // The table.

    if (!array_key_exists($base, $rules)) // No entry for this branch.
    {
        return array(); // Nothing known (the callers never treat this as a pass).
    }

    return $rules[$base]['workflows']; // That branch's workflows.
}

/**
 * The checks that block a merge into a branch. Each must have run and passed.
 *
 * @param  string $base The branch.
 * @return array<int, string> Empty when the branch has no merge rules.
 */
function g2mlDependabotMerge_requiredChecks(string $base): array
{
    $rules = g2mlDependabotMerge_branchRules(); // The table.

    if (!array_key_exists($base, $rules)) // No entry for this branch.
    {
        return array(); // Nothing known (the callers never treat this as a pass).
    }

    return $rules[$base]['checks']; // That branch's checks.
}

/**
 * The text that names Dependabot's routine weekly group in its branch names
 * (the group in .github/dependabot.yml). Security updates never carry it.
 *
 * @return string
 */
function g2mlDependabotMerge_routineGroup(): string
{
    return 'weekly-action-updates'; // Must match the group name in .github/dependabot.yml.
}

/**
 * Read a value from nested arrays, or null when any step is missing.
 *
 * @param  mixed              $data The decoded JSON.
 * @param  array<int, string> $keys The keys to follow, in order.
 * @return mixed
 */
function g2mlDependabotMerge_get(mixed $data, array $keys): mixed
{
    $value = $data; // Start at the top.

    foreach ($keys as $key) // One level at a time.
    {
        if (!is_array($value) || !array_key_exists($key, $value)) // The step is not there.
        {
            return null; // Missing.
        }

        $value = $value[$key]; // Go one level down.
    }

    return $value; // Found.
}

/**
 * Choose the pull request the checks ran for, from GitHub's list of pull
 * requests that contain the commit.
 *
 * @param  mixed  $pulls      The decoded list.
 * @param  string $repository "owner/name" of this repository.
 * @param  string $headSha    The commit the checks ran on.
 * @return array{0: int, 1: array<int, string>} The number (0 when none) and the reasons.
 */
function g2mlDependabotMerge_pick(mixed $pulls, string $repository, string $headSha): array
{
    if (!is_array($pulls) || !array_is_list($pulls)) // Not a list.
    {
        return array(0, array('The list of pull requests for the commit could not be read.')); // Never a pass.
    }

    $found = array(); // Open pull requests whose newest commit is this one.

    foreach ($pulls as $pull) // Each pull request that contains the commit.
    {
        $state    = g2mlDependabotMerge_get($pull, array('state'));                        // Open or closed.
        $sha      = g2mlDependabotMerge_get($pull, array('head', 'sha'));                  // Its newest commit.
        $fromRepo = g2mlDependabotMerge_get($pull, array('head', 'repo', 'full_name'));    // Where its branch is.
        $number   = g2mlDependabotMerge_get($pull, array('number'));                       // Its number.

        if ($state === 'open' && $sha === $headSha && $fromRepo === $repository && is_int($number)) // The one we want.
        {
            $found[] = $number; // Keep it.
        }
    }

    if (count($found) === 0) // Nothing matches.
    {
        return array(0, array('No open pull request from this repository has this commit as its newest commit.')); // Nothing to merge.
    }

    if (count($found) > 1) // More than one: do not guess.
    {
        return array(0, array('More than one open pull request has this commit as its newest commit.')); // Refuse.
    }

    return array($found[0], array()); // Exactly one.
}

/**
 * Reasons about the branch the pull request goes into (rule 0): there must be
 * merge rules for it, and its workflow files must be exactly the ones those
 * rules were written for.
 *
 * @param  mixed $pull
 * @param  mixed $workflowFiles GitHub's answer for the .github/workflows folder on that branch.
 * @return array<int, string>
 */
function g2mlDependabotMerge_branchReasons(mixed $pull, mixed $workflowFiles): array
{
    $base = g2mlDependabotMerge_get($pull, array('base', 'ref')); // The branch it goes into.

    if (!is_string($base)) // Unreadable.
    {
        return array('The branch the pull request goes into could not be read.'); // Never a pass.
    }

    $rules = g2mlDependabotMerge_branchRules(); // The table.

    if (!array_key_exists($base, $rules)) // No entry for this branch.
    {
        if (in_array($base, g2mlDependabotMerge_branches(), true)) // One of the four, such as beta.
        {
            return array('Updates into ' . $base . ' wait for a person, because ' . $base . ' does not yet run a check that examines workflow files (actionlint), so there are no merge rules for it.'); // Say why.
        }

        return array('There are no merge rules for the branch ' . $base . '.'); // Any other branch.
    }

    if (!is_array($workflowFiles) || !array_is_list($workflowFiles)) // Not a list (an error answer, or nothing).
    {
        return array('The list of workflow files on ' . $base . ' could not be read.'); // Never a pass.
    }

    $names = array(); // The file names found on the branch.

    foreach ($workflowFiles as $file) // Each entry of the folder.
    {
        $name = g2mlDependabotMerge_get($file, array('name')); // Its file name.

        if (!is_string($name)) // Unreadable entry.
        {
            return array('The list of workflow files on ' . $base . ' could not be read.'); // Never a pass.
        }

        $names[] = $name; // Keep it.
    }

    sort($names); // Same order as the table.

    $expected = $rules[$base]['workflowFiles']; // What the rules were written for.

    if ($names === $expected) // Exactly the same files.
    {
        return array(); // The rules fit the branch.
    }

    $extra   = array_values(array_diff($names, $expected)); // On the branch, not in the table.
    $missing = array_values(array_diff($expected, $names)); // In the table, not on the branch.
    $detail  = array(); // What differs, in words.

    if (count($extra) > 0) // Files the rules do not know.
    {
        $detail[] = 'extra: ' . implode(', ', $extra); // Name them.
    }

    if (count($missing) > 0) // Files the rules expected.
    {
        $detail[] = 'missing: ' . implode(', ', $missing); // Name them.
    }

    return array('The workflow files on ' . $base . ' are not the ones the merge rules were written for (' . implode('; ', $detail) . '). Its checks may differ from what these rules know, so nothing merges until scripts/ci-dependabot-merge-lib.php on main is updated.'); // Refuse.
}

/**
 * Reasons in the pull request itself (rule 1).
 *
 * @param  mixed  $pull
 * @param  string $repository
 * @param  string $headSha
 * @return array<int, string>
 */
function g2mlDependabotMerge_pullReasons(mixed $pull, string $repository, string $headSha): array
{
    $reasons = array(); // Collected here.

    if (!is_array($pull)) // Unreadable.
    {
        return array('The pull request could not be read.'); // Never a pass.
    }

    if (g2mlDependabotMerge_get($pull, array('state')) !== 'open') // Merged or closed already.
    {
        $reasons[] = 'The pull request is not open.'; // Nothing to do.
    }

    if (g2mlDependabotMerge_get($pull, array('draft')) !== false) // A draft, or unknown.
    {
        $reasons[] = 'The pull request is a draft, or its draft setting could not be read.'; // Wait.
    }

    if (g2mlDependabotMerge_get($pull, array('user', 'login')) !== 'dependabot[bot]' || g2mlDependabotMerge_get($pull, array('user', 'type')) !== 'Bot') // Not Dependabot.
    {
        $reasons[] = 'The pull request was not opened by Dependabot.'; // Only Dependabot's own.
    }

    if (g2mlDependabotMerge_get($pull, array('head', 'repo', 'full_name')) !== $repository) // From a copy of the repository.
    {
        $reasons[] = 'The pull request does not come from a branch of this repository.'; // Never from a fork.
    }

    if (g2mlDependabotMerge_get($pull, array('base', 'repo', 'full_name')) !== $repository) // Into another repository.
    {
        $reasons[] = 'The pull request is not into this repository.'; // Refuse.
    }

    if (g2mlDependabotMerge_get($pull, array('head', 'sha')) !== $headSha) // A newer commit arrived.
    {
        $reasons[] = 'The pull request has a newer commit than the one the checks ran on.'; // Its own checks will decide.
    }

    $headRef = g2mlDependabotMerge_get($pull, array('head', 'ref')); // The branch name.

    if (!is_string($headRef) || !str_starts_with($headRef, 'dependabot/github_actions/')) // Not an action update branch.
    {
        $reasons[] = 'The branch is not a Dependabot GitHub Actions update branch (dependabot/github_actions/...).'; // Only that kind.
    }

    if (!in_array(g2mlDependabotMerge_get($pull, array('base', 'ref')), g2mlDependabotMerge_branches(), true)) // Not one of the four.
    {
        $reasons[] = 'The pull request is not into main, alpha, beta or release-candidate.'; // Only those four.
    }

    return $reasons; // All of them.
}

/**
 * Reasons in the commits (rule 2).
 *
 * @param  mixed $commits
 * @param  mixed $pull
 * @return array<int, string>
 */
function g2mlDependabotMerge_commitReasons(mixed $commits, mixed $pull): array
{
    if (!is_array($commits) || !array_is_list($commits) || count($commits) === 0) // Unreadable or empty.
    {
        return array('The commits of the pull request could not be read.'); // Never a pass.
    }

    $reasons = array(); // Collected here.

    if (g2mlDependabotMerge_get($pull, array('commits')) !== count($commits)) // Some were not fetched, or the count is unknown.
    {
        $reasons[] = 'Not every commit of the pull request was read.'; // Cannot vouch for the rest.
    }

    foreach ($commits as $commit) // Each commit.
    {
        $sha = (string) g2mlDependabotMerge_get($commit, array('sha')); // For the message.

        if (g2mlDependabotMerge_get($commit, array('author', 'login')) !== 'dependabot[bot]') // Written by somebody else.
        {
            $reasons[] = 'Commit ' . substr($sha, 0, 7) . ' was not written by Dependabot.'; // A person's change needs a person.
        }

        if (!in_array(g2mlDependabotMerge_get($commit, array('committer', 'login')), array('web-flow', 'dependabot[bot]'), true)) // Committed by somebody else.
        {
            $reasons[] = 'Commit ' . substr($sha, 0, 7) . ' was not committed by GitHub for Dependabot.'; // Refuse.
        }

        if (g2mlDependabotMerge_get($commit, array('commit', 'verification', 'verified')) !== true) // No valid GitHub signature.
        {
            $reasons[] = 'Commit ' . substr($sha, 0, 7) . ' does not carry a signature GitHub verified.'; // Refuse.
        }
    }

    return $reasons; // All of them.
}

/**
 * Whether one line of a change is an action pinned by full commit SHA.
 *
 * @param  string $line The line without its leading "+" or "-".
 * @return bool
 */
function g2mlDependabotMerge_isPinnedUses(string $line): bool
{
    return preg_match('/^\s*(-\s+)?uses:\s*[A-Za-z0-9._\/-]+@[0-9a-f]{40}(\s+#.*)?\s*$/', $line) === 1; // "uses: owner/action@<40 hex>  # vX".
}

/**
 * Reasons in the changed files (rule 3).
 *
 * @param  mixed $files
 * @param  mixed $pull
 * @return array<int, string>
 */
function g2mlDependabotMerge_fileReasons(mixed $files, mixed $pull): array
{
    if (!is_array($files) || !array_is_list($files) || count($files) === 0) // Unreadable or empty.
    {
        return array('The changed files of the pull request could not be read.'); // Never a pass.
    }

    $reasons = array(); // Collected here.

    if (g2mlDependabotMerge_get($pull, array('changed_files')) !== count($files)) // Some were not fetched.
    {
        $reasons[] = 'Not every changed file of the pull request was read.'; // Cannot vouch for the rest.
    }

    foreach ($files as $file) // Each changed file.
    {
        $name  = (string) g2mlDependabotMerge_get($file, array('filename')); // Its path.
        $patch = g2mlDependabotMerge_get($file, array('patch'));            // The change itself.

        if (preg_match('#^\.github/workflows/[A-Za-z0-9._-]+\.ya?ml$#', $name) !== 1) // Not a workflow file.
        {
            $reasons[] = 'It changes a file that is not a workflow: ' . $name . '.'; // Only workflow files.
            continue; // Next file.
        }

        if (g2mlDependabotMerge_get($file, array('status')) !== 'modified') // Added, removed or renamed.
        {
            $reasons[] = 'It adds, removes or renames a workflow file: ' . $name . '.'; // Only edits.
        }

        if (!is_string($patch) || $patch === '') // GitHub left the change out (too big) or it is missing.
        {
            $reasons[] = 'The change to ' . $name . ' could not be read.'; // Cannot vouch for it.
            continue; // Next file.
        }

        foreach (preg_split('/\R/', $patch) as $line) // Each line of the change.
        {
            $first = substr($line, 0, 1); // "+" added, "-" removed, " " unchanged, "@" a position line.

            if ($first !== '+' && $first !== '-') // Not a changed line.
            {
                continue; // Next line.
            }

            if (!g2mlDependabotMerge_isPinnedUses(substr($line, 1))) // Anything but a pinned "uses:" line.
            {
                $reasons[] = 'In ' . $name . ' it changes a line that is not a pinned "uses:" line.'; // Only action pins.
                break; // One message per file is enough.
            }
        }
    }

    return $reasons; // All of them.
}

/**
 * The newest run of each workflow for each kind of start (push, pull request,
 * CodeQL's own...) on the commit, keyed "workflow id/event", or null when the
 * answer cannot be read.
 *
 * @param  mixed  $runs    GitHub's answer for this commit's runs.
 * @param  string $headSha
 * @return array<string, array<string, mixed>>|null
 */
function g2mlDependabotMerge_latestRuns(mixed $runs, string $headSha): ?array
{
    $list = g2mlDependabotMerge_get($runs, array('workflow_runs')); // The runs.

    if (!is_array($list) || !array_is_list($list)) // Unreadable.
    {
        return null; // Cannot tell.
    }

    $latest = array(); // Newest run per workflow and kind of start.

    foreach ($list as $run) // Each run.
    {
        $workflowId = g2mlDependabotMerge_get($run, array('workflow_id')); // Which workflow.
        $runId      = g2mlDependabotMerge_get($run, array('id'));          // Higher is newer.
        $event      = g2mlDependabotMerge_get($run, array('event'));       // How it started.

        if (!is_int($workflowId) || !is_int($runId) || !is_string($event)) // Unreadable run.
        {
            return null; // Cannot tell.
        }

        if (g2mlDependabotMerge_get($run, array('head_sha')) !== $headSha) // Another commit.
        {
            continue; // Not ours.
        }

        $key = $workflowId . '/' . $event; // One slot per workflow and kind of start.

        if (!isset($latest[$key]) || $runId > $latest[$key]['id']) // Newer than the one kept.
        {
            $latest[$key] = $run; // Keep the newer.
        }
    }

    return $latest; // The newest of each.
}

/**
 * Reasons in the workflow runs for the commit (rule 4). EVERY run on the
 * commit counts, however it started (a push run on Dependabot's branch, the
 * pull request run, CodeQL's own run...): each must have finished and passed.
 *
 * @param  mixed  $runs    GitHub's answer for this commit's runs.
 * @param  string $headSha
 * @param  string $base    The branch the pull request goes into.
 * @return array<int, string>
 */
function g2mlDependabotMerge_workflowReasons(mixed $runs, string $headSha, string $base): array
{
    $total  = g2mlDependabotMerge_get($runs, array('total_count'));       // How many GitHub has.
    $list   = g2mlDependabotMerge_get($runs, array('workflow_runs'));     // The runs.
    $latest = g2mlDependabotMerge_latestRuns($runs, $headSha);            // Newest of each.

    if (!is_int($total) || !is_array($list) || $latest === null) // Unreadable.
    {
        return array('The workflow runs for the commit could not be read.'); // Never a pass.
    }

    $reasons = array(); // Collected here.

    if ($total !== count($list)) // Some were not fetched.
    {
        $reasons[] = 'Not every workflow run for the commit was read.'; // Cannot vouch for the rest.
    }

    $passedOnPullRequest = array(); // Names of workflows whose pull request run passed.

    foreach ($latest as $run) // The newest run of each workflow and kind of start.
    {
        $name   = (string) g2mlDependabotMerge_get($run, array('name'));  // The workflow's name.
        $event  = (string) g2mlDependabotMerge_get($run, array('event')); // How it started.
        $result = g2mlDependabotMerge_get($run, array('conclusion'));     // How it ended.

        if (g2mlDependabotMerge_get($run, array('status')) !== 'completed') // Still queued or running.
        {
            $reasons[] = 'The "' . $name . '" workflow (' . $event . ') has not finished.'; // Wait for it.
            continue; // Next run.
        }

        if (!in_array($result, array('success', 'skipped', 'neutral'), true)) // Failed, cancelled, timed out...
        {
            $reasons[] = 'The "' . $name . '" workflow (' . $event . ') did not pass (' . (string) $result . ').'; // Refuse.
            continue; // Next run.
        }

        if ($event === 'pull_request' && $result === 'success') // A passed pull request run.
        {
            $passedOnPullRequest[] = $name; // Counts towards the required ones.
        }
    }

    $requiredWorkflows = g2mlDependabotMerge_requiredWorkflows($base); // This branch's own list.

    if (count($requiredWorkflows) === 0) // Nothing known for this branch.
    {
        $reasons[] = 'No checks are known for this branch, and no checks is never a pass.'; // Never pass an empty list.
    }

    foreach ($requiredWorkflows as $required) // Each workflow that must have run.
    {
        if (!in_array($required, $passedOnPullRequest, true)) // It did not run, or did not pass.
        {
            $reasons[] = 'The "' . $required . '" workflow has not passed on this pull request\'s commit (it may not have run at all).'; // "No checks" is not a pass.
        }
    }

    return $reasons; // All of them.
}

/**
 * Reasons in the check runs for the commit (rule 5). Every check must have
 * finished. Every copy of a required check must have passed (a push run and a
 * pull request run can both make one). A check made by anything other than
 * GitHub Actions (CodeQL's summary, another app) must have passed. Other
 * GitHub Actions checks may show red when their workflow still passed (the
 * warning-only jobs); the workflow rules above cover them.
 *
 * @param  mixed  $checks GitHub's answer for this commit's check runs.
 * @param  string $base   The branch the pull request goes into.
 * @return array<int, string>
 */
function g2mlDependabotMerge_checkReasons(mixed $checks, string $base): array
{
    $list  = g2mlDependabotMerge_get($checks, array('check_runs'));  // The check runs.
    $total = g2mlDependabotMerge_get($checks, array('total_count')); // How many GitHub has.

    if (!is_array($list) || !array_is_list($list) || !is_int($total)) // Unreadable.
    {
        return array('The checks for the commit could not be read.'); // Never a pass.
    }

    $reasons = array(); // Collected here.

    if ($total !== count($list)) // Some were not fetched.
    {
        $reasons[] = 'Not every check for the commit was read.'; // Cannot vouch for the rest.
    }

    $results = array(); // Every GitHub Actions result, by check name.

    foreach ($list as $check) // Each check run.
    {
        $name   = (string) g2mlDependabotMerge_get($check, array('name'));    // Its name.
        $app    = g2mlDependabotMerge_get($check, array('app', 'slug'));      // Who made it.
        $status = g2mlDependabotMerge_get($check, array('status'));           // queued, in_progress, completed.
        $result = g2mlDependabotMerge_get($check, array('conclusion'));       // success, failure...

        if ($status !== 'completed') // Anything still running stops the merge.
        {
            $reasons[] = 'The check "' . $name . '" has not finished.'; // Wait for it.
            continue; // Next check.
        }

        if ($app !== 'github-actions') // Made by another app or service.
        {
            if (!in_array($result, array('success', 'neutral', 'skipped'), true)) // Did not pass.
            {
                $reasons[] = 'The check "' . $name . '" (not from GitHub Actions) did not pass.'; // Refuse.
            }

            continue; // Not one of ours by name.
        }

        $results[$name][] = $result; // Keep every copy.
    }

    $requiredChecks = g2mlDependabotMerge_requiredChecks($base); // This branch's own list.

    if (count($requiredChecks) === 0) // Nothing known for this branch.
    {
        $reasons[] = 'No checks are known for this branch, and no checks is never a pass.'; // Never pass an empty list.
    }

    foreach ($requiredChecks as $required) // Each check that must have passed.
    {
        if (!isset($results[$required])) // Never ran (or is still running).
        {
            $reasons[] = 'The check "' . $required . '" has not run on this commit.'; // "No checks" is not a pass.
            continue; // Next check.
        }

        foreach ($results[$required] as $result) // Every copy of it.
        {
            if ($result !== 'success') // One copy did not pass.
            {
                $reasons[] = 'The check "' . $required . '" did not pass.'; // Refuse.
                break; // Once is enough.
            }
        }
    }

    return $reasons; // All of them.
}

/**
 * Whether it is worth waiting a little and asking again: something is still
 * running, nothing has failed yet, and every required workflow has at least
 * started on this commit (so a branch without the checks is not waited for).
 *
 * @param  array<string, mixed> $facts The same facts g2mlDependabotMerge_reasons() reads.
 * @return bool
 */
function g2mlDependabotMerge_worthWaiting(array $facts): bool
{
    $headSha = (string) g2mlDependabotMerge_get($facts, array('head_sha'));            // The commit.
    $latest  = g2mlDependabotMerge_latestRuns(g2mlDependabotMerge_get($facts, array('runs')), $headSha); // Newest runs.
    $checks  = g2mlDependabotMerge_get($facts, array('checks', 'check_runs'));        // The check runs.

    if ($latest === null || !is_array($checks)) // Unreadable.
    {
        return false; // Do not wait on an answer that cannot be read.
    }

    $running = false; // Anything still going.
    $started = array(); // Required workflows that have a pull request run.

    foreach ($latest as $run) // Each newest run.
    {
        $name = (string) g2mlDependabotMerge_get($run, array('name')); // Its workflow.

        if (g2mlDependabotMerge_get($run, array('event')) === 'pull_request') // A pull request run.
        {
            $started[] = $name; // It started.
        }

        if (g2mlDependabotMerge_get($run, array('status')) !== 'completed') // Still going.
        {
            $running = true; // Worth waiting for.
        }
        elseif (!in_array(g2mlDependabotMerge_get($run, array('conclusion')), array('success', 'skipped', 'neutral'), true)) // Already failed.
        {
            return false; // Waiting cannot help.
        }
    }

    foreach ($checks as $check) // Each check run.
    {
        if (g2mlDependabotMerge_get($check, array('status')) !== 'completed') // Still going.
        {
            $running = true; // Worth waiting for.
        }
    }

    $base              = g2mlDependabotMerge_get($facts, array('pull', 'base', 'ref')); // The branch it goes into.
    $requiredWorkflows = array();                                                        // Its required workflows.

    if (is_string($base)) // Readable.
    {
        $requiredWorkflows = g2mlDependabotMerge_requiredWorkflows($base); // From the table.
    }

    if (count($requiredWorkflows) === 0) // No rules for this branch.
    {
        return false; // Waiting cannot help.
    }

    if (count(g2mlDependabotMerge_branchReasons(g2mlDependabotMerge_get($facts, array('pull')), g2mlDependabotMerge_get($facts, array('workflow_files')))) > 0) // The branch's workflow files do not fit the rules.
    {
        return false; // Waiting cannot help; refuse at once.
    }

    foreach ($requiredWorkflows as $required) // Each required workflow.
    {
        if (!in_array($required, $started, true)) // Never started here.
        {
            return false; // This branch may not have it at all; do not wait.
        }
    }

    return $running; // Wait only when something is still going.
}

/**
 * Reasons in the older kind of commit status (rule 5).
 *
 * @param  mixed $status GitHub's combined status for the commit.
 * @return array<int, string>
 */
function g2mlDependabotMerge_statusReasons(mixed $status): array
{
    $total = g2mlDependabotMerge_get($status, array('total_count')); // How many statuses.

    if (!is_int($total)) // Unreadable.
    {
        return array('The commit statuses could not be read.'); // Never a pass.
    }

    if ($total > 0 && g2mlDependabotMerge_get($status, array('state')) !== 'success') // Some status is pending or failed.
    {
        return array('A commit status for the commit is pending or failed.'); // Refuse.
    }

    return array(); // None, or all passed. (With none, GitHub says "pending"; that is not a fault.)
}

/**
 * Reasons in the comparison of the branch with the pull request (rule 6):
 * the pull request must already contain the newest commit of its branch, so
 * its checks ran on what the branch will really hold, and two update pull
 * requests for one branch can never both merge on the strength of checks
 * that each ran without the other.
 *
 * @param  mixed $compare GitHub's answer for "<branch>...<commit>".
 * @return array<int, string>
 */
function g2mlDependabotMerge_compareReasons(mixed $compare): array
{
    $behind = g2mlDependabotMerge_get($compare, array('behind_by')); // Commits on the branch the pull request lacks.

    if (!is_int($behind)) // Unreadable.
    {
        return array('Whether the pull request is up to date with its branch could not be read.'); // Never a pass.
    }

    if ($behind > 0) // The branch moved on since the checks ran.
    {
        return array('The branch has ' . $behind . ' newer commit(s) that this pull request does not contain; Dependabot must bring it up to date first (when this is the only reason, the workflow asks it to with "@dependabot rebase").'); // Wait for a rebase.
    }

    return array(); // Up to date.
}

/**
 * Whether being behind its branch is the ONLY thing stopping the merge: the
 * branch has newer commits, and with those set aside every other rule holds.
 * Dependabot does not always bring such a pull request up to date by itself,
 * so the workflow then asks it to, once ("@dependabot rebase"), or raises an
 * issue when it cannot ask.
 *
 * @param  array<string, mixed> $facts The same facts g2mlDependabotMerge_reasons() reads.
 * @return bool
 */
function g2mlDependabotMerge_onlyBehind(array $facts): bool
{
    $behind = g2mlDependabotMerge_get($facts, array('compare', 'behind_by')); // Commits the pull request lacks.

    if (!is_int($behind)) // Unreadable.
    {
        return false; // Not known to be behind.
    }

    if ($behind <= 0) // Up to date.
    {
        return false; // Something else, or nothing, stands in the way.
    }

    $upToDate            = $facts;                       // The same facts...
    $upToDate['compare'] = array('behind_by' => 0);      // ...as if it were up to date.

    return (count(g2mlDependabotMerge_reasons($upToDate)) === 0); // Nothing else is wrong.
}

/**
 * Every reason not to merge. Empty means the merge may go ahead.
 *
 * @param  array<string, mixed> $facts repository, head_sha, pull, commits, files, runs, checks, status, compare, workflow_files.
 * @return array<int, string>
 */
function g2mlDependabotMerge_reasons(array $facts): array
{
    $repository = g2mlDependabotMerge_get($facts, array('repository')); // "owner/name".
    $headSha    = g2mlDependabotMerge_get($facts, array('head_sha'));   // The commit the checks ran on.

    if (!is_string($repository) || $repository === '' || !is_string($headSha) || preg_match('/^[0-9a-f]{40}$/', $headSha) !== 1) // Unusable.
    {
        return array('The repository name or the commit could not be read.'); // Never a pass.
    }

    $pull = g2mlDependabotMerge_get($facts, array('pull')); // The pull request.

    $base = g2mlDependabotMerge_get($pull, array('base', 'ref')); // The branch it goes into.

    if (!is_string($base)) // Unreadable.
    {
        $base = ''; // No branch has this name, so no rules apply and nothing passes.
    }

    return array_merge(
        g2mlDependabotMerge_branchReasons($pull, g2mlDependabotMerge_get($facts, array('workflow_files'))), // Rule 0.
        g2mlDependabotMerge_pullReasons($pull, $repository, $headSha),                          // Rule 1.
        g2mlDependabotMerge_commitReasons(g2mlDependabotMerge_get($facts, array('commits')), $pull), // Rule 2.
        g2mlDependabotMerge_fileReasons(g2mlDependabotMerge_get($facts, array('files')), $pull),     // Rule 3.
        g2mlDependabotMerge_workflowReasons(g2mlDependabotMerge_get($facts, array('runs')), $headSha, $base), // Rule 4.
        g2mlDependabotMerge_checkReasons(g2mlDependabotMerge_get($facts, array('checks')), $base),  // Rule 5.
        g2mlDependabotMerge_statusReasons(g2mlDependabotMerge_get($facts, array('status'))),       // Rule 5.
        g2mlDependabotMerge_compareReasons(g2mlDependabotMerge_get($facts, array('compare')))      // Rule 6.
    );
}
