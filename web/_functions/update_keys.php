<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * ============================================================================
 * 🔑 Go2My.Link — The keys a release must be signed with (#384, D-125)
 * ============================================================================
 *
 * The install button (decision D-124) only installs a release whose list of
 * contents (the "release manifest") carries a signature made with a secret
 * key whose PUBLIC half is listed here. The checks are in update_verify.php.
 *
 * THIS LIST IS EMPTY ON PURPOSE. With no key here every release is refused,
 * so the install button cannot install anything until the owner adds a key.
 * The GitHub upload (D-007) does not use this file and keeps working.
 *
 * Only PUBLIC keys go here. A public key can check a signature but cannot make
 * one, so it is safe in the repository. The SECRET key must never be written
 * into this repository, into any file under web/, or into a comment.
 *
 * ----------------------------------------------------------------------------
 * HOW THE OWNER ADDS THE FIRST KEY (D-125: GitHub holds the key at first)
 * ----------------------------------------------------------------------------
 *
 * 1. Make a key pair on your own computer, not on the hosting. With PHP:
 *
 *      php -r '$pair = sodium_crypto_sign_keypair();
 *              echo "SECRET (keep private): ", base64_encode(sodium_crypto_sign_secretkey($pair)), PHP_EOL;
 *              echo "PUBLIC: ", base64_encode(sodium_crypto_sign_publickey($pair)), PHP_EOL;'
 *
 *    Easier and safer: scripts/release-keygen.php does this for you, writes the
 *    secret key to a file outside the repository (never to the screen) and
 *    prints the public key, the key ID and the entry to paste below:
 *
 *      php scripts/release-keygen.php --secret-file=$HOME/g2ml-release.key
 * 2. Put the SECRET line into the secret of the GitHub environment "release"
 *    (gh secret set G2ML_RELEASE_SECRET_KEY --env release < FILE), never a
 *    repository secret (a workflow on any branch can read that), then delete it
 *    from your screen and your terminal history.
 * 3. Work out the key ID: the first 16 hexadecimal characters of the SHA-256
 *    of the raw 32-byte public key:
 *
 *      php -r 'echo substr(hash("sha256", base64_decode("PUBLIC KEY HERE", true)), 0, 16), PHP_EOL;'
 *
 * 4. Add an entry to the list below, commit it, and let it reach every copy by
 *    the GitHub upload. A copy only trusts a key once this file, with that key
 *    in it, is on the copy.
 *
 * Each entry must have exactly these six fields (anything else makes the whole
 * list invalid, and then every release is refused):
 *
 *   'keyId'      16 lower-case hexadecimal characters, worked out as in step 3.
 *                It must match the key, or the list is refused.
 *   'publicKey'  The public key, base64 (44 characters, ending in "=").
 *   'validFrom'  '' or a date 'YYYY-MM-DD' (UTC). The key is not accepted
 *                before the start of that day.
 *   'validUntil' '' or a date 'YYYY-MM-DD' (UTC). The key is accepted up to the
 *                end of that day and never after.
 *   'revoked'    false, or true to stop trusting the key at once.
 *   'note'       A short note for people: who holds it and when it was made.
 *                Up to 200 characters, no secrets.
 *
 * Example entry (NOT a real key; do not copy it):
 *
 *   [
 *       'keyId'      => '0123456789abcdef',
 *       'publicKey'  => 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
 *       'validFrom'  => '',
 *       'validUntil' => '',
 *       'revoked'    => false,
 *       'note'       => 'Release key held by GitHub, made 2026-12-xx',
 *   ],
 *
 * ----------------------------------------------------------------------------
 * HOW TO CHANGE TO A NEW KEY (D-125: later, a key the owner holds)
 * ----------------------------------------------------------------------------
 *
 * 1. Make the new pair on your own computer, as above. Keep the secret half
 *    yourself.
 * 2. Add the NEW key here beside the old one. Then make a release on EVERY
 *    channel that has one, each SIGNED WITH THE OLD KEY (the release workflow
 *    signs with one key, and refuses a key that the last release of any channel
 *    does not already trust). A copy that installs these now trusts both keys.
 * 3. Only then replace the secret in the "release" environment with the new
 *    key. From now on sign with the new key.
 * 4. When every copy has a release that trusts the new key, set the old entry's
 *    'validUntil' to a date, or 'revoked' to true, in a later release. Destroy
 *    your private backup of the old secret key.
 *
 * IF A SECRET KEY IS LOST OR STOLEN
 *
 * Set 'revoked' => true on its entry (and add a new key), and send that change
 * out by the GitHub upload, not the install button: a thief holding the old key
 * could otherwise sign a release that undoes the change. The upload refuses a
 * copy whose _auth_keys/.update-mode says install-button, and those are the very
 * copies at risk. So FIRST, on each such copy, press "Go back to the GitHub
 * upload" on the Updates screen (or delete that file by SFTP), and let nobody
 * press Prepare or Install there until the change has arrived. Then upload.
 *
 * Every key change also goes in docs/decisions/ and on issue #384.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @since      #384 (piece U2)
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// The real paths are compared, not just the file names (#198).
$g2mlGuardScriptPath = ''; // The script being run, when the server says.

if (isset($_SERVER['SCRIPT_FILENAME'])) // The server named it.
{
    $g2mlGuardScriptPath = (string) $_SERVER['SCRIPT_FILENAME']; // Its path.
}

if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__)) // Opened directly.
{
    header('Location: https://go2my.link'); // Send the visitor to the site.
    exit; // Run nothing else.
}
unset($g2mlGuardScriptPath); // Tidy up.

// The list itself. It is handed back to whoever loads this file with include
// (g2ml_updateReadKeyFile() in update_verify.php), so this file defines no
// functions and can be read again, or read from a release waiting to be
// installed, without a clash.
// 📖 https://www.php.net/manual/en/function.include.php (returning values)
return [
    // No key yet: every release is refused until the owner adds one.
];
