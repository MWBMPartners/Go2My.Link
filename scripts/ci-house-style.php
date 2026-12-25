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
 *   php scripts/ci-house-style.php --write-baseline --new-rules-version=N --rules-note="What changed"
 *       Writes a baseline that has rises, but ONLY when N is higher than the
 *       rulesVersion already in the file (a missing one counts as 0). Use it
 *       when a change to the check's own rules makes the counts rise.
 *   php scripts/ci-house-style.php --compare-base=<file>
 *       Compare the baseline in this branch with the baseline of the target
 *       branch (a copy saved in <file>). Fails when any count is higher, unless
 *       this branch's rulesVersion is higher than the target's (the rules
 *       changed; the reviewer then looks at the rise). Needs no PHP_CodeSniffer.
 *       With --changed-files=<file> (a list of the paths changed in the same
 *       range, one per line) a higher rulesVersion also needs a change under
 *       .github/lint/ other than the baseline itself; without it, it fails.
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
$newVersion   = -1; // The rules version given for a reviewed rise, if any.
$rulesNote    = ''; // What changed in the rules, if given.
$changedFiles = ''; // A list of changed paths, if given.
$compareBase  = ''; // A copy of the target branch's baseline, if given.

foreach (array_slice($argv, 1) as $argument) // Each word after the script name.
{
    if ($argument === '--write-baseline') // Write instead of compare.
    {
        $write = true; // Remember.
    }
    elseif (strncmp($argument, '--new-rules-version=', 20) === 0) // A new version of the rules.
    {
        $newVersion = (int) substr($argument, 20); // Take the number.
    }
    elseif (strncmp($argument, '--rules-note=', 13) === 0) // What changed.
    {
        $rulesNote = substr($argument, 13); // Take the text.
    }
    elseif (strncmp($argument, '--changed-files=', 16) === 0) // The paths changed in the range.
    {
        $changedFiles = substr($argument, 16); // Take the path.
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
    $mineText   = (string) file_get_contents($baselinePath); // This branch's baseline text.
    $theirsText = (string) file_get_contents($compareBase); // The target branch's baseline text.
    $mine       = g2mlHouseStyle_decode($mineText); // This branch's baseline.
    $theirs     = g2mlHouseStyle_decode($theirsText); // The target branch's baseline.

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

    if (count($raises) > 0 && g2mlHouseStyle_rulesChanged(g2mlHouseStyle_rulesVersion($theirsText), g2mlHouseStyle_rulesVersion($mineText))) // Rises, but the rules version went up.
    {
        $message = 'The rules version went from ' . g2mlHouseStyle_rulesVersion($theirsText) . ' to ' . g2mlHouseStyle_rulesVersion($mineText) . ' (' . g2mlHouseStyle_rulesNote($mineText) . '). The rises come from changed rules and need the reviewer\'s eye.'; // What to say.
        echo '::warning::' . $message . PHP_EOL; // Shows in the pull request.
        $paths = array(); // The changed paths, if a list was given.

        if ($changedFiles !== '' && is_file($changedFiles)) // A list was given.
        {
            $paths = preg_split('/\R/', (string) file_get_contents($changedFiles)); // One per line.

            if ($paths === false) // Could not split.
            {
                $paths = array(); // Nothing known.
            }
        }

        if (!g2mlHouseStyle_lintChanged($paths)) // Nothing under .github/lint/ changed.
        {
            echo 'FAIL The rules version went up, but nothing under .github/lint/ (other than the baseline file) changed in the same range, so the rules did not change.' . PHP_EOL; // Say so.
            exit(1); // Fail.
        }

        exit(0); // Allowed.
    }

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
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($phpcs) . ' --standard=' . escapeshellarg($root . '/.github/lint/house-style.xml') . ' --ignore-annotations --report=json -q ' . escapeshellarg($root . '/web') . ' ' . escapeshellarg($root . '/tests') . ' ' . escapeshellarg($root . '/scripts') . ' ' . escapeshellarg($root . '/docs/examples'); // Check web/, tests/, scripts/ and the examples (#336, #442). Run it from the root so paths match.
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

        if (count($raises) > 0 && $newVersion >= 0 && g2mlHouseStyle_rulesChanged(g2mlHouseStyle_rulesVersion((string) file_get_contents($baselinePath)), $newVersion)) // A reviewed change of the rules.
        {
            $raises = array(); // Allowed.
        }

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

    $note    = ''; // The note to keep.
$version = 0; // The rules version to keep.
$oldNote = ''; // The rules note to keep.

if (is_file($baselinePath)) // A baseline exists.
{
    $oldText = (string) file_get_contents($baselinePath); // Its text.
    $note    = g2mlHouseStyle_note($oldText); // Keep its note.
    $version = g2mlHouseStyle_rulesVersion($oldText); // And its rules version.
    $oldNote = g2mlHouseStyle_rulesNote($oldText); // And its rules note.
}

if ($newVersion >= 0 && g2mlHouseStyle_rulesChanged($version, $newVersion)) // A newer version was given and is higher.
{
    $version = $newVersion; // Use it.
    $oldNote = $rulesNote; // With its note.
}

file_put_contents($baselinePath, g2mlHouseStyle_encode($current, $note, $version, $oldNote)); // Save it.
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
