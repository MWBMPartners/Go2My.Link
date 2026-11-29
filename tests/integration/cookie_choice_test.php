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
 * 🧪 Integration tests — the cookie choice, over real requests (#345, D-061)
 * ============================================================================
 *
 * Uses the temporary copy of the site and the web servers made by
 * debug_access_test.php, and g2mlFailTest_request() from
 * failure_pages_test.php. The built-in server does not read .htaccess.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.0.0 — Launch Hardening (#345)
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

if (!isset($db) || !($db instanceof mysqli)) // Without a test database there is no site to ask.
{
    return; // Skip this file.
}

/**
 * The Set-Cookie header lines for one cookie.
 *
 * @return array<int, string>
 */
function g2mlCookieHttpTest_sent(array $answer, string $name): array
{
    // Keep the lines that set this cookie.
    preg_match_all('~^Set-Cookie: ' . preg_quote($name, '~') . '=.*$~mi', $answer['headers'], $found);

    return $found[0]; // The matching lines.
}

test('cookie choice #345: no optional cookie before a choice; reject, accept and reopen work without JavaScript', function (): void // The whole journey, as plain requests.
{
    // A first visit asking for a language: shown, but not remembered in a cookie.
    $first = g2mlFailTest_request('main', 'go2my.link', '/index.php?route=legal/cookies&lang=en-GB');
    assert_same(200, $first['status']); // The page loads.
    assert_same(array(), g2mlCookieHttpTest_sent($first, 'g2ml_locale'), 'A language cookie was set before any choice'); // Nothing optional yet.
    assert_contains('id="g2ml-cookie-banner"', $first['body']); // The banner is shown.
    assert_contains('data-g2ml-optional="refused"', $first['body']); // The page says storing is refused.

    // The session cookie and the banner's security token from that visit.
    assert_true(preg_match('~^Set-Cookie: (G2ML_SESSION[A-Z_]*)=([^;]+)~mi', $first['headers'], $session) === 1);
    assert_true(preg_match('~name="csrf_token" value="([^"]+)"~', $first['body'], $token) === 1); // Find the banner's token.
    $sessionCookie = $session[1] . '=' . $session[2]; // The Cookie header for later requests.
    $name          = g2ml_consentCookieName(g2ml_environmentForHost('go2my.link')); // The consent cookie's name on the live host.

    // Press "Accept All" as a plain form.
    $accept = g2mlFailTest_request(
        'main', // The main site.
        'go2my.link', // Its live address.
        '/api/consent/index.php', // The consent endpoint.
        array('Cookie: ' . $sessionCookie, 'Content-Type: application/x-www-form-urlencoded', 'Referer: https://go2my.link/legal/cookies?cookie_preferences=1'), // The session, a form body, and the page we came from.
        http_build_query(array('csrf_token' => $token[1], 'consent_choice' => 'all')) // The form's two fields.
    );
    assert_same(303, $accept['status']); // Sent back to the page.
    assert_true(preg_match('~^Location: /legal/cookies$~mi', $accept['headers']) === 1, $accept['headers']); // The reopen request has gone from the address.
    assert_contains('1.0%3Af1%3Aa1%3Am1', implode("\n", g2mlCookieHttpTest_sent($accept, $name))); // The choice is in the cookie.
    assert_true(count(g2mlCookieHttpTest_sent($accept, 'g2ml_locale')) > 0, 'Accepting did not remember the language'); // The language is now remembered.

    // A new visit with no session at all: the choice is still known (the old fault).
    $accepted = 'Cookie: ' . $name . '=1.0%3Af1%3Aa1%3Am1; g2ml_theme=dark';
    $again    = g2mlFailTest_request('main', 'go2my.link', '/index.php?route=legal/cookies', array($accepted)); // Visit again.
    assert_false(str_contains($again['body'], 'id="g2ml-cookie-banner"'), 'The banner came back'); // No banner.
    assert_contains('data-bs-theme="dark"', $again['body']); // The saved theme is used.
    assert_contains('data-g2ml-optional="allowed"', $again['body']); // Storing is allowed.
    assert_true(count(g2mlCookieHttpTest_sent($again, 'g2ml_locale')) > 0); // The language cookie is renewed.

    // "Manage Cookie Preferences" opens the banner again.
    $reopened = g2mlFailTest_request('main', 'go2my.link', '/index.php?route=legal/cookies&cookie_preferences=1', array($accepted));
    assert_contains('id="g2ml-cookie-banner"', $reopened['body']); // The banner is back.
    assert_contains('At the moment, remembering your language and theme is allowed.', $reopened['body']); // It says how things stand.
    assert_contains('aria-describedby="cookie-banner-desc cookie-banner-status"', $reopened['body']); // Read out with the banner.
    assert_contains('id="cookie-banner-status"', $reopened['body']); // The sentence it points at.
    assert_true(preg_match('~src="/js/theme\.js\?v=[0-9a-f]{12}"~', $reopened['body']) === 1, 'The theme script has no version'); // New address per release.
    assert_true(preg_match('~src="/js/cookie-consent\.js\?v=[0-9a-f]{12}"~', $reopened['body']) === 1, 'The banner script has no version'); // The same for the banner.
    assert_true(preg_match('~name="csrf_token" value="([^"]+)"~', $reopened['body'], $token) === 1); // A fresh token.
    assert_true(preg_match('~^Set-Cookie: G2ML_SESSION[A-Z_]*=([^;]+)~mi', $reopened['headers'], $newSession) === 1); // And the new session.

    // "Essential Only" removes the optional cookies.
    $reject = g2mlFailTest_request(
        'main', // The main site.
        'go2my.link', // Its live address.
        '/api/consent/index.php', // The consent endpoint.
        array('Cookie: ' . $session[1] . '=' . $newSession[1] . '; ' . $name . '=1.0%3Af1%3Aa1%3Am1; g2ml_theme=dark; g2ml_locale=en-GB', 'Content-Type: application/x-www-form-urlencoded'), // The new session with the earlier cookies.
        http_build_query(array('csrf_token' => $token[1], 'consent_choice' => 'essential')) // The form's two fields.
    );
    assert_same(303, $reject['status']); // Sent back again.
    assert_contains('1.0%3Af0%3Aa0%3Am0', implode("\n", g2mlCookieHttpTest_sent($reject, $name))); // The refusal is in the cookie.

    foreach (array('g2ml_locale', 'g2ml_theme') as $optional) // Both optional cookies.
    {
        $lines = g2mlCookieHttpTest_sent($reject, $optional); // The lines that set this one.
        assert_true(count($lines) > 0, $optional . ' was not removed'); // At least one was sent.
        // The last line is the one the browser keeps.
        assert_contains('Max-Age=0', $lines[count($lines) - 1]);
    }
});

test('cookie choice #345: Global Privacy Control keeps optional cookies off, and the other sites set none', function (): void // The browser signal and the component sites.
{
    // Accepted earlier, but the browser now asks not to be tracked.
    $name   = g2ml_consentCookieName(g2ml_environmentForHost('go2my.link'));
    $signal = g2mlFailTest_request('main', 'go2my.link', '/index.php?route=legal/cookies', array('Cookie: ' . $name . '=1.0%3Af1%3Aa1%3Am1', 'Sec-GPC: 1')); // A request carrying the signal.
    assert_contains('data-g2ml-optional="refused"', $signal['body']); // Storing is refused.
    assert_same(array(), g2mlCookieHttpTest_sent($signal, 'g2ml_locale')); // No language cookie.

    // Component sites have no banner: nothing optional is set, old cookies go.
    foreach (array(array('short', 'g2my.link'), array('links', 'lnks.page')) as $site)
    {
        $answer = g2mlFailTest_request($site[0], $site[1], '/index.php', array('Cookie: g2ml_locale=en-GB')); // A visit carrying an old cookie.
        $lines  = g2mlCookieHttpTest_sent($answer, 'g2ml_locale'); // What was sent for it.
        assert_same(1, count($lines), $site[1] . ': ' . $answer['headers']); // Exactly one line.
        assert_contains('Max-Age=0', $lines[0]); // It deletes the cookie.
    }
});

test('cookie choice #345: a record that cannot be saved is reported, and the choice still applies', function () use ($db): void // The audit record fails; the answer must say so.
{
    // A visit that gives a session and a security token.
    $first = g2mlFailTest_request('main', 'go2my.link', '/index.php?route=legal/cookies');
    assert_true(preg_match('~^Set-Cookie: (G2ML_SESSION[A-Z_]*)=([^;]+)~mi', $first['headers'], $session) === 1); // The session cookie.
    assert_true(preg_match('~name="csrf_token" value="([^"]+)"~', $first['body'], $token) === 1); // The token.

    // Move the history table aside so that saving fails.
    $db->query('RENAME TABLE `tblConsentRecords` TO `tblConsentRecords_aside`');

    try
    {
        // The choice as the script sends it.
        $answer = g2mlFailTest_request(
            'main', // The main site.
            'go2my.link', // Its live address.
            '/api/consent/index.php', // The consent endpoint.
            array('Cookie: ' . $session[1] . '=' . $session[2], 'Content-Type: application/json'), // The session, sending JSON.
            (string) json_encode(array('csrf_token' => $token[1], 'functional' => true)) // The token and one accepted category.
        );
    }
    finally // Runs whether or not the request worked.
    {
        // Always put the table back.
        $db->query('RENAME TABLE `tblConsentRecords_aside` TO `tblConsentRecords`');
    }

    $body = json_decode($answer['body'], true); // The JSON answer.
    assert_true(isset($body['success']) && $body['success'] === true, $answer['body']); // So the script does not send it again.
    assert_true(isset($body['recorded']) && $body['recorded'] === false, $answer['body']); // And the failure is not hidden.
    $name = g2ml_consentCookieName(g2ml_environmentForHost('go2my.link')); // The consent cookie.
    assert_contains('1.0%3Af1%3Aa0%3Am0', implode("\n", g2mlCookieHttpTest_sent($answer, $name))); // It was set.
});
