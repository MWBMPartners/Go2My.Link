<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * Unit tests — where updates come from and the daily check (#384, U5).
 *
 * Covers web/_functions/update_sources.php. No real network is used: every
 * test gives the code a fake fetcher. Every key is made here with sodium and
 * thrown away; no real key is used.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #384 (U5)
 */

declare(strict_types=1); // Strict types.

require_once dirname(__DIR__, 2) . '/web/_functions/update_sources.php'; // The code under test.

if (!function_exists('sodium_crypto_sign_keypair')) // This PHP has no sodium.
{
    echo 'SKIPPED: tests/unit/update_sources_test.php — this PHP has no sodium extension, so the update source tests did not run.' . PHP_EOL; // The warning.
    return; // Stop loading this file.
}

// ============================================================================
// Helpers (names start with _g2mlSrc so they cannot clash with other tests)
// ============================================================================

/** @return array{public: string, secret: string, id: string} A throwaway key. */
function _g2mlSrcKey(): array
{
    $pair   = sodium_crypto_sign_keypair(); // A fresh pair.
    $public = sodium_crypto_sign_publickey($pair); // The public half.

    return array('public' => $public, 'secret' => sodium_crypto_sign_secretkey($pair), 'id' => g2ml_updateKeyIdFor($public)); // The key.
}

/** The key-file entry for a test key. */
function _g2mlSrcEntry(array $key): array
{
    return array(
        'keyId'      => $key['id'],
        'publicKey'  => base64_encode($key['public']),
        'validFrom'  => '',
        'validUntil' => '',
        'revoked'    => false,
        'note'       => 'Test key, made by update_sources_test.php',
    ); // An always-valid key.
}

/** A signature file for some bytes. */
function _g2mlSrcSign(string $prefix, string $bytes, array $key): string
{
    return 'ed25519 ' . $key['id'] . ' ' . base64_encode(sodium_crypto_sign_detached($prefix . $bytes, $key['secret'])) . "\n"; // One line.
}

/**
 * The facts about a copy.
 *
 * @param  array $key      The key it trusts.
 * @param  array $changes  Facts to replace.
 * @return array
 */
function _g2mlSrcContext(array $key, array $changes = array()): array
{
    $context = array(
        'currentVersion' => '1.0.0',
        'currentBuild'   => 72,
        'copyChannel'    => 'live',
        'phpVersionId'   => 80400,
        'extensions'     => array('core', 'json', 'mysqli', 'sodium', 'zip'),
        'sodium'         => true,
        'keys'           => array(_g2mlSrcEntry($key)),
        'now'            => 1796126400,
    ); // A live copy on 1.0.0 build 72.

    foreach ($changes as $fact => $value) // Each change.
    {
        $context[$fact] = $value; // Replace it.
    }

    return $context; // The facts.
}

/**
 * A channel list, signed. The channels given replace the defaults.
 *
 * @return array{0: string, 1: string}  The bytes and the signature.
 */
function _g2mlSrcIndex(array $key, array $channels, string $created = '2026-12-01T09:45:00Z'): array
{
    $index = array(
        'schema'   => 1,
        'product'  => 'go2mylink',
        'created'  => $created,
        'keyIds'   => array($key['id']),
        'channels' => array('alpha' => null, 'beta' => null, 'rc' => null, 'stable' => null),
    ); // Every field.

    foreach ($channels as $channel => $entry) // Each given channel.
    {
        $index['channels'][$channel] = $entry; // Set it.
    }

    $bytes = g2ml_updateCanonicalJson($index); // The exact form.

    return array($bytes, _g2mlSrcSign(G2ML_UPDATE_CHANNELS_PREFIX, $bytes, $key)); // Signed.
}

/** One channel entry. */
function _g2mlSrcEntryFor(string $version, int $build): array
{
    return array('version' => $version, 'build' => $build, 'released' => '2026-11-20T10:00:00Z'); // An entry.
}

/**
 * A release manifest, signed.
 *
 * @return array{0: string, 1: string}
 */
function _g2mlSrcManifest(array $key, string $version, int $build): array
{
    $manifest = array(
        'schema'             => 1,
        'product'            => 'go2mylink',
        'version'            => $version,
        'build'              => $build,
        'channel'            => g2ml_versionChannel($version),
        'commit'             => str_repeat('a1', 20),
        'created'            => '2026-12-01T09:30:00Z',
        'minimumFromVersion' => '1.0.0-rc.1',
        'minimumPhp'         => '8.4',
        'extensions'         => array('json', 'mysqli', 'sodium'),
        'archive'            => array('name' => 'go2mylink-' . $version . '-build' . $build . '.zip', 'size' => 1048576, 'sha256' => str_repeat('b2', 32)),
        'files'              => array(
            array('path' => 'Go2My.Link/public_html/index.php', 'sha256' => str_repeat('e5', 32), 'size' => 4000, 'mode' => '0644'),
            array('path' => '_functions/update_keys.php', 'sha256' => str_repeat('f6', 32), 'size' => 900, 'mode' => '0644'),
            array('path' => '_functions/version.php', 'sha256' => str_repeat('07', 32), 'size' => 2000, 'mode' => '0644'),
        ),
        'stepsSha256'        => str_repeat('18', 32),
        'keyIds'             => array($key['id']),
    ); // Valid.

    $bytes = g2ml_updateCanonicalJson($manifest); // The exact form.

    return array($bytes, _g2mlSrcSign(G2ML_UPDATE_RELEASE_PREFIX, $bytes, $key)); // Signed.
}

/**
 * A fake fetcher that answers from a table of addresses and keeps a log.
 *
 * @param  array $answers  address => body (a string), or false for a failure.
 * @param  array $log      Every address asked, in order (filled in).
 * @return callable
 */
function _g2mlSrcFetcher(array $answers, array &$log): callable
{
    return function (string $url, int $maxBytes) use ($answers, &$log): array
    {
        $log[] = $url; // Remember it.

        if (!array_key_exists($url, $answers) || $answers[$url] === false) // Nothing there.
        {
            return array('ok' => false, 'status' => 404, 'body' => '', 'error' => 'status-404'); // Not found.
        }

        return array('ok' => true, 'status' => 200, 'body' => $answers[$url], 'error' => ''); // Found.
    };
}

/** The addresses of the channel list and its signature. */
function _g2mlSrcIndexUrls(): array
{
    return array(
        'https://github.com/MWBMPartners/Go2My.Link/releases/download/update-index/channels.json',
        'https://github.com/MWBMPartners/Go2My.Link/releases/download/update-index/channels.json.sig',
    ); // Both.
}

/** A fresh private folder with an _auth_keys folder in it. */
function _g2mlSrcCopy(): string
{
    $root = sys_get_temp_dir() . '/g2ml-us-' . bin2hex(random_bytes(6)); // Its own folder.
    mkdir($root . '/_auth_keys', 0700, true); // The private folder.

    return $root; // Made.
}

/** Remember nothing yet. */
function _g2mlSrcSeen(): array
{
    return array('created' => 0, 'builds' => array()); // Nothing seen.
}

// ============================================================================
// Addresses, the host list and the headers
// ============================================================================

test('#384 U5: only https addresses on the host list are allowed', function (): void
{
    foreach (g2ml_updateAllowedHosts() as $host) // Each listed host.
    {
        assert_true(g2ml_updateUrlIsAllowed('https://' . $host . '/x'), $host); // Allowed.
    }

    assert_false(g2ml_updateUrlIsAllowed('http://github.com/x'), 'plain http'); // Refused.
    assert_false(g2ml_updateUrlIsAllowed('HTTPS://github.com/x'), 'upper-case scheme is not guessed at'); // Refused.
    assert_false(g2ml_updateUrlIsAllowed('https://example.com/x'), 'another host'); // Refused.
    assert_false(g2ml_updateUrlIsAllowed('https://github.com.evil.example/x'), 'a host that only starts with a listed one'); // Refused.
    assert_false(g2ml_updateUrlIsAllowed('https://evil.example/github.com'), 'a listed name in the path'); // Refused.
    assert_false(g2ml_updateUrlIsAllowed('https://user@github.com/x'), 'a user name'); // Refused.
    assert_false(g2ml_updateUrlIsAllowed('https://github.com:8443/x'), 'another port'); // Refused.
    assert_false(g2ml_updateUrlIsAllowed("https://github.com/x\r\nHost: evil"), 'a line break'); // Refused.
    assert_false(g2ml_updateUrlIsAllowed('https://github.com/a b'), 'a space'); // Refused.
    assert_false(g2ml_updateUrlIsAllowed('file:///etc/passwd'), 'a file'); // Refused.
    assert_false(g2ml_updateUrlIsAllowed(''), 'empty'); // Refused.
});

test('#384 U5: a tag with a plus sign becomes a safe address, and odd tags or names become none', function (): void
{
    assert_same('v1.2.0+build73', g2ml_updateTagName('1.2.0', 73)); // The one form (the same as scripts/release-lib.php).

    $url = g2ml_updateReleaseFileUrl('v1.2.0+build73', 'release-manifest.json'); // The manifest.
    assert_same('https://github.com/MWBMPartners/Go2My.Link/releases/download/v1.2.0%2Bbuild73/release-manifest.json', $url); // The plus is encoded.
    assert_true(g2ml_updateUrlIsAllowed($url)); // And it is allowed.

    assert_same('https://github.com/MWBMPartners/Go2My.Link/releases/download/v1.2.0-rc.1%2Bbuild75/release-manifest.json', g2ml_updateReleaseFileUrl('v1.2.0-rc.1+build75', 'release-manifest.json')); // A pre-release.

    foreach (array('v1.2.0', 'v1.2.0+build73/../x', 'v1.2.0+build', 'v1.2.0+build1234567', '1.2.0+build73', 'v1.2.0+build73?x=1', "v1.2.0+build73\n", 'update-index/x', '') as $tag) // Odd tags.
    {
        assert_same('', g2ml_updateReleaseFileUrl($tag, 'release-manifest.json'), 'tag: ' . $tag); // None.
    }

    foreach (array('../x', 'a/b', '.', '..', 'a b', '', 'x?y', str_repeat('a', 101)) as $file) // Odd file names.
    {
        assert_same('', g2ml_updateReleaseFileUrl('v1.2.0+build73', $file), 'file: ' . $file); // None.
    }
});

test('#384 U5: the headers come from one function and carry no token today', function (): void
{
    $headers = g2ml_updateRequestHeaders('github.com'); // The headers.

    assert_true(count($headers) >= 1); // Something.

    foreach ($headers as $line) // Each line.
    {
        assert_false(stripos($line, 'authorization') !== false, 'No token is sent while the repository is public (D-153)'); // None.
    }

    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/update_sources.php'); // The code.
    assert_same(1, substr_count($source, 'g2ml_updateRequestHeaders($host)'), 'Only the real fetcher calls it, in one place'); // One place.
});

test('#384 U5: the real fetcher refuses an address off the list before any request', function (): void
{
    $result = g2ml_updateHttpFetch('http://github.com/x', 100); // Plain http.
    assert_false($result['ok']); // Refused.
    assert_same('address-not-allowed', $result['error']); // For this reason.

    $result = g2ml_updateHttpFetch('https://example.com/x', 100); // Another host.
    assert_same('address-not-allowed', $result['error']); // For this reason.
});

test('#384 U5: the limited fetcher stops off-list addresses, counts requests and survives a throwing fetcher', function (): void
{
    $log     = array(); // Addresses reached.
    $inner   = _g2mlSrcFetcher(array('https://github.com/a' => 'x'), $log); // A fake.
    $limited = g2ml_updateLimitedFetcher($inner, 2); // Two requests.

    assert_same('address-not-allowed', $limited('https://example.com/a', 10)['error']); // Off the list.
    assert_same(0, count($log), 'An off-list address never reaches the fetcher'); // Not sent.

    assert_true($limited('https://github.com/a', 10)['ok']); // One.
    assert_true($limited('https://github.com/a', 10)['ok']); // Two.
    assert_same('too-many-requests', $limited('https://github.com/a', 10)['error']); // Three is too many.
    assert_same(2, count($log)); // Only two went out.

    $big = g2ml_updateLimitedFetcher(function (string $url, int $max): array
    {
        return array('ok' => true, 'status' => 200, 'body' => str_repeat('a', 11), 'error' => ''); // More than allowed.
    }, 5); // A fetcher that over-delivers.
    assert_same('too-large', $big('https://github.com/a', 10)['error']); // Refused.

    $throws = g2ml_updateLimitedFetcher(function (string $url, int $max): array
    {
        throw new RuntimeException('boom'); // Breaks.
    }, 5); // A fetcher that throws.
    assert_same('fetcher-threw', $throws('https://github.com/a', 10)['error']); // Quiet failure.
});

// ============================================================================
// The channel list route
// ============================================================================

test('#384 U5: a signed channel list names a newer stable release; two downloads, no API call', function (): void
{
    $key = _g2mlSrcKey(); // A key.
    list($bytes, $signature) = _g2mlSrcIndex($key, array('stable' => _g2mlSrcEntryFor('1.1.0', 73), 'rc' => _g2mlSrcEntryFor('1.2.0-rc.1', 76))); // The list.
    $urls = _g2mlSrcIndexUrls(); // Its addresses.
    $log  = array(); // Asked.
    $seen = _g2mlSrcSeen(); // Remembered.

    $answer = g2ml_updateCheckLatest(_g2mlSrcContext($key), _g2mlSrcFetcher(array($urls[0] => $bytes, $urls[1] => $signature), $log), $seen); // Ask.

    assert_same('found', $answer['status'], $answer['error']); // Found.
    assert_same('github', $answer['source']); // From GitHub.
    assert_same('1.1.0', $answer['version'], 'A live copy takes stable only'); // Not the rc.
    assert_same(73, $answer['build']); // The build.
    assert_same('stable', $answer['channel']); // Its channel.
    assert_same('https://github.com/MWBMPartners/Go2My.Link/releases/download/v1.1.0%2Bbuild73/release-manifest.json', $answer['manifestUrl']); // Safe address.
    assert_same($answer['manifestUrl'] . '.sig', $answer['signatureUrl']); // Signature beside it.
    assert_false($answer['verified'], 'The manifest is checked later, against this version and build'); // Not yet.
    assert_same($urls, $log, 'Only the list and its signature were fetched'); // No API.
    assert_same(73, $seen['builds']['stable']); // Remembered.
    assert_same(73, $seen['builds']['stable']); // Remembered.
});

test('#384 U5: nothing is offered when the copy is up to date or the list is empty', function (): void
{
    $key = _g2mlSrcKey(); // A key.
    $urls = _g2mlSrcIndexUrls(); // Addresses.

    list($bytes, $signature) = _g2mlSrcIndex($key, array('stable' => _g2mlSrcEntryFor('1.1.0', 73))); // The list.
    $log  = array(); // Asked.
    $seen = _g2mlSrcSeen(); // Remembered.
    $answer = g2ml_updateCheckLatest(_g2mlSrcContext($key, array('currentVersion' => '1.1.0', 'currentBuild' => 73)), _g2mlSrcFetcher(array($urls[0] => $bytes, $urls[1] => $signature), $log), $seen); // Ask.
    assert_same('none', $answer['status']); // Nothing newer.

    list($empty, $emptySignature) = _g2mlSrcIndex($key, array()); // Every channel empty.
    $seen = _g2mlSrcSeen(); // Remembered.
    $answer = g2ml_updateCheckLatest(_g2mlSrcContext($key), _g2mlSrcFetcher(array($urls[0] => $empty, $urls[1] => $emptySignature), $log), $seen); // Ask.
    assert_same('none', $answer['status']); // Nothing.
});

test('#384 U5: a copy is never offered a channel it does not follow, or a lower build, or an older version', function (): void
{
    $key  = _g2mlSrcKey(); // A key.
    $urls = _g2mlSrcIndexUrls(); // Addresses.
    $log  = array(); // Asked.

    list($bytes, $signature) = _g2mlSrcIndex($key, array('alpha' => _g2mlSrcEntryFor('1.2.0-alpha.1', 90), 'rc' => _g2mlSrcEntryFor('1.2.0-rc.1', 80))); // Only pre-releases.
    $seen = _g2mlSrcSeen(); // Remembered.
    $answer = g2ml_updateCheckLatest(_g2mlSrcContext($key), _g2mlSrcFetcher(array($urls[0] => $bytes, $urls[1] => $signature), $log), $seen); // A live copy.
    assert_same('none', $answer['status'], 'Live follows stable only'); // Nothing.

    $seen = _g2mlSrcSeen(); // Remembered.
    $answer = g2ml_updateCheckLatest(_g2mlSrcContext($key, array('copyChannel' => 'alpha')), _g2mlSrcFetcher(array($urls[0] => $bytes, $urls[1] => $signature), $log), $seen); // An alpha copy.
    assert_same('1.2.0-rc.1', $answer['version'], 'Alpha follows every channel; the higher version (rc over alpha) is chosen'); // Chosen by version.

    list($old, $oldSignature) = _g2mlSrcIndex($key, array('stable' => _g2mlSrcEntryFor('0.9.0', 80))); // A lower version with a higher build.
    $seen = _g2mlSrcSeen(); // Remembered.
    $answer = g2ml_updateCheckLatest(_g2mlSrcContext($key), _g2mlSrcFetcher(array($urls[0] => $old, $urls[1] => $oldSignature), $log), $seen); // Ask.
    assert_same('none', $answer['status'], 'An older version is never offered, whatever its build'); // Refused by the shared rule.
});

test('#384 U5: releases with no order between them (1.5.0-rc.1 build 75 against 1.4.1 build 76) follow the written rule', function (): void
{
    $key  = _g2mlSrcKey(); // A key.
    $urls = _g2mlSrcIndexUrls(); // Addresses.
    $log  = array(); // Asked.
    list($bytes, $signature) = _g2mlSrcIndex($key, array('rc' => _g2mlSrcEntryFor('1.5.0-rc.1', 75), 'stable' => _g2mlSrcEntryFor('1.4.1', 76))); // The pair.
    $fetcher = _g2mlSrcFetcher(array($urls[0] => $bytes, $urls[1] => $signature), $log); // Fake.

    $seen = _g2mlSrcSeen(); // Remembered.
    $answer = g2ml_updateCheckLatest(_g2mlSrcContext($key, array('copyChannel' => 'rc', 'currentVersion' => '1.4.0', 'currentBuild' => 74)), $fetcher, $seen); // A copy that follows both.
    assert_same('1.5.0-rc.1', $answer['version'], 'The higher version is offered'); // By version.

    $seen = _g2mlSrcSeen(); // Remembered.
    $answer = g2ml_updateCheckLatest(_g2mlSrcContext($key, array('copyChannel' => 'rc', 'currentVersion' => '1.5.0-rc.1', 'currentBuild' => 75)), $fetcher, $seen); // After taking it.
    assert_same('none', $answer['status'], 'The other is then refused, so the two never swap'); // Stable.

    $seen = _g2mlSrcSeen(); // Remembered.
    $answer = g2ml_updateCheckLatest(_g2mlSrcContext($key, array('currentVersion' => '1.4.0', 'currentBuild' => 74)), $fetcher, $seen); // A live copy.
    assert_same('1.4.1', $answer['version']); // Stable only.

    $pick = g2ml_updatePickBest(array(
        array('channel' => 'stable', 'version' => '1.4.1', 'build' => 90),
        array('channel' => 'stable', 'version' => '1.4.1', 'build' => 95),
    )); // A rebuild of the same version.
    assert_same(95, $pick['build'], 'The same version: the higher build'); // By build.
    assert_same(null, g2ml_updatePickBest(array())); // Nothing to pick.
});

test('#384 U5: an old list sent again, or a list naming a lower build, is refused and the replay memory only moves forward', function (): void
{
    $key  = _g2mlSrcKey(); // A key.
    $urls = _g2mlSrcIndexUrls(); // Addresses.
    $log  = array(); // Asked.
    $context = _g2mlSrcContext($key); // A live copy.

    list($new, $newSignature) = _g2mlSrcIndex($key, array('stable' => _g2mlSrcEntryFor('1.1.0', 73)), '2026-12-02T10:00:00Z'); // The newer list.
    $seen = _g2mlSrcSeen(); // Remembered.
    $answer = g2ml_updateGithubFromIndex($context, _g2mlSrcFetcher(array($urls[0] => $new, $urls[1] => $newSignature), $log), $seen); // Accepted.
    assert_same('found', $answer['status']); // Found.
    assert_same(g2ml_updateParseTime('2026-12-02T10:00:00Z'), $seen['created']); // Its time is remembered.

    list($old, $oldSignature) = _g2mlSrcIndex($key, array('stable' => _g2mlSrcEntryFor('1.1.0', 73)), '2026-12-01T10:00:00Z'); // An older, genuinely signed list.
    $before = $seen; // What was remembered.
    $answer = g2ml_updateGithubFromIndex($context, _g2mlSrcFetcher(array($urls[0] => $old, $urls[1] => $oldSignature), $log), $seen); // Sent again.
    assert_same('invalid', $answer['status']); // Refused.
    assert_contains('index-older', $answer['error']); // For this reason.
    assert_same($before, $seen, 'A refused list changes nothing'); // Unchanged.

    list($lower, $lowerSignature) = _g2mlSrcIndex($key, array('stable' => _g2mlSrcEntryFor('1.0.5', 70)), '2026-12-03T10:00:00Z'); // Newer list, older faulty release.
    $answer = g2ml_updateGithubFromIndex($context, _g2mlSrcFetcher(array($urls[0] => $lower, $urls[1] => $lowerSignature), $log), $seen); // Ask.
    assert_same('invalid', $answer['status']); // Refused.
    assert_contains('index-rollback', $answer['error']); // For this reason.
    assert_same($before, $seen, 'A refused list changes nothing'); // Unchanged.

    list($same, $sameSignature) = _g2mlSrcIndex($key, array('stable' => _g2mlSrcEntryFor('1.1.0', 73)), '2026-12-02T10:00:00Z'); // The same list again.
    $answer = g2ml_updateGithubFromIndex($context, _g2mlSrcFetcher(array($urls[0] => $same, $urls[1] => $sameSignature), $log), $seen); // Ask.
    assert_same('found', $answer['status'], 'The same list fetched twice is fine'); // Accepted.
});

test('#384 U5: a list with a wrong signature, a wrong key or a changed byte is never read', function (): void
{
    $key   = _g2mlSrcKey(); // The trusted key.
    $other = _g2mlSrcKey(); // Another key.
    $urls  = _g2mlSrcIndexUrls(); // Addresses.
    $log   = array(); // Asked.

    list($bytes, $signature) = _g2mlSrcIndex($other, array('stable' => _g2mlSrcEntryFor('1.1.0', 73))); // Signed by the wrong key.
    $seen = _g2mlSrcSeen(); // Remembered.
    $answer = g2ml_updateGithubFromIndex(_g2mlSrcContext($key), _g2mlSrcFetcher(array($urls[0] => $bytes, $urls[1] => $signature), $log), $seen); // Ask.
    assert_same('invalid', $answer['status']); // Refused.
    assert_same(_g2mlSrcSeen(), $seen, 'Nothing is remembered from an unproved list'); // Unchanged.

    list($good, $goodSignature) = _g2mlSrcIndex($key, array('stable' => _g2mlSrcEntryFor('1.1.0', 73))); // Good.
    $changed = str_replace('"build": 73', '"build": 99', $good); // One value changed.
    assert_not_same($good, $changed); // Really changed.
    $answer = g2ml_updateGithubFromIndex(_g2mlSrcContext($key), _g2mlSrcFetcher(array($urls[0] => $changed, $urls[1] => $goodSignature), $log), $seen); // Ask.
    assert_same('invalid', $answer['status']); // Refused.
});

// ============================================================================
// The API fallback
// ============================================================================

test('#384 U5: when the list cannot be read the API is asked and the release is proved by its signed manifest', function (): void
{
    $key  = _g2mlSrcKey(); // A key.
    $log  = array(); // Asked.
    $tagUrl = 'https://github.com/MWBMPartners/Go2My.Link/releases/download/v1.1.0%2Bbuild73/release-manifest.json'; // The manifest.
    list($manifest, $signature) = _g2mlSrcManifest($key, '1.1.0', 73); // Signed.

    $releases = json_encode(array(
        array('tag_name' => 'update-index', 'draft' => false),
        array('tag_name' => 'v1.3.0+build90', 'draft' => true),
        array('tag_name' => 'not-a-release', 'draft' => false),
        array('tag_name' => 'v1.1.0+build73', 'draft' => false),
        array('tag_name' => 'v1.0.0+build72', 'draft' => false),
    )); // What the API says.

    $seen = _g2mlSrcSeen(); // Remembered.
    $answer = g2ml_updateCheckLatest(_g2mlSrcContext($key), _g2mlSrcFetcher(array(
        g2ml_updateApiListUrl() => $releases,
        $tagUrl => $manifest,
        $tagUrl . '.sig' => $signature,
    ), $log), $seen); // The list route has no files.

    assert_same('found', $answer['status'], $answer['error']); // Found.
    assert_same('1.1.0', $answer['version'], 'The draft and the odd tags are skipped'); // Right one.
    assert_true($answer['verified'], 'Proved here by the signed manifest'); // Proved.
    assert_same(73, $seen['builds']['stable']); // Remembered.
    assert_true(in_array(g2ml_updateApiListUrl(), $log, true)); // The API was asked.
});

test('#384 U5: the API route refuses a release whose signed manifest says something else, and drops builds below the remembered one', function (): void
{
    $key  = _g2mlSrcKey(); // A key.
    $log  = array(); // Asked.
    $url  = 'https://github.com/MWBMPartners/Go2My.Link/releases/download/v1.1.0%2Bbuild74/release-manifest.json'; // The manifest for the tag.
    list($manifest, $signature) = _g2mlSrcManifest($key, '1.1.0', 73); // Genuinely signed, but build 73, not 74.
    $releases = json_encode(array(array('tag_name' => 'v1.1.0+build74', 'draft' => false))); // The tag claims 74.

    $seen = _g2mlSrcSeen(); // Remembered.
    $answer = g2ml_updateGithubFromApi(_g2mlSrcContext($key), _g2mlSrcFetcher(array(g2ml_updateApiListUrl() => $releases, $url => $manifest, $url . '.sig' => $signature), $log), $seen); // Ask.
    assert_same('invalid', $answer['status']); // Refused.
    assert_contains('build-mismatch', $answer['error']); // The tag's build is not the signed one.
    assert_same(_g2mlSrcSeen(), $seen); // Nothing remembered.

    $seen = array('created' => 0, 'builds' => array('stable' => 80)); // A higher stable build was seen before.
    $releases = json_encode(array(array('tag_name' => 'v1.1.0+build73', 'draft' => false))); // An older release.
    $answer = g2ml_updateGithubFromApi(_g2mlSrcContext($key), _g2mlSrcFetcher(array(g2ml_updateApiListUrl() => $releases), $log), $seen); // Ask.
    assert_same('none', $answer['status'], 'An older faulty release is not offered again'); // Dropped.
});

test('#384 U5: an unreadable answer or no network leaves the answer unreachable or invalid, never a fault', function (): void
{
    $key = _g2mlSrcKey(); // A key.
    $log = array(); // Asked.

    $seen = _g2mlSrcSeen(); // Remembered.
    $answer = g2ml_updateCheckLatest(_g2mlSrcContext($key), _g2mlSrcFetcher(array(), $log), $seen); // Everything fails.
    assert_same('unreachable', $answer['status']); // Quiet failure.
    assert_true(count($log) <= G2ML_UPDATE_MAX_REQUESTS, 'Bounded requests'); // Limited.

    $answer = g2ml_updateCheckLatest(_g2mlSrcContext($key), _g2mlSrcFetcher(array(g2ml_updateApiListUrl() => 'not json'), $log), $seen); // Rubbish.
    assert_same('invalid', $answer['status']); // Invalid.

    $answer = g2ml_updateCheckLatest(_g2mlSrcContext($key), function (string $url, int $max): array
    {
        throw new RuntimeException('network exploded'); // Broken.
    }, $seen); // A fetcher that throws.
    assert_same('unreachable', $answer['status']); // Still quiet.
});

// ============================================================================
// MWBM Updater and the order of sources
// ============================================================================

test('#384 U5: MWBM Updater is an empty interface that says it is not available, and GitHub is asked next', function (): void
{
    $key    = _g2mlSrcKey(); // A key.
    $log    = array(); // Asked.
    $seen   = _g2mlSrcSeen(); // Remembered.
    $answer = g2ml_updateSourceLatest('mwbm-updater', _g2mlSrcContext($key), _g2mlSrcFetcher(array(), $log), $seen); // Ask it.

    assert_same('unreachable', $answer['status']); // Moves on.
    assert_same('not available', $answer['error']); // Says so.
    assert_same(0, count($log), 'It makes no network call'); // None.

    assert_same(array('mwbm-updater', 'github'), g2ml_updateSourceOrder()); // The Updater first, later.

    $unknown = g2ml_updateSourceLatest('somewhere-else', _g2mlSrcContext($key), _g2mlSrcFetcher(array(), $log), $seen); // Not a source.
    assert_same('invalid', $unknown['status']); // Refused.

    $broken = g2ml_updateSourceLatest('github', array('currentVersion' => '1.0.0'), _g2mlSrcFetcher(array(), $log), $seen); // Incomplete facts.
    assert_same('invalid', $broken['status']); // Refused.
    assert_same(0, count($log)); // No network.
});

// ============================================================================
// The daily check
// ============================================================================

test('#384 U5: the daily check runs once, keeps its answer in the private file, and is not due again for a day', function (): void
{
    $key  = _g2mlSrcKey(); // A key.
    $root = _g2mlSrcCopy(); // A private folder.
    $urls = _g2mlSrcIndexUrls(); // Addresses.
    list($bytes, $signature) = _g2mlSrcIndex($key, array('stable' => _g2mlSrcEntryFor('1.1.0', 73))); // The list.
    $log  = array(); // Asked.
    $now  = 1796126400; // The time.

    assert_true(g2ml_updateCheckIsDue($root, $now), 'Never checked, so due'); // Due.
    assert_true(g2ml_updateRunDailyCheck($root, $now, _g2mlSrcFetcher(array($urls[0] => $bytes, $urls[1] => $signature), $log), _g2mlSrcContext($key))); // Runs.
    assert_same(2, count($log)); // Two downloads.

    $file = g2ml_updateCheckFilePath($root); // The file.
    assert_true(is_file($file)); // Written.
    assert_same('0600', substr(sprintf('%o', fileperms($file)), -4), 'Private'); // Mode.

    $last = g2ml_updateLastAnswer($root); // What is kept.
    assert_same('found', $last['status']); // Found.
    assert_same('1.1.0', $last['version']); // The release.

    assert_false(g2ml_updateCheckIsDue($root, $now + 3600), 'An hour later: not due'); // Not due.
    assert_false(g2ml_updateRunDailyCheck($root, $now + 3600, _g2mlSrcFetcher(array(), $log), _g2mlSrcContext($key)), 'Not run'); // Skipped.
    assert_same(2, count($log), 'No further downloads'); // None.
    assert_false(g2ml_updateCheckIsDue($root, $now + G2ML_UPDATE_CHECK_INTERVAL - 1)); // Still not.
    assert_true(g2ml_updateCheckIsDue($root, $now + G2ML_UPDATE_CHECK_INTERVAL), 'A day later: due'); // Due.

    $memory = g2ml_updateReadMemory($root); // What is remembered.
    assert_same(73, $memory['seen']['builds']['stable'], 'The replay memory is kept'); // Kept.
});

test('#384 U5: a failed check is tried again after six hours, not at once; a copy nothing identifies makes no network call', function (): void
{
    $key  = _g2mlSrcKey(); // A key.
    $root = _g2mlSrcCopy(); // A private folder.
    $log  = array(); // Asked.
    $now  = 1796126400; // The time.

    assert_true(g2ml_updateRunDailyCheck($root, $now, _g2mlSrcFetcher(array(), $log), _g2mlSrcContext($key))); // Fails quietly, and is noted.
    assert_same('unreachable', g2ml_updateLastAnswer($root)['status']); // Kept.
    assert_false(g2ml_updateCheckIsDue($root, $now + G2ML_UPDATE_RETRY_INTERVAL - 1)); // Not yet.
    assert_true(g2ml_updateCheckIsDue($root, $now + G2ML_UPDATE_RETRY_INTERVAL)); // Six hours.

    $other = _g2mlSrcCopy(); // Another copy.
    $log   = array(); // Asked.
    g2ml_updateRunDailyCheck($other, $now, _g2mlSrcFetcher(array(), $log), _g2mlSrcContext($key, array('copyChannel' => 'unknown'))); // Nothing identifies it.
    assert_same(0, count($log), 'No network call'); // None.
    assert_same('none', g2ml_updateLastAnswer($other)['status']); // Offered nothing.

    $third = _g2mlSrcCopy(); // And another.
    g2ml_updateRunDailyCheck($third, $now, _g2mlSrcFetcher(array(), $log), _g2mlSrcContext($key, array('sodium' => false))); // No sodium.
    assert_same(0, count($log), 'No network call without sodium'); // None.
    assert_same('invalid', g2ml_updateLastAnswer($third)['status']); // Said so.
});

test('#384 U5: no private folder, or one that cannot be written, means the check is never due and never runs', function (): void
{
    $key  = _g2mlSrcKey(); // A key.
    $log  = array(); // Asked.
    $none = sys_get_temp_dir() . '/g2ml-us-missing-' . bin2hex(random_bytes(6)); // No such folder.

    assert_false(g2ml_updateCheckIsDue($none, 1796126400)); // Not due.
    assert_false(g2ml_updateRunDailyCheck($none, 1796126400, _g2mlSrcFetcher(array(), $log), _g2mlSrcContext($key))); // Not run.
    assert_same(0, count($log)); // No network.
});

test('#384 U5: a damaged or oversized private file is ignored, and odd values in it never reach a page', function (): void
{
    $root = _g2mlSrcCopy(); // A private folder.
    $file = g2ml_updateCheckFilePath($root); // The file.

    file_put_contents($file, 'not json at all'); // Rubbish.
    assert_same(g2ml_updateEmptyMemory(), g2ml_updateReadMemory($root)); // Defaults.

    file_put_contents($file, str_repeat('a', G2ML_UPDATE_CHECK_FILE_MAX_BYTES + 1)); // Too large.
    assert_same(g2ml_updateEmptyMemory(), g2ml_updateReadMemory($root)); // Defaults.

    file_put_contents($file, json_encode(array(
        'checkedAt' => 'yesterday',
        'nextAt'    => -5,
        'seen'      => array('created' => 'x', 'builds' => array('stable' => 0, 'rc' => 12.5, 'beta' => 5, 'other' => 9)),
        'result'    => array('status' => 'found', 'version' => 5, 'notes' => '<script>', 'source' => 'github'),
    ))); // Odd values.
    $memory = g2ml_updateReadMemory($root); // Read.
    assert_same(0, $memory['checkedAt']); // Dropped.
    assert_same(0, $memory['nextAt']); // Dropped.
    assert_same(array('beta' => 5), $memory['seen']['builds'], 'Only valid builds in the four channels'); // Kept.
    assert_same('', $memory['result']['version'], 'A wrong type is replaced by the default'); // Dropped.
});

test('#384 U5: the daily check is started only for the main site, and only where the page can be sent first', function (): void
{
    $init = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_includes/page_init.php'); // The page start-up.

    assert_same(1, preg_match("/g2ml_getComponent\(\) === 'A'[^\n]*update_sources\.php/", $init), 'Component A only, and only then is the file loaded'); // Restricted.
    assert_contains('g2ml_updateScheduleDailyCheck(G2ML_ROOT)', $init); // Kept for after the page.

    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/update_sources.php'); // The code.
    assert_false(strpos($source, 'register_shutdown_function(') !== false, 'No shutdown step: it would hold the page back on some servers'); // Absent.
    assert_false(strpos($source, 'curl_close') !== false, 'curl_close is deprecated'); // Absent.
});

test('#384 U5: with no way to send the page first the check is not kept at all; with one it is kept and runs afterwards', function (): void
{
    require_once dirname(__DIR__, 2) . '/web/_functions/auth.php'; // g2ml_afterResponse() and g2ml_responseFinisher().

    $key  = _g2mlSrcKey(); // A key.
    $root = _g2mlSrcCopy(); // A private folder.
    $log  = array(); // Asked.
    unset($GLOBALS['_g2ml_after_response']); // Nothing kept.

    assert_false(g2ml_updateScheduleDailyCheck($root, '', _g2mlSrcFetcher(array(), $log), _g2mlSrcContext($key)), 'No finisher: not kept'); // Refused.
    assert_true(empty($GLOBALS['_g2ml_after_response']), 'Nothing was queued'); // Not queued.
    assert_same(0, count($log), 'And nothing was fetched on the visitor\'s request'); // No network.
    assert_false(is_file(g2ml_updateCheckFilePath($root)), 'No file was written either'); // Untouched.

    assert_true(g2ml_updateScheduleDailyCheck($root, 'fastcgi_finish_request', _g2mlSrcFetcher(array(), $log), _g2mlSrcContext($key)), 'With a finisher: kept'); // Kept.
    assert_same(1, count($GLOBALS['_g2ml_after_response'])); // One piece of work.
    assert_same(0, count($log), 'Kept, not yet run: nothing fetched while the page is built'); // No network yet.

    $GLOBALS['_g2ml_after_response'][0]['work'](); // What runs after the page has gone.
    unset($GLOBALS['_g2ml_after_response']); // Tidy up.
    assert_true(count($log) > 0, 'The work does the fetching'); // Fetched.
    assert_true(is_file(g2ml_updateCheckFilePath($root))); // Noted.
});

test('#384 U5: a wait time far in the future, or a list made far in the future, cannot block the check for good', function (): void
{
    $key  = _g2mlSrcKey(); // A key.
    $root = _g2mlSrcCopy(); // A private folder.
    $now  = 1796126400; // The time.

    $memory = g2ml_updateEmptyMemory(); // Empty.
    $memory['nextAt'] = $now + 10 * 86400; // Ten days ahead.
    assert_true(g2ml_updateWriteMemory($root, $memory)); // Written.
    assert_true(g2ml_updateCheckIsDue($root, $now), 'More than a day ahead counts as due'); // Due.

    $memory['nextAt'] = $now + 3600; // An hour ahead.
    g2ml_updateWriteMemory($root, $memory); // Written.
    assert_false(g2ml_updateCheckIsDue($root, $now), 'A normal wait still holds'); // Not due.

    $urls = _g2mlSrcIndexUrls(); // Addresses.
    $log  = array(); // Asked.
    list($bytes, $signature) = _g2mlSrcIndex($key, array('stable' => _g2mlSrcEntryFor('1.1.0', 73)), '2027-12-01T00:00:00Z'); // Made a year ahead.
    $seen = _g2mlSrcSeen(); // Remembered.
    $answer = g2ml_updateGithubFromIndex(_g2mlSrcContext($key), _g2mlSrcFetcher(array($urls[0] => $bytes, $urls[1] => $signature), $log), $seen); // Ask.
    assert_same('invalid', $answer['status']); // Refused.
    assert_contains('index-future', $answer['error']); // For this reason.
    assert_same(_g2mlSrcSeen(), $seen, 'Nothing remembered'); // Unchanged.
});

test('#384 U5: nothing in the source downloads an archive or installs anything', function (): void
{
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/update_sources.php'); // The code.

    foreach (array('ZipArchive', 'extractTo', 'file_put_contents($path', 'unzip', 'shell_exec', 'system(', 'passthru') as $word) // Things only U6 or U7 may do.
    {
        assert_false(strpos($source, $word) !== false, 'U5 must not use ' . $word); // Absent.
    }

    assert_same(0, preg_match('/(?<![a-z_])exec\(/', $source), 'U5 must not run programs'); // No exec().
});
