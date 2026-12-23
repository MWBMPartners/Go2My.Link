<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * Unit tests — downloading, unpacking and testing a release (#384, U6).
 *
 * Covers web/_functions/update_stage.php. No real network is used: every test
 * gives the code fake fetchers. Every key is made here with sodium and thrown
 * away. Every folder is a new temporary one; the real site folder is never
 * touched. Harmful archives are made at test time, some with ZipArchive and
 * some byte by byte (for things ZipArchive refuses to write, such as two
 * entries with the same name).
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #384 (U6)
 */

declare(strict_types=1); // Strict types.

require_once dirname(__DIR__, 2) . '/web/_functions/update_stage.php'; // The code under test.
require_once dirname(__DIR__, 2) . '/scripts/release-lib.php'; // The real release zip writer and build.

if (!function_exists('sodium_crypto_sign_keypair') || !class_exists('ZipArchive')) // This PHP lacks sodium or zip.
{
    echo 'SKIPPED: tests/unit/update_stage_test.php — this PHP has no sodium or no zip extension, so the U6 tests did not run.' . PHP_EOL; // The warning.
    return; // Stop loading this file.
}

// ============================================================================
// Helpers (names start with _g2mlStg so they cannot clash with other tests)
// ============================================================================

/** @return array{public: string, secret: string, id: string} A throwaway key. */
function _g2mlStgKey(): array
{
    $pair   = sodium_crypto_sign_keypair(); // A fresh pair.
    $public = sodium_crypto_sign_publickey($pair); // The public half.

    return array('public' => $public, 'secret' => sodium_crypto_sign_secretkey($pair), 'id' => g2ml_updateKeyIdFor($public)); // The key.
}

/** The key-file entry for a test key. */
function _g2mlStgEntry(array $key): array
{
    return array('keyId' => $key['id'], 'publicKey' => base64_encode($key['public']), 'validFrom' => '', 'validUntil' => '', 'revoked' => false, 'note' => 'Test key, made by update_stage_test.php'); // Always valid.
}

/** A signature file for some bytes. */
function _g2mlStgSign(string $prefix, string $bytes, array $key): string
{
    return 'ed25519 ' . $key['id'] . ' ' . base64_encode(sodium_crypto_sign_detached($prefix . $bytes, $key['secret'])) . "\n"; // One line.
}

/** The facts about a copy that trusts $key. */
function _g2mlStgContext(array $key, array $changes = array()): array
{
    $context = array(
        'currentVersion' => '1.0.0',
        'currentBuild'   => 72,
        'copyChannel'    => 'live',
        'phpVersionId'   => 80400,
        'extensions'     => array('core', 'json', 'mysqli', 'sodium', 'zip'),
        'sodium'         => true,
        'keys'           => array(_g2mlStgEntry($key)),
        'now'            => 1796126400,
    ); // A live copy on 1.0.0 build 72.

    foreach ($changes as $fact => $value) // Each change.
    {
        $context[$fact] = $value; // Replace it.
    }

    return $context; // The facts.
}

/** A new, empty temporary folder. */
function _g2mlStgTemp(): string
{
    $folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml-u6-' . bin2hex(random_bytes(6)); // Its own name.
    mkdir($folder, 0700); // Made.

    return $folder; // The folder.
}

/** Remove a temporary folder, never following links. */
function _g2mlStgRm(string $folder): void
{
    g2ml_updateRemoveTree($folder); // The code's own careful remover.
}

/** Write a file, making its folders. */
function _g2mlStgPut(string $root, string $relative, string $content, int $mode = 0644): void
{
    $path = $root . '/' . $relative; // Where.

    if (!is_dir(dirname($path))) // Its folder is missing.
    {
        mkdir(dirname($path), 0755, true); // Made.
    }

    file_put_contents($path, $content); // Written.
    chmod($path, $mode); // Its permissions.
}

/**
 * The files of a small but complete test release.
 *
 * @return array<string, array{mode: string, content: string}>  Sorted by path.
 */
function _g2mlStgReleaseFiles(string $version, int $build, array $extra = array()): array
{
    $htaccess = "RewriteEngine On\n" . G2ML_UPDATE_PASS_MARKER . "\nRewriteRule ^x$ index.php [L]\n"; // A web root's rules, with the marker.
    $php      = "<?php\n// A test file.\n"; // Valid PHP.

    $files = array(
        '_functions/version.php'                 => "<?php\nif (!defined('G2ML_VERSION'))\n{\n    define('G2ML_VERSION', '" . $version . "');\n}\nif (!defined('G2ML_BUILD'))\n{\n    define('G2ML_BUILD', " . $build . ");\n}\n",
        '_functions/update_verify.php'           => $php,
        '_functions/update_keys.php'             => "<?php\nreturn array();\n",
        '_functions/protected_paths.txt'         => "[exclude]\nx\$\n[include]\ny\$\n[release-only]\nz\$\n",
        '_functions/environment.php'             => $php,
        '_functions/setup/steps_manifest.php'    => $php,
        '_includes/page_init.php'                => $php,
        '_sql/steps.json'                        => "{\"manifestVersion\": 1, \"steps\": []}\n",
        'Go2My.Link/public_html/index.php'       => $php,
        'Go2My.Link/public_html/.htaccess'       => $htaccess,
        'Go2My.Link/public_html/.well-known/security.txt' => "Contact: mailto:security@example.invalid\n",
        'Go2My.Link/_admin/public_html/index.php' => $php,
        'Go2My.Link/_admin/public_html/.htaccess' => $htaccess,
        'G2My.Link/public_html/index.php'        => $php,
        'G2My.Link/public_html/.htaccess'        => $htaccess,
        'Lnks.page/public_html/index.php'        => $php,
        'Lnks.page/public_html/.htaccess'        => $htaccess,
        'assets/readme.txt'                      => "Pictures.\n",
    ); // Path => content.

    foreach ($extra as $path => $content) // Extra or replaced files.
    {
        $files[$path] = $content; // Set.
    }

    $out = array(); // Path => mode and content.

    foreach ($files as $path => $content) // Each file.
    {
        $out[(string) $path] = array('mode' => '0644', 'content' => $content); // An ordinary file.
    }

    ksort($out, SORT_STRING); // The order the manifest requires.

    return $out; // The files.
}

/** The manifest's list of files for a set of files. */
function _g2mlStgFileList(array $files): array
{
    $list = array(); // The entries.

    foreach ($files as $path => $file) // Each file, in order.
    {
        $list[] = array('path' => (string) $path, 'sha256' => hash('sha256', $file['content']), 'size' => strlen($file['content']), 'mode' => $file['mode']); // One entry.
    }

    return $list; // The list.
}

/**
 * A manifest (as an array) for files and an archive already written.
 *
 * @param  array  $list     From _g2mlStgFileList().
 * @param  string $zipPath  The archive (its size and fingerprint are used).
 */
function _g2mlStgManifestArray(array $list, string $zipPath, string $version, int $build, string $keyId, string $stepsSha): array
{
    return array(
        'schema'             => 1,
        'product'            => 'go2mylink',
        'version'            => $version,
        'build'              => $build,
        'channel'            => g2ml_versionChannel($version),
        'commit'             => str_repeat('a1', 20),
        'created'            => '2026-12-01T09:30:00Z',
        'minimumFromVersion' => '1.0.0-alpha.1',
        'minimumPhp'         => '8.4',
        'extensions'         => array('json'),
        'archive'            => array('name' => g2ml_updateArchiveName($version, $build), 'size' => (int) filesize($zipPath), 'sha256' => (string) hash_file('sha256', $zipPath)),
        'files'              => $list,
        'stepsSha256'        => $stepsSha,
        'keyIds'             => array($keyId),
    ); // Every field, in order.
}

/**
 * A whole release: the archive written with the real release writer, and its
 * manifest signed by $key.
 *
 * @return array{zip: string, bytes: string, sig: string, manifest: array, files: array}
 */
function _g2mlStgRelease(string $folder, string $version, int $build, array $key, array $extra = array()): array
{
    $files = _g2mlStgReleaseFiles($version, $build, $extra); // The files.
    $zip   = $folder . '/' . g2ml_updateArchiveName($version, $build); // The archive.

    assert_true(g2ml_releaseWriteZip($zip, $files, 1796000000), 'the test archive is written'); // The real writer.

    $manifest = _g2mlStgManifestArray(_g2mlStgFileList($files), $zip, $version, $build, $key['id'], hash('sha256', $files['_sql/steps.json']['content'])); // Its manifest.
    $bytes    = g2ml_updateCanonicalJson($manifest); // The exact form.

    return array('zip' => $zip, 'bytes' => $bytes, 'sig' => _g2mlStgSign(G2ML_UPDATE_RELEASE_PREFIX, $bytes, $key), 'manifest' => $manifest, 'files' => $files); // Everything.
}

/**
 * Write a zip file byte by byte, so tests can make archives that ZipArchive
 * will not write (two entries with one name, sizes that lie).
 *
 * @param string $path
 * @param array  $entries  Each: 'name', 'data', 'mode' (Unix type and permissions),
 *                         'deflate' (bool), and optionally 'size' (the size claimed).
 */
function _g2mlStgRawZip(string $path, array $entries): void
{
    $local   = ''; // The file records.
    $central = ''; // The directory at the end.

    foreach ($entries as $entry) // Each entry.
    {
        $data    = $entry['data']; // Its content.
        $method  = 0; // Stored.
        $stored  = $data; // As stored.

        if (!empty($entry['deflate'])) // Compressed.
        {
            $method = 8; // Deflate.
            $stored = (string) gzdeflate($data); // Raw deflate.
        }

        $size = strlen($data); // The true size.

        if (isset($entry['size'])) // A size that lies.
        {
            $size = $entry['size']; // Claimed.
        }

        $crc    = crc32($data); // Its check value.
        $offset = strlen($local); // Where its record starts.
        $name   = $entry['name']; // Its name.

        // 📖 https://pkware.cachefly.net/webdocs/casestudies/APPNOTE.TXT (sections 4.3.7 and 4.3.12)
        $local   .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, $method, 0, 0x5A21, $crc, strlen($stored), $size, strlen($name), 0) . $name . $stored; // The file record.
        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, (3 << 8) | 20, 20, 0, $method, 0, 0x5A21, $crc, strlen($stored), $size, strlen($name), 0, 0, 0, 0, ($entry['mode'] << 16) & 0xFFFFFFFF, $offset) . $name; // Its directory entry (made on Unix).
    }

    $count = count($entries); // How many.
    $end   = pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen($central), strlen($local), 0); // The end record.

    file_put_contents($path, $local . $central . $end); // Written.
}

/** Raw zip entries for a set of files (all ordinary, stored). */
function _g2mlStgRawEntries(array $files): array
{
    $entries = array(); // The list.

    foreach ($files as $path => $file) // Each file.
    {
        $entries[] = array('name' => (string) $path, 'data' => $file['content'], 'mode' => 0100000 | (int) octdec($file['mode']), 'deflate' => false); // One entry.
    }

    return $entries; // The list.
}

/** The offer the daily check would have kept. */
function _g2mlStgOffer(string $version, int $build): array
{
    return g2ml_updateFoundAnswer('github', (string) g2ml_versionChannel($version), $version, $build, false); // A "found" answer.
}

/** A fake small-file fetcher answering from a table, keeping a log. */
function _g2mlStgFetcher(array $answers, array &$log): callable
{
    return function (string $url, int $maxBytes) use ($answers, &$log): array
    {
        $log[] = $url; // Remember it.

        if (!array_key_exists($url, $answers)) // Nothing there.
        {
            return array('ok' => false, 'status' => 404, 'body' => '', 'error' => 'status-404'); // Not found.
        }

        return array('ok' => true, 'status' => 200, 'body' => $answers[$url], 'error' => ''); // Found.
    };
}

/**
 * A fake file fetcher: adds the table's bytes for an address to the file,
 * starting at $offset, at most $chunk bytes a call (0: all of it).
 */
function _g2mlStgFileFetcher(array $answers, array &$log, int $chunk = 0): callable
{
    return function (string $url, string $path, int $offset, int $maxBytes) use ($answers, &$log, $chunk): array
    {
        $log[] = $url; // Remember it.

        if (!array_key_exists($url, $answers)) // Nothing there.
        {
            return array('ok' => false, 'status' => 404, 'error' => 'status-404'); // Not found.
        }

        $piece = substr($answers[$url], $offset); // From where the file stops.

        if ($chunk > 0) // A short answer this time.
        {
            $piece = substr($piece, 0, $chunk); // Only a part.
        }

        $handle = fopen($path, 'cb'); // The file.
        ftruncate($handle, $offset); // What it already had.
        fseek($handle, $offset); // After it.
        fwrite($handle, $piece); // The new part.
        fclose($handle); // Done.

        return array('ok' => true, 'status' => 206, 'error' => ''); // Worked.
    };
}

/** The web addresses of a release's manifest, signature and archive. */
function _g2mlStgUrls(string $version, int $build): array
{
    $manifest = g2ml_updateReleaseFileUrl(g2ml_updateTagName($version, $build), 'release-manifest.json'); // The manifest.

    return array('manifest' => $manifest, 'sig' => $manifest . '.sig', 'zip' => g2ml_updateReleaseFileUrl(g2ml_updateTagName($version, $build), g2ml_updateArchiveName($version, $build))); // All three.
}

/**
 * A live copy: an older release's files plus the server's own files, both
 * inside the release's folders (carried over) and at the top (left alone).
 */
function _g2mlStgLiveCopy(): string
{
    $root = _g2mlStgTemp(); // Its own folder.

    _g2mlStgPut($root, 'Go2My.Link/public_html/index.php', "<?php\n// Old code.\n"); // Old code (replaced, never carried).
    _g2mlStgPut($root, 'Go2My.Link/public_html/.htaccess', "RewriteEngine On\n"); // Old rules.
    _g2mlStgPut($root, 'Go2My.Link/public_html/.well-known/security.txt', "Old contact\n"); // The repository owns this one: not carried.
    _g2mlStgPut($root, 'Go2My.Link/public_html/.well-known/acme-challenge/token123', "certificate check\n"); // Carried.
    _g2mlStgPut($root, 'Go2My.Link/public_html/.htpasswd', "user:hash\n", 0640); // Carried.
    _g2mlStgPut($root, 'Go2My.Link/public_html/error_log', "an old error\n"); // Carried.
    _g2mlStgPut($root, 'Go2My.Link/.auth/auth_creds.php', "<?php\nrequire dirname(__DIR__, 2) . '/_auth_keys/auth_creds.php';\n", 0600); // Carried, private.
    _g2mlStgPut($root, '_libraries/maxminddb/GeoLite2-Country.mmdb', str_repeat("\x00\x01", 500)); // Carried.
    _g2mlStgPut($root, '_functions/old_file.php', "<?php\n// Gone in the new release.\n"); // Old code (not carried).
    _g2mlStgPut($root, '_auth_keys/auth_creds.php', "<?php\n// secrets\n", 0600); // At the top: left where it is.
    _g2mlStgPut($root, '_uploads/avatar.png', 'png'); // At the top: left where it is.
    _g2mlStgPut($root, '.g2ml-channel', "live\n"); // At the top: left where it is.
    _g2mlStgPut($root, '.g2ml-static-pass', str_repeat('ab', 32) . "\n"); // At the top: left where it is.
    _g2mlStgPut($root, '.g2ml-build', "commit=abcdef1\n"); // The updater's own: never carried.

    return $root; // The copy.
}

/** Every entry of a folder (except _upgrade at the top) with its fingerprint and permissions. */
function _g2mlStgSnapshot(string $root): array
{
    $out   = array(); // Path => description.
    $stack = array(''); // Folders to read.

    while (count($stack) > 0) // Until done.
    {
        $relative = array_pop($stack); // The next folder.

        foreach (scandir($root . '/' . $relative) as $name) // Each entry.
        {
            if ($name === '.' || $name === '..' || ($relative === '' && $name === G2ML_UPDATE_WORK_FOLDER)) // Not part of the snapshot.
            {
                continue; // Skipped.
            }

            $child = ltrim($relative . '/' . $name, '/'); // Relative path.
            $full  = $root . '/' . $child; // Real path.
            clearstatcache(true, $full); // Fresh details.

            if (is_link($full)) // A link.
            {
                $out[$child] = 'link:' . readlink($full); // Where it points.
            }
            elseif (is_dir($full)) // A folder.
            {
                $out[$child] = 'dir:' . decoct(fileperms($full) & 0777); // Its permissions.
                $stack[]     = $child; // Read it too.
            }
            else // A file.
            {
                $out[$child] = hash_file('sha256', $full) . ':' . decoct(fileperms($full) & 0777) . ':' . filemtime($full); // Content, permissions and time.
            }
        }
    }

    ksort($out); // A fixed order.

    return $out; // The snapshot.
}

/** Everything a staging run needs, ready for one call. */
function _g2mlStgSetup(string $version = '1.0.1', int $build = 73, array $extra = array(), array $contextChanges = array()): array
{
    $key     = _g2mlStgKey(); // The trusted key.
    $work    = _g2mlStgTemp(); // Where the release is built.
    $release = _g2mlStgRelease($work, $version, $build, $key, $extra); // The release.
    $urls    = _g2mlStgUrls($version, $build); // Its addresses.
    $live    = _g2mlStgLiveCopy(); // The live copy.

    return array(
        'key'     => $key,
        'work'    => $work,
        'release' => $release,
        'urls'    => $urls,
        'live'    => $live,
        'context' => _g2mlStgContext($key, $contextChanges),
        'small'   => array($urls['manifest'] => $release['bytes'], $urls['sig'] => $release['sig']),
        'files'   => array($urls['zip'] => (string) file_get_contents($release['zip'])),
    ); // Everything.
}

/** The names inside a folder (none when it does not exist). */
function _g2mlStgList(string $folder): array
{
    if (!is_dir($folder)) // Not there.
    {
        return array(); // Nothing.
    }

    return array_values(array_diff(scandir($folder), array('.', '..'))); // The names.
}

// ============================================================================
// Small pieces
// ============================================================================

test('#384 U6: the archive address is the manifest\'s folder with the archive\'s name', function (): void
{
    $manifest = 'https://github.com/MWBMPartners/Go2My.Link/releases/download/v1.0.1%2Bbuild73/release-manifest.json'; // A manifest address.

    assert_same('https://github.com/MWBMPartners/Go2My.Link/releases/download/v1.0.1%2Bbuild73/go2mylink-1.0.1-build73.zip', g2ml_updateArchiveUrl($manifest, 'go2mylink-1.0.1-build73.zip')); // Beside it.
    assert_same('', g2ml_updateArchiveUrl('https://github.com/x/other.json', 'go2mylink-1.0.1-build73.zip'), 'not a manifest address'); // None.
    assert_same('', g2ml_updateArchiveUrl($manifest, '../x.zip'), 'not a plain zip name'); // None.
    assert_same('', g2ml_updateArchiveUrl($manifest, 'a/b.zip'), 'a slash'); // None.
});

test('#384 U6: entry names must be safe and inside the release\'s folders, protected names refused both ways', function (): void
{
    foreach (array('Go2My.Link/public_html/index.php', '_functions/version.php', 'assets/BrandKit/logo.svg', 'Go2My.Link/public_html/.well-known/security.txt') as $name) // Good names.
    {
        assert_same('', g2ml_updateCheckEntryName($name), $name); // Accepted.
    }

    $bad = array(
        '../evil.php', '/etc/passwd', 'C:/x.php', 'Go2My.Link/../../evil.php', 'Go2My.Link\\..\\evil.php', // Escapes.
        'index.php', '.htaccess', // Files at the very top.
        'evil/x.php', 'go2my.link/public_html/index.php', '_Functions/x.php', // Not a release folder (the case must match).
        'Go2My.Link/.auth/auth_creds.php', 'Go2My.Link/public_html/.htpasswd', '_libraries/maxminddb/x.mmdb', // Protected files.
        '_auth_keys/x.php', 'Go2My.Link/_auth_keys', 'Go2My.Link/_Auth_Keys/k.php', 'Go2My.Link/_uploads', // A protected folder, as a folder or as a file.
        'Go2My.Link/.installed/x', 'Go2My.Link/public_html/.htpasswd/x', 'Go2My.Link/error_log/x.php', // A protected file's name used as a folder.
        'Go2My.Link/_upgrade/x.php', 'Go2My.Link/.g2ml-build', // The updater's own.
        'Go2My.Link/public_html/.well-known/acme-challenge/x', // A certificate check.
        "Go2My.Link/a\x00b.php", 'Go2My.Link/a b.php', // Odd characters.
    ); // Refused names.

    foreach ($bad as $name) // Each one.
    {
        assert_true(g2ml_updateCheckEntryName($name) !== '', 'refused: ' . $name); // Refused.
    }
});

test('#384 U6: the release folders list matches the repository\'s web/ folder', function (): void
{
    $web = dirname(__DIR__, 2) . '/web'; // The repository's site folder.

    foreach (g2ml_updateReleaseTopFolders() as $folder) // Each listed folder.
    {
        assert_true(is_dir($web . '/' . $folder), 'web/' . $folder . ' exists'); // It is there.
    }

    foreach (scandir($web) as $name) // Each entry at the top of web/.
    {
        if ($name === '.' || $name === '..' || g2ml_updateIsProtectedPath($name)) // Not part of a release.
        {
            continue; // Skipped.
        }

        assert_true(is_dir($web . '/' . $name), 'web/' . $name . ' would be a file at the top of a release, which copies refuse'); // No top-level files.
        assert_true(in_array($name, g2ml_updateReleaseTopFolders(), true), 'web/' . $name . ' is in g2ml_updateReleaseTopFolders(), or copies would refuse every release'); // Listed.
    }
});

test('#384 U6: every required file is in the repository', function (): void
{
    foreach (g2ml_updateRequiredFiles() as $file) // Each one.
    {
        assert_true(is_file(dirname(__DIR__, 2) . '/web/' . $file), 'web/' . $file); // There.
    }

    foreach (g2ml_updatePassRoots() as $root) // Each web root.
    {
        $text = (string) file_get_contents(dirname(__DIR__, 2) . '/web/' . $root . '/.htaccess'); // Its rules.
        assert_same(1, substr_count("\n" . $text . "\n", "\n" . G2ML_UPDATE_PASS_MARKER . "\n"), $root . ' holds the marker line once'); // Once.
    }
});

test('#384 U6: the updater\'s work folder is protected from the upload and from releases, and never carried', function (): void
{
    $lists = g2ml_updateParseProtectedList((string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/protected_paths.txt')); // The shared list.

    assert_true(is_array($lists)); // Readable.
    assert_true(in_array('(^|/)_upgrade/', $lists['exclude'], true), 'the upload leaves _upgrade/ alone'); // In the upload's list.
    assert_true(in_array('(^|/)_upgrade/', $lists['release-only'], true), 'the updater never copies it'); // In the updater's list.
    assert_true(g2ml_updateIsProtectedPath('_upgrade/staging/x'), 'never in a release'); // Protected.
    assert_false(g2ml_updateIsCarriedPath('_upgrade'), 'never carried'); // Not carried.
    assert_false(g2ml_updateIsCarriedPath('Go2My.Link/_upgrade/x'), 'never carried, at any depth'); // Not carried.
    assert_false(g2ml_updateIsCarriedPath('.g2ml-build'), 'the old upload note is never carried'); // Not carried.
    assert_true(g2ml_updateIsCarriedPath('Go2My.Link/.auth'), 'credentials are carried'); // Carried.
    assert_false(g2ml_updateIsCarriedPath('Go2My.Link/public_html/.well-known/security.txt'), 'the repository\'s own file is not'); // Not carried.

    if (!function_exists('shell_exec') || trim((string) shell_exec('command -v bash')) === '') // No shell here.
    {
        echo 'SKIPPED (upload list check): shell_exec or bash is not available here' . PHP_EOL; // Say so.
        return; // Stop.
    }

    $root   = dirname(__DIR__, 2); // The repository.
    $script = '. ' . escapeshellarg($root . '/scripts/protected-paths.sh') . ' && g2ml_load_protected_paths ' . escapeshellarg($root . '/web/_functions/protected_paths.txt') . ' && printf "%s\n" "${EXCLUDES[@]}"'; // The upload's list.
    $out    = (string) shell_exec('bash -c ' . escapeshellarg($script)); // Run it.

    assert_true(in_array('(^|/)_upgrade/', explode("\n", $out), true), 'the upload script reads _upgrade/ into EXCLUDES'); // There.
});

test('#384 U6: the PHP syntax check reads PHP without running it', function (): void
{
    $folder = _g2mlStgTemp(); // A folder.

    file_put_contents($folder . '/good.php', "<?php\nfunction a(): int\n{\n    return 1;\n}\n"); // Good.
    file_put_contents($folder . '/bad.php', "<?php\nif (\n"); // Broken.
    file_put_contents($folder . '/runs.php', "<?php\nfile_put_contents(__DIR__ . '/ran', 'x');\n"); // Would write a file if run.

    assert_same('', g2ml_updateSyntaxProblem($folder . '/good.php')); // Fine.
    assert_contains('line', g2ml_updateSyntaxProblem($folder . '/bad.php')); // Where.
    assert_same('', g2ml_updateSyntaxProblem($folder . '/runs.php')); // Fine.
    assert_false(file_exists($folder . '/ran'), 'the file was read, not run'); // Not run.
    assert_same('cannot be read', g2ml_updateSyntaxProblem($folder . '/missing.php')); // Missing.

    _g2mlStgRm($folder); // Tidy.
});

test('#384 U6: the real downloader refuses an address off the list, or a link as its file, before any request', function (): void
{
    $folder = _g2mlStgTemp(); // A folder.

    $answer = g2ml_updateHttpDownload('http://github.com/x.zip', $folder . '/a.part', 0, 10); // Plain http.
    assert_same('address-not-allowed', $answer['error']); // Refused.
    assert_false(file_exists($folder . '/a.part'), 'no file made'); // Nothing.

    $answer = g2ml_updateHttpDownload('https://evil.example/x.zip', $folder . '/a.part', 0, 10); // Another host.
    assert_same('address-not-allowed', $answer['error']); // Refused.

    if (function_exists('symlink')) // Links can be made here.
    {
        symlink($folder . '/elsewhere', $folder . '/link.part'); // The download file is a link.
        $answer = g2ml_updateHttpDownloadOne('https://github.com/x.zip', $folder . '/link.part', 0, 10); // An allowed address (refused before any request).
        assert_same('target-not-a-file', $answer['error']); // Refused.
        assert_false(file_exists($folder . '/elsewhere'), 'nothing written through the link'); // Nothing.
    }

    _g2mlStgRm($folder); // Tidy.
});

// ============================================================================
// The whole job, with fake fetchers
// ============================================================================

test('#384 U6: a good release is staged in a new private folder; server files are carried; the live copy is unchanged', function (): void
{
    $setup  = _g2mlStgSetup(); // Release 1.0.1 build 73 for a live copy on 1.0.0 build 72.
    $before = _g2mlStgSnapshot($setup['live']); // The live copy before.
    $log    = array(); // Small downloads.
    $zipLog = array(); // Archive downloads.

    $result = g2ml_updateStageRelease(_g2mlStgOffer('1.0.1', 73), $setup['live'], $setup['context'], _g2mlStgFetcher($setup['small'], $log), _g2mlStgFileFetcher($setup['files'], $zipLog)); // Stage it.

    assert_true($result['ok'], 'staged: ' . $result['reason'] . ' ' . $result['message']); // Worked.
    assert_same($before, _g2mlStgSnapshot($setup['live']), 'the live copy did not change at all'); // Untouched.
    assert_same(array($setup['urls']['manifest'], $setup['urls']['sig']), $log, 'the manifest and its signature were fetched'); // Two small downloads.
    assert_same(array($setup['urls']['zip']), $zipLog, 'the archive was fetched once'); // One archive download.

    $staging = $result['data']['staging']; // The new copy.
    $work    = g2ml_updateWorkPaths($setup['live']); // The work folder.

    assert_same($work['staging'], dirname($staging), 'inside _upgrade/staging'); // Where.
    assert_same(1, preg_match('/^1\.0\.1-build73-[0-9a-f]{8}$/D', basename($staging)), 'named after the release, with a random part'); // Its name.
    assert_same('700', decoct(fileperms($staging) & 0777), 'private'); // Private.
    assert_same('700', decoct(fileperms($work['root']) & 0777), 'the work folder is private'); // Private.

    foreach ($setup['release']['files'] as $path => $file) // Each release file.
    {
        assert_same($file['content'], (string) file_get_contents($staging . '/' . $path), $path); // Unpacked exactly.
        assert_same('644', decoct(fileperms($staging . '/' . $path) & 0777), $path . ' permissions'); // Ordinary.
    }

    $carried = array(); // The carried paths.

    foreach ($result['data']['carried'] as $item) // Each one.
    {
        $carried[] = $item['path']; // Its path.
    }

    sort($carried); // A fixed order.
    assert_same(array('Go2My.Link/.auth/auth_creds.php', 'Go2My.Link/public_html/.htpasswd', 'Go2My.Link/public_html/.well-known/acme-challenge/token123', 'Go2My.Link/public_html/error_log', '_libraries/maxminddb/GeoLite2-Country.mmdb'), $carried, 'the server files inside the release folders were carried'); // Exactly these.

    assert_same('600', decoct(fileperms($staging . '/Go2My.Link/.auth/auth_creds.php') & 0777), 'a private file stays private'); // Kept.
    assert_same('640', decoct(fileperms($staging . '/Go2My.Link/public_html/.htpasswd') & 0777), 'permissions are kept'); // Kept.
    assert_same("Contact: mailto:security@example.invalid\n", (string) file_get_contents($staging . '/Go2My.Link/public_html/.well-known/security.txt'), 'the release\'s own security.txt wins'); // The release's.

    foreach (array('_auth_keys', '_uploads', '.g2ml-channel', '.g2ml-static-pass', '.g2ml-build', '_functions/old_file.php', '_upgrade') as $absent) // Left where they are, or gone with the old code.
    {
        assert_false(file_exists($staging . '/' . $absent), $absent . ' is not in the new copy'); // Not there.
    }

    assert_same($setup['release']['bytes'], (string) file_get_contents($staging . '/release-manifest.json'), 'the signed manifest is kept for U7'); // Kept.
    assert_same($setup['release']['sig'], (string) file_get_contents($staging . '/release-manifest.json.sig'), 'and its signature'); // Kept.
    assert_contains(G2ML_UPDATE_PASS_MARKER, (string) file_get_contents($staging . '/Go2My.Link/public_html/.htaccess'), 'the live copy gets no hidden-pass rule'); // Unchanged.
    assert_same(array(), _g2mlStgList($work['downloads']), 'the downloaded archive was removed'); // Tidied.

    $record = json_decode((string) file_get_contents($work['record']), true); // The record for U7.
    assert_same(basename($staging), $record['folder']); // The folder.
    assert_same('1.0.1', $record['version']); // The version.
    assert_same(73, $record['build']); // The build.
    assert_same('600', decoct(fileperms($work['record']) & 0777), 'the record is private'); // Private.
    assert_same(array(basename($staging)), $record['kept'], 'the record lists the one copy it keeps'); // Kept.
    assert_same($result['data']['carried'], $record['carried'], 'the record lists every carried file with its fingerprint'); // Listed.
    assert_same(array(basename($staging)), _g2mlStgList($work['staging']), 'only the finished folder is left: no .partial'); // Nothing half-made.
    assert_false($result['data']['reused'], 'made in this run'); // Fresh.

    _g2mlStgRm($setup['live']); // Tidy.
    _g2mlStgRm($setup['work']); // Tidy.
});

test('#384 U6: a test copy gets the hidden-pass rule and a new code; the live folder\'s code is untouched', function (): void
{
    $setup  = _g2mlStgSetup('1.0.1-alpha.1', 73, array(), array('currentVersion' => '1.0.0-alpha.1', 'copyChannel' => 'alpha')); // An alpha copy.
    $before = _g2mlStgSnapshot($setup['live']); // The live folder before.
    $log    = array(); // Small downloads.
    $zipLog = array(); // Archive downloads.

    $result = g2ml_updateStageRelease(_g2mlStgOffer('1.0.1-alpha.1', 73), $setup['live'], $setup['context'], _g2mlStgFetcher($setup['small'], $log), _g2mlStgFileFetcher($setup['files'], $zipLog)); // Stage it.

    assert_true($result['ok'], 'staged: ' . $result['reason'] . ' ' . $result['message']); // Worked.
    assert_same($before, _g2mlStgSnapshot($setup['live']), 'nothing in the copy\'s own folders changed'); // Untouched.

    $staging = $result['data']['staging']; // The new copy.
    $code    = trim((string) file_get_contents($staging . '/.g2ml-static-pass')); // The new code.

    assert_same(1, preg_match('/^[0-9a-f]{64}$/D', $code), 'a new 64-character code'); // Its form.
    assert_true($code !== str_repeat('ab', 32), 'not the old code'); // New.

    foreach (g2ml_updatePassRoots() as $root) // Each web root.
    {
        $text = (string) file_get_contents($staging . '/' . $root . '/.htaccess'); // Its rules.
        assert_contains('RewriteCond %{HTTP_COOKIE} !(^|;\s*)G2ML_TEST_PASS_ALPHA=' . $code . '(;|$)', $text, $root); // The rule.
        assert_false(str_contains($text, "\n" . G2ML_UPDATE_PASS_MARKER . "\n"), $root . ' marker gone'); // Replaced.
    }

    _g2mlStgRm($setup['live']); // Tidy.
    _g2mlStgRm($setup['work']); // Tidy.
});

test('#384 U6: a bad signature, an altered manifest, a wrong build or a wrong version is refused before the archive is fetched', function (): void
{
    $setup = _g2mlStgSetup(); // A good release.
    $other = _g2mlStgKey(); // A key the copy does not trust.
    $cases = array(); // Name => [offer, small answers, expected reason].

    $cases['signed by an unknown key'] = array(_g2mlStgOffer('1.0.1', 73), array($setup['urls']['manifest'] => $setup['release']['bytes'], $setup['urls']['sig'] => _g2mlStgSign(G2ML_UPDATE_RELEASE_PREFIX, $setup['release']['bytes'], $other)), 'unknown-key'); // Not trusted.
    $cases['manifest changed after signing'] = array(_g2mlStgOffer('1.0.1', 73), array($setup['urls']['manifest'] => str_replace('"minimumPhp": "8.4"', '"minimumPhp": "8.5"', $setup['release']['bytes']), $setup['urls']['sig'] => $setup['release']['sig']), 'signature-invalid'); // Altered.
    $cases['offer names another build'] = array(_g2mlStgOffer('1.0.1', 74), array(_g2mlStgUrls('1.0.1', 74)['manifest'] => $setup['release']['bytes'], _g2mlStgUrls('1.0.1', 74)['sig'] => $setup['release']['sig']), 'build-mismatch'); // A replayed manifest under another build.
    $cases['offer names another version'] = array(_g2mlStgOffer('1.0.2', 73), array(_g2mlStgUrls('1.0.2', 73)['manifest'] => $setup['release']['bytes'], _g2mlStgUrls('1.0.2', 73)['sig'] => $setup['release']['sig']), 'version-mismatch'); // Another version.
    $cases['no signature file'] = array(_g2mlStgOffer('1.0.1', 73), array($setup['urls']['manifest'] => $setup['release']['bytes']), 'manifest-unreachable'); // Missing.

    foreach ($cases as $name => $case) // Each case.
    {
        $log    = array(); // Small downloads.
        $zipLog = array(); // Archive downloads.
        $result = g2ml_updateStageRelease($case[0], $setup['live'], $setup['context'], _g2mlStgFetcher($case[1], $log), _g2mlStgFileFetcher($setup['files'], $zipLog)); // Try.

        assert_false($result['ok'], $name); // Refused.
        assert_same($case[2], $result['reason'], $name); // For this reason.
        assert_same(array(), $zipLog, $name . ': the archive was never fetched'); // Not fetched.
        assert_same(array(), _g2mlStgList(g2ml_updateWorkPaths($setup['live'])['staging']), $name . ': no new copy was made'); // Nothing made.
    }

    _g2mlStgRm($setup['live']); // Tidy.
    _g2mlStgRm($setup['work']); // Tidy.
});

test('#384 U6: an offer that is not "found", or points off the host list, fetches nothing', function (): void
{
    $setup = _g2mlStgSetup(); // A good release.
    $bad   = array(); // Offers.

    $bad['none']         = g2ml_updateAnswer('none'); // Nothing offered.
    $bad['other host']   = array_merge(_g2mlStgOffer('1.0.1', 73), array('manifestUrl' => 'https://evil.example/release-manifest.json', 'signatureUrl' => 'https://evil.example/release-manifest.json.sig')); // Off the list.
    $bad['plain http']   = array_merge(_g2mlStgOffer('1.0.1', 73), array('manifestUrl' => 'http://github.com/x/release-manifest.json', 'signatureUrl' => 'http://github.com/x/release-manifest.json.sig')); // Not https.
    $bad['sig elsewhere'] = array_merge(_g2mlStgOffer('1.0.1', 73), array('signatureUrl' => 'https://github.com/x/other.sig')); // The signature not beside the manifest.
    $bad['build as text'] = array_merge(_g2mlStgOffer('1.0.1', 73), array('build' => '73')); // Text, not a number.

    foreach ($bad as $name => $offer) // Each one.
    {
        $log    = array(); // Small downloads.
        $zipLog = array(); // Archive downloads.
        $result = g2ml_updateStageRelease($offer, $setup['live'], $setup['context'], _g2mlStgFetcher($setup['small'], $log), _g2mlStgFileFetcher($setup['files'], $zipLog)); // Try.

        assert_false($result['ok'], $name); // Refused.
        assert_same(array(), $log, $name . ': nothing fetched'); // Nothing.
        assert_same(array(), $zipLog, $name . ': no archive fetched'); // Nothing.
    }

    _g2mlStgRm($setup['live']); // Tidy.
    _g2mlStgRm($setup['work']); // Tidy.
});

test('#384 U6: an archive that differs from its signed fingerprint, or is bigger, is removed and refused', function (): void
{
    $setup = _g2mlStgSetup(); // A good release.
    $work  = g2ml_updateWorkPaths($setup['live']); // The work folder.
    $log   = array(); // Small downloads.

    $good    = $setup['files'][$setup['urls']['zip']]; // The real archive.
    $changed = substr($good, 0, -1) . chr((ord(substr($good, -1)) + 1) % 256); // One byte different, same size.
    $zipLog  = array(); // Archive downloads.

    $result = g2ml_updateStageRelease(_g2mlStgOffer('1.0.1', 73), $setup['live'], $setup['context'], _g2mlStgFetcher($setup['small'], $log), _g2mlStgFileFetcher(array($setup['urls']['zip'] => $changed), $zipLog)); // A changed archive.

    assert_same('archive-hash', $result['reason']); // Refused.
    assert_same(array(), _g2mlStgList($work['downloads']), 'the bad download was removed'); // Removed.
    assert_same(array(), _g2mlStgList($work['staging']), 'nothing was unpacked'); // Nothing.

    $result = g2ml_updateStageRelease(_g2mlStgOffer('1.0.1', 73), $setup['live'], $setup['context'], _g2mlStgFetcher($setup['small'], $log), _g2mlStgFileFetcher(array($setup['urls']['zip'] => $good . str_repeat('x', 5000)), $zipLog)); // Bigger than signed.

    assert_same('archive-too-large', $result['reason']); // Refused.
    assert_same(array(), _g2mlStgList($work['downloads']), 'the oversized download was removed'); // Removed.

    _g2mlStgRm($setup['live']); // Tidy.
    _g2mlStgRm($setup['work']); // Tidy.
});

test('#384 U6: a download cut short carries on from where it stopped', function (): void
{
    $setup  = _g2mlStgSetup(); // A good release.
    $size   = strlen($setup['files'][$setup['urls']['zip']]); // The archive's size.
    $chunk  = (int) ceil($size / 3); // Three requests' worth.
    $calls  = 0; // Calls made.
    $result = array('ok' => false, 'reason' => ''); // Not yet.
    $zipLog = array(); // Archive downloads.

    while ($calls < 6) // Never more than a few.
    {
        $log    = array(); // Small downloads.
        $result = g2ml_updateStageRelease(_g2mlStgOffer('1.0.1', 73), $setup['live'], $setup['context'], _g2mlStgFetcher($setup['small'], $log), _g2mlStgFileFetcher($setup['files'], $zipLog, $chunk)); // One request's worth.
        $calls++; // Counted.

        if ($result['reason'] !== 'download-incomplete') // Finished, or refused.
        {
            break; // Stop.
        }

        assert_true($result['data']['resumable'], 'it can carry on'); // Resumable.
        assert_same(min($size, $chunk * $calls), $result['data']['downloaded'], 'it kept what arrived'); // Kept.
    }

    assert_true($result['ok'], 'staged after carrying on: ' . $result['reason']); // Worked.
    assert_same(3, $calls, 'three requests'); // Three.
    assert_same(3, count($zipLog), 'one archive request per call'); // One each.

    _g2mlStgRm($setup['live']); // Tidy.
    _g2mlStgRm($setup['work']); // Tidy.
});

test('#384 U6: version.php that disagrees with the signed manifest is refused, and the new folder removed', function (): void
{
    $wrong = "<?php\ndefine('G2ML_VERSION', '1.0.1');\ndefine('G2ML_BUILD', 70);\n"; // Says build 70.
    $setup = _g2mlStgSetup('1.0.1', 73, array('_functions/version.php' => $wrong)); // Signed as build 73, with the file's real fingerprint.
    $log   = array(); // Small downloads.
    $zipLog = array(); // Archive downloads.

    $result = g2ml_updateStageRelease(_g2mlStgOffer('1.0.1', 73), $setup['live'], $setup['context'], _g2mlStgFetcher($setup['small'], $log), _g2mlStgFileFetcher($setup['files'], $zipLog)); // Try.

    assert_same('version-file-mismatch', $result['reason'], $result['message']); // Refused.
    assert_same(array(), _g2mlStgList(g2ml_updateWorkPaths($setup['live'])['staging']), 'the new folder was removed'); // Removed.

    _g2mlStgRm($setup['live']); // Tidy.
    _g2mlStgRm($setup['work']); // Tidy.
});

test('#384 U6: the self-test refuses a release with broken PHP, a missing required file or a step list that does not load', function (): void
{
    $cases = array(
        'broken PHP'        => array(array('Go2My.Link/public_html/broken.php' => "<?php\nif (\n"), 'broken.php'),
        'bad step list'     => array(array('_sql/steps.json' => "{\"manifestVersion\": 2, \"steps\": []}\n"), 'database steps'),
    ); // Name => [extra files, words expected in a problem].

    foreach ($cases as $name => $case) // Each case.
    {
        $setup  = _g2mlStgSetup('1.0.1', 73, $case[0]); // A release with the fault.
        $log    = array(); // Small downloads.
        $zipLog = array(); // Archive downloads.
        $result = g2ml_updateStageRelease(_g2mlStgOffer('1.0.1', 73), $setup['live'], $setup['context'], _g2mlStgFetcher($setup['small'], $log), _g2mlStgFileFetcher($setup['files'], $zipLog)); // Try.

        assert_same('self-test', $result['reason'], $name . ': ' . $result['message']); // Refused.
        assert_contains($case[1], implode(' | ', $result['data']['problems']), $name); // Named.
        assert_same(array(), _g2mlStgList(g2ml_updateWorkPaths($setup['live'])['staging']), $name . ': the new folder was removed'); // Removed.

        _g2mlStgRm($setup['live']); // Tidy.
        _g2mlStgRm($setup['work']); // Tidy.
    }

    // A release without a required file (built by hand: the self-test is called directly).
    $setup   = _g2mlStgSetup(); // A good release.
    $staging = g2ml_updateWorkPaths($setup['live'])['root'] . '-x'; // A folder of its own.
    $files   = $setup['release']['files']; // Its files.
    unset($files['Lnks.page/public_html/index.php']); // One required file missing.
    $zip     = $setup['work'] . '/short.zip'; // The archive.
    g2ml_releaseWriteZip($zip, $files, 1796000000); // Written.
    $manifest = _g2mlStgManifestArray(_g2mlStgFileList($files), $zip, '1.0.1', 73, $setup['key']['id'], hash('sha256', $files['_sql/steps.json']['content'])); // Its manifest.

    assert_true(g2ml_updateUnpackArchive($zip, $manifest, $staging)['ok'], 'unpacks'); // Unpacks.
    $test = g2ml_updateSelfTestStaged($staging, $manifest, array(), '', 'live'); // Test it.
    assert_false($test['ok']); // Refused.
    assert_contains('Lnks.page/public_html/index.php', implode(' | ', $test['data']['problems'])); // Named.

    file_put_contents($staging . '/assets/stray.txt', 'x'); // A file nobody put there on purpose.
    $test = g2ml_updateSelfTestStaged($staging, $manifest, array(), '', 'live'); // Test again.
    assert_contains('assets/stray.txt', implode(' | ', $test['data']['problems']), 'an unexpected file is found'); // Found.

    _g2mlStgRm($staging); // Tidy.
    _g2mlStgRm($setup['live']); // Tidy.
    _g2mlStgRm($setup['work']); // Tidy.
});

test('#384 U6: only one request stages at a time', function (): void
{
    $setup = _g2mlStgSetup(); // A good release.
    $work  = g2ml_updateWorkPaths($setup['live']); // The work folder.
    mkdir($work['root'], 0700); // Made.
    $held  = fopen($work['lock'], 'cb'); // Another request's lock.
    flock($held, LOCK_EX); // Held.

    $log    = array(); // Small downloads.
    $zipLog = array(); // Archive downloads.
    $result = g2ml_updateStageRelease(_g2mlStgOffer('1.0.1', 73), $setup['live'], $setup['context'], _g2mlStgFetcher($setup['small'], $log), _g2mlStgFileFetcher($setup['files'], $zipLog)); // Try.

    assert_same('busy', $result['reason']); // Refused.
    assert_same(array(), $log, 'nothing fetched'); // Nothing.

    flock($held, LOCK_UN); // Let go.
    fclose($held); // Closed.

    _g2mlStgRm($setup['live']); // Tidy.
    _g2mlStgRm($setup['work']); // Tidy.
});

test('#384 U6: a link anywhere in the live release folders, or as the work folder, stops the job', function (): void
{
    if (!function_exists('symlink')) // No links on this system.
    {
        echo 'SKIPPED (links): symlink() is not available here' . PHP_EOL; // Say so.
        return; // Stop.
    }

    $setup = _g2mlStgSetup(); // A good release.
    $away  = _g2mlStgTemp(); // Somewhere outside.
    symlink($away, $setup['live'] . '/Go2My.Link/public_html/linked'); // A link inside a release folder.

    $log    = array(); // Small downloads.
    $zipLog = array(); // Archive downloads.
    $result = g2ml_updateStageRelease(_g2mlStgOffer('1.0.1', 73), $setup['live'], $setup['context'], _g2mlStgFetcher($setup['small'], $log), _g2mlStgFileFetcher($setup['files'], $zipLog)); // Try.

    assert_same('carry-link', $result['reason']); // Refused.
    assert_same(array(), _g2mlStgList(g2ml_updateWorkPaths($setup['live'])['staging']), 'the new folder was removed'); // Removed.
    assert_same(array(), _g2mlStgList($away), 'nothing was written where the link points'); // Nothing.

    unlink($setup['live'] . '/Go2My.Link/public_html/linked'); // Remove the link.
    _g2mlStgRm($setup['live'] . '/_upgrade'); // Start the work folder again.
    symlink($away, $setup['live'] . '/_upgrade'); // The work folder is a link.

    $result = g2ml_updateStageRelease(_g2mlStgOffer('1.0.1', 73), $setup['live'], $setup['context'], _g2mlStgFetcher($setup['small'], $log), _g2mlStgFileFetcher($setup['files'], $zipLog)); // Try.

    assert_same('work-folder', $result['reason']); // Refused.
    assert_same(array(), _g2mlStgList($away), 'nothing was written through the link'); // Nothing.

    unlink($setup['live'] . '/_upgrade'); // Remove the link.
    _g2mlStgRm($away); // Tidy.
    _g2mlStgRm($setup['live']); // Tidy.
    _g2mlStgRm($setup['work']); // Tidy.
});

// ============================================================================
// Harmful archives, unpacked directly
// ============================================================================

/**
 * Write an archive with raw entries, make a manifest that lists $files and
 * carries the archive's real size and fingerprint (as a stolen key or a
 * packing mistake would), and try to unpack it.
 *
 * @return array{result: array, staging: string, folder: string}
 */
function _g2mlStgTryRaw(array $files, array $entries): array
{
    $folder  = _g2mlStgTemp(); // Its own folder.
    $zip     = $folder . '/hostile.zip'; // The archive.
    _g2mlStgRawZip($zip, $entries); // Written byte by byte.
    $steps   = hash('sha256', '{}'); // Not used by the unpacker.
    $manifest = _g2mlStgManifestArray(_g2mlStgFileList($files), $zip, '1.0.1', 73, str_repeat('0', 16), $steps); // Lists $files.
    $staging = $folder . '/staging'; // The new folder.

    return array('result' => g2ml_updateUnpackArchive($zip, $manifest, $staging), 'staging' => $staging, 'folder' => $folder); // Tried.
}

/** Two small files a hostile archive is measured against. */
function _g2mlStgTwoFiles(): array
{
    return array(
        'Go2My.Link/public_html/a.php' => array('mode' => '0644', 'content' => "<?php\n// a\n"),
        'Go2My.Link/public_html/b.php' => array('mode' => '0644', 'content' => "<?php\n// b\n"),
    ); // Sorted.
}

test('#384 U6: a good raw archive unpacks (the raw writer itself is sound)', function (): void
{
    $files = _g2mlStgTwoFiles(); // Two files.
    $try   = _g2mlStgTryRaw($files, _g2mlStgRawEntries($files)); // Unpack.

    assert_true($try['result']['ok'], $try['result']['reason'] . ' ' . $try['result']['message']); // Worked.
    assert_same("<?php\n// b\n", (string) file_get_contents($try['staging'] . '/Go2My.Link/public_html/b.php')); // Exact.

    _g2mlStgRm($try['folder']); // Tidy.
});

test('#384 U6: zip slip, absolute paths and protected or out-of-place names are refused before anything is written', function (): void
{
    $files = _g2mlStgTwoFiles(); // What the manifest lists.
    $names = array(
        '../evil.php',                               // Climbs out.
        'Go2My.Link/../../evil.php',                 // Climbs out from inside.
        '/tmp/g2ml-u6-evil.php',                     // Absolute.
        'Go2My.Link\\..\\..\\evil.php',               // Windows separators.
        '_auth_keys',                                // A protected folder's name as a file (at the top).
        'Go2My.Link/_auth_keys',                     // ...and lower down.
        'Go2My.Link/_Auth_Keys/k.php',               // Capitals do not help.
        'Go2My.Link/.installed/x',                   // A protected file's name used as a folder.
        'Go2My.Link/public_html/.htpasswd/x',        // ...another.
        'Go2My.Link/.auth/auth_creds.php',           // Credentials.
        'Go2My.Link/public_html/.htpasswd',          // A password file.
        'Go2My.Link/_upgrade/x.php',                 // The updater's folder.
        'evil/x.php',                                // Not a release folder.
        'index.php',                                 // A file at the top.
    ); // Each replaces b.php in the archive.

    foreach ($names as $name) // Each name.
    {
        $entries            = _g2mlStgRawEntries($files); // The good entries.
        $entries[1]['name'] = $name; // One replaced.
        $try                = _g2mlStgTryRaw($files, $entries); // Unpack.

        assert_false($try['result']['ok'], 'refused: ' . $name); // Refused.
        assert_same('zip-entry-path', $try['result']['reason'], $name); // For its name.
        assert_false(file_exists($try['staging']), $name . ': no folder was made'); // Nothing written.
        assert_false(file_exists($try['folder'] . '/evil.php') || file_exists(dirname($try['folder']) . '/evil.php') || file_exists('/tmp/g2ml-u6-evil.php'), $name . ': nothing outside'); // Nothing outside.

        _g2mlStgRm($try['folder']); // Tidy.
    }
});

test('#384 U6: a link, a folder entry, an extra entry, a repeated name or names differing only in capitals are refused', function (): void
{
    $files = _g2mlStgTwoFiles(); // What the manifest lists.
    $cases = array(); // Name => [entries, expected reason].

    $link = _g2mlStgRawEntries($files); // The good entries...
    $link[1]['mode'] = 0120777; // ...with b.php made a link.
    $link[1]['data'] = '../../../../etc/passwd'; // Pointing outside.
    $cases['a link'] = array($link, 'zip-entry-kind'); // Refused.

    $folderEntry = _g2mlStgRawEntries($files); // The good entries...
    $folderEntry[1]['mode'] = 040755; // ...with b.php marked as a folder.
    $cases['a folder entry'] = array($folderEntry, 'zip-entry-kind'); // Refused.

    $extra = _g2mlStgRawEntries($files); // The good entries...
    $extra[] = array('name' => 'Go2My.Link/public_html/c.php', 'data' => "<?php\n", 'mode' => 0100644, 'deflate' => false); // ...and one more.
    $cases['an unlisted extra entry'] = array($extra, 'zip-entry-count'); // Refused.

    $repeat = _g2mlStgRawEntries($files); // The good entries...
    $repeat[1] = $repeat[0]; // ...with a.php twice and no b.php.
    $cases['a repeated name'] = array($repeat, ''); // Refused (libzip or our own check).

    $case = _g2mlStgRawEntries($files); // The good entries...
    $case[1]['name'] = 'Go2My.Link/public_html/A.php'; // ...b.php renamed to differ from a.php only in capitals.
    $case[1]['data'] = $files['Go2My.Link/public_html/a.php']['content']; // Same content.
    $cases['a capital-letter clash'] = array($case, 'zip-entry-case-clash'); // Refused.

    $folderFiles = array(
        'Go2My.Link/Public_html/b.php' => $files['Go2My.Link/public_html/b.php'],
        'Go2My.Link/public_html/a.php' => $files['Go2My.Link/public_html/a.php'],
    ); // Two folders that differ only in capitals (sorted as the manifest needs).
    $folderTry = _g2mlStgTryRaw($folderFiles, _g2mlStgRawEntries($folderFiles)); // Unpack.
    assert_same('zip-entry-case-clash', $folderTry['result']['reason'], 'folders differing only in capitals'); // Refused.
    assert_false(file_exists($folderTry['staging']), 'folder clash: nothing left'); // Nothing.
    _g2mlStgRm($folderTry['folder']); // Tidy.

    $mode = _g2mlStgRawEntries($files); // The good entries...
    $mode[1]['mode'] = 0100755; // ...with b.php made a program, which the manifest does not say.
    $cases['other permissions'] = array($mode, 'zip-entry-mode'); // Refused.

    $dos = _g2mlStgRawEntries($files); // The good entries...
    $dos[1]['mode'] = 0; // ...with no Unix details.
    $cases['no Unix details'] = array($dos, 'zip-entry-kind'); // Refused.

    foreach ($cases as $name => $caseData) // Each case.
    {
        $try = _g2mlStgTryRaw($files, $caseData[0]); // Unpack.

        assert_false($try['result']['ok'], $name); // Refused.

        if ($caseData[1] !== '') // A particular reason is expected.
        {
            assert_same($caseData[1], $try['result']['reason'], $name . ': ' . $try['result']['message']); // That one.
        }

        assert_false(file_exists($try['staging']), $name . ': no folder was left'); // Nothing left.

        _g2mlStgRm($try['folder']); // Tidy.
    }
});

test('#384 U6: a file that unpacks bigger than it claims (a zip bomb) is stopped and nothing is left', function (): void
{
    $files = array('Go2My.Link/public_html/a.php' => array('mode' => '0644', 'content' => str_repeat('0', 100))); // Signed as 100 bytes.
    $bomb  = array(array('name' => 'Go2My.Link/public_html/a.php', 'data' => str_repeat('0', 8 * 1048576), 'mode' => 0100644, 'deflate' => true, 'size' => 100)); // Claims 100, holds 8 MB.
    $try   = _g2mlStgTryRaw($files, $bomb); // Unpack.

    assert_false($try['result']['ok'], 'refused'); // Refused.
    assert_false(file_exists($try['staging']), 'nothing left'); // Removed.

    _g2mlStgRm($try['folder']); // Tidy.

    $many = array(); // An archive with far more entries than files.

    for ($index = 0; $index < 300; $index++) // 300 entries.
    {
        $many[] = array('name' => 'Go2My.Link/public_html/f' . $index . '.php', 'data' => 'x', 'mode' => 0100644, 'deflate' => false); // One entry.
    }

    $try = _g2mlStgTryRaw($files, $many); // Unpack.
    assert_same('zip-entry-count', $try['result']['reason'], 'refused before reading any entry'); // Refused.
    assert_false(file_exists($try['staging']), 'nothing left'); // Nothing.

    _g2mlStgRm($try['folder']); // Tidy.
});

test('#384 U6: the unpacker never reuses a folder, never writes through a link, and re-checks the archive', function (): void
{
    $files  = _g2mlStgTwoFiles(); // Two files.
    $folder = _g2mlStgTemp(); // Its own folder.
    $zip    = $folder . '/good.zip'; // The archive.
    _g2mlStgRawZip($zip, _g2mlStgRawEntries($files)); // Written.
    $manifest = _g2mlStgManifestArray(_g2mlStgFileList($files), $zip, '1.0.1', 73, str_repeat('0', 16), str_repeat('0', 64)); // Its manifest.

    mkdir($folder . '/exists', 0700); // A folder already there.
    assert_same('staging-exists', g2ml_updateUnpackArchive($zip, $manifest, $folder . '/exists')['reason'], 'an existing folder'); // Refused.

    if (function_exists('symlink')) // Links can be made here.
    {
        $away = _g2mlStgTemp(); // Somewhere else.
        symlink($away, $folder . '/link'); // A link where the folder would go.
        assert_same('staging-exists', g2ml_updateUnpackArchive($zip, $manifest, $folder . '/link')['reason'], 'a link in its place'); // Refused.
        assert_same('staging-parent', g2ml_updateUnpackArchive($zip, $manifest, $folder . '/link/new')['reason'], 'a link as its parent'); // Refused.
        assert_same(array(), _g2mlStgList($away), 'nothing written through the links'); // Nothing.
        _g2mlStgRm($away); // Tidy.
    }

    $other = $manifest; // A manifest...
    $other['archive']['sha256'] = str_repeat('0', 64); // ...naming another archive.
    assert_same('archive-hash', g2ml_updateUnpackArchive($zip, $other, $folder . '/new')['reason'], 'another fingerprint'); // Refused.

    $other = $manifest; // A manifest...
    $other['archive']['size'] = $manifest['archive']['size'] + 1; // ...naming another size.
    assert_same('archive-size', g2ml_updateUnpackArchive($zip, $other, $folder . '/new')['reason'], 'another size'); // Refused.

    $other = $manifest; // A manifest...
    $other['files'][1]['sha256'] = str_repeat('0', 64); // ...with b.php's fingerprint wrong.
    $result = g2ml_updateUnpackArchive($zip, $other, $folder . '/new'); // Try.
    assert_same('unpack-file', $result['reason'], 'a file that does not match its fingerprint'); // Refused.
    assert_false(file_exists($folder . '/new'), 'nothing left'); // Removed.

    _g2mlStgRm($folder); // Tidy.
});

// ============================================================================
// Carrying server files over
// ============================================================================

test('#384 U6: a carried file never overwrites anything in the new copy', function (): void
{
    $live    = _g2mlStgLiveCopy(); // A live copy.
    $staging = _g2mlStgTemp(); // A new copy.
    _g2mlStgPut($staging, 'Go2My.Link/public_html/.htpasswd', 'already here'); // Something in the way.
    $before  = _g2mlStgSnapshot($live); // The live copy before.

    $result = g2ml_updateCarryProtected($live, $staging); // Try.

    assert_same('carry-collision', $result['reason']); // Refused.
    assert_same('already here', (string) file_get_contents($staging . '/Go2My.Link/public_html/.htpasswd'), 'not overwritten'); // Kept.
    assert_same($before, _g2mlStgSnapshot($live), 'the live copy did not change'); // Untouched.

    _g2mlStgRm($live); // Tidy.
    _g2mlStgRm($staging); // Tidy.
});

test('#384 U6: the credentials name is matched exactly, so xauth_creds.php is not taken for it', function (): void
{
    assert_true(g2ml_updateIsProtectedPath('auth_creds.php'), 'at the top'); // Protected.
    assert_true(g2ml_updateIsProtectedPath('Go2My.Link/.auth/auth_creds.php'), 'in a folder'); // Protected.
    assert_true(g2ml_updateIsProtectedPath('Go2My.Link/x/auth_creds.php'), 'in any folder'); // Protected.
    assert_false(g2ml_updateIsProtectedPath('Go2My.Link/x/xauth_creds.php'), 'another name ending the same way'); // Not protected.
    assert_false(g2ml_updateIsCarriedPath('Go2My.Link/x/xauth_creds.php'), 'so it is not carried'); // Not carried.
    assert_same('', g2ml_updateCheckEntryName('Go2My.Link/x/xauth_creds.php'), 'and a release may hold it'); // Allowed.
});

test('#384 U6: a PHP script among the server files in a public web folder is never carried, and is named', function (): void
{
    foreach (array('Go2My.Link/public_html/a.php', 'Go2My.Link/public_html/.well-known/x/b.PHP5', 'G2My.Link/public_html/c.phtml', 'Lnks.page/Public_HTML/d.phar', 'Go2My.Link/_admin/public_html/e.pht', 'Go2My.Link/public_html/.well-known/.htaccess', 'G2My.Link/public_html/.well-known/x/.user.ini') as $path) // Scripts, and rule files that could make other files run as scripts (U7), in a web root.
    {
        assert_true(g2ml_updateIsRefusedCarryPath($path), $path); // Refused.
    }

    foreach (array('Go2My.Link/.auth/auth_creds.php', 'Go2My.Link/public_html/a.txt', 'Go2My.Link/public_html.php', 'Go2My.Link/public_html/.htpasswd') as $path) // Not scripts in a web root.
    {
        assert_false(g2ml_updateIsRefusedCarryPath($path), $path); // Carried as usual.
    }

    $setup = _g2mlStgSetup(); // A good release.
    _g2mlStgPut($setup['live'], 'Go2My.Link/public_html/.well-known/acme-challenge/shell.php', "<?php\n// Planted.\n"); // Inside a carried folder.
    _g2mlStgPut($setup['live'], 'Go2My.Link/public_html/.well-known/x.PHTML', "<?php\n// Planted.\n"); // A carried file of its own.
    _g2mlStgPut($setup['live'], 'Go2My.Link/.auth/helper.php', "<?php\n// The server's own, outside the web root.\n", 0600); // Carried.

    $log    = array(); // Small downloads.
    $zipLog = array(); // Archive downloads.
    $result = g2ml_updateStageRelease(_g2mlStgOffer('1.0.1', 73), $setup['live'], $setup['context'], _g2mlStgFetcher($setup['small'], $log), _g2mlStgFileFetcher($setup['files'], $zipLog)); // Stage it.

    assert_true($result['ok'], 'staged: ' . $result['reason'] . ' ' . $result['message']); // Worked.

    $refused = $result['data']['refusedPhp']; // Named.
    sort($refused); // A fixed order.
    assert_same(array('Go2My.Link/public_html/.well-known/acme-challenge/shell.php', 'Go2My.Link/public_html/.well-known/x.PHTML'), $refused, 'both scripts are named'); // Named.
    assert_contains('NOT copied', $result['message'], 'the message says so'); // Said.

    $staging = $result['data']['staging']; // The new copy.
    assert_false(file_exists($staging . '/Go2My.Link/public_html/.well-known/acme-challenge/shell.php'), 'the planted script is not in the new copy'); // Not copied.
    assert_false(file_exists($staging . '/Go2My.Link/public_html/.well-known/x.PHTML'), 'nor the other'); // Not copied.
    assert_true(is_file($staging . '/Go2My.Link/public_html/.well-known/acme-challenge/token123'), 'the certificate check beside it is'); // Copied.
    assert_true(is_file($staging . '/Go2My.Link/.auth/helper.php'), 'a PHP file outside a web root is carried'); // Copied.

    $record = json_decode((string) file_get_contents(g2ml_updateWorkPaths($setup['live'])['record']), true); // The record.
    $named  = $record['refusedPhp']; // Named there too.
    sort($named); // A fixed order.
    assert_same($refused, $named, 'staged.json names them too'); // Recorded.

    _g2mlStgRm($setup['live']); // Tidy.
    _g2mlStgRm($setup['work']); // Tidy.
});

test('#384 U6: carried files have size limits: a big log is left behind, anything else too big refuses', function (): void
{
    $live = _g2mlStgLiveCopy(); // error_log is 13 bytes; the .mmdb file is 1,000 bytes.

    $plan = g2ml_updatePlanCarry($live); // The usual limits.
    assert_true($plan['ok']); // Fine.
    assert_same(array(), $plan['data']['notCarried'], 'nothing left behind'); // All carried.
    assert_true($plan['data']['bytes'] > 1000, 'the bytes are added up'); // Counted.

    $plan = g2ml_updatePlanCarry($live, array('log' => 5)); // A tiny log limit.
    assert_true($plan['ok']); // Still fine.
    assert_same(array('Go2My.Link/public_html/error_log'), $plan['data']['notCarried'], 'the big log is left behind'); // Left.

    $plan = g2ml_updatePlanCarry($live, array('file' => 999)); // Smaller than the .mmdb file.
    assert_same('carry-too-large', $plan['reason'], 'a too-big server file refuses'); // Refused.

    $plan = g2ml_updatePlanCarry($live, array('total' => 1000)); // Smaller than all of them together.
    assert_same('carry-too-large', $plan['reason'], 'too much in all refuses'); // Refused.

    $staging = _g2mlStgTemp(); // A new copy.
    $carry   = g2ml_updateCarryProtected($live, $staging, array('log' => 5)); // Copy with the tiny log limit.
    assert_true($carry['ok']); // Worked.
    assert_false(file_exists($staging . '/Go2My.Link/public_html/error_log'), 'the big log was not copied'); // Not copied.
    assert_true(is_file($staging . '/_libraries/maxminddb/GeoLite2-Country.mmdb'), 'the rest was'); // Copied.

    _g2mlStgRm($staging); // Tidy.
    _g2mlStgRm($live); // Tidy.

    // The whole job, with the real limits: a 6 MiB log is left behind ...
    $setup = _g2mlStgSetup(); // A good release.
    _g2mlStgPut($setup['live'], 'Go2My.Link/public_html/error_log', str_repeat("an error\n", 700000)); // About 6 MiB.

    $log    = array(); // Small downloads.
    $zipLog = array(); // Archive downloads.
    $result = g2ml_updateStageRelease(_g2mlStgOffer('1.0.1', 73), $setup['live'], $setup['context'], _g2mlStgFetcher($setup['small'], $log), _g2mlStgFileFetcher($setup['files'], $zipLog)); // Stage it.

    assert_true($result['ok'], 'staged: ' . $result['reason'] . ' ' . $result['message']); // Worked.
    assert_same(array('Go2My.Link/public_html/error_log'), $result['data']['notCarried'], 'the big log is named'); // Named.
    assert_false(file_exists($result['data']['staging'] . '/Go2My.Link/public_html/error_log'), 'and not copied'); // Not copied.

    // ... and a server file over 128 MiB refuses before anything is downloaded.
    $big = fopen($setup['live'] . '/_libraries/maxminddb/Huge.mmdb', 'xb'); // A new file.
    ftruncate($big, G2ML_UPDATE_CARRY_FILE_BYTES + 1); // One byte over the limit (a sparse file, so no real disk is used).
    fclose($big); // Closed.

    $offer  = _g2mlStgAddRelease($setup, '1.0.2', 74); // A newer release, so the ready copy is not simply reused.
    $zipLog = array(); // Archive downloads.
    $result = g2ml_updateStageRelease($offer, $setup['live'], $setup['context'], _g2mlStgFetcher($setup['small'], $log), _g2mlStgFileFetcher($setup['files'], $zipLog)); // Try.

    assert_same('carry-too-large', $result['reason'], $result['message']); // Refused.
    assert_same(array(), $zipLog, 'nothing was downloaded'); // Not fetched.

    _g2mlStgRm($setup['live']); // Tidy.
    _g2mlStgRm($setup['work']); // Tidy.
});

// ============================================================================
// Half-made copies, reuse, and how many copies are kept
// ============================================================================

/**
 * Build another release with the same key and add its addresses to a setup.
 *
 * @return array  The offer for it.
 */
function _g2mlStgAddRelease(array &$setup, string $version, int $build): array
{
    $release = _g2mlStgRelease($setup['work'], $version, $build, $setup['key']); // Built.
    $urls    = _g2mlStgUrls($version, $build); // Its addresses.

    $setup['small'][$urls['manifest']] = $release['bytes']; // The manifest.
    $setup['small'][$urls['sig']]      = $release['sig']; // Its signature.
    $setup['files'][$urls['zip']]      = (string) file_get_contents($release['zip']); // The archive.

    return _g2mlStgOffer($version, $build); // The offer.
}

/** One staging run with a setup's answers; the archive requests are added to $zipLog. */
function _g2mlStgRun(array $setup, array $offer, array &$zipLog): array
{
    $log = array(); // Small downloads.

    return g2ml_updateStageRelease($offer, $setup['live'], $setup['context'], _g2mlStgFetcher($setup['small'], $log), _g2mlStgFileFetcher($setup['files'], $zipLog)); // The answer.
}

test('#384 U6: a run that stops part-way leaves only a .partial folder, which the next run removes', function (): void
{
    $setup = _g2mlStgSetup('1.0.1', 73, array('Go2My.Link/public_html/broken.php' => "<?php\nif (\n")); // Fails its self-test after unpacking.
    $work  = g2ml_updateWorkPaths($setup['live']); // The work folder.

    $zipLog = array(); // Archive downloads.
    $result = _g2mlStgRun($setup, _g2mlStgOffer('1.0.1', 73), $zipLog); // Refused part-way.

    assert_same('self-test', $result['reason']); // Refused after unpacking.
    assert_same(array(), _g2mlStgList($work['staging']), 'nothing is left: no finished name and no .partial'); // Nothing.
    assert_false(file_exists($work['record']), 'no record names a copy'); // No record.

    // A run that died outright (a timeout, say) after unpacking leaves its
    // .partial folder; staged.json never named it.
    $setup2 = _g2mlStgSetup(); // A good release.
    $work2  = g2ml_updateWorkPaths($setup2['live']); // Its work folder.
    _g2mlStgPut($work2['staging'], '1.0.1-build73-0badf00d.partial/_functions/version.php', "<?php\n"); // Left by the run that died.
    _g2mlStgPut($work2['staging'], 'notes/kept.txt', 'not ours'); // A folder this code never names.
    _g2mlStgPut($work2['downloads'], 'go2mylink-1.0.0-build70.zip.part', 'half'); // An unfinished download of another release.
    _g2mlStgPut($work2['downloads'], 'other.txt', 'not ours'); // Not a name this code gives.

    $zipLog = array(); // Archive downloads.
    $result = _g2mlStgRun($setup2, _g2mlStgOffer('1.0.1', 73), $zipLog); // The next run.

    assert_true($result['ok'], 'staged: ' . $result['reason'] . ' ' . $result['message']); // Worked.
    $names = _g2mlStgList($work2['staging']); // What is left.
    sort($names); // A fixed order.
    assert_same(array(basename($result['data']['staging']), 'notes'), $names, 'the .partial folder is gone; the folder nobody named is left alone'); // Tidied.
    assert_same(array('other.txt'), _g2mlStgList($work2['downloads']), 'the stale download is gone; the other file is left alone'); // Tidied.

    _g2mlStgRm($setup['live']); // Tidy.
    _g2mlStgRm($setup['work']); // Tidy.
    _g2mlStgRm($setup2['live']); // Tidy.
    _g2mlStgRm($setup2['work']); // Tidy.
});

test('#384 U6: a ready copy of the same release is used again while it still passes its self-test', function (): void
{
    $setup = _g2mlStgSetup(); // A good release.
    $work  = g2ml_updateWorkPaths($setup['live']); // The work folder.

    $zipLog = array(); // Archive downloads.
    $first  = _g2mlStgRun($setup, _g2mlStgOffer('1.0.1', 73), $zipLog); // Made.
    $second = _g2mlStgRun($setup, _g2mlStgOffer('1.0.1', 73), $zipLog); // Asked again.

    assert_true($second['ok'], 'reused: ' . $second['reason'] . ' ' . $second['message']); // Worked.
    assert_true($second['data']['reused'], 'used again'); // Reused.
    assert_same($first['data']['staging'], $second['data']['staging'], 'the same folder'); // Same.
    assert_same(1, count($zipLog), 'the archive was downloaded once only'); // Once.
    assert_same($first['data']['carried'], $second['data']['carried'], 'the same carried files'); // Same.
    assert_same(array(basename($first['data']['staging'])), _g2mlStgList($work['staging']), 'no second copy'); // One copy.

    // A copy that has changed since is not used: a new one is made, and the broken one removed.
    file_put_contents($first['data']['staging'] . '/assets/readme.txt', 'changed'); // Damaged.
    $third = _g2mlStgRun($setup, _g2mlStgOffer('1.0.1', 73), $zipLog); // Asked again.

    assert_true($third['ok'], 'made again: ' . $third['reason'] . ' ' . $third['message']); // Worked.
    assert_false($third['data']['reused'], 'made fresh'); // Not reused.
    assert_same(2, count($zipLog), 'the archive was downloaded again'); // Twice.
    assert_same(array(basename($third['data']['staging'])), _g2mlStgList($work['staging']), 'the broken copy is removed'); // Only the new one.

    _g2mlStgRm($setup['live']); // Tidy.
    _g2mlStgRm($setup['work']); // Tidy.

    // A test copy is reused too (its hidden-pass code is read back from the copy).
    $alpha  = _g2mlStgSetup('1.0.1-alpha.1', 73, array(), array('currentVersion' => '1.0.0-alpha.1', 'copyChannel' => 'alpha')); // An alpha copy.
    $zipLog = array(); // Archive downloads.
    $first  = _g2mlStgRun($alpha, _g2mlStgOffer('1.0.1-alpha.1', 73), $zipLog); // Made.
    $second = _g2mlStgRun($alpha, _g2mlStgOffer('1.0.1-alpha.1', 73), $zipLog); // Asked again.

    assert_true($first['ok'] && $second['ok'], 'both worked: ' . $second['reason'] . ' ' . $second['message']); // Worked.
    assert_true($second['data']['reused'], 'the alpha copy is used again'); // Reused.
    assert_same(1, count($zipLog), 'downloaded once'); // Once.

    _g2mlStgRm($alpha['live']); // Tidy.
    _g2mlStgRm($alpha['work']); // Tidy.
});

test('#384 U6: at most the two newest copies are kept; a folder this code never listed is left alone', function (): void
{
    $setup  = _g2mlStgSetup(); // Release 1.0.1 build 73.
    $work   = g2ml_updateWorkPaths($setup['live']); // The work folder.
    $second = _g2mlStgAddRelease($setup, '1.0.2', 74); // Another.
    $third  = _g2mlStgAddRelease($setup, '1.0.3', 75); // And another.
    _g2mlStgPut($work['staging'], '1.0.0-build70-0badf00d/assets/readme.txt', 'made by hand'); // Looks like ours, but no record lists it.

    $zipLog = array(); // Archive downloads.
    $a = _g2mlStgRun($setup, _g2mlStgOffer('1.0.1', 73), $zipLog); // The first.
    $b = _g2mlStgRun($setup, $second, $zipLog); // The second.

    assert_true($a['ok'] && $b['ok'], 'both staged: ' . $b['reason'] . ' ' . $b['message']); // Worked.
    $record = json_decode((string) file_get_contents($work['record']), true); // The record.
    assert_same(array(basename($b['data']['staging']), basename($a['data']['staging'])), $record['kept'], 'two kept, newest first'); // Two.
    assert_true(is_dir($a['data']['staging']), 'the one before is still there'); // Kept.

    $c = _g2mlStgRun($setup, $third, $zipLog); // The third.

    assert_true($c['ok'], 'staged: ' . $c['reason'] . ' ' . $c['message']); // Worked.
    $names = _g2mlStgList($work['staging']); // What is left.
    sort($names); // A fixed order.
    $expected = array(basename($c['data']['staging']), basename($b['data']['staging']), '1.0.0-build70-0badf00d'); // The two newest, and the unlisted one.
    sort($expected); // The same order.
    assert_same($expected, $names, 'the oldest listed copy is removed; the unlisted one is left alone'); // Tidied.

    _g2mlStgRm($setup['live']); // Tidy.
    _g2mlStgRm($setup['work']); // Tidy.
});

test('#384 U6: the disk check adds in the carried files, and refuses a big release when space cannot be measured', function (): void
{
    $room = g2ml_updateCheckDiskRoom(1000000, 100, 1000, 500); // Plenty.
    assert_true($room['ok']); // Fine.
    assert_same(max(300, 200 + 1000) + 500, $room['data']['needed'], 'the carried files are added in'); // The estimate.

    $room = g2ml_updateCheckDiskRoom(1699, 100, 1000, 500); // One byte short.
    assert_same('disk-space', $room['reason']); // Refused.

    $room = g2ml_updateCheckDiskRoom(false, 100, G2ML_UPDATE_UNMEASURED_MAX_BYTES, 500); // Not measured, at the limit.
    assert_true($room['ok'], 'a release at the limit goes ahead when space cannot be measured'); // Fine.

    $room = g2ml_updateCheckDiskRoom(false, 100, G2ML_UPDATE_UNMEASURED_MAX_BYTES + 1, 500); // Not measured, over the limit.
    assert_same('disk-space-unknown', $room['reason'], 'a bigger one is refused'); // Refused.
    assert_same(67108864, G2ML_UPDATE_UNMEASURED_MAX_BYTES, 'the limit is 64 MiB'); // The stated number.
});

// ============================================================================
// The hidden pass (the PHP version of scripts/test-copy-pass.sh)
// ============================================================================

/** A copy of web/ holding only the four .htaccess files from the repository. */
function _g2mlStgPassWeb(): string
{
    $web = _g2mlStgTemp(); // Its own folder.

    foreach (g2ml_updatePassRoots() as $root) // Each web root.
    {
        _g2mlStgPut($web, $root . '/.htaccess', (string) file_get_contents(dirname(__DIR__, 2) . '/web/' . $root . '/.htaccess')); // The real rules.
    }

    return $web; // The copy.
}

test('#384 U6: the PHP hidden-pass writer gives exactly what scripts/test-copy-pass.sh gives', function (): void
{
    if (!function_exists('shell_exec') || trim((string) shell_exec('command -v sh')) === '') // No shell here.
    {
        echo 'SKIPPED (hidden-pass parity): shell_exec or sh is not available here' . PHP_EOL; // Say so.
        return; // Stop.
    }

    foreach (array('alpha', 'beta', 'rc') as $channel) // Each test copy.
    {
        $shellWeb = _g2mlStgPassWeb(); // For the shell script.
        $phpWeb   = _g2mlStgPassWeb(); // For the PHP version.
        $passOut  = _g2mlStgTemp(); // Where the codes go.

        $command = 'sh ' . escapeshellarg(dirname(__DIR__, 2) . '/scripts/test-copy-pass.sh') . ' ' . escapeshellarg($channel) . ' ' . escapeshellarg($shellWeb) . ' ' . escapeshellarg($passOut . '/shell') . ' 2>&1'; // The script.
        shell_exec($command); // Run it.

        $code = trim((string) @file_get_contents($passOut . '/shell')); // The code it made.
        assert_same(1, preg_match('/^[0-9a-f]{64}$/D', $code), $channel . ': the shell script made a code'); // Made.

        $result = g2ml_updateWriteTestCopyPass($channel, $phpWeb, $passOut . '/php', $code); // The same code, in PHP.
        assert_true($result['ok'], $channel . ': ' . $result['message']); // Worked.

        foreach (g2ml_updatePassRoots() as $root) // Each web root.
        {
            assert_same((string) file_get_contents($shellWeb . '/' . $root . '/.htaccess'), (string) file_get_contents($phpWeb . '/' . $root . '/.htaccess'), $channel . ': ' . $root . ' is the same byte for byte'); // Identical.
            assert_same('644', decoct(fileperms($phpWeb . '/' . $root . '/.htaccess') & 0777), $channel . ': ' . $root . ' permissions'); // Same permissions.
        }

        assert_same((string) file_get_contents($passOut . '/shell'), (string) file_get_contents($passOut . '/php'), $channel . ': the pass files are the same'); // Identical.

        _g2mlStgRm($shellWeb); // Tidy.
        _g2mlStgRm($phpWeb); // Tidy.
        _g2mlStgRm($passOut); // Tidy.
    }

    // Lines the way awk reads them: a last line without a line break gets one.
    $shellWeb = _g2mlStgTemp(); // Tiny files this time.
    $phpWeb   = _g2mlStgTemp(); // And again.
    $passOut  = _g2mlStgTemp(); // The codes.

    foreach (g2ml_updatePassRoots() as $root) // Each web root.
    {
        _g2mlStgPut($shellWeb, $root . '/.htaccess', "A\n" . G2ML_UPDATE_PASS_MARKER . "\nB"); // No line break at the end.
        _g2mlStgPut($phpWeb, $root . '/.htaccess', "A\n" . G2ML_UPDATE_PASS_MARKER . "\nB"); // The same.
    }

    shell_exec('sh ' . escapeshellarg(dirname(__DIR__, 2) . '/scripts/test-copy-pass.sh') . ' alpha ' . escapeshellarg($shellWeb) . ' ' . escapeshellarg($passOut . '/shell') . ' 2>&1'); // The script.
    $code = trim((string) @file_get_contents($passOut . '/shell')); // Its code.
    g2ml_updateWriteTestCopyPass('alpha', $phpWeb, $passOut . '/php', $code); // PHP.

    assert_same((string) file_get_contents($shellWeb . '/Lnks.page/public_html/.htaccess'), (string) file_get_contents($phpWeb . '/Lnks.page/public_html/.htaccess'), 'the same with no final line break'); // Identical.

    _g2mlStgRm($shellWeb); // Tidy.
    _g2mlStgRm($phpWeb); // Tidy.
    _g2mlStgRm($passOut); // Tidy.
});

test('#384 U6: the hidden-pass writer changes nothing for live and refuses anything odd', function (): void
{
    $web    = _g2mlStgPassWeb(); // A copy.
    $before = _g2mlStgSnapshot($web); // Before.

    $live = g2ml_updateWriteTestCopyPass('live', $web, $web . '/pass'); // The live copy.
    assert_true($live['ok']); // Fine.
    assert_false($live['data']['written'], 'nothing written'); // Nothing.
    assert_same($before, _g2mlStgSnapshot($web), 'nothing changed'); // Untouched.

    assert_same('pass-channel', g2ml_updateWriteTestCopyPass('unknown', $web, $web . '/pass')['reason'], 'an unknown copy'); // Refused.
    assert_same('pass-code', g2ml_updateWriteTestCopyPass('alpha', $web, $web . '/pass', 'XYZ')['reason'], 'a bad code'); // Refused.

    $twice = _g2mlStgPassWeb(); // A copy...
    file_put_contents($twice . '/G2My.Link/public_html/.htaccess', G2ML_UPDATE_PASS_MARKER . "\n" . G2ML_UPDATE_PASS_MARKER . "\n"); // ...with the marker twice.
    assert_same('pass-marker', g2ml_updateWriteTestCopyPass('beta', $twice, $twice . '/pass')['reason'], 'the marker twice'); // Refused.

    $windows = _g2mlStgPassWeb(); // A copy...
    file_put_contents($windows . '/G2My.Link/public_html/.htaccess', "A\r\n" . G2ML_UPDATE_PASS_MARKER . "\r\n"); // ...with Windows line endings (grep -x would not see the marker either).
    assert_same('pass-marker', g2ml_updateWriteTestCopyPass('beta', $windows, $windows . '/pass')['reason'], 'a marker with a Windows line ending'); // Refused.

    $missing = _g2mlStgPassWeb(); // A copy...
    unlink($missing . '/Lnks.page/public_html/.htaccess'); // ...without one .htaccess.
    assert_same('pass-htaccess', g2ml_updateWriteTestCopyPass('rc', $missing, $missing . '/pass')['reason'], 'a missing .htaccess'); // Refused.

    $taken = _g2mlStgPassWeb(); // A copy...
    file_put_contents($taken . '/pass', 'old'); // ...whose pass file already exists.
    assert_same('pass-file', g2ml_updateWriteTestCopyPass('alpha', $taken, $taken . '/pass')['reason'], 'an existing pass file is never overwritten'); // Refused.
    assert_same('old', (string) file_get_contents($taken . '/pass'), 'kept'); // Kept.

    foreach (array($web, $twice, $windows, $missing, $taken) as $folder) // Each copy.
    {
        _g2mlStgRm($folder); // Tidy.
    }
});

// ============================================================================
// The real release, end to end (without the network)
// ============================================================================

test('#384 U6: a release built from this repository unpacks, carries over and passes its self-test', function (): void
{
    $root = dirname(__DIR__, 2); // The repository.

    if (!function_exists('proc_open') || g2ml_releaseGit($root, array('rev-parse', 'HEAD')) === null) // No Git here.
    {
        echo 'SKIPPED (real release): Git or proc_open is not available here' . PHP_EOL; // Say so.
        return; // Stop.
    }

    $out   = _g2mlStgTemp(); // Where the release is built.
    $build = g2ml_releaseBuild(array('repo' => $root, 'commit' => 'HEAD', 'out' => $out . '/release', 'keyIds' => array(str_repeat('ab', 8)), 'minFrom' => '1.0.0-alpha.1', 'created' => '2026-12-15T00:00:00Z')); // The real build of HEAD.

    assert_true($build['ok'], 'built: ' . $build['message']); // Built.

    $parsed = g2ml_updateParseManifest((string) file_get_contents($build['data']['manifest'])); // Its manifest.
    assert_true($parsed['ok'], $parsed['message']); // Valid.
    $manifest = $parsed['data']['manifest']; // The fields.

    $live    = _g2mlStgLiveCopy(); // A live copy with server files.
    $staging = $out . '/staging'; // The new copy.
    $unpack  = g2ml_updateUnpackArchive($build['data']['archive'], $manifest, $staging); // Unpack.

    assert_true($unpack['ok'], 'unpacked: ' . $unpack['message']); // Unpacked.
    assert_same(count($manifest['files']), $unpack['data']['files']); // Every file.
    assert_true(g2ml_updateCheckStagedVersion($staging, $manifest)['ok'], 'version.php matches'); // Matches.

    $carry = g2ml_updateCarryProtected($live, $staging); // Server files.
    assert_true($carry['ok'], 'carried: ' . $carry['message']); // Carried.

    $pass = g2ml_updateWriteTestCopyPass('beta', $staging, $staging . '/.g2ml-static-pass'); // As a beta copy.
    assert_true($pass['ok'], 'hidden pass: ' . $pass['message']); // Written.

    file_put_contents($staging . '/release-manifest.json', (string) file_get_contents($build['data']['manifest'])); // As the job keeps it.
    file_put_contents($staging . '/release-manifest.json.sig', "unused\n"); // As the job keeps it.

    $test = g2ml_updateSelfTestStaged($staging, $manifest, $carry['data']['carried'], $pass['data']['code'], 'beta'); // The self-test.
    assert_true($test['ok'], 'self-test: ' . $test['message']); // Passed.
    assert_true($test['data']['phpFiles'] > 200, 'every PHP file was read (' . $test['data']['phpFiles'] . ')'); // Many.

    _g2mlStgRm($live); // Tidy.
    _g2mlStgRm($out); // Tidy.
});
