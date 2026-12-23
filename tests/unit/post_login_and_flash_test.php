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
 * 🧪 Check — sign-in redirects and one-time messages (#281)
 * ============================================================================
 *
 * g2ml_safePostLoginRedirect() decides where someone goes after signing in.
 * It must accept a path on this site and a full dashboard address, and refuse
 * everything that could send the person to another site.
 *
 * g2ml_flashSet() / g2ml_flashTake() carry the homepage's no-JavaScript
 * shorten result in the session, because reading it from the address let
 * anyone put their own text and link on our homepage.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 1) . '/../web/_functions/security.php';
require_once dirname(__DIR__, 1) . '/../web/_functions/session.php';

// Accepted paths on this site and dashboard addresses must come back unchanged.
test('post-login redirect: paths on this site and dashboard addresses are accepted', function (): void
{
    // The values that should be accepted.
    $accepted = array(
        '/',
        '/links',
        '/invite?token=abc123',
        'https://admin.go2my.link/',
        'https://admin.go2my.link/links?filter=active',
    );

    // Each value must be returned exactly as it was given.
    foreach ($accepted as $value)
    {
        assert_same($value, g2ml_safePostLoginRedirect($value), 'Should be accepted: ' . $value);
    }
});

// Anything that could send the person to another site must be refused.
test('post-login redirect: anything that could leave our sites is refused', function (): void
{
    // The values that should be refused: other sites, tricks with slashes, line breaks and odd schemes.
    $refused = array(
        '',
        '//evil.com',
        '/\\evil.com',
        "/\t/evil.com",
        "/links\r\nSet-Cookie: x=1",
        'https://evil.com/',
        'http://admin.go2my.link/',
        'https://admin.go2my.link.evil.com/',
        'https://admin.go2my.link@evil.com/',
        'https://admin.go2my.link:8443/',
        'https://user:pass@admin.go2my.link/',
        'https://ADMIN.go2my.link/',
        'https://admin.go2my.link\\@evil.com/',
        'https://evil.com/https://admin.go2my.link/',
        'javascript:alert(1)',
        'links',
    );

    // Each refused value must come back as an empty string.
    foreach ($refused as $value)
    {
        assert_same('', g2ml_safePostLoginRedirect($value), 'Should be refused: ' . json_encode($value));
    }
});

// A one-time message can be read once; the second read finds nothing.
test('flash: a message is read once, then gone; a missing message is an empty string', function (): void
{
    // Keep the real session and use an empty one for this test.
    $savedSession = $_SESSION;
    $_SESSION     = array();

    // Store a message under a name.
    g2ml_flashSet('shorten_error', 'Please enter a web address.');

    // The first read gives the message; the next reads give an empty string.
    assert_same('Please enter a web address.', g2ml_flashTake('shorten_error'), 'First read returns the message');
    assert_same('', g2ml_flashTake('shorten_error'), 'Second read returns nothing');
    assert_same('', g2ml_flashTake('never_set'), 'An unknown key returns nothing');

    // Put the real session back.
    $_SESSION = $savedSession;
});

// The homepage source must not read the shorten result from the address.
test('homepage: the shorten result is never read from the address (#281)', function (): void
{
    // Read the homepage source text.
    $source = file_get_contents(dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/pages/home.php');
    assert_true($source !== false, 'Could not read home.php');

    // Neither the "created" nor the "error" value may be read from the address.
    assert_false(strpos((string) $source, "\$_GET['created']") !== false, "home.php must not read \$_GET['created']");
    assert_false(strpos((string) $source, "\$_GET['error']") !== false, "home.php must not read \$_GET['error']");
});

// The sign-in page, the dashboard sign-in check and .htaccess must contain the safe-redirect code.
test('post-login redirect: the login page, the dashboard sign-in check and .htaccess use the #281 protections', function (): void
{
    // The repository folder and the text each file must contain.
    $repository = dirname(__DIR__, 2);
    $checks     = array(
        'web/Go2My.Link/public_html/pages/login/index.php' => array(
            'g2ml_safePostLoginRedirect(g2ml_sanitiseInput($_GET[\'redirect\']))',
            'g2ml_safePostLoginRedirect($_POST[\'redirect\'])',
        ),
        'web/_functions/auth.php' => array(
            // This copy's own dashboard and sign-in page since #158 (the live
            // ones on the live site, unchanged).
            '$redirectURL = $dashboardAddress . $redirectURL;',
            '$dashboardAddress = g2ml_currentSiteURL(\'admin\', \'\');',
            '$loginAddress     = g2ml_currentSiteURL(\'main\', \'/login\');',
        ),
        'web/Go2My.Link/public_html/.htaccess' => array(
            'RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]',
        ),
    );

    // Read each file and look for its fragments.
    foreach ($checks as $file => $fragments)
    {
        // Load the file.
        $source = file_get_contents($repository . '/' . $file);
        assert_true($source !== false, 'Could not read ' . $file);

        // Each fragment must appear in the file.
        foreach ($fragments as $fragment)
        {
            assert_true(strpos((string) $source, $fragment) !== false, $file . ' should contain: ' . $fragment);
        }
    }
});
