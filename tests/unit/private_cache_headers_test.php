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
 * 🧪 Unit tests — which pages must not be stored by the browser (#213)
 * ============================================================================
 *
 * The decision itself (web/_functions/cache_headers.php), and a check that no
 * file under web/ replaces it with a weaker Cache-Control header. What a real
 * request is sent is tested in
 * tests/integration/private_cache_headers_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.0.0 — Launch Hardening (#213)
 * ============================================================================
 */

declare(strict_types=1);

// Find the cache header helper file.
$g2mlCacheHeadersFile = dirname(__DIR__, 2) . '/web/_functions/cache_headers.php';

// Load it when it exists; if it is missing, the tests below fail instead of the whole run stopping.
if (file_exists($g2mlCacheHeadersFile))
{
    require_once $g2mlCacheHeadersFile;
}

/**
 * The two headers every private page must carry.
 */
function g2mlCacheTest_private(): array
{
    return array('Cache-Control' => 'no-store, private', 'Pragma' => 'no-cache');
}

// A signed-in visitor gets the private headers on every component, including an unknown one.
test('cache headers (#213): a signed-in visitor is private on every component', function (): void
{
    foreach (array('A', 'B', 'C', 'Admin', '') as $component)
    {
        assert_same(g2mlCacheTest_private(), g2ml_privatePageCacheHeaders(true, $component), $component);
    }
});

// The dashboard (Admin component) is private even for a signed-out visitor.
test('cache headers (#213): the dashboard is private even when signed out', function (): void
{
    assert_same(g2mlCacheTest_private(), g2ml_privatePageCacheHeaders(false, 'Admin'));
});

// A public page for a signed-out visitor gets no extra headers, even when the address carries look-alike words.
test('cache headers (#213): a public page for a signed-out visitor is left alone', function (): void
{
    foreach (array('A', 'B', 'C', '') as $component)
    {
        assert_same(array(), g2ml_privatePageCacheHeaders(false, $component), $component);
    }

    // Addresses that merely mention a redirect or a code, but carry no real one-time token, are also left alone.
    foreach (array(array('route' => 'about'), array('redirect' => '/links'), array('redirect' => array('token=')), array('code' => 'abc')) as $query)
    {
        assert_same(array(), g2ml_privatePageCacheHeaders(false, 'A', $query), var_export($query, true));
    }
});

// An address that carries a one-time token or a forced-reset mark is private.
test('cache headers (#213): an address carrying a one-time token is private', function (): void
{
    $queries = array(
        array('route' => 'reset-password', 'token' => 'abc'),
        array('route' => 'verify-email', 'token' => ''),
        array('route' => 'invite', 'token' => array('abc')),
        array('route' => 'reset-password', 'forced' => '1'),
        array('route' => 'login', 'redirect' => '/invite?token=abc'),
    );

    // Every one of those addresses must get the private headers.
    foreach ($queries as $query)
    {
        assert_same(g2mlCacheTest_private(), g2ml_privatePageCacheHeaders(false, 'A', $query), var_export($query, true));
    }
});

test('cache headers (#213): no file under web/ sends a Cache-Control that lets a private answer be stored', function (): void
{
    // The only public values allowed: files anyone may keep, served by scripts
    // on the short-link domain that show nothing about the visitor.
    $publicFiles = array('G2My.Link/public_html/favicon.php', 'G2My.Link/public_html/robots.php');

    // Find every PHP file under web/, ready to read its Cache-Control headers.
    $web      = dirname(__DIR__, 2) . '/web';
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS));
    $checked  = 0;

    // Look at each PHP file in turn.
    foreach ($iterator as $file)
    {
        if ($file->getExtension() !== 'php')
        {
            continue;
        }

        // Work out the file's path inside web/, and find every Cache-Control header it sends.
        $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($web) + 1));
        $found    = preg_match_all('/header\(\s*[\'"]Cache-Control:\s*([^\'"]*)[\'"]/i', (string) file_get_contents($file->getPathname()), $matches);

        // Skip files that send no Cache-Control header at all.
        if ($found === false || $found === 0)
        {
            continue;
        }

        // Check each header found: the two public files may be cached for a day, all others must be private.
        foreach ($matches[1] as $value)
        {
            if (in_array($relative, $publicFiles, true))
            {
                assert_same('public, max-age=86400', $value, $relative);
            }
            elseif ($relative === '_includes/page_init.php')
            {
                // The start-up sends the same header session_start() would, when the main
                // site puts its session start off (#369). g2ml_sendPrivatePageCacheHeaders()
                // runs straight after and replaces it wherever a page must be private.
                assert_true($value === 'no-store, private' || $value === 'no-store, no-cache, must-revalidate', $relative);
            }
            else
            {
                assert_same('no-store, private', $value, $relative);
            }

            // Count each header checked.
            $checked++;
        }
    }

    // Make sure enough headers were found, so the scan cannot pass by finding nothing.
    assert_true($checked >= 7, 'Expected to find the downloads, the API and the public files');
});

// Check that the page start-up file sends the cache headers only after the session has started.
test('cache headers (#213): page_init sends them after session_start()', function (): void
{
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_includes/page_init.php');
    $start  = strpos($source, "    session_start();");
    $send   = strpos($source, "    g2ml_sendPrivatePageCacheHeaders();");

    // Both lines must exist, and the header call must come after session_start().
    assert_true($start !== false, 'session_start() not found');
    assert_true($send !== false, 'The headers are not sent');
    assert_true($send > $start, 'session_start() would replace the headers');
});
