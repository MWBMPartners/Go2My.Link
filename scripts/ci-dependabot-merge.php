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
 * 🤖 Decide whether a Dependabot pull request may merge itself (D-143)
 * ============================================================================
 *
 * Usage (from .github/workflows/dependabot-auto-merge.yml):
 *   php scripts/ci-dependabot-merge.php pick <pulls.json> <owner/name> <commit>
 *       Print the number of the one open pull request from this repository
 *       whose newest commit is <commit>.
 *   php scripts/ci-dependabot-merge.php decide <folder> <owner/name> <commit>
 *       Read pull.json, commits.json, files.json, runs.json, checks.json,
 *       status.json, compare.json and workflow-files.json (the workflow files
 *       on the branch the pull request goes into) from <folder> and print
 *       every reason not to merge.
 *
 * Exit status: 0 go ahead, 1 do not merge (the reasons are printed), 2 the
 * command was wrong, 3 do not merge YET: something is still running and
 * nothing has failed, so it is worth asking again in a minute, 4 do not merge
 * because the pull request is behind its branch and that is the ONLY reason,
 * so Dependabot should be asked to bring it up to date. Nothing here talks to
 * GitHub or changes anything; the rules are in
 * scripts/ci-dependabot-merge-lib.php.
 *
 * @package    Go2My.Link
 * @since      D-143
 * ============================================================================
 */

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'ci-dependabot-merge-lib.php'; // The rules.

/**
 * Read and decode one JSON file, or null when it is missing or not JSON.
 *
 * @param  string $path
 * @return mixed
 */
function g2mlDependabotMergeCli_read(string $path): mixed
{
    if (!is_file($path)) // Not saved.
    {
        return null; // Missing reads as nothing, which the rules refuse.
    }

    return json_decode((string) file_get_contents($path), true); // The answer, or null when not JSON.
}

if (count($argv) !== 5) // Every command takes three words after its name.
{
    echo 'Usage: php scripts/ci-dependabot-merge.php pick|decide <file-or-folder> <owner/name> <commit>' . PHP_EOL; // How to call it.
    exit(2); // Wrong command.
}

$mode       = $argv[1]; // "pick" or "decide".
$source     = $argv[2]; // The JSON file or the folder of JSON files.
$repository = $argv[3]; // This repository.
$headSha    = $argv[4]; // The commit the checks ran on.

if ($mode === 'pick') // Which pull request.
{
    $picked = g2mlDependabotMerge_pick(g2mlDependabotMergeCli_read($source), $repository, $headSha); // Choose.

    if ($picked[0] === 0) // None, or more than one.
    {
        foreach ($picked[1] as $reason) // Say why.
        {
            echo $reason . PHP_EOL; // One per line.
        }

        exit(1); // Do not merge.
    }

    echo $picked[0] . PHP_EOL; // The number, alone on its line.
    exit(0); // Found.
}

if ($mode === 'decide') // May it merge.
{
    $facts = array(
        'repository' => $repository,                                                    // This repository.
        'head_sha'   => $headSha,                                                       // The commit.
        'pull'       => g2mlDependabotMergeCli_read($source . '/pull.json'),            // The pull request.
        'commits'    => g2mlDependabotMergeCli_read($source . '/commits.json'),         // Its commits.
        'files'      => g2mlDependabotMergeCli_read($source . '/files.json'),           // Its changed files.
        'runs'       => g2mlDependabotMergeCli_read($source . '/runs.json'),            // The workflow runs.
        'checks'     => g2mlDependabotMergeCli_read($source . '/checks.json'),          // The check runs.
        'status'     => g2mlDependabotMergeCli_read($source . '/status.json'),          // The older statuses.
        'compare'    => g2mlDependabotMergeCli_read($source . '/compare.json'),         // Up to date with its branch.
        'workflow_files' => g2mlDependabotMergeCli_read($source . '/workflow-files.json'), // The branch's workflow files.
    );
    $reasons = g2mlDependabotMerge_reasons($facts); // Every reason not to merge.

    if (count($reasons) > 0) // At least one.
    {
        echo 'Not merged, because:' . PHP_EOL; // Heading.

        foreach ($reasons as $reason) // Each reason.
        {
            echo '- ' . $reason . PHP_EOL; // One per line.
        }

        if (g2mlDependabotMerge_onlyBehind($facts)) // Only being behind its branch stands in the way.
        {
            exit(4); // Ask Dependabot to bring it up to date.
        }

        if (g2mlDependabotMerge_worthWaiting($facts)) // Only things still running stand in the way.
        {
            exit(3); // Ask again shortly.
        }

        exit(1); // Do not merge.
    }

    echo 'Every rule holds: this Dependabot pull request may merge.' . PHP_EOL; // Plain answer.
    exit(0); // Go ahead.
}

echo 'Unknown command "' . $mode . '". Use pick or decide.' . PHP_EOL; // Wrong word.
exit(2); // Wrong command.
