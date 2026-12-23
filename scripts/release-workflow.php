<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * The steps of .github/workflows/release.yml that need the site's own code
 * (#384, piece U4). The work is in release-workflow-lib.php.
 *
 *   php scripts/release-workflow.php check --ref=R --tip=C --version=V --build=N
 *   php scripts/release-workflow.php key-id [--previous=DIR]
 *   php scripts/release-workflow.php channels --manifest=F --out=DIR --key-id=ID [--previous=DIR] [--start-new=true]
 *   php scripts/release-workflow.php verify --folder=DIR --version=V --build=N --commit=C
 *   php scripts/release-workflow.php notes --out=F --version=V --build=N --channel=C --commit=C [--previous-tag=T] [--extra=TEXT]
 *
 * "key-id" reads the secret key from the environment variable
 * G2ML_RELEASE_SECRET_KEY and prints only its public ID. Results are printed as
 * "name=value" lines, ready for GITHUB_OUTPUT. Exit status: 0 passed, 1
 * refused, 2 used wrongly.
 *
 * @package    Go2My.Link
 * @subpackage Scripts
 * @since      #384 (piece U4)
 */

if (PHP_SAPI !== 'cli') // Never from a web page.
{
    exit(1); // Stop.
}

require_once __DIR__ . '/release-workflow-lib.php'; // The work.

$step  = ''; // Which step.
$rest  = []; // Its arguments.
$usage = 'Usage: php scripts/release-workflow.php check|key-id|channels|verify|notes [--name=value ...]'; // How to call it.

if (isset($argv[1])) // A step was named.
{
    $step = $argv[1]; // Keep it.
    $rest = array_slice($argv, 2); // What follows.
}

$allowed = ['repo', 'ref', 'tip', 'version', 'build', 'manifest', 'out', 'key-id', 'previous', 'start-new', 'folder', 'commit', 'channel', 'previous-tag', 'extra']; // Every argument name.
$given   = g2ml_releaseReadArguments($rest, $allowed); // The command line.

if ($given === null) // Not understood.
{
    fwrite(STDERR, $usage . PHP_EOL); // Say how.
    exit(2); // Used wrongly.
}

// Arguments left out are empty; the checks refuse what they cannot do without.
foreach ($allowed as $name) // Each name.
{
    if (!isset($given[$name])) // Not given.
    {
        $given[$name] = ''; // Empty.
    }
}

$repo = $given['repo']; // The repository.

if ($repo === '') // Not named.
{
    $repo = dirname(__DIR__); // This one.
}

$keysFile = $repo . '/web/_functions/update_keys.php'; // The keys copies of this code trust.

switch ($step) // Which step.
{
    case 'check': // May this commit be released?
        $result = g2ml_workflowCheck(['repo' => $repo, 'ref' => $given['ref'], 'tip' => $given['tip'], 'version' => $given['version'], 'build' => $given['build']]); // Check.
        break;

    case 'key-id': // Whose key is the secret?
        $result = g2ml_workflowKeyId($keysFile, trim((string) getenv('G2ML_RELEASE_SECRET_KEY')), $given['previous'], $repo); // Public ID only.
        break;

    case 'channels': // Write the new channel list.
        $result = g2ml_workflowChannels(['repo' => $repo, 'keysFile' => $keysFile, 'manifest' => $given['manifest'], 'out' => $given['out'], 'keyId' => $given['key-id'], 'previous' => $given['previous'], 'startNew' => $given['start-new'], 'created' => gmdate('Y-m-d\TH:i:s\Z')]); // Write it.
        break;

    case 'verify': // Would a copy accept what is about to be published?
        $result = g2ml_workflowVerify(['folder' => $given['folder'], 'keysFile' => $keysFile, 'version' => $given['version'], 'build' => $given['build'], 'commit' => $given['commit']]); // Check.
        break;

    case 'notes': // Write the release notes.
        $notes  = g2ml_workflowNotes($repo, ['version' => $given['version'], 'build' => $given['build'], 'channel' => $given['channel'], 'commit' => $given['commit'], 'previousTag' => $given['previous-tag'], 'extra' => $given['extra']]); // The text.
        $result = g2ml_updateResult(true, '', 'Notes written.'); // Passed so far.

        if ($given['out'] === '' || file_put_contents($given['out'], $notes) !== strlen($notes)) // Could not write.
        {
            $result = g2ml_updateRefusal('notes-out', 'The release notes could not be written.'); // Refused.
        }
        break;

    default: // No such step.
        fwrite(STDERR, $usage . PHP_EOL); // Say how.
        exit(2); // Used wrongly.
}

if (!$result['ok']) // Refused.
{
    fwrite(STDERR, 'REFUSED (' . $result['reason'] . '): ' . $result['message'] . PHP_EOL); // Why.
    exit(1); // Stop the workflow.
}

foreach ($result['data'] as $name => $value) // What was found, one "name=value" per line.
{
    echo $name . '=' . $value . PHP_EOL; // One result per line.
}

fwrite(STDERR, $result['message'] . PHP_EOL); // For the log, away from the values.
exit(0); // Passed.
