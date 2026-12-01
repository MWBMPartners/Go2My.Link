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
 * 📚 Check the copied libraries (#341)
 * ============================================================================
 *
 * Usage:
 *   php scripts/ci-check-libraries.php files
 *       Compare .github/lint/copied-libraries.json with the files. No network.
 *   php scripts/ci-check-libraries.php vulnerabilities [saved-answer.json]
 *       Ask api.osv.dev about each listed version (no key or account). With a
 *       file name, read that saved answer instead of asking.
 *
 * Exit status: 0 nothing wrong, 1 problems found, 2 the check could not run.
 *
 * @package    Go2My.Link
 * @since      #341
 * ============================================================================
 */

declare(strict_types=1);

require_once __DIR__ . DIRECTORY_SEPARATOR . 'ci-check-libraries-lib.php'; // The functions.

$root = dirname(__DIR__); // The repository root.
$list = json_decode((string) file_get_contents($root . '/.github/lint/copied-libraries.json'), true); // The list, as an array.
$mode = ''; // What was asked for.

if (isset($argv[1])) // The first word after the script name.
{
    $mode = $argv[1]; // "files" or "vulnerabilities".
}

if (!is_array($list) || !isset($list['libraries'])) // Unreadable list.
{
    echo 'Could not read .github/lint/copied-libraries.json.' . PHP_EOL; // Say so.
    exit(2); // Could not run.
}

if ($mode === 'files') // The offline comparison.
{
    $problems = g2mlLibraries_problems($root, $list); // Compare.

    foreach ($problems as $problem) // Print each one.
    {
        echo $problem . PHP_EOL; // One per line.
    }

    echo count($problems) . ' problem(s) with the copied libraries.' . PHP_EOL; // The total.

    if (count($problems) > 0) // Anything wrong.
    {
        exit(1); // Fail.
    }

    exit(0); // All well.
}

if ($mode === 'vulnerabilities') // The question to OSV.
{
    if (isset($argv[2])) // A saved answer, for testing.
    {
        $text = file_get_contents($argv[2]); // Read it.
    }
    else // Ask OSV.
    {
        $context = stream_context_create(array('http' => array( // A POST request with a JSON body.
            'method'  => 'POST', // OSV's batch address takes POST.
            'header'  => "Content-Type: application/json\r\nUser-Agent: ci-library-check\r\n", // A generic name.
            'content' => json_encode(g2mlLibraries_query($list)), // Package names and versions only.
            'timeout' => 60, // Seconds.
        )));
        $text = file_get_contents('https://api.osv.dev/v1/querybatch', false, $context); // Send it.
    }

    if ($text === false) // No answer.
    {
        echo 'No answer from the vulnerability database.' . PHP_EOL; // Say so.
        exit(2); // Could not run.
    }

    $findings = g2mlLibraries_findings($list, json_decode($text, true)); // Read the answer.

    if ($findings === null) // Not understood.
    {
        echo 'The answer from the vulnerability database was not understood.' . PHP_EOL; // Say so.
        exit(2); // Could not run.
    }

    foreach ($findings as $line) // Print each library with faults.
    {
        echo $line . PHP_EOL; // One per line.
    }

    echo count($findings) . ' of ' . count($list['libraries']) . ' listed libraries have known faults.' . PHP_EOL; // The total.

    if (count($findings) > 0) // Anything known.
    {
        exit(1); // Fail.
    }

    exit(0); // Nothing known.
}

echo 'Usage: php scripts/ci-check-libraries.php files|vulnerabilities [saved-answer.json]' . PHP_EOL; // Unknown word.
exit(2); // Could not run.
