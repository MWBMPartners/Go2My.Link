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
 * 🧪 Check — release signatures, keys, manifests and channel lists
 *    (#384, piece U2, D-125)
 * ============================================================================
 *
 * Covers web/_functions/update_verify.php and the shipped key file
 * web/_functions/update_keys.php.
 *
 * Every key used here is made inside this test with sodium and thrown away when
 * the run ends. No real key is used or needed, and none is written anywhere.
 *
 * What is checked:
 * - a correctly signed release is accepted, and every kind of refusal happens
 *   with its own reason code: a changed file, an unknown key, a signature for
 *   the other kind of file, no keys, a broken key list, no sodium, revoked,
 *   expired and not-yet-valid keys, badly formed signature files;
 * - changing keys (D-125): a new key arriving in a release signed by the old
 *   one, a release signed by both while copies change over, revoking the old;
 * - strict manifest and channel-list reading: exact JSON form, exact fields,
 *   sizes, fingerprints, and every refused kind of file path;
 * - what a copy refuses even when the signature is good: another product,
 *   a channel it does not follow, a release that is not newer by the shared
 *   rule in version.php (the same build, a lower build, or a higher build of an
 *   older version), too old to upgrade from, PHP too old, an extension missing;
 * - the build number is inside the signed manifest and channel list, must be a
 *   JSON whole number of 1 or more, is part of the archive's name, and cannot
 *   be raised after signing; a rebuild of the same version is accepted;
 * - the protected-path list matches the upload script's EXCLUDES.
 *
 * WHAT THIS CHECK CANNOT DO
 *
 * It does not download, unpack or install anything (later pieces), and it
 * cannot show that the host's PHP has sodium (a checklist row).
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #384 (piece U2)
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/update_verify.php'; // The functions under test.

// A fixed "now" for every key-date check: 1 December 2026, midday UTC.
const G2ML_TEST_UPDATE_NOW = 1796126400; // 2026-12-01T12:00:00Z.

/**
 * Make a throwaway Ed25519 key pair for this test run.
 *
 * @return array{public: string, secret: string, id: string}
 */
function _g2mlUpdKey(): array
{
    $pair   = sodium_crypto_sign_keypair(); // A fresh pair.
    $public = sodium_crypto_sign_publickey($pair); // The public half.

    return [
        'public' => $public, // 32 bytes.
        'secret' => sodium_crypto_sign_secretkey($pair), // 64 bytes; never leaves this process.
        'id'     => g2ml_updateKeyIdFor($public), // Its key ID.
    ];
}

/**
 * The key-file entry for a test key.
 *
 * @param  array  $key
 * @param  string $validFrom
 * @param  string $validUntil
 * @param  bool   $revoked
 * @return array
 */
function _g2mlUpdEntry(array $key, string $validFrom = '', string $validUntil = '', bool $revoked = false): array
{
    return [
        'keyId'      => $key['id'], // Its ID.
        'publicKey'  => base64_encode($key['public']), // Its public half.
        'validFrom'  => $validFrom, // First day, or ''.
        'validUntil' => $validUntil, // Last day, or ''.
        'revoked'    => $revoked, // Stopped or not.
        'note'       => 'Test key, made by update_verify_test.php', // For people.
    ];
}

/**
 * A signature file for some bytes, signed by each of the given keys.
 *
 * @param  string $prefix  The label signed in front of the bytes.
 * @param  string $bytes
 * @param  array  $keys    Keys from _g2mlUpdKey().
 * @return string
 */
function _g2mlUpdSign(string $prefix, string $bytes, array $keys): string
{
    $lines = []; // One line per key.

    foreach ($keys as $key) // Each signer.
    {
        $signature = sodium_crypto_sign_detached($prefix . $bytes, $key['secret']); // Sign label and bytes.
        $lines[]   = 'ed25519 ' . $key['id'] . ' ' . base64_encode($signature); // The line.
    }

    return implode("\n", $lines) . "\n"; // With one line break at the end.
}

/**
 * A valid manifest (as data) for version 1.1.0 build 73, with changes applied.
 *
 * @param  array $keyIds   The keys it names.
 * @param  array $changes  Fields to replace.
 * @return array
 */
function _g2mlUpdManifestData(array $keyIds, array $changes = []): array
{
    $manifest = [
        'schema'             => 1,
        'product'            => 'go2mylink',
        'version'            => '1.1.0',
        'build'              => 73,
        'channel'            => 'stable',
        'commit'             => str_repeat('a1', 20),
        'created'            => '2026-12-01T09:30:00Z',
        'minimumFromVersion' => '1.0.0-rc.1',
        'minimumPhp'         => '8.4',
        'extensions'         => ['json', 'mysqli', 'sodium'],
        'archive'            => ['name' => 'go2mylink-1.1.0-build73.zip', 'size' => 1048576, 'sha256' => str_repeat('b2', 32)],
        'files'              => [
            ['path' => 'Go2My.Link/public_html/.htaccess', 'sha256' => str_repeat('c3', 32), 'size' => 120, 'mode' => '0644'],
            ['path' => 'Go2My.Link/public_html/.well-known/security.txt', 'sha256' => str_repeat('d4', 32), 'size' => 300, 'mode' => '0644'],
            ['path' => 'Go2My.Link/public_html/index.php', 'sha256' => str_repeat('e5', 32), 'size' => 4000, 'mode' => '0644'],
            ['path' => '_functions/update_keys.php', 'sha256' => str_repeat('f6', 32), 'size' => 900, 'mode' => '0644'],
            ['path' => '_functions/version.php', 'sha256' => str_repeat('07', 32), 'size' => 2000, 'mode' => '0644'],
        ],
        'stepsSha256'        => str_repeat('18', 32),
        'keyIds'             => $keyIds,
    ]; // Every field, valid.

    foreach ($changes as $field => $value) // Each change.
    {
        $manifest[$field] = $value; // Replace it.
    }

    // The archive's name follows the version and build, unless a test sets it.
    if (!array_key_exists('archive', $changes) && is_string($manifest['version']) && is_int($manifest['build'])) // Name not set by the test.
    {
        $manifest['archive']['name'] = 'go2mylink-' . $manifest['version'] . '-build' . $manifest['build'] . '.zip'; // The matching name.
    }

    return $manifest; // The data.
}

/**
 * A valid channel list (as data), with changes applied.
 *
 * @param  array $keyIds
 * @param  array $channels  Entries to replace, by channel.
 * @return array
 */
function _g2mlUpdIndexData(array $keyIds, array $channels = []): array
{
    $index = [
        'schema'   => 1,
        'product'  => 'go2mylink',
        'created'  => '2026-12-01T09:45:00Z',
        'keyIds'   => $keyIds,
        'channels' => [
            'alpha'  => null,
            'beta'   => ['version' => '1.2.0-beta.3', 'build' => 75, 'released' => '2026-11-30T10:00:00Z'],
            'rc'     => ['version' => '1.2.0-rc.1', 'build' => 76, 'released' => '2026-12-01T08:00:00Z'],
            'stable' => ['version' => '1.1.0', 'build' => 73, 'released' => '2026-11-20T10:00:00Z'],
        ],
    ]; // Every field, valid.

    foreach ($channels as $channel => $entry) // Each change.
    {
        $index['channels'][$channel] = $entry; // Replace it.
    }

    return $index; // The data.
}

/**
 * Facts about a copy: the live site on 1.0.0 build 72 with PHP 8.4, and the given keys.
 *
 * @param  array|null $keys     The key list.
 * @param  array      $changes  Facts to replace.
 * @return array
 */
function _g2mlUpdContext(?array $keys, array $changes = []): array
{
    $context = [
        'currentVersion' => '1.0.0',
        'currentBuild'   => 72,
        'copyChannel'    => 'live',
        'phpVersionId'   => 80400,
        'extensions'     => ['core', 'json', 'mysqli', 'sodium', 'zip'],
        'sodium'         => true,
        'keys'           => $keys,
        'now'            => G2ML_TEST_UPDATE_NOW,
    ]; // A typical live copy.

    foreach ($changes as $fact => $value) // Each change.
    {
        $context[$fact] = $value; // Replace it.
    }

    return $context; // The facts.
}

/**
 * Check that a result is a refusal with a given reason.
 *
 * @param  string $reason
 * @param  array  $result
 * @param  string $label
 * @return void
 */
function _g2mlUpdAssertRefused(string $reason, array $result, string $label = ''): void
{
    assert_false($result['ok'], $label . ' should be refused (' . $reason . ')'); // Refused.
    assert_same($reason, $result['reason'], $label . ' — ' . $result['message']); // For the right reason.
}

/**
 * Sign a manifest written as given (any bytes) with one key, and check it as
 * the release for a live copy trusting that key.
 *
 * @param  string $bytes
 * @param  array  $key
 * @param  array  $contextChanges
 * @return array  The result.
 */
function _g2mlUpdCheckBytes(string $bytes, array $key, array $contextChanges = []): array
{
    $signature = _g2mlUpdSign(G2ML_UPDATE_RELEASE_PREFIX, $bytes, [$key]); // Genuinely signed.

    return g2ml_updateVerifyRelease($bytes, $signature, _g2mlUpdContext([_g2mlUpdEntry($key)], $contextChanges)); // Check it.
}

/**
 * Sign a manifest built from data with one key and check it.
 *
 * @param  array $manifest
 * @param  array $key
 * @param  array $contextChanges
 * @return array  The result.
 */
function _g2mlUpdCheckManifest(array $manifest, array $key, array $contextChanges = []): array
{
    return _g2mlUpdCheckBytes(g2ml_updateCanonicalJson($manifest), $key, $contextChanges); // In the exact form.
}

// ============================================================================
// Tests that need no sodium
// ============================================================================

test('#384 U2: the shipped key file is a valid list, and while it is empty every release is refused', function (): void
{
    $shipped = g2ml_updateTrustedKeys(); // The list in update_keys.php.

    assert_true(is_array($shipped), 'update_keys.php must hand back a list'); // A list.
    assert_true(g2ml_updateValidateKeys($shipped)['ok'], 'update_keys.php must be a valid key list'); // Valid.

    if (count($shipped) === 0) // As shipped: no key yet.
    {
        $result = g2ml_updateVerifySignatures(G2ML_UPDATE_RELEASE_PREFIX, '{}', 'ed25519 0123456789abcdef ' . str_repeat('A', 86) . '==', $shipped, G2ML_TEST_UPDATE_NOW, true); // Anything at all.
        _g2mlUpdAssertRefused('no-trusted-keys', $result, 'With no key'); // Refused.
    }

    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/update_keys.php'); // The file's text.
    assert_false(str_contains($source, 'function '), 'The key file must define no functions, so it can be read twice'); // Data only.
});

test('#384 U2: without sodium nothing is accepted', function (): void
{
    $result = g2ml_updateVerifyRelease('{}', 'x', _g2mlUpdContext([], ['sodium' => false])); // No sodium.
    _g2mlUpdAssertRefused('sodium-missing', $result, 'Release'); // Refused first.

    $result = g2ml_updateVerifyChannelIndex('{}', 'x', _g2mlUpdContext([], ['sodium' => false])); // No sodium.
    _g2mlUpdAssertRefused('sodium-missing', $result, 'Channel list'); // Refused first.
});

test('#384 U2: incomplete facts about the copy refuse everything', function (): void
{
    $context = _g2mlUpdContext([]); // A complete set.
    unset($context['now']); // One missing.
    _g2mlUpdAssertRefused('context-invalid', g2ml_updateVerifyRelease('{}', 'x', $context), 'Missing now'); // Refused.

    _g2mlUpdAssertRefused('context-invalid', g2ml_updateVerifyRelease('{}', 'x', _g2mlUpdContext([], ['phpVersionId' => '80400'])), 'PHP version as text'); // Refused.
    _g2mlUpdAssertRefused('context-invalid', g2ml_updateVerifyRelease('{}', 'x', _g2mlUpdContext([], ['currentBuild' => '72'])), 'Build number as text'); // Refused.
    _g2mlUpdAssertRefused('context-invalid', g2ml_updateVerifyRelease('{}', 'x', _g2mlUpdContext([], ['currentBuild' => 72.0])), 'Build number as a decimal'); // Refused.
    _g2mlUpdAssertRefused('context-invalid', g2ml_updateVerifyRelease('{}', 'x', _g2mlUpdContext([], ['extensions' => [['sodium']]])), 'Extension not text'); // Refused.
    _g2mlUpdAssertRefused('context-invalid', g2ml_updateVerifyRelease('{}', 'x', _g2mlUpdContext([], ['extra' => 1])), 'An extra fact'); // Refused.
    _g2mlUpdAssertRefused('context-invalid', g2ml_updateVerifyChannelIndex('{}', 'x', _g2mlUpdContext([], ['sodium' => 'yes'])), 'Channel list'); // Refused.
});

test('#384 U2: the facts gathered about this copy are complete', function (): void
{
    $context = g2ml_updateContextForThisCopy(); // The running copy.

    assert_true(g2ml_updateContextIsValid($context), 'g2ml_updateContextForThisCopy() must give every fact'); // Complete.
    assert_same(G2ML_VERSION, $context['currentVersion']); // Its version.
    assert_same(G2ML_BUILD, $context['currentBuild']); // Its build number.
    assert_same(PHP_VERSION_ID, $context['phpVersionId']); // Its PHP.
    assert_same(g2ml_updateSodiumAvailable(), $context['sodium']); // Its sodium.
});

test('#384 U2: file paths — every refused shape has its own reason', function (): void
{
    // Each path and why it must be refused.
    $cases = [
        ''                                       => 'path-empty',
        str_repeat('a', 256)                     => 'path-too-long',
        'a\\b.php'                               => 'path-backslash',
        '..\\web\\x.php'                         => 'path-backslash',
        '/etc/passwd'                            => 'path-absolute',
        'C:/x.php'                               => 'path-absolute',
        'c:x.php'                                => 'path-absolute',
        'a//b.php'                               => 'path-empty-segment',
        '_functions/'                            => 'path-empty-segment',
        '../x.php'                               => 'path-parent',
        '_functions/../../x.php'                 => 'path-parent',
        '..'                                     => 'path-parent',
        './x.php'                                => 'path-dot',
        '_functions/./x.php'                     => 'path-dot',
        '...'                                    => 'path-dot',
        'a b.php'                                => 'path-characters',
        "a\0b.php"                               => 'path-characters',
        "a\nb.php"                               => 'path-characters',
        'caf' . "\u{e9}" . '.php'                => 'path-characters',
        'x?.php'                                 => 'path-characters',
        'a/b/c/d/e/f/g/h/i/j/k/l/m/n/o/p/q.php'  => 'path-too-deep',
        '_auth_keys/auth_creds.php'              => 'path-protected',
        '_AUTH_KEYS/anything'                    => 'path-protected',
        'auth_creds.php'                         => 'path-protected',
        'Go2My.Link/.auth/auth_creds.php'        => 'path-protected',
        '_auth_keys/.installed'                  => 'path-protected',
        'x/.install_token'                       => 'path-protected',
        '_uploads/avatar.png'                    => 'path-protected',
        'Go2My.Link/_uploads/x.png'              => 'path-protected',
        '_backups/db.sql.gz'                     => 'path-protected',
        '_logs/upgrade.log'                      => 'path-protected',
        '_sessions/sess_1'                       => 'path-protected',
        'Go2My.Link/private_html/x'              => 'path-protected',
        'Go2My.Link/public_html/.well-known/acme-challenge/x' => 'path-protected',
        'Go2My.Link/public_html/.htpasswd'       => 'path-protected',
        'Go2My.Link/public_html/error_log'       => 'path-protected',
        '.g2ml-channel'                          => 'path-protected',
        '.g2ml-static-pass'                      => 'path-protected',
        '.g2ml-service-folder'                   => 'path-protected',
        '.g2ml-build'                            => 'path-protected',
        '_sql/migrations_undo/059_x.sql'         => 'path-protected',
        '_functions/GeoLite2-City.mmdb'          => 'path-protected',
        '_upgrade/staging/1.2.0/x.php'           => 'path-protected',
        'x/.git/config'                          => 'path-protected',
        'README.md'                              => 'path-protected',
        '_functions/.DS_Store'                   => 'path-protected',
        '_auth_keys/.well-known/security.txt'    => 'path-protected',
        'Go2My.Link/_uploads/.well-known/security.txt' => 'path-protected',
        'Go2My.Link/public_html/.well-known/security.txt/x' => 'path-protected',
    ];

    foreach ($cases as $path => $reason) // Each path.
    {
        assert_same($reason, g2ml_updateCheckPath((string) $path), var_export($path, true)); // Refused for that reason.
    }

    // Paths a release must be able to carry.
    foreach (['_functions/version.php', 'Go2My.Link/public_html/.htaccess', 'Go2My.Link/public_html/.user.ini', 'Go2My.Link/public_html/.well-known/security.txt', 'G2My.Link/public_html_landing/favicon.ico', 'a/b/c/d/e/f/g/h/i/j/k/l/m/n/o/p.php', 'x@2x+y-z_1.png'] as $path) // Each one.
    {
        assert_same('', g2ml_updateCheckPath($path), $path); // Accepted.
    }
});

test('#384 U2: every file in web/ that the upload would send has an acceptable path', function (): void
{
    $web   = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web'; // The copy's top folder in the repository.
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS)); // Every file.
    $count = 0; // Paths checked.

    foreach ($files as $file) // Each file.
    {
        $path = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($web) + 1)); // Relative, with "/".

        if (g2ml_updateIsProtectedPath($path)) // The upload would not send it either.
        {
            continue; // Skip it.
        }

        assert_same('', g2ml_updateCheckPath($path), $path); // Its shape is accepted.
        $count++; // One more checked.
    }

    assert_true($count > 100, 'Expected hundreds of files under web/'); // The walk found the code.
});

test('#384 U2: the protected list is the same as EXCLUDES and INCLUDES in scripts/sftp-deploy.sh', function (): void
{
    $script = (string) file_get_contents(dirname(__DIR__, 2) . '/scripts/sftp-deploy.sh'); // The upload script.

    foreach (['EXCLUDES' => g2ml_updateUploadExcludePatterns(), 'INCLUDES' => g2ml_updateProtectedExceptions()] as $name => $php) // Each list.
    {
        $block = []; // Filled by preg_match.
        assert_same(1, preg_match('/^' . $name . '=\(\n(.*?)\n\)$/ms', $script, $block), $name . ' not found in the script'); // The list's text.

        $quoted = []; // Filled by preg_match_all.
        preg_match_all("/^\\s*'([^']*)'/m", $block[1], $quoted); // Each single-quoted pattern.

        assert_same($quoted[1], $php, $name . ' differs between the script and update_verify.php'); // The same, in order.
    }
});

test('#384 U2: times and dates must be real and in the exact form', function (): void
{
    assert_same(1796121000, g2ml_updateParseTime('2026-12-01T10:30:00Z')); // A real time.
    assert_same(null, g2ml_updateParseTime('2026-02-30T10:30:00Z')); // 30 February.
    assert_same(null, g2ml_updateParseTime('2026-12-01 10:30:00')); // Wrong form.
    assert_same(null, g2ml_updateParseTime('2026-12-01T10:30:00+00:00')); // Wrong form.
    assert_same(null, g2ml_updateParseTime(1796121000)); // A number.
    assert_same(1796083200, g2ml_updateParseDate('2026-12-01')); // Midnight UTC.
    assert_same(null, g2ml_updateParseDate('2026-13-01')); // Month 13.
    assert_same(null, g2ml_updateParseDate('1/12/2026')); // Wrong form.
});

test('#384 U2: the exact JSON form ends in one line break and round-trips', function (): void
{
    $json = g2ml_updateCanonicalJson(['a' => 'x/y', 'b' => [1, 2], 'c' => null]); // Write some data.

    assert_same("{\n    \"a\": \"x/y\",\n    \"b\": [\n        1,\n        2\n    ],\n    \"c\": null\n}\n", $json); // The one form.
    assert_true(g2ml_updateDecodeStrictJson($json, 1000, 'manifest')['ok']); // Read back.
    _g2mlUpdAssertRefused('manifest-not-canonical', g2ml_updateDecodeStrictJson('{"a":"x/y","b":[1,2],"c":null}', 1000, 'manifest'), 'Compact'); // Other spacing.
    _g2mlUpdAssertRefused('manifest-not-canonical', g2ml_updateDecodeStrictJson(rtrim($json), 1000, 'manifest'), 'No final line break'); // Missing line break.
    _g2mlUpdAssertRefused('index-not-json', g2ml_updateDecodeStrictJson("[\n    1\n]\n", 1000, 'channel list'), 'A list'); // Not an object.
    _g2mlUpdAssertRefused('index-too-large', g2ml_updateDecodeStrictJson($json, 10, 'channel list'), 'Too large'); // Over the limit.
});

// ============================================================================
// Tests that make keys with sodium
// ============================================================================

if (!function_exists('sodium_crypto_sign_keypair')) // This PHP has no sodium.
{
    // Said loudly, so a missing extension is never mistaken for passing tests.
    echo 'SKIPPED: tests/unit/update_verify_test.php — this PHP has no sodium extension, so the signature tests did not run.' . PHP_EOL; // The warning.
    return; // Stop loading this file; the tests above still run.
}

test('#384 U2: a correctly signed release for a newer stable version is accepted on the live copy', function (): void
{
    $key    = _g2mlUpdKey(); // A throwaway key.
    $result = _g2mlUpdCheckManifest(_g2mlUpdManifestData([$key['id']]), $key); // Sign and check.

    assert_true($result['ok'], $result['message']); // Accepted.
    assert_same('1.1.0', $result['data']['manifest']['version']); // The manifest comes back.
    assert_same([$key['id']], $result['data']['keyIds']); // With the key that signed it.
});

test('#384 U2: a manifest changed after signing is refused', function (): void
{
    $key       = _g2mlUpdKey(); // A throwaway key.
    $bytes     = g2ml_updateCanonicalJson(_g2mlUpdManifestData([$key['id']])); // The manifest.
    $signature = _g2mlUpdSign(G2ML_UPDATE_RELEASE_PREFIX, $bytes, [$key]); // Signed.
    $context   = _g2mlUpdContext([_g2mlUpdEntry($key)]); // Trusting the key.

    $changed = str_replace('"size": 4000', '"size": 4001', $bytes); // One digit changed.
    assert_not_same($bytes, $changed, 'The test must really change the bytes'); // Changed.
    _g2mlUpdAssertRefused('signature-invalid', g2ml_updateVerifyRelease($changed, $signature, $context), 'One digit'); // Refused.

    _g2mlUpdAssertRefused('signature-invalid', g2ml_updateVerifyRelease($bytes . ' ', $signature, $context), 'A space added'); // Refused.

    $signatureBytes = base64_decode(substr(trim($signature), 25), true); // The raw signature.
    $signatureBytes[10] = chr(ord($signatureBytes[10]) ^ 1); // One bit flipped.
    $flipped = 'ed25519 ' . $key['id'] . ' ' . base64_encode($signatureBytes) . "\n"; // Written back.
    _g2mlUpdAssertRefused('signature-invalid', g2ml_updateVerifyRelease($bytes, $flipped, $context), 'Flipped signature bit'); // Refused.
});

test('#384 U2: a release signed by a key the copy does not trust is refused', function (): void
{
    $trusted  = _g2mlUpdKey(); // The copy's key.
    $stranger = _g2mlUpdKey(); // Someone else's.
    $bytes    = g2ml_updateCanonicalJson(_g2mlUpdManifestData([$stranger['id']])); // Names the stranger.
    $result   = g2ml_updateVerifyRelease($bytes, _g2mlUpdSign(G2ML_UPDATE_RELEASE_PREFIX, $bytes, [$stranger]), _g2mlUpdContext([_g2mlUpdEntry($trusted)])); // Check.

    _g2mlUpdAssertRefused('unknown-key', $result, 'Stranger'); // Refused.

    // The stranger's signature under the trusted key's ID does not match.
    $forged = 'ed25519 ' . $trusted['id'] . ' ' . base64_encode(sodium_crypto_sign_detached(G2ML_UPDATE_RELEASE_PREFIX . $bytes, $stranger['secret'])) . "\n"; // Wrong key, right ID.
    _g2mlUpdAssertRefused('signature-invalid', g2ml_updateVerifyRelease($bytes, $forged, _g2mlUpdContext([_g2mlUpdEntry($trusted)])), 'Borrowed ID'); // Refused.
});

test('#384 U2: a signature made for the channel list never passes for a manifest, and the other way round', function (): void
{
    $key      = _g2mlUpdKey(); // A throwaway key.
    $context  = _g2mlUpdContext([_g2mlUpdEntry($key)]); // Trusting it.
    $manifest = g2ml_updateCanonicalJson(_g2mlUpdManifestData([$key['id']])); // A manifest.
    $index    = g2ml_updateCanonicalJson(_g2mlUpdIndexData([$key['id']])); // A channel list.

    $wrongLabel = _g2mlUpdSign(G2ML_UPDATE_CHANNELS_PREFIX, $manifest, [$key]); // Manifest signed as a channel list.
    _g2mlUpdAssertRefused('signature-invalid', g2ml_updateVerifyRelease($manifest, $wrongLabel, $context), 'Manifest with channel label'); // Refused.

    $wrongLabel = _g2mlUpdSign(G2ML_UPDATE_RELEASE_PREFIX, $index, [$key]); // Channel list signed as a manifest.
    _g2mlUpdAssertRefused('signature-invalid', g2ml_updateVerifyChannelIndex($index, $wrongLabel, $context), 'Channel list with manifest label'); // Refused.

    $noLabel = 'ed25519 ' . $key['id'] . ' ' . base64_encode(sodium_crypto_sign_detached($manifest, $key['secret'])) . "\n"; // No label at all.
    _g2mlUpdAssertRefused('signature-invalid', g2ml_updateVerifyRelease($manifest, $noLabel, $context), 'No label'); // Refused.
});

test('#384 U2: a broken key list refuses every release', function (): void
{
    $key   = _g2mlUpdKey(); // A throwaway key.
    $other = _g2mlUpdKey(); // A second one.
    $good  = _g2mlUpdEntry($key); // A valid entry.

    // Each broken list.
    $broken = [
        'not a list'           => ['a' => $good],
        'ID of another key'    => [array_merge($good, ['keyId' => $other['id']])],
        'ID in capitals'       => [array_merge($good, ['keyId' => strtoupper($key['id'])])],
        'key too short'        => [array_merge($good, ['publicKey' => base64_encode(substr($key['public'], 0, 31))])],
        'key not base64'       => [array_merge($good, ['publicKey' => '!!!!'])],
        'key without padding'  => [array_merge($good, ['publicKey' => rtrim(base64_encode($key['public']), '=')])],
        'extra field'          => [array_merge($good, ['secretKey' => ''])],
        'missing field'        => [array_diff_key($good, ['note' => true])],
        'repeated key'         => [$good, $good],
        'bad start date'       => [array_merge($good, ['validFrom' => '2026-02-30'])],
        'bad end date'         => [array_merge($good, ['validUntil' => 'soon'])],
        'ends before starts'   => [array_merge($good, ['validFrom' => '2026-12-02', 'validUntil' => '2026-12-01'])],
        'revoked not boolean'  => [array_merge($good, ['revoked' => 0])],
        'note too long'        => [array_merge($good, ['note' => str_repeat('x', 201)])],
        'too many keys'        => array_fill(0, 9, $good),
    ];

    $bytes     = g2ml_updateCanonicalJson(_g2mlUpdManifestData([$key['id']])); // A manifest.
    $signature = _g2mlUpdSign(G2ML_UPDATE_RELEASE_PREFIX, $bytes, [$key]); // Genuinely signed.

    foreach ($broken as $label => $list) // Each broken list.
    {
        _g2mlUpdAssertRefused('keys-invalid', g2ml_updateVerifyRelease($bytes, $signature, _g2mlUpdContext($list)), $label); // Refused.
    }

    _g2mlUpdAssertRefused('keys-invalid', g2ml_updateVerifyRelease($bytes, $signature, _g2mlUpdContext(null)), 'Unreadable key file'); // Refused.
    _g2mlUpdAssertRefused('no-trusted-keys', g2ml_updateVerifyRelease($bytes, $signature, _g2mlUpdContext([])), 'Empty list'); // Refused.

    $sameDay = [array_merge($good, ['validFrom' => '2026-12-01', 'validUntil' => '2026-12-01'])]; // Valid for one day.
    assert_true(g2ml_updateVerifyRelease($bytes, $signature, _g2mlUpdContext($sameDay))['ok'], 'A key valid for exactly one day is a valid entry'); // Accepted.
});

test('#384 U2: badly formed signature files are refused', function (): void
{
    $key       = _g2mlUpdKey(); // A throwaway key.
    $other     = _g2mlUpdKey(); // A second one.
    $bytes     = g2ml_updateCanonicalJson(_g2mlUpdManifestData([$key['id']])); // A manifest.
    $good      = trim(_g2mlUpdSign(G2ML_UPDATE_RELEASE_PREFIX, $bytes, [$key])); // One good line.
    $context   = _g2mlUpdContext([_g2mlUpdEntry($key)]); // Trusting the key.

    // Each broken signature file.
    $broken = [
        'empty'              => '',
        'raw bytes'          => sodium_crypto_sign_detached(G2ML_UPDATE_RELEASE_PREFIX . $bytes, $key['secret']),
        'no algorithm'       => substr($good, 8),
        'other algorithm'    => 'rsa ' . substr($good, 8),
        'Windows line break' => $good . "\r\n",
        'two line breaks'    => $good . "\n\n",
        'space at the end'   => $good . ' ',
        'key ID in capitals' => 'ed25519 ' . strtoupper($key['id']) . substr($good, 24),
        'same key twice'     => $good . "\n" . $good,
        'five lines'         => implode("\n", array_fill(0, 5, $good)),
        'too large'          => str_repeat('x', 2049),
        'spare bits set'     => substr($good, 0, -3) . 'B==',
    ];

    foreach ($broken as $label => $text) // Each one.
    {
        _g2mlUpdAssertRefused('signature-format', g2ml_updateVerifyRelease($bytes, $text, $context), $label); // Refused.
    }

    assert_true(g2ml_updateVerifyRelease($bytes, $good, $context)['ok'], 'No final line break is fine'); // Accepted.

    $withUnknown = trim(_g2mlUpdSign(G2ML_UPDATE_RELEASE_PREFIX, $bytes, [$other])) . "\n" . $good . "\n"; // An unknown key's line first.
    assert_true(g2ml_updateVerifyRelease($bytes, $withUnknown, $context)['ok'], 'A line from an unknown key is skipped'); // Accepted.
});

test('#384 U2: key dates and revocation — expired, not yet valid and revoked keys are not counted', function (): void
{
    $key       = _g2mlUpdKey(); // A throwaway key.
    $bytes     = g2ml_updateCanonicalJson(_g2mlUpdManifestData([$key['id']])); // A manifest.
    $signature = _g2mlUpdSign(G2ML_UPDATE_RELEASE_PREFIX, $bytes, [$key]); // Signed.

    // "now" is 2026-12-01 12:00 UTC.
    $cases = [
        ['2026-12-01', '', false, ''],                    // Starts today: usable.
        ['2026-12-02', '', false, 'key-not-yet-valid'],   // Starts tomorrow.
        ['', '2026-12-01', false, ''],                    // Ends at the end of today: usable.
        ['', '2026-11-30', false, 'key-expired'],         // Ended yesterday.
        ['', '', true, 'key-revoked'],                    // Revoked.
        ['2026-01-01', '2027-01-01', true, 'key-revoked'], // Revoked wins over valid dates.
    ];

    foreach ($cases as $case) // Each case.
    {
        $result = g2ml_updateVerifyRelease($bytes, $signature, _g2mlUpdContext([_g2mlUpdEntry($key, $case[0], $case[1], $case[2])])); // Check.
        $label  = 'from "' . $case[0] . '" until "' . $case[1] . '" revoked ' . var_export($case[2], true); // For messages.

        if ($case[3] === '') // Expected to pass.
        {
            assert_true($result['ok'], $label . ': ' . $result['message']); // Accepted.
        }
        else // Expected to be refused.
        {
            _g2mlUpdAssertRefused($case[3], $result, $label); // For that reason.
        }
    }

    // The exact moments: the last second of the last day, and the first second after.
    $entry   = _g2mlUpdEntry($key, '', '2026-12-01'); // Valid to the end of 1 December.
    $lastOk  = g2ml_updateVerifyRelease($bytes, $signature, _g2mlUpdContext([$entry], ['now' => 1796169599])); // 23:59:59.
    $firstNo = g2ml_updateVerifyRelease($bytes, $signature, _g2mlUpdContext([$entry], ['now' => 1796169600])); // 00:00:00 on the 2nd.
    assert_true($lastOk['ok'], 'Still valid at 23:59:59 on its last day'); // Accepted.
    _g2mlUpdAssertRefused('key-expired', $firstNo, 'At midnight after its last day'); // Refused.
});

test('#384 U2 (D-125): changing keys — the new key arrives in a release signed by the old one, then the old one is revoked', function (): void
{
    $old = _g2mlUpdKey(); // The first key (held by GitHub).
    $new = _g2mlUpdKey(); // The owner's key, made later.

    // Step 1: the copy trusts only the old key. Release 1.1.0, signed by the old
    // key, carries a key file listing both.
    $keysBefore = [_g2mlUpdEntry($old)]; // What the copy has now.
    $release1   = g2ml_updateCanonicalJson(_g2mlUpdManifestData([$old['id']])); // Signed by the old key only.
    $result     = g2ml_updateVerifyRelease($release1, _g2mlUpdSign(G2ML_UPDATE_RELEASE_PREFIX, $release1, [$old]), _g2mlUpdContext($keysBefore)); // Check.
    assert_true($result['ok'], 'The release bringing the new key, signed by the old key: ' . $result['message']); // Accepted.

    // A release signed ONLY by the new key is not yet trusted by a copy still on the old list.
    $release2 = g2ml_updateCanonicalJson(_g2mlUpdManifestData([$new['id']], ['version' => '1.2.0', 'build' => 74])); // Signed by the new key.
    $signed2  = _g2mlUpdSign(G2ML_UPDATE_RELEASE_PREFIX, $release2, [$new]); // Its signature.
    _g2mlUpdAssertRefused('unknown-key', g2ml_updateVerifyRelease($release2, $signed2, _g2mlUpdContext($keysBefore)), 'New-key release on a copy without the new key'); // Refused.

    // Step 2: after installing 1.1.0 the copy trusts both, and is on 1.1.0.
    $keysBoth = [_g2mlUpdEntry($old), _g2mlUpdEntry($new)]; // Both keys.
    $result   = g2ml_updateVerifyRelease($release2, $signed2, _g2mlUpdContext($keysBoth, ['currentVersion' => '1.1.0', 'currentBuild' => 73])); // Check.
    assert_true($result['ok'], 'New-key release once the copy has the new key: ' . $result['message']); // Accepted.

    // Step 3: while copies change over, a release signed by both keys suits
    // copies with either list, including one that skipped 1.1.0.
    $dual       = g2ml_updateCanonicalJson(_g2mlUpdManifestData([$old['id'], $new['id']], ['version' => '1.2.0', 'build' => 74])); // Names both.
    $dualSigned = _g2mlUpdSign(G2ML_UPDATE_RELEASE_PREFIX, $dual, [$old, $new]); // Signed by both.
    assert_true(g2ml_updateVerifyRelease($dual, $dualSigned, _g2mlUpdContext($keysBefore))['ok'], 'Dual-signed, copy with the old key only'); // Accepted.
    assert_true(g2ml_updateVerifyRelease($dual, $dualSigned, _g2mlUpdContext([_g2mlUpdEntry($new)]))['ok'], 'Dual-signed, copy with the new key only'); // Accepted.
    $both = g2ml_updateVerifyRelease($dual, $dualSigned, _g2mlUpdContext($keysBoth)); // A copy with both.
    assert_same([$old['id'], $new['id']], $both['data']['keyIds'], 'Both signatures counted'); // Both matched.

    // If one of two trusted signatures does not match, the file is refused even though the other matches.
    $tampered = trim(_g2mlUpdSign(G2ML_UPDATE_RELEASE_PREFIX, $dual, [$old])) . "\n" . trim(_g2mlUpdSign(G2ML_UPDATE_RELEASE_PREFIX, $release1, [$new])) . "\n"; // New key's line is for another file.
    _g2mlUpdAssertRefused('signature-invalid', g2ml_updateVerifyRelease($dual, $tampered, _g2mlUpdContext($keysBoth)), 'One bad trusted signature'); // Refused.

    // Step 4: the old key is revoked in a later release.
    $keysAfter = [_g2mlUpdEntry($old, '', '', true), _g2mlUpdEntry($new)]; // Old revoked.
    _g2mlUpdAssertRefused('key-revoked', g2ml_updateVerifyRelease($dual, _g2mlUpdSign(G2ML_UPDATE_RELEASE_PREFIX, $dual, [$old]), _g2mlUpdContext($keysAfter)), 'Signed by the revoked key only'); // Refused.
    $afterBoth = g2ml_updateVerifyRelease($dual, $dualSigned, _g2mlUpdContext($keysAfter)); // Signed by both.
    assert_true($afterBoth['ok'], 'Dual-signed is still accepted through the new key'); // Accepted.
    assert_same([$new['id']], $afterBoth['data']['keyIds'], 'Only the new key is counted'); // The revoked one is not.

    // An old key can also be retired by date instead.
    $keysRetired = [_g2mlUpdEntry($old, '', '2026-11-30'), _g2mlUpdEntry($new, '2026-11-01')]; // Old ended yesterday; new valid since November.
    _g2mlUpdAssertRefused('key-expired', g2ml_updateVerifyRelease($dual, _g2mlUpdSign(G2ML_UPDATE_RELEASE_PREFIX, $dual, [$old]), _g2mlUpdContext($keysRetired)), 'Signed by the retired key only'); // Refused.
    assert_true(g2ml_updateVerifyRelease($dual, $dualSigned, _g2mlUpdContext($keysRetired))['ok'], 'Dual-signed after the old key is retired'); // Accepted.
});

test('#384 U2: the manifest must name a key whose signature matched', function (): void
{
    $key   = _g2mlUpdKey(); // The signing key.
    $other = _g2mlUpdKey(); // Another trusted key, which did not sign.
    $bytes = g2ml_updateCanonicalJson(_g2mlUpdManifestData([$other['id']])); // Names only the other key.

    $result = g2ml_updateVerifyRelease($bytes, _g2mlUpdSign(G2ML_UPDATE_RELEASE_PREFIX, $bytes, [$key]), _g2mlUpdContext([_g2mlUpdEntry($key), _g2mlUpdEntry($other)])); // Check.
    _g2mlUpdAssertRefused('key-not-named', $result, 'Signer not named'); // Refused.
});

test('#384 U2: manifests larger than 1 MB are refused before any signature work', function (): void
{
    $key   = _g2mlUpdKey(); // A throwaway key.
    $bytes = str_repeat(' ', G2ML_UPDATE_MANIFEST_MAX_BYTES + 1); // Just over the limit.

    _g2mlUpdAssertRefused('manifest-too-large', g2ml_updateVerifyRelease($bytes, 'x', _g2mlUpdContext([_g2mlUpdEntry($key)])), 'Over 1 MB'); // Refused.
});

test('#384 U2: a signed manifest that is not in the exact form, or has the wrong fields, is refused', function (): void
{
    $key  = _g2mlUpdKey(); // A throwaway key.
    $data = _g2mlUpdManifestData([$key['id']]); // A valid manifest.

    _g2mlUpdAssertRefused('manifest-not-json', _g2mlUpdCheckBytes("not json\n", $key), 'Not JSON'); // Refused.
    _g2mlUpdAssertRefused('manifest-not-json', _g2mlUpdCheckBytes("[\n    1\n]\n", $key), 'A list'); // Refused.
    _g2mlUpdAssertRefused('manifest-not-canonical', _g2mlUpdCheckBytes(json_encode($data, JSON_UNESCAPED_SLASHES), $key), 'Compact JSON'); // Refused.
    _g2mlUpdAssertRefused('manifest-not-canonical', _g2mlUpdCheckBytes(json_encode($data, JSON_PRETTY_PRINT) . "\n", $key), 'Escaped slashes'); // Refused.

    // A field given twice: PHP alone would quietly read the last one.
    $twice = str_replace("    \"version\": \"1.1.0\",\n", "    \"version\": \"1.1.0\",\n    \"version\": \"9.9.9\",\n", g2ml_updateCanonicalJson($data)); // Repeated field.
    _g2mlUpdAssertRefused('manifest-not-canonical', _g2mlUpdCheckBytes($twice, $key), 'Repeated field'); // Refused.

    $missing = $data; // A copy of the data.
    unset($missing['stepsSha256']); // One field taken away.
    _g2mlUpdAssertRefused('manifest-fields', _g2mlUpdCheckManifest($missing, $key), 'Missing field'); // Refused.
    _g2mlUpdAssertRefused('manifest-fields', _g2mlUpdCheckManifest(array_merge($data, ['notes' => 'x']), $key), 'Extra field'); // Refused.
});

test('#384 U2: every manifest field is checked for its exact type and form', function (): void
{
    $key = _g2mlUpdKey(); // A throwaway key.
    $id  = [$key['id']]; // The key list for the manifest.
    $ok  = _g2mlUpdManifestData($id); // A valid manifest, to vary.

    // Each change and the reason it must give.
    $cases = [
        'schema 2'                => [['schema' => 2], 'manifest-schema'],
        'schema as text'          => [['schema' => '1'], 'manifest-schema'],
        'schema as decimal'       => [['schema' => 1.5], 'manifest-schema'],
        'product capitals'        => [['product' => 'Go2MyLink'], 'manifest-product'],
        'version with v'          => [['version' => 'v1.1.0'], 'manifest-version'],
        'version as number'       => [['version' => 110], 'manifest-version'],
        'beta marked stable'      => [['version' => '1.1.0-beta.1'], 'manifest-channel'],
        'stable marked beta'      => [['channel' => 'beta'], 'manifest-channel'],
        'short commit'            => [['commit' => 'abc1234'], 'manifest-commit'],
        'commit in capitals'      => [['commit' => strtoupper(str_repeat('a1', 20))], 'manifest-commit'],
        'created not a time'      => [['created' => '2026-02-30T00:00:00Z'], 'manifest-created'],
        'from newer than release' => [['minimumFromVersion' => '1.2.0'], 'manifest-from-version'],
        'from invalid'            => [['minimumFromVersion' => 'any'], 'manifest-from-version'],
        'php one number'          => [['minimumPhp' => '8'], 'manifest-php'],
        'php with text'           => [['minimumPhp' => '8.4-dev'], 'manifest-php'],
        'extension capitals'      => [['extensions' => ['Sodium']], 'manifest-extensions'],
        'extension repeated'      => [['extensions' => ['zip', 'zip']], 'manifest-extensions'],
        'extension not text'      => [['extensions' => [['zip']]], 'manifest-extensions'],
        'extensions an object'    => [['extensions' => ['a' => 'zip']], 'manifest-extensions'],
        'archive name no build'   => [['archive' => ['name' => 'go2mylink-1.1.0.zip', 'size' => 10, 'sha256' => str_repeat('b2', 32)]], 'manifest-archive'],
        'archive name other build' => [['archive' => ['name' => 'go2mylink-1.1.0-build72.zip', 'size' => 10, 'sha256' => str_repeat('b2', 32)]], 'manifest-archive'],
        'build as text'           => [['build' => '73'], 'manifest-build'],
        'build with a fraction'   => [['build' => 73.5], 'manifest-build'],
        'build zero'              => [['build' => 0], 'manifest-build'],
        'build negative'          => [['build' => -73], 'manifest-build'],
        'build true'              => [['build' => true], 'manifest-build'],
        'build null'              => [['build' => null], 'manifest-build'],
        'build a list'            => [['build' => [73]], 'manifest-build'],
        'archive wrong name'      => [['archive' => ['name' => 'evil.zip', 'size' => 10, 'sha256' => str_repeat('b2', 32)]], 'manifest-archive'],
        'archive empty'           => [['archive' => ['name' => 'go2mylink-1.1.0-build73.zip', 'size' => 0, 'sha256' => str_repeat('b2', 32)]], 'manifest-archive'],
        'archive huge'            => [['archive' => ['name' => 'go2mylink-1.1.0-build73.zip', 'size' => G2ML_UPDATE_MAX_ARCHIVE_BYTES + 1, 'sha256' => str_repeat('b2', 32)]], 'manifest-archive'],
        'archive size as text'    => [['archive' => ['name' => 'go2mylink-1.1.0-build73.zip', 'size' => '10', 'sha256' => str_repeat('b2', 32)]], 'manifest-archive'],
        'archive short hash'      => [['archive' => ['name' => 'go2mylink-1.1.0-build73.zip', 'size' => 10, 'sha256' => 'b2']], 'manifest-archive'],
        'archive extra field'     => [['archive' => ['name' => 'go2mylink-1.1.0-build73.zip', 'size' => 10, 'sha256' => str_repeat('b2', 32), 'url' => 'x']], 'manifest-archive'],
        'steps hash short'        => [['stepsSha256' => 'abc'], 'manifest-steps'],
        'no key IDs'              => [['keyIds' => []], 'manifest-key-ids'],
        'key ID repeated'         => [['keyIds' => [$key['id'], $key['id']]], 'manifest-key-ids'],
        'key ID too short'        => [['keyIds' => [substr($key['id'], 0, 8)]], 'manifest-key-ids'],
        'five key IDs'            => [['keyIds' => [$key['id'], '0000000000000001', '0000000000000002', '0000000000000003', '0000000000000004']], 'manifest-key-ids'],
    ];

    foreach ($cases as $label => $case) // Each case.
    {
        _g2mlUpdAssertRefused($case[1], _g2mlUpdCheckManifest(_g2mlUpdManifestData($id, $case[0]), $key), $label); // Refused for that reason.
    }

    // A whole number too large for PHP is kept as text, so it is refused.
    $huge = str_replace('"size": 1048576', '"size": 99999999999999999999999', g2ml_updateCanonicalJson($ok)); // Written by hand.
    assert_not_same(g2ml_updateCanonicalJson($ok), $huge, 'The test must really change the bytes'); // Changed.
    assert_false(_g2mlUpdCheckBytes($huge, $key)['ok'], 'A size too large for PHP'); // Refused.

    $hugeBuild = str_replace('"build": 73,', '"build": 99999999999999999999999,', g2ml_updateCanonicalJson($ok)); // A build too large for PHP.
    assert_not_same(g2ml_updateCanonicalJson($ok), $hugeBuild, 'The test must really change the bytes'); // Changed.
    assert_false(_g2mlUpdCheckBytes($hugeBuild, $key)['ok'], 'A build too large for PHP'); // Refused.

    // 73.0 written by hand (PHP itself would write 73.0 as 73): read as a decimal, so refused.
    $decimalBuild = str_replace('"build": 73,', '"build": 73.0,', g2ml_updateCanonicalJson($ok)); // A decimal build.
    assert_not_same(g2ml_updateCanonicalJson($ok), $decimalBuild, 'The test must really change the bytes'); // Changed.
    assert_false(_g2mlUpdCheckBytes($decimalBuild, $key)['ok'], 'A build written as 73.0'); // Refused.

    $missingBuild = $ok; // A copy of the data.
    unset($missingBuild['build']); // No build at all.
    _g2mlUpdAssertRefused('manifest-fields', _g2mlUpdCheckManifest($missingBuild, $key), 'No build field'); // Refused.
});

test('#384 U2: the file list refuses bad paths, repeats, wrong order, names differing only in capitals, and bad fields', function (): void
{
    $key   = _g2mlUpdKey(); // A throwaway key.
    $file  = ['path' => '_functions/a.php', 'sha256' => str_repeat('ab', 32), 'size' => 1, 'mode' => '0644']; // A valid entry.

    // Each list and why it is wrong.
    $cases = [
        'empty list'            => [],
        'absolute path'         => [array_merge($file, ['path' => '/etc/passwd'])],
        'parent folder'         => [array_merge($file, ['path' => '_functions/../../outside.php'])],
        'backslash'             => [array_merge($file, ['path' => '_functions\\a.php'])],
        'credentials'           => [array_merge($file, ['path' => '_auth_keys/auth_creds.php'])],
        'upload folder'         => [array_merge($file, ['path' => 'Go2My.Link/_uploads/x.php'])],
        'channel marker'        => [array_merge($file, ['path' => '.g2ml-channel'])],
        'same path twice'       => [$file, $file],
        'wrong order'           => [array_merge($file, ['path' => '_functions/b.php']), $file],
        'only capitals differ'  => [array_merge($file, ['path' => '_functions/A.php']), $file],
        'file and folder'       => [array_merge($file, ['path' => '_functions/a']), array_merge($file, ['path' => '_functions/a/b.php'])],
        'bad hash'              => [array_merge($file, ['sha256' => 'x'])],
        'negative size'         => [array_merge($file, ['size' => -1])],
        'size too large'        => [array_merge($file, ['size' => G2ML_UPDATE_MAX_FILE_BYTES + 1])],
        'size as text'          => [array_merge($file, ['size' => '1'])],
        'world-writable'        => [array_merge($file, ['mode' => '0777'])],
        'mode as number'        => [array_merge($file, ['mode' => 644])],
        'extra field'           => [array_merge($file, ['link' => '/etc'])],
        'missing field'         => [array_diff_key($file, ['mode' => true])],
        'path as number'        => [array_merge($file, ['path' => 5])],
    ];

    foreach ($cases as $label => $files) // Each list.
    {
        _g2mlUpdAssertRefused('manifest-files', _g2mlUpdCheckManifest(_g2mlUpdManifestData([$key['id']], ['files' => $files]), $key), $label); // Refused.
    }

    $tooMany = []; // One more file than allowed.

    for ($number = 0; $number <= G2ML_UPDATE_MAX_FILES; $number++) // One over the limit.
    {
        $tooMany[] = array_merge($file, ['path' => sprintf('_functions/f%05d.php', $number)]); // In order.
    }

    // Checked directly: so many entries would also pass the 1 MB manifest limit.
    assert_contains('more than', g2ml_updateCheckManifestFiles($tooMany), 'Too many files'); // Refused.
    assert_same('', g2ml_updateCheckManifestFiles(array_slice($tooMany, 0, G2ML_UPDATE_MAX_FILES)), 'Exactly the limit'); // Accepted.

    $executable = [array_merge($file, ['mode' => '0755'])]; // An executable file.
    assert_true(_g2mlUpdCheckManifest(_g2mlUpdManifestData([$key['id']], ['files' => $executable]), $key)['ok'], 'Mode 0755 is allowed'); // Accepted.
});

test('#384 U2: a genuine release is still refused for another product, a channel the copy does not follow, or a version mismatch', function (): void
{
    $key  = _g2mlUpdKey(); // A throwaway key.
    $id   = [$key['id']]; // The manifest's key list.
    $beta = ['version' => '1.1.0-beta.2', 'channel' => 'beta']; // A beta release.

    _g2mlUpdAssertRefused('wrong-product', _g2mlUpdCheckManifest(_g2mlUpdManifestData($id, ['product' => 'cuercode']), $key), 'Other product'); // Refused.
    _g2mlUpdAssertRefused('wrong-channel', _g2mlUpdCheckManifest(_g2mlUpdManifestData($id, $beta), $key), 'Beta on live'); // Refused.
    _g2mlUpdAssertRefused('wrong-channel', _g2mlUpdCheckManifest(_g2mlUpdManifestData($id, $beta), $key, ['copyChannel' => 'rc']), 'Beta on rc'); // Refused.
    assert_true(_g2mlUpdCheckManifest(_g2mlUpdManifestData($id, $beta), $key, ['copyChannel' => 'beta'])['ok'], 'Beta on beta'); // Accepted.
    assert_true(_g2mlUpdCheckManifest(_g2mlUpdManifestData($id, $beta), $key, ['copyChannel' => 'alpha'])['ok'], 'Beta on alpha'); // Accepted.
    assert_true(_g2mlUpdCheckManifest(_g2mlUpdManifestData($id), $key, ['copyChannel' => 'alpha'])['ok'], 'Stable on alpha'); // Accepted.
    _g2mlUpdAssertRefused('copy-channel-unknown', _g2mlUpdCheckManifest(_g2mlUpdManifestData($id), $key, ['copyChannel' => 'unknown']), 'Unknown copy'); // Refused.

    $bytes     = g2ml_updateCanonicalJson(_g2mlUpdManifestData($id)); // Version 1.1.0.
    $signature = _g2mlUpdSign(G2ML_UPDATE_RELEASE_PREFIX, $bytes, [$key]); // Signed.
    $context   = _g2mlUpdContext([_g2mlUpdEntry($key)]); // Live, on 1.0.0.
    _g2mlUpdAssertRefused('version-mismatch', g2ml_updateVerifyRelease($bytes, $signature, $context, '1.2.0'), 'Source said 1.2.0'); // Refused.
    assert_true(g2ml_updateVerifyRelease($bytes, $signature, $context, '1.1.0')['ok'], 'Source said 1.1.0'); // Accepted.
    assert_true(g2ml_updateVerifyRelease($bytes, $signature, $context, '1.1.0', 73)['ok'], 'Source said 1.1.0 build 73'); // Accepted.
    _g2mlUpdAssertRefused('build-mismatch', g2ml_updateVerifyRelease($bytes, $signature, $context, '1.1.0', 74), 'Source said build 74'); // Refused.
    _g2mlUpdAssertRefused('build-mismatch', g2ml_updateVerifyRelease($bytes, $signature, $context, '1.1.0', '73'), 'Source said build "73" as text'); // Refused.
    _g2mlUpdAssertRefused('build-mismatch', g2ml_updateVerifyRelease($bytes, $signature, $context, '1.1.0', 73.0), 'Source said build 73.0'); // Refused.
});

test('#384 U2: only a higher build whose version does not go back is installed; a rebuild of the same version is', function (): void
{
    $key = _g2mlUpdKey(); // A throwaway key.
    $id  = [$key['id']]; // The manifest's key list.
    $m   = _g2mlUpdManifestData($id); // Version 1.1.0 build 73, from 1.0.0-rc.1.

    // The copy is on 1.0.0 build 72 unless said otherwise.
    assert_true(_g2mlUpdCheckManifest($m, $key)['ok'], 'Newer version, next build'); // Accepted.
    assert_true(_g2mlUpdCheckManifest($m, $key, ['currentVersion' => '1.1.0', 'currentBuild' => 72])['ok'], 'The same version rebuilt with a higher build (agrees with version.php, #384 point 2)'); // Accepted.

    _g2mlUpdAssertRefused('already-installed', _g2mlUpdCheckManifest($m, $key, ['currentVersion' => '1.1.0', 'currentBuild' => 73]), 'Same version and build'); // Refused.
    _g2mlUpdAssertRefused('build-not-newer', _g2mlUpdCheckManifest($m, $key, ['currentBuild' => 73]), 'Newer version but the same build'); // Refused.
    _g2mlUpdAssertRefused('build-not-newer', _g2mlUpdCheckManifest($m, $key, ['currentBuild' => 90]), 'Newer version but an older build (an old signed release sent again)'); // Refused.
    _g2mlUpdAssertRefused('older-version', _g2mlUpdCheckManifest($m, $key, ['currentVersion' => '1.1.1']), 'Higher build of an older version'); // Refused.
    _g2mlUpdAssertRefused('older-version', _g2mlUpdCheckManifest($m, $key, ['currentVersion' => '2.0.0-alpha.1', 'copyChannel' => 'alpha']), 'Stable 1.1.0 on an alpha copy already at 2.0.0-alpha.1'); // Refused.

    $rc = _g2mlUpdManifestData($id, ['version' => '1.1.0-rc.1', 'channel' => 'rc']); // A release candidate, build 73.
    _g2mlUpdAssertRefused('older-version', _g2mlUpdCheckManifest($rc, $key, ['currentVersion' => '1.1.0', 'copyChannel' => 'rc']), 'rc.1 after the stable 1.1.0'); // Refused.
    assert_true(_g2mlUpdCheckManifest($rc, $key, ['currentVersion' => '1.1.0-beta.4', 'copyChannel' => 'rc'])['ok'], 'rc.1 after beta.4'); // Accepted.

    _g2mlUpdAssertRefused('current-version-invalid', _g2mlUpdCheckManifest($m, $key, ['currentVersion' => 'dev']), 'Copy version broken'); // Refused.
    _g2mlUpdAssertRefused('current-build-invalid', _g2mlUpdCheckManifest($m, $key, ['currentBuild' => 0]), 'Copy build number 0'); // Refused.
    _g2mlUpdAssertRefused('current-build-invalid', _g2mlUpdCheckManifest($m, $key, ['currentBuild' => -5]), 'Copy build number negative'); // Refused.

    $needs105 = _g2mlUpdManifestData($id, ['minimumFromVersion' => '1.0.5']); // Needs 1.0.5 first.
    _g2mlUpdAssertRefused('too-old-to-upgrade', _g2mlUpdCheckManifest($needs105, $key, ['currentVersion' => '1.0.4']), 'Below the lowest from-version'); // Refused.
    assert_true(_g2mlUpdCheckManifest($needs105, $key, ['currentVersion' => '1.0.5'])['ok'], 'Exactly the lowest from-version'); // Accepted.

    $sameFrom = _g2mlUpdManifestData($id, ['minimumFromVersion' => '1.1.0']); // A rebuild that needs an earlier build of 1.1.0.
    assert_true(_g2mlUpdCheckManifest($sameFrom, $key, ['currentVersion' => '1.1.0'])['ok'], 'A from-version equal to the release is allowed'); // Accepted.
    _g2mlUpdAssertRefused('too-old-to-upgrade', _g2mlUpdCheckManifest($sameFrom, $key), 'and a copy on 1.0.0 must reach 1.1.0 first'); // Refused.
});

test('#384 U2: an old genuine release cannot be made to look newer by changing its build number', function (): void
{
    $key       = _g2mlUpdKey(); // A throwaway key.
    $bytes     = g2ml_updateCanonicalJson(_g2mlUpdManifestData([$key['id']])); // 1.1.0 build 73, genuinely signed.
    $signature = _g2mlUpdSign(G2ML_UPDATE_RELEASE_PREFIX, $bytes, [$key]); // Its signature.
    $context   = _g2mlUpdContext([_g2mlUpdEntry($key)], ['currentVersion' => '1.1.0', 'currentBuild' => 80]); // A copy already past it.

    _g2mlUpdAssertRefused('build-not-newer', g2ml_updateVerifyRelease($bytes, $signature, $context), 'Replayed as it is'); // Refused.

    $raised = str_replace('"build": 73,', '"build": 99,', $bytes); // The build number raised in the middle.
    assert_not_same($bytes, $raised, 'The test must really change the bytes'); // Changed.
    _g2mlUpdAssertRefused('signature-invalid', g2ml_updateVerifyRelease($raised, $signature, $context), 'Build raised after signing'); // Refused.
});

test('#384 U2: unsupported PHP versions and missing extensions are refused', function (): void
{
    $key = _g2mlUpdKey(); // A throwaway key.
    $id  = [$key['id']]; // The manifest's key list.

    _g2mlUpdAssertRefused('php-too-old', _g2mlUpdCheckManifest(_g2mlUpdManifestData($id), $key, ['phpVersionId' => 80399]), 'PHP 8.3.99 for 8.4'); // Refused.
    assert_true(_g2mlUpdCheckManifest(_g2mlUpdManifestData($id), $key, ['phpVersionId' => 80400])['ok'], 'PHP 8.4.0 for 8.4'); // Accepted.
    _g2mlUpdAssertRefused('php-too-old', _g2mlUpdCheckManifest(_g2mlUpdManifestData($id, ['minimumPhp' => '8.4.2']), $key, ['phpVersionId' => 80401]), 'PHP 8.4.1 for 8.4.2'); // Refused.
    assert_true(_g2mlUpdCheckManifest(_g2mlUpdManifestData($id, ['minimumPhp' => '8.5']), $key, ['phpVersionId' => 80600])['ok'], 'PHP 8.6 for 8.5'); // Accepted.

    $result = _g2mlUpdCheckManifest(_g2mlUpdManifestData($id, ['extensions' => ['sodium', 'zip', 'intl']]), $key); // intl is not loaded.
    _g2mlUpdAssertRefused('extension-missing', $result, 'intl missing'); // Refused.
    assert_contains('intl', $result['message']); // The message names it.

    assert_true(_g2mlUpdCheckManifest(_g2mlUpdManifestData($id, ['extensions' => ['sodium']]), $key, ['extensions' => ['Core', 'Sodium']])['ok'], 'Extension names compared in lower case'); // Accepted.
    assert_true(_g2mlUpdCheckManifest(_g2mlUpdManifestData($id, ['extensions' => []]), $key)['ok'], 'No extensions needed'); // Accepted.
});

test('#384 U2: a signed channel list is read, with a signed build number for each channel', function (): void
{
    $key    = _g2mlUpdKey(); // A throwaway key.
    $bytes  = g2ml_updateCanonicalJson(_g2mlUpdIndexData([$key['id']])); // stable 1.1.0 b73, rc 1.2.0-rc.1 b76, beta 1.2.0-beta.3 b75, no alpha.
    $result = g2ml_updateVerifyChannelIndex($bytes, _g2mlUpdSign(G2ML_UPDATE_CHANNELS_PREFIX, $bytes, [$key]), _g2mlUpdContext([_g2mlUpdEntry($key)])); // Check.

    assert_true($result['ok'], $result['message']); // Accepted.
    assert_same(76, $result['data']['index']['channels']['rc']['build']); // The build comes back as a whole number.
    assert_same(null, $result['data']['index']['channels']['alpha']); // No alpha release yet.

    // Each entry passes the shared rule the way U5 will ask it.
    $rc = $result['data']['index']['channels']['rc']; // The release candidate.
    assert_same('', g2ml_releaseMayBeOffered('rc', $rc['version'], $rc['build'], '1.1.0', 73), 'rc copy on 1.1.0 b73'); // Offered.
    assert_same('wrong-channel', g2ml_releaseMayBeOffered('live', $rc['version'], $rc['build'], '1.1.0', 73), 'live copy'); // Not offered.
});

test('#384 U2: a channel list that is changed, wrongly signed or wrongly shaped is refused', function (): void
{
    $key     = _g2mlUpdKey(); // A throwaway key.
    $other   = _g2mlUpdKey(); // Another trusted key.
    $context = _g2mlUpdContext([_g2mlUpdEntry($key), _g2mlUpdEntry($other)]); // Trusting both.

    // Sign a channel list built from data and check it.
    $check = function (array $data, array $signer) use ($context): array
    {
        $bytes = g2ml_updateCanonicalJson($data); // The exact form.

        return g2ml_updateVerifyChannelIndex($bytes, _g2mlUpdSign(G2ML_UPDATE_CHANNELS_PREFIX, $bytes, [$signer]), $context); // Check.
    };

    $id = [$key['id']]; // The list's key list.

    _g2mlUpdAssertRefused('index-channels', $check(_g2mlUpdIndexData($id, ['stable' => ['version' => '1.2.0-beta.1', 'build' => 74, 'released' => '2026-11-30T10:00:00Z']]), $key), 'Beta version in the stable slot'); // Refused.
    _g2mlUpdAssertRefused('index-channels', $check(_g2mlUpdIndexData($id, ['rc' => ['version' => '1.2.0-rc.1', 'build' => 76]]), $key), 'Entry missing its time'); // Refused.
    _g2mlUpdAssertRefused('index-channels', $check(_g2mlUpdIndexData($id, ['rc' => ['version' => '1.2.0-rc.1', 'build' => 76, 'released' => 'today']]), $key), 'Entry with a bad time'); // Refused.
    _g2mlUpdAssertRefused('index-channels', $check(_g2mlUpdIndexData($id, ['rc' => ['version' => '1.2.0-rc.1', 'released' => '2026-12-01T08:00:00Z']]), $key), 'Entry without a build'); // Refused.

    foreach (['76', 76.5, 0, -1, true, null] as $badBuild) // Build values that are not whole numbers of 1 or more.
    {
        _g2mlUpdAssertRefused('index-channels', $check(_g2mlUpdIndexData($id, ['rc' => ['version' => '1.2.0-rc.1', 'build' => $badBuild, 'released' => '2026-12-01T08:00:00Z']]), $key), 'Entry build ' . var_export($badBuild, true)); // Refused.
    }

    $noAlpha = _g2mlUpdIndexData($id); // A copy of the data.
    unset($noAlpha['channels']['alpha']); // One channel missing.
    _g2mlUpdAssertRefused('index-channels', $check($noAlpha, $key), 'Missing channel'); // Refused.

    $extraChannel = _g2mlUpdIndexData($id); // A copy of the data.
    $extraChannel['channels']['nightly'] = null; // An unknown channel.
    _g2mlUpdAssertRefused('index-channels', $check($extraChannel, $key), 'Extra channel'); // Refused.

    _g2mlUpdAssertRefused('index-fields', $check(array_merge(_g2mlUpdIndexData($id), ['mirror' => 'x']), $key), 'Extra field'); // Refused.
    _g2mlUpdAssertRefused('index-schema', $check(array_merge(_g2mlUpdIndexData($id), ['schema' => 2]), $key), 'Schema 2'); // Refused.
    _g2mlUpdAssertRefused('index-created', $check(array_merge(_g2mlUpdIndexData($id), ['created' => '']), $key), 'No time'); // Refused.
    _g2mlUpdAssertRefused('index-key-ids', $check(array_merge(_g2mlUpdIndexData($id), ['keyIds' => []]), $key), 'No key IDs'); // Refused.
    _g2mlUpdAssertRefused('wrong-product', $check(array_merge(_g2mlUpdIndexData($id), ['product' => 'cuercode']), $key), 'Other product'); // Refused.
    _g2mlUpdAssertRefused('key-not-named', $check(_g2mlUpdIndexData($id), $other), 'Signer not named'); // Refused.

    $bytes     = g2ml_updateCanonicalJson(_g2mlUpdIndexData($id)); // A valid list.
    $decimal   = str_replace('"build": 76,', '"build": 76.0,', $bytes); // A build written by hand as 76.0.
    assert_not_same($bytes, $decimal, 'The test must really change the bytes'); // Changed.
    assert_false(g2ml_updateVerifyChannelIndex($decimal, _g2mlUpdSign(G2ML_UPDATE_CHANNELS_PREFIX, $decimal, [$key]), $context)['ok'], 'Entry build written as 76.0'); // Refused.
    $signature = _g2mlUpdSign(G2ML_UPDATE_CHANNELS_PREFIX, $bytes, [$key]); // Signed.
    $changed   = str_replace('1.2.0-rc.1', '1.2.0-rc.2', $bytes); // Changed after signing.
    _g2mlUpdAssertRefused('signature-invalid', g2ml_updateVerifyChannelIndex($changed, $signature, $context), 'Changed after signing'); // Refused.
    _g2mlUpdAssertRefused('index-too-large', g2ml_updateVerifyChannelIndex(str_repeat(' ', G2ML_UPDATE_INDEX_MAX_BYTES + 1), $signature, $context), 'Over 64 KB'); // Refused.

    $compact = json_encode(_g2mlUpdIndexData($id), JSON_UNESCAPED_SLASHES); // Not the exact form.
    _g2mlUpdAssertRefused('index-not-canonical', g2ml_updateVerifyChannelIndex($compact, _g2mlUpdSign(G2ML_UPDATE_CHANNELS_PREFIX, $compact, [$key]), $context), 'Compact JSON'); // Refused.
});

test('#384 U2: a refusal is written to the server log with its code and words only', function (): void
{
    $logFile  = tempnam(sys_get_temp_dir(), 'g2ml-update-log-'); // A throwaway log.
    $previous = ini_set('error_log', $logFile); // Send error_log() there for now.

    try
    {
        g2ml_updateLogRefusal('release 1.1.0', g2ml_updateRefusal('key-revoked', 'The file is signed only by a key that has been revoked.')); // Log one.
        $written = (string) file_get_contents($logFile); // What was written.
    }
    finally
    {
        ini_set('error_log', (string) $previous); // Put the log back.
        unlink($logFile); // Remove the throwaway log.
    }

    assert_contains('Go2My.Link update: release 1.1.0 refused (key-revoked): The file is signed only by a key that has been revoked.', $written); // One line.
});
