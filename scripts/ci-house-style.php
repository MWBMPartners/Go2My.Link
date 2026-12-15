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
 * 🔎 House-style check with a baseline that can only go down (#341)
 * ============================================================================
 *
 * Usage:
 *   php scripts/ci-house-style.php [--phpcs=phpcs.phar] [--report=report.json]
 *       Run PHP_CodeSniffer with .github/lint/house-style.xml (or read a
 *       report already made with --report=json) and compare the counts with
 *       .github/lint/house-style-baseline.json.
 *   php scripts/ci-house-style.php --write-baseline [same options]
 *       Save the current counts as the baseline. Creates it if missing.
 *       Refuses when any count is higher than the existing baseline.
 *   php scripts/ci-house-style.php --compare-base=<file>
 *       Compare the baseline in this branch with the baseline of the target
 *       branch (a copy saved in <file>). Fails when any count is higher, so a
 *       raised baseline cannot get through. Needs no PHP_CodeSniffer.
 *
 * Exit status: 0 nothing wrong, 1 problems found, 2 the check could not run.
 *
 * @package    Go2My.Link
 * @since      #341, D-053
 * ============================================================================
 */

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'ci-house-style-lib.php'; // The functions.

$root         = dirname(__DIR__); // The repository root.
$baselinePath = $root . '/.github/lint/house-style-baseline.json'; // The saved allowance.
$phpcs        = 'phpcs.phar'; // Where PHP_CodeSniffer is.
$reportPath   = ''; // A report already made, if given.
$write        = false; // Whether to write the baseline.
$compareBase  = ''; // A copy of the target branch's baseline, if given.

foreach (array_slice($argv, 1) as $argument) // Each word after the script name.
{
    if ($argument === '--write-baseline') // Write instead of compare.
    {
        $write = true; // Remember.
    }
    elseif (strncmp($argument, '--compare-base=', 15) === 0) // The target branch's baseline.
    {
        $compareBase = substr($argument, 15); // Take the path.
    }
    elseif (strncmp($argument, '--phpcs=', 8) === 0) // Where the phar is.
    {
        $phpcs = substr($argument, 8); // Take the path.
    }
    elseif (strncmp($argument, '--report=', 9) === 0) // A saved report.
    {
        $reportPath = substr($argument, 9); // Take the path.
    }
    else // Anything else.
    {
        echo 'Unknown option: ' . $argument . PHP_EOL; // Say so.
        exit(2); // Could not run.
    }
}

if ($compareBase !== '') // Only compare the two baseline files.
{
    $mine   = g2mlHouseStyle_decode((string) file_get_contents($baselinePath)); // This branch's baseline.
    $theirs = g2mlHouseStyle_decode((string) file_get_contents($compareBase)); // The target branch's baseline.

    if ($mine === null || $theirs === null) // One could not be read.
    {
        echo 'Could not read one of the two baseline files.' . PHP_EOL; // Say so.
        exit(2); // Could not run.
    }

    $raises = g2mlHouseStyle_raises($theirs, $mine); // Anything higher than the target branch.

    foreach ($raises as $line) // Show each.
    {
        echo 'FAIL ' . $line . PHP_EOL; // One per line.
    }

    echo count($raises) . ' count(s) in the baseline are higher than on the target branch.' . PHP_EOL; // The total.

    if (count($raises) > 0) // Something rose.
    {
        echo 'The baseline may only go down. Fix the code instead of raising it.' . PHP_EOL; // What to do.
        exit(1); // Fail.
    }

    exit(0); // All well.
}

if ($reportPath !== '') // A report was given.
{
    $text = file_get_contents($reportPath); // Read it.
}
else // Make the report now.
{
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($phpcs) . ' --standard=' . escapeshellarg($root . '/.github/lint/house-style.xml') . ' --report=json -q ' . escapeshellarg($root . '/web') . ' ' . escapeshellarg($root . '/tests') . ' ' . escapeshellarg($root . '/scripts'); // Check web/, tests/ and scripts/ (#336). Run it from the root so paths match.
    $text    = shell_exec('cd ' . escapeshellarg($root) . ' && ' . $command . ' 2>/dev/null'); // Its exit status is 1 whenever it finds something, so only the text matters.
}

$report = null; // The decoded report.

if (is_string($text)) // Something came back.
{
    $report = json_decode($text, true); // Decode it.
}

if (!is_array($report) || !isset($report['files'])) // Not a report.
{
    echo 'Could not get a PHP_CodeSniffer report. Is the phar at "' . $phpcs . '"?' . PHP_EOL; // Say so.
    exit(2); // Could not run.
}

$current  = g2mlHouseStyle_counts($report, $root); // What was found.
$baseline = null; // What is allowed.

if (is_file($baselinePath)) // A baseline exists.
{
    $baseline = g2mlHouseStyle_decode((string) file_get_contents($baselinePath)); // Read it.

    if ($baseline === null) // Unreadable.
    {
        echo 'Could not read .github/lint/house-style-baseline.json.' . PHP_EOL; // Say so.
        exit(2); // Could not run.
    }
}

if ($write) // Asked to save the counts.
{
    if ($baseline !== null) // Only lowering is allowed.
    {
        $raises = g2mlHouseStyle_raises($baseline, $current); // Anything higher than before.

        if (count($raises) > 0) // Refuse.
        {
            foreach ($raises as $line) // Show each.
            {
                echo $line . PHP_EOL; // One per line.
            }

            echo 'Not written: the baseline may only go down. Fix the code instead.' . PHP_EOL; // Why.
            exit(1); // Refused.
        }
    }

    $note = ''; // The note to keep.

if (is_file($baselinePath)) // A baseline exists.
{
    $note = g2mlHouseStyle_note((string) file_get_contents($baselinePath)); // Keep its note.
}

file_put_contents($baselinePath, g2mlHouseStyle_encode($current, $note)); // Save it.
    echo 'Baseline written to .github/lint/house-style-baseline.json.' . PHP_EOL; // Say so.
    exit(0); // Done.
}

if ($baseline === null) // Nothing to compare with.
{
    echo 'There is no .github/lint/house-style-baseline.json. Make one with --write-baseline.' . PHP_EOL; // Say so.
    exit(2); // Could not run.
}

$result = g2mlHouseStyle_compare($baseline, $current); // Compare.

foreach ($result['problems'] as $line) // Print each failure.
{
    echo 'FAIL ' . $line . PHP_EOL; // One per line.
}

if (count($result['lowered']) > 0) // Some counts fell.
{
    foreach ($result['lowered'] as $line) // Print each.
    {
        echo 'lower ' . $line . PHP_EOL; // One per line.
    }

    echo 'The baseline can now go down. Run: php scripts/ci-house-style.php --write-baseline, and commit .github/lint/house-style-baseline.json.' . PHP_EOL; // How.
}

echo count($result['problems']) . ' house-style problem(s) above the baseline.' . PHP_EOL; // The total.

if (count($result['problems']) > 0) // Anything above.
{
    echo 'New code must not use shorthand (D-053). Fix the lines above; do not raise the baseline.' . PHP_EOL; // What to do.
    exit(1); // Fail.
}

exit(0); // All well.
