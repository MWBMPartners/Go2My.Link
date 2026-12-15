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
 * 🚦 Go2My.Link — The checks the release workflow makes (#384, piece U4)
 * ============================================================================
 *
 * .github/workflows/release.yml calls these through release-workflow.php. They
 * are here, in PHP, rather than written into the workflow file, so that they
 * can be tested on any computer with a throwaway repository and a throwaway
 * key. Building and signing are still done by the U3 scripts (release-lib.php).
 * Nothing here talks to GitHub or publishes anything.
 *
 * THE RULES FOR A RELEASE
 *
 *   * Only from main (a stable version), alpha, beta or release-candidate
 *     (versions ending -alpha.N, -beta.N and -rc.N), and only the branch's
 *     newest commit.
 *   * The version and build number asked for must be the ones in that commit's
 *     version.php, so code, manifest, tag and file name always agree.
 *   * The build number must be higher than that of every release made before,
 *     on any branch (D-139: build numbers count up for ever).
 *   * The commit must come after the last release of the same channel, so an
 *     older commit can never be released under a higher build number.
 *
 * @package    Go2My.Link
 * @subpackage Scripts
 * @author     MWBM Partners Ltd (MWservices)
 * @since      #384 (piece U4)
 * ============================================================================
 */

require_once __DIR__ . '/release-lib.php'; // The U3 build and sign functions, and the site's own checks.

/**
 * The branches a release may be made from, and the channel each one releases.
 *
 * @return array<string, string>  Full branch reference => channel.
 */
function g2ml_workflowBranches(): array
{
    return [
        'refs/heads/main'              => 'stable', // Finished releases.
        'refs/heads/release-candidate' => 'rc',     // Release candidates.
        'refs/heads/beta'              => 'beta',   // Beta releases.
        'refs/heads/alpha'             => 'alpha',  // Alpha releases.
    ];
}

/**
 * Every release tag in the repository, in the form g2ml_releaseTagName()
 * writes. Other tags (the old "v1.0.0-rc", for example) are left out.
 *
 * @param  string $repo  The repository's top folder.
 * @return array|null    A list of ['tag', 'version', 'build', 'channel'], or
 *                       null when Git could not list the tags.
 */
function g2ml_workflowReleaseTags(string $repo): ?array
{
    $listing = g2ml_releaseGit($repo, ['tag', '--list']); // One tag per line.

    if ($listing === null) // Git failed.
    {
        return null; // Cannot tell, so the caller refuses.
    }

    $releases = []; // The release tags.

    foreach (explode("\n", $listing) as $tag) // Each tag.
    {
        $parts = []; // Filled by preg_match.

        if (preg_match('/^v(.+)\+build([1-9][0-9]{0,5})$/D', $tag, $parts) !== 1) // Not a release tag.
        {
            continue; // Skip it.
        }

        $channel = g2ml_versionChannel($parts[1]); // The version's stage.

        if ($channel === null) // Not a version number.
        {
            continue; // Skip it.
        }

        $releases[] = ['tag' => $tag, 'version' => $parts[1], 'build' => (int) $parts[2], 'channel' => $channel]; // Keep it.
    }

    return $releases; // Possibly empty.
}

/**
 * May this commit be released now?
 *
 * Options (all text): 'repo'; 'ref' (the full branch reference the run was
 * started on); 'tip' (the commit GitHub says that branch is at now);
 * 'version' and 'build' (what the person asked for).
 *
 * @param  array $options
 * @return array  A result. When ok, data has 'version', 'build', 'tag',
 *                'channel', 'commit' and 'previousTag' (the last release of
 *                this channel, or '').
 */
function g2ml_workflowCheck(array $options): array
{
    $branches = g2ml_workflowBranches(); // The allowed ones.
    $repo     = (string) $options['repo']; // The repository.
    $ref      = (string) $options['ref']; // Where the run was started.

    if (!isset($branches[$ref])) // A tag, or another branch.
    {
        return g2ml_updateRefusal('release-branch', 'A release may only be made from main, release-candidate, beta or alpha, not from "' . $ref . '".'); // Refused.
    }

    $head = g2ml_releaseGit($repo, ['rev-parse', '--verify', 'HEAD^{commit}']); // The commit checked out.

    if ($head === null) // Git failed.
    {
        return g2ml_updateRefusal('release-git', 'Git could not say which commit is checked out.'); // Refused.
    }

    $commit = trim($head); // Without the line break.

    // A run started again later still holds the old commit; releasing it would
    // put old code under today's build number.
    if ((string) $options['tip'] !== $commit) // The branch is somewhere else.
    {
        return g2ml_updateRefusal('release-not-newest', 'The commit checked out (' . $commit . ') is not the newest commit of the branch. Start a new run.'); // Refused.
    }

    $source = g2ml_releaseGit($repo, ['show', $commit . ':web/_functions/version.php']); // The committed file.
    $own    = null; // What it says.

    if ($source !== null) // It was read.
    {
        $own = g2ml_updateReadVersionSource($source); // Read without running it.
    }

    if ($own === null) // Cannot tell.
    {
        return g2ml_updateRefusal('version-file-unreadable', 'web/_functions/version.php does not define the version and build number exactly once each.'); // Refused.
    }

    $version = $own['version']; // From the code.
    $build   = $own['build']; // From the code.

    if ((string) $options['version'] !== $version) // Not what was asked for.
    {
        return g2ml_updateRefusal('release-version', 'The version asked for (' . $options['version'] . ') is not the one in version.php (' . $version . ').'); // Refused.
    }

    if ((string) $options['build'] !== (string) $build) // Not what was asked for.
    {
        return g2ml_updateRefusal('release-build', 'The build number asked for (' . $options['build'] . ') is not the one in version.php (' . $build . ').'); // Refused.
    }

    $channel = g2ml_versionChannel($version); // The version's stage.

    if ($channel !== $branches[$ref]) // For example a beta version on main.
    {
        return g2ml_updateRefusal('release-channel', 'Version ' . $version . ' belongs to the ' . $channel . ' channel, but this branch releases ' . $branches[$ref] . ' versions.'); // Refused.
    }

    if ($build < 2) // Build 1 is the code from before there were releases.
    {
        return g2ml_updateRefusal('release-build', 'The first release needs build 2 or higher: a copy already running build 1 would never be offered build 1. Raise G2ML_BUILD.'); // Refused.
    }

    $releases = g2ml_workflowReleaseTags($repo); // Every release so far.

    if ($releases === null) // Git failed.
    {
        return g2ml_updateRefusal('release-git', 'Git could not list the tags.'); // Refused.
    }

    $previous = null; // The newest release of this channel.

    foreach ($releases as $release) // Each earlier release.
    {
        if ($release['build'] >= $build) // This build number, or a higher one, is used.
        {
            return g2ml_updateRefusal('release-build-used', 'Build ' . $build . ' is not higher than the build of the release ' . $release['tag'] . '. Raise G2ML_BUILD.'); // Refused.
        }

        if ($release['channel'] === $channel && ($previous === null || $release['build'] > $previous['build'])) // A newer one of this channel.
        {
            $previous = $release; // Remember it.
        }
    }

    $previousTag = ''; // No earlier release of this channel.

    if ($previous !== null) // There is one.
    {
        $previousTag = $previous['tag']; // Its name.

        if (g2ml_versionCompare($version, $previous['version']) < 0) // The version goes backwards.
        {
            return g2ml_updateRefusal('release-version-older', 'Version ' . $version . ' is older than the last ' . $channel . ' release, ' . $previous['version'] . '.'); // Refused.
        }

        // Exit status 0 (not null) means the old release is in this commit's history.
        // 📖 https://git-scm.com/docs/git-merge-base
        if (g2ml_releaseGit($repo, ['merge-base', '--is-ancestor', 'refs/tags/' . $previousTag, $commit]) === null) // It is not.
        {
            return g2ml_updateRefusal('release-older-commit', 'This commit does not come after the release ' . $previousTag . ', so it may hold older code.'); // Refused.
        }
    }

    return g2ml_updateResult(true, '', 'This commit may be released.', [ // Passed.
        'version'     => $version, // Version.
        'build'       => $build, // Build number.
        'tag'         => g2ml_releaseTagName($version, $build), // Its tag.
        'channel'     => $channel, // Channel.
        'commit'      => $commit, // Commit.
        'previousTag' => $previousTag, // For the release notes.
    ]); // Done.
}

/**
 * The ID of the signing key, after checking that copies would trust it: it must
 * be listed, and usable today, in this code's update_keys.php.
 *
 * @param  string $keysFile  web/_functions/update_keys.php.
 * @param  string $keyText   The secret key. Never printed or returned.
 * @return array  A result. When ok, data['keyId'].
 */
function g2ml_workflowKeyId(string $keysFile, string $keyText): array
{
    if ($keyText === '') // The secret is not set.
    {
        return g2ml_updateRefusal('sign-key-missing', 'There is no signing key: the GitHub secret G2ML_RELEASE_SECRET_KEY is empty or not available to this branch.'); // Refused.
    }

    $key = g2ml_releaseReadSecretKey($keyText); // The key and its ID.

    if ($key === null) // Not one.
    {
        return g2ml_updateRefusal('sign-key', 'The secret key is not in the form release-keygen.php writes.'); // Refused.
    }

    $checked = g2ml_updateValidateKeys(g2ml_updateReadKeyFile($keysFile)); // The public keys copies trust.

    if (!$checked['ok']) // The list is missing or broken.
    {
        return $checked; // With the reason.
    }

    $keys = $checked['data']['keys']; // By ID.

    if (!isset($keys[$key['id']]) || g2ml_updateKeyState($keys[$key['id']], time()) !== 'usable') // Copies would refuse it.
    {
        return g2ml_updateRefusal('sign-key-not-trusted', 'The signing key (' . $key['id'] . ') is not listed as usable in web/_functions/update_keys.php, so no copy would accept the release.'); // Refused.
    }

    return g2ml_updateResult(true, '', 'The signing key is trusted.', ['keyId' => $key['id']]); // Public fact only.
}

/**
 * Check a signed channel list with the site's own code.
 *
 * @param  string $folder    Holds channels.json and channels.json.sig.
 * @param  string $keysFile  web/_functions/update_keys.php.
 * @return array  A result. When ok, data['index'].
 */
function g2ml_workflowReadChannels(string $folder, string $keysFile): array
{
    $indexFile     = $folder . DIRECTORY_SEPARATOR . 'channels.json'; // The list.
    $signatureFile = $indexFile . '.sig'; // Its signature.

    if (!is_file($indexFile) || !is_file($signatureFile)) // One is missing.
    {
        return g2ml_updateRefusal('index-missing', 'channels.json or channels.json.sig is missing from ' . $folder . '.'); // Refused.
    }

    $context           = g2ml_updateContextForThisCopy(); // The usual facts.
    $context['keys']   = g2ml_updateReadKeyFile($keysFile); // The keys of the code being released.

    return g2ml_updateVerifyChannelIndex((string) file_get_contents($indexFile), (string) file_get_contents($signatureFile), $context); // The site's own check.
}

/**
 * Write the new channels.json (unsigned): the previous list with this release
 * put in its channel.
 *
 * Options (all text): 'manifest' (the signed release's manifest file); 'out'
 * (folder to write channels.json into); 'previous' (folder holding the list
 * now published, or ''); 'startNew' ('true' to begin a list although earlier
 * releases exist); 'repo'; 'keysFile'; 'keyId'; 'created' (the time now).
 *
 * @param  array $options
 * @return array  A result. When ok, data['index'] is the file written.
 */
function g2ml_workflowChannels(array $options): array
{
    $parsed = g2ml_updateParseManifest((string) file_get_contents((string) $options['manifest'])); // The release.

    if (!$parsed['ok']) // Broken.
    {
        return $parsed; // With the reason.
    }

    $manifest = $parsed['data']['manifest']; // Its fields.
    $channels = []; // The new list.

    foreach (g2ml_releaseChannels() as $name) // All four channels.
    {
        $channels[$name] = null; // Nothing released yet.
    }

    if ((string) $options['previous'] !== '') // A list is published already.
    {
        $old = g2ml_workflowReadChannels((string) $options['previous'], (string) $options['keysFile']); // Genuine?

        if (!$old['ok']) // No.
        {
            return $old; // Never build on a list that cannot be checked.
        }

        $index = $old['data']['index']; // Its fields.

        // A copy remembers the newest list it saw, so the time must move on.
        if (g2ml_updateParseTime($options['created']) <= g2ml_updateParseTime($index['created'])) // Not later.
        {
            return g2ml_updateRefusal('index-time', 'The published channel list is not older than the new one. Check the clocks and start again.'); // Refused.
        }

        foreach ($channels as $name => $unused) // Carry each channel over.
        {
            $entry = $index['channels'][$name]; // What is published.

            if ($entry !== null && $entry['build'] >= $manifest['build']) // Another release already has this build or a later one.
            {
                return g2ml_updateRefusal('index-build', 'The published channel list already has build ' . $entry['build'] . ', so build ' . $manifest['build'] . ' cannot be released.'); // Refused.
            }

            $channels[$name] = $entry; // Keep it.
        }
    }
    else
    {
        $releases = g2ml_workflowReleaseTags((string) $options['repo']); // Every release so far.

        if ($releases === null) // Git failed.
        {
            return g2ml_updateRefusal('release-git', 'Git could not list the tags.'); // Refused.
        }

        if ($releases !== [] && (string) $options['startNew'] !== 'true') // A list should exist.
        {
            return g2ml_updateRefusal('index-missing', 'Earlier releases exist but no channel list was found. Restore it, or tick "start_channel_list" to begin a new one (the other channels will then show nothing).'); // Refused.
        }
    }

    $channels[$manifest['channel']] = ['version' => $manifest['version'], 'build' => $manifest['build'], 'released' => (string) $options['created']]; // This release.

    $bytes = g2ml_updateCanonicalJson([ // The one JSON form.
        'schema'   => 1, // The list's format.
        'product'  => G2ML_UPDATE_PRODUCT, // The product.
        'created'  => (string) $options['created'], // When it was made.
        'keyIds'   => [(string) $options['keyId']], // Who will sign it.
        'channels' => $channels, // The newest release in each.
    ]); // Written as text.

    $checked = g2ml_updateParseChannelIndex($bytes); // Would a copy accept it?

    if (!$checked['ok']) // No.
    {
        return $checked; // With the reason.
    }

    $path = (string) $options['out'] . DIRECTORY_SEPARATOR . 'channels.json'; // Where it goes.

    if (file_exists($path) || file_exists($path . '.sig')) // Something already there.
    {
        return g2ml_updateRefusal('index-out', 'The output folder already holds a channel list.'); // Refused.
    }

    if (file_put_contents($path, $bytes) !== strlen($bytes)) // Write it.
    {
        return g2ml_updateRefusal('index-out', 'channels.json could not be written.'); // Refused.
    }

    return g2ml_updateResult(true, '', 'The channel list was written.', ['index' => $path]); // Passed.
}

/**
 * Check everything about to be published, the way a copy of the site would:
 * the signed manifest, the zip against the manifest file by file, version.php
 * inside the zip, and the signed channel list.
 *
 * Options (all text): 'folder' (the release files); 'keysFile'; 'version';
 * 'build'; 'commit'.
 *
 * @param  array $options
 * @return array  A result.
 */
function g2ml_workflowVerify(array $options): array
{
    $folder        = (string) $options['folder']; // The release files.
    $manifestFile  = $folder . DIRECTORY_SEPARATOR . 'release-manifest.json'; // The list of contents.
    $signatureFile = $manifestFile . '.sig'; // Its signature.

    if (!is_file($manifestFile) || !is_file($signatureFile)) // One is missing.
    {
        return g2ml_updateRefusal('verify-missing', 'The manifest or its signature is missing.'); // Refused.
    }

    $bytes  = (string) file_get_contents($manifestFile); // The manifest.
    $parsed = g2ml_updateParseManifest($bytes); // Read it, to describe a copy that could take it.

    if (!$parsed['ok']) // Broken.
    {
        return $parsed; // With the reason.
    }

    $manifest = $parsed['data']['manifest']; // Its fields.
    $build    = (int) $options['build']; // The build asked for.
    $copy     = $manifest['channel']; // A test copy is named after its channel,

    if ($copy === 'stable') // except the stable one,
    {
        $copy = 'live'; // which the live site follows.
    }

    // A copy one build behind, on the oldest version the release can upgrade.
    $context = [
        'currentVersion' => $manifest['minimumFromVersion'], // Oldest allowed version.
        'currentBuild'   => max(1, $build - 1), // One build behind.
        'copyChannel'    => $copy, // Follows this channel.
        'phpVersionId'   => g2ml_updatePhpVersionId($manifest['minimumPhp']), // The lowest PHP allowed.
        'extensions'     => $manifest['extensions'], // What it asks for.
        'sodium'         => g2ml_updateSodiumAvailable(), // Can signatures be checked?
        'keys'           => g2ml_updateReadKeyFile((string) $options['keysFile']), // The keys copies trust.
        'now'            => time(), // Now.
    ];
    $verified = g2ml_updateVerifyRelease($bytes, (string) file_get_contents($signatureFile), $context, (string) $options['version'], $build); // The site's own whole check.

    if (!$verified['ok']) // A copy would refuse it.
    {
        return $verified; // With the reason.
    }

    if ($manifest['commit'] !== (string) $options['commit']) // Built from something else.
    {
        return g2ml_updateRefusal('verify-commit', 'The manifest names another commit than the one being released.'); // Refused.
    }

    $zipPath = $folder . DIRECTORY_SEPARATOR . $manifest['archive']['name']; // The archive.

    if (!is_file($zipPath) || filesize($zipPath) !== $manifest['archive']['size'] || hash_file('sha256', $zipPath) !== $manifest['archive']['sha256']) // Not the one signed.
    {
        return g2ml_updateRefusal('verify-archive', 'The zip file is missing or does not match the manifest.'); // Refused.
    }

    $zip = new ZipArchive(); // Open it.

    if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) // Unreadable.
    {
        return g2ml_updateRefusal('verify-archive', 'The zip file cannot be opened.'); // Refused.
    }

    $problem = ''; // What is wrong inside, if anything.

    if ($zip->numFiles !== count($manifest['files'])) // Extra or missing entries.
    {
        $problem = 'The zip holds a different number of files from the manifest.'; // Say so.
    }

    foreach ($manifest['files'] as $position => $file) // Each listed file, in order.
    {
        $content = $zip->getFromIndex($position); // What the zip holds there.

        if ($problem === '' && ($zip->getNameIndex($position) !== $file['path'] || $content === false || hash('sha256', $content) !== $file['sha256'])) // Another name or content.
        {
            $problem = 'The zip does not hold web/' . $file['path'] . ' as the manifest describes it.'; // Say which.
        }
    }

    $versionSource = (string) $zip->getFromName('_functions/version.php'); // The code's own account.
    $zip->close(); // Done with the zip.

    if ($problem !== '') // Something was wrong.
    {
        return g2ml_updateRefusal('verify-archive', $problem); // Refused.
    }

    $versionCheck = g2ml_updateCheckVersionSource($versionSource, (string) $options['version'], $build); // Do they agree?

    if (!$versionCheck['ok']) // No.
    {
        return $versionCheck; // With the reason.
    }

    $list = g2ml_workflowReadChannels($folder, (string) $options['keysFile']); // The new channel list.

    if (!$list['ok']) // Not genuine.
    {
        return $list; // With the reason.
    }

    $entry = $list['data']['index']['channels'][$manifest['channel']]; // This release's channel.

    if ($entry === null || $entry['version'] !== $manifest['version'] || $entry['build'] !== $manifest['build']) // It does not name this release.
    {
        return g2ml_updateRefusal('verify-index', 'channels.json does not give this release as the newest in its channel.'); // Refused.
    }

    return g2ml_updateResult(true, '', 'The release and the channel list pass the site\'s own checks.'); // Passed.
}

/**
 * The release notes, in Markdown.
 *
 * @param  string $repo   The repository's top folder.
 * @param  array  $facts  'version', 'build', 'channel', 'commit',
 *                        'previousTag' (or '') and 'extra' (typed notes, or '').
 * @return string
 */
function g2ml_workflowNotes(string $repo, array $facts): string
{
    $notes  = '## Go2My.Link ' . $facts['version'] . ' (build ' . $facts['build'] . ')' . "\n\n"; // The heading.
    $notes .= 'Channel: ' . $facts['channel'] . '. Commit: ' . $facts['commit'] . '.' . "\n"; // What it is.

    if ((string) $facts['extra'] !== '') // Notes were typed.
    {
        $notes .= "\n### Notes\n\n" . $facts['extra'] . "\n"; // Add them.
    }

    if ((string) $facts['previousTag'] === '') // Nothing to compare with.
    {
        return $notes . "\nThe first release of this channel.\n"; // Say so.
    }

    $log = g2ml_releaseGit($repo, ['log', '--no-merges', '--max-count=50', '--format=%h %s', 'refs/tags/' . $facts['previousTag'] . '..' . $facts['commit']]); // Commits since then.

    if ($log === null || trim($log) === '') // None, or Git could not say.
    {
        return $notes; // Leave the list out.
    }

    // Inside a code block, so that an "@name" in a commit message tells nobody.
    return $notes . "\n### Changes since " . $facts['previousTag'] . "\n\n```\n" . trim($log) . "\n```\n"; // The list.
}
