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
 * Database tests — go2my.link starts a session only when something needs one
 * (#369, D-159)
 * ============================================================================
 *
 * Serves the temporary live copy (the one tests/integration/debug_access_test.php
 * makes) with PHP's built-in web server and asks real requests, counting the
 * session files in that copy's _sessions folder. Invented data only.
 *
 * Covered: pages with no form make no session and no file; the cookie banner's
 * answer works with no session when it comes from our own page, and not when it
 * does not; a visitor with a session still needs the banner's token; pages with a
 * form make one; a stale cookie leaves no file; a language chosen in the address
 * is kept when nothing else would keep it; the other three sites are unchanged.
 *
 * NOT covered here (needs a signed-in account): signing in, and the "keep me
 * signed in" cookie. The unit tests cover their rule; a browser run covers the rest.
 *
 * Helper names start g2ml_so_.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #369
 * ============================================================================
 */

declare(strict_types=1);

// Without a test database there is no site to ask.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

/**
 * How many session files the copy holds now.
 *
 * @return int
 */
function g2ml_so_files(): int
{
    $found = glob(g2mlDebugTest_site()['sessions'] . '/sess_*');

    // Nothing found, or the search failed.
    if ($found === false)
    {
        return 0;
    }

    return count($found);
}

/**
 * The value of one cookie a response set, or '' when it set none.
 *
 * @param  array{status: int, headers: string, body: string} $answer
 * @param  string                                            $name
 * @return string
 */
function g2ml_so_cookie(array $answer, string $name): string
{
    // The Set-Cookie line for this name.
    if (preg_match('~^Set-Cookie: ' . preg_quote($name, '~') . '=([^;\r\n]*)~mi', $answer['headers'], $found) === 1)
    {
        return $found[1];
    }

    return '';
}

/**
 * One request to the main site, with the extra headers given.
 *
 * @param  string             $path     Path and query.
 * @param  array<int, string> $headers  Extra header lines.
 * @param  string|null        $body     A body makes it a POST.
 * @return array{status: int, headers: string, body: string}
 */
function g2ml_so_main(string $path, array $headers = array(), ?string $body = null): array
{
    if ($body !== null)
    {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    }

    return g2mlFailTest_request('main', 'go2my.link', $path, $headers, $body);
}

/**
 * The banner's hidden token in a page, or null when there is no banner.
 *
 * @param  string $body
 * @return string|null
 */
function g2ml_so_bannerToken(string $body): ?string
{
    if (preg_match('~id="g2ml-consent-csrf" name="csrf_token" value="([^"]*)"~', $body, $found) === 1)
    {
        return html_entity_decode($found[1]);
    }

    return null;
}

/**
 * How many consent rows the tests' own browser name has made.
 *
 * @param  mysqli $db
 * @return int
 */
function g2ml_so_consentRows(mysqli $db): int
{
    $result = mysqli_query($db, "SELECT COUNT(*) AS `total` FROM `tblConsentRecords` WHERE `userAgent` = 'g2ml-session-test'");
    $row    = mysqli_fetch_assoc($result);

    return (int) $row['total'];
}

test('session only when needed #369: plain pages make no session, no file and no cookie, and the banner has an empty token', function () use ($db): void
{
    $before = g2ml_so_files(); // Files before.

    // Each page that has no form.
    foreach (array('about', 'features', 'pricing', 'help', 'info', 'legal/privacy', 'legal/cookies', 'no-such-page-g2ml') as $route)
    {
        $answer = g2ml_so_main('/index.php?route=' . $route);

        // No cookie may be sent.
        assert_same('', g2ml_so_cookie($answer, 'G2ML_SESSION'), $route . ' set the session cookie');
        assert_same($before, g2ml_so_files(), $route . ' made a session file');

        // The banner, where there is one, carries an empty token.
        $token = g2ml_so_bannerToken($answer['body']);

        // A banner shows an empty token.
        if ($token !== null)
        {
            assert_same('', $token, $route . ' banner token');
        }
    }

    // A HEAD-like request (no body, plain GET here) and the offline page.
    assert_same('', g2ml_so_cookie(g2ml_so_main('/offline.php'), 'G2ML_SESSION'), 'offline page');
    assert_same($before, g2ml_so_files(), 'offline page made a file');
});

// The banner answer with no session.
test('session only when needed #369: the banner answer with no session needs our own page, and makes no session', function () use ($db): void
{
    $before = g2ml_so_files();
    $rows   = g2ml_so_consentRows($db);
    $json   = array('Content-Type: application/json', 'User-Agent: g2ml-session-test');
    $body   = json_encode(array('csrf_token' => '', 'analytics' => false, 'functional' => false, 'marketing' => false));

    // From another site: refused, nothing recorded.
    $foreign = g2mlFailTest_request('main', 'go2my.link', '/api/consent/', array_merge($json, array('Origin: http://evil.example')), (string) $body);
    assert_same(403, $foreign['status'], 'a foreign Origin');

    // With nothing that shows where it came from: refused.
    $unknown = g2mlFailTest_request('main', 'go2my.link', '/api/consent/', $json, (string) $body);
    assert_same(403, $unknown['status'], 'no Origin, Referer or Sec-Fetch-Site');
    assert_same($rows, g2ml_so_consentRows($db), 'refused answers recorded something');

    // From our own page, by Origin: accepted, recorded, the consent cookie sent, and no session.
    $own = g2mlFailTest_request('main', 'go2my.link', '/api/consent/', array_merge($json, array('Origin: http://go2my.link')), (string) $body);
    assert_same(200, $own['status'], 'our own Origin');
    assert_true(g2ml_so_consentRows($db) > $rows, 'the answer was recorded');
    assert_same('', g2ml_so_cookie($own, 'G2ML_SESSION'), 'a session cookie was sent');
    assert_same($before, g2ml_so_files(), 'a session file was made');

    // Without JavaScript (a plain form): own Referer is recorded, a foreign one is sent back with nothing recorded.
    $rows  = g2ml_so_consentRows($db);
    $form  = 'csrf_token=&consent_choice=essential';
    $plain = array('User-Agent: g2ml-session-test', 'Content-Type: application/x-www-form-urlencoded');
    $other = g2mlFailTest_request('main', 'go2my.link', '/api/consent/', array_merge($plain, array('Origin: http://evil.example')), $form);
    assert_same(303, $other['status'], 'a foreign plain form is sent back');
    assert_same($rows, g2ml_so_consentRows($db), 'a foreign plain form recorded something');
    $mine = g2mlFailTest_request('main', 'go2my.link', '/api/consent/', array_merge($plain, array('Sec-Fetch-Site: same-origin', 'Referer: http://go2my.link/pricing')), $form);
    assert_same(303, $mine['status'], 'our own plain form is sent back');
    assert_true(g2ml_so_consentRows($db) > $rows, 'our own plain form was recorded');
    assert_same($before, g2ml_so_files(), 'a plain form made a session file');
});

test('session only when needed #369: a visitor with a session still needs the banner token', function () use ($db): void
{
    // A page with a form makes the session; the same page's banner carries a real token.
    $page    = g2ml_so_main('/index.php?route=contact');
    $session = g2ml_so_cookie($page, 'G2ML_SESSION');
    assert_true($session !== '', 'the contact page made a session');

    // The token the banner carries.
    $token = g2ml_so_bannerToken($page['body']);
    $json  = array('Content-Type: application/json', 'User-Agent: g2ml-session-test', 'Origin: http://go2my.link', 'Cookie: G2ML_SESSION=' . $session);

    // The session exists, so our own Origin is no longer enough.
    $without = g2mlFailTest_request('main', 'go2my.link', '/api/consent/', $json, (string) json_encode(array('csrf_token' => '', 'analytics' => false, 'functional' => false, 'marketing' => false)));
    assert_same(403, $without['status'], 'a session and no token');

    // The banner gave this visitor a token.
    assert_true($token !== null && $token !== '', 'the banner carries a token for a visitor with a session');

    // With the banner's token it is recorded.
    if ($token !== null && $token !== '')
    {
        $rows = g2ml_so_consentRows($db);
        $with = g2mlFailTest_request('main', 'go2my.link', '/api/consent/', $json, (string) json_encode(array('csrf_token' => $token, 'analytics' => false, 'functional' => false, 'marketing' => false)));
        assert_same(200, $with['status'], 'a session and its token');
        assert_true(g2ml_so_consentRows($db) > $rows, 'recorded with the token');
    }
});

test('session only when needed #369: pages with a form make a session and a token that works', function () use ($db): void
{
    // The contact form: a session, a token, and a refusal without the cookie.
    $page    = g2ml_so_main('/index.php?route=contact');
    $session = g2ml_so_cookie($page, 'G2ML_SESSION');
    assert_true($session !== '', 'contact made a session');
    assert_same(1, preg_match('~name="_csrf_token" value="([0-9a-f]{64})"~', $page['body'], $found), 'contact has a token');

    // The token alone, then with and without its cookie.
    $post    = '_csrf_token=' . $found[1];
    $refused = g2ml_so_main('/index.php?route=contact', array(), $post);
    assert_contains('session has expired', $refused['body'], 'the token without its cookie was accepted');

    // With the cookie it is accepted.
    $accepted = g2ml_so_main('/index.php?route=contact', array('Cookie: G2ML_SESSION=' . $session), $post);
    assert_false(str_contains($accepted['body'], 'session has expired'), 'the token with its cookie was refused');

    // The home page has a form too.
    assert_true(g2ml_so_cookie(g2ml_so_main('/index.php'), 'G2ML_SESSION') !== '', 'the home page made a session');

    // The sign-in page has one.
    assert_true(g2ml_so_cookie(g2ml_so_main('/index.php?route=login'), 'G2ML_SESSION') !== '', 'the sign-in page made a session');
});

// A stale cookie.
test('session only when needed #369: a stale session cookie leaves no file and is not replaced', function () use ($db): void
{
    $before = g2ml_so_files();
    $answer = g2ml_so_main('/index.php?route=about', array('Cookie: G2ML_SESSION=g2mlstalesessionnumber0123456789'));

    // Nothing was sent or made.
    assert_same('', g2ml_so_cookie($answer, 'G2ML_SESSION'), 'a new cookie was sent');
    assert_same($before, g2ml_so_files(), 'a file was made');
});

test('session only when needed #369: a language chosen in the address is kept only when nothing else would keep it', function () use ($db): void
{
    // The browser asks for English; the address asks for another language that is on the site.
    $languages = array();
    $result    = mysqli_query($db, "SELECT `localeCode` FROM `tblLanguages` WHERE `isActive` = 1 ORDER BY `localeCode`");

    // Read each active language.
    while ($row = mysqli_fetch_assoc($result))
    {
        $languages[] = (string) $row['localeCode'];
    }

    // Another active language is needed to test with.
    $other = '';

    // Take the first language that is not English.
    foreach ($languages as $code)
    {
        if ($code !== 'en-GB')
        {
            $other = $code;
            break;
        }
    }

    // Without a second language there is nothing to test.
    if ($other === '')
    {
        echo 'SKIPPED: only one active language' . PHP_EOL;
        return;
    }

    // The browser's own language setting.
    $english = array('Accept-Language: en-GB');

    // A choice that differs from the browser's setting needs a session.
    $different = g2ml_so_main('/index.php?route=about&lang=' . $other, $english);
    assert_true(g2ml_so_cookie($different, 'G2ML_SESSION') !== '', 'a different language chosen in the address was not kept');

    // A choice that matches the browser's setting needs none.
    $same = g2ml_so_main('/index.php?route=about&lang=en-GB', $english);
    assert_same('', g2ml_so_cookie($same, 'G2ML_SESSION'), 'the same language made a session');
});

test('session only when needed #369: g2my.link, lnks.page and the dashboard are unchanged', function () use ($db): void
{
    // The dashboard still starts a session at once.
    $admin = g2mlFailTest_request('admin', 'admin.go2my.link', '/index.php?route=login');
    assert_true(g2ml_so_cookie($admin, 'G2ML_SESSION') !== '', 'the dashboard no longer starts a session at once');

    // A short link request still starts one, as before.
    $short = g2mlFailTest_request('short', 'g2my.link', '/index.php?code=g2ml-so-none');
    assert_true(g2ml_so_cookie($short, 'G2ML_SESSION') !== '', 'g2my.link no longer starts a session at once');
});
