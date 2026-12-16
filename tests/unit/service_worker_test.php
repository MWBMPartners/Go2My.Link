<?php
/**
 * Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * ============================================================================
 * 🧪 Check — service workers cache static files only (#283, #213)
 * ============================================================================
 *
 * The old workers saved every page they fetched, including sign-in pages,
 * one-time links with their token in the address and signed-in dashboard
 * pages, and precached "/", whose cookie banner issued a fresh form token.
 * This check reads all three workers (main site, dashboard, lnks.page) and
 * fails if:
 *   - the precache list holds anything but listed static files and the
 *     offline page,
 *     or names a file that does not exist in that web root;
 *   - the worker stores a response anywhere except the one static-file branch,
 *     or loses one of its guards: GET only, same site only, no query string,
 *     listed files only, /offline as the offline page, old caches deleted,
 *     fresh copies asked of the server rather than the browser's cache;
 *   - pages (navigation requests) are not sent to the network first;
 *   - the cache name is still the old "-v1" one, which held stored pages;
 *   - either /offline entry point loads the other site's web root instead of
 *     the shared page in web/_includes/ (the deploy copies the two web roots
 *     on different schedules), or the shared page shows a key name when a
 *     translation is missing (run in a child process with a stand-in __()).
 *
 * WHAT THIS CHECK CANNOT DO
 *
 * It reads the JavaScript as text; it does not run it in a browser. The
 * offline page check needs PHP's shell_exec(), which some hosts switch off.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * ============================================================================
 */

declare(strict_types=1);

/**
 * The quoted entries of a worker's STATIC_FILES list.
 *
 * @param  string $source
 * @return array<int, string>
 */
function _g2mlServiceWorkerTestStaticFiles(string $source): array
{
    $block = array();

    // Give back an empty list when the worker has no list of static files.
    if (preg_match('/const STATIC_FILES = \[(.*?)\];/s', $source, $block) !== 1)
    {
        return array();
    }

    // Pick out every quoted entry in the list.
    $entries = array();
    preg_match_all("/'([^']+)'/", $block[1], $entries);

    return $entries[1];
}

// Test: service workers: only static files and /offline are precached, and each exists (#283)
test('service workers: only static files and /offline are precached, and each exists (#283)', function (): void
{
    $roots = array('web/Go2My.Link/public_html', 'web/Go2My.Link/_admin/public_html', 'web/Lnks.page/public_html');

    // Go through each site's folder.
    foreach ($roots as $root)
    {
        $folder = dirname(__DIR__, 2) . '/' . $root;
        $source = (string) file_get_contents($folder . '/sw.js');
        $files  = _g2mlServiceWorkerTestStaticFiles($source);

        // The service worker must have a list of files to store ahead of time.
        assert_true(count($files) > 0, $root . '/sw.js has no STATIC_FILES list');

        // Go through each precached file.
        foreach ($files as $file)
        {
            if ($file === '/offline.html')
            {
                assert_true(is_file($folder . $file), $root . ' precaches /offline.html but has no such file');
                continue;
            }

            // Check the offline entry in the same way.
            if ($file === '/offline')
            {
                assert_true(is_file($folder . '/offline.php'), $root . ' precaches /offline but has no offline.php');
                continue;
            }

            // Check the results.
            assert_true(preg_match('#^/(css|js|icons|img)/[^?]+$|^/manifest\.json$#', $file) === 1, $root . '/sw.js precaches something that is not a static file: ' . $file);
            assert_true(is_file($folder . $file), $root . '/sw.js precaches a file that does not exist: ' . $file);
        }
    }
});

// Test: service workers: pages go to the network, only static files are stored, and the old cache is retired (#283)
test('service workers: pages go to the network, only static files are stored, and the old cache is retired (#283)', function (): void
{
    $roots = array('web/Go2My.Link/public_html', 'web/Go2My.Link/_admin/public_html', 'web/Lnks.page/public_html');

    // Go through each site's worker.
    foreach ($roots as $root)
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $root . '/sw.js');

        // The service worker must store responses only in the static-file branch, store files ahead of time only at install, and handle pages separately.
        assert_same(1, substr_count($source, '.put('), $root . '/sw.js should store responses in exactly one place (the static-file branch)');
        assert_same(1, substr_count($source, '.addAll('), $root . '/sw.js should precache in exactly one place (install)');
        assert_same(0, substr_count($source, '.add('), $root . '/sw.js should not add single responses to the cache');
        assert_true(strpos($source, "request.mode === 'navigate'") !== false, $root . '/sw.js should handle pages separately');

        // The main site and dashboard print their offline page with PHP at
        // /offline. lnks.page uses a plain English file, which leaves the name
        // "offline" free for a LinksPage.
        $offlinePage = '/offline';

        // Use the plain file for the offline page on the Lnks.Page site.
        if ($root === 'web/Lnks.page/public_html')
        {
            $offlinePage = '/offline.html';
        }

        // The pieces of text the worker must still hold, with what each does.
        $guards = array(
            "if (request.method !== 'GET')"                                  => 'only GET requests are handled',
            'if (url.origin !== self.location.origin)'                       => 'other sites are left alone',
            "if (url.search !== '' || STATIC_FILES.indexOf(url.pathname) === -1)" => 'query strings and unlisted files are left alone',
            "const OFFLINE_PAGE = '" . $offlinePage . "';"                   => 'the offline page is set',
            'return caches.delete(name);'                                    => 'old caches are deleted on activation',
            "new Request(path, { cache: 'reload' })"                         => 'install asks the server, not the browser cache',
            "fetch(request, { cache: 'no-cache' })"                          => 'the background refresh asks the server',
        );

        // Check the worker holds each of those pieces.
        foreach ($guards as $fragment => $meaning)
        {
            assert_true(strpos($source, $fragment) !== false, $root . '/sw.js has lost a guard (' . $meaning . '): ' . $fragment);
        }

        // The offline page must be stored ahead of time, and the old cache that held stored pages must be gone.
        assert_true(in_array($offlinePage, _g2mlServiceWorkerTestStaticFiles($source), true), $root . '/sw.js should precache ' . $offlinePage);
        assert_false(preg_match("/const CACHE_NAME = '[^']*-v1';/", $source) === 1, $root . '/sw.js still uses the old v1 cache, which held stored pages');
    }
});

// The Lnks.Page offline file is self-contained, with no scripts.
test('offline page: the lnks.page file is self-contained, with no scripts (#213)', function (): void
{
    $path = dirname(__DIR__, 2) . '/web/Lnks.page/public_html/offline.html';

    // Check the results.
    assert_true(is_file($path), 'web/Lnks.page/public_html/offline.html is missing');

    // Read the file's text.
    $source = (string) file_get_contents($path);

    // The offline page must be in English, say it is offline, offer a way to try again and run no script.
    assert_contains('<html lang="en-GB">', $source);
    assert_contains('<h1>You are offline</h1>', $source);
    assert_contains('<a href="/">Try again</a>', $source);
    assert_false(stripos($source, '<script') !== false, 'The offline page must run no script');
    assert_false(preg_match('#(src|href)="(https?:)?//#i', $source) === 1, 'The offline page must load nothing from other sites');
});

// Test: offline page: each /offline sets up its own site and prints the shared page (#283)
test('offline page: each /offline sets up its own site and prints the shared page (#283)', function (): void
{
    $entryPoints = array(
        'web/Go2My.Link/public_html/offline.php'        => "define('G2ML_COMPONENT',        'A');",
        'web/Go2My.Link/_admin/public_html/offline.php' => "define('G2ML_COMPONENT',        'Admin');",
    );

    // Go through each offline entry point.
    foreach ($entryPoints as $file => $componentLine)
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);

        // Check the results.
        assert_true(strpos($source, $componentLine) !== false, $file . ' should set its own component');
        assert_true(strpos($source, "'_includes' . DIRECTORY_SEPARATOR . 'offline_page.php'") !== false, $file . ' should print the shared offline page');
        assert_false(strpos($source, "'public_html' . DIRECTORY_SEPARATOR . 'offline.php'") !== false, $file . ' must not load the other web root (the two deploy on different schedules)');
    }
});

/**
 * Print web/_includes/offline_page.php in a clean child process, with a
 * stand-in __() that either translates (adds "T:" in front) or hands back
 * the key, as the real one does when a translation is missing.
 *
 * @param  bool $translationsMissing
 * @return string|null  The page, or null if the child failed.
 */
function _g2mlServiceWorkerTestOfflinePage(bool $translationsMissing): ?string
{
    $script  = '<?php' . "\n" . 'declare(strict_types=1);' . "\n";
    $script .= 'function __(string $key, array $replacements = []): string' . "\n" . '{' . "\n";

    // Make the stand-in translating function return the key or a marked key.
    if ($translationsMissing === true)
    {
        $script .= '    return $key;' . "\n";
    }
    else
    {
        $script .= '    return \'T:\' . $key;' . "\n";
    }

    // Close the function, then load the shared offline page and capture what it prints.
    $script .= '}' . "\n";
    $script .= 'ob_start();' . "\n";
    $script .= 'require ' . var_export(dirname(__DIR__, 2) . '/web/_includes/offline_page.php', true) . ';' . "\n";
    $script .= 'echo ob_get_clean();' . "\n";

    // Make a temporary file for the script.
    $tempFile = tempnam(sys_get_temp_dir(), 'g2ml_offline_');

    // Give back null when no temporary file could be made.
    if ($tempFile === false)
    {
        return null;
    }

    // Write the script to the file, run it and keep what it printed, then delete the file.
    file_put_contents($tempFile, $script);
    $output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tempFile) . ' 2>/dev/null');
    unlink($tempFile);

    // Give back null when the page did not print its heading.
    if (!is_string($output) || strpos($output, '<h1>') === false)
    {
        return null;
    }

    return $output;
}

// Test: offline page: a missing translation shows English, never a key name (#283)
test('offline page: a missing translation shows English, never a key name (#283)', function (): void
{
    $missing = _g2mlServiceWorkerTestOfflinePage(true);

    // When a translation is missing (the key comes back unchanged), the page must still run and show its English wording.
    assert_true($missing !== null, 'offline_page.php did not run in the child process');
    assert_contains('<h1>You are offline</h1>', (string) $missing);
    assert_contains('This page needs an internet connection. Check your connection, then try again.', (string) $missing);
    assert_contains('>Try again</a>', (string) $missing);
    assert_false(strpos((string) $missing, 'offline.title') !== false, 'The page shows a key name');

    // Run the page again with a translating function that translates.
    $translated = _g2mlServiceWorkerTestOfflinePage(false);

    // When the translations exist, the page must still run and show the translated wording.
    assert_true($translated !== null, 'offline_page.php did not run in the child process');
    assert_contains('<h1>T:offline.title</h1>', (string) $translated);
});
