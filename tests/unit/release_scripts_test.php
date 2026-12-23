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
 * 🧪 Check — building, signing and key-making for releases, and the shared
 *    protected-path list (#384, piece U3)
 * ============================================================================
 *
 * Builds releases from a throwaway Git repository (and once from this one),
 * signs them with keys made here and thrown away, and checks that the site's
 * own verify code accepts them. No real key is used, made or printed.
 *
 * Tests that need zip, sodium, git or bash say SKIPPED when it is missing.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #384 (piece U3)
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/scripts/release-lib.php'; // The functions under test.

/** Whether the tools are there; says what is skipped when not. */
function _g2mlRelCan(string $what): bool
{
    if (!class_exists('ZipArchive') || !function_exists('sodium_crypto_sign_keypair') || g2ml_releaseGit(dirname(__DIR__, 2), ['rev-parse', 'HEAD']) === null) // Something missing.
    {
        echo 'SKIPPED (' . $what . '): zip, sodium or git is not available here' . PHP_EOL; // Say so.
        return false; // Skip.
    }

    return true; // Run it.
}

/** A new empty temporary folder. */
function _g2mlRelTemp(): string
{
    $folder = sys_get_temp_dir() . '/g2ml-release-' . bin2hex(random_bytes(8)); // A fresh name.
    mkdir($folder, 0700); // Private.

    return (string) realpath($folder); // Its real path.
}

/** Remove a temporary folder made by _g2mlRelTemp(). */
function _g2mlRelRemove(string $folder): void
{
    foreach (scandir($folder) as $name) // Each entry.
    {
        if ($name === '.' || $name === '..') // Itself and its parent.
        {
            continue; // Skip.
        }

        $path = $folder . '/' . $name; // The entry.

        if (is_dir($path) && !is_link($path)) // A folder.
        {
            _g2mlRelRemove($path); // Empty it first.
        }
        else
        {
            unlink($path); // Remove the file or link.
        }
    }

    rmdir($folder); // Then the folder.
}

/**
 * A throwaway repository holding a small web/ folder, and protected files that
 * must be left out.
 */
function _g2mlRelRepo(int $build = 7, array $extra = []): string
{
    $repo  = _g2mlRelTemp(); // Its folder.
    $files = [ // A tiny release, plus things to leave out.
        'web/_functions/version.php'          => "<?php\nif (!defined('G2ML_VERSION'))\n{\n    define('G2ML_VERSION', '1.1.0'); // v.\n}\nif (!defined('G2ML_BUILD'))\n{\n    define('G2ML_BUILD', " . $build . "); // b.\n}\n",
        'web/_sql/steps.json'                 => "{}\n", // Step list.
        'web/Go2My.Link/public_html/.htaccess' => "# rules\n", // A dot file that belongs.
        'web/_auth_keys/auth_creds.example.php' => "<?php\n", // Protected folder.
        'web/_uploads/.gitkeep'               => '', // Placeholder.
        'web/_sql/migrations_undo/001.sql'    => "-- undo\n", // Undo file.
        'web/_libraries/README.md'            => "notes\n", // Developer notes.
        'outside.txt'                         => "not in web/\n", // Outside web/.
    ];

    foreach (array_merge($files, $extra) as $path => $content) // Each file.
    {
        if (!is_dir(dirname($repo . '/' . $path))) // Its folder is missing.
        {
            mkdir(dirname($repo . '/' . $path), 0755, true); // Make it.
        }

        file_put_contents($repo . '/' . $path, $content); // Write it.
    }

    _g2mlRelCommit($repo, true); // Commit them.

    return $repo; // The repository.
}

/** Commit everything in a throwaway repository, without the machine's hooks or signing. */
function _g2mlRelCommit(string $repo, bool $init): void
{
    if ($init) // A new repository.
    {
        g2ml_releaseGit($repo, ['init', '-q']); // Make it.
    }

    g2ml_releaseGit($repo, ['add', '-A', '-f']); // Everything, even ignored names.
    $done = g2ml_releaseGit($repo, ['-c', 'user.name=Test', '-c', 'user.email=test@example.invalid', '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath=/dev/null', 'commit', '-q', '-m', 'test']); // Commit.

    assert_true($done !== null, 'the throwaway commit failed'); // It worked.
}

/** The usual build options. */
function _g2mlRelOptions(string $repo, string $out, array $changes = []): array
{
    return array_merge(['repo' => $repo, 'out' => $out, 'keyIds' => ['0123456789abcdef'], 'minFrom' => '1.0.0', 'created' => '2026-12-01T10:00:00Z'], $changes); // Defaults and changes.
}

test('#384 U3: the upload script and PHP read the same protected lists from the one file', function (): void
{
    if (!function_exists('shell_exec')) // Switched off.
    {
        echo 'SKIPPED (list parity): shell_exec is switched off here' . PHP_EOL; // Say so.
        return; // Skip.
    }

    $root   = dirname(__DIR__, 2); // The repository.
    $script = '. ' . escapeshellarg($root . '/scripts/protected-paths.sh') . ' && g2ml_load_protected_paths ' . escapeshellarg($root . '/web/_functions/protected_paths.txt') // Load the list in bash,
        . ' && printf "exclude %s\n" "${EXCLUDES[@]}" && printf "include %s\n" "${INCLUDES[@]}"'; // Load and print.
    $output = (string) shell_exec('bash -c ' . escapeshellarg($script)); // Run it.
    $expect = ''; // The same lines from PHP.

    foreach (g2ml_updateUploadExcludePatterns() as $pattern) // What bash should print for EXCLUDES.
    {
        $expect .= 'exclude ' . $pattern . "\n"; // One line each.
    }

    foreach (g2ml_updateProtectedExceptions() as $pattern) // And for INCLUDES.
    {
        $expect .= 'include ' . $pattern . "\n"; // One line each.
    }

    assert_true(count(g2ml_updateUploadExcludePatterns()) > 30, 'the list was not read'); // Really read.
    assert_same($expect, $output); // Identical, in order.

    $deploy = (string) file_get_contents($root . '/scripts/sftp-deploy.sh'); // The upload.
    assert_contains('g2ml_load_protected_paths "web/_functions/protected_paths.txt"', $deploy); // It loads the file.
    assert_same(0, preg_match('/^(EXCLUDES|INCLUDES)=/m', $deploy), 'the script has its own list again'); // And keeps no copy.
});

test('#384 U3: a broken list is refused by both readers', function (): void
{
    $good = "[exclude]\na\$\n[include]\nb\$\n[release-only]\nc\$\n"; // The smallest good list.
    assert_true(g2ml_updateParseProtectedList($good) !== null); // It is read.

    $bad = [ // Lists that must be refused.
        'empty'           => '', // Nothing at all.
        'no include'      => "[exclude]\na\n[release-only]\nc\n", // A section missing.
        'before heading'  => "a\n" . $good, // A pattern with no heading.
        'a quote'         => $good . "d'e\n", // A quote.
        'a space'         => $good . "d e\n", // A space.
        'not an expression' => $good . "(\n", // A broken expression.
    ];

    foreach ($bad as $label => $text) // Each bad list.
    {
        assert_same(null, g2ml_updateParseProtectedList($text), $label); // PHP refuses it.
    }

    if (!function_exists('shell_exec')) // Cannot run the shell.
    {
        return; // Done.
    }

    $folder = _g2mlRelTemp(); // Somewhere for the list.
    $loader = dirname(__DIR__, 2) . '/scripts/protected-paths.sh'; // The shell reader.

    foreach (['empty', 'no include', 'before heading', 'a quote', 'a space'] as $label) // The shell cannot check expressions.
    {
        file_put_contents($folder . '/list', $bad[$label]); // The bad list.
        $script = '. ' . escapeshellarg($loader) . ' && if g2ml_load_protected_paths ' . escapeshellarg($folder . '/list') . '; then echo loaded; else echo refused; fi'; // Try to load it.
        assert_same("refused\n", shell_exec('bash -c ' . escapeshellarg($script)), $label); // The shell refuses it too.
    }

    _g2mlRelRemove($folder); // Tidy up.
});

test('#384 U3: every leading part of a path is checked as a file and as a folder', function (): void
{
    foreach (['_auth_keys', 'x/_uploads', '_backups', '.git', '_upgrade', '.installed/x', 'a/.htpasswd/x', 'error_log/x.php', '.g2ml-channel/a', 'auth_creds.php/a', '.well-known/security.txt/x', '_auth_keys/.well-known/security.txt'] as $path) // Paths that must be refused.
    {
        assert_true(g2ml_updateIsProtectedPath($path), $path); // Refused.
    }

    foreach (['.well-known/security.txt', 'Go2My.Link/public_html/.well-known/security.txt', '_functions/version.php', 'uploads/x', '_sql/migrations/045.sql'] as $path) // Paths that must pass.
    {
        assert_false(g2ml_updateIsProtectedPath($path), $path); // Allowed.
    }
});

test('#384 U3: the build number has an upper limit and the files a total size limit', function (): void
{
    assert_true(g2ml_buildIsValid(999999)); // The limit itself.
    assert_false(g2ml_buildIsValid(1000000)); // One more.
    assert_false(g2ml_buildIsValid(PHP_INT_MAX)); // A huge typo.

    $files = []; // Entries to add up.

    for ($number = 10; $number < 16; $number++) // Six files of 50 MB: 300 MB.
    {
        $files[] = ['path' => 'f' . $number, 'sha256' => str_repeat('a', 64), 'size' => G2ML_UPDATE_MAX_FILE_BYTES, 'mode' => '0644']; // One 50 MB entry.
    }

    assert_contains('together are larger', g2ml_updateCheckManifestFiles($files)); // Refused for the total.
    assert_same('', g2ml_updateCheckManifestFiles(array_slice($files, 0, 5))); // 250 MB is within it.
});

test('#384 U3: version.php text is read without running it, and must match exactly', function (): void
{
    $real = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/version.php'); // The real file.
    assert_same(['version' => G2ML_VERSION, 'build' => G2ML_BUILD], g2ml_updateReadVersionSource($real)); // The shipped file.

    $good = "define('G2ML_VERSION', '1.1.0');\ndefine('G2ML_BUILD', 7);\n"; // A minimal good one.
    assert_true(g2ml_updateCheckVersionSource($good, '1.1.0', 7)['ok']); // Matches.
    assert_same('version-file-mismatch', g2ml_updateCheckVersionSource($good, '1.1.0', 8)['reason']); // Other build.
    assert_same('version-file-mismatch', g2ml_updateCheckVersionSource($good, '1.2.0', 7)['reason']); // Other version.

    foreach ([$good . "define('G2ML_BUILD', 9);\n", $good . "const G2ML_BUILD = 9;\n", "define('G2ML_VERSION', '1.1.0');\n", str_replace('7', "'7'", $good), str_replace('7', '1000000', $good)] as $source) // Text that gives no clear answer.
    {
        assert_same('version-file-unreadable', g2ml_updateCheckVersionSource($source, '1.1.0', 7)['reason'], $source); // Refused.
    }
});

test('#384 U3: a built and signed release passes the site\'s own checks, and the zip holds what it says', function (): void
{
    if (!_g2mlRelCan('build and sign')) // Tools missing.
    {
        return; // Skip.
    }

    $repo = _g2mlRelRepo(); // A tiny project.
    $out  = _g2mlRelTemp(); // Output folder.
    $keys = _g2mlRelTemp(); // Outside any repository.
    $made = g2ml_releaseMakeKey($keys . '/secret.key'); // A throwaway key.
    assert_true($made['ok'], $made['message']); // Made.
    assert_same(['keyId', 'publicKey'], array_keys($made['data'])); // Nothing secret comes back.
    assert_same(0600, fileperms($keys . '/secret.key') & 0777); // Readable by the owner only.
    assert_same('keygen-file', g2ml_releaseMakeKey($keys . '/secret.key')['reason']); // Never overwritten.
    assert_same('keygen-in-repository', g2ml_releaseMakeKey($repo . '/web/secret.key')['reason']); // Not inside a repository.
    assert_false(file_exists($repo . '/web/secret.key')); // And nothing written there.

    $built = g2ml_releaseBuild(_g2mlRelOptions($repo, $out, ['keyIds' => [$made['data']['keyId']], 'version' => '1.1.0', 'build' => '7', 'tag' => 'v1.1.0+build7'])); // Build, with every check given.
    assert_true($built['ok'], $built['message']); // Built.
    assert_same('go2mylink-1.1.0-build7.zip', basename($built['data']['archive'])); // The file name carries the build.

    $bytes  = (string) file_get_contents($built['data']['manifest']); // The manifest.
    $secret = (string) file_get_contents($keys . '/secret.key'); // The throwaway secret.
    $signed = g2ml_releaseSign('manifest', $bytes, $secret); // Sign it.
    assert_true($signed['ok'], $signed['message']); // Signed.
    assert_same('sign-twice', g2ml_releaseSign('manifest', $bytes, $secret, $signed['data']['signatureFile'])['reason']); // Not twice with one key.
    assert_same('sign-kind', g2ml_releaseSign('other', $bytes, $secret)['reason']); // Unknown kind.
    assert_same('sign-key', g2ml_releaseSign('manifest', $bytes, 'not a key')['reason']); // Not a key.
    assert_same('manifest-not-json', g2ml_releaseSign('manifest', 'x', $secret)['reason']); // Not a manifest.

    g2ml_releaseMakeKey($keys . '/other.key'); // A second throwaway key.
    assert_same('key-not-named', g2ml_releaseSign('manifest', $bytes, (string) file_get_contents($keys . '/other.key'))['reason']); // Which the manifest does not name.

    $context = [ // A live copy that trusts the key.
        'currentVersion' => '1.0.0', // Older version,
        'currentBuild'   => 1, // lower build,
        'copyChannel'    => 'live', // the live site,
        'phpVersionId'   => 80400, // PHP 8.4,
        'extensions'     => ['dom', 'json', 'mbstring', 'mysqli', 'openssl', 'zlib'], // with the extensions,
        'sodium'         => true, // and sodium,
        'keys'           => [['keyId' => $made['data']['keyId'], 'publicKey' => $made['data']['publicKey'], 'validFrom' => '', 'validUntil' => '', 'revoked' => false, 'note' => 'test']], // trusting only the test key,
        'now'            => time(), // now.
    ];
    $verified = g2ml_updateVerifyRelease($bytes, $signed['data']['signatureFile'], $context, '1.1.0', 7); // The site's own whole check.
    assert_true($verified['ok'], $verified['message']); // Accepted.

    $manifest = $verified['data']['manifest']; // What it read.
    assert_same(['Go2My.Link/public_html/.htaccess', '_functions/version.php', '_sql/steps.json'], array_column($manifest['files'], 'path')); // Protected files left out.
    assert_same(hash_file('sha256', $built['data']['archive']), $manifest['archive']['sha256']); // Fingerprint of the zip.
    assert_same(filesize($built['data']['archive']), $manifest['archive']['size']); // Size of the zip.

    $zip = new ZipArchive(); // Open the zip.
    assert_true($zip->open($built['data']['archive']) === true); // It opens.
    assert_same(count($manifest['files']), $zip->numFiles); // Nothing extra in it.

    foreach ($manifest['files'] as $position => $file) // Same names, order and contents.
    {
        assert_same($file['path'], $zip->getNameIndex($position)); // Name and order.
        assert_same($file['sha256'], hash('sha256', (string) $zip->getFromIndex($position))); // Contents.
    }

    assert_true(g2ml_updateCheckVersionSource((string) $zip->getFromName('_functions/version.php'), $manifest['version'], $manifest['build'])['ok']); // The unpacked version.php agrees.
    $zip->close(); // Done with the zip.

    // The same commit gives the same zip, whatever the clock's time zone, later on.
    $again = _g2mlRelTemp(); // Another output folder.
    $zone  = getenv('TZ'); // Remember the zone.
    putenv('TZ=Pacific/Auckland'); // A very different one.
    sleep(2); // A zip's times have a two-second step.
    $second = g2ml_releaseBuild(_g2mlRelOptions($repo, $again)); // Build again.
    putenv('TZ'); // Unset.

    if ($zone !== false)
    {
        putenv('TZ=' . $zone); // Put it back.
    }

    assert_same($manifest['archive']['sha256'], hash_file('sha256', $second['data']['archive'])); // Byte for byte the same.

    foreach ([$repo, $out, $keys, $again] as $folder) // Every temporary folder.
    {
        _g2mlRelRemove($folder); // Removed.
    }
});

test('#384 U3: the build refuses anything that does not match the code, and links', function (): void
{
    if (!_g2mlRelCan('build refusals')) // Tools missing.
    {
        return; // Skip.
    }

    $repo = _g2mlRelRepo(); // A tiny project.
    $out  = _g2mlRelTemp(); // Output folder.

    foreach (['version' => '1.2.0', 'build' => '8', 'tag' => 'v1.1.0'] as $name => $value) // Values that differ from the code.
    {
        assert_same('build-mismatch-' . $name, g2ml_releaseBuild(_g2mlRelOptions($repo, $out, [$name => $value]))['reason']); // Each is refused.
    }

    assert_same('build-commit', g2ml_releaseBuild(_g2mlRelOptions($repo, $out, ['commit' => 'nothing']))['reason']); // No such commit.
    assert_same('build-option', g2ml_releaseBuild(_g2mlRelOptions($repo, $out, ['keyIds' => []]))['reason']); // No signer named.
    assert_same('manifest-from-version', g2ml_releaseBuild(_g2mlRelOptions($repo, $out, ['minFrom' => '9.0.0']))['reason']); // Refused by the site's own rules.
    assert_same(['.', '..'], scandir($out)); // Nothing left behind.

    file_put_contents($repo . '/web/_functions/local-only.php', '<?php'); // Not committed.
    $built = g2ml_releaseBuild(_g2mlRelOptions($repo, $out)); // Build for real.
    assert_true($built['ok'], $built['message']); // Built.
    assert_false(str_contains((string) file_get_contents($built['data']['manifest']), 'local-only')); // The uncommitted file is not in it.
    assert_same('build-out', g2ml_releaseBuild(_g2mlRelOptions($repo, $out))['reason']); // Never overwritten.

    symlink('version.php', $repo . '/web/_functions/link.php'); // A symbolic link.
    _g2mlRelCommit($repo, false); // Committed.
    $other = _g2mlRelTemp(); // A fresh folder.
    assert_same('build-file-kind', g2ml_releaseBuild(_g2mlRelOptions($repo, $other))['reason']); // Refused.

    foreach ([$repo, $out, $other] as $folder) // Every temporary folder.
    {
        _g2mlRelRemove($folder); // Removed.
    }
});

test('#384 U3: this repository\'s own HEAD commit builds', function (): void
{
    if (!_g2mlRelCan('build of this repository')) // Tools missing.
    {
        return; // Skip.
    }

    $out   = _g2mlRelTemp(); // Output folder.
    $built = g2ml_releaseBuild(_g2mlRelOptions(dirname(__DIR__, 2), $out, ['minFrom' => '1.0.0-rc.1'])); // The checked-out commit.
    assert_true($built['ok'], $built['message']); // Built.
    $manifest = json_decode((string) file_get_contents($built['data']['manifest']), true); // Read the list.
    assert_true(count($manifest['files']) > 500, 'expected hundreds of files'); // The code was found.
    _g2mlRelRemove($out); // Tidy up.
});

test('#384 U3: a full server path is accepted by the upload, and doubled slashes are still refused', function (): void
{
    if (!function_exists('shell_exec')) // Switched off.
    {
        echo 'SKIPPED (upload path): shell_exec is switched off here' . PHP_EOL; // Say so.
        return; // Skip.
    }

    $root = dirname(__DIR__, 2); // The repository.

    foreach (['/home/u/go2mylink' => true, 'go2mylink' => true, '/home/u/go2mylink/' => true, '//home/u/x' => false, '/home/u//x' => false, '/home/u/../x' => false, '/home/u' => false] as $path => $accepted) // Each path.
    {
        // No known_hosts is given, so a good path stops at that check, before anything connects.
        $script = 'cd ' . escapeshellarg($root) . ' && env -i PATH="$PATH" DEPLOY_REF=refs/heads/main DEPLOY_EVENT=push SFTP_HOST=example.invalid SFTP_USER=u SFTP_BASE_PATH=' . escapeshellarg((string) $path) . ' bash scripts/sftp-deploy.sh 2>&1'; // Run it.
        $output = (string) shell_exec($script); // What it said.

        if ($accepted) // Should pass the path checks.
        {
            assert_contains('SFTP_KNOWN_HOSTS is missing', $output, (string) $path); // Got past them.
        }
        else
        {
            assert_contains('SFTP_BASE_PATH', $output, (string) $path); // Stopped at them.
        }
    }
});

test('#384 U3: a secret key file that is a link is refused', function (): void
{
    if (!g2ml_updateSodiumAvailable() || !function_exists('symlink')) // Cannot try it.
    {
        echo 'SKIPPED (key link): sodium or symlink is missing' . PHP_EOL; // Say so.
        return; // Skip.
    }

    $folder = _g2mlRelTemp(); // A scratch folder.
    symlink($folder . '/elsewhere', $folder . '/key'); // A link to a file that is not there.
    $result = g2ml_releaseMakeKey($folder . '/key'); // Try to write through it.
    assert_false(file_exists($folder . '/elsewhere'), 'the key was written through the link'); // It was not.
    assert_true(is_array($result)); // A refusal came back.
    unlink($folder . '/key'); // Tidy the link.
    _g2mlRelRemove($folder); // And the folder.
});

test('#384: release-keygen.php tells the owner to put the key in the release environment, never a repository secret', function (): void
{
    if (!_g2mlRelCan('make a key')) // Tools missing.
    {
        return; // Skip.
    }

    $keys   = _g2mlRelTemp(); // Outside any repository.
    $script = dirname(__DIR__, 2) . '/scripts/release-keygen.php'; // The script.
    $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' --secret-file=' . escapeshellarg($keys . '/k.key') . ' 2>&1'); // Run it.

    assert_contains('gh secret set G2ML_RELEASE_SECRET_KEY --env release', $output, 'The environment form is printed'); // Right form.
    assert_contains('REPOSITORY secret', $output, 'A warning about the repository secret is printed'); // Warned.
    assert_false(preg_match('/gh secret set G2ML_RELEASE_SECRET_KEY\s*<(?!.*--env)/', $output) === 1, 'The bare repository form is not printed'); // Not the bare form.
});
