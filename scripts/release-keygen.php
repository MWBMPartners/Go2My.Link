<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * Make the release signing key (#384, piece U3, D-125). THE OWNER RUNS THIS,
 * on their own computer.
 *
 *   php scripts/release-keygen.php --secret-file=$HOME/g2ml-release.key
 *
 * The SECRET key is written only to that file (readable by you alone, outside
 * any Git repository) and is never shown. The PUBLIC key, its ID and the entry
 * for web/_functions/update_keys.php are printed. Exit status: 0 made, 1
 * refused, 2 used wrongly.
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

$given = g2ml_releaseReadArguments(array_slice($argv, 1), ['secret-file']); // The command line.

if ($given === null || !isset($given['secret-file']) || $given['secret-file'] === '') // Wrong use.
{
    fwrite(STDERR, 'Usage: php scripts/release-keygen.php --secret-file=PATH' . PHP_EOL); // How to call it.
    exit(2); // Used wrongly.
}

$result = g2ml_releaseMakeKey($given['secret-file']); // Make the key.

if (!$result['ok']) // Refused.
{
    fwrite(STDERR, 'NO KEY MADE (' . $result['reason'] . '): ' . $result['message'] . PHP_EOL); // Why.
    exit(1); // Refused.
}

echo 'Key ID:     ' . $result['data']['keyId'] . PHP_EOL; // The key's ID.
echo 'Public key: ' . $result['data']['publicKey'] . PHP_EOL; // The public half only.
echo PHP_EOL . 'Entry for web/_functions/update_keys.php:' . PHP_EOL . PHP_EOL; // What follows.
echo '    [' . PHP_EOL; // Entry starts.
echo "        'keyId'      => '" . $result['data']['keyId'] . "'," . PHP_EOL; // Its ID.
echo "        'publicKey'  => '" . $result['data']['publicKey'] . "'," . PHP_EOL; // Its public half.
echo "        'validFrom'  => ''," . PHP_EOL; // No start date.
echo "        'validUntil' => ''," . PHP_EOL; // No end date.
echo "        'revoked'    => false," . PHP_EOL; // Trusted.
echo "        'note'       => 'Release key held by GitHub, made " . gmdate('Y-m-d') . "'," . PHP_EOL; // A note for people.
echo '    ],' . PHP_EOL . PHP_EOL; // Entry ends.
echo 'The secret key is in the file you named. Put it into the GitHub environment "release"' . PHP_EOL; // Next steps.
echo '(gh secret set G2ML_RELEASE_SECRET_KEY --env release < THAT-FILE), keep a safe copy' . PHP_EOL; // Next steps.
echo 'somewhere private, then delete the file. Never commit it or send it to anyone.' . PHP_EOL; // Next steps.
echo 'WARNING: without --env release this makes a REPOSITORY secret, which a workflow on any' . PHP_EOL; // Warning.
echo 'branch can read. Never leave the key as a repository secret.' . PHP_EOL; // Warning.
exit(0); // Made.
