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
 * 🧪 Unit tests — when a session is started (#369, D-159)
 * ============================================================================
 *
 * Tests the pure rule g2ml_sessionStartDecision() and the session-file check
 * g2ml_sessionFileMayExist() in web/_functions/session.php. The rule says
 * whether a request starts its session at once, later (only if something
 * needs one) or never. A real browser round trip is covered by the integration
 * test tests/integration/session_only_when_needed_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #369
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/session.php';

// A visitor to the main site with nothing sent: the one case that waits.
test('session start: the main site waits when the browser sent nothing', function (): void
{
    $facts = ['apiOnly' => false, 'component' => 'A', 'adminArea' => false, 'sessionCookieUsable' => false, 'signInCookie' => false];

    // One decision, and its check.
    assert_same('later', g2ml_sessionStartDecision($facts), 'No cookies on the main site: wait');
});

// Every other site starts at once, as before.
test('session start: the dashboard, g2my.link and lnks.page start at once', function (): void
{
    $others = ['Admin', 'B', 'C', '', 'unknown'];

    // Each site other than the main one.
    foreach ($others as $component)
    {
        $facts = ['apiOnly' => false, 'component' => $component, 'adminArea' => false, 'sessionCookieUsable' => false, 'signInCookie' => false];

        // The decision for this site.
        assert_same('now', g2ml_sessionStartDecision($facts), 'Component "' . $component . '" is unchanged');
    }
});

// A dashboard page run from a main-site file.
test('session start: a dashboard page run from a main-site file starts at once', function (): void
{
    $facts = ['apiOnly' => false, 'component' => 'A', 'adminArea' => true, 'sessionCookieUsable' => false, 'signInCookie' => false];

    // The decision for a dashboard page.
    assert_same('now', g2ml_sessionStartDecision($facts), 'The dashboard flag wins');
});

// A visitor who already has a session.
test('session start: a usable session cookie starts at once', function (): void
{
    $facts = ['apiOnly' => false, 'component' => 'A', 'adminArea' => false, 'sessionCookieUsable' => true, 'signInCookie' => false];

    // The decision for a visitor with a session.
    assert_same('now', g2ml_sessionStartDecision($facts), 'The visitor has a session');
});

// The "keep me signed in" cookie needs a session to sign in again.
test('session start: the keep-me-signed-in cookie starts at once', function (): void
{
    $facts = ['apiOnly' => false, 'component' => 'A', 'adminArea' => false, 'sessionCookieUsable' => false, 'signInCookie' => true];

    // The decision for the sign-in cookie.
    assert_same('now', g2ml_sessionStartDecision($facts), 'The sign-in is rebuilt at once');
});

// The programming interface never starts one, whatever else is true.
test('session start: the programming interface never starts one', function (): void
{
    $facts = ['apiOnly' => true, 'component' => 'A', 'adminArea' => true, 'sessionCookieUsable' => true, 'signInCookie' => true];

    // The decision for the programming interface.
    assert_same('never', g2ml_sessionStartDecision($facts), 'The interface has no session');
});

// Missing facts count as "nothing sent", never as an error.
test('session start: missing facts are read as false or empty', function (): void
{
    assert_same('now', g2ml_sessionStartDecision([]), 'No component given: unchanged behaviour');
    assert_same('later', g2ml_sessionStartDecision(['component' => 'A']), 'Main site, nothing else known');
});

// The moved session-file check, including every "cannot tell" case.
test('session start: the session file check says "maybe" whenever it cannot tell', function (): void
{
    assert_true(g2ml_sessionFileMayExist('redis', '/nowhere', 'abc'), 'Another kind of storage'); // Cannot be told.
    assert_true(g2ml_sessionFileMayExist('files', '/no/such/folder/g2ml', 'abc'), 'A folder that cannot be seen');
    assert_false(g2ml_sessionFileMayExist('files', sys_get_temp_dir(), 'g2mlnosuchsession'), 'Seen, and not there');
    assert_false(g2ml_sessionFileMayExist('files', '2;' . sys_get_temp_dir(), 'a'), 'Too short for two levels');
    assert_false(g2ml_sessionFileMayExist('files', '1;0600;' . sys_get_temp_dir(), 'g2mlnosuchsession'), 'With a mode too');
});

// A file that is there is found.
test('session start: the session file check finds a file that is there', function (): void
{
    $folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml_sfme_' . bin2hex(random_bytes(4)); // A private folder.
    mkdir($folder, 0700, true); // Made.
    file_put_contents($folder . DIRECTORY_SEPARATOR . 'sess_abcdef', 'x'); // A stored session.

    // The two checks.
    assert_true(g2ml_sessionFileMayExist('files', $folder, 'abcdef'), 'The file is there');
    assert_false(g2ml_sessionFileMayExist('files', $folder, 'abcdeg'), 'A different number');

    unlink($folder . DIRECTORY_SEPARATOR . 'sess_abcdef'); // Removed.
    rmdir($folder); // Removed.
});

// Nothing deferred unless page_init says so.
test('session start: a start is not put off unless page_init.php said so', function (): void
{
    assert_false(g2ml_sessionDeferred(), 'Not deferred by default');
    assert_false(g2ml_sessionStartNow(), 'Nothing to start when not deferred and no session is active');
});

// The headers a put-off start sends are the ones PHP's own start would send.
test('session start: the put-off start sends the cache headers the host setting calls for', function (): void
{
    $now = 1800000000; // A fixed time.

    // The usual setting: nothing may be kept.
    $nocache = g2ml_sessionCacheHeaders('nocache', 180, $now, 1700000000);
    assert_same('no-store, no-cache, must-revalidate', $nocache['Cache-Control'], 'nocache');
    assert_same('no-cache', $nocache['Pragma'], 'nocache pragma');
    assert_same('Thu, 19 Nov 1981 08:52:00 GMT', $nocache['Expires'], 'nocache expiry');
    assert_false(isset($nocache['Last-Modified']), 'nocache has no Last-Modified');

    // A host set to let pages be kept.
    $public = g2ml_sessionCacheHeaders('public', 180, $now, 1700000000);
    assert_same('public, max-age=10800', $public['Cache-Control'], 'public');
    assert_same(gmdate('D, d M Y H:i:s', $now + 10800) . ' GMT', $public['Expires'], 'public expiry');
    assert_same(gmdate('D, d M Y H:i:s', 1700000000) . ' GMT', $public['Last-Modified'], 'public Last-Modified');

    // The two private ones.
    assert_same('private, max-age=600', g2ml_sessionCacheHeaders('private', 10, $now, null)['Cache-Control'], 'private');
    assert_false(isset(g2ml_sessionCacheHeaders('private_no_expire', 10, $now, null)['Expires']), 'private_no_expire has no Expires');

    // No limiter, no headers.
    assert_same([], g2ml_sessionCacheHeaders('', 180, $now, null), 'none');
});
