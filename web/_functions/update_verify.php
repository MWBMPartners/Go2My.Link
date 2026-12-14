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
 * 🔏 Go2My.Link — Is this release genuine, and may this copy install it?
 * ============================================================================
 *
 * Piece U2 of the update plan (docs/plans/2026-12-01-install-upgrade-and-updater.md,
 * issue #384, decisions D-123 to D-125). Every function here only looks at the
 * text it is given: nothing is downloaded, no file is unpacked or moved, and
 * nothing is written. The only things read from the server are the key file
 * and facts about PHP, and only by g2ml_updateContextForThisCopy().
 *
 * WHAT A RELEASE IS MADE OF (built by pieces U3 and U4)
 *
 *   release-manifest.json      the list of contents: version, channel, the
 *                              archive's size and SHA-256 fingerprint, and the
 *                              path, fingerprint, size and permissions of every
 *                              file in it.
 *   release-manifest.json.sig  one to four signatures of that file, one per
 *                              line, each "ed25519 <key ID> <signature in base64>".
 *   channels.json (+ .sig)     the newest version in each channel, signed the
 *                              same way.
 *
 * HOW A SIGNATURE IS CHECKED
 *
 * - Ed25519, with PHP's built-in sodium functions. No Composer.
 *   📖 https://www.php.net/manual/en/function.sodium-crypto-sign-verify-detached.php
 * - What is signed is a fixed label followed by the exact bytes of the file:
 *   "go2mylink-release-v1\n" for a manifest, "go2mylink-channels-v1\n" for the
 *   channel list. So a signature made for one kind of file can never be passed
 *   off as a signature for the other.
 * - The signatures are checked BEFORE the file is read as JSON, so nothing an
 *   outsider sent is interpreted until it is known to be genuine.
 * - A signature line from a trusted, usable key that does not match the file
 *   refuses the file outright: it means the file was changed.
 * - Lines from keys this copy does not know are skipped. That is what lets a
 *   release be signed by an old and a new key while copies change over
 *   (see update_keys.php, "How to change to a new key").
 * - The signed file must itself name, in "keyIds", a key whose signature
 *   matched. So a signature cannot be moved onto a file meant for another key.
 *
 * HOW STRICT THE FILES MUST BE
 *
 * - Size limits: 1 MB for a manifest, 64 KB for the channel list, 2 KB for a
 *   signature file.
 * - The JSON must be in exactly one form: the one g2ml_updateCanonicalJson()
 *   writes. That refuses repeated field names (which PHP would otherwise quietly
 *   read as the last one), odd spacing and anything else two programs could read
 *   differently. The release scripts (piece U3) use the same function.
 * - Every field must be there, no other field may be, and each has an exact type
 *   and form.
 * - Every file path is checked: no absolute paths, no "..", no backslashes, a
 *   short list of allowed characters, no two names that differ only in capital
 *   letters, and none of the server's own files (credentials, uploads, logs and
 *   the rest of the upload's "never overwrite" list, shared with it in protected_paths.txt).
 *
 * WHAT A COPY REFUSES EVEN WHEN THE SIGNATURE IS GOOD
 *
 * Another product's release, a channel the copy does not follow (a beta on the
 * live site), a release that is not newer than the copy, a copy older than the
 * release can upgrade from, a PHP version or extension the copy lacks, and
 * (before anything else) a PHP without sodium.
 *
 * "Newer" is decided by g2ml_releaseMayBeOffered() in version.php, the same
 * function every other piece uses, so the pieces cannot disagree. A release is
 * newer when its BUILD number is higher and its version does not go backwards.
 * So the same version with a higher build (a rebuild) is accepted, and an old
 * release sent again is refused even though its signature is genuine.
 *
 * THE BUILD NUMBER IS SIGNED
 *
 * The build number is a field of the signed manifest (and of each entry in the
 * signed channel list), and the archive's name carries it too
 * ("go2mylink-<version>-build<N>.zip", D-139). A build number that was not
 * signed could be raised by anyone in the middle, which would let an old
 * signed release pass as newer. It must be a JSON whole number from 1 to 999999:
 * text such as "5", or 5.0, is refused, never converted.
 *
 * WHAT IS LEFT TO LATER PIECES
 *
 * Which top-level folders a release may contain (U6; the build takes all of
 * web/ except the protected paths), checking the archive and each unpacked file against these
 * fingerprints (U6), choosing which release in the channel list to offer and
 * remembering the last channel list seen (U5; it must use
 * g2ml_releaseMayBeOffered() for each candidate), and the screens (U8).
 *
 * Every result is an array: 'ok' (true or false), 'reason' (a short code, ''
 * when ok), 'message' (plain English for the log and for people) and 'data'.
 * The screens (piece U8) turn the code into words through the translations.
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

// The files this one needs.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'version.php'; // Version numbers and channels.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php'; // g2ml_serverLog().

// ============================================================================
// 📏 Fixed values
// ============================================================================
if (!defined('G2ML_UPDATE_PRODUCT')) // Not set before (the file may be read twice in tests).
{
    define('G2ML_UPDATE_PRODUCT', 'go2mylink'); // The product name every release must carry.
    define('G2ML_UPDATE_RELEASE_PREFIX', "go2mylink-release-v1\n"); // Signed in front of a manifest.
    define('G2ML_UPDATE_CHANNELS_PREFIX', "go2mylink-channels-v1\n"); // Signed in front of a channel list.
    define('G2ML_UPDATE_MANIFEST_MAX_BYTES', 1048576); // 1 MB, the largest manifest read.
    define('G2ML_UPDATE_INDEX_MAX_BYTES', 65536); // 64 KB, the largest channel list read.
    define('G2ML_UPDATE_SIGNATURE_MAX_BYTES', 2048); // 2 KB, the largest signature file read.
    define('G2ML_UPDATE_MAX_SIGNATURES', 4); // Signature lines allowed in one file.
    define('G2ML_UPDATE_MAX_KEYS', 8); // Keys allowed in update_keys.php.
    define('G2ML_UPDATE_MAX_FILES', 4000); // Files allowed in one release (about 650 today; each entry is about 230 bytes, so 4,000 fit in 1 MB).
    define('G2ML_UPDATE_MAX_FILE_BYTES', 52428800); // 50 MB, the largest single file.
    define('G2ML_UPDATE_MAX_ARCHIVE_BYTES', 209715200); // 200 MB, the largest archive (about 20 MB today).
    define('G2ML_UPDATE_MAX_UNPACKED_BYTES', 268435456); // 256 MB, all the files of one release together.
    define('G2ML_UPDATE_MAX_PATH_LENGTH', 255); // Characters in one file path.
    define('G2ML_UPDATE_MAX_PATH_DEPTH', 16); // Folders deep a file may sit.
    define('G2ML_UPDATE_MAX_EXTENSIONS', 50); // PHP extensions a release may ask for.
    // Ed25519 sizes, written out because PHP's SODIUM_* constants do not exist
    // when sodium is missing, and these checks must still run (and refuse) then.
    // 📖 https://www.php.net/manual/en/sodium.constants.php
    define('G2ML_UPDATE_PUBLIC_KEY_BYTES', 32); // SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES.
    define('G2ML_UPDATE_SIGNATURE_BYTES', 64); // SODIUM_CRYPTO_SIGN_BYTES.
}

// ============================================================================
// 🧾 Results
// ============================================================================

/**
 * Build a result array. Every function in this file that can refuse answers
 * with one of these, so callers always look in the same places.
 *
 * @param  bool                 $ok       Whether the check passed.
 * @param  string               $reason   A short code; '' when it passed.
 * @param  string               $message  Plain English, safe to log.
 * @param  array<string, mixed> $data     What the check found.
 * @return array{ok: bool, reason: string, message: string, data: array<string, mixed>}
 */
function g2ml_updateResult(bool $ok, string $reason, string $message, array $data = []): array
{
    return [
        'ok'      => $ok,      // Passed or not.
        'reason'  => $reason,  // The short code.
        'message' => $message, // The words.
        'data'    => $data,    // Anything found.
    ];
}

/**
 * A refusal: a result that did not pass.
 *
 * @param  string $reason   A short code, for example 'signature-invalid'.
 * @param  string $message  Plain English, safe to log.
 * @return array{ok: bool, reason: string, message: string, data: array<string, mixed>}
 */
function g2ml_updateRefusal(string $reason, string $message): array
{
    return g2ml_updateResult(false, $reason, $message); // Not passed, nothing found.
}

/**
 * Write a refusal to the server's log. Only the code and the plain words are
 * written, never the file that was refused.
 *
 * @param  string $what    What was being checked, for example 'release 1.2.0'.
 * @param  array  $result  A result from this file.
 * @return void
 */
function g2ml_updateLogRefusal(string $what, array $result): void
{
    $reason = ''; // The code, when the result has one.

    if (isset($result['reason'])) // The result names a code.
    {
        $reason = (string) $result['reason']; // Use it.
    }

    $message = ''; // The words, when the result has them.

    if (isset($result['message'])) // The result has words.
    {
        $message = (string) $result['message']; // Use them.
    }

    g2ml_serverLog('Go2My.Link update: ' . $what . ' refused (' . $reason . '): ' . $message); // One line in the log.
}

// ============================================================================
// 🧰 Small checks used throughout
// ============================================================================

/**
 * Whether this PHP can check Ed25519 signatures. Without sodium the install
 * button is unavailable; the GitHub upload still works.
 *
 * @return bool
 */
function g2ml_updateSodiumAvailable(): bool
{
    // The check function is part of PHP's sodium extension.
    // 📖 https://www.php.net/manual/en/book.sodium.php
    return function_exists('sodium_crypto_sign_verify_detached'); // Present.
}

/**
 * Whether a value is a text of lower-case hexadecimal characters of one length.
 *
 * @param  mixed $value
 * @param  int   $length  How many characters it must have.
 * @return bool
 */
function g2ml_updateIsHex(mixed $value, int $length): bool
{
    if (!is_string($value) || strlen($value) !== $length) // Not text, or the wrong length.
    {
        return false; // Refused.
    }

    return (preg_match('/^[0-9a-f]+$/D', $value) === 1); // Only 0-9 and a-f.
}

/**
 * Whether an array has exactly the named keys: none missing and none extra.
 *
 * @param  array             $value
 * @param  array<int,string> $keys
 * @return bool
 */
function g2ml_updateHasExactKeys(array $value, array $keys): bool
{
    $present = array_map('strval', array_keys($value)); // The keys the array has, as text.
    sort($present, SORT_STRING); // In a fixed order.
    sort($keys, SORT_STRING); // The same order.

    return ($present === $keys); // The same list.
}

/**
 * Read a time written as 'YYYY-MM-DDTHH:MM:SSZ' (UTC).
 *
 * @param  mixed $value
 * @return int|null  The Unix time, or null when the text is not in that exact
 *                   form or names a time that does not exist (30 February).
 */
function g2ml_updateParseTime(mixed $value): ?int
{
    if (!is_string($value) || preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z$/D', $value) !== 1) // Wrong form.
    {
        return null; // Refused.
    }

    // The "!" resets every field not given; "\T" and "\Z" are the letters themselves.
    // 📖 https://www.php.net/manual/en/datetimeimmutable.createfromformat.php
    $time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC')); // Read it.

    if ($time === false || $time->format('Y-m-d\TH:i:s\Z') !== $value) // Unreadable, or rolled over (a 30 February).
    {
        return null; // Refused.
    }

    return $time->getTimestamp(); // Seconds since 1970.
}

/**
 * Read a date written as 'YYYY-MM-DD' (UTC).
 *
 * @param  mixed $value
 * @return int|null  The Unix time of the start of that day, or null when the
 *                   text is not a real date in that exact form.
 */
function g2ml_updateParseDate(mixed $value): ?int
{
    if (!is_string($value) || preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value) !== 1) // Wrong form.
    {
        return null; // Refused.
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC')); // Midnight at the start of the day.

    if ($date === false || $date->format('Y-m-d') !== $value) // Unreadable, or rolled over.
    {
        return null; // Refused.
    }

    return $date->getTimestamp(); // Seconds since 1970.
}

/**
 * Decode base64 text, accepting only the one standard way of writing it.
 *
 * @param  mixed $value
 * @param  int   $bytes  How many bytes it must decode to.
 * @return string|null   The bytes, or null when the text is not exactly the
 *                       standard base64 of that many bytes.
 */
function g2ml_updateDecodeBase64(mixed $value, int $bytes): ?string
{
    if (!is_string($value)) // Not text.
    {
        return null; // Refused.
    }

    // Strict mode refuses characters outside the base64 alphabet.
    // 📖 https://www.php.net/manual/en/function.base64-decode.php
    $raw = base64_decode($value, true); // Decode it.

    if ($raw === false || strlen($raw) !== $bytes) // Not base64, or the wrong length.
    {
        return null; // Refused.
    }

    if (base64_encode($raw) !== $value) // Written some other way (missing padding, spare bits).
    {
        return null; // Refused.
    }

    return $raw; // The bytes.
}

// ============================================================================
// 🔑 Keys
// ============================================================================

/**
 * The key ID of a public key: the first 8 bytes (16 hexadecimal characters) of
 * the SHA-256 fingerprint of the raw 32-byte key.
 *
 * @param  string $rawPublicKey  The 32 raw bytes.
 * @return string
 */
function g2ml_updateKeyIdFor(string $rawPublicKey): string
{
    return substr(hash('sha256', $rawPublicKey), 0, 16); // First 16 hexadecimal characters.
}

/**
 * Check the list from update_keys.php and turn it into the form the signature
 * check uses.
 *
 * One bad entry makes the whole list invalid. A broken key file must be noticed
 * and fixed, not quietly worked around, so with a bad list every release is
 * refused.
 *
 * @param  mixed $entries  The list as update_keys.php returns it.
 * @return array  A result. When ok, data['keys'] maps each key ID to
 *                ['raw' => 32 bytes, 'validFrom' => int|null,
 *                 'validUntilEnd' => int|null (the first second it is no
 *                 longer valid), 'revoked' => bool].
 */
function g2ml_updateValidateKeys(mixed $entries): array
{
    if (!is_array($entries) || !array_is_list($entries)) // Not a plain list.
    {
        return g2ml_updateRefusal('keys-invalid', 'The key list is not a plain list.'); // Refused.
    }

    if (count($entries) > G2ML_UPDATE_MAX_KEYS) // Too many.
    {
        return g2ml_updateRefusal('keys-invalid', 'The key list holds more than ' . G2ML_UPDATE_MAX_KEYS . ' keys.'); // Refused.
    }

    $keys = []; // The checked keys, by ID.

    foreach ($entries as $position => $entry) // Each entry in turn.
    {
        $label = 'Key entry ' . ($position + 1); // How the entry is named in a message.

        if (!is_array($entry) || !g2ml_updateHasExactKeys($entry, ['keyId', 'publicKey', 'validFrom', 'validUntil', 'revoked', 'note'])) // Wrong fields.
        {
            return g2ml_updateRefusal('keys-invalid', $label . ' does not have exactly the six fields keyId, publicKey, validFrom, validUntil, revoked and note.'); // Refused.
        }

        $raw = g2ml_updateDecodeBase64($entry['publicKey'], G2ML_UPDATE_PUBLIC_KEY_BYTES); // The 32 raw bytes.

        if ($raw === null) // Not a 32-byte key in base64.
        {
            return g2ml_updateRefusal('keys-invalid', $label . ' has a public key that is not 32 bytes in standard base64.'); // Refused.
        }

        if (!g2ml_updateIsHex($entry['keyId'], 16) || $entry['keyId'] !== g2ml_updateKeyIdFor($raw)) // The ID does not belong to the key.
        {
            return g2ml_updateRefusal('keys-invalid', $label . ' has a key ID that does not match its key.'); // Refused.
        }

        if (isset($keys[$entry['keyId']])) // Listed twice.
        {
            return g2ml_updateRefusal('keys-invalid', $label . ' repeats a key already in the list.'); // Refused.
        }

        $validFrom = null; // No start date unless one is given.

        if ($entry['validFrom'] !== '') // A start date is given.
        {
            $validFrom = g2ml_updateParseDate($entry['validFrom']); // Read it.

            if ($validFrom === null) // Not a real date.
            {
                return g2ml_updateRefusal('keys-invalid', $label . ' has a validFrom that is neither empty nor a date YYYY-MM-DD.'); // Refused.
            }
        }

        $validUntilEnd = null; // No end date unless one is given.

        if ($entry['validUntil'] !== '') // An end date is given.
        {
            $untilStart = g2ml_updateParseDate($entry['validUntil']); // The start of the last valid day.

            if ($untilStart === null) // Not a real date.
            {
                return g2ml_updateRefusal('keys-invalid', $label . ' has a validUntil that is neither empty nor a date YYYY-MM-DD.'); // Refused.
            }

            $validUntilEnd = $untilStart + 86400; // The key is valid up to the end of that day.
        }

        if ($validFrom !== null && $validUntilEnd !== null && $validFrom >= $validUntilEnd) // Ends before it starts.
        {
            return g2ml_updateRefusal('keys-invalid', $label . ' ends before it starts.'); // Refused.
        }

        if (!is_bool($entry['revoked'])) // Must be true or false, not "yes" or 1.
        {
            return g2ml_updateRefusal('keys-invalid', $label . ' has a revoked field that is not true or false.'); // Refused.
        }

        if (!is_string($entry['note']) || strlen($entry['note']) > 200) // The note must be short text.
        {
            return g2ml_updateRefusal('keys-invalid', $label . ' has a note that is not text of up to 200 characters.'); // Refused.
        }

        $keys[$entry['keyId']] = [
            'raw'           => $raw,              // The key itself.
            'validFrom'     => $validFrom,        // First second it is valid, or null.
            'validUntilEnd' => $validUntilEnd,    // First second it is no longer valid, or null.
            'revoked'       => $entry['revoked'], // Stopped for good.
        ];
    }

    return g2ml_updateResult(true, '', 'The key list is valid.', ['keys' => $keys]); // Passed.
}

/**
 * Whether a checked key may be used at a given time.
 *
 * @param  array $key  One entry of g2ml_updateValidateKeys()'s data['keys'].
 * @param  int   $now  The time to judge at (Unix time).
 * @return string  'usable', 'revoked', 'expired' or 'not-yet-valid'.
 */
function g2ml_updateKeyState(array $key, int $now): string
{
    if ($key['revoked'] === true) // Stopped for good.
    {
        return 'revoked'; // Never usable.
    }

    if ($key['validUntilEnd'] !== null && $now >= $key['validUntilEnd']) // Past its last day.
    {
        return 'expired'; // No longer usable.
    }

    if ($key['validFrom'] !== null && $now < $key['validFrom']) // Before its first day.
    {
        return 'not-yet-valid'; // Not usable yet.
    }

    return 'usable'; // Fine.
}

/**
 * Read a key file such as update_keys.php. The file hands back its list when
 * it is included; it defines no functions, so it can be read more than once.
 *
 * Including a file RUNS it, so the path must only ever be this copy's own key
 * file, or the key file of a release whose manifest signature and file
 * fingerprints have already been checked. Never a path from a web request.
 *
 * @param  string $path
 * @return array|null  The list as written, or null when the file is missing or
 *                     does not hand back a list. The caller checks it with
 *                     g2ml_updateValidateKeys().
 */
function g2ml_updateReadKeyFile(string $path): ?array
{
    if (!is_file($path) || !is_readable($path)) // Not there.
    {
        return null; // No list.
    }

    // include runs the file and gives back what it returns.
    // 📖 https://www.php.net/manual/en/function.include.php
    $list = include $path; // Read the list.

    if (!is_array($list)) // The file did not hand back a list.
    {
        return null; // No list.
    }

    return $list; // The list as written.
}

/**
 * The key list shipped with this copy, from update_keys.php.
 *
 * @return array|null  As g2ml_updateReadKeyFile().
 */
function g2ml_updateTrustedKeys(): ?array
{
    return g2ml_updateReadKeyFile(__DIR__ . DIRECTORY_SEPARATOR . 'update_keys.php'); // The file beside this one.
}

// ============================================================================
// ✍️ Signatures
// ============================================================================

/**
 * Read a signature file: one to four lines, each
 * "ed25519 <16 hexadecimal characters> <88 characters of base64>", separated by
 * a single line break, with at most one line break at the very end.
 *
 * @param  string $text
 * @return array  A result. When ok, data['signatures'] is a list of
 *                ['keyId' => string, 'raw' => 64 bytes].
 */
function g2ml_updateParseSignatureFile(string $text): array
{
    if ($text === '' || strlen($text) > G2ML_UPDATE_SIGNATURE_MAX_BYTES) // Empty or too large.
    {
        return g2ml_updateRefusal('signature-format', 'The signature file is empty or larger than ' . G2ML_UPDATE_SIGNATURE_MAX_BYTES . ' bytes.'); // Refused.
    }

    if (str_ends_with($text, "\n")) // One line break at the end is allowed.
    {
        $text = substr($text, 0, -1); // Drop it.
    }

    $lines = explode("\n", $text); // One signature per line.

    if (count($lines) > G2ML_UPDATE_MAX_SIGNATURES) // Too many.
    {
        return g2ml_updateRefusal('signature-format', 'The signature file holds more than ' . G2ML_UPDATE_MAX_SIGNATURES . ' signatures.'); // Refused.
    }

    $signatures = []; // The signatures read.
    $seen       = []; // Key IDs already met.

    foreach ($lines as $line) // Each line in turn.
    {
        $parts = []; // Filled by preg_match.

        if (preg_match('/^ed25519 ([0-9a-f]{16}) ([A-Za-z0-9+\/]{86}==)$/D', $line, $parts) !== 1) // Not the one allowed form.
        {
            return g2ml_updateRefusal('signature-format', 'A line of the signature file is not "ed25519 <key ID> <signature>".'); // Refused.
        }

        if (isset($seen[$parts[1]])) // The same key twice.
        {
            return g2ml_updateRefusal('signature-format', 'The signature file names the same key twice.'); // Refused.
        }

        $raw = g2ml_updateDecodeBase64($parts[2], G2ML_UPDATE_SIGNATURE_BYTES); // The 64 raw bytes.

        if ($raw === null) // Not a 64-byte signature.
        {
            return g2ml_updateRefusal('signature-format', 'A signature in the signature file is not 64 bytes in standard base64.'); // Refused.
        }

        $seen[$parts[1]] = true; // Remember the key ID.
        $signatures[]    = ['keyId' => $parts[1], 'raw' => $raw]; // Keep the signature.
    }

    return g2ml_updateResult(true, '', 'The signature file is well formed.', ['signatures' => $signatures]); // Passed.
}

/**
 * Check the signatures on a file.
 *
 * The file passes when at least one signature comes from a trusted key that is
 * usable now and matches. Any signature from a usable trusted key that does
 * NOT match refuses the file, even if another one matches, because it means the
 * file was changed after signing. Signatures from unknown, revoked, expired or
 * not-yet-valid keys are not counted.
 *
 * @param  string $prefix         G2ML_UPDATE_RELEASE_PREFIX or G2ML_UPDATE_CHANNELS_PREFIX.
 * @param  string $bytes          The exact bytes of the file.
 * @param  string $signatureText  The signature file.
 * @param  mixed  $keyEntries     The key list as update_keys.php returns it.
 * @param  int    $now            The time to judge keys at (Unix time).
 * @param  bool   $sodium         Whether sodium is available.
 * @return array  A result. When ok, data['keyIds'] lists the keys whose
 *                signatures matched.
 */
function g2ml_updateVerifySignatures(string $prefix, string $bytes, string $signatureText, mixed $keyEntries, int $now, bool $sodium): array
{
    if (!$sodium) // This PHP cannot check signatures.
    {
        return g2ml_updateRefusal('sodium-missing', 'This server\'s PHP has no sodium extension, so signatures cannot be checked.'); // Refused.
    }

    if ($prefix !== G2ML_UPDATE_RELEASE_PREFIX && $prefix !== G2ML_UPDATE_CHANNELS_PREFIX) // Not one of the two labels.
    {
        return g2ml_updateRefusal('signature-label', 'Unknown kind of signed file.'); // Refused.
    }

    $checkedKeys = g2ml_updateValidateKeys($keyEntries); // Check the key list first.

    if (!$checkedKeys['ok']) // The list is broken.
    {
        return $checkedKeys; // Refused, with the list's own reason.
    }

    $keys = $checkedKeys['data']['keys']; // The trusted keys, by ID.

    if (count($keys) === 0) // No key at all (as shipped).
    {
        return g2ml_updateRefusal('no-trusted-keys', 'No release key has been added to update_keys.php, so every release is refused.'); // Refused.
    }

    $parsed = g2ml_updateParseSignatureFile($signatureText); // Read the signature file.

    if (!$parsed['ok']) // Badly formed.
    {
        return $parsed; // Refused.
    }

    $message  = $prefix . $bytes; // What was signed: the label, then the file.
    $verified = []; // Keys whose signatures matched.
    $states   = []; // Why other signatures were not counted.

    foreach ($parsed['data']['signatures'] as $signature) // Each signature in turn.
    {
        if (!isset($keys[$signature['keyId']])) // A key this copy does not know.
        {
            $states['unknown-key'] = true; // Remember why it was skipped.
            continue; // Not counted.
        }

        $state = g2ml_updateKeyState($keys[$signature['keyId']], $now); // Revoked, out of date, or usable.

        if ($state !== 'usable') // Not usable now.
        {
            $states[$state] = true; // Remember why it was skipped.
            continue; // Not counted.
        }

        $matches = false; // Whether the signature matches.

        try
        {
            // True only when this key signed exactly these bytes.
            $matches = sodium_crypto_sign_verify_detached($signature['raw'], $message, $keys[$signature['keyId']]['raw']); // Check it.
        }
        catch (Throwable $error) // sodium refuses inputs of the wrong length (checked above, but be safe).
        {
            $matches = false; // Treat as not matching.
        }

        if (!$matches) // A trusted key's signature does not fit: the file was changed.
        {
            return g2ml_updateRefusal('signature-invalid', 'The signature from key ' . $signature['keyId'] . ' does not match the file. The file may have been changed.'); // Refused.
        }

        $verified[] = $signature['keyId']; // Counted.
    }

    if (count($verified) > 0) // At least one good signature.
    {
        return g2ml_updateResult(true, '', 'The signature matches.', ['keyIds' => $verified]); // Passed.
    }

    // Nothing counted: name the most telling reason.
    foreach (['revoked' => 'The file is signed only by a key that has been revoked.', 'expired' => 'The file is signed only by a key whose last valid day has passed.', 'not-yet-valid' => 'The file is signed only by a key that is not valid yet.'] as $state => $words) // Most serious first.
    {
        if (isset($states[$state])) // That happened.
        {
            return g2ml_updateRefusal('key-' . $state, $words); // Refused.
        }
    }

    return g2ml_updateRefusal('unknown-key', 'The file is not signed by any key this copy trusts.'); // Refused.
}

// ============================================================================
// 📄 JSON in one exact form
// ============================================================================

/**
 * Write data as JSON in the one form a signed file must have: four-space
 * indentation, slashes not escaped, anything outside plain ASCII escaped, and
 * one line break at the end. The release scripts (piece U3) write manifests and
 * channel lists with this function, and the checks below accept nothing else.
 *
 * @param  array $data
 * @return string
 * @throws JsonException  When the data cannot be written as JSON.
 */
function g2ml_updateCanonicalJson(array $data): string
{
    // 📖 https://www.php.net/manual/en/function.json-encode.php
    return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"; // The one form.
}

/**
 * Read JSON that must be a single object in the exact form above.
 *
 * Whole numbers too large for PHP are kept as text so the type checks refuse
 * them; numbers with a decimal point come back as floats and are refused the
 * same way.
 *
 * @param  string $bytes
 * @param  int    $maxBytes  The largest file read.
 * @param  string $what      'manifest' or 'channel list', for the messages.
 * @return array  A result. When ok, data['document'] is the decoded object.
 */
function g2ml_updateDecodeStrictJson(string $bytes, int $maxBytes, string $what): array
{
    $codePrefix = 'manifest'; // The start of the reason codes.

    if ($what !== 'manifest') // The channel list.
    {
        $codePrefix = 'index'; // Its own codes.
    }

    if (strlen($bytes) > $maxBytes) // Too large.
    {
        return g2ml_updateRefusal($codePrefix . '-too-large', 'The ' . $what . ' is larger than ' . $maxBytes . ' bytes.'); // Refused.
    }

    try
    {
        // Depth 8 is far more than the format needs.
        // 📖 https://www.php.net/manual/en/function.json-decode.php
        $document = json_decode($bytes, true, 8, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING); // Read it.
    }
    catch (JsonException $error) // Not JSON.
    {
        return g2ml_updateRefusal($codePrefix . '-not-json', 'The ' . $what . ' is not valid JSON.'); // Refused.
    }

    if (!is_array($document) || array_is_list($document)) // Not an object.
    {
        return g2ml_updateRefusal($codePrefix . '-not-json', 'The ' . $what . ' is not a JSON object.'); // Refused.
    }

    try
    {
        $canonical = g2ml_updateCanonicalJson($document); // Write it back in the one form.
    }
    catch (JsonException $error) // Cannot be written back.
    {
        return g2ml_updateRefusal($codePrefix . '-not-canonical', 'The ' . $what . ' cannot be written back as JSON.'); // Refused.
    }

    if ($canonical !== $bytes) // Written some other way, or a field name repeated.
    {
        return g2ml_updateRefusal($codePrefix . '-not-canonical', 'The ' . $what . ' is not in the exact JSON form releases use (repeated field names, spacing or escaping differ).'); // Refused.
    }

    return g2ml_updateResult(true, '', 'The ' . $what . ' is well-formed JSON.', ['document' => $document]); // Passed.
}

// ============================================================================
// 📁 File paths
// ============================================================================

/**
 * Read the text of the shared list of protected paths. The format is written at
 * the top of protected_paths.txt.
 *
 * @param  string $text  The file's contents.
 * @return array<string, array<int, string>>|null  The patterns under 'exclude',
 *         'include' and 'release-only', or null when the text holds something
 *         unexpected or any of the three lists is empty.
 */
function g2ml_updateParseProtectedList(string $text): ?array
{
    $lists   = ['exclude' => [], 'include' => [], 'release-only' => []]; // The three sections.
    $section = ''; // The section the current line is under.

    foreach (explode("\n", $text) as $line) // Each line.
    {
        $line = rtrim($line, "\r"); // Drop a Windows line ending.

        if ($line === '' || str_starts_with($line, '#')) // Empty, or a comment.
        {
            continue; // Nothing to read.
        }

        if ($line === '[exclude]' || $line === '[include]' || $line === '[release-only]') // A heading.
        {
            $section = substr($line, 1, -1); // Its name.
            continue; // On to its patterns.
        }

        // No pattern may hold a quote, a space or "~" (the delimiter used here),
        // and none may sit above the first heading.
        if ($section === '' || preg_match('/[\'"~ \t]/', $line) === 1)
        {
            return null; // The list is broken.
        }

        // preg_match answers false for a pattern that does not compile; "@" keeps its warning quiet.
        // 📖 https://www.php.net/manual/en/function.preg-match.php
        if (@preg_match('~' . $line . '~i', '') === false)
        {
            return null; // Not a regular expression.
        }

        $lists[$section][] = $line; // Keep it.
    }

    if ($lists['exclude'] === [] || $lists['include'] === [] || $lists['release-only'] === []) // Cut short, or emptied.
    {
        return null; // An empty list would protect nothing.
    }

    return $lists; // The patterns.
}

/**
 * The shared list shipped beside this file, read once per request.
 *
 * @return array<string, array<int, string>>|null  As g2ml_updateParseProtectedList().
 */
function g2ml_updateProtectedLists(): ?array
{
    static $lists = false; // false until the file has been read.

    if ($lists === false) // First call.
    {
        $path  = __DIR__ . DIRECTORY_SEPARATOR . 'protected_paths.txt'; // The shared list.
        $lists = null; // Unreadable unless shown otherwise.

        if (is_file($path) && is_readable($path)) // It is there.
        {
            $lists = g2ml_updateParseProtectedList((string) file_get_contents($path)); // Read it.
        }
    }

    return $lists; // The patterns, or null.
}

/**
 * One section of the shared list; empty when the list cannot be read (callers
 * that protect something must use g2ml_updateIsProtectedPath(), which then
 * protects everything).
 *
 * @param  string $section  'exclude', 'include' or 'release-only'.
 * @return array<int, string>  Regular expressions, without delimiters.
 */
function g2ml_updateProtectedSection(string $section): array
{
    $lists = g2ml_updateProtectedLists(); // The whole list.

    if ($lists === null || !isset($lists[$section])) // Unreadable, or no such section.
    {
        return []; // Nothing.
    }

    return $lists[$section]; // Its patterns.
}

/** @return array<int, string>  The upload's "never upload, never remove" patterns. */
function g2ml_updateUploadExcludePatterns(): array
{
    return g2ml_updateProtectedSection('exclude'); // From the shared list.
}

/** @return array<int, string>  Paths only the updater owns, also never in a release. */
function g2ml_updateExtraProtectedPatterns(): array
{
    return g2ml_updateProtectedSection('release-only'); // From the shared list.
}

/** @return array<int, string>  Exceptions: files the repository owns although a pattern covers their folder. */
function g2ml_updateProtectedExceptions(): array
{
    return g2ml_updateProtectedSection('include'); // From the shared list.
}

/**
 * Whether one name, taken either as a file or as a folder, matches a protected
 * pattern that no exception lifts.
 *
 * An exception (for example ".well-known/security.txt") only lifts the
 * protection that comes from its own part of the path. So
 * "_auth_keys/.well-known/security.txt" is still protected by "_auth_keys/".
 *
 * @param  string $name      A path without a "/" at the end.
 * @param  bool   $asFolder  Whether to test it as a folder (with "/" added).
 * @return bool
 */
function g2ml_updateNameIsProtected(string $name, bool $asFolder): bool
{
    $suffix = ''; // A file's path ends as it is.

    if ($asFolder) // A folder's path ends in "/".
    {
        $suffix = '/'; // As the upload writes it.
    }

    $exceptedPart = null; // The end of the name an exception matched, when one did.

    foreach (g2ml_updateProtectedExceptions() as $pattern) // The allowed exceptions.
    {
        $found = []; // Filled by preg_match with where the match starts.

        if (preg_match('~' . $pattern . '~i', $name, $found, PREG_OFFSET_CAPTURE) === 1) // It ends in an excepted name.
        {
            $exceptedPart = ltrim(substr($name, (int) $found[0][1]), '/') . $suffix; // That part, without a leading "/".
            break; // One exception is enough.
        }
    }

    foreach (array_merge(g2ml_updateUploadExcludePatterns(), g2ml_updateExtraProtectedPatterns()) as $pattern) // Every protected pattern.
    {
        if (preg_match('~' . $pattern . '~i', $name . $suffix) !== 1) // It does not match.
        {
            continue; // Look at the next pattern.
        }

        if ($exceptedPart !== null && preg_match('~' . $pattern . '~i', $exceptedPart) === 1) // Only because of the excepted part.
        {
            continue; // Lifted by the exception.
        }

        return true; // Protected.
    }

    return false; // Not protected.
}

/**
 * Whether a path belongs to the server and must never come from a release.
 * Capital letters are ignored, so "_Auth_Keys/" counts as "_auth_keys/".
 *
 * Every leading part of the path ("a", "a/b", "a/b/c") is tested BOTH as a file
 * and as a folder. So a protected folder's name used for a file ("_auth_keys"),
 * and a protected file's name used as a folder (".installed/x"), are refused
 * too (#384 U2 review). When the shared list cannot be read, every path counts
 * as protected.
 *
 * @param  string $path  Relative to the copy's top folder (web/).
 * @return bool
 */
function g2ml_updateIsProtectedPath(string $path): bool
{
    if (g2ml_updateProtectedLists() === null) // No list to judge by.
    {
        return true; // Refuse.
    }

    $soFar = []; // The parts gathered so far.

    foreach (explode('/', $path) as $segment) // Each part of the path.
    {
        $soFar[] = $segment; // One part longer.
        $name    = implode('/', $soFar); // The leading part.

        if (g2ml_updateNameIsProtected($name, false) || g2ml_updateNameIsProtected($name, true)) // As a file or a folder.
        {
            return true; // Protected.
        }
    }

    return false; // Not protected.
}

/**
 * Check one file path from a manifest.
 *
 * A path is relative to the copy's top folder (web/ in the repository), uses
 * "/" between folders, and is made only of letters, digits and . _ @ + - (all
 * the names in the repository today fit).
 *
 * @param  string $path
 * @return string  '' when the path is fine, otherwise a reason:
 *                 'path-empty', 'path-too-long', 'path-backslash',
 *                 'path-absolute', 'path-empty-segment', 'path-parent',
 *                 'path-dot', 'path-characters', 'path-too-deep' or
 *                 'path-protected'.
 */
function g2ml_updateCheckPath(string $path): string
{
    if ($path === '') // Nothing.
    {
        return 'path-empty'; // Refused.
    }

    if (strlen($path) > G2ML_UPDATE_MAX_PATH_LENGTH) // Too long.
    {
        return 'path-too-long'; // Refused.
    }

    if (str_contains($path, '\\')) // A Windows-style separator could hide a "..".
    {
        return 'path-backslash'; // Refused.
    }

    if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:/', $path) === 1) // Starts at the top of a disk.
    {
        return 'path-absolute'; // Refused.
    }

    $segments = explode('/', $path); // The folder names and the file name.

    foreach ($segments as $segment) // Each part in turn.
    {
        if ($segment === '') // "//", or a "/" at the end.
        {
            return 'path-empty-segment'; // Refused.
        }

        if ($segment === '..') // Climbs out of the folder.
        {
            return 'path-parent'; // Refused.
        }

        if (trim($segment, '.') === '') // ".", "...", and other names of dots only.
        {
            return 'path-dot'; // Refused.
        }

        if (preg_match('/^[A-Za-z0-9._@+-]+$/D', $segment) !== 1) // Some other character (spaces, control characters, non-ASCII).
        {
            return 'path-characters'; // Refused.
        }
    }

    if (count($segments) > G2ML_UPDATE_MAX_PATH_DEPTH) // Too many folders deep.
    {
        return 'path-too-deep'; // Refused.
    }

    if (g2ml_updateIsProtectedPath($path)) // One of the server's own files.
    {
        return 'path-protected'; // Refused.
    }

    return ''; // Fine.
}

// ============================================================================
// 🏷️ Does an unpacked version.php say what was signed?
// ============================================================================

/**
 * Read the version and build number from the TEXT of a version.php, without
 * running it.
 *
 * Each constant must be defined exactly once, on its own line, written the way
 * version.php writes it. Anything else gives no answer, so the caller refuses.
 *
 * @param  string $source  The file's contents.
 * @return array{version: string, build: int}|null
 */
function g2ml_updateReadVersionSource(string $source): ?array
{
    $patterns = [ // Each constant and the one form of its line.
        'G2ML_VERSION' => '/^[ \t]*define\(\'G2ML_VERSION\', \'([0-9a-z.\-]+)\'\);/m',
        'G2ML_BUILD'   => '/^[ \t]*define\(\'G2ML_BUILD\', ([1-9][0-9]{0,5})\);/m',
    ];
    $values = []; // What each line holds.

    foreach ($patterns as $name => $linePattern) // Both constants.
    {
        $anyDefine = preg_match_all('/define\s*\(\s*[\'"]' . $name . '[\'"]|const\s+' . $name . '\b/i', $source); // Every way of defining it.
        $found     = []; // Filled by preg_match_all.
        $lines     = preg_match_all($linePattern, $source, $found); // Lines in the one form.

        if ($anyDefine !== 1 || $lines !== 1) // Missing, repeated, or written another way.
        {
            return null; // No answer.
        }

        $values[$name] = $found[1][0]; // The value.
    }

    if (!g2ml_versionIsValid($values['G2ML_VERSION'])) // Not a version number.
    {
        return null; // No answer.
    }

    return ['version' => $values['G2ML_VERSION'], 'build' => (int) $values['G2ML_BUILD']]; // Both.
}

/**
 * Check that a release's version.php matches the signed version and build
 * number (#384). The build script uses it, and so must the unpacking step (U6).
 *
 * @param  string $source   The unpacked file's contents.
 * @param  string $version  The signed manifest's version.
 * @param  int    $build    The signed manifest's build.
 * @return array  A result.
 */
function g2ml_updateCheckVersionSource(string $source, string $version, int $build): array
{
    $read = g2ml_updateReadVersionSource($source); // What the code itself says.

    if ($read === null) // Cannot tell.
    {
        return g2ml_updateRefusal('version-file-unreadable', 'version.php does not define the version and build number exactly once each.'); // Refused.
    }

    if ($read['version'] !== $version || $read['build'] !== $build) // The code is something else.
    {
        return g2ml_updateRefusal('version-file-mismatch', 'version.php says ' . $read['version'] . ' build ' . $read['build'] . ', not ' . $version . ' build ' . $build . '.'); // Refused.
    }

    return g2ml_updateResult(true, '', 'version.php matches.'); // Passed.
}

// ============================================================================
// 📋 The release manifest
// ============================================================================

/**
 * The fields of a release manifest, in the order the release scripts write
 * them.
 *
 * @return array<int, string>
 */
function g2ml_updateManifestFields(): array
{
    return [
        'schema',             // The manifest format: 1.
        'product',            // 'go2mylink'.
        'version',            // For example '1.2.0' or '1.2.0-beta.3'.
        'build',              // The build number, a whole number from 1 to 999999 (D-139).
        'channel',            // 'alpha', 'beta', 'rc' or 'stable'; must match the version.
        'commit',             // The Git commit, 40 hexadecimal characters.
        'created',            // When it was made, 'YYYY-MM-DDTHH:MM:SSZ'.
        'minimumFromVersion', // The oldest version that can upgrade straight to this one.
        'minimumPhp',         // For example '8.4' or '8.4.1'.
        'extensions',         // PHP extensions it needs, lower case.
        'archive',            // ['name', 'size', 'sha256'] of the zip file.
        'files',              // Every file: ['path', 'sha256', 'size', 'mode'].
        'stepsSha256',        // SHA-256 of web/_sql/steps.json (piece W2).
        'keyIds',             // The keys that sign it.
    ];
}

/**
 * The name a release's archive must have: the product, the version and the
 * build number, so the build number is the same in the file name as everywhere
 * else (D-139). For example 'go2mylink-1.2.0-beta.3-build74.zip'.
 *
 * @param  string $version  Already checked to be a valid version number.
 * @param  int    $build    Already checked to be a valid build number.
 * @return string
 */
function g2ml_updateArchiveName(string $version, int $build): string
{
    return G2ML_UPDATE_PRODUCT . '-' . $version . '-build' . $build . '.zip'; // The one allowed name.
}

/**
 * Check a list of key IDs from a signed file: one to four, each 16
 * hexadecimal characters, none repeated.
 *
 * @param  mixed $value
 * @return bool
 */
function g2ml_updateKeyIdListIsValid(mixed $value): bool
{
    if (!is_array($value) || !array_is_list($value) || count($value) < 1 || count($value) > G2ML_UPDATE_MAX_SIGNATURES) // Not a list of one to four.
    {
        return false; // Refused.
    }

    foreach ($value as $keyId) // Each ID.
    {
        if (!g2ml_updateIsHex($keyId, 16)) // Wrong form.
        {
            return false; // Refused.
        }
    }

    return (count(array_unique($value)) === count($value)); // None repeated.
}

/**
 * Check the list of files in a manifest.
 *
 * @param  mixed $files
 * @return string  '' when fine, otherwise a plain-English problem.
 */
function g2ml_updateCheckManifestFiles(mixed $files): string
{
    if (!is_array($files) || !array_is_list($files) || count($files) === 0) // Not a list, or empty.
    {
        return 'The file list is not a non-empty list.'; // Refused.
    }

    if (count($files) > G2ML_UPDATE_MAX_FILES) // Too many.
    {
        return 'The file list has more than ' . G2ML_UPDATE_MAX_FILES . ' files.'; // Refused.
    }

    $previous   = null; // The path before this one, for the order check.
    $lowerPaths = []; // Every path in lower case, to catch names differing only in capitals.
    $totalBytes = 0; // The size of all the files so far.

    foreach ($files as $position => $file) // Each file in turn.
    {
        $label = 'File ' . ($position + 1); // How the file is named in a message.

        if (!is_array($file) || !g2ml_updateHasExactKeys($file, ['path', 'sha256', 'size', 'mode'])) // Wrong fields.
        {
            return $label . ' does not have exactly the fields path, sha256, size and mode.'; // Refused.
        }

        if (!is_string($file['path'])) // The path must be text.
        {
            return $label . ' has a path that is not text.'; // Refused.
        }

        $pathProblem = g2ml_updateCheckPath($file['path']); // Check the path itself.

        if ($pathProblem !== '') // Something wrong with it.
        {
            return $label . ' has a path that is refused (' . $pathProblem . ').'; // Refused.
        }

        if ($previous !== null && strcmp($previous, $file['path']) >= 0) // Out of order, or the same path twice.
        {
            return $label . ' is out of order or repeats a path (paths must be sorted, each once).'; // Refused.
        }

        $lower = strtolower($file['path']); // The path in lower case.

        if (isset($lowerPaths[$lower])) // Another path differs only in capitals.
        {
            return $label . ' differs from another path only in capital letters.'; // Refused.
        }

        if (!g2ml_updateIsHex($file['sha256'], 64)) // Not a SHA-256 fingerprint.
        {
            return $label . ' has a sha256 that is not 64 lower-case hexadecimal characters.'; // Refused.
        }

        if (!is_int($file['size']) || $file['size'] < 0 || $file['size'] > G2ML_UPDATE_MAX_FILE_BYTES) // Not a sensible size.
        {
            return $label . ' has a size that is not a whole number from 0 to ' . G2ML_UPDATE_MAX_FILE_BYTES . '.'; // Refused.
        }

        if ($file['mode'] !== '0644' && $file['mode'] !== '0755') // Only ordinary permissions.
        {
            return $label . ' has a mode other than "0644" or "0755".'; // Refused.
        }

        $totalBytes += $file['size']; // Add it up (4,000 files of 50 MB fit easily in PHP's whole numbers).

        if ($totalBytes > G2ML_UPDATE_MAX_UNPACKED_BYTES) // Together they are too large (#384 U2 review).
        {
            return 'The files together are larger than ' . G2ML_UPDATE_MAX_UNPACKED_BYTES . ' bytes.'; // Refused.
        }

        $lowerPaths[$lower] = true; // Remember the path.
        $previous           = $file['path']; // For the next order check.
    }

    // A name cannot be both a file and a folder: "a/b" as a file beside "a/b/c".
    foreach (array_keys($lowerPaths) as $lower) // Each path.
    {
        $folder = dirname((string) $lower); // The folder holding it.

        while ($folder !== '.' && $folder !== '') // Up to the top.
        {
            if (isset($lowerPaths[$folder])) // A file has that folder's name.
            {
                return 'The path "' . $folder . '" is used both as a file and as a folder.'; // Refused.
            }

            $folder = dirname($folder); // One folder up.
        }
    }

    return ''; // Fine.
}

/**
 * Read and check a release manifest. Call this only on bytes whose signature
 * has already been checked (g2ml_updateVerifyRelease() does both in order).
 *
 * @param  string $bytes  The exact bytes of release-manifest.json.
 * @return array  A result. When ok, data['manifest'] is the checked manifest.
 */
function g2ml_updateParseManifest(string $bytes): array
{
    $decoded = g2ml_updateDecodeStrictJson($bytes, G2ML_UPDATE_MANIFEST_MAX_BYTES, 'manifest'); // Exact JSON form.

    if (!$decoded['ok']) // Not readable.
    {
        return $decoded; // Refused.
    }

    $manifest = $decoded['data']['document']; // The fields.

    if (!g2ml_updateHasExactKeys($manifest, g2ml_updateManifestFields())) // Missing or extra fields.
    {
        return g2ml_updateRefusal('manifest-fields', 'The manifest does not have exactly the fields ' . implode(', ', g2ml_updateManifestFields()) . '.'); // Refused.
    }

    if ($manifest['schema'] !== 1) // A format this code does not know.
    {
        return g2ml_updateRefusal('manifest-schema', 'The manifest is in a format this version does not understand (schema is not 1).'); // Refused.
    }

    if (!is_string($manifest['product']) || preg_match('/^[a-z0-9-]{1,40}$/D', $manifest['product']) !== 1) // Not a product name.
    {
        return g2ml_updateRefusal('manifest-product', 'The manifest\'s product is not a short lower-case name.'); // Refused.
    }

    if (!is_string($manifest['version']) || !g2ml_versionIsValid($manifest['version'])) // Not a version number.
    {
        return g2ml_updateRefusal('manifest-version', 'The manifest\'s version is not a valid version number.'); // Refused.
    }

    if (!g2ml_buildIsValid($manifest['build'])) // Not a JSON whole number from 1 to 999999 (text and decimals are refused, never converted).
    {
        return g2ml_updateRefusal('manifest-build', 'The manifest\'s build is not a whole number from 1 to 999999.'); // Refused.
    }

    if (!is_string($manifest['channel']) || $manifest['channel'] !== g2ml_versionChannel($manifest['version'])) // The channel disagrees with the version.
    {
        return g2ml_updateRefusal('manifest-channel', 'The manifest\'s channel does not match its version (for example a beta version marked stable).'); // Refused.
    }

    if (!g2ml_updateIsHex($manifest['commit'], 40)) // Not a Git commit.
    {
        return g2ml_updateRefusal('manifest-commit', 'The manifest\'s commit is not 40 lower-case hexadecimal characters.'); // Refused.
    }

    if (g2ml_updateParseTime($manifest['created']) === null) // Not a time.
    {
        return g2ml_updateRefusal('manifest-created', 'The manifest\'s created time is not YYYY-MM-DDTHH:MM:SSZ.'); // Refused.
    }

    $fromOrder = null; // How the lowest from-version sorts against the release, once known.

    if (is_string($manifest['minimumFromVersion'])) // Text, so it can be compared.
    {
        $fromOrder = g2ml_versionCompare($manifest['minimumFromVersion'], $manifest['version']); // -1, 0, 1, or null when invalid.
    }

    if ($fromOrder === null || $fromOrder > 0) // Invalid, or newer than the release itself.
    {
        // The same version is allowed: a rebuild may need the copy to be on an
        // earlier build of that same version already.
        return g2ml_updateRefusal('manifest-from-version', 'The manifest\'s minimumFromVersion is not a valid version that is the same as or older than the release.'); // Refused.
    }

    if (!is_string($manifest['minimumPhp']) || preg_match('/^(0|[1-9][0-9]?)\.(0|[1-9][0-9]?)(\.(0|[1-9][0-9]?))?$/D', $manifest['minimumPhp']) !== 1) // Not a PHP version.
    {
        return g2ml_updateRefusal('manifest-php', 'The manifest\'s minimumPhp is not a PHP version such as 8.4 or 8.4.1.'); // Refused.
    }

    $extensions = $manifest['extensions']; // The extensions it needs.

    if (!is_array($extensions) || !array_is_list($extensions) || count($extensions) > G2ML_UPDATE_MAX_EXTENSIONS) // Not a short list.
    {
        return g2ml_updateRefusal('manifest-extensions', 'The manifest\'s extensions are not a list of up to ' . G2ML_UPDATE_MAX_EXTENSIONS . ' names.'); // Refused.
    }

    foreach ($extensions as $extension) // Each name.
    {
        if (!is_string($extension) || preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $extension) !== 1) // Not an extension name.
        {
            return g2ml_updateRefusal('manifest-extensions', 'The manifest names an extension that is not a short lower-case name.'); // Refused.
        }
    }

    if (count(array_unique($extensions)) !== count($extensions)) // A name repeated (checked after the types, so every item is text).
    {
        return g2ml_updateRefusal('manifest-extensions', 'The manifest names the same extension twice.'); // Refused.
    }

    $archive = $manifest['archive']; // The zip file's details.

    if (!is_array($archive) || !g2ml_updateHasExactKeys($archive, ['name', 'size', 'sha256'])) // Wrong fields.
    {
        return g2ml_updateRefusal('manifest-archive', 'The manifest\'s archive does not have exactly the fields name, size and sha256.'); // Refused.
    }

    if ($archive['name'] !== g2ml_updateArchiveName($manifest['version'], $manifest['build'])) // Not the expected name.
    {
        return g2ml_updateRefusal('manifest-archive', 'The manifest\'s archive name is not ' . G2ML_UPDATE_PRODUCT . '-<version>-build<build>.zip.'); // Refused.
    }

    if (!is_int($archive['size']) || $archive['size'] < 1 || $archive['size'] > G2ML_UPDATE_MAX_ARCHIVE_BYTES) // Not a sensible size.
    {
        return g2ml_updateRefusal('manifest-archive', 'The manifest\'s archive size is not a whole number from 1 to ' . G2ML_UPDATE_MAX_ARCHIVE_BYTES . '.'); // Refused.
    }

    if (!g2ml_updateIsHex($archive['sha256'], 64)) // Not a SHA-256 fingerprint.
    {
        return g2ml_updateRefusal('manifest-archive', 'The manifest\'s archive sha256 is not 64 lower-case hexadecimal characters.'); // Refused.
    }

    $fileProblem = g2ml_updateCheckManifestFiles($manifest['files']); // Every file.

    if ($fileProblem !== '') // Something wrong.
    {
        return g2ml_updateRefusal('manifest-files', $fileProblem); // Refused.
    }

    if (!g2ml_updateIsHex($manifest['stepsSha256'], 64)) // Not a SHA-256 fingerprint.
    {
        return g2ml_updateRefusal('manifest-steps', 'The manifest\'s stepsSha256 is not 64 lower-case hexadecimal characters.'); // Refused.
    }

    if (!g2ml_updateKeyIdListIsValid($manifest['keyIds'])) // Not a list of key IDs.
    {
        return g2ml_updateRefusal('manifest-key-ids', 'The manifest\'s keyIds is not a list of one to ' . G2ML_UPDATE_MAX_SIGNATURES . ' different key IDs.'); // Refused.
    }

    return g2ml_updateResult(true, '', 'The manifest is valid.', ['manifest' => $manifest]); // Passed.
}

// ============================================================================
// 📡 The channel list (channels.json)
// ============================================================================

/**
 * Read and check a channel list. Call this only on bytes whose signature has
 * already been checked (g2ml_updateVerifyChannelIndex() does both in order).
 *
 * The list has exactly these fields: schema (1), product, created, keyIds and
 * channels. channels has exactly the four keys alpha, beta, rc and stable;
 * each is null (no release yet) or {"version": ..., "build": ..., "released": ...};
 * the version must belong to that channel and the build must be a whole number
 * of 1 or more. The build is signed here too, so an old list sent again cannot
 * make an old release look newer.
 *
 * @param  string $bytes  The exact bytes of channels.json.
 * @return array  A result. When ok, data['index'] is the checked list.
 */
function g2ml_updateParseChannelIndex(string $bytes): array
{
    $decoded = g2ml_updateDecodeStrictJson($bytes, G2ML_UPDATE_INDEX_MAX_BYTES, 'channel list'); // Exact JSON form.

    if (!$decoded['ok']) // Not readable.
    {
        return $decoded; // Refused.
    }

    $index = $decoded['data']['document']; // The fields.

    if (!g2ml_updateHasExactKeys($index, ['schema', 'product', 'created', 'keyIds', 'channels'])) // Missing or extra fields.
    {
        return g2ml_updateRefusal('index-fields', 'The channel list does not have exactly the fields schema, product, created, keyIds and channels.'); // Refused.
    }

    if ($index['schema'] !== 1) // A format this code does not know.
    {
        return g2ml_updateRefusal('index-schema', 'The channel list is in a format this version does not understand (schema is not 1).'); // Refused.
    }

    if (!is_string($index['product']) || preg_match('/^[a-z0-9-]{1,40}$/D', $index['product']) !== 1) // Not a product name.
    {
        return g2ml_updateRefusal('index-product', 'The channel list\'s product is not a short lower-case name.'); // Refused.
    }

    if (g2ml_updateParseTime($index['created']) === null) // Not a time.
    {
        return g2ml_updateRefusal('index-created', 'The channel list\'s created time is not YYYY-MM-DDTHH:MM:SSZ.'); // Refused.
    }

    if (!g2ml_updateKeyIdListIsValid($index['keyIds'])) // Not a list of key IDs.
    {
        return g2ml_updateRefusal('index-key-ids', 'The channel list\'s keyIds is not a list of one to ' . G2ML_UPDATE_MAX_SIGNATURES . ' different key IDs.'); // Refused.
    }

    $channels = $index['channels']; // The newest release in each channel.

    if (!is_array($channels) || !g2ml_updateHasExactKeys($channels, g2ml_releaseChannels())) // Not the four channels.
    {
        return g2ml_updateRefusal('index-channels', 'The channel list does not have exactly the channels alpha, beta, rc and stable.'); // Refused.
    }

    foreach ($channels as $channel => $entry) // Each channel.
    {
        if ($entry === null) // No release in that channel yet.
        {
            continue; // Allowed.
        }

        if (!is_array($entry) || !g2ml_updateHasExactKeys($entry, ['version', 'build', 'released'])) // Wrong fields.
        {
            return g2ml_updateRefusal('index-channels', 'The "' . $channel . '" entry does not have exactly the fields version, build and released.'); // Refused.
        }

        if (!is_string($entry['version']) || g2ml_versionChannel($entry['version']) !== $channel) // Not a version of that channel.
        {
            return g2ml_updateRefusal('index-channels', 'The "' . $channel . '" entry does not hold a valid version of that channel.'); // Refused.
        }

        if (!g2ml_buildIsValid($entry['build'])) // Not a JSON whole number from 1 to 999999.
        {
            return g2ml_updateRefusal('index-channels', 'The "' . $channel . '" entry\'s build is not a whole number from 1 to 999999.'); // Refused.
        }

        if (g2ml_updateParseTime($entry['released']) === null) // Not a time.
        {
            return g2ml_updateRefusal('index-channels', 'The "' . $channel . '" entry\'s released time is not YYYY-MM-DDTHH:MM:SSZ.'); // Refused.
        }
    }

    return g2ml_updateResult(true, '', 'The channel list is valid.', ['index' => $index]); // Passed.
}

// ============================================================================
// 🧭 Facts about this copy
// ============================================================================

/**
 * Check that a description of a copy has every fact the checks below need,
 * each of the right type.
 *
 * The facts are:
 *   'currentVersion' string   the version the copy runs (G2ML_VERSION);
 *   'currentBuild'   int      the build number the copy runs (G2ML_BUILD);
 *   'copyChannel'    string   from g2ml_copyChannel();
 *   'phpVersionId'   int      PHP_VERSION_ID, for example 80412;
 *   'extensions'     array    loaded PHP extensions, lower case;
 *   'sodium'         bool     whether sodium can check signatures;
 *   'keys'           array|null  the list from update_keys.php (null when
 *                             the file could not be read);
 *   'now'            int      the time to judge key dates at.
 *
 * @param  array $context
 * @return bool
 */
function g2ml_updateContextIsValid(array $context): bool
{
    // Each fact and the check its value must pass.
    $types = [
        'currentVersion' => 'is_string', // Text.
        'currentBuild'   => 'is_int',    // A whole number (its range is checked with the release).
        'copyChannel'    => 'is_string', // Text.
        'phpVersionId'   => 'is_int',    // A whole number.
        'extensions'     => 'is_array',  // A list.
        'sodium'         => 'is_bool',   // True or false.
        'now'            => 'is_int',    // A whole number.
    ];

    if (!g2ml_updateHasExactKeys($context, array_merge(array_keys($types), ['keys']))) // Missing or extra facts.
    {
        return false; // Refused.
    }

    foreach ($types as $key => $check) // Each fact.
    {
        if (!$check($context[$key])) // The wrong type.
        {
            return false; // Refused.
        }
    }

    foreach ($context['extensions'] as $extension) // Each extension name.
    {
        if (!is_string($extension)) // Must be text.
        {
            return false; // Refused.
        }
    }

    return (is_array($context['keys']) || $context['keys'] === null); // The key list, or null.
}

/**
 * The facts about the copy that is running now. Reads the key file and asks PHP
 * about itself; contacts nothing.
 *
 * @return array  As described at g2ml_updateContextIsValid().
 */
function g2ml_updateContextForThisCopy(): array
{
    // get_loaded_extensions() gives names such as "Core" and "sodium".
    // 📖 https://www.php.net/manual/en/function.get-loaded-extensions.php
    $extensions = array_map('strtolower', get_loaded_extensions()); // Every loaded extension, lower case.

    return [
        'currentVersion' => g2ml_currentVersion(),          // From version.php.
        'currentBuild'   => g2ml_currentBuild(),            // From version.php.
        'copyChannel'    => g2ml_currentCopyChannel(),      // From environment.php.
        'phpVersionId'   => PHP_VERSION_ID,                 // For example 80412.
        'extensions'     => $extensions,                    // As above.
        'sodium'         => g2ml_updateSodiumAvailable(),   // Can signatures be checked?
        'keys'           => g2ml_updateTrustedKeys(),       // From update_keys.php.
        'now'            => time(),                         // The time now.
    ];
}

/**
 * Turn a PHP version written as '8.4' or '8.4.1' into the PHP_VERSION_ID form
 * (80400, 80401).
 *
 * @param  string $version  Already checked to be in one of those forms.
 * @return int
 */
function g2ml_updatePhpVersionId(string $version): int
{
    $parts = array_map('intval', explode('.', $version)); // The numbers.
    $patch = 0; // No third number means .0.

    if (isset($parts[2])) // A third number is given.
    {
        $patch = $parts[2]; // Use it.
    }

    return ($parts[0] * 10000) + ($parts[1] * 100) + $patch; // The same sum PHP uses.
}

// ============================================================================
// ✅ May this copy install this release?
// ============================================================================

/**
 * The plain-English words for a reason g2ml_releaseMayBeOffered() gives.
 *
 * @param  string $reason          The reason code.
 * @param  array  $manifest        The release's checked manifest.
 * @param  array  $context         The facts about the copy.
 * @return string
 */
function g2ml_updateOfferRefusalWords(string $reason, array $manifest, array $context): string
{
    $release = $manifest['version'] . ' build ' . $manifest['build']; // How the release is named.
    $copy    = $context['currentVersion'] . ' build ' . $context['currentBuild']; // How the copy's own code is named.

    switch ($reason) // Each reason.
    {
        case 'copy-channel-unknown': // A copy nothing identifies.
            return 'This copy does not know whether it is the live site or a test copy (no .g2ml-channel file), so it installs nothing.'; // The words.

        case 'current-version-invalid': // The copy's own version is broken.
            return 'This copy\'s own version (' . $context['currentVersion'] . ') is not a valid version number.'; // The words.

        case 'current-build-invalid': // The copy's own build number is broken.
            return 'This copy\'s own build number (' . $context['currentBuild'] . ') is not a whole number from 1 to 999999.'; // The words.

        case 'wrong-channel': // A channel this copy does not take.
            return 'The release is a "' . $manifest['channel'] . '" release, which the "' . $context['copyChannel'] . '" copy does not take.'; // The words.

        case 'already-installed': // Exactly what the copy runs.
            return 'This copy already runs ' . $release . '.'; // The words.

        case 'build-not-newer': // The same or a lower build.
            return 'The release (' . $release . ') does not have a higher build number than this copy (' . $copy . '). An older release is never installed.'; // The words.

        case 'older-version': // A later build of an older version.
            return 'The release (' . $release . ') would take this copy (' . $copy . ') back to an older version, which is never done.'; // The words.

        default: // Anything else (the release's own values were checked when the manifest was read).
            return 'The release (' . $release . ') may not be installed on this copy (' . $reason . ').'; // The words.
    }
}

/**
 * Check a manifest that has already passed its signature and format checks
 * against the copy that would install it.
 *
 * @param  array  $manifest         From g2ml_updateParseManifest().
 * @param  array  $context          As described at g2ml_updateContextIsValid().
 * @param  string $expectedVersion  The version the update source said it was
 *                                  offering, or '' when none was said. A
 *                                  different version in the signed manifest
 *                                  refuses the release.
 * @param  mixed  $expectedBuild    The build number the update source said it
 *                                  was offering, or null when none was said. A
 *                                  different build in the signed manifest, or a
 *                                  value that is not a build number, refuses
 *                                  the release.
 * @return array  A result.
 */
function g2ml_updateCheckRelease(array $manifest, array $context, string $expectedVersion = '', mixed $expectedBuild = null): array
{
    if ($manifest['product'] !== G2ML_UPDATE_PRODUCT) // Another product's release.
    {
        return g2ml_updateRefusal('wrong-product', 'The release is for another product ("' . $manifest['product'] . '").'); // Refused.
    }

    if ($expectedVersion !== '' && $expectedVersion !== $manifest['version']) // Not what the source offered.
    {
        return g2ml_updateRefusal('version-mismatch', 'The update source offered ' . $expectedVersion . ' but the signed manifest is for ' . $manifest['version'] . '.'); // Refused.
    }

    if ($expectedBuild !== null && $expectedBuild !== $manifest['build']) // Not the build the source offered (or not a whole number at all).
    {
        return g2ml_updateRefusal('build-mismatch', 'The update source offered a different build from the one in the signed manifest (build ' . $manifest['build'] . ').'); // Refused.
    }

    // Channel, build and version together, by the one shared rule (version.php).
    $offer = g2ml_releaseMayBeOffered($context['copyChannel'], $manifest['version'], $manifest['build'], $context['currentVersion'], $context['currentBuild']); // '' or a reason.

    if ($offer !== '') // Not to be offered.
    {
        return g2ml_updateRefusal($offer, g2ml_updateOfferRefusalWords($offer, $manifest, $context)); // Refused, with the shared reason code.
    }

    if (g2ml_versionCompare($context['currentVersion'], $manifest['minimumFromVersion']) < 0) // Too far behind to jump straight there.
    {
        return g2ml_updateRefusal('too-old-to-upgrade', 'This copy (' . $context['currentVersion'] . ') must first reach ' . $manifest['minimumFromVersion'] . ' before it can install ' . $manifest['version'] . '.'); // Refused.
    }

    if ($context['phpVersionId'] < g2ml_updatePhpVersionId($manifest['minimumPhp'])) // PHP too old.
    {
        return g2ml_updateRefusal('php-too-old', 'The release needs PHP ' . $manifest['minimumPhp'] . ' or newer.'); // Refused.
    }

    $loaded  = array_map('strtolower', $context['extensions']); // This copy's extensions, lower case.
    $missing = array_values(array_diff($manifest['extensions'], $loaded)); // Needed but not loaded.

    if (count($missing) > 0) // Something is missing.
    {
        return g2ml_updateRefusal('extension-missing', 'The release needs these PHP extensions, which this server lacks: ' . implode(', ', $missing) . '.'); // Refused.
    }

    return g2ml_updateResult(true, '', 'This copy may install ' . $manifest['version'] . ' build ' . $manifest['build'] . '.'); // Passed.
}

/**
 * The whole check of a release, in a safe order: sodium, sizes, signatures
 * (before anything is read as JSON), the manifest's format, the keys it names,
 * then whether this copy may install it.
 *
 * @param  string $manifestBytes    The exact bytes of release-manifest.json.
 * @param  string $signatureText    The bytes of release-manifest.json.sig.
 * @param  array  $context          As described at g2ml_updateContextIsValid().
 * @param  string $expectedVersion  The version the update source offered, or ''.
 * @param  mixed  $expectedBuild    The build the update source offered, or null.
 * @return array  A result. When ok, data['manifest'] is the manifest and
 *                data['keyIds'] the keys whose signatures matched.
 */
function g2ml_updateVerifyRelease(string $manifestBytes, string $signatureText, array $context, string $expectedVersion = '', mixed $expectedBuild = null): array
{
    if (!g2ml_updateContextIsValid($context)) // The caller gave incomplete facts.
    {
        return g2ml_updateRefusal('context-invalid', 'The facts about this copy are incomplete, so nothing can be checked.'); // Refused.
    }

    if (strlen($manifestBytes) > G2ML_UPDATE_MANIFEST_MAX_BYTES) // Too large to be worth checking.
    {
        return g2ml_updateRefusal('manifest-too-large', 'The manifest is larger than ' . G2ML_UPDATE_MANIFEST_MAX_BYTES . ' bytes.'); // Refused.
    }

    $signatures = g2ml_updateVerifySignatures(G2ML_UPDATE_RELEASE_PREFIX, $manifestBytes, $signatureText, $context['keys'], $context['now'], $context['sodium']); // Genuine?

    if (!$signatures['ok']) // Not genuine, or cannot tell.
    {
        return $signatures; // Refused.
    }

    $parsed = g2ml_updateParseManifest($manifestBytes); // Read the now-trusted bytes.

    if (!$parsed['ok']) // Badly formed (a signed but broken release).
    {
        return $parsed; // Refused.
    }

    $manifest = $parsed['data']['manifest']; // The checked fields.

    if (count(array_intersect($signatures['data']['keyIds'], $manifest['keyIds'])) === 0) // The manifest does not name the key that signed it.
    {
        return g2ml_updateRefusal('key-not-named', 'The manifest does not name the key that signed it.'); // Refused.
    }

    $allowed = g2ml_updateCheckRelease($manifest, $context, $expectedVersion, $expectedBuild); // May this copy take it?

    if (!$allowed['ok']) // No.
    {
        return $allowed; // Refused.
    }

    return g2ml_updateResult(true, '', $allowed['message'], ['manifest' => $manifest, 'keyIds' => $signatures['data']['keyIds']]); // Passed.
}

/**
 * The whole check of a channel list: sodium, size, signatures, format, the
 * keys it names and the product.
 *
 * @param  string $indexBytes     The exact bytes of channels.json.
 * @param  string $signatureText  The bytes of channels.json.sig.
 * @param  array  $context        As described at g2ml_updateContextIsValid().
 * @return array  A result. When ok, data['index'] is the list.
 */
function g2ml_updateVerifyChannelIndex(string $indexBytes, string $signatureText, array $context): array
{
    if (!g2ml_updateContextIsValid($context)) // The caller gave incomplete facts.
    {
        return g2ml_updateRefusal('context-invalid', 'The facts about this copy are incomplete, so nothing can be checked.'); // Refused.
    }

    if (strlen($indexBytes) > G2ML_UPDATE_INDEX_MAX_BYTES) // Too large to be worth checking.
    {
        return g2ml_updateRefusal('index-too-large', 'The channel list is larger than ' . G2ML_UPDATE_INDEX_MAX_BYTES . ' bytes.'); // Refused.
    }

    $signatures = g2ml_updateVerifySignatures(G2ML_UPDATE_CHANNELS_PREFIX, $indexBytes, $signatureText, $context['keys'], $context['now'], $context['sodium']); // Genuine?

    if (!$signatures['ok']) // Not genuine, or cannot tell.
    {
        return $signatures; // Refused.
    }

    $parsed = g2ml_updateParseChannelIndex($indexBytes); // Read the now-trusted bytes.

    if (!$parsed['ok']) // Badly formed.
    {
        return $parsed; // Refused.
    }

    $index = $parsed['data']['index']; // The checked fields.

    if (count(array_intersect($signatures['data']['keyIds'], $index['keyIds'])) === 0) // The list does not name the key that signed it.
    {
        return g2ml_updateRefusal('key-not-named', 'The channel list does not name the key that signed it.'); // Refused.
    }

    if ($index['product'] !== G2ML_UPDATE_PRODUCT) // Another product's list.
    {
        return g2ml_updateRefusal('wrong-product', 'The channel list is for another product ("' . $index['product'] . '").'); // Refused.
    }

    return g2ml_updateResult(true, '', 'The channel list is genuine.', ['index' => $index, 'keyIds' => $signatures['data']['keyIds']]); // Passed.
}
