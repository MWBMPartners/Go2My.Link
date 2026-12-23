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
 * 🧪 Unit tests — form lifetime and putting typed values back (D-093, D-094)
 * ============================================================================
 *
 * Covers web/_functions/form_refill.php, the form token lifetime in
 * security.php, the session storage set-up in session.php, and source
 * checks that every covered page and the sign-in code use them.
 *
 * Cross-site attempts are tested from every angle the helper decides on:
 * another website, one of our other addresses under the same domain, a
 * sandboxed frame ("null" origin), a downgraded scheme, a different port,
 * no headers at all, a form shown to another account, and values kept for
 * one account being asked for by another.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #337
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 1) . '/../web/_functions/security.php';
require_once dirname(__DIR__, 1) . '/../web/_functions/session.php';
require_once dirname(__DIR__, 1) . '/../web/_functions/environment.php';

/**
 * Run $body with a given request: method, headers, posted fields and the
 * signed-in account. Everything is put back afterwards.
 *
 * @param  array<string, mixed> $server  Extra $_SERVER values
 * @param  array<string, mixed> $post    $_POST
 * @param  int                  $userUID The signed-in account (0 = signed out)
 * @param  callable             $body    The test itself
 * @return void
 */
function g2ml_refillTestRequest(array $server, array $post, int $userUID, callable $body): void
{
    // Kept to put back.
    $savedServer  = $_SERVER;
    $savedPost    = $_POST;
    $savedSession = $_SESSION;
    $savedGlobal  = null;

    // The notice flag from an earlier test.
    if (isset($GLOBALS['_g2ml_form_refilled']))
    {
        $savedGlobal = $GLOBALS['_g2ml_form_refilled'];
    }

    unset($GLOBALS['_g2ml_form_refilled']); // A clean start.

    try
    {
        // The request.
        foreach ($server as $name => $value)
        {
            $_SERVER[$name] = $value;
        }

        $_POST = $post; // The posted fields.

        if ($userUID > 0) // Signed in.
        {
            $_SESSION['user_uid'] = $userUID;
        }
        else // Signed out.
        {
            unset($_SESSION['user_uid']);
        }

        // Run the test body inside the prepared request.
        $body();
    }
    finally
    {
        $_SERVER  = $savedServer;
        $_POST    = $savedPost;
        $_SESSION = $savedSession;
        unset($GLOBALS['_g2ml_form_refilled']);

        // Put the saved refill marker back when there was one.
        if ($savedGlobal !== null)
        {
            $GLOBALS['_g2ml_form_refilled'] = $savedGlobal;
        }
    }
}

/**
 * The headers of a form posted from our own dashboard page.
 *
 * @param  string $method  POST or GET
 * @return array<string, string>
 */
function g2ml_refillTestOwnSite(string $method = 'POST'): array
{
    return [
        'REQUEST_METHOD'      => $method,
        'HTTP_HOST'           => 'admin.go2my.link',
        'HTTPS'               => 'on',
        'HTTP_ORIGIN'         => 'https://admin.go2my.link',
        'HTTP_SEC_FETCH_SITE' => 'same-origin',
        'REQUEST_URI'         => '/links/edit?code=abc',
    ];
}

// ============================================================================
// Where a request came from
// ============================================================================

// Test: D-094: a form posted from this exact site is accepted (Origin and Sec-Fetch-Site)
test('D-094: a form posted from this exact site is accepted (Origin and Sec-Fetch-Site)', function (): void
{
    assert_true(g2ml_formRequestIsOwnSite(g2ml_refillTestOwnSite()));
});

// Test: D-094: Origin alone, or Sec-Fetch-Site alone, is enough when it names this site
test('D-094: Origin alone, or Sec-Fetch-Site alone, is enough when it names this site', function (): void
{
    $originOnly = g2ml_refillTestOwnSite();
    unset($originOnly['HTTP_SEC_FETCH_SITE']);
    assert_true(g2ml_formRequestIsOwnSite($originOnly), 'Origin only');

    // Take the own-site headers and leave out the Origin one.
    $fetchOnly = g2ml_refillTestOwnSite();
    unset($fetchOnly['HTTP_ORIGIN']);
    assert_true(g2ml_formRequestIsOwnSite($fetchOnly), 'Sec-Fetch-Site only');
});

// Test: D-094 cross-site: another website is refused
test('D-094 cross-site: another website is refused', function (): void
{
    $server = g2ml_refillTestOwnSite();
    $server['HTTP_ORIGIN']         = 'https://evil.example';
    $server['HTTP_SEC_FETCH_SITE'] = 'cross-site';
    assert_false(g2ml_formRequestIsOwnSite($server));
});

// Test: D-094 cross-site: our other address under the same domain is refused
test('D-094 cross-site: our other address under the same domain is refused', function (): void
{
    $server = g2ml_refillTestOwnSite();
    $server['HTTP_ORIGIN']         = 'https://go2my.link';
    $server['HTTP_SEC_FETCH_SITE'] = 'same-site';
    assert_false(g2ml_formRequestIsOwnSite($server), 'Origin of the main site, posting to the dashboard');

    // Take the own-site headers, leave out the Origin one and add a same-site marker.
    $fetchOnly = g2ml_refillTestOwnSite();
    unset($fetchOnly['HTTP_ORIGIN']);
    $fetchOnly['HTTP_SEC_FETCH_SITE'] = 'same-site';
    assert_false(g2ml_formRequestIsOwnSite($fetchOnly), 'same-site is not same-origin');
});

// Test: D-094 cross-site: a sandboxed frame ("null" origin) is refused
test('D-094 cross-site: a sandboxed frame ("null" origin) is refused', function (): void
{
    $server = g2ml_refillTestOwnSite();
    $server['HTTP_ORIGIN'] = 'null';
    unset($server['HTTP_SEC_FETCH_SITE']);
    assert_false(g2ml_formRequestIsOwnSite($server));
});

// Test: D-094 cross-site: a lookalike host, a plain-http origin and another port are refused
test('D-094 cross-site: a lookalike host, a plain-http origin and another port are refused', function (): void
{
    foreach (['https://admin.go2my.link.evil.example', 'http://admin.go2my.link', 'https://admin.go2my.link:8443', 'https://admin.go2my.link/'] as $origin)
    {
        $server = g2ml_refillTestOwnSite();
        $server['HTTP_ORIGIN'] = $origin;
        unset($server['HTTP_SEC_FETCH_SITE']);
        assert_false(g2ml_formRequestIsOwnSite($server), 'Origin ' . $origin);
    }
});

// Test: D-094 cross-site: a matching Origin does not outweigh a cross-site Sec-Fetch-Site
test('D-094 cross-site: a matching Origin does not outweigh a cross-site Sec-Fetch-Site', function (): void
{
    $server = g2ml_refillTestOwnSite();
    $server['HTTP_SEC_FETCH_SITE'] = 'cross-site';
    assert_false(g2ml_formRequestIsOwnSite($server));
});

// Test: D-094: with neither header the request is refused (it cannot be shown to be ours)
test('D-094: with neither header the request is refused (it cannot be shown to be ours)', function (): void
{
    $server = g2ml_refillTestOwnSite();
    unset($server['HTTP_ORIGIN'], $server['HTTP_SEC_FETCH_SITE']);
    assert_false(g2ml_formRequestIsOwnSite($server));
});

// Test: D-094: a local copy over plain http still matches itself
test('D-094: a local copy over plain http still matches itself', function (): void
{
    $server = ['HTTP_HOST' => 'localhost:8080', 'HTTP_ORIGIN' => 'http://localhost:8080'];
    assert_true(g2ml_formRequestIsOwnSite($server));
});

// Test: D-094: behind a proxy, X-Forwarded-Proto "https" makes the request HTTPS, as for the cookie rule
test('D-094: behind a proxy, X-Forwarded-Proto "https" makes the request HTTPS, as for the cookie rule', function (): void
{
    $server = ['HTTP_HOST' => 'alpha.go2my.link', 'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_ORIGIN' => 'https://alpha.go2my.link'];
    assert_true(g2ml_formRequestIsOwnSite($server), 'https Origin through a proxy');
    assert_true(g2ml_sessionCookieSecure('alpha', $server), 'The cookie rule agrees that this request is HTTPS');

    // Change the Origin to plain http while the request is known to be HTTPS.
    $server['HTTP_ORIGIN'] = 'http://alpha.go2my.link';
    assert_false(g2ml_formRequestIsOwnSite($server), 'A plain-http Origin is refused once the request is known to be HTTPS');
});

// ============================================================================
// Secret fields
// ============================================================================

// Test: D-094: passwords, tokens, cards, keys, secrets and robot checks are never put back
test('D-094: passwords, tokens, cards, keys, secrets and robot checks are never put back', function (): void
{
    foreach (['password', 'confirm_password', 'current_password', 'new_password', '_csrf_token', 'key_name', 'api_key', 'card_number', 'cvc', 'iban', 'new_salt', 'client_secret', 'otp_code', 'cf-turnstile-response', 'h-captcha-response', 'g-recaptcha-response', '_g2ml_form_owner', 'PASSWORD', 'pass', 'pass2', 'user_pass', 'pass[0]', 'pwd', 'new_pwd', 'newPwd', 'pin', 'PIN', 'card-pin', 'pinCode', 'userPass'] as $name)
    {
        assert_true(g2ml_formFieldIsSecret($name), $name . ' must count as secret');
    }

    // Check that ordinary field names do not count as secret.
    foreach (['title', 'notes', 'email', 'destination_url', 'org_description', 'delete_reason', 'reason', 'custom_html', 'passage', 'compass', 'bypass_cache', 'passenger_name', 'pinned', 'pinpoint', 'spin', 'opinion', 'shipping', 'pinterest', 'social[Pinterest]', 'pwdx', 'is_published'] as $name)
    {
        assert_false(g2ml_formFieldIsSecret($name), $name . ' is ordinary typing');
    }
});

// ============================================================================
// Case 1: a refused POST
// ============================================================================

// Test: D-094: a refused form from our own site, shown to this account, gets its typing back with a notice
test('D-094: a refused form from our own site, shown to this account, gets its typing back with a notice', function (): void
{
    $mark = g2ml_formOwnerMark(42);
    g2ml_refillTestRequest(g2ml_refillTestOwnSite(), ['title' => 'Café & <b>', 'notes' => "two\nlines", 'password' => 'hunter2', '_csrf_token' => 'old', G2ML_FORM_OWNER_FIELD => $mark], 42, function (): void
    {
        $values = g2ml_formTypedBack(['title', 'notes', 'password', '_csrf_token']);
        assert_same(['title' => 'Café & <b>', 'notes' => "two\nlines"], $values, 'Text comes back unchanged (the page escapes it); password and token never');
        assert_contains('put back what you typed', g2ml_formRefillNotice());
        assert_contains('check first whether the change is already there', g2ml_formRefillNotice(), 'A double send without JavaScript may have saved it already');
        assert_false(str_contains(g2ml_formRefillNotice(), 'Nothing was saved'), 'Never claims nothing was saved');
    });
});

// Test: D-094 cross-site: a refused form from another website gets nothing back
test('D-094 cross-site: a refused form from another website gets nothing back', function (): void
{
    $server = g2ml_refillTestOwnSite();
    $server['HTTP_ORIGIN']         = 'https://evil.example';
    $server['HTTP_SEC_FETCH_SITE'] = 'cross-site';
    $mark = g2ml_formOwnerMark(42);
    g2ml_refillTestRequest($server, ['title' => 'planted', G2ML_FORM_OWNER_FIELD => $mark], 42, function (): void
    {
        assert_same(null, g2ml_formTypedBack(['title']));
        assert_same('', g2ml_formRefillNotice(), 'No notice when nothing was put back');
    });
});

// Test: D-094: a form shown to another account, or to nobody, is not refilled for this account
test('D-094: a form shown to another account, or to nobody, is not refilled for this account', function (): void
{
    foreach ([g2ml_formOwnerMark(7), g2ml_formOwnerMark(0), '', 'x'] as $mark)
    {
        g2ml_refillTestRequest(g2ml_refillTestOwnSite(), ['title' => 'theirs', G2ML_FORM_OWNER_FIELD => $mark], 42, function (): void
        {
            assert_same(null, g2ml_formTypedBack(['title']));
        });
    }

    // Check a form posted with no owner mark gives nothing back.
    g2ml_refillTestRequest(g2ml_refillTestOwnSite(), ['title' => 'no mark at all'], 42, function (): void
    {
        assert_same(null, g2ml_formTypedBack(['title']), 'A form without the mark');
    });
});

// Test: D-094: a form shown signed out is refilled only while still signed out
test('D-094: a form shown signed out is refilled only while still signed out', function (): void
{
    $server = g2ml_refillTestOwnSite();
    $server['HTTP_HOST']   = 'go2my.link';
    $server['HTTP_ORIGIN'] = 'https://go2my.link';
    $mark = g2ml_formOwnerMark(0);

    // Check a form shown signed out is refilled while still signed out.
    g2ml_refillTestRequest($server, ['contact_message' => 'hello', G2ML_FORM_OWNER_FIELD => $mark], 0, function (): void
    {
        assert_same(['contact_message' => 'hello'], g2ml_formTypedBack(['contact_message']));
    });

    // Check it is not refilled when someone has signed in since.
    g2ml_refillTestRequest($server, ['contact_message' => 'hello', G2ML_FORM_OWNER_FIELD => $mark], 9, function (): void
    {
        assert_same(null, g2ml_formTypedBack(['contact_message']), 'Someone has signed in since: not theirs');
    });
});

// Test: D-094: only the named form on a page with several is refilled
test('D-094: only the named form on a page with several is refilled', function (): void
{
    $mark = g2ml_formOwnerMark(42);
    g2ml_refillTestRequest(g2ml_refillTestOwnSite(), ['form_type' => 'change_password', 'first_name' => 'A', G2ML_FORM_OWNER_FIELD => $mark], 42, function (): void
    {
        assert_same(null, g2ml_formTypedBack(['first_name'], ['form_type' => 'profile_info']));
    });
});

// Test: D-094: bad UTF-8, lists inside lists and over-long values are left out; one-level lists are kept
test('D-094: bad UTF-8, lists inside lists and over-long values are left out; one-level lists are kept', function (): void
{
    $mark = g2ml_formOwnerMark(42);
    $post = [
        'bad'    => "\xC3\x28",
        'deep'   => ['a' => ['b' => 'c']],
        'long'   => str_repeat('x', G2ML_FORM_REFILL_MAX_FIELD_BYTES + 1),
        'social' => ['instagram' => 'https://example.com/me'],
        'ok'     => 'fine',
        G2ML_FORM_OWNER_FIELD => $mark,
    ];
    g2ml_refillTestRequest(g2ml_refillTestOwnSite(), $post, 42, function (): void
    {
        assert_same(['social' => ['instagram' => 'https://example.com/me'], 'ok' => 'fine'], g2ml_formTypedBack(['bad', 'deep', 'long', 'social', 'ok']));
    });
});

// Test: D-094: g2ml_formRefillPosted() removes what may not be put back from $_POST on a refusal
test('D-094: g2ml_formRefillPosted() removes what may not be put back from $_POST on a refusal', function (): void
{
    $server = g2ml_refillTestOwnSite();
    $server['HTTP_ORIGIN'] = 'https://evil.example';
    g2ml_refillTestRequest($server, ['email' => 'planted@example.com', 'first_name' => 'Mallory'], 0, function (): void
    {
        assert_false(g2ml_formRefillPosted(['email', 'first_name']));
        assert_false(isset($_POST['email']), 'The planted address is gone, so the form cannot show it');
        assert_false(isset($_POST['first_name']));
    });

    // Make the owner mark for a signed-out person.
    $mark = g2ml_formOwnerMark(0);
    g2ml_refillTestRequest(g2ml_refillTestOwnSite(), ['email' => 'me@example.com', 'password' => 'secret1', G2ML_FORM_OWNER_FIELD => $mark], 0, function (): void
    {
        assert_true(g2ml_formRefillPosted(['email', 'password']));
        assert_same('me@example.com', $_POST['email']);
        assert_false(isset($_POST['password']), 'A password is removed, never put back');
    });
});

// ============================================================================
// Case 2: the dashboard sign-in ran out
// ============================================================================

// Test: D-094: typing sent as the sign-in ran out is kept, then given once to the same account at the same address
test('D-094: typing sent as the sign-in ran out is kept, then given once to the same account at the same address', function (): void
{
    $mark = g2ml_formOwnerMark(42);
    $kept = null;

    // Check typing is kept when the sign-in ran out, without the secret fields.
    g2ml_refillTestRequest(g2ml_refillTestOwnSite(), ['title' => 'My link', 'notes' => 'n', 'new_password' => 'p', '_csrf_token' => 't', G2ML_FORM_OWNER_FIELD => $mark], 0, function () use (&$kept): void
    {
        assert_true(g2ml_formStashAfterSignInEnded(42));
        $kept = $_SESSION['_g2ml_form_stash'];
    });

    // Only the ordinary fields are kept (never secret ones), for the right person and page, for one hour.
    assert_same(['title' => 'My link', 'notes' => 'n'], $kept['values'], 'Secret fields are never kept');
    assert_same(42, $kept['userUID']);
    assert_same('/links/edit?code=abc', $kept['address']);
    assert_true($kept['expires'] <= time() + 3600 && $kept['expires'] > time() + 3500, 'Kept for one hour');

    // Put the kept typing in the session and make a visit by the same account.
    $saved = $_SESSION;
    $_SESSION['_g2ml_form_stash'] = $kept;

    // Run the visit, then put the earlier session back.
    try
    {
        g2ml_refillTestRequest(g2ml_refillTestOwnSite('GET'), [], 42, function (): void
        {
            assert_same(['title' => 'My link'], g2ml_formTypedBack(['title']));
            assert_contains('signed out when you sent this form', g2ml_formRefillNotice());
            assert_contains('check first whether the change is already there', g2ml_formRefillNotice(), 'It may already have been saved by a first send');
            assert_false(isset($_SESSION['_g2ml_form_stash']), 'Used once');
            assert_same(null, g2ml_formTypedBack(['title']), 'A second visit gets nothing');
        });
    }
    finally
    {
        $_SESSION = $saved;
    }
});

// Test: D-094: kept typing is never given to another account, at another address, or after its hour
test('D-094: kept typing is never given to another account, at another address, or after its hour', function (): void
{
    $saved = $_SESSION;
    $stash = ['userUID' => 42, 'address' => '/links/edit?code=abc', 'values' => ['title' => 'private'], 'expires' => time() + 3600];

    // Try each case that must not give the kept typing back, then put the earlier session back.
    try
    {
        $_SESSION['_g2ml_form_stash'] = $stash;
        g2ml_refillTestRequest(g2ml_refillTestOwnSite('GET'), [], 7, function (): void
        {
            assert_same(null, g2ml_formTypedBack(['title']), 'Another account');
        });

        // Check that a signed-out visit gets nothing.
        $_SESSION['_g2ml_form_stash'] = $stash;
        g2ml_refillTestRequest(g2ml_refillTestOwnSite('GET'), [], 0, function (): void
        {
            assert_same(null, g2ml_formTypedBack(['title']), 'Signed out');
        });

        // Check that another address gets nothing.
        $_SESSION['_g2ml_form_stash'] = $stash;
        $other = g2ml_refillTestOwnSite('GET');
        $other['REQUEST_URI'] = '/links/edit?code=xyz';
        g2ml_refillTestRequest($other, [], 42, function (): void
        {
            assert_same(null, g2ml_formTypedBack(['title']), 'Another address');
        });

        // Check that the kept typing is removed after its hour.
        $_SESSION['_g2ml_form_stash'] = $stash;
        g2ml_formStashTidy(time() + 3601);
        assert_false(isset($_SESSION['_g2ml_form_stash']), 'Removed after its hour');

        // Check that another account signing in removes it.
        $_SESSION['_g2ml_form_stash'] = $stash;
        g2ml_formStashKeepOnlyFor(7);
        assert_false(isset($_SESSION['_g2ml_form_stash']), 'Another account signing in removes it');

        // Check that the same account signing in keeps it.
        $_SESSION['_g2ml_form_stash'] = $stash;
        g2ml_formStashKeepOnlyFor(42);
        assert_true(isset($_SESSION['_g2ml_form_stash']), 'The same account signing in keeps it');
    }
    finally
    {
        $_SESSION = $saved;
    }
});

// Test: D-094 cross-site: nothing is kept for a form from another site, another account, or nobody
test('D-094 cross-site: nothing is kept for a form from another site, another account, or nobody', function (): void
{
    $cross = g2ml_refillTestOwnSite();
    $cross['HTTP_ORIGIN']         = 'https://evil.example';
    $cross['HTTP_SEC_FETCH_SITE'] = 'cross-site';
    $mark = g2ml_formOwnerMark(42);

    // Check that nothing is kept for a form from another website.
    g2ml_refillTestRequest($cross, ['title' => 'planted', G2ML_FORM_OWNER_FIELD => $mark], 0, function (): void
    {
        assert_false(g2ml_formStashAfterSignInEnded(42), 'Another website');
        assert_false(isset($_SESSION['_g2ml_form_stash']));
    });

    // Check that nothing is kept for a form shown to another account.
    g2ml_refillTestRequest(g2ml_refillTestOwnSite(), ['title' => 'x', G2ML_FORM_OWNER_FIELD => g2ml_formOwnerMark(7)], 0, function (): void
    {
        assert_false(g2ml_formStashAfterSignInEnded(42), 'A form shown to another account');
    });

    // Check that nothing is kept when no account is known to have been signed in.
    g2ml_refillTestRequest(g2ml_refillTestOwnSite(), ['title' => 'x', G2ML_FORM_OWNER_FIELD => $mark], 0, function (): void
    {
        assert_false(g2ml_formStashAfterSignInEnded(0), 'No account is known to have been signed in');
    });

    // Check that nothing is kept for a visit that is not a POST.
    g2ml_refillTestRequest(g2ml_refillTestOwnSite('GET'), ['title' => 'x', G2ML_FORM_OWNER_FIELD => $mark], 0, function (): void
    {
        assert_false(g2ml_formStashAfterSignInEnded(42), 'Only a POST is kept');
    });

    // Check that too much text is not kept.
    g2ml_refillTestRequest(g2ml_refillTestOwnSite(), ['custom_html' => str_repeat('y', G2ML_FORM_STASH_MAX_BYTES + 10), G2ML_FORM_OWNER_FIELD => $mark], 0, function (): void
    {
        assert_false(g2ml_formStashAfterSignInEnded(42), 'Too much text is not kept');
    });
});

// Test: D-094: on a visit, g2ml_formRefillPosted() writes kept values into $_POST but the method stays GET
test('D-094: on a visit, g2ml_formRefillPosted() writes kept values into $_POST but the method stays GET', function (): void
{
    $saved = $_SESSION;

    // Put kept values in the session, visit, and then put the earlier session back.
    try
    {
        $_SESSION['_g2ml_form_stash'] = ['userUID' => 42, 'address' => '/links/edit?code=abc', 'values' => ['title' => 'T', 'form_type' => 'basic_settings'], 'expires' => time() + 3600];
        g2ml_refillTestRequest(g2ml_refillTestOwnSite('GET'), [], 42, function (): void
        {
            assert_false(g2ml_formRefillPosted(['title', 'form_type'], ['form_type' => 'admin_settings']), 'Another form on the page');
            assert_true(isset($_SESSION['_g2ml_form_stash']), 'Still kept for the right form');
            assert_true(g2ml_formRefillPosted(['title', 'form_type'], ['form_type' => 'basic_settings']));
            assert_same('T', $_POST['title']);
            assert_same('GET', $_SERVER['REQUEST_METHOD'], 'Nothing turns the visit into a send');
        });
    }
    finally
    {
        $_SESSION = $saved;
    }
});

// ============================================================================
// The owner mark printed with every token
// ============================================================================

// Test: D-094: g2ml_csrfField() prints the token first, then the owner mark of the person shown the form
test('D-094: g2ml_csrfField() prints the token first, then the owner mark of the person shown the form', function (): void
{
    $saved = $_SESSION;
    $_SESSION['user_uid'] = 42;

    // Print the token field and check the owner mark that follows it, then put the earlier session back.
    try
    {
        $html = g2ml_csrfField('refill_mark_form');
        assert_same(1, preg_match('/^<input type="hidden" name="_csrf_token" value="([0-9a-f]{64})">/', $html), 'Token first');
        assert_contains('name="' . G2ML_FORM_OWNER_FIELD . '" value="' . g2ml_formOwnerMark(42) . '"', $html);
        assert_true(g2ml_formOwnerMark(42) !== g2ml_formOwnerMark(43), 'Different accounts, different marks');
        assert_true(g2ml_formOwnerMark(42) !== g2ml_formOwnerMark(0), 'Signed in and signed out differ');
    }
    finally
    {
        $_SESSION = $saved;
    }
});

// ============================================================================
// D-093: how long a form and idle session data last
// ============================================================================

// Test: D-093: a form token lasts 24 hours by default, and is still single-use
test('D-093: a form token lasts 24 hours by default, and is still single-use', function (): void
{
    assert_same(86400, g2ml_formTokenLifetime());

    // Make a token, and check how long it stays live.
    $token = g2ml_generateCSRFToken('refill_lifetime_form');
    $live  = g2ml_csrfLiveTokens('refill_lifetime_form', time() + 86400 - 5);
    assert_same(1, count($live), 'Still valid just under 24 hours later');
    assert_same(0, count(g2ml_csrfLiveTokens('refill_lifetime_form', time() + 86400 + 5)), 'Gone just over 24 hours later');

    // Check the results.
    assert_true(g2ml_validateCSRFToken($token, 'refill_lifetime_form'));
    assert_false(g2ml_validateCSRFToken($token, 'refill_lifetime_form'), 'Used once');
});

// Test: D-093: idle session data is kept one hour longer than a form token (25 hours)
test('D-093: idle session data is kept one hour longer than a form token (25 hours)', function (): void
{
    assert_same(90000, g2ml_sessionIdleSeconds());
    assert_true(G2ML_FORM_TOKEN_SECONDS >= 72000, 'Never under 20 hours (WCAG 2.2.1)');
    $api = (string) file_get_contents(dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/api/v1/index.php');
    assert_contains("define('G2ML_NO_LONG_SESSION', true);", $api, 'The programming interface leaves no day-long session files');
});

/**
 * Run g2ml_sessionStorageSetUp() in a fresh PHP process, before any output,
 * as page_init.php does, and return what PHP reports afterwards.
 *
 * @param  string $folder  The session folder to ask for
 * @return array<string, mixed>
 */
function g2ml_refillTestStorageChild(string $folder): array
{
    $script = '<?php' . "\n"
        . 'require ' . var_export(dirname(__DIR__, 2) . '/web/_functions/session.php', true) . ';' . "\n"
        . '$set = g2ml_sessionStorageSetUp(' . var_export($folder, true) . ', 90000);' . "\n"
        . 'echo json_encode(["set" => $set, "path" => ini_get("session.save_path"), "life" => ini_get("session.gc_maxlifetime"), "probability" => ini_get("session.gc_probability"), "divisor" => ini_get("session.gc_divisor")]);' . "\n";
    $file = tempnam(sys_get_temp_dir(), 'g2ml_storage_');
    file_put_contents($file, $script);
    $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d log_errors=0 -d display_errors=0 ' . escapeshellarg($file) . ' 2>/dev/null');
    unlink($file);
    $answer = json_decode($output, true);

    // Give back a marker result when the child printed something that is not a list.
    if (!is_array($answer))
    {
        return ['set' => null, 'raw' => $output];
    }

    return $answer;
}

// Test: D-093: the session folder is made private and PHP is pointed at it with the idle time
test('D-093: the session folder is made private and PHP is pointed at it with the idle time', function (): void
{
    $folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml_sessions_' . bin2hex(random_bytes(4));

    // Make the folder in a child process and check what it did, then remove the folder.
    try
    {
        $answer = g2ml_refillTestStorageChild($folder);
        assert_true($answer['set'] === true, 'Every setting took effect: ' . json_encode($answer));
        assert_true(is_dir($folder));
        assert_same('0700', substr(sprintf('%o', fileperms($folder)), -4), 'Only this account can read it');
        assert_same($folder, $answer['path']);
        assert_same('90000', $answer['life']);
        assert_same('1', $answer['probability']);
        assert_same('100', $answer['divisor']);
    }
    finally
    {
        if (is_dir($folder))
        {
            rmdir($folder);
        }
    }
});

// Test: D-093: a folder that cannot be made leaves the host settings alone
test('D-093: a folder that cannot be made leaves the host settings alone', function (): void
{
    $blocker = tempnam(sys_get_temp_dir(), 'g2ml_block_');

    // Ask for a folder under a plain file, then remove the file.
    try
    {
        $answer = g2ml_refillTestStorageChild($blocker . DIRECTORY_SEPARATOR . 'sessions');
        assert_true($answer['set'] === false, 'A file stands where the folder should be');
        assert_true($answer['path'] !== $blocker . DIRECTORY_SEPARATOR . 'sessions', 'The folder setting is not changed');
    }
    finally
    {
        unlink($blocker);
    }
});

// ============================================================================
// The code that must use all this
// ============================================================================

// Test: D-093/D-094: page_init sets the storage before session_start and remembers whose sign-in ran out
test('D-093/D-094: page_init sets the storage before session_start and remembers whose sign-in ran out', function (): void
{
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_includes/page_init.php');
    $setUp  = strpos($source, 'g2ml_sessionStorageSetUp(');
    $start  = strpos($source, 'session_start();');
    assert_true($setUp !== false && $start !== false && $setUp < $start, 'Set up before the session starts');
    assert_contains("\$_SESSION['_g2ml_signin_ended_uid'] = \$signedInBeforeCheck;", $source);
    assert_contains('g2ml_formStashTidy();', $source);
    assert_contains('g2ml_sessionStorageWanted((string) G2ML_COMPONENT)', $source, 'Only the main site and dashboard get the long storage');

    $auth = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/auth.php');
    assert_contains("g2ml_formStashAfterSignInEnded(\$_SESSION['_g2ml_signin_ended_uid']);", $auth);
    // Since #368 every way of signing in starts with the shared g2ml_signInFreshStart().
    assert_contains("g2ml_signInFreshStart((int) \$user['userUID']);", $auth);
    assert_contains('g2ml_formStashKeepOnlyFor($userUID);', (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/session.php'));
});

// Test: D-094: every covered form calls the shared helper in its refusal branch
test('D-094: every covered form calls the shared helper in its refusal branch', function (): void
{
    $root  = dirname(__DIR__, 2) . '/web/Go2My.Link/';
    $pages = [
        'public_html/pages/contact/index.php',
        'public_html/pages/register/index.php',
        'public_html/pages/login/index.php',
        'public_html/pages/forgot-password/index.php',
        'public_html/pages/resend-verification/index.php',
        '_admin/public_html/pages/links/create/index.php',
        '_admin/public_html/pages/links/edit/index.php',
        '_admin/public_html/pages/linkspage/create/index.php',
        '_admin/public_html/pages/linkspage/edit/index.php',
        '_admin/public_html/pages/org/create/index.php',
        '_admin/public_html/pages/org/settings/index.php',
        '_admin/public_html/pages/org/members/invite/index.php',
        '_admin/public_html/pages/org/short-domains/index.php',
        '_admin/public_html/pages/profile/index.php',
        '_admin/public_html/pages/privacy/delete/index.php',
        '_admin/public_html/pages/staff/links/index.php',
        '_admin/public_html/pages/staff/timed-jobs/index.php',
        '_admin/public_html/pages/security/breach-response.php',
    ];

    // Check each page uses the refill functions and shows the notice.
    foreach ($pages as $page)
    {
        $source = (string) file_get_contents($root . $page);
        assert_true(str_contains($source, 'g2ml_formTypedBack(') || str_contains($source, 'g2ml_formRefillPosted('), $page . ' must use the shared helper');
        assert_contains('g2ml_formRefillNotice()', $source, $page . ' must say that typing was put back');
    }
});

// Test: D-094: the contact page no longer shows posted text before the token is checked
test('D-094: the contact page no longer shows posted text before the token is checked', function (): void
{
    $source  = (string) file_get_contents(dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/pages/contact/index.php');
    $refused = strpos($source, "if (!g2ml_validateCSRFToken(\$csrfToken, 'contact_form'))");
    $cleared = strpos($source, 'g2ml_formRefillText($typedBack, $postedKey)');
    assert_true($refused !== false && $cleared !== false && $cleared > $refused, 'The refusal branch replaces every posted value');
});

// Test: D-094: form_refill.php uses no shorthand (??, ??=, ternary, match, alternative syntax)
test('D-094: form_refill.php uses no shorthand (??, ??=, ternary, match, alternative syntax)', function (): void
{
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/form_refill.php');

    $previous = ''; // The last token that is not space or a comment.

    // Go through every token of the file's source.
    foreach (token_get_all($source) as $token)
    {
        if (is_array($token))
        {
            assert_false(in_array($token[0], [T_COALESCE, T_COALESCE_EQUAL, T_MATCH, T_ENDIF, T_ENDFOREACH, T_ENDWHILE, T_ENDFOR, T_ENDSWITCH], true), 'Shorthand token ' . token_name($token[0]) . ' on line ' . $token[2]);

            if (!in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))
            {
                $previous = $token[1];
            }
        }
        else
        {
            // A "?" after "(", "," or ":" starts a nullable type such as ?int; anywhere else it is a ternary.
            assert_false($token === '?' && !in_array($previous, ['(', ',', ':'], true), 'A ternary "?" in form_refill.php');
            $previous = $token;
        }
    }
});

// Test: D-094: the new words are seeded and match the English in the code
test('D-094: the new words are seeded and match the English in the code', function (): void
{
    $seed = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/seeds/113_accessibility_statement_translations.sql');
    $code = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/form_refill.php');

    // Check each new key is in the code and the seed with the same English.
    foreach (['form.refill_after_refusal', 'form.refill_after_signin'] as $key)
    {
        assert_same(1, preg_match("/g2ml_words\\('" . preg_quote($key, '/') . "', '([^']+)'\\)/", $code, $codeMatch), $key . ' in the code');
        assert_contains("('en-GB', '" . $key . "', '" . $codeMatch[1] . "', 'Forms', 1)", $seed, $key . ' seeded with the same English');
    }

    // Check the results.
    assert_contains("('en-GB', 'form.error_session', 'Your session has expired. Please reload the page and try again.', 'Forms', 1)", $seed);
});

// Only the main site and the dashboard keep 25-hour sessions.
test('D-093: only the main site and the dashboard keep 25-hour sessions; g2my.link and lnks.page keep the host lifetime', function (): void
{
    assert_true(g2ml_sessionStorageWanted('A'));
    assert_true(g2ml_sessionStorageWanted('Admin'));
    assert_false(g2ml_sessionStorageWanted('B'), 'g2my.link');
    assert_false(g2ml_sessionStorageWanted('C'), 'lnks.page');
    assert_false(g2ml_sessionStorageWanted(''), 'Unknown');
});

// Test: D-093: a set-up problem is logged at most once an hour
test('D-093: a set-up problem is logged at most once an hour', function (): void
{
    $folder = sys_get_temp_dir() . '/g2ml_logonce_' . bin2hex(random_bytes(4));
    $marker = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml_session_setup_' . substr(hash('sha256', $folder), 0, 16) . '.flag';
    $now    = time();

    // Log a problem and check how often it is logged again, then remove the marker file.
    try
    {
        assert_true(g2ml_sessionStorageLogOnce($folder, '[Go2My.Link] TEST: first line (D-093).', $now), 'The first problem is logged');
        assert_false(g2ml_sessionStorageLogOnce($folder, '[Go2My.Link] TEST: again (D-093).', $now + 60), 'Not again a minute later');
        assert_false(g2ml_sessionStorageLogOnce($folder, '[Go2My.Link] TEST: again (D-093).', $now + 3500), 'Not again within the hour');
        touch($marker, $now - 3700);
        assert_true(g2ml_sessionStorageLogOnce($folder, '[Go2My.Link] TEST: an hour on (D-093).', $now), 'Logged again after an hour');
    }
    finally
    {
        if (is_file($marker))
        {
            unlink($marker);
        }
    }
});

// Test: D-093: a refused setting puts back every setting already changed, and the folder is changed last
test('D-093: a refused setting puts back every setting already changed, and the folder is changed last', function (): void
{
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/session.php');
    $start  = strpos($source, 'function g2ml_sessionStorageSetUp(');
    $body   = substr($source, $start, (int) strpos($source, "\n}\n", $start) - $start);
    assert_contains('foreach ($changed as $changedName)', $body);
    assert_contains('ini_restore($changedName);', $body);
    assert_true(strpos($body, "'session.save_path'") > strpos($body, "'session.gc_divisor'"), 'save_path is the last one set');
    assert_false(str_contains($body, 'g2ml_serverLog('), 'Every log line goes through the once-an-hour limit');
});
