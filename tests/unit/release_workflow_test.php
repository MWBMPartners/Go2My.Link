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
 * 🧪 Check — the release workflow and the checks it makes (#384, piece U4)
 * ============================================================================
 *
 * Uses throwaway Git repositories and keys made here and deleted afterwards.
 * No real key is used, made or printed, and nothing is sent to GitHub. The
 * helpers _g2mlRel*() come from release_scripts_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #384 (piece U4)
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/scripts/release-workflow-lib.php'; // The functions under test.

/** Check options for a throwaway repository, as the workflow would pass them. */
function _g2mlWfCheck(string $repo, array $changes = []): array
{
    $tip = trim((string) g2ml_releaseGit($repo, ['rev-parse', 'HEAD'])); // The newest commit.

    return g2ml_workflowCheck(array_merge(['repo' => $repo, 'ref' => 'refs/heads/main', 'tip' => $tip, 'version' => '1.1.0', 'build' => '7'], $changes)); // Defaults and changes.
}

test('#384 U4: only the right branch, newest commit, version and build number pass', function (): void
{
    if (!_g2mlRelCan('release checks')) // Tools missing.
    {
        return; // Skip.
    }

    $repo = _g2mlRelRepo(); // Version 1.1.0, build 7.
    $good = _g2mlWfCheck($repo); // As asked.
    assert_true($good['ok'], $good['message']); // Passes.
    assert_same('v1.1.0+build7', $good['data']['tag']); // The tag.
    assert_same('stable', $good['data']['channel']); // The channel.
    assert_same('', $good['data']['previousTag']); // Nothing before it.

    foreach ([ // Each way of being wrong.
        'release-branch'     => ['ref' => 'refs/heads/feat/x'],
        'release-not-newest' => ['tip' => str_repeat('0', 40)],
        'release-version'    => ['version' => '1.1.1'],
        'release-build'      => ['build' => '8'],
        'release-channel'    => ['ref' => 'refs/heads/beta'],
    ] as $reason => $changes) // Reason and what is changed.
    {
        assert_same($reason, _g2mlWfCheck($repo, $changes)['reason']); // Refused.
    }

    assert_same('release-branch', _g2mlWfCheck($repo, ['ref' => 'refs/tags/main'])['reason']); // A tag named like a branch.
    _g2mlRelRemove($repo); // Tidy up.

    $first = _g2mlRelRepo(1); // Build 1.
    assert_same('release-build', _g2mlWfCheck($first, ['build' => '1'])['reason']); // No copy would take it.
    _g2mlRelRemove($first); // Tidy up.
});

test('#384 U4: build numbers only go up, and an older commit is refused', function (): void
{
    if (!_g2mlRelCan('release history')) // Tools missing.
    {
        return; // Skip.
    }

    $repo = _g2mlRelRepo(); // Build 7.
    g2ml_releaseGit($repo, ['tag', 'v1.0.0-rc']); // The old form of tag: ignored.
    g2ml_releaseGit($repo, ['tag', 'v1.0.0+build3']); // An earlier stable release, in this history.
    $good = _g2mlWfCheck($repo); // Build 7.
    assert_true($good['ok'], $good['message']); // Passes.
    assert_same('v1.0.0+build3', $good['data']['previousTag']); // Found.

    g2ml_releaseGit($repo, ['tag', 'v1.2.0-beta.1+build9']); // A later build on another channel.
    assert_same('release-build-used', _g2mlWfCheck($repo)['reason']); // 7 is not higher than 9.
    g2ml_releaseGit($repo, ['tag', '--delete', 'v1.2.0-beta.1+build9']); // Remove it.

    g2ml_releaseGit($repo, ['tag', 'v1.2.0+build4']); // A newer version already released.
    assert_same('release-version-older', _g2mlWfCheck($repo)['reason']); // Going backwards.
    g2ml_releaseGit($repo, ['tag', '--delete', 'v1.2.0+build4']); // Remove it.

    // A release made from a commit that this one does not contain.
    $branch = trim((string) g2ml_releaseGit($repo, ['rev-parse', '--abbrev-ref', 'HEAD'])); // Where we are.
    g2ml_releaseGit($repo, ['checkout', '-q', '-b', 'other']); // A side branch.
    file_put_contents($repo . '/newer.txt', 'newer'); // Newer work.
    _g2mlRelCommit($repo, false); // Committed.
    g2ml_releaseGit($repo, ['tag', 'v1.0.1+build5']); // Released from there.
    g2ml_releaseGit($repo, ['checkout', '-q', $branch]); // Back to the older commit.
    assert_same('release-older-commit', _g2mlWfCheck($repo)['reason']); // Older code, higher number: refused.
    _g2mlRelRemove($repo); // Tidy up.
});

test('#384 U4: build, channel list, signing and the check a copy makes all agree', function (): void
{
    if (!_g2mlRelCan('whole release')) // Tools missing.
    {
        return; // Skip.
    }

    $keys = _g2mlRelTemp(); // Outside any repository.
    $made = g2ml_releaseMakeKey($keys . '/secret.key'); // A throwaway key.
    assert_true($made['ok'], $made['message']); // Made.
    $secret = trim((string) file_get_contents($keys . '/secret.key')); // Its secret half.
    $id     = $made['data']['keyId']; // Its ID.
    $list   = "<?php\nreturn [['keyId' => '" . $id . "', 'publicKey' => '" . $made['data']['publicKey'] . "', 'validFrom' => '', 'validUntil' => '', 'revoked' => false, 'note' => 'test']];\n"; // A key file trusting it.

    $repo     = _g2mlRelRepo(7, ['web/_functions/update_keys.php' => $list, 'web/.env' => "PASSWORD=x\n", 'web/a/.env.local' => "x\n", 'web/a/prod.env' => "x\n"]); // With settings files committed by force.
    $keysFile = $repo . '/web/_functions/update_keys.php'; // The key file.

    assert_same($id, g2ml_workflowKeyId($keysFile, $secret)['data']['keyId']); // Trusted.
    assert_same('sign-key-missing', g2ml_workflowKeyId($keysFile, '')['reason']); // No secret.
    assert_same('sign-key', g2ml_workflowKeyId($keysFile, 'nonsense')['reason']); // Not a key.
    g2ml_releaseMakeKey($keys . '/other.key'); // A key copies do not know.
    assert_same('sign-key-not-trusted', g2ml_workflowKeyId($keysFile, trim((string) file_get_contents($keys . '/other.key')))['reason']); // Refused.

    $out   = _g2mlRelTemp(); // The release files.
    $built = g2ml_releaseBuild(_g2mlRelOptions($repo, $out, ['keyIds' => [$id]])); // Build.
    assert_true($built['ok'], $built['message']); // Built.
    assert_false(str_contains((string) file_get_contents($built['data']['manifest']), '.env'), 'a settings file was shipped'); // None of the three.

    $options = ['repo' => $repo, 'keysFile' => $keysFile, 'manifest' => $built['data']['manifest'], 'out' => $out, 'keyId' => $id, 'previous' => '', 'startNew' => '', 'created' => '2026-12-02T10:00:00Z']; // For the channel list.
    $listed  = g2ml_workflowChannels($options); // The first list.
    assert_true($listed['ok'], $listed['message']); // Written.

    foreach (['manifest' => 'release-manifest.json', 'channels' => 'channels.json'] as $kind => $name) // Sign both.
    {
        $signed = g2ml_releaseSign($kind, (string) file_get_contents($out . '/' . $name), $secret); // Sign.
        assert_true($signed['ok'], $signed['message']); // Signed.
        file_put_contents($out . '/' . $name . '.sig', $signed['data']['signatureFile']); // Save.
    }

    $verify = ['folder' => $out, 'keysFile' => $keysFile, 'version' => '1.1.0', 'build' => '7', 'commit' => $built['data']['commit']]; // What is expected.
    $result = g2ml_workflowVerify($verify); // As a copy would.
    assert_true($result['ok'], $result['message']); // Accepted.
    assert_same('verify-commit', g2ml_workflowVerify(array_merge($verify, ['commit' => str_repeat('a', 40)]))['reason']); // Another commit.
    assert_false(g2ml_workflowVerify(array_merge($verify, ['build' => '8']))['ok']); // Another build.

    // A later beta release carries the stable entry over.
    $next = _g2mlRelTemp(); // Its files.
    file_put_contents($repo . '/web/_functions/version.php', str_replace(["'1.1.0'", ' 7)'], ["'1.2.0-beta.1'", ' 8)'], (string) file_get_contents($repo . '/web/_functions/version.php'))); // Raise it.
    _g2mlRelCommit($repo, false); // Commit.
    $beta = g2ml_releaseBuild(_g2mlRelOptions($repo, $next, ['keyIds' => [$id]])); // Build.
    assert_true($beta['ok'], $beta['message']); // Built.
    $second = array_merge($options, ['manifest' => $beta['data']['manifest'], 'out' => $next, 'previous' => $out, 'created' => '2026-12-03T10:00:00Z']); // Built on the first list.
    assert_same('index-time', g2ml_workflowChannels(array_merge($second, ['created' => '2026-12-02T10:00:00Z']))['reason']); // Time must move on.
    $listed = g2ml_workflowChannels($second); // Write it.
    assert_true($listed['ok'], $listed['message']); // Written.
    $channels = json_decode((string) file_get_contents($next . '/channels.json'), true)['channels']; // Read it.
    assert_same(7, $channels['stable']['build']); // Kept.
    assert_same(8, $channels['beta']['build']); // Added.
    assert_same(null, $channels['alpha']); // Still empty.

    // A list that cannot be checked, or that already has this build, is not built on.
    $again = _g2mlRelTemp(); // Another output folder.
    assert_same('index-build', g2ml_workflowChannels(array_merge($options, ['out' => $again, 'previous' => $out, 'created' => '2026-12-04T10:00:00Z']))['reason']); // Build 7 again.
    file_put_contents($out . '/channels.json', str_replace('"build": 7', '"build": 6', (string) file_get_contents($out . '/channels.json'))); // Tamper with it.
    assert_same('signature-invalid', g2ml_workflowChannels(array_merge($second, ['out' => $again]))['reason']); // Refused.

    // With releases already made, a missing list needs the person's say-so.
    g2ml_releaseGit($repo, ['tag', 'v1.1.0+build7', 'HEAD~1']); // A release exists, one commit back.
    $fresh = array_merge($second, ['out' => $again, 'previous' => '']); // No list found.
    assert_same('index-missing', g2ml_workflowChannels($fresh)['reason']); // Refused.
    assert_true(g2ml_workflowChannels(array_merge($fresh, ['startNew' => 'true']))['ok']); // Allowed when ticked.

    // Release notes: the typed text, and the commits inside a code block.
    $notes = g2ml_workflowNotes($repo, ['version' => '1.2.0-beta.1', 'build' => '8', 'channel' => 'beta', 'commit' => $beta['data']['commit'], 'previousTag' => 'v1.1.0+build7', 'extra' => '$(touch x) `y`']); // Write them.
    assert_contains('(build 8)', $notes); // The build number (D-139).
    assert_contains('$(touch x) `y`', $notes); // Kept as text.
    assert_contains("```\n", $notes); // The list is fenced.

    foreach ([$repo, $keys, $out, $next, $again] as $folder) // Every temporary folder.
    {
        _g2mlRelRemove($folder); // Removed.
    }
});

test('#384 U4: release.yml is started by hand only, keeps the key and the write access apart, and pastes nothing into commands', function (): void
{
    $text = (string) file_get_contents(dirname(__DIR__, 2) . '/.github/workflows/release.yml'); // The workflow.
    $code = (string) preg_replace('/^\s*#.*$/m', '', $text); // Without whole-line comments.

    assert_same(1, preg_match('/^on:\s*\n  workflow_dispatch:\s*\n    inputs:/m', $code)); // Started by hand,
    assert_same(0, preg_match('/^  (push|pull_request|pull_request_target|schedule|release|workflow_run|workflow_call|create):/m', $code), 'another trigger was added'); // and no other way.
    assert_same(1, preg_match('/^permissions:\s*\n  contents: read\s*$/m', $code)); // Read only unless a job says more.
    assert_same(1, substr_count($code, 'contents: write')); // One job writes.

    $publishAt = strpos($code, "\n  publish:"); // Where that job starts.
    assert_true($publishAt !== false); // It is there.
    $before    = substr($code, 0, (int) $publishAt); // Checks and build.
    $publish   = substr($code, (int) $publishAt); // Publishing.
    assert_contains('contents: write', $publish); // The writer,
    assert_false(str_contains($publish, 'secrets.'), 'the publishing job reads a secret'); // never sees the key.
    assert_contains('environment: release', $before); // The key's environment.
    assert_contains('KIND=(--draft)', $publish); // A draft until it has been read back.
    assert_same(substr_count($code, 'secrets.'), substr_count($code, 'G2ML_RELEASE_SECRET_KEY: ${{ secrets.G2ML_RELEASE_SECRET_KEY }}'), 'another secret, or the key used another way'); // Only as an environment variable.
    assert_same(substr_count($code, 'actions/checkout@'), substr_count($code, 'persist-credentials: false')); // No token left on disk.

    // No ${{ }} inside any command block: typed text must never become code.
    $lines  = explode("\n", $code); // Line by line.
    $indent = -1; // Not inside a "run:" block.
    $blocks = 0; // How many were read.

    foreach ($lines as $line) // Each line.
    {
        $depth = strlen($line) - strlen(ltrim($line, ' ')); // Its indent.

        if ($indent >= 0 && trim($line) !== '' && $depth <= $indent) // The block has ended.
        {
            $indent = -1; // Outside again.
        }

        if ($indent >= 0) // Inside a command block.
        {
            assert_false(str_contains($line, '${{'), 'expression pasted into a command: ' . trim($line)); // Never.
        }
        elseif (preg_match('/^\s*run:\s*(.*)$/', $line, $found) === 1) // A command starts.
        {
            assert_same('|', $found[1], 'keep every command in a block so this check can read it'); // One form.
            $indent = $depth; // Inside it.
            $blocks = $blocks + 1; // Counted.
        }
    }

    assert_true($blocks > 10, 'the command blocks were not found'); // Really read.
});

test('#384 U4: the signing key must be trusted by the releases already published, read without running them', function (): void
{
    $real = dirname(__DIR__, 2) . '/web/_functions/update_keys.php'; // The shipped file.
    assert_same(g2ml_updateReadKeyFile($real), g2ml_workflowParseKeyList((string) file_get_contents($real))); // Read the same both ways.

    foreach (["<?php\nreturn keys();\n", "<?php\nreturn [PHP_VERSION];\n", "<?php\nreturn ['a' . 'b'];\n", "<?php\nif (true) { exit; }\n", "<?php\nreturn [];\nreturn [];\n", "<?php\nreturn ['a'\n"] as $source) // Not a plain list.
    {
        assert_same(null, g2ml_workflowParseKeyList($source), $source); // Refused.
    }

    assert_same([['k' => "a'b", 'r' => false]], g2ml_workflowParseKeyList("<?php\n// note\nreturn [\n    ['k' => 'a\\'b', 'r' => false],\n];\n")); // Read.

    if (!_g2mlRelCan('old release keys')) // Tools missing.
    {
        return; // Skip.
    }

    $folder  = _g2mlRelTemp(); // Keys and lists, outside any repository.
    $secrets = []; // Name => secret.
    $entries = []; // Name => key list entry.

    foreach (['old', 'new'] as $name) // Two throwaway keys.
    {
        $made           = g2ml_releaseMakeKey($folder . '/' . $name . '.key'); // Make one.
        $secrets[$name] = trim((string) file_get_contents($folder . '/' . $name . '.key')); // Its secret.
        $entries[$name] = "['keyId' => '" . $made['data']['keyId'] . "', 'publicKey' => '" . $made['data']['publicKey'] . "', 'validFrom' => '', 'validUntil' => '', 'revoked' => false, 'note' => 'test']"; // Its entry.
    }

    $list     = fn (string ...$names): string => "<?php\nreturn [" . implode(', ', array_map(function (string $name) use ($entries): string { return $entries[$name]; }, $names)) . "];\n"; // A key file.
    $repo     = _g2mlRelRepo(); // No key file yet.
    g2ml_releaseGit($repo, ['tag', 'v0.9.0+build2']); // A release from before there were keys.
    $keysFile = $repo . '/web/_functions/update_keys.php'; // The key file.
    file_put_contents($keysFile, $list('old')); // Trust the old key.
    _g2mlRelCommit($repo, false); // Commit.
    g2ml_releaseGit($repo, ['tag', 'v1.0.0+build3']); // The stable release, trusting the old key.

    // A published list, signed with the old key, naming one release.
    $publish = function (string $version, int $build) use ($folder, $secrets): void
    {
        $channels                                    = array_fill_keys(g2ml_releaseChannels(), null); // Empty.
        $channels[(string) g2ml_versionChannel($version)] = ['version' => $version, 'build' => $build, 'released' => '2026-12-01T10:00:00Z']; // One release.
        $key                                         = g2ml_releaseReadSecretKey($secrets['old']); // Signer.
        $bytes                                       = g2ml_updateCanonicalJson(['schema' => 1, 'product' => G2ML_UPDATE_PRODUCT, 'created' => '2026-12-01T10:00:00Z', 'keyIds' => [$key['id']], 'channels' => $channels]); // The list.
        file_put_contents($folder . '/channels.json', $bytes); // Save.
        file_put_contents($folder . '/channels.json.sig', g2ml_releaseSign('channels', $bytes, $secrets['old'])['data']['signatureFile']); // Sign.
    };

    // The secret and the list both change in one commit: refused.
    $publish('1.0.0', 3); // The published list.
    file_put_contents($keysFile, $list('old', 'new')); // The list now being released (the old key still reads the channel list).
    assert_true(g2ml_workflowKeyId($keysFile, $secrets['old'], $folder, $repo)['ok']); // The old key still signs.
    assert_same('sign-key-old-release', g2ml_workflowKeyId($keysFile, $secrets['new'], $folder, $repo)['reason']); // The new one does not yet.

    // With no published list (the first release), and for a release without the file, it works.
    assert_true(g2ml_workflowKeyId($keysFile, $secrets['new'])['ok']); // First release.
    $publish('0.9.0', 2); // A release from before the file.
    assert_true(g2ml_workflowKeyId($keysFile, $secrets['new'], $folder, $repo)['ok']); // Nothing to check.

    // Once a release carrying both keys is published, the new key may sign.
    _g2mlRelCommit($repo, false); // Commit both keys.
    g2ml_releaseGit($repo, ['tag', 'v1.0.1+build4']); // Released.
    $publish('1.0.1', 4); // Published.
    assert_true(g2ml_workflowKeyId($keysFile, $secrets['new'], $folder, $repo)['ok']); // Accepted.

    $publish('1.0.2', 5); // A release whose tag is not there.
    assert_same('sign-key-old-release', g2ml_workflowKeyId($keysFile, $secrets['old'], $folder, $repo)['reason']); // Cannot check: refused.

    foreach ([$repo, $folder] as $temporary) // Every temporary folder.
    {
        _g2mlRelRemove($temporary); // Removed.
    }
});
