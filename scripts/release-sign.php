<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * Sign a release manifest or a channel list (#384, piece U3, D-125). Run on
 * your computer or a GitHub runner, never on the hosting.
 *
 *   php scripts/release-sign.php --kind=manifest --file=PATH [--key-file=PATH]
 *
 * --kind is "manifest" or "channels". The secret key comes from --key-file, or
 * else from the environment variable G2ML_RELEASE_SECRET_KEY (a GitHub Actions
 * secret). It is never taken on the command line, where other programs could
 * see it, and never printed. The signature goes to PATH.sig; a second key adds
 * a second line. Exit status: 0 signed, 1 refused, 2 used wrongly.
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

$given = g2ml_releaseReadArguments(array_slice($argv, 1), ['kind', 'file', 'key-file']); // The command line.

if ($given === null || !isset($given['kind'], $given['file'])) // Wrong use.
{
    fwrite(STDERR, 'Usage: php scripts/release-sign.php --kind=manifest|channels --file=PATH [--key-file=PATH]' . PHP_EOL); // How to call it.
    exit(2); // Used wrongly.
}

$keyText = (string) getenv('G2ML_RELEASE_SECRET_KEY'); // '' when not set.

if (isset($given['key-file'])) // A file was named.
{
    $keyText = ''; // Use only the file.

    if (is_file($given['key-file'])) // It is there.
    {
        $keyText = (string) file_get_contents($given['key-file']); // Read it.
    }
}

if ($keyText === '' || !is_file($given['file'])) // Nothing to sign with, or nothing to sign.
{
    fwrite(STDERR, 'NOT SIGNED: the file to sign or the secret key is missing.' . PHP_EOL); // Say why.
    exit(1); // Refused.
}

$signatureFile = $given['file'] . '.sig'; // Beside the file.
$existing      = ''; // Signatures already there.

if (is_file($signatureFile)) // Signed before.
{
    $existing = (string) file_get_contents($signatureFile); // Keep them.
}

$result = g2ml_releaseSign($given['kind'], (string) file_get_contents($given['file']), $keyText, $existing); // Sign.

if (!$result['ok']) // Refused.
{
    fwrite(STDERR, 'NOT SIGNED (' . $result['reason'] . '): ' . $result['message'] . PHP_EOL); // Why.
    exit(1); // Refused.
}

if (file_put_contents($signatureFile, $result['data']['signatureFile']) !== strlen($result['data']['signatureFile'])) // Write it.
{
    fwrite(STDERR, 'NOT SIGNED: the signature file could not be written.' . PHP_EOL); // Say why.
    exit(1); // Refused.
}

echo $result['message'] . ' Signature file: ' . $signatureFile . PHP_EOL; // Where the signature is.
exit(0); // Signed.
