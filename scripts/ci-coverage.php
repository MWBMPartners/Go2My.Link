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
 * 📏 Report the coverage of changed lines (#341)
 * ============================================================================
 *
 * Usage: php scripts/ci-coverage.php <data folder> <base commit> <head commit>
 *
 * Run it in the repository, checked out at the head commit, after a test run
 * with scripts/ci-coverage-prepend.php loaded.
 *
 * Exit status: 0 at least 80% (or no changed code), 1 below 80%, 2 the check
 * could not run (including when the test run recorded nothing).
 *
 * @package    Go2My.Link
 * @since      #341
 * ============================================================================
 */

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'ci-coverage-lib.php'; // The functions.

const G2ML_COVERAGE_NEEDED = 80; // Percent, from the standing rule B11.

if ($argc !== 4) // The script name and three words.
{
    echo 'Usage: php scripts/ci-coverage.php <data folder> <base commit> <head commit>' . PHP_EOL; // Say how.
    exit(2); // Could not run.
}

$root = (string) getcwd(); // The repository being measured.
$files = glob($argv[1] . DIRECTORY_SEPARATOR . '*.json'); // One file per recorded process.

$parts = glob($argv[1] . DIRECTORY_SEPARATOR . '*.part'); // Files a stopped process did not finish.

if ($parts !== false) // The folder could be listed.
{
    echo 'Unfinished .part files found (not read): ' . count($parts) . PHP_EOL; // So that lost data is visible.
}

if ($files === false || count($files) === 0) // Nothing was recorded.
{
    echo 'No coverage data was found, so nothing can be said.' . PHP_EOL; // Never a quiet pass.
    exit(2); // Could not run.
}

$run = array(); // File => line => 1 or 0.

foreach ($files as $file) // Merge them.
{
    $data = json_decode((string) file_get_contents($file), true); // One process's lines.

    if (!is_array($data)) // A damaged file.
    {
        echo 'Unreadable coverage data: ' . $file . PHP_EOL; // Say so.
        exit(2); // Could not run.
    }

    foreach ($data as $path => $lines) // Each source file.
    {
        foreach ($lines as $line => $ran) // Each line.
        {
            if (!isset($run[$path][$line]) || $ran === 1) // Run once anywhere counts.
            {
                $run[$path][$line] = $ran; // Record it.
            }
        }
    }
}

$command = 'git -c core.quotePath=false diff --unified=0 --no-color --no-ext-diff --src-prefix=a/ --dst-prefix=b/ --diff-filter=AMR ' // Added, changed, renamed.
    . escapeshellarg($argv[2] . '...' . $argv[3]) . ' -- web'; // Since the two branches parted.
$output = array(); // The diff's lines.
$status = 0; // Git's exit status.
exec($command, $output, $status); // https://www.php.net/manual/en/function.exec.php

if ($status !== 0) // Git failed, for example on an unknown commit.
{
    echo 'git diff failed.' . PHP_EOL; // Say so.
    exit(2); // Could not run.
}

$report = g2mlCoverage_report(g2mlCoverage_changedLines(implode("\n", $output)), $run, $root); // Compare.

if ($report['total'] === 0) // No changed lines of measured code.
{
    echo 'No changed lines of PHP code under web/. Nothing to measure.' . PHP_EOL; // Say so.
    exit(0); // Pass.
}

foreach ($report['missed'] as $file => $lines) // Where the gaps are.
{
    echo 'Not run by any test: ' . $file . ' lines ' . implode(', ', $lines) . PHP_EOL; // One file per line.
}

$percent = $report['covered'] * 100 / $report['total']; // The share that ran.
echo 'Changed code run by the tests: ' . $report['covered'] . ' of ' . $report['total'] . ' lines (' // The counts.
    . number_format($percent, 1) . '%). Needed: ' . G2ML_COVERAGE_NEEDED . '%.' . PHP_EOL; // The percentage.

if ($percent < G2ML_COVERAGE_NEEDED) // Too little.
{
    exit(1); // Fail.
}

exit(0); // Enough.
