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
 * 🧪 Database tests — display choices over real requests (#354, D-077)
 * ============================================================================
 *
 * Uses the temporary copy of the site and the web servers made by
 * debug_access_test.php, and the sign-in and form helpers of the files below.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #354
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

require_once __DIR__ . '/unfinished_controls_test.php'; // Sign-in and form helpers.

if (!isset($db) || !($db instanceof mysqli)) // Without a test database there is no site to ask.
{
    return; // Skip this file.
}

require_once dirname(__DIR__, 2) . '/web/_functions/display.php'; // The column check.

/**
 * The Set-Cookie lines for one cookie.
 *
 * @return array<int, string>
 */
function g2mlDisplayHttpTest_sent(array $answer, string $name): array
{
    preg_match_all('~^Set-Cookie: ' . preg_quote($name, '~') . '=.*$~mi', $answer['headers'], $found); // That cookie only.

    return $found[0];
}

/**
 * Fill in the Display settings form: read its token from the page, then post
 * to the form's own address, as a browser would.
 *
 * @return array{status: int, headers: string, body: string, session: string}
 */
function g2mlDisplayHttpTest_save(string $root, array $fields, string $sessionID = ''): array
{
    if ($sessionID === '') // A new visit.
    {
        $sessionID = 'display354' . bin2hex(random_bytes(8)); // Letters and digits.
    }

    $page = g2mlDebugTest_get($root, 'go2my.link', '/index.php?route=display', $sessionID); // The form.

    if (preg_match('/^Set-Cookie: G2ML_SESSION=([A-Za-z0-9,-]+)/mi', $page['headers'], $cookie) === 1) // The server may rename it.
    {
        $sessionID = $cookie[1]; // The visit.
    }

    $token = ''; // The display form's token.

    foreach (explode('<form', $page['body']) as $form) // Each form on the page.
    {
        $form = explode('</form>', $form)[0]; // Up to its end.

        if (str_contains($form, '/api/display/') && preg_match('/name="_csrf_token" value="([^"]+)"/', $form, $found) === 1)
        {
            $token = $found[1]; // Found.
        }
    }

    // The page must carry a Display form token; the response headers are shown if it does not.
    assert_true($token !== '', 'No Display form: ' . $page['headers']);

    $answer = g2mlFailTest_request(
        $root, // Which site.
        'go2my.link', // Its address.
        '/api/display/index.php', // The form's action.
        array('Content-Type: application/x-www-form-urlencoded'), // A form body.
        http_build_query($fields + array('_csrf_token' => $token)), // The fields.
        $sessionID // The visit.
    );
    $answer['session'] = $sessionID; // For the next request.

    return $answer;
}

test('display #354: a visitor who refused keeps the choice for the visit; accepting moves it into the cookie and back', function (): void // The whole journey without JavaScript.
{
    $consent = g2ml_consentCookieName(g2ml_environmentForHost('go2my.link')); // The consent cookie's name.

    // Save "dark" on the Display page with no consent given.
    $saved = g2mlDisplayHttpTest_save('main', array('scheme' => 'dark', 'motion' => 'reduce'));
    assert_same(303, $saved['status'], $saved['body']); // Sent back.
    assert_true(preg_match('~^Location: /display\r?$~mi', $saved['headers']) === 1, $saved['headers']); // To the page.
    assert_same(array(), g2mlDisplayHttpTest_sent($saved, 'g2ml_theme'), 'A cookie was set without permission'); // Session only.
    $sessionID = $saved['session']; // The visit.

    $page = g2mlDebugTest_get('main', 'go2my.link', '/index.php?route=display', $sessionID); // Look again.
    assert_contains('data-bs-theme="dark"', $page['body']); // Drawn dark by the server.
    assert_contains('data-g2ml-motion="reduce"', $page['body']); // And still.
    assert_contains('Saved until you close your browser.', $page['body']); // The message.
    assert_true(preg_match('~value="dark"\s+checked="checked"~', $page['body']) === 1, 'The saved scheme is not ticked'); // The form shows it.
    assert_contains('name="contrast"', $page['body']); // High contrast is offered.
    assert_contains('name="colours"', $page['body']); // And colour-blind friendly colours.
    assert_true(preg_match('~^Cache-Control: no-store, private~mi', $page['headers']) === 1, $page['headers']); // Not stored.
    assert_true(preg_match('~href="/css/style\.css\?v=[0-9a-f]{12}"~', $page['body']) === 1, 'The stylesheet has no version'); // New address per release.

    // Accept optional cookies: the choice moves into the cookie.
    assert_true(preg_match('~name="csrf_token" value="([^"]+)"~', $page['body'], $token) === 1, 'No banner token'); // The banner's token.
    $cookieHeader = 'Cookie: ' . g2ml_sessionCookieName(g2ml_environmentForHost('go2my.link')) . '=' . $sessionID; // The visit.
    $accept = g2mlFailTest_request('main', 'go2my.link', '/api/consent/index.php', array($cookieHeader, 'Content-Type: application/x-www-form-urlencoded'), http_build_query(array('csrf_token' => $token[1], 'consent_choice' => 'all')));
    assert_contains('g2ml_theme=dark.auto.standard.reduce', implode("\n", g2mlDisplayHttpTest_sent($accept, 'g2ml_theme'))); // In the cookie.

    // The cookie alone is enough on a new visit.
    $with = 'Cookie: ' . $consent . '=1.0%3Af1%3Aa1%3Am1; g2ml_theme=dark.auto.standard.reduce';
    $again = g2mlFailTest_request('main', 'go2my.link', '/index.php?route=legal/cookies', array($with));
    assert_contains('data-bs-theme="dark"', $again['body']); // Used.

    // Refuse again: the cookie's value moves into the session and the cookie goes.
    $fresh = g2mlFailTest_request('main', 'go2my.link', '/index.php?route=legal/cookies&cookie_preferences=1', array($with));
    // This visit has no session (#369): the banner's token is empty, and the answer is accepted because it comes from our own page.
    assert_true(preg_match('~name="csrf_token" value=""~', $fresh['body']) === 1, 'The banner token is not empty'); // No token without a session.
    assert_true(preg_match('~^Set-Cookie: G2ML_SESSION~mi', $fresh['headers']) === 0, 'A session was made for a page with no form'); // None made.
    $reject = g2mlFailTest_request('main', 'go2my.link', '/api/consent/index.php', array('Cookie: ' . $consent . '=1.0%3Af1%3Aa1%3Am1; g2ml_theme=dark.auto.standard.reduce', 'Content-Type: application/x-www-form-urlencoded', 'Sec-Fetch-Site: same-origin'), http_build_query(array('csrf_token' => '', 'consent_choice' => 'essential')));
    assert_true(preg_match('~^Set-Cookie: (G2ML_SESSION[A-Z_]*)=([^;]+)~mi', $reject['headers'], $session) === 1, 'Holding the choice for the visit made no session'); // The choice moved into a session.
    $lines = g2mlDisplayHttpTest_sent($reject, 'g2ml_theme'); // What was sent for the cookie.
    assert_true(count($lines) > 0); // Something was.
    assert_contains('Max-Age=0', $lines[count($lines) - 1]); // It deletes it.
    $after = g2mlDebugTest_get('main', 'go2my.link', '/index.php?route=legal/cookies', $session[2]); // The same visit, no cookie.
    assert_contains('data-bs-theme="dark"', $after['body']); // Still dark.
});

test('display #354: a bad token saves nothing, and an old cookie without permission moves into the session', function (): void // The refusals.
{
    $bad = g2mlFailTest_request('main', 'go2my.link', '/api/display/index.php', array('Content-Type: application/x-www-form-urlencoded', 'Referer: https://evil.example/x'), http_build_query(array('_csrf_token' => 'nope', 'scheme' => 'dark')));
    assert_same(303, $bad['status']); // Sent back.
    assert_true(preg_match('~^Location: /display\r?$~mi', $bad['headers']) === 1, $bad['headers']); // Never to another host.

    $old = g2mlFailTest_request('main', 'go2my.link', '/index.php?route=legal/cookies', array('Cookie: g2ml_theme=dark')); // No consent.
    assert_contains('data-bs-theme="dark"', $old['body']); // Still shown, from the session...
    $lines = g2mlDisplayHttpTest_sent($old, 'g2ml_theme');
    assert_true(count($lines) > 0 && str_contains($lines[count($lines) - 1], 'Max-Age=0'), $old['headers']); // ...and the cookie is removed.
});

test('display #354: signed in, the account value wins and changes on the Display page; sign-out keeps it for the visit', function () use ($db): void // The account.
{
    assert_true(g2ml_displayColumnExists($db), 'The schema has no displayPrefs column'); // Installed by the schema.

    $sessionID = g2mlDebugTest_signIn($db, 'User', 'User'); // A signed-in person.
    $email     = $sessionID . '@debug319.test';
    g2mlCaptchaTest_run($db, "UPDATE `tblUsers` SET `displayPrefs` = 'dark' WHERE `email` = ?", array($email)); // An old-shaped value.

    $consent = g2ml_consentCookieName(g2ml_environmentForHost('go2my.link'));
    $page    = g2mlDebugTest_get('admin', 'go2my.link', '/index.php?route=display', $sessionID);
    assert_contains('data-bs-theme="dark"', $page['body']); // From the account.
    assert_contains('saved to your account', $page['body']);

    $saved = g2mlDisplayHttpTest_save('admin', array('scheme' => 'light', 'motion' => 'auto'), $sessionID);
    assert_same(303, $saved['status'], $saved['body']);
    $row = g2mlUnfinishedTest_row($db, 'SELECT `displayPrefs` FROM `tblUsers` WHERE `email` = ?', array($email));
    assert_same('light.auto.standard.auto', $row['displayPrefs']); // Saved on the account.

    $out = g2mlDebugTest_signOut('main', 'go2my.link', g2ml_sessionCookieName(g2ml_environmentForHost('go2my.link')) . '=' . $saved['session'])['out']; // Sign out, with the button's form (#372).
    assert_true(preg_match_all('~^Set-Cookie: G2ML_SESSION=([A-Za-z0-9,-]+)~mi', $out['headers'], $cookies) >= 1, $out['headers']); // A new session.
    $newSession = $cookies[1][count($cookies[1]) - 1]; // The last one sent.
    assert_same(array(), g2mlDisplayHttpTest_sent($out, 'g2ml_theme'), 'A cookie was set without permission'); // No consent given.
    $visit      = g2mlDebugTest_get('main', 'go2my.link', '/index.php?route=display', $newSession);
    assert_contains('data-g2ml-theme-pref="light"', $visit['body']); // Kept for the visit.
    assert_false(str_contains($visit['body'], 'saved to your account'), 'Still signed in');
});

test('display #354: signing out with optional cookies allowed brings the cookie up to the account choice', function () use ($db): void // The same look afterwards.
{
    $sessionID = g2mlDebugTest_signIn($db, 'User', 'User'); // A signed-in person.
    $email     = $sessionID . '@debug319.test';
    g2mlCaptchaTest_run($db, "UPDATE `tblUsers` SET `displayPrefs` = 'dark.more.cvd.auto' WHERE `email` = ?", array($email)); // Saved earlier.
    $consent = g2ml_consentCookieName(g2ml_environmentForHost('go2my.link'));
    $session = g2ml_sessionCookieName(g2ml_environmentForHost('go2my.link'));
    g2mlDebugTest_get('admin', 'go2my.link', '/index.php?route=display', $sessionID); // The value is read into the session.
    $cookie  = $session . '=' . $sessionID . '; ' . $consent . '=1.0%3Af1%3Aa0%3Am0; g2ml_theme=light.auto.standard.auto'; // An older cookie.
    $out     = g2mlDebugTest_signOut('main', 'go2my.link', $cookie)['out']; // Sign out, with the button's form (#372).
    $lines   = g2mlDisplayHttpTest_sent($out, 'g2ml_theme');
    assert_true(count($lines) > 0, $out['headers']);
    assert_contains('g2ml_theme=dark.more.cvd.auto', implode("\n", $lines)); // Brought up to date.
});

test('display #354: on a test copy a refusal also deletes the plain cookie the old script wrote', function (): void // The leftover.
{
    $answer = g2mlFailTest_request('main', 'alpha.go2my.link', '/index.php?route=legal/cookies', array('Cookie: g2ml_theme=dark')); // No consent.
    $lines  = g2mlDisplayHttpTest_sent($answer, 'g2ml_theme');
    assert_true(count($lines) > 0, $answer['headers']);
    assert_contains('Max-Age=0', $lines[0]); // Deleted.
    assert_false(stripos($lines[0], 'domain=') !== false, 'The live shared cookie must be left alone: ' . $lines[0]); // This host only.
});

test('display #354: the API console follows the shared reading and is never stored', function (): void // The Swagger page.
{
    $consent = g2ml_consentCookieName(g2ml_environmentForHost('go2my.link'));
    $path    = '/api/docs/swagger/index.php';

    $refused = g2mlFailTest_request('main', 'go2my.link', $path, array('Cookie: g2ml_theme=dark')); // No consent.
    assert_same(200, $refused['status'], $refused['body']);
    assert_false(str_contains($refused['body'], 'data-bs-theme="dark"'), 'A cookie was read without permission');
    assert_true(preg_match('~^Cache-Control: no-store, private~mi', $refused['headers']) === 1, $refused['headers']);

    $allowed = g2mlFailTest_request('main', 'go2my.link', $path, array('Cookie: ' . $consent . '=1.0%3Af1%3Aa0%3Am0; g2ml_theme=dark')); // Consent.
    assert_contains('data-bs-theme="dark"', $allowed['body']);

    $saved = g2mlDisplayHttpTest_save('main', array('scheme' => 'dark')); // Refused, so held for the visit.
    $visit = g2mlDebugTest_get('main', 'go2my.link', $path, $saved['session']);
    assert_contains('data-bs-theme="dark"', $visit['body']); // From the session.

    $every = g2mlFailTest_request('main', 'go2my.link', $path, array('Cookie: ' . $consent . '=1.0%3Af1%3Aa0%3Am0; g2ml_theme=dark.more.cvd.reduce')); // All four.
    assert_contains('data-g2ml-contrast="more"', $every['body']); // High contrast.
    assert_contains('data-g2ml-palette="cvd"', $every['body']); // Colour-blind friendly.
    assert_contains('data-g2ml-motion="reduce"', $every['body']); // Still.
    assert_false(stripos($visit['headers'], 'Set-Cookie:') !== false, $visit['headers']); // The page changes no cookie.
});

test('display #354: migration 054 adds the column once, and a second run changes nothing', function () use ($db): void // The upgrade.
{
    $database = 'g2ml_display354'; // A throwaway database.
    $db->query('DROP DATABASE IF EXISTS `' . $database . '`');
    assert_true($db->query('CREATE DATABASE `' . $database . '`') === true, $db->error);

    try
    {
        assert_true($db->query('CREATE TABLE `' . $database . '`.`tblUsers` (`locale` VARCHAR(10) DEFAULT NULL)') === true, $db->error); // An old table.
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/migrations/054_display_prefs.sql');
        assert_true(preg_match('~(CREATE PROCEDURE.*?END)//~s', $sql, $procedure) === 1, 'The procedure was not found'); // The client's DELIMITER is not SQL.
        assert_true($db->select_db($database), $db->error);

        for ($run = 1; $run <= 2; $run++) // Twice.
        {
            assert_true($db->query($procedure[1]) === true, $db->error);
            assert_true($db->query('CALL `sp_migration_054_add_display_prefs`()') === true, $db->error);
            assert_true($db->query('DROP PROCEDURE `sp_migration_054_add_display_prefs`') === true, $db->error);
        }

        assert_true(g2ml_displayColumnExists($db)); // Added.
    }
    finally
    {
        $db->select_db(g2ml_test_env('G2ML_TEST_DB_NAME', 'mwtools_Go2MyLink')); // Back to the test database.
        $db->query('DROP DATABASE IF EXISTS `' . $database . '`');
    }
});
