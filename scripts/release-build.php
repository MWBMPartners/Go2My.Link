<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * Build a release from one commit (#384, piece U3). Run it with
 * scripts/build-release.sh on your computer or a GitHub runner, never on the
 * hosting. What it does is written at the top of release-lib.php.
 *
 *   sh scripts/build-release.sh --out=FOLDER --key-id=ID --min-from=VERSION
 *       [--key-id=ID] [--commit=REF] [--version=V] [--build=N] [--tag=T]
 *       [--min-php=8.4] [--extension=NAME ...] [--created=TIME]
 *
 * --version, --build and --tag are checks: the build stops unless they match
 * the code in the commit. Exit status: 0 built, 1 refused, 2 used wrongly.
 *
 * @package    Go2My.Link
 * @subpackage Scripts
 * @since      #384 (piece U3)
 */

if (PHP_SAPI !== 'cli') // Never from a web page.
{
    exit(1); // Stop.
}

require_once __DIR__ . '/release-lib.php'; // The work.

$given = g2ml_releaseReadArguments(array_slice($argv, 1), ['out', 'commit', 'version', 'build', 'tag', 'min-from', 'min-php', 'created', 'repo'], ['key-id', 'extension']); // The command line.

if ($given === null || !isset($given['out'], $given['key-id'], $given['min-from'])) // Wrong use.
{
    fwrite(STDERR, 'Usage: sh scripts/build-release.sh --out=FOLDER --key-id=ID --min-from=VERSION [--commit=REF] [--version=V] [--build=N] [--tag=T]' . PHP_EOL); // How to call it.
    exit(2); // Used wrongly.
}

$names   = ['out' => 'out', 'key-id' => 'keyIds', 'min-from' => 'minFrom', 'commit' => 'commit', 'version' => 'version', 'build' => 'build', 'tag' => 'tag', 'min-php' => 'minPhp', 'created' => 'created', 'extension' => 'extensions', 'repo' => 'repo']; // Argument => option.
$options = ['repo' => dirname(__DIR__)]; // This repository unless told otherwise.

foreach ($given as $name => $value) // Each argument.
{
    $options[$names[$name]] = $value; // Its option.
}

$result = g2ml_releaseBuild($options); // Build it.

if (!$result['ok']) // Refused.
{
    fwrite(STDERR, 'NOT BUILT (' . $result['reason'] . '): ' . $result['message'] . PHP_EOL); // Why.
    exit(1); // Refused.
}

foreach ($result['data'] as $name => $value) // What was made, one "name=value" per line.
{
    echo $name . '=' . $value . PHP_EOL; // One result per line.
}

exit(0); // Built.
