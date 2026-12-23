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
 * 📦 Go2My.Link — Build, sign and key-making for releases (#384, piece U3)
 * ============================================================================
 *
 * The work behind scripts/release-build.php, release-sign.php and
 * release-keygen.php. These run on the owner's computer or a GitHub runner,
 * NEVER on the hosting. They use the site's own checks
 * (web/_functions/update_verify.php), so what is built is exactly what a copy
 * will accept.
 *
 * WHAT IS BUILT
 *
 *   go2mylink-<version>-build<N>.zip   the files of web/ from ONE Git commit,
 *                                      without the server's own paths
 *                                      (web/_functions/protected_paths.txt)
 *   release-manifest.json              the list of contents
 *
 * The files are read from the commit, not from the folder on disk, so a stray
 * local file can never get in and the manifest's commit is the truth. The
 * version and build number are read from that commit's version.php, never
 * typed: so an older commit cannot be built under a higher build number. A
 * build number or version or tag given to the script is only CHECKED.
 *
 * The same commit gives the same zip byte for byte on the same machine (the
 * files are in order and carry the commit's time). Another zip library version
 * may pack differently.
 *
 * @package    Go2My.Link
 * @subpackage Scripts
 * @author     MWBM Partners Ltd (MWservices)
 * @since      #384 (piece U3)
 * ============================================================================
 */

require_once dirname(__DIR__) . '/web/_functions/update_verify.php'; // The site's own rules and checks.

/**
 * The tag a release must carry: the version and the build number (D-139).
 * "+build73" is Semantic Versioning's way of adding build information.
 *
 * @param  string $version
 * @param  int    $build
 * @return string  For example 'v1.2.0+build73'.
 */
function g2ml_releaseTagName(string $version, int $build): string
{
    return 'v' . $version . '+build' . $build; // The one form.
}

/**
 * Run a Git command in a repository and give back what it printed.
 *
 * The command is passed as a list, so no shell reads it. Every GIT_* setting is
 * removed from the environment, so a command run from inside a Git hook still
 * works on the repository named here.
 *
 * @param  string             $repo       The repository's top folder.
 * @param  array<int, string> $arguments  What follows "git".
 * @param  string             $input      Text given to Git to read.
 * @return string|null        The output, or null when Git failed.
 */
function g2ml_releaseGit(string $repo, array $arguments, string $input = ''): ?string
{
    $environment = []; // The environment without Git's own settings.

    foreach (getenv() as $name => $value) // Every variable.
    {
        if (!str_starts_with((string) $name, 'GIT_')) // Not one of Git's.
        {
            $environment[$name] = $value; // Keep it.
        }
    }

    // Input and errors go through temporary files, so Git can never stop
    // waiting for us to read one pipe while we wait on another.
    $inputFile = tmpfile(); // What Git reads.
    $errorFile = tmpfile(); // What Git complains about.

    if ($inputFile === false || $errorFile === false) // No temporary files.
    {
        return null; // Cannot run.
    }

    fwrite($inputFile, $input); // Put the input in place.
    rewind($inputFile); // Back to its start.

    $pipes   = []; // Filled by proc_open.
    // 📖 https://www.php.net/manual/en/function.proc-open.php
    $process = proc_open(array_merge(['git', '-C', $repo], $arguments), [0 => $inputFile, 1 => ['pipe', 'w'], 2 => $errorFile], $pipes, null, $environment); // Run Git with the pipes set up above.

    if (!is_resource($process)) // Git would not start.
    {
        return null; // Failed.
    }

    $output = stream_get_contents($pipes[1]); // Everything it printed.
    fclose($pipes[1]); // Done with the pipe.
    $status = proc_close($process); // Its exit status.
    fclose($inputFile); // Remove the temporary files.
    fclose($errorFile); // And the second one.

    if ($status !== 0 || $output === false) // It failed.
    {
        return null; // No answer.
    }

    return $output; // What it printed.
}

/**
 * The files of web/ in one commit that belong in a release.
 *
 * @param  string $repo    The repository's top folder.
 * @param  string $commit  A full commit ID.
 * @return array  A result. When ok, data['files'] maps each path (relative to
 *                web/, sorted) to ['mode' => '0644'|'0755', 'content' => string].
 */
function g2ml_releaseReadFiles(string $repo, string $commit): array
{
    // -z separates entries with a zero byte, so no file name is ever rewritten.
    // 📖 https://git-scm.com/docs/git-ls-tree
    $listing = g2ml_releaseGit($repo, ['ls-tree', '-r', '-z', '--full-tree', $commit, '--', 'web']); // Every file of web/ in that commit.

    if ($listing === null) // Git failed.
    {
        return g2ml_updateRefusal('build-git', 'Git could not list the files of the commit.'); // Refused.
    }

    $wanted = []; // Path => [mode, object ID].

    foreach (explode("\0", $listing) as $entry) // Each entry.
    {
        if ($entry === '') // After the last zero byte.
        {
            continue; // Nothing.
        }

        $parts = []; // Filled by preg_match.

        if (preg_match('/^([0-7]{6}) ([a-z]+) ([0-9a-f]+)\tweb\/(.+)$/sD', $entry, $parts) !== 1) // Not as expected.
        {
            return g2ml_updateRefusal('build-git', 'Git listed a file in a form this script does not know.'); // Refused.
        }

        $path = $parts[4]; // Relative to web/.

        if (g2ml_updateIsProtectedPath($path)) // The server's own: left out, as the upload leaves it out.
        {
            continue; // Not in the release.
        }

        if ($parts[1] !== '100644' && $parts[1] !== '100755') // A link, or another repository inside this one.
        {
            return g2ml_updateRefusal('build-file-kind', 'web/' . $path . ' is not an ordinary file (a symbolic link, for example), so no release is made.'); // Refused.
        }

        $problem = g2ml_updateCheckPath($path); // Would a copy accept the name?

        if ($problem !== '') // No.
        {
            return g2ml_updateRefusal('build-path', 'web/' . $path . ' has a name a copy would refuse (' . $problem . ').'); // Refused.
        }

        $mode = '0644'; // An ordinary file.

        if ($parts[1] === '100755') // Marked as a program.
        {
            $mode = '0755'; // Keep that.
        }

        $wanted[$path] = [$mode, $parts[3]]; // Remember it.
    }

    if ($wanted === []) // Nothing to pack.
    {
        return g2ml_updateRefusal('build-empty', 'The commit has no files under web/ to release.'); // Refused.
    }

    ksort($wanted, SORT_STRING); // The order the manifest requires.

    // One Git process reads every file: we write the IDs, it writes each as
    // "<id> blob <size>\n<content>\n".
    // 📖 https://git-scm.com/docs/git-cat-file
    $request = ''; // The IDs, one per line, in our order.

    foreach ($wanted as $details) // Each file.
    {
        $request .= $details[1] . "\n"; // Ask for it.
    }

    $contents = g2ml_releaseGit($repo, ['cat-file', '--batch'], $request); // All of them.

    if ($contents === null) // Git failed.
    {
        return g2ml_updateRefusal('build-git', 'Git could not read the files of the commit.'); // Refused.
    }

    $files  = []; // The result.
    $offset = 0; // How far into the answer we have read.

    foreach ($wanted as $path => $details) // The same order.
    {
        $lineEnd = strpos($contents, "\n", $offset); // End of the heading line.

        if ($lineEnd === false) // Cut short.
        {
            return g2ml_updateRefusal('build-git', 'Git gave back fewer files than were asked for.'); // Refused.
        }

        $heading = explode(' ', substr($contents, $offset, $lineEnd - $offset)); // ID, type, size.

        if (count($heading) !== 3 || $heading[1] !== 'blob') // Missing, or not a file.
        {
            return g2ml_updateRefusal('build-git', 'Git could not find web/' . $path . '.'); // Refused.
        }

        $size                = (int) $heading[2]; // The file's size.
        $files[(string) $path] = ['mode' => $details[0], 'content' => substr($contents, $lineEnd + 1, $size)]; // Keep it.
        $offset              = $lineEnd + 1 + $size + 1; // Past the content and its line break.
    }

    return g2ml_updateResult(true, '', 'The files were read.', ['files' => $files]); // Passed.
}

/**
 * Write the zip, the same way every time: files in order, the commit's time,
 * ordinary Unix permissions.
 *
 * @param  string $zipPath  Where to write it (must not exist).
 * @param  array  $files    From g2ml_releaseReadFiles().
 * @param  int    $time     The time every entry carries.
 * @return bool
 */
function g2ml_releaseWriteZip(string $zipPath, array $files, int $time): bool
{
    // A zip stores local clock time, so the clock is set to UTC for the writing.
    $previousZone = getenv('TZ'); // What it was.
    putenv('TZ=UTC'); // Same result on every machine.

    $zip = new ZipArchive(); // 📖 https://www.php.net/manual/en/class.ziparchive.php
    $ok  = ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::EXCL) === true); // A new file.

    if ($ok) // Opened.
    {
        foreach ($files as $path => $file) // Each file, already in order.
        {
            $name       = (string) $path; // Its name inside the zip.
            $unixMode   = 0100000 | (int) octdec($file['mode']); // "Ordinary file" plus its permissions.
            $ok         = $zip->addFromString($name, $file['content']) // Add the file,
                && $zip->setMtimeName($name, $time) // give it the fixed time,
                && $zip->setCompressionName($name, ZipArchive::CM_DEFLATE) // compress it,
                && $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, $unixMode << 16); // and record its permissions.

            if (!$ok) // Something failed.
            {
                break; // Stop.
            }
        }

        $ok = $zip->close() && $ok; // Write it out.
    }

    if ($previousZone === false) // TZ was not set before.
    {
        putenv('TZ'); // Unset it again.
    }
    else
    {
        putenv('TZ=' . $previousZone); // Put it back.
    }

    return $ok; // Written or not.
}

/**
 * Build a release from one commit.
 *
 * Options (all strings unless said):
 *   'repo'       the repository's top folder;
 *   'commit'     the commit to build (default 'HEAD');
 *   'out'        the folder to write into (made if needed; not inside web/);
 *   'keyIds'     array: one to four key IDs that will sign it;
 *   'minFrom'    the oldest version that may upgrade straight to this one;
 *   'minPhp'     (default '8.4');
 *   'extensions' array (default: what the setup wizard requires);
 *   'created'    'YYYY-MM-DDTHH:MM:SSZ' (default: now);
 *   'version', 'build', 'tag'  optional: refuse unless they match the code.
 *
 * @param  array $options
 * @return array  A result. When ok, data has 'version', 'build', 'tag',
 *                'channel', 'commit', 'archive' and 'manifest' (file paths).
 */
function g2ml_releaseBuild(array $options): array
{
    $defaults = [ // What is used when a value is not given.
        'commit'     => 'HEAD', // The newest commit.
        'minPhp'     => '8.4', // The lowest PHP the code runs on.
        'extensions' => ['dom', 'json', 'mbstring', 'mysqli', 'openssl', 'zlib'], // What the setup wizard requires.
        'created'    => gmdate('Y-m-d\TH:i:s\Z'), // Now, in UTC.
        'version'    => '', // No check.
        'build'      => '', // No check.
        'tag'        => '', // No check.
    ];
    $options = array_merge($defaults, $options); // Given values win.

    foreach (['repo', 'out', 'keyIds', 'minFrom'] as $needed) // Must be given.
    {
        if (!isset($options[$needed]) || $options[$needed] === '' || $options[$needed] === []) // Missing.
        {
            return g2ml_updateRefusal('build-option', 'The "' . $needed . '" value is missing.'); // Refused.
        }
    }

    if (!class_exists('ZipArchive')) // No zip support.
    {
        return g2ml_updateRefusal('build-zip', 'This PHP has no zip extension.'); // Refused.
    }

    if (g2ml_updateProtectedLists() === null) // The shared list is broken.
    {
        return g2ml_updateRefusal('build-protected-list', 'web/_functions/protected_paths.txt is missing or broken.'); // Refused.
    }

    $repo   = (string) $options['repo']; // The repository.
    $commit = g2ml_releaseGit($repo, ['rev-parse', '--verify', '--end-of-options', $options['commit'] . '^{commit}']); // The full ID.

    if ($commit === null) // No such commit.
    {
        return g2ml_updateRefusal('build-commit', 'There is no such commit: ' . $options['commit']); // Refused.
    }

    $commit     = trim($commit); // Without the line break.
    $commitTime = g2ml_releaseGit($repo, ['show', '-s', '--format=%ct', $commit]); // When it was made.
    $read       = g2ml_releaseReadFiles($repo, $commit); // Its files.

    if (!$read['ok']) // Refused.
    {
        return $read; // With the reason.
    }

    $files = $read['data']['files']; // Path => mode and content.

    foreach (['_functions/version.php', '_sql/steps.json'] as $needed) // A release without these is broken.
    {
        if (!isset($files[$needed])) // Not there.
        {
            return g2ml_updateRefusal('build-missing-file', 'The commit has no web/' . $needed . '.'); // Refused.
        }
    }

    $own = g2ml_updateReadVersionSource($files['_functions/version.php']['content']); // What the code says it is.

    if ($own === null || $commitTime === null) // Cannot tell.
    {
        return g2ml_updateRefusal('version-file-unreadable', 'version.php in the commit does not define the version and build number exactly once each.'); // Refused.
    }

    $version = $own['version']; // From the code.
    $build   = $own['build']; // From the code.
    $tag     = g2ml_releaseTagName($version, $build); // The tag that goes with them.

    // Anything the caller expected must agree with the code.
    foreach (['version' => $version, 'build' => (string) $build, 'tag' => $tag] as $name => $actual) // Each check.
    {
        if ((string) $options[$name] !== '' && (string) $options[$name] !== $actual) // Given, and different.
        {
            return g2ml_updateRefusal('build-mismatch-' . $name, 'The ' . $name . ' given (' . $options[$name] . ') does not match the code, which gives ' . $actual . '.'); // Refused.
        }
    }

    $out = (string) $options['out']; // Where to write.

    if (!is_dir($out) && !mkdir($out, 0755, true)) // Cannot make it.
    {
        return g2ml_updateRefusal('build-out', 'The output folder cannot be made.'); // Refused.
    }

    $zipName      = g2ml_updateArchiveName($version, $build); // The one allowed name.
    $zipPath      = $out . DIRECTORY_SEPARATOR . $zipName; // The archive.
    $manifestPath = $out . DIRECTORY_SEPARATOR . 'release-manifest.json'; // The list of contents.

    if (file_exists($zipPath) || file_exists($manifestPath) || file_exists($manifestPath . '.sig')) // Something already there.
    {
        return g2ml_updateRefusal('build-out', 'The output folder already holds a release. Use an empty folder.'); // Refused.
    }

    if (!g2ml_releaseWriteZip($zipPath, $files, (int) trim($commitTime))) // Pack it.
    {
        return g2ml_updateRefusal('build-zip', 'The zip file could not be written.'); // Refused.
    }

    $list = []; // The manifest's file entries.

    foreach ($files as $path => $file) // Each file, in order.
    {
        $list[] = ['path' => (string) $path, 'sha256' => hash('sha256', $file['content']), 'size' => strlen($file['content']), 'mode' => $file['mode']]; // One entry, as the manifest writes it.
    }

    $manifest = [ // Every field, in the order the site lists them.
        'schema'             => 1, // The manifest format.
        'product'            => G2ML_UPDATE_PRODUCT, // The product.
        'version'            => $version, // From version.php.
        'build'              => $build, // From version.php.
        'channel'            => g2ml_versionChannel($version), // The version's stage.
        'commit'             => $commit, // The commit built.
        'created'            => (string) $options['created'], // When it was made.
        'minimumFromVersion' => (string) $options['minFrom'], // Oldest version that may upgrade.
        'minimumPhp'         => (string) $options['minPhp'], // Lowest PHP.
        'extensions'         => array_values($options['extensions']), // PHP extensions needed.
        'archive'            => ['name' => $zipName, 'size' => (int) filesize($zipPath), 'sha256' => (string) hash_file('sha256', $zipPath)], // The zip's name, size and fingerprint.
        'files'              => $list, // Every file.
        'stepsSha256'        => hash('sha256', $files['_sql/steps.json']['content']), // The step list's fingerprint.
        'keyIds'             => array_values($options['keyIds']), // Who will sign.
    ];

    $bytes   = g2ml_updateCanonicalJson($manifest); // The one JSON form.
    $checked = g2ml_updateParseManifest($bytes); // Would a copy accept it?

    if (!$checked['ok']) // No.
    {
        unlink($zipPath); // Leave nothing half-made.
        return $checked; // With the site's own reason.
    }

    if (file_put_contents($manifestPath, $bytes) !== strlen($bytes)) // Write the manifest.
    {
        return g2ml_updateRefusal('build-out', 'The manifest could not be written.'); // Refused.
    }

    return g2ml_updateResult(true, '', 'Release built: ' . $version . ' build ' . $build . '.', [ // Passed, with what was made.
        'version'  => $version, // Version.
        'build'    => $build, // Build number.
        'tag'      => $tag, // The tag to use.
        'channel'  => $manifest['channel'], // Release channel.
        'commit'   => $commit, // Commit.
        'archive'  => $zipPath, // Path of the zip.
        'manifest' => $manifestPath, // Path of the manifest.
    ]); // Passed.
}

/**
 * Read a secret key as release-keygen.php writes it (base64 of 64 bytes), and
 * check its two halves belong together.
 *
 * @param  string $text
 * @return array{secret: string, id: string}|null
 */
function g2ml_releaseReadSecretKey(string $text): ?array
{
    $raw = g2ml_updateDecodeBase64(trim($text), SODIUM_CRYPTO_SIGN_SECRETKEYBYTES); // The 64 bytes.

    if ($raw === null) // Not a secret key.
    {
        return null; // Refused.
    }

    // The first 32 bytes are the seed the whole pair is made from.
    // 📖 https://www.php.net/manual/en/function.sodium-crypto-sign-seed-keypair.php
    $pair = sodium_crypto_sign_seed_keypair(substr($raw, 0, SODIUM_CRYPTO_SIGN_SEEDBYTES)); // Make it again.

    if (!hash_equals(sodium_crypto_sign_secretkey($pair), $raw)) // Damaged.
    {
        return null; // Refused.
    }

    return ['secret' => $raw, 'id' => g2ml_updateKeyIdFor(sodium_crypto_sign_publickey($pair))]; // The key and its ID.
}

/**
 * Add one signature for a manifest or a channel list.
 *
 * The file is checked first with the site's own rules, and must already name
 * the signing key in "keyIds". The new signature is checked before it is given
 * back. The secret key is never written or printed by this function.
 *
 * @param  string $kind       'manifest' or 'channels'.
 * @param  string $bytes      The exact bytes of the file.
 * @param  string $keyText    The secret key as release-keygen.php writes it.
 * @param  string $existing   The signature file so far, or ''.
 * @return array  A result. When ok, data['signatureFile'] is the whole new
 *                signature file and data['keyId'] the signer.
 */
function g2ml_releaseSign(string $kind, string $bytes, string $keyText, string $existing = ''): array
{
    if (!g2ml_updateSodiumAvailable()) // Cannot sign.
    {
        return g2ml_updateRefusal('sodium-missing', 'This PHP has no sodium extension.'); // Refused.
    }

    if ($kind === 'manifest') // A release's list of contents.
    {
        $prefix = G2ML_UPDATE_RELEASE_PREFIX; // Its label.
        $parsed = g2ml_updateParseManifest($bytes); // Check it.
        $field  = 'manifest'; // Where the result holds it.
    }
    elseif ($kind === 'channels') // The channel list.
    {
        $prefix = G2ML_UPDATE_CHANNELS_PREFIX; // Its label.
        $parsed = g2ml_updateParseChannelIndex($bytes); // Check it.
        $field  = 'index'; // Where the result holds it.
    }
    else
    {
        return g2ml_updateRefusal('sign-kind', 'The kind must be "manifest" or "channels".'); // Refused.
    }

    if (!$parsed['ok']) // A copy would refuse it, so do not sign it.
    {
        return $parsed; // With the reason.
    }

    $key = g2ml_releaseReadSecretKey($keyText); // The signing key.

    if ($key === null) // Not one.
    {
        return g2ml_updateRefusal('sign-key', 'The secret key is not in the form release-keygen.php writes.'); // Refused.
    }

    if (!in_array($key['id'], $parsed['data'][$field]['keyIds'], true)) // The file does not expect this key.
    {
        return g2ml_updateRefusal('key-not-named', 'The file\'s keyIds does not name this key (' . $key['id'] . ').'); // Refused.
    }

    $lines = ''; // The signatures already there.

    if ($existing !== '') // Signed before by another key.
    {
        $old = g2ml_updateParseSignatureFile($existing); // Check it.

        if (!$old['ok']) // Broken.
        {
            return $old; // Refused.
        }

        foreach ($old['data']['signatures'] as $signature) // Each one.
        {
            if ($signature['keyId'] === $key['id']) // Already signed with this key.
            {
                return g2ml_updateRefusal('sign-twice', 'This file already carries a signature from this key.'); // Refused.
            }
        }

        $lines = rtrim($existing, "\n") . "\n"; // Keep them.
    }

    // 📖 https://www.php.net/manual/en/function.sodium-crypto-sign-detached.php
    $signature = sodium_crypto_sign_detached($prefix . $bytes, $key['secret']); // Sign label and file.
    $public    = sodium_crypto_sign_publickey_from_secretkey($key['secret']); // To check it.

    if (!sodium_crypto_sign_verify_detached($signature, $prefix . $bytes, $public)) // It does not check out.
    {
        return g2ml_updateRefusal('signature-invalid', 'The new signature does not check out.'); // Refused.
    }

    $lines .= 'ed25519 ' . $key['id'] . ' ' . base64_encode($signature) . "\n"; // The new line.
    $whole  = g2ml_updateParseSignatureFile($lines); // Still within the limits?

    if (!$whole['ok']) // Too many signatures, for example.
    {
        return $whole; // Refused.
    }

    return g2ml_updateResult(true, '', 'Signed with key ' . $key['id'] . '.', ['signatureFile' => $lines, 'keyId' => $key['id']]); // Passed.
}

/**
 * Make a new release key and write the SECRET half to a new file that only its
 * owner can read. The file must be outside every Git repository, so it cannot
 * be committed by accident.
 *
 * @param  string $secretFile  Where to write it (must not exist).
 * @return array  A result. When ok, data has 'keyId' and 'publicKey' only.
 */
function g2ml_releaseMakeKey(string $secretFile): array
{
    if (!g2ml_updateSodiumAvailable()) // Cannot make keys.
    {
        return g2ml_updateRefusal('sodium-missing', 'This PHP has no sodium extension.'); // Refused.
    }

    $folder = realpath(dirname($secretFile)); // The folder, with links followed.

    if ($folder === false) // No such folder.
    {
        return g2ml_updateRefusal('keygen-folder', 'The folder for the secret key file does not exist.'); // Refused.
    }

    for ($above = $folder; true; $above = dirname($above)) // The folder and every folder above it.
    {
        if (file_exists($above . DIRECTORY_SEPARATOR . '.git')) // A repository or one of its worktrees.
        {
            return g2ml_updateRefusal('keygen-in-repository', 'The secret key file must be outside every Git repository.'); // Refused.
        }

        if (dirname($above) === $above) // The top of the disk.
        {
            break; // Looked everywhere.
        }
    }

    $path     = $folder . DIRECTORY_SEPARATOR . basename($secretFile); // The real place.

    if (is_link($path)) // A link could lead the key somewhere else, even into a repository.
    {
        return g2ml_updateRefusal('keygen-file', 'The secret key file is a link. Name a new file. Nothing was changed.'); // Refused.
    }

    $previous = umask(0077); // Only the owner may read what is made now.
    // Mode "x" refuses to overwrite: https://www.php.net/manual/en/function.fopen.php
    $handle   = @fopen($path, 'x'); // A new file.
    umask($previous); // Put the setting back.

    if ($handle === false) // It exists, or cannot be written.
    {
        return g2ml_updateRefusal('keygen-file', 'The secret key file already exists or cannot be written. Nothing was changed.'); // Refused.
    }

    $pair    = sodium_crypto_sign_keypair(); // A fresh pair.
    $public  = sodium_crypto_sign_publickey($pair); // The half that goes in update_keys.php.
    $line    = base64_encode(sodium_crypto_sign_secretkey($pair)) . "\n"; // The half that is never shown.
    $written = (fwrite($handle, $line) === strlen($line)); // Write it.
    fclose($handle); // Close the file.
    sodium_memzero($line); // Wipe the copy in memory.
    sodium_memzero($pair); // Wipe the pair too.

    if (!$written) // A full disk, for example.
    {
        unlink($path); // Leave no half key.
        return g2ml_updateRefusal('keygen-file', 'The secret key file could not be written.'); // Refused.
    }

    return g2ml_updateResult(true, '', 'Key made.', ['keyId' => g2ml_updateKeyIdFor($public), 'publicKey' => base64_encode($public)]); // Public facts only.
}

/**
 * Read "--name=value" arguments. A name in $lists may be given several times
 * and comes back as a list.
 *
 * @param  array<int, string> $arguments  Without the script's own name.
 * @param  array<int, string> $allowed    The names accepted once.
 * @param  array<int, string> $lists      The names accepted repeatedly.
 * @return array|null  null when something is not understood or repeated.
 */
function g2ml_releaseReadArguments(array $arguments, array $allowed, array $lists = []): ?array
{
    $values = []; // What was given.

    foreach ($arguments as $argument) // Each one.
    {
        $parts = []; // Filled by preg_match.

        if (preg_match('/^--([a-z-]+)=(.*)$/sD', $argument, $parts) !== 1) // Not "--name=value".
        {
            return null; // Refused.
        }

        if (in_array($parts[1], $lists, true)) // May repeat.
        {
            $values[$parts[1]][] = $parts[2]; // Add it.
        }
        elseif (in_array($parts[1], $allowed, true) && !isset($values[$parts[1]])) // Once only.
        {
            $values[$parts[1]] = $parts[2]; // Keep it.
        }
        else
        {
            return null; // Unknown, or given twice.
        }
    }

    return $values; // The arguments.
}
