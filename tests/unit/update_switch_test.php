<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * Unit tests — switching the site to a prepared release, and back (#384, U7).
 *
 * Covers web/_functions/update_switch.php and update_switch_core.php. Every
 * folder is a new temporary one; the real site folder is never touched. No
 * real network is used: the self-check is given fake page answers, except one
 * test that runs PHP's own small web server on this computer (127.0.0.1) to
 * try the real page prober and the 503 a page gives after putting a swap
 * right. Releases are prepared with the real U6 code and the helpers of
 * tests/unit/update_stage_test.php (loaded just before this file).
 *
 * Hostile and failure cases covered: a move that fails at every possible
 * point; a folder that really cannot be moved (its permissions); a power cut
 * after every step (the test stops the job dead, then the next "request"
 * recovers), including during the putting back; two requests at once; a
 * staged.json naming a missing or changed folder, another copy, or nothing;
 * links in the live tree or the work folder; a damaged journal; a hold the
 * setup wizard made; and the escape hatch with a wrong, right and late code.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #384 (U7)
 */

declare(strict_types=1); // Strict types.

require_once dirname(__DIR__, 2) . '/web/_functions/update_switch.php'; // The code under test.

if (!function_exists('_g2mlStgSetup') || !class_exists('ZipArchive') || !function_exists('sodium_crypto_sign_keypair')) // The U6 helpers did not load, or this PHP has no zip or sodium.
{
    echo 'SKIPPED: tests/unit/update_switch_test.php — the U6 test helpers are not loaded (this PHP has no sodium or no zip extension), so the U7 tests did not run.' . PHP_EOL; // The warning.
    return; // Stop loading this file.
}

// ============================================================================
// Helpers (names start with _g2mlSw so they cannot clash with other tests)
// ============================================================================

/** version.php for a version and build, in the one form U2 reads. */
function _g2mlSwVersionFile(string $version, int $build): string
{
    return "<?php\nif (!defined('G2ML_VERSION'))\n{\n    define('G2ML_VERSION', '" . $version . "');\n}\nif (!defined('G2ML_BUILD'))\n{\n    define('G2ML_BUILD', " . $build . ");\n}\n"; // The file.
}

/**
 * Prepare a release on a live copy that holds an older release in every
 * release folder, with the real U6 code. Returns the U6 setup plus 'staged'
 * (U6's answer) and 'before' (a snapshot of the live copy after staging).
 */
function _g2mlSwPrepared(string $channel = 'live', array $extraLive = array()): array
{
    $version = '1.0.1'; // The release.
    $current = '1.0.0'; // What the copy runs.

    if ($channel !== 'live') // A test copy takes a test release.
    {
        $version = '1.0.1-alpha.1'; // An alpha release.
        $current = '1.0.0-alpha.1'; // An alpha copy.
    }

    $setup = _g2mlStgSetup($version, 73, array(), array('currentVersion' => $current, 'copyChannel' => $channel)); // U6's setup.
    $live  = $setup['live']; // The live copy.

    _g2mlStgPut($live, '_functions/version.php', _g2mlSwVersionFile($current, 72)); // The running code's version.
    _g2mlStgPut($live, '_includes/page_init.php', "<?php\n// Old.\n"); // Old code.
    _g2mlStgPut($live, '_sql/steps.json', "{}\n"); // Old.
    _g2mlStgPut($live, '_schemas/old.json', "{}\n"); // Old.
    _g2mlStgPut($live, 'assets/old.txt', "Old pictures.\n"); // Old.
    _g2mlStgPut($live, 'G2My.Link/public_html/index.php', "<?php\n// Old short links.\n"); // Old.
    _g2mlStgPut($live, 'Lnks.page/public_html/index.php', "<?php\n// Old LinksPage.\n"); // Old.
    _g2mlStgPut($live, 'Go2My.Link/_admin/public_html/index.php', "<?php\n// Old dashboard.\n"); // Old.
    _g2mlStgPut($live, '.g2ml-channel', $channel . "\n"); // Which copy.

    foreach ($extraLive as $path => $content) // Anything else a test wants on the live site.
    {
        _g2mlStgPut($live, $path, $content); // Written.
    }

    $log    = array(); // Small downloads.
    $zipLog = array(); // Archive downloads.
    $staged = g2ml_updateStageRelease(_g2mlStgOffer($version, 73), $live, $setup['context'], _g2mlStgFetcher($setup['small'], $log), _g2mlStgFileFetcher($setup['files'], $zipLog)); // U6.

    assert_true($staged['ok'], 'U6 prepared the release: ' . $staged['reason'] . ' ' . $staged['message']); // Prepared.

    $setup['staged']  = $staged; // U6's answer.
    $setup['before']  = _g2mlStgSnapshot($live); // The live copy as it is now (without _upgrade).
    $setup['version'] = $version; // The release.
    $setup['current'] = $current; // What the copy runs.

    return $setup; // Everything.
}

/** A fake page prober: every page answers $status, and each address asked is logged. */
function _g2mlSwProber(array &$asked, int $status = 200, ?callable $during = null): callable
{
    return function (string $url) use (&$asked, $status, $during): array
    {
        $asked[] = $url; // Remember it.

        if ($during !== null) // The test looks at the site while the check runs.
        {
            $during($url); // Looked.
        }

        return array('ok' => true, 'status' => $status, 'body' => '<html>page</html>', 'error' => ''); // Answered.
    };
}

/** The four key pages of a copy. */
function _g2mlSwUrls(string $channel = 'live'): array
{
    return g2ml_updateKeyPageUrls($channel); // The pages.
}

/** Install the prepared release with a prober and options. */
function _g2mlSwSwitch(array $setup, callable $prober, array $options = array()): array
{
    return g2ml_updateSwitchToStaged($setup['live'], $setup['context'], $prober, _g2mlSwUrls($setup['context']['copyChannel']), $options); // Installed (or not).
}

/** The work folder's places. */
function _g2mlSwPaths(array $setup): array
{
    return g2ml_switchPaths($setup['live']); // The places.
}

/** Remove a test's folders. */
function _g2mlSwTidy(array $setup): void
{
    _g2mlStgRm($setup['live']); // The copy.
    _g2mlStgRm($setup['work']); // The release.
}

/** Assert that the live copy is exactly as before and nothing of a swap is left. */
function _g2mlSwAssertOld(array $setup, string $what): void
{
    $paths = _g2mlSwPaths($setup); // The places.

    assert_same($setup['before'], _g2mlStgSnapshot($setup['live']), $what . ': the live copy is exactly as it was'); // Unchanged.
    assert_false(file_exists($paths['journal']), $what . ': no journal is left'); // Closed.
    assert_false(file_exists($paths['maintenance']), $what . ': maintenance mode is off'); // Open.
    assert_same(array(), _g2mlStgList($paths['previous']), $what . ': nothing is left in _upgrade/previous'); // Nothing kept.
    assert_false(file_exists($paths['hatch']), $what . ': no escape hatch record is left'); // No hatch.
}

/** Assert that the live copy holds the new release. */
function _g2mlSwAssertNew(array $setup, string $what): void
{
    foreach ($setup['release']['files'] as $path => $file) // Each release file.
    {
        if (str_ends_with($path, '.htaccess') && $setup['context']['copyChannel'] !== 'live') // Changed on purpose for a test copy.
        {
            continue; // Checked elsewhere.
        }

        assert_same($file['content'], (string) @file_get_contents($setup['live'] . '/' . $path), $what . ': ' . $path . ' is the new release\'s'); // In place.
    }

    assert_false(file_exists($setup['live'] . '/_functions/old_file.php'), $what . ': the old release\'s own files are gone from the live folders'); // Gone.
}

/** Every recover-*.php under a folder. */
function _g2mlSwHatches(string $root): array
{
    $found = array(); // Found.
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)); // Every file.

    foreach ($items as $item) // Each file.
    {
        if (preg_match('/^recover-[0-9a-f]{32}\.php$/', $item->getFilename()) === 1) // A hatch.
        {
            $found[] = substr($item->getPathname(), strlen($root) + 1); // Its relative path.
        }
    }

    sort($found); // A fixed order.

    return $found; // The hatches.
}

/** Run a PHP file in a new PHP process with a fake web request; returns its output. */
function _g2mlSwRunPage(string $file, string $method, array $post): string
{
    $script = '$_SERVER["REQUEST_METHOD"] = ' . var_export($method, true) . '; $_POST = ' . var_export($post, true) . '; require ' . var_export($file, true) . ';'; // The request.
    $command = escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -r ' . escapeshellarg($script) . ' 2>&1'; // A new PHP.

    return (string) shell_exec($command); // Its output.
}

/** Start PHP's own web server on this computer; returns [process, port] or null. */
function _g2mlSwServer(string $docroot, string $router = ''): ?array
{
    if (!function_exists('proc_open')) // Cannot start one.
    {
        return null; // None.
    }

    $port  = 0; // Unless found.
    $probe = @stream_socket_server('tcp://127.0.0.1:0'); // Let the system pick a free port.

    if ($probe !== false) // Got one.
    {
        $name = (string) stream_socket_get_name($probe, false); // 127.0.0.1:port.
        $port = (int) substr($name, strrpos($name, ':') + 1); // The port.
        fclose($probe); // Freed for the server.
    }

    if ($port <= 0) // No port.
    {
        return null; // None.
    }

    $command = array(PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $docroot); // The server.

    if ($router !== '') // A page that answers every address.
    {
        $command[] = $router; // Used.
    }
    $process = proc_open($command, array(0 => array('pipe', 'r'), 1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes); // Started.

    if (!is_resource($process)) // Not started.
    {
        return null; // None.
    }

    for ($try = 0; $try < 50; $try++) // Up to five seconds.
    {
        $socket = @fsockopen('127.0.0.1', $port, $errorNumber, $errorText, 0.1); // Listening yet?

        if ($socket !== false) // Yes.
        {
            fclose($socket); // Done.
            return array($process, $port); // Ready.
        }

        usleep(100000); // A tenth of a second.
    }

    proc_terminate($process); // Give up.

    return null; // None.
}

// ============================================================================
// Small pieces
// ============================================================================

test('#384 U7: the names a swap moves are the release folders (same list as U6) plus the pass file and the note', function (): void
{
    $names = g2ml_switchItemNames(); // The swap's list.
    $tops  = g2ml_updateReleaseTopFolders(); // U6's list.

    sort($tops); // A fixed order.
    $folders = array_values(array_diff($names, array('.g2ml-static-pass', '.g2ml-build'))); // The folders only.
    sort($folders); // A fixed order.

    assert_same($tops, $folders, 'the same release folders'); // The same.
    assert_same(array('.g2ml-static-pass', '.g2ml-build'), array_slice($names, -2), 'the pass file and the note go last, after the web folders'); // Last.
    assert_same('Go2My.Link', $names[8], 'the main site and dashboard folder goes last of the folders'); // Web folders last.
});

test('#384 U7: a page answer counts only when the code clearly ran', function (): void
{
    $cases = array( // Answer => good?
        array(array('ok' => true, 'status' => 200, 'body' => '<p>x</p>', 'error' => ''), true),
        array(array('ok' => true, 'status' => 200, 'body' => "  \n", 'error' => ''), false), // A blank page (a PHP fatal error often gives one).
        array(array('ok' => true, 'status' => 302, 'body' => '', 'error' => ''), true), // A redirect.
        array(array('ok' => true, 'status' => 403, 'body' => '', 'error' => ''), true), // A test copy's gate.
        array(array('ok' => true, 'status' => 503, 'body' => '', 'error' => ''), true), // Maintenance mode.
        array(array('ok' => true, 'status' => 404, 'body' => 'x', 'error' => ''), false), // Missing.
        array(array('ok' => true, 'status' => 500, 'body' => 'x', 'error' => ''), false), // Broken.
        array(array('ok' => true, 'status' => 502, 'body' => 'x', 'error' => ''), false), // Broken.
        array(array('ok' => false, 'status' => 0, 'body' => '', 'error' => 'timeout'), false), // No answer.
        array(array('ok' => true, 'status' => '200', 'body' => 'x', 'error' => ''), false), // Odd shape.
    ); // The cases.

    foreach ($cases as $index => $case) // Each case.
    {
        assert_same($case[1], g2ml_updateProbeAnswerIsGood($case[0]), 'case ' . $index); // As expected.
    }
});

test('#384 U7: the key pages are the copy\'s own addresses, and the real prober asks nothing else', function (): void
{
    assert_same(array('https://go2my.link/', 'https://g2my.link/', 'https://lnks.page/', 'https://admin.go2my.link/setup/'), g2ml_updateKeyPageUrls('live')); // Live.
    assert_same(array('https://beta.go2my.link/', 'https://beta.g2my.link/', 'https://beta.lnks.page/', 'https://beta.admin.go2my.link/setup/'), g2ml_updateKeyPageUrls('beta')); // A test copy.
    assert_same(array(), g2ml_updateKeyPageUrls('unknown')); // Nothing for an unknown copy.

    foreach (g2ml_updateKeyPageUrls('rc') as $url) // Each key page.
    {
        assert_true(g2ml_updateProbeUrlIsAllowed($url), $url); // Allowed.
    }

    foreach (array('https://example.com/', 'http://go2my.link/', 'https://go2my.link.example.com/', 'https://user:pw@go2my.link/', 'https://go2my.link:8443/', 'ftp://127.0.0.1/', 'http://10.0.0.1/', 'file:///etc/passwd', 'https://evil.alpha.go2my.link/') as $url) // Not ours.
    {
        assert_false(g2ml_updateProbeUrlIsAllowed($url), $url); // Refused.
        assert_same('address-refused', g2ml_updateHttpProbe($url)['error'], $url . ' is never asked'); // Never asked.
    }

    assert_true(g2ml_updateProbeUrlIsAllowed('http://127.0.0.1:8080/'), 'this computer, for the tests'); // Allowed.
});

test('#384 U7: the fresh .g2ml-build says how and what arrived, in the form the upload\'s reader reads', function (): void
{
    $manifest = array('commit' => str_repeat('ab', 20), 'channel' => 'rc', 'version' => '1.2.0-rc.1', 'build' => 80); // A release.
    $text     = g2ml_updateBuildStampText($manifest, 1796126400); // The note.
    $folder   = _g2mlStgTemp(); // A folder.

    file_put_contents($folder . '/.g2ml-build', $text); // Written.

    assert_same(array('commit' => str_repeat('ab', 20), 'branch' => 'release-candidate', 'uploaded' => '2026-12-01T12:00:00Z', 'via' => 'install-button'), g2ml_buildStampRead($folder)); // Read back.
    assert_contains("version=1.2.0-rc.1\nbuild=80\n", $text); // And says the version and build.
    assert_same('main', g2ml_updateChannelBranch('stable')); // Stable comes from main.

    _g2mlStgRm($folder); // Tidy.
});

// ============================================================================
// The install
// ============================================================================

test('#384 U7: a prepared release is installed: folders swapped, server files kept, old code kept, site open again, database steps left to the wizard', function (): void
{
    $setup = _g2mlSwPrepared(); // A live copy with a prepared release.
    $paths = _g2mlSwPaths($setup); // The places.
    $asked = array(); // Pages asked.
    $seen  = array(); // What the site looked like during the check.

    $during = function (string $url) use ($paths, &$seen): void // Looked at while the pages are asked.
    {
        $flag   = json_decode((string) @file_get_contents($paths['maintenance']), true); // The maintenance file.
        $seen[] = (is_array($flag) && $flag['reason'] === 'update-switch'); // Closed for the swap?
    };

    $result = _g2mlSwSwitch($setup, _g2mlSwProber($asked, 200, $during)); // Installed.

    assert_true($result['ok'], 'installed: ' . $result['reason'] . ' ' . $result['message']); // Worked.
    assert_same(_g2mlSwUrls(), $asked, 'every key page was asked once'); // Asked.
    assert_same(array(true, true, true, true), $seen, 'maintenance mode was on while the check ran'); // Closed.
    _g2mlSwAssertNew($setup, 'after the install'); // New code.

    // The server's own files: carried ones in the new folders, top-level ones untouched.
    assert_same("certificate check\n", (string) file_get_contents($setup['live'] . '/Go2My.Link/public_html/.well-known/acme-challenge/token123'), 'a carried certificate check is in place'); // Carried.
    assert_same('600', decoct(fileperms($setup['live'] . '/Go2My.Link/.auth/auth_creds.php') & 0777), 'the credentials include stays private'); // Private.
    assert_same("<?php\n// secrets\n", (string) file_get_contents($setup['live'] . '/_auth_keys/auth_creds.php'), 'the credentials are untouched'); // Untouched.
    assert_same('png', (string) file_get_contents($setup['live'] . '/_uploads/avatar.png'), 'uploads are untouched'); // Untouched.
    assert_same("live\n", (string) file_get_contents($setup['live'] . '/.g2ml-channel'), 'the copy marker is untouched'); // Untouched.

    // The old release is kept for a rollback.
    $kept = $paths['previous'] . '/' . $result['data']['previous']; // The kept release.
    assert_same(1, preg_match('/^1\.0\.0-build72-[0-9a-f]{8}$/D', $result['data']['previous']), 'named after the old version'); // Its name.
    assert_same("<?php\n// Old code.\n", (string) file_get_contents($kept . '/Go2My.Link/public_html/index.php'), 'the old code is kept'); // Kept.
    assert_same("commit=abcdef1\n", (string) file_get_contents($kept . '/.g2ml-build'), 'with its own note of what arrived'); // Kept.
    $note = json_decode((string) file_get_contents($kept . '/release.json'), true); // Its note.
    assert_same(array('version' => '1.0.0', 'build' => 72), array('version' => $note['version'], 'build' => $note['build']), 'and a note of its version'); // Noted.
    assert_true(in_array(array('path' => 'Go2My.Link/public_html/.well-known/acme-challenge', 'kind' => 'folder'), $note['servers'], true), 'and of where its server files are'); // Noted.

    // A fresh note of what arrived, the hand-over and the tidying.
    $stamp = g2ml_buildStampRead($setup['live']); // The note.
    assert_same('install-button', $stamp['via'], 'the note says the update button installed it'); // How.
    assert_same(str_repeat('a1', 20), $stamp['commit'], 'and the commit'); // What.
    assert_same('/setup/', $result['data']['handOver']['setupPath'], 'the administrator is sent to the setup wizard for the database steps'); // Hand-over.
    assert_contains('never run by themselves', $result['data']['handOver']['words']); // D-129.
    assert_false(file_exists($paths['maintenance']), 'maintenance mode is off again'); // Open.
    assert_false(file_exists($paths['journal']), 'the journal is closed'); // Closed.
    assert_false(file_exists($paths['record']), 'staged.json is gone: the prepared copy is live now'); // Tidied.
    assert_same(array(), _g2mlStgList($paths['staging']), 'nothing is left in _upgrade/staging'); // Tidied.
    assert_same(array($result['data']['previous']), _g2mlStgList($paths['previous']), 'exactly one previous release is kept'); // One kept.

    $last = json_decode((string) file_get_contents($paths['last']), true); // The record of the install.
    assert_same('switch', $last['kind']); // An install.
    assert_same(array('version' => '1.0.1', 'build' => 73), $last['to']); // To.
    assert_same(array('version' => '1.0.0', 'build' => 72), $last['from']); // From.

    // The escape hatch.
    assert_same(1, preg_match('/^\/recover-[0-9a-f]{32}\.php$/D', $result['data']['hatch']['urlPath']), 'the hatch has a hard-to-guess address'); // Its address.
    assert_same(1, preg_match('/^[0-9a-f]{32}$/D', $result['data']['hatch']['code']), 'and a one-time code'); // Its code.
    assert_true(is_file($setup['live'] . '/Go2My.Link/_admin/public_html' . $result['data']['hatch']['urlPath']), 'the hatch is in the new dashboard\'s web folder'); // In place.
    $hatch = json_decode((string) file_get_contents($paths['hatch']), true); // Its record.
    assert_same(hash('sha256', $result['data']['hatch']['code']), $hatch['codeSha256'], 'only the code\'s fingerprint is kept'); // Fingerprint.
    assert_false(str_contains((string) file_get_contents($paths['hatch']), $result['data']['hatch']['code']), 'the code itself is not written down'); // Not kept.
    assert_same('600', decoct(fileperms($paths['hatchCode']) & 0777), 'the hatch\'s own code is private'); // Private.

    _g2mlSwTidy($setup); // Tidy.
});

test('#384 U7: on a test copy the hidden-pass file and the four .htaccess files arrive together', function (): void
{
    $setup  = _g2mlSwPrepared('alpha'); // An alpha copy.
    $paths  = _g2mlSwPaths($setup); // The places.
    $asked  = array(); // Pages asked.
    $pairs  = array(); // Whether the code and the rules matched during the check.
    $during = function (string $url) use ($setup, &$pairs): void // Looked at while the pages are asked.
    {
        $code    = trim((string) file_get_contents($setup['live'] . '/.g2ml-static-pass')); // The code in place.
        $pairs[] = str_contains((string) file_get_contents($setup['live'] . '/G2My.Link/public_html/.htaccess'), 'G2ML_TEST_PASS_ALPHA=' . $code . '(;|$)'); // Matches the rules in place?
    };

    $staged = trim((string) file_get_contents($setup['staged']['data']['staging'] . '/.g2ml-static-pass')); // The prepared copy's code.
    $result = _g2mlSwSwitch($setup, _g2mlSwProber($asked, 403, $during)); // Installed (a test copy's pages refuse strangers).

    assert_true($result['ok'], 'installed: ' . $result['reason'] . ' ' . $result['message']); // Worked.
    assert_same(array(true, true, true, true), $pairs, 'the code and the rules matched whenever the pages were asked'); // Together.
    assert_same($staged, trim((string) file_get_contents($setup['live'] . '/.g2ml-static-pass')), 'the new code is in place'); // New.

    foreach (g2ml_updatePassRoots() as $root) // Each web root.
    {
        assert_contains('G2ML_TEST_PASS_ALPHA=' . $staged . '(;|$)', (string) file_get_contents($setup['live'] . '/' . $root . '/.htaccess'), $root); // The rule with it.
    }

    assert_same(str_repeat('ab', 32) . "\n", (string) file_get_contents($paths['previous'] . '/' . $result['data']['previous'] . '/.g2ml-static-pass'), 'the old code is kept with the old release'); // Kept.

    _g2mlSwTidy($setup); // Tidy.
});

test('#384 U7: a self-check that fails puts the old folders back exactly, and the prepared copy can be installed later', function (): void
{
    $setup  = _g2mlSwPrepared(); // A prepared release.
    $paths  = _g2mlSwPaths($setup); // The places.
    $asked  = array(); // Pages asked.
    $result = _g2mlSwSwitch($setup, _g2mlSwProber($asked, 500)); // Every page broken.

    assert_false($result['ok'], 'not installed'); // Refused.
    assert_same('self-check', $result['reason']); // Why.
    assert_true($result['data']['reversed'], 'the old files are back'); // Reversed.
    assert_contains('old files were put back', $result['message']); // Said.
    _g2mlSwAssertOld($setup, 'after a failed check'); // As before.
    assert_same(array(), _g2mlSwHatches($setup['live']), 'no escape hatch is left anywhere'); // No hatch.

    $attempt = json_decode((string) file_get_contents($paths['attempt']), true); // The record of the attempt.
    assert_same('reversed', $attempt['outcome']); // Recorded.
    assert_false(file_exists($paths['last']), 'no finished install is recorded'); // None.

    $again = _g2mlSwSwitch($setup, _g2mlSwProber($asked, 200)); // Tried again later.
    assert_true($again['ok'], 'the same prepared copy installs later: ' . $again['reason'] . ' ' . $again['message']); // Worked.
    _g2mlSwAssertNew($setup, 'after the second try'); // New code.

    _g2mlSwTidy($setup); // Tidy.
});

test('#384 U7: the file check after the swap catches a changed file, a wrong version and a missing server file', function (): void
{
    $setup    = _g2mlSwPrepared(); // A prepared release.
    $staged   = $setup['staged']['data']['staging']; // The prepared copy (a stand-in for the live tree here).
    $manifest = $setup['release']['manifest']; // Its manifest.
    $carried  = $setup['staged']['data']['carried']; // Its server files.

    assert_true(g2ml_updateCheckLiveFiles($staged, $manifest, $carried, 'live')['ok'], 'a whole copy passes'); // Passes.

    file_put_contents($staged . '/assets/readme.txt', 'changed'); // A file changed.
    $changed = g2ml_updateCheckLiveFiles($staged, $manifest, $carried, 'live'); // Checked.
    assert_false($changed['ok'], 'a changed file fails'); // Fails.
    assert_contains('assets/readme.txt', $changed['message']); // Named.

    file_put_contents($staged . '/assets/readme.txt', "Pictures.\n"); // Put right.
    unlink($staged . '/Go2My.Link/public_html/.htpasswd'); // A server file missing.
    assert_contains('.htpasswd', implode(' ', g2ml_updateCheckLiveFiles($staged, $manifest, $carried, 'live')['data']['problems']), 'a missing server file fails'); // Named.
    file_put_contents($staged . '/Go2My.Link/public_html/.htpasswd', "user:hash\n"); // Put back.

    // The live site keeps writing its logs and the host's certificate tool its
    // checks, even while the site is closed: neither undoes a good install.
    file_put_contents($staged . '/Go2My.Link/public_html/error_log', "an old error\na new one, written during the check\n"); // Grown.
    unlink($staged . '/Go2My.Link/public_html/.well-known/acme-challenge/token123'); // Removed by the certificate tool.
    $written = g2ml_updateCheckLiveFiles($staged, $manifest, $carried, 'live'); // Checked.
    assert_true($written['ok'], 'a log written to, or a certificate check removed, during the check is not a failure: ' . implode(' ', $written['data']['problems'])); // Passes.

    $wrong = $manifest; // A manifest claiming another build.
    $wrong['build'] = 74; // Not what version.php says.
    assert_false(g2ml_updateCheckLiveFiles($staged, $wrong, array(), 'live')['ok'], 'version.php must say the signed build'); // Fails.

    _g2mlSwTidy($setup); // Tidy.
});

test('#384 U7: a move that fails at any point puts everything back exactly', function (): void
{
    $setup = _g2mlSwPrepared(); // Counting the moves once.
    $moves = 0; // Moves in a whole install.
    $asked = array(); // Pages asked.
    $count = function (string $from, string $to) use (&$moves): bool // Counts, then moves.
    {
        $moves++; // One more.
        return rename($from, $to); // Moved.
    };

    assert_true(_g2mlSwSwitch($setup, _g2mlSwProber($asked), array('rename' => $count))['ok'], 'a counted install works'); // Worked.
    _g2mlSwTidy($setup); // Tidy.

    assert_true($moves >= 20, 'there are many moves to fail at (' . $moves . ')'); // Many.

    for ($failAt = 1; $failAt <= $moves; $failAt++) // Fail at each move in turn.
    {
        $setup = _g2mlSwPrepared(); // A fresh prepared release.
        $done  = 0; // Moves so far.
        $fail  = function (string $from, string $to) use (&$done, $failAt): bool // Fails at one move.
        {
            $done++; // One more.

            if ($done === $failAt) // This one.
            {
                return false; // Failed, as a locked folder would.
            }

            return rename($from, $to); // Moved.
        };

        $result = _g2mlSwSwitch($setup, _g2mlSwProber($asked), array('rename' => $fail)); // Tried.

        assert_false($result['ok'], 'move ' . $failAt . ' failing stops the install'); // Refused.
        assert_same('switch-rename', $result['reason'], 'move ' . $failAt); // Why.
        assert_true($result['data']['reversed'], 'move ' . $failAt . ': the old files are back'); // Reversed.
        _g2mlSwAssertOld($setup, 'move ' . $failAt . ' failing'); // As before.
        _g2mlSwTidy($setup); // Tidy.
    }
});

test('#384 U7: a folder that really cannot be moved (its permissions) stops the install part-way, and it is put back', function (): void
{
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) // The superuser ignores permissions.
    {
        echo '  (skipped: running as root, so permissions cannot stop a move)' . PHP_EOL; // Said.
        return; // Nothing to test.
    }

    $setup  = _g2mlSwPrepared(); // A prepared release.
    $locked = $setup['staged']['data']['staging'] . '/_functions'; // The new release's shared code folder.
    $asked  = array(); // Pages asked.

    // A folder that may not be written to cannot be moved to another folder,
    // so the swap stops after moving three old folders out and two new ones in.
    chmod($locked, 0500); // Locked.
    $result = _g2mlSwSwitch($setup, _g2mlSwProber($asked)); // Tried.
    chmod($locked, 0700); // Put back.

    assert_false($result['ok'], 'not installed'); // Refused.
    assert_same('switch-rename', $result['reason'], 'stopped by the locked folder'); // Why.
    assert_contains('_functions', $result['message'], 'which is named'); // Named.
    assert_true($result['data']['reversed'], 'the old files are back'); // Reversed.
    assert_same($setup['before'], _g2mlStgSnapshot($setup['live']), 'the live copy is exactly as it was'); // As before.
    assert_false(file_exists(_g2mlSwPaths($setup)['journal']), 'no journal is left'); // Closed.
    assert_false(file_exists(_g2mlSwPaths($setup)['maintenance']), 'maintenance mode is off'); // Open.

    _g2mlSwTidy($setup); // Tidy.
});

test('#384 U7: a power cut after any step is put right by the next request (back to the old code, or the new one once it passed its check)', function (): void
{
    $setup = _g2mlSwPrepared(); // Counting the steps once.
    $steps = 0; // Steps in a whole install.
    $asked = array(); // Pages asked.

    assert_true(_g2mlSwSwitch($setup, _g2mlSwProber($asked), array('afterStep' => function (string $phase, int $index) use (&$steps): bool
    {
        $steps++; // One more.
        return true; // Carry on.
    }))['ok'], 'a counted install works'); // Worked.
    _g2mlSwTidy($setup); // Tidy.

    for ($cutAt = 1; $cutAt <= $steps; $cutAt++) // Cut the power after each step in turn.
    {
        $setup  = _g2mlSwPrepared(); // A fresh prepared release.
        $done   = 0; // Steps so far.
        $phase  = ''; // Where it was cut.
        $result = _g2mlSwSwitch($setup, _g2mlSwProber($asked), array('afterStep' => function (string $where, int $index) use (&$done, &$phase, $cutAt): bool
        {
            $done++; // One more.

            if ($done === $cutAt) // Here.
            {
                $phase = $where; // Remember where.
                return false; // Dead.
            }

            return true; // Carry on.
        })); // Cut.

        assert_same('stopped', $result['reason'], 'step ' . $cutAt . ' (' . $phase . ') stopped it dead'); // Cut.

        $paths = _g2mlSwPaths($setup); // The places.
        assert_true(file_exists($paths['journal']), 'step ' . $cutAt . ': the journal is left for the next request'); // Left.

        $recovered = g2ml_switchRecover($setup['live']); // The next request.

        assert_true($recovered['ok'], 'step ' . $cutAt . ' (' . $phase . '): recovered: ' . $recovered['message']); // Recovered.
        assert_true($recovered['data']['acted'], 'step ' . $cutAt . ': something was done'); // Acted.

        if ($phase === 'switched') // The check had passed.
        {
            _g2mlSwAssertNew($setup, 'step ' . $cutAt . ' (finished)'); // The new code stays.
            assert_false(file_exists($paths['journal']), 'step ' . $cutAt . ': the journal is closed'); // Closed.
            assert_false(file_exists($paths['maintenance']), 'step ' . $cutAt . ': maintenance mode is off'); // Open.
            assert_true(file_exists($paths['last']), 'step ' . $cutAt . ': the install is recorded'); // Recorded.
        }
        else // Not confirmed.
        {
            _g2mlSwAssertOld($setup, 'step ' . $cutAt . ' (' . $phase . ')'); // The old code is back.
            assert_same(array(), _g2mlSwHatches($setup['live']), 'step ' . $cutAt . ': no escape hatch is left'); // No hatch.

            $again = _g2mlSwSwitch($setup, _g2mlSwProber($asked)); // And the install can be done afterwards.
            assert_true($again['ok'], 'step ' . $cutAt . ': installing afterwards works: ' . $again['reason'] . ' ' . $again['message']); // Worked.
        }

        assert_same(array('acted' => false), g2ml_switchRecover($setup['live'])['data'], 'step ' . $cutAt . ': a later request has nothing to do'); // Nothing.
        _g2mlSwTidy($setup); // Tidy.
    }
});

test('#384 U7: a power cut while putting the old folders back is finished by the next request', function (): void
{
    $asked = array(); // Pages asked.

    for ($cutAt = 1; $cutAt <= 12; $cutAt++) // Cut at each undo in turn (an install makes about 21 moves).
    {
        $setup  = _g2mlSwPrepared(); // A prepared release.
        $undone = 0; // Undos so far.
        $result = _g2mlSwSwitch($setup, _g2mlSwProber($asked, 500), array('afterStep' => function (string $where, int $index) use (&$undone, $cutAt): bool
        {
            if ($where !== 'backward') // Only while putting back.
            {
                return true; // Carry on.
            }

            $undone++; // One more.

            return ($undone !== $cutAt); // Dead at this one.
        })); // The check fails; the putting back is cut.

        assert_same('self-check', $result['reason'], 'undo ' . $cutAt . ': the check failed'); // Why it went back.
        assert_false($result['data']['reversed'], 'undo ' . $cutAt . ': and putting back was cut off'); // Cut.
        assert_same('reversing', json_decode((string) file_get_contents(_g2mlSwPaths($setup)['journal']), true)['state'], 'undo ' . $cutAt . ': the journal says it was going back'); // Noted.

        $recovered = g2ml_switchRecover($setup['live']); // The next request.

        assert_true($recovered['ok'], 'undo ' . $cutAt . ': recovered: ' . $recovered['message']); // Recovered.
        _g2mlSwAssertOld($setup, 'undo ' . $cutAt); // As before.
        _g2mlSwTidy($setup); // Tidy.
    }
});

test('#384 U7: two requests at once: while one holds the lock, an install, a rollback, a recovery and staging all wait', function (): void
{
    $setup = _g2mlSwPrepared(); // A prepared release.
    $paths = _g2mlSwPaths($setup); // The places.
    $asked = array(); // Pages asked.
    $other = fopen($paths['lock'], 'cb'); // Another request's handle on the lock.

    assert_true(flock($other, LOCK_EX | LOCK_NB), 'the other request holds the lock'); // Held.

    $install = _g2mlSwSwitch($setup, _g2mlSwProber($asked)); // Tried.
    assert_same('busy', $install['reason'], 'the install waits'); // Busy.
    assert_same(array(), $asked, 'no page was asked'); // Nothing done.

    $rollback = g2ml_updateRollback($setup['live'], $setup['context'], _g2mlSwProber($asked), _g2mlSwUrls()); // Tried.
    assert_same('busy', $rollback['reason'], 'a rollback waits'); // Busy.

    file_put_contents($paths['journal'], '{}'); // A journal, as if the other request were swapping.
    $recover = g2ml_switchRecover($setup['live']); // A page request meanwhile.
    assert_same('busy', $recover['reason'], 'a page request leaves a running swap alone'); // Busy.
    assert_false($recover['data']['acted'], 'and does nothing'); // Nothing.
    unlink($paths['journal']); // Gone again.

    $log    = array(); // Small downloads.
    $zipLog = array(); // Archive downloads.
    $stage  = g2ml_updateStageRelease(_g2mlStgOffer('1.0.1', 73), $setup['live'], $setup['context'], _g2mlStgFetcher($setup['small'], $log), _g2mlStgFileFetcher($setup['files'], $zipLog)); // U6 meanwhile.
    assert_same('busy', $stage['reason'], 'staging waits too'); // Busy.

    _g2mlSwAssertOld($setup, 'while the lock was held'); // Nothing changed.

    flock($other, LOCK_UN); // The other request ends.
    fclose($other); // Closed.

    assert_true(_g2mlSwSwitch($setup, _g2mlSwProber($asked))['ok'], 'afterwards the install works'); // Worked.
    _g2mlSwTidy($setup); // Tidy.
});

test('#384 U7: only staged.json names the release, and it is checked again: missing, changed, another copy or none is refused', function (): void
{
    $asked = array(); // Pages asked.

    // A folder that is gone.
    $setup = _g2mlSwPrepared(); // A prepared release.
    rename($setup['staged']['data']['staging'], $setup['staged']['data']['staging'] . '-moved'); // Moved away.
    $result = _g2mlSwSwitch($setup, _g2mlSwProber($asked)); // Tried.
    assert_same('staged-missing', $result['reason'], 'a missing folder is refused'); // Refused.
    _g2mlSwAssertOld($setup, 'missing folder'); // Nothing changed.
    _g2mlSwTidy($setup); // Tidy.

    // A file changed after it was prepared.
    $setup = _g2mlSwPrepared(); // A prepared release.
    file_put_contents($setup['staged']['data']['staging'] . '/_functions/environment.php', "<?php\n// Planted.\n"); // Changed.
    $result = _g2mlSwSwitch($setup, _g2mlSwProber($asked)); // Tried.
    assert_same('staged-changed', $result['reason'], 'a changed copy is refused'); // Refused.
    assert_contains('environment.php', implode(' ', $result['data']['problems']), 'the changed file is named'); // Named.
    _g2mlSwAssertOld($setup, 'changed copy'); // Nothing changed.
    _g2mlSwTidy($setup); // Tidy.

    // An extra file planted in it.
    $setup = _g2mlSwPrepared(); // A prepared release.
    file_put_contents($setup['staged']['data']['staging'] . '/Go2My.Link/public_html/shell.php', "<?php\n// Planted.\n"); // Planted.
    assert_same('staged-changed', _g2mlSwSwitch($setup, _g2mlSwProber($asked))['reason'], 'a planted file is refused'); // Refused.
    _g2mlSwAssertOld($setup, 'planted file'); // Nothing changed.
    _g2mlSwTidy($setup); // Tidy.

    // Its manifest altered (the signature no longer matches).
    $setup = _g2mlSwPrepared(); // A prepared release.
    file_put_contents($setup['staged']['data']['staging'] . '/release-manifest.json', str_replace('"1.0.1"', '"1.0.2"', $setup['release']['bytes'])); // Altered.
    assert_false(_g2mlSwSwitch($setup, _g2mlSwProber($asked))['ok'], 'an altered manifest is refused'); // Refused.
    _g2mlSwAssertOld($setup, 'altered manifest'); // Nothing changed.
    _g2mlSwTidy($setup); // Tidy.

    // staged.json names another copy, an odd folder, or nothing.
    $setup  = _g2mlSwPrepared(); // A prepared release.
    $paths  = _g2mlSwPaths($setup); // The places.
    $record = json_decode((string) file_get_contents($paths['record']), true); // The record.

    $other = $record; // Another copy's.
    $other['channel'] = 'beta'; // Not this one.
    file_put_contents($paths['record'], json_encode($other)); // Written.
    assert_same('staged-other-copy', _g2mlSwSwitch($setup, _g2mlSwProber($asked))['reason'], 'a release prepared for another copy is refused'); // Refused.

    $odd = $record; // An odd folder name.
    $odd['folder'] = '../../etc'; // Out of the folder.
    file_put_contents($paths['record'], json_encode($odd)); // Written.
    assert_same('staged-none', _g2mlSwSwitch($setup, _g2mlSwProber($asked))['reason'], 'an odd folder name is not trusted'); // Refused.

    unlink($paths['record']); // None.
    assert_same('staged-none', _g2mlSwSwitch($setup, _g2mlSwProber($asked))['reason'], 'no record, no install (a folder is never picked by its name)'); // Refused.

    assert_same(array(), $asked, 'no page was ever asked'); // Nothing done.
    _g2mlSwAssertOld($setup, 'odd records'); // Nothing changed.
    _g2mlSwTidy($setup); // Tidy.
});

test('#384 U7: a newer release that arrived meanwhile, or files that are not the running code, stop the install', function (): void
{
    $asked = array(); // Pages asked.
    $setup = _g2mlSwPrepared(); // A prepared release.

    _g2mlStgPut($setup['live'], '_functions/version.php', _g2mlSwVersionFile('1.0.0', 74)); // Another upload changed the code on disk.
    $setup['before'] = _g2mlStgSnapshot($setup['live']); // The copy now.
    assert_same('live-changed', _g2mlSwSwitch($setup, _g2mlSwProber($asked))['reason'], 'the code on disk must be the code running'); // Refused.

    $setup['context']['currentBuild'] = 74; // This request now runs build 74, so release build 73 is older.
    assert_same('build-not-newer', _g2mlSwSwitch($setup, _g2mlSwProber($asked))['reason'], 'an older release is never installed'); // Refused.

    _g2mlSwAssertOld($setup, 'newer code'); // Nothing changed.
    _g2mlSwTidy($setup); // Tidy.
});

test('#384 U7: a link in the live tree or in the work folder stops the install before anything changes', function (): void
{
    $asked = array(); // Pages asked.

    // A release folder that is a link.
    $setup = _g2mlSwPrepared(); // A prepared release.
    $away  = _g2mlStgTemp(); // Somewhere else.
    rename($setup['live'] . '/assets', $away . '/assets'); // Moved away...
    symlink($away . '/assets', $setup['live'] . '/assets'); // ...and linked back.
    $setup['before'] = _g2mlStgSnapshot($setup['live']); // The copy now.
    assert_same('live-link', _g2mlSwSwitch($setup, _g2mlSwProber($asked))['reason'], 'a release folder that is a link is refused'); // Refused.
    _g2mlSwAssertOld($setup, 'top link'); // Nothing changed.
    assert_true(is_file($away . '/assets/old.txt'), 'nothing was changed through the link'); // Untouched.
    _g2mlSwTidy($setup); // Tidy.
    _g2mlStgRm($away); // Tidy.

    // A link deep inside a release folder.
    $setup = _g2mlSwPrepared(); // A prepared release.
    symlink('/etc', $setup['live'] . '/Go2My.Link/public_html/etc'); // A link.
    $setup['before'] = _g2mlStgSnapshot($setup['live']); // The copy now.
    assert_same('carry-link', _g2mlSwSwitch($setup, _g2mlSwProber($asked))['reason'], 'a link inside the live tree is refused'); // Refused.
    _g2mlSwAssertOld($setup, 'deep link'); // Nothing changed.
    _g2mlSwTidy($setup); // Tidy.

    // The folder for kept releases is a link.
    $setup = _g2mlSwPrepared(); // A prepared release.
    $away  = _g2mlStgTemp(); // Somewhere else.
    symlink($away, _g2mlSwPaths($setup)['previous']); // _upgrade/previous is a link.
    $result = _g2mlSwSwitch($setup, _g2mlSwProber($asked)); // Tried.
    assert_same('previous-folder', $result['reason'], 'a link as the folder for kept releases is refused'); // Refused.
    assert_same(array(), _g2mlStgList($away), 'nothing was written through it'); // Untouched.
    assert_same($setup['before'], _g2mlStgSnapshot($setup['live']), 'the live copy is exactly as it was'); // As before.
    _g2mlStgRm($away); // Tidy.
    _g2mlSwTidy($setup); // Tidy.

    assert_same(array(), $asked, 'no page was ever asked'); // Nothing done.
});

test('#384 U7: server files the live site wrote after preparing are copied again; ones it removed are removed; rule files are never carried', function (): void
{
    $setup = _g2mlSwPrepared(); // A prepared release.
    $live  = $setup['live']; // The live copy.
    $asked = array(); // Pages asked.

    _g2mlStgPut($live, 'Go2My.Link/public_html/.well-known/acme-challenge/new-token', "a new certificate check\n"); // Written after preparing.
    _g2mlStgPut($live, 'Go2My.Link/public_html/error_log', "an old error\na new error\n"); // Grown.
    unlink($live . '/Go2My.Link/public_html/.htpasswd'); // Removed by the owner.
    _g2mlStgPut($live, 'Go2My.Link/public_html/.well-known/.htaccess', "AddHandler application/x-httpd-php .txt\n"); // A planted rule file.
    _g2mlStgPut($live, 'Go2My.Link/public_html/.well-known/.user.ini', "auto_prepend_file=/tmp/x\n"); // Another.

    $result = _g2mlSwSwitch($setup, _g2mlSwProber($asked, 500)); // A failed check first: the prepared copy and staged.json must still agree afterwards.
    assert_false($result['ok'], 'the failed check was put back'); // Reversed.

    $record = json_decode((string) file_get_contents(_g2mlSwPaths($setup)['record']), true); // staged.json now.
    $paths  = array(); // The carried paths it lists.

    foreach ($record['carried'] as $item) // Each one.
    {
        $paths[] = $item['path']; // Its path.
    }

    assert_true(in_array('Go2My.Link/public_html/.well-known/acme-challenge/new-token', $paths, true), 'staged.json lists the new file'); // Listed.
    assert_false(in_array('Go2My.Link/public_html/.htpasswd', $paths, true), 'and no longer lists the removed one'); // Not listed.

    $result = _g2mlSwSwitch($setup, _g2mlSwProber($asked)); // Installed.
    assert_true($result['ok'], 'installed: ' . $result['reason'] . ' ' . $result['message']); // Worked.

    assert_same("a new certificate check\n", (string) file_get_contents($live . '/Go2My.Link/public_html/.well-known/acme-challenge/new-token'), 'the new certificate check is in the new copy'); // Copied.
    assert_same("an old error\na new error\n", (string) file_get_contents($live . '/Go2My.Link/public_html/error_log'), 'the grown log is the latest'); // Copied.
    assert_false(file_exists($live . '/Go2My.Link/public_html/.htpasswd'), 'the removed file is not brought back'); // Gone.
    assert_false(file_exists($live . '/Go2My.Link/public_html/.well-known/.htaccess'), 'a rule file in a server folder is not carried'); // Not carried.
    assert_false(file_exists($live . '/Go2My.Link/public_html/.well-known/.user.ini'), 'nor a .user.ini'); // Not carried.

    $refused = $result['data']['late']['refusedPhp']; // Named.
    sort($refused); // A fixed order.
    assert_same(array('Go2My.Link/public_html/.well-known/.htaccess', 'Go2My.Link/public_html/.well-known/.user.ini'), $refused, 'both are named'); // Named.
    assert_true(is_file(_g2mlSwPaths($setup)['previous'] . '/' . $result['data']['previous'] . '/Go2My.Link/public_html/.well-known/.htaccess'), 'the old copy still has it, for a person to look at'); // Kept.

    assert_true(g2ml_updateIsRefusedCarryPath('Go2My.Link/public_html/.well-known/.HTACCESS'), 'in any capitals'); // Refused.
    assert_false(g2ml_updateIsRefusedCarryPath('Go2My.Link/.auth/.htaccess'), 'outside a web root it is carried as usual'); // Carried.

    _g2mlSwTidy($setup); // Tidy.
});

test('#384 U7: a hold someone else made stops the install; a swap\'s own stale hold does not', function (): void
{
    $setup = _g2mlSwPrepared(); // A prepared release.
    $paths = _g2mlSwPaths($setup); // The places.
    $asked = array(); // Pages asked.

    file_put_contents($paths['maintenance'], json_encode(array('until' => time() + 600, 'reason' => 'upgrade', 'started' => time()))); // The setup wizard is running steps.
    $setup['before'] = _g2mlStgSnapshot($setup['live']); // The copy now.
    assert_same('site-held', _g2mlSwSwitch($setup, _g2mlSwProber($asked))['reason'], 'the wizard\'s hold stops the install'); // Refused.
    assert_same($setup['before'], _g2mlStgSnapshot($setup['live']), 'and its hold is left as it was'); // Untouched.

    file_put_contents($paths['maintenance'], json_encode(array('until' => time() + 600, 'reason' => 'update-switch', 'started' => time()))); // A swap's own, left over.
    assert_true(_g2mlSwSwitch($setup, _g2mlSwProber($asked))['ok'], 'a swap\'s own stale hold is taken over'); // Worked.
    assert_false(file_exists($paths['maintenance']), 'and lifted afterwards'); // Open.

    _g2mlSwTidy($setup); // Tidy.
});

test('#384 U7: a damaged journal moves nothing, is set aside once, and blocks new swaps until a person removes it', function (): void
{
    $setup = _g2mlSwPrepared(); // A prepared release.
    $paths = _g2mlSwPaths($setup); // The places.
    $asked = array(); // Pages asked.

    foreach (array('not json', json_encode(array('schema' => 1, 'id' => '0123456789abcdef', 'kind' => 'switch', 'state' => 'switching', 'in' => '../../etc', 'out' => 'previous/1.0.0-build72-aaaaaaaa', 'items' => array(), 'from' => array('version' => '1.0.0', 'build' => 72), 'to' => array('version' => '1.0.1', 'build' => 73), 'maintenance' => '', 'hatch' => '', 'stamp' => false))) as $bad) // Unreadable, and a journal pointing out of the folder.
    {
        file_put_contents($paths['journal'], $bad); // Written.

        $recovered = g2ml_switchRecover($setup['live']); // The next request.
        assert_same('journal-damaged', $recovered['reason'], 'it is not acted on'); // Refused.
        assert_false($recovered['data']['acted'], 'nothing is moved'); // Nothing.
        assert_false(file_exists($paths['journal']), 'it is set aside'); // Set aside.
        assert_same(array('acted' => false), g2ml_switchRecover($setup['live'])['data'], 'so the next request does not see it again'); // Once.

        $result = _g2mlSwSwitch($setup, _g2mlSwProber($asked)); // Tried.
        assert_same('journal-damaged', $result['reason'], 'no new install starts while it is kept'); // Refused.

        foreach (g2ml_switchDamagedJournals($paths) as $name) // A person looked, and removed it.
        {
            unlink($paths['work'] . '/' . $name); // Removed.
        }
    }

    assert_same(array(), $asked, 'no page was ever asked'); // Nothing done.
    _g2mlSwAssertOld($setup, 'damaged journals'); // Nothing changed.
    assert_true(_g2mlSwSwitch($setup, _g2mlSwProber($asked))['ok'], 'once removed, the install works'); // Worked.

    _g2mlSwTidy($setup); // Tidy.
});

test('#384 U7: staging (U6) refuses to start while a swap is unfinished', function (): void
{
    $setup = _g2mlSwPrepared(); // A prepared release.
    $paths = _g2mlSwPaths($setup); // The places.
    $asked = array(); // Pages asked.

    $cut = _g2mlSwSwitch($setup, _g2mlSwProber($asked), array('afterStep' => function (string $where, int $index): bool
    {
        return ($where !== 'forward' || $index < 3); // Dead after the third move.
    })); // Cut.
    assert_same('stopped', $cut['reason']); // Cut.

    $log    = array(); // Small downloads.
    $zipLog = array(); // Archive downloads.
    $stage  = g2ml_updateStageRelease(_g2mlStgOffer('1.0.1', 73), $setup['live'], $setup['context'], _g2mlStgFetcher($setup['small'], $log), _g2mlStgFileFetcher($setup['files'], $zipLog)); // U6.
    assert_same('switch-unfinished', $stage['reason'], 'staging waits for the swap to be put right'); // Refused.
    assert_same(array(), $log, 'nothing was downloaded'); // Nothing.

    assert_true(g2ml_switchRecover($setup['live'])['ok'], 'the next request puts it right'); // Recovered.
    _g2mlSwAssertOld($setup, 'after the cut'); // As before.
    assert_true(file_exists($paths['record']), 'staged.json still names the prepared copy'); // Kept.

    _g2mlSwTidy($setup); // Tidy.
});

// ============================================================================
// Rollback and the escape hatch
// ============================================================================

test('#384 U7: a rollback puts the kept release back exactly, once; it checks itself and is refused when the code changed', function (): void
{
    $setup  = _g2mlSwPrepared(); // A prepared release.
    $paths  = _g2mlSwPaths($setup); // The places.
    $asked  = array(); // Pages asked.
    $result = _g2mlSwSwitch($setup, _g2mlSwProber($asked)); // Installed.
    assert_true($result['ok'], 'installed'); // Worked.

    $newContext = $setup['context']; // The new code runs now.
    $newContext['currentVersion'] = '1.0.1'; // Its version.
    $newContext['currentBuild']   = 73; // Its build.

    $failed = g2ml_updateRollback($setup['live'], $newContext, _g2mlSwProber($asked, 500), _g2mlSwUrls()); // The old code's pages fail.
    assert_false($failed['ok'], 'a rollback whose check fails is put back'); // Reversed.
    assert_true($failed['data']['reversed'], 'and the new release is in place again'); // Reversed.
    _g2mlSwAssertNew($setup, 'after the failed rollback'); // New code.
    assert_true(is_file($setup['live'] . '/Go2My.Link/_admin/public_html' . $result['data']['hatch']['urlPath']), 'the escape hatch is still there'); // Kept.

    $done = g2ml_updateRollback($setup['live'], $newContext, _g2mlSwProber($asked), _g2mlSwUrls()); // Rolled back.
    assert_true($done['ok'], 'rolled back: ' . $done['reason'] . ' ' . $done['message']); // Worked.
    assert_same($setup['before'], _g2mlStgSnapshot($setup['live']), 'the live copy is exactly as before the install'); // As before.
    assert_false(file_exists($paths['maintenance']), 'maintenance mode is off'); // Open.
    assert_same(array(), _g2mlSwHatches($setup['live']), 'the escape hatch is gone from everywhere'); // Removed.
    assert_false(file_exists($paths['hatch']), 'and its record'); // Removed.
    assert_same('rollback', json_decode((string) file_get_contents($paths['last']), true)['kind'], 'the rollback is recorded'); // Recorded.
    assert_same('rollback-none', g2ml_updateRollback($setup['live'], $setup['context'], _g2mlSwProber($asked), _g2mlSwUrls())['reason'], 'a second rollback is refused'); // Once.
    assert_same(1, count(_g2mlStgList($paths['previous'])), 'the rolled-back release is kept until the next install'); // Kept.

    _g2mlSwTidy($setup); // Tidy.
});

test('#384 U7: a rollback is refused when the code on the server is no longer what the install put there', function (): void
{
    $setup = _g2mlSwPrepared(); // A prepared release.
    $asked = array(); // Pages asked.
    assert_true(_g2mlSwSwitch($setup, _g2mlSwProber($asked))['ok'], 'installed'); // Worked.

    _g2mlStgPut($setup['live'], '_functions/version.php', _g2mlSwVersionFile('1.0.2', 75)); // The GitHub upload brought something newer.
    $result = g2ml_updateRollback($setup['live'], $setup['context'], _g2mlSwProber($asked), _g2mlSwUrls()); // Tried.
    assert_same('live-changed', $result['reason'], 'refused'); // Refused.

    _g2mlSwTidy($setup); // Tidy.
});

test('#384 U7: a second install keeps only the newest previous release', function (): void
{
    $setup = _g2mlSwPrepared(); // Install 1.0.1.
    $paths = _g2mlSwPaths($setup); // The places.
    $asked = array(); // Pages asked.
    $first = _g2mlSwSwitch($setup, _g2mlSwProber($asked)); // Installed.
    assert_true($first['ok'], 'first install'); // Worked.

    // Prepare 1.0.2 build 74 on the copy now running 1.0.1 build 73.
    $release = _g2mlStgRelease($setup['work'], '1.0.2', 74, $setup['key']); // The next release.
    $urls    = _g2mlStgUrls('1.0.2', 74); // Its addresses.
    $context = $setup['context']; // The copy's facts.
    $context['currentVersion'] = '1.0.1'; // Now.
    $context['currentBuild']   = 73; // Now.

    $log    = array(); // Small downloads.
    $zipLog = array(); // Archive downloads.
    $staged = g2ml_updateStageRelease(_g2mlStgOffer('1.0.2', 74), $setup['live'], $context, _g2mlStgFetcher(array($urls['manifest'] => $release['bytes'], $urls['sig'] => $release['sig']), $log), _g2mlStgFileFetcher(array($urls['zip'] => (string) file_get_contents($release['zip'])), $zipLog)); // U6.
    assert_true($staged['ok'], 'the next release is prepared: ' . $staged['message']); // Prepared.

    $second = g2ml_updateSwitchToStaged($setup['live'], $context, _g2mlSwProber($asked), _g2mlSwUrls()); // Installed.
    assert_true($second['ok'], 'second install: ' . $second['reason'] . ' ' . $second['message']); // Worked.
    assert_same(array($second['data']['previous']), _g2mlStgList($paths['previous']), 'only the newest previous release is kept'); // One.
    assert_same(1, preg_match('/^1\.0\.1-build73-/', $second['data']['previous']), 'and it is 1.0.1'); // Which.
    assert_same(array(), _g2mlSwHatches($paths['previous']), 'the first install\'s hatch went with its release'); // Not live.

    _g2mlSwTidy($setup); // Tidy.
});

test('#384 U7: the escape hatch puts the previous version back without the new code, and removes itself', function (): void
{
    $setup  = _g2mlSwPrepared(); // A prepared release (its files hold none of the updater's code).
    $paths  = _g2mlSwPaths($setup); // The places.
    $asked  = array(); // Pages asked.
    $result = _g2mlSwSwitch($setup, _g2mlSwProber($asked)); // Installed.
    assert_true($result['ok'], 'installed'); // Worked.

    $hatch = $setup['live'] . '/Go2My.Link/_admin/public_html' . $result['data']['hatch']['urlPath']; // The hatch.
    assert_false(file_exists($setup['live'] . '/_functions/update_switch_core.php'), 'the new release holds no copy of the updater, so the hatch cannot be using it'); // Independent.

    $form = _g2mlSwRunPage($hatch, 'GET', array()); // Looked at.
    assert_contains('one-time code', $form, 'it shows a form'); // A form.
    assert_contains('<label for="code">', $form, 'with a label (accessible)'); // Labelled.
    assert_contains('method="post"', $form, 'sent by POST'); // POST.

    $wrong = _g2mlSwRunPage($hatch, 'POST', array('code' => str_repeat('0', 32))); // A wrong code.
    assert_contains('not right', $wrong, 'a wrong code changes nothing'); // Refused.
    _g2mlSwAssertNew($setup, 'after a wrong code'); // New code still.
    assert_same(1, json_decode((string) file_get_contents($paths['hatch']), true)['failures'], 'the wrong code is counted'); // Counted.

    $right = _g2mlSwRunPage($hatch, 'POST', array('code' => strtoupper($result['data']['hatch']['code']) . ' ')); // The right code (in capitals, with a space: forgiven).
    assert_contains('previous version is back', $right, 'the right code rolls back: ' . $right); // Done.
    assert_same($setup['before'], _g2mlStgSnapshot($setup['live']), 'the live copy is exactly as before the install'); // As before.
    assert_same(array(), _g2mlSwHatches($setup['live']), 'the hatch removed itself'); // Removed.
    assert_false(file_exists($paths['hatch']), 'with its record'); // Removed.
    assert_false(file_exists($paths['maintenance']), 'maintenance mode is off'); // Open.

    _g2mlSwTidy($setup); // Tidy.
});

test('#384 U7: the escape hatch removes itself after five wrong codes, after its hour, or when the site changed since', function (): void
{
    // Five wrong codes.
    $setup  = _g2mlSwPrepared(); // A prepared release.
    $paths  = _g2mlSwPaths($setup); // The places.
    $asked  = array(); // Pages asked.
    $result = _g2mlSwSwitch($setup, _g2mlSwProber($asked)); // Installed.
    $hatch  = $setup['live'] . '/Go2My.Link/_admin/public_html' . $result['data']['hatch']['urlPath']; // The hatch.

    for ($try = 1; $try <= 5; $try++) // Five wrong codes.
    {
        $output = _g2mlSwRunPage($hatch, 'POST', array('code' => 'guess' . $try)); // Guessed.
    }

    assert_contains('removed itself', $output, 'the fifth wrong code removes it'); // Said.
    assert_false(file_exists($hatch), 'the page is gone'); // Gone.
    assert_false(file_exists($paths['hatch']), 'and its record'); // Gone.
    _g2mlSwAssertNew($setup, 'after five wrong codes'); // Nothing rolled back.
    _g2mlSwTidy($setup); // Tidy.

    // After its hour.
    $setup  = _g2mlSwPrepared(); // A prepared release.
    $paths  = _g2mlSwPaths($setup); // The places.
    $result = _g2mlSwSwitch($setup, _g2mlSwProber($asked)); // Installed.
    $hatch  = $setup['live'] . '/Go2My.Link/_admin/public_html' . $result['data']['hatch']['urlPath']; // The hatch.
    $record = json_decode((string) file_get_contents($paths['hatch']), true); // Its record.
    $record['expires'] = time() - 1; // Its hour is over.
    file_put_contents($paths['hatch'], json_encode($record)); // Written.

    $output = _g2mlSwRunPage($hatch, 'POST', array('code' => $result['data']['hatch']['code'])); // Even the right code.
    assert_contains('stopped working', $output, 'it refuses after its hour'); // Refused.
    assert_false(file_exists($hatch), 'and removes itself'); // Gone.
    _g2mlSwAssertNew($setup, 'after the hour'); // Nothing rolled back.
    _g2mlSwTidy($setup); // Tidy.

    // The site changed since (a rollback from the dashboard came first).
    $setup  = _g2mlSwPrepared(); // A prepared release.
    $result = _g2mlSwSwitch($setup, _g2mlSwProber($asked)); // Installed.
    $hatch  = $setup['live'] . '/Go2My.Link/_admin/public_html' . $result['data']['hatch']['urlPath']; // The hatch.
    $page   = (string) file_get_contents($hatch); // The page, kept by the test as if it were still reachable.
    $newContext = $setup['context']; // The new code runs now.
    $newContext['currentVersion'] = '1.0.1'; // Its version.
    $newContext['currentBuild']   = 73; // Its build.
    assert_true(g2ml_updateRollback($setup['live'], $newContext, _g2mlSwProber($asked), _g2mlSwUrls())['ok'], 'rolled back from the dashboard'); // Worked.
    assert_false(file_exists($hatch), 'the rollback removed the page'); // Removed.

    file_put_contents($hatch, $page); // Put back by the test.
    $output = _g2mlSwRunPage($hatch, 'POST', array('code' => $result['data']['hatch']['code'])); // The hatch used afterwards.
    unlink($hatch); // The test's copy removed again.
    assert_contains('Not available', $output, 'it no longer works'); // Refused.
    assert_same($setup['before'], _g2mlStgSnapshot($setup['live']), 'and changed nothing'); // As before.
    _g2mlSwTidy($setup); // Tidy.
});

// ============================================================================
// Requests: the 503 after putting a swap right, and the real prober
// ============================================================================

test('#384 U7: every page entry point loads the guard before any shared folder, and the setup wizard and page_init.php put a swap right early', function (): void
{
    $web   = dirname(__DIR__, 2) . '/web/'; // The site's folder.
    $init  = (string) file_get_contents($web . '_includes/page_init.php'); // The shared page start.
    $setup = (string) file_get_contents($web . 'Go2My.Link/_admin/public_html/setup/index.php'); // The wizard.
    $guard = "require_once G2ML_ROOT . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php';"; // The line every entry point has.
    $found = 0; // Entry points checked.

    foreach (array('G2My.Link', 'Go2My.Link', 'Lnks.page') as $component) // Each component's folder.
    {
        $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web . $component, FilesystemIterator::SKIP_DOTS)); // Every file.

        foreach ($walk as $file) // Each one.
        {
            $source = (string) file_get_contents($file->getPathname()); // Its text.
            $define = strpos($source, "define('G2ML_ROOT'"); // Where it names the site's folder: an entry point.

            if ($file->getExtension() !== 'php' || $define === false) // Not an entry point.
            {
                continue; // Next.
            }

            $found++; // Counted.
            $name   = substr($file->getPathname(), strlen($web)); // Its path.
            $at     = strpos($source, $guard); // The guard.
            $loads  = preg_match_all('/^\s*require(_once)?\s+(G2ML_ROOT|dirname\(__DIR__)/m', $source, $all, PREG_OFFSET_CAPTURE, $define); // Every file it loads after that.

            assert_true($at !== false && $at > $define, $name . ' loads the guard after naming the site\'s folder'); // There.
            assert_true($loads >= 1 && $all[0][0][1] <= $at && $all[0][0][1] > $define, $name . ' loads the guard before any shared folder'); // First (the first load after naming the folder is the guard itself).
        }
    }

    assert_true($found >= 14, 'every entry point was checked (' . $found . ')'); // All of them.

    $hook = strpos($init, 'g2ml_switchRecoverForRequest(G2ML_ROOT)'); // page_init.php's own step.
    assert_true($hook !== false && $hook < strpos($init, "require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'environment.php'"), 'page_init.php puts a swap right before loading the rest of the site'); // Early.
    assert_false(str_contains($init, "'escape' . DIRECTORY_SEPARATOR . 'switch_core.php'"), 'page_init.php never loads the kept copy itself (the guard does, and stops the request)'); // Never.
    assert_true(strpos($setup, "'guard.php'") < strpos($setup, 'g2ml_switchRecoverForRequest($g2mlWebRoot)'), 'the setup wizard loads the guard first'); // First.
    assert_true(strpos($setup, 'g2ml_switchRecoverForRequest') < strpos($setup, "'wizard_access.php'"), 'and puts a swap right before loading its own files'); // Early.

    $core = (string) file_get_contents($web . '_functions/update_switch_core.php'); // The core.
    preg_match_all('/^\s*(require|include)(_once)?\b.*$/m', $core, $loads); // Every file it loads.
    assert_same(array("require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php'; // g2ml_serverLog()."), array_map('trim', $loads[0]), 'the core loads only the logger beside it'); // Nearly self-contained.
    assert_same(0, preg_match('/^\s*(require|include)(_once)?\b/m', (string) file_get_contents($web . '_functions/log_redaction.php')), 'and the logger loads nothing'); // Self-contained.
});

test('#384 U7: a swap cut off while _functions or _includes was moved out is put right by a real page entry point, which answers 503', function (): void
{
    $entry = (string) file_get_contents(dirname(__DIR__, 2) . '/web/G2My.Link/public_html/index.php'); // The real short-link entry point.

    foreach (array('_functions', '_includes') as $missing) // Each shared folder page_init.php needs.
    {
        $prepared = _g2mlSwPrepared('live', array('G2My.Link/public_html/index.php' => $entry)); // A prepared release, with the real entry point in the live copy.
        $asked    = array(); // Pages asked.
        $folder   = $prepared['live'] . '/' . $missing; // The folder that will be missing.
        $cut      = _g2mlSwSwitch($prepared, _g2mlSwProber($asked), array('afterStep' => function (string $where, int $index) use ($folder): bool
        {
            return ($where !== 'forward' || file_exists($folder)); // Dead as soon as the old one is out and the new one not yet in.
        })); // Cut.

        assert_same('stopped', $cut['reason'], $missing); // Cut.
        assert_false(file_exists($folder), 'the cut left no ' . $missing . ' folder in place'); // The hard case.
        assert_true(is_file($prepared['live'] . '/_upgrade/escape/guard.php'), 'the guard was written before anything moved'); // There.

        $server = _g2mlSwServer($prepared['live'] . '/G2My.Link/public_html'); // The short-link web folder, served as it is.

        if ($server === null) // Could not start a server here.
        {
            echo '  (part skipped: PHP\'s own web server could not be started, so the real entry point was NOT run)' . PHP_EOL; // Said.
            assert_true(g2ml_switchRecover($prepared['live'])['ok'], 'recovered directly instead'); // Recovered.
        }
        else // A server.
        {
            $first  = g2ml_updateHttpProbeWith('http://127.0.0.1:' . $server[1] . '/index.php', 'curl'); // The first request.
            $second = g2ml_updateHttpProbeWith('http://127.0.0.1:' . $server[1] . '/index.php', 'stream'); // The next one.
            proc_terminate($server[0]); // Stopped.

            assert_same(503, $first['status'], $missing . ': the request that put it right asks the visitor to try again'); // 503.
            assert_contains('try again', $first['body']); // Said.
            assert_false(503 === $second['status'] && str_contains($second['body'], 'try again'), $missing . ': the next request goes on to the page itself'); // Not held.
        }

        _g2mlSwAssertOld($prepared, 'after the web request (' . $missing . ')'); // Put right.
        _g2mlSwTidy($prepared); // Tidy.
    }
});

test('#384 U7: the guard does nothing while the shared folders are in place, and stops the request when they are not, even when another request is busy', function (): void
{
    $prepared = _g2mlSwPrepared(); // A prepared release.
    $paths    = _g2mlSwPaths($prepared); // The places.
    $asked    = array(); // Pages asked.
    $cut      = _g2mlSwSwitch($prepared, _g2mlSwProber($asked), array('afterStep' => function (string $where, int $index): bool
    {
        return ($where !== 'moved'); // Dead after every move, before the check: every folder is in place.
    })); // Cut.
    assert_same('stopped', $cut['reason']); // Cut.

    // The guard needs four shared files; this test copy's own are stand-ins.
    foreach (array('_functions/update_switch_core.php', '_functions/log_redaction.php', '_functions/request_input.php', '_includes/page_init.php') as $file) // Each one.
    {
        _g2mlStgPut($prepared['live'], $file, "<?php\n"); // In place.
    }

    $quiet = _g2mlSwRunPage($paths['guard'], 'GET', array()); // Loaded while the folders are in place.
    assert_same('', $quiet, 'the guard does nothing: page_init.php deals with it'); // Nothing.
    assert_true(file_exists($paths['journal']), 'and nothing was put right yet'); // Left.

    $other = fopen($paths['lock'], 'cb'); // Another request holds the lock.
    flock($other, LOCK_EX | LOCK_NB); // Held.
    unlink($prepared['live'] . '/_includes/page_init.php'); // A shared file missing now.
    $busy = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($paths['guard']) . ' 2>&1; echo "exit=$?"'); // Loaded while the folders are not in place.
    assert_contains('exit=75', (string) $busy, 'the request stops even though another request is busy'); // Stopped.
    assert_true(file_exists($paths['journal']), 'and the busy request is left alone'); // Left.
    flock($other, LOCK_UN); // Let go.
    fclose($other); // Closed.

    assert_true(g2ml_switchRecover($prepared['live'])['ok'], 'put right'); // Recovered.
    _g2mlSwTidy($prepared); // Tidy.
});

test('#384 U7: the real prober reports status codes, never follows a redirect, and works with curl and without', function (): void
{
    $folder = _g2mlStgTemp(); // A folder of its own.
    $router = $folder . '/router.php'; // The test's pages.
    file_put_contents($router, "<?php\n\$p = parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH);\nif (\$p === '/broken') { http_response_code(500); echo 'broken'; return true; }\nif (\$p === '/moved') { header('Location: /elsewhere', true, 302); return true; }\nif (\$p === '/big') { echo str_repeat('x', 600000); return true; }\necho 'fine';\nreturn true;\n"); // Four pages.

    $server = _g2mlSwServer($folder, $router); // Started.

    if ($server === null) // Could not start a server here.
    {
        echo '  (skipped: PHP\'s own web server could not be started here, so the real prober was NOT run)' . PHP_EOL; // Said.
        _g2mlStgRm($folder); // Tidy.
        return; // Nothing more.
    }

    $base = 'http://127.0.0.1:' . $server[1]; // The server.
    $ways = array('stream'); // PHP's own reader is always there.

    if (function_exists('curl_init')) // curl too.
    {
        $ways[] = 'curl'; // Both.
    }

    foreach ($ways as $how) // Each way.
    {
        $fine = g2ml_updateHttpProbeWith($base . '/', $how); // A page.
        assert_same(array('ok' => true, 'status' => 200, 'body' => 'fine', 'error' => ''), $fine, $how . ': a page'); // Answered.

        assert_same(500, g2ml_updateHttpProbeWith($base . '/broken', $how)['status'], $how . ': a broken page'); // 500.
        assert_false(g2ml_updateProbeAnswerIsGood(g2ml_updateHttpProbeWith($base . '/broken', $how)), $how . ': which fails the check'); // Bad.

        $moved = g2ml_updateHttpProbeWith($base . '/moved', $how); // A redirect.
        assert_same(302, $moved['status'], $how . ': the redirect is reported, not followed'); // 302.

        $big = g2ml_updateHttpProbeWith($base . '/big', $how); // A long page.
        assert_same(200, $big['status'], $how . ': a long page answers'); // 200.
        assert_true(strlen($big['body']) <= G2ML_UPDATE_PROBE_MAX_BYTES, $how . ': only its start is kept'); // Capped.
    }

    proc_terminate($server[0]); // Stopped.

    $none = g2ml_updateHttpProbeWith($base . '/', 'stream'); // Nobody there now.
    assert_false($none['ok'], 'no server, no answer'); // Failed.

    _g2mlStgRm($folder); // Tidy.
});

test('#384 U7: the status for the Updates screen says what is prepared, installed, kept and possible', function (): void
{
    $setup = _g2mlSwPrepared(); // A prepared release.
    $asked = array(); // Pages asked.

    $before = g2ml_updateSwitchStatus($setup['live'], time()); // Before.
    assert_same(array('version' => '1.0.1', 'build' => 73), $before['staged'], 'the prepared release'); // Prepared.
    assert_false($before['rollbackAvailable'], 'nothing to go back to yet'); // None.
    assert_false($before['inProgress'], 'nothing running'); // None.

    $result = _g2mlSwSwitch($setup, _g2mlSwProber($asked)); // Installed.
    $after  = g2ml_updateSwitchStatus($setup['live'], time()); // After.

    assert_same(null, $after['staged'], 'nothing prepared any more'); // None.
    assert_true($after['rollbackAvailable'], 'a rollback can be offered'); // Offered.
    assert_same($result['data']['hatch']['expires'], $after['hatchExpires'], 'the hatch\'s end is known'); // Known.
    assert_same('switch', $after['last']['kind'], 'the install is the last change'); // Last.

    _g2mlSwTidy($setup); // Tidy.
});

// ============================================================================
// Server files across a rollback, and swaps that cannot be put right
// ============================================================================

/** Prepare the same release again with U6 on a copy now running 1.0.0 build 72. */
function _g2mlSwPrepareAgain(array $setup): void
{
    $log    = array(); // Small downloads.
    $zipLog = array(); // Archive downloads.
    $staged = g2ml_updateStageRelease(_g2mlStgOffer($setup['version'], 73), $setup['live'], $setup['context'], _g2mlStgFetcher($setup['small'], $log), _g2mlStgFileFetcher($setup['files'], $zipLog)); // U6.

    assert_true($staged['ok'], 'prepared again: ' . $staged['reason'] . ' ' . $staged['message']); // Prepared.
}

/** The context of a copy now running the installed release. */
function _g2mlSwNewContext(array $setup): array
{
    $context = $setup['context']; // The copy's facts.
    $context['currentVersion'] = '1.0.1'; // Its version.
    $context['currentBuild']   = 73; // Its build.

    return $context; // The facts.
}

/** The one kept release whose name starts with a version, or ''. */
function _g2mlSwKept(array $setup, string $version): string
{
    foreach (_g2mlStgList(_g2mlSwPaths($setup)['previous']) as $name) // Each kept release.
    {
        if (str_starts_with($name, $version . '-build')) // This version.
        {
            return _g2mlSwPaths($setup)['previous'] . '/' . $name; // Its folder.
        }
    }

    return ''; // None.
}

test('#384 U7: server files written after an install come back with a rollback, and survive the next install (scenario A)', function (): void
{
    $setup = _g2mlSwPrepared(); // A prepared release.
    $live  = $setup['live']; // The live copy.
    $paths = _g2mlSwPaths($setup); // The places.
    $asked = array(); // Pages asked.

    assert_true(_g2mlSwSwitch($setup, _g2mlSwProber($asked))['ok'], 'installed'); // Worked.

    _g2mlStgPut($live, 'Go2My.Link/public_html/.well-known/acme-challenge/after-install', "written after the install\n"); // A new server file.
    _g2mlStgPut($live, 'Go2My.Link/public_html/.htpasswd', "user:new-hash\n", 0640); // A changed one.
    touch($live . '/Go2My.Link/public_html/.htpasswd', time() + 60); // Clearly newer.
    unlink($live . '/Go2My.Link/public_html/error_log'); // One removed by the owner.

    $back = g2ml_updateRollback($live, _g2mlSwNewContext($setup), _g2mlSwProber($asked), _g2mlSwUrls()); // Rolled back.
    assert_true($back['ok'], 'rolled back: ' . $back['reason'] . ' ' . $back['message']); // Worked.
    assert_same("<?php\n// Old code.\n", (string) file_get_contents($live . '/Go2My.Link/public_html/index.php'), 'the old code is back'); // Old.
    assert_same("written after the install\n", (string) file_get_contents($live . '/Go2My.Link/public_html/.well-known/acme-challenge/after-install'), 'the new server file came back with it'); // Carried.
    assert_same("user:new-hash\n", (string) file_get_contents($live . '/Go2My.Link/public_html/.htpasswd'), 'the changed one too, not the older copy'); // Newer.
    assert_same('640', decoct(fileperms($live . '/Go2My.Link/public_html/.htpasswd') & 0777), 'with its permissions'); // Kept.
    assert_false(file_exists($live . '/Go2My.Link/public_html/error_log'), 'the removed one does not come back'); // Not back.

    $aside = glob($paths['kept'] . '/rollback-*/Go2My.Link/public_html/error_log'); // Where the older copy went.
    assert_same(1, count($aside), 'its older copy is kept aside in _upgrade/kept-server-files, not deleted'); // Kept.

    _g2mlSwPrepareAgain($setup); // The same release prepared again.
    $again = _g2mlSwSwitch($setup, _g2mlSwProber($asked)); // Installed again.
    assert_true($again['ok'], 'installed again: ' . $again['reason'] . ' ' . $again['message']); // Worked.
    assert_same("written after the install\n", (string) file_get_contents($live . '/Go2My.Link/public_html/.well-known/acme-challenge/after-install'), 'the server file survives the next install'); // Survives.
    assert_same("user:new-hash\n", (string) file_get_contents($live . '/Go2My.Link/public_html/.htpasswd'), 'and so does the change'); // Survives.
    assert_same(1, count(_g2mlStgList($paths['previous'])), 'one kept release, as before'); // One.

    _g2mlSwTidy($setup); // Tidy.
});

test('#384 U7: the escape hatch brings server files written after the install back too', function (): void
{
    $setup  = _g2mlSwPrepared(); // A prepared release.
    $live   = $setup['live']; // The live copy.
    $asked  = array(); // Pages asked.
    $result = _g2mlSwSwitch($setup, _g2mlSwProber($asked)); // Installed.
    assert_true($result['ok'], 'installed'); // Worked.

    _g2mlStgPut($live, 'Go2My.Link/public_html/.well-known/acme-challenge/after-install', "written after the install\n"); // A new server file.
    _g2mlStgPut($live, 'Go2My.Link/.auth/auth_creds.php', "<?php\n// changed after the install\n", 0600); // A changed one.

    $hatch  = $live . '/Go2My.Link/_admin/public_html' . $result['data']['hatch']['urlPath']; // The hatch.
    $output = _g2mlSwRunPage($hatch, 'POST', array('code' => $result['data']['hatch']['code'])); // Used.

    assert_contains('previous version is back', $output, 'rolled back: ' . $output); // Done.
    assert_same("<?php\n// Old code.\n", (string) file_get_contents($live . '/Go2My.Link/public_html/index.php'), 'the old code is back'); // Old.
    assert_same("written after the install\n", (string) file_get_contents($live . '/Go2My.Link/public_html/.well-known/acme-challenge/after-install'), 'the new server file came back with it'); // Carried.
    assert_same("<?php\n// changed after the install\n", (string) file_get_contents($live . '/Go2My.Link/.auth/auth_creds.php'), 'and the changed credentials include'); // Carried.

    _g2mlSwTidy($setup); // Tidy.
});

test('#384 U7: a kept release is never removed with server files that exist nowhere else', function (): void
{
    $setup = _g2mlSwPrepared('live', array('Go2My.Link/public_html/.well-known/.htaccess' => "# planted\n")); // A rule file that is never carried.
    $paths = _g2mlSwPaths($setup); // The places.
    $asked = array(); // Pages asked.

    assert_true(_g2mlSwSwitch($setup, _g2mlSwProber($asked))['ok'], 'installed'); // Worked.
    $first = _g2mlSwKept($setup, '1.0.0'); // The kept release.
    assert_true(is_file($first . '/Go2My.Link/public_html/.well-known/.htaccess'), 'only the kept release has the rule file'); // There.

    $back = g2ml_updateRollback($setup['live'], _g2mlSwNewContext($setup), _g2mlSwProber($asked), _g2mlSwUrls()); // Rolled back.
    assert_true($back['ok'], 'rolled back: ' . $back['message']); // Worked.
    _g2mlSwPrepareAgain($setup); // Prepared again.
    assert_true(_g2mlSwSwitch($setup, _g2mlSwProber($asked))['ok'], 'installed again'); // Worked (the rolled-back release is removed now).

    $kept = glob($paths['kept'] . '/*/Go2My.Link/public_html/.well-known/.htaccess'); // Kept aside.
    assert_true(count($kept) >= 1, 'the file was kept in _upgrade/kept-server-files before its release was removed'); // Kept.

    // A kept release that does not say where its server files are is never removed.
    $odd = $paths['previous'] . '/0.9.0-build70-aaaaaaaa'; // Made by hand, say.
    mkdir($odd . '/Go2My.Link', 0700, true); // A folder.
    file_put_contents($odd . '/release.json', '{"version":"0.9.0","build":70}'); // No server items.
    g2ml_switchRemoveOtherPrevious($paths, basename(_g2mlSwKept($setup, '1.0.0'))); // Tidied.
    assert_true(is_dir($odd), 'it is left for a person'); // Kept.

    _g2mlSwTidy($setup); // Tidy.
});

test('#384 U7: a swap that cannot be put right is tried three times, then set aside, the site opened again, and the escape hatch can finish it later', function (): void
{
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) // The superuser ignores permissions.
    {
        echo '  (skipped: running as root, so permissions cannot stop a move)' . PHP_EOL; // Said.
        return; // Nothing to test.
    }

    $setup  = _g2mlSwPrepared(); // A prepared release.
    $paths  = _g2mlSwPaths($setup); // The places.
    $asked  = array(); // Pages asked.
    $locked = ''; // The outgoing folder, once made read-only.
    $result = _g2mlSwSwitch($setup, _g2mlSwProber($asked, 500), array('afterStep' => function (string $where, int $index) use ($setup, &$locked): bool
    {
        if ($where === 'moved') // Every move done, before the check.
        {
            $locked = _g2mlSwKept($setup, '1.0.0'); // The outgoing folder.
            chmod($locked, 0500); // Nothing can be moved out of it.
        }

        return true; // Carry on.
    })); // The check fails, and the old folders cannot be put back.

    assert_same('self-check', $result['reason'], 'the check failed'); // Why.
    assert_false($result['data']['reversed'], 'and putting back failed'); // Stuck.

    for ($try = 1; $try <= 2; $try++) // Two more requests.
    {
        $again = g2ml_switchRecover($setup['live']); // A page request.
        assert_false($again['ok'], 'try ' . $try . ' fails'); // Fails.
        assert_true(file_exists($paths['journal']), 'try ' . $try . ': the journal is still there'); // Kept.
        assert_true(file_exists($paths['maintenance']), 'try ' . $try . ': the site is still closed'); // Closed.
    }

    $last = g2ml_switchRecover($setup['live']); // The third request.
    assert_same('recovery-gave-up', $last['reason'], 'the third try gives up'); // Gave up.
    assert_false(file_exists($paths['journal']), 'the journal is set aside'); // Aside.
    assert_same(1, count(g2ml_switchDamagedJournals($paths)), 'under a name of its own'); // Named.
    assert_false(file_exists($paths['maintenance']), 'the site is open again'); // Open.
    assert_same('set-aside', json_decode((string) file_get_contents($paths['attempt']), true)['outcome'], 'the Updates screen can say so'); // Recorded.
    assert_same(array('acted' => false), g2ml_switchRecover($setup['live'])['data'], 'later requests are not held up'); // Free.
    assert_same('journal-damaged', _g2mlSwSwitch($setup, _g2mlSwProber($asked))['reason'], 'no new install starts meanwhile'); // Blocked.

    chmod($locked, 0700); // A person fixed the cause.
    $retried = g2ml_switchRetrySetAside($setup['live']); // What the escape hatch does first.
    assert_true($retried['ok'], 'tried again, it is put right: ' . $retried['message']); // Done.
    _g2mlSwAssertOld($setup, 'after trying again'); // As before.
    assert_same(array(), g2ml_switchDamagedJournals($paths), 'nothing is left set aside'); // Clear.

    _g2mlSwTidy($setup); // Tidy.
});

test('#384 U7: a rollback stuck part-way is finished by the escape hatch once the cause is fixed, which then rolls back', function (): void
{
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) // The superuser ignores permissions.
    {
        echo '  (skipped: running as root, so permissions cannot stop a move)' . PHP_EOL; // Said.
        return; // Nothing to test.
    }

    $setup   = _g2mlSwPrepared(); // A prepared release.
    $paths   = _g2mlSwPaths($setup); // The places.
    $asked   = array(); // Pages asked.
    $install = _g2mlSwSwitch($setup, _g2mlSwProber($asked)); // Installed.
    assert_true($install['ok'], 'installed'); // Worked.

    $locked = ''; // The rollback's outgoing folder, once made read-only.
    $back   = g2ml_updateRollback($setup['live'], _g2mlSwNewContext($setup), _g2mlSwProber($asked, 500), _g2mlSwUrls(), array('afterStep' => function (string $where, int $index) use ($setup, &$locked): bool
    {
        if ($where === 'moved') // Every move done, before the check.
        {
            $locked = _g2mlSwKept($setup, '1.0.1'); // The rollback's outgoing folder.
            chmod($locked, 0500); // Nothing can be moved out of it.
        }

        return true; // Carry on.
    })); // The check fails, and putting back fails.
    assert_false($back['ok'], 'the rollback failed'); // Failed.

    for ($try = 1; $try <= 3; $try++) // Three page requests.
    {
        g2ml_switchRecover($setup['live']); // Tried.
    }

    assert_same(1, count(g2ml_switchDamagedJournals($paths)), 'it was set aside'); // Aside.
    chmod($locked, 0700); // A person fixed the cause.

    $hatch  = $setup['live'] . '/Go2My.Link/_admin/public_html' . $install['data']['hatch']['urlPath']; // The hatch (in the folder of whichever release is live now).

    if (!is_file($hatch)) // The newer release's folder is not live now.
    {
        $hatch = _g2mlSwKept($setup, '1.0.1') . '/Go2My.Link/_admin/public_html' . $install['data']['hatch']['urlPath']; // Run from where it is (as if it were reachable).
    }

    $output = _g2mlSwRunPage($hatch, 'POST', array('code' => $install['data']['hatch']['code'])); // Used.
    assert_contains('previous version is back', $output, 'the hatch finished the stuck job and rolled back: ' . $output); // Done.
    assert_same($setup['before'], _g2mlStgSnapshot($setup['live']), 'the live copy is exactly as before the install'); // As before.
    assert_same(array(), g2ml_switchDamagedJournals($paths), 'nothing is left set aside'); // Clear.

    _g2mlSwTidy($setup); // Tidy.
});

test('#384 U7: a rollback is refused while someone else holds the site in maintenance mode', function (): void
{
    $setup = _g2mlSwPrepared(); // A prepared release.
    $paths = _g2mlSwPaths($setup); // The places.
    $asked = array(); // Pages asked.
    assert_true(_g2mlSwSwitch($setup, _g2mlSwProber($asked))['ok'], 'installed'); // Worked.

    file_put_contents($paths['maintenance'], json_encode(array('until' => time() + 600, 'reason' => 'upgrade', 'started' => time()))); // The setup wizard is running steps.
    $back = g2ml_updateRollback($setup['live'], _g2mlSwNewContext($setup), _g2mlSwProber($asked), _g2mlSwUrls()); // Tried.

    assert_same('site-held', $back['reason'], 'refused'); // Refused.
    _g2mlSwAssertNew($setup, 'after the refused rollback'); // Nothing changed.
    assert_same('upgrade', json_decode((string) file_get_contents($paths['maintenance']), true)['reason'], 'and the wizard\'s hold is left as it was'); // Untouched.
    assert_false(file_exists($paths['journal']), 'no journal was left'); // Closed.

    _g2mlSwTidy($setup); // Tidy.
});
