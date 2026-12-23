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
 * 🧪 Unit tests — who sees the debug panel and error details (#319, D-011)
 * ============================================================================
 *
 * The database-free half. It checks the decision functions and the settings
 * that live in files a test web server does not read (.htaccess, .user.ini).
 * The end-to-end half is tests/integration/debug_access_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.0.0 — Launch Hardening (#319)
 * ============================================================================
 */

declare(strict_types=1);

// Work out where the debug-access code lives.
$g2mlDebugAccessFile = dirname(__DIR__, 2) . '/web/_functions/debug_access.php';

// Load it when it exists.
if (file_exists($g2mlDebugAccessFile))
{
    require_once $g2mlDebugAccessFile;
}

/**
 * The web roots that serve the application.
 *
 * @return array<int, string>
 */
function g2mlDebugUnitTest_webRoots(): array
{
    $web = dirname(__DIR__, 2) . '/web';

    return array(
        $web . '/Go2My.Link/public_html',
        $web . '/Go2My.Link/_admin/public_html',
        $web . '/G2My.Link/public_html',
        $web . '/Lnks.page/public_html',
    );
}

// Test: debug access (#319): test and local hosts want debug output; the live site only when asked
test('debug access (#319): test and local hosts want debug output; the live site only when asked', function (): void
{
    foreach (array('alpha', 'beta', 'rc', 'local') as $environment)
    {
        assert_true(g2ml_debugWanted($environment, null), $environment);
    }

    // Debug output is wanted only in a non-production setting, or when the value is exactly the text 'true'.
    assert_false(g2ml_debugWanted('production', null));
    assert_false(g2ml_debugWanted('production', '1'));
    assert_false(g2ml_debugWanted('production', array('true')));
    assert_true(g2ml_debugWanted('production', 'true'));
});

// Test: debug access (#319): with no sign-in session nobody counts as a global administrator
test('debug access (#319): with no sign-in session nobody counts as a global administrator', function (): void
{
    $saved = $_SESSION;

    // Start with an empty session: nobody is signed in, so there is no global administrator.
    try
    {
        $_SESSION = array();
        assert_same(0, g2ml_signedInGlobalAdminUID());

        // A role in the session proves nothing without a sign-in token.
        $_SESSION = array('user_uid' => 1, 'user_role' => 'GlobalAdmin');
        assert_same(0, g2ml_signedInGlobalAdminUID());

        // A session with a token that is not text proves nothing either.
        $_SESSION = array('user_uid' => 1, 'session_token' => array('x'), 'user_role' => 'GlobalAdmin');
        assert_same(0, g2ml_signedInGlobalAdminUID());
    }
    finally
    {
        $_SESSION = $saved;
    }
});

test('debug access (#319): nothing may be printed before debug mode has been decided', function (): void
{
    // The unit run never calls g2ml_applyDebugMode(), as an early error never would.
    assert_false(g2ml_debugOutputAllowed());
});

// Test: debug access (#319): the footer and the error page both ask before printing
test('debug access (#319): the footer and the error page both ask before printing', function (): void
{
    $web = dirname(__DIR__, 2) . '/web';

    // Both the page footer and the error handler must ask the debug check before printing anything.
    foreach (array('/_includes/footer.php', '/_functions/error_handler.php') as $file)
    {
        assert_contains('g2ml_debugOutputAllowed()', (string) file_get_contents($web . $file), $file);
    }
});

// Test: debug access (#319): bound query values are never recorded
test('debug access (#319): bound query values are never recorded', function (): void
{
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/db_query.php');

    // The query code must not keep the bound values.
    assert_true(strpos($source, "'params'   => \$params") === false, 'db_query.php still records bound values');
});

// Test: debug access (#319): every web root switches on-screen errors off for CGI and for Apache
test('debug access (#319): every web root switches on-screen errors off for CGI and for Apache', function (): void
{
    foreach (g2mlDebugUnitTest_webRoots() as $root)
    {
        assert_true(file_exists($root . '/.user.ini'), 'Missing ' . $root . '/.user.ini');

        $settings = parse_ini_file($root . '/.user.ini', false, INI_SCANNER_RAW);
        if (isset($settings['display_errors'])) // The file sets display_errors.
        {
            $displayErrors = $settings['display_errors']; // Use its value.
        }
        else // The file does not set it (or could not be read).
        {
            $displayErrors = null; // Nothing, which the check below rejects.
        }

        if (isset($settings['display_startup_errors'])) // The file sets display_startup_errors.
        {
            $displayStartupErrors = $settings['display_startup_errors']; // Use its value.
        }
        else // The file does not set it (or could not be read).
        {
            $displayStartupErrors = null; // Nothing, which the check below rejects.
        }

        // The values must be exactly Off.
        assert_same('Off', $displayErrors, $root);
        assert_same('Off', $displayStartupErrors, $root);

        // The Apache settings file must also switch errors off and hide the PHP version header.
        $htaccess = (string) file_get_contents($root . '/.htaccess');
        assert_contains('php_flag display_errors Off', $htaccess, $root);
        assert_contains('php_flag display_startup_errors Off', $htaccess, $root);
        assert_contains('Header unset X-Powered-By', $htaccess, $root);

        // .user.ini must not be downloadable.
        assert_contains('<FilesMatch "^\.">', $htaccess, $root);
    }
});

// Test: debug access (#319): every file that starts the application switches errors off first
test('debug access (#319): every file that starts the application switches errors off first', function (): void
{
    $checked = 0;

    // Look in every web root.
    foreach (g2mlDebugUnitTest_webRoots() as $root)
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

        // Check each file found.
        foreach ($files as $file)
        {
            $path = $file->getPathname();

            // Only PHP files outside the pages folder are checked.
            if (substr($path, -4) !== '.php' || strpos($path, '/pages/') !== false)
            {
                continue;
            }

            // Read the file's text.
            $source = (string) file_get_contents($path);

            // Only entry files that name their component or main-site endpoint are checked.
            if (preg_match("/^define\\('G2ML_COMPONENT'|^\\\$mainSite(Consent|Display)Endpoint/m", $source) !== 1)
            {
                continue;
            }

            // Find where errors are switched off and where the first file is loaded.
            $off     = strpos($source, "ini_set('display_errors', '0');");
            $matched = preg_match('/^[ \t]*require(_once)? /m', $source, $found, PREG_OFFSET_CAPTURE);

            // Errors must be switched off before anything is loaded; count the file as checked.
            assert_true($off !== false && $matched === 1 && $off < $found[0][1], $path . ' must switch errors off before it loads anything');
            $checked++;
        }
    }

    // Exactly the expected number of entry files must have been checked.
    assert_same(16, $checked);
});

// Test: debug access (#319): nothing turns on-screen errors on except the administrator check
test('debug access (#319): nothing turns on-screen errors on except the administrator check', function (): void
{
    $web   = dirname(__DIR__, 2) . '/web';
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS));
    $found = array();

    // Look at each file in the web folder.
    foreach ($files as $file)
    {
        $path = $file->getPathname();

        // Only PHP files outside the copied libraries are checked.
        if (substr($path, -4) !== '.php' || strpos($path, '/_libraries/') !== false)
        {
            continue;
        }

        // Remember any file that switches on-screen errors on.
        if (preg_match("/ini_set\\(\\s*'display(_startup)?_errors',\\s*'(?!0')/", (string) file_get_contents($path)) === 1)
        {
            $found[] = basename($path);
        }
    }

    // Only the debug-access file may switch them on.
    assert_same(array('debug_access.php'), $found);
});
