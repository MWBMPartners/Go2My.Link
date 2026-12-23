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
 * Unit tests — maintenance mode (#383 W5)
 * ============================================================================
 *
 * The rules of web/_functions/maintenance.php that need no database, the 503
 * page it shows, and the setup wizard's way back in, run as a browser would.
 * The pages over a web server are in tests/integration/maintenance_test.php.
 *
 * Helper names start g2ml_mu_.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (W5)
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/maintenance.php'; // Under test.
require_once dirname(__DIR__) . '/setup_wizard_harness.php'; // Runs the wizard's page.

/**
 * A temporary copy folder with its private folder.
 *
 * @return string
 */
function g2ml_mu_copy(): string
{
    $root = sys_get_temp_dir() . '/g2ml-mu-' . bin2hex(random_bytes(6)); // A new folder.
    mkdir($root . '/_auth_keys', 0700, true); // The private folder.

    return $root; // The copy.
}

test('maintenance: the file switches it on, and an end time switches it off again (D-127)', function (): void
{
    $root = g2ml_mu_copy(); // A copy.
    $path = g2ml_maintenanceFlagPath($root); // Its file.
    $now  = time(); // Now.

    assert_same('off', g2ml_maintenanceFlagState($path, $now)['state']); // No file.
    assert_true(g2ml_maintenanceStart($root, null, 'upgrade', 90, $now)); // Asked for 90 minutes.

    $state = g2ml_maintenanceFlagState($path, $now); // Read.
    assert_same('on', $state['state']); // Closed.
    assert_same($now + 1800, $state['until']); // Never more than 30.
    assert_same('0600', substr(sprintf('%o', fileperms($path)), -4)); // Private.
    assert_same('expired', g2ml_maintenanceFlagState($path, $now + 1800)['state']); // Run out.

    assert_true(g2ml_maintenanceStart($root, null, 'old-import', 0, $now)); // No end time.
    assert_same('on', g2ml_maintenanceFlagState($path, $now + 864000)['state']); // Still closed ten days on.

    g2ml_swh_remove($root); // Tidied.
});

test('maintenance: a damaged file, or a far-off end time, never keeps the site closed for ever', function (): void
{
    $root = g2ml_mu_copy(); // A copy.
    $path = g2ml_maintenanceFlagPath($root); // Its file.
    $now  = time(); // Now.

    foreach (array('', 'nonsense', '{"until":"soon","reason":"upgrade"}', '{"until":99999999999,"reason":"upgrade"}') as $text) // Each bad file.
    {
        file_put_contents($path, $text); // Written.
        touch($path, $now); // Aged now.

        assert_same('on', g2ml_maintenanceFlagState($path, $now)['state'], $text); // Closed at first.
        assert_same('expired', g2ml_maintenanceFlagState($path, $now + 1801)['state'], $text); // Not for ever.
    }

    g2ml_swh_remove($root); // Tidied.
});

test('maintenance: what the two settings say', function (): void
{
    assert_false(g2ml_maintenanceSettingState(false, 0, 100)['on']); // Off.
    assert_false(g2ml_maintenanceSettingState('0', 0, 100)['on']); // Off.
    assert_true(g2ml_maintenanceSettingState(true, 0, 100)['on']); // On, no end.
    assert_true(g2ml_maintenanceSettingState(true, '', 100)['on']); // On, no end.
    assert_true(g2ml_maintenanceSettingState(true, 101, 100)['on']); // Before the end.
    assert_false(g2ml_maintenanceSettingState(true, '100', 100)['on']); // Run out.
});

test('maintenance: what is turned away, and what never is', function (): void
{
    foreach (array('B', 'C') as $component) // Short links and lnks.page.
    {
        foreach (array('GET', 'POST') as $method) // Any request.
        {
            assert_false(g2ml_maintenanceBlocks($component, $method, '', false, false), $component . ' ' . $method); // Never paused.
        }
    }

    // component, method, route, cron, offline, turned away.
    $cases = array(
        array('A', 'GET', '', false, false, false),
        array('A', 'HEAD', 'pricing', false, false, false),
        array('A', 'GET', 'login', false, false, false),
        array('A', 'GET', 'verify-email', false, false, true),
        array('A', 'GET', '/Invite/', false, false, true),
        array('A', 'GET', 'organisation-choice', false, false, true),
        array('A', 'POST', 'register', false, false, true),
        array('A', 'POST', '', false, false, true),
        array('A', 'PUT', '', false, false, true),
        array('A', 'DELETE', '', false, false, true),
        array('A', 'POST', 'logout', false, false, false),
        array('Admin', 'GET', '', false, false, true),
        array('Admin', 'GET', 'links', false, false, true),
        array('Admin', 'GET', 'logout', false, false, false),
        array('Admin', 'POST', '', true, false, false),
        array('Admin', 'GET', '', false, true, false),
    );

    foreach ($cases as $case) // Each.
    {
        assert_same($case[5], g2ml_maintenanceBlocks($case[0], $case[1], $case[2], $case[3], $case[4]), implode(' ', array_slice($case, 0, 3))); // As listed.
    }
});

test('maintenance: how long a caller is asked to wait', function (): void
{
    assert_same(600, g2ml_maintenanceRetryAfter(0, 1000)); // No end time.
    assert_same(900, g2ml_maintenanceRetryAfter(1900, 1000)); // What is left.
    assert_same(60, g2ml_maintenanceRetryAfter(1001, 1000)); // At least a minute.
    assert_same(1800, g2ml_maintenanceRetryAfter(999999, 1000)); // At most half an hour.
});

test('maintenance: the 503 page is a whole accessible page with the maintenance words', function (): void
{
    require_once dirname(__DIR__, 2) . '/web/_functions/error_page.php'; // The page builder.

    $page = g2ml_buildFailurePage(503, false, array('title' => 'Down for maintenance', 'message' => 'Nothing <was> saved.')); // Built.

    assert_contains('<h1>Down for maintenance</h1>', $page); // One heading.
    assert_contains('<title>Down for maintenance', $page); // Its own title.
    assert_contains('<main', $page); // A main landmark.
    assert_contains('lang="', $page); // The language.
    assert_contains('Nothing &lt;was&gt; saved.', $page); // Escaped.
    assert_contains(':focus-visible', $page); // A visible focus ring.
});

test('maintenance: test copies read the switch from live, and page_init asks after the test gate', function (): void
{
    require_once dirname(__DIR__, 2) . '/web/_functions/test_copy.php'; // The shared list.

    assert_true(g2ml_testCopySettingIsShared('maintenance.enabled')); // Live's.
    assert_true(g2ml_testCopySettingIsShared('maintenance.until')); // Live's.

    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_includes/page_init.php'); // The bootstrap.
    $gate   = strpos($source, "\ng2ml_testGateEnforce();"); // The gate.
    $pause  = strpos($source, "\ng2ml_maintenanceEnforce("); // Maintenance.

    assert_true($gate !== false && $pause !== false && $pause > $gate); // In that order.

    $wizard = (string) file_get_contents(dirname(__DIR__, 2) . '/web/Go2My.Link/_admin/public_html/setup/index.php'); // The way back in.
    assert_same(0, preg_match('/^require[^\n]*page_init\.php/m', $wizard)); // Never loads the page that pauses.
});

test('maintenance: the wizard stays open, says the site is closed, and its button reopens it', function (): void
{
    if (!g2ml_swh_available()) // Cannot run it here.
    {
        echo "SKIPPED (maintenance wizard): shell_exec is switched off here\n"; // Said.
        return; // Skipped.
    }

    $copy = g2ml_swh_make('web'); // A new site, no database yet.
    file_put_contents($copy['root'] . '/.g2ml-channel', "live\n"); // The live copy.
    g2ml_maintenanceStart($copy['root'], null, 'old-import', 0, time()); // Closed.

    $first = g2ml_swh_request($copy); // The install code form (also writes the code).
    $csrf  = array(); // The form's code.
    preg_match('/name="_csrf" value="([^"]+)"/', $first['body'], $csrf); // Read it.
    $code  = trim((string) file_get_contents($copy['auth'] . '/.install_token')); // The install code.
    $in    = g2ml_swh_request($copy, 'POST', array('_csrf' => $csrf[1], 'action' => 'install_code', 'code' => $code), $first['session']); // Come in.
    $page  = g2ml_swh_request($copy, 'GET', array(), $in['session']); // Inside.

    assert_contains('closed for maintenance', $page['body']); // Said.
    assert_contains('value="maintenance_off"', $page['body']); // The button.

    preg_match('/name="_csrf" value="([^"]+)"/', $page['body'], $csrf); // The new code.
    g2ml_swh_request($copy, 'POST', array('_csrf' => $csrf[1], 'action' => 'maintenance_off'), $in['session']); // Press it.

    assert_false(file_exists(g2ml_maintenanceFlagPath($copy['root']))); // Open again.

    g2ml_swh_remove($copy['base']); // Removed.
});
