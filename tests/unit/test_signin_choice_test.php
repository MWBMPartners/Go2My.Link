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
 * 🧪 Unit tests — how people sign in on each test site (#158)
 * ============================================================================
 *
 * Owner decisions D-057, D-072 and D-111. The rules that need no database:
 *
 *   - signing in on a test copy never sends anyone to the live site, and the
 *     live site never accepts a test copy's dashboard ("stay" fixes);
 *   - the three choices, and that anything unknown is "stay";
 *   - which addresses may post a hand-over, for every choice;
 *   - what go2my.link's /test-sites page does, for every combination;
 *   - the one-time "just signed in" code, including replay, another site,
 *     expiry and a forged code;
 *   - the staff page's check (the "I understand" box);
 *   - that ?copy= can only ever name the three test sites;
 *   - the gate page's go2my.link buttons;
 *   - the code shapes that matter (sources read as text), the seed's words,
 *     and no shorthand.
 *
 * The database side and real requests are tested in
 * tests/integration/test_signin_choice_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #158
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

require_once dirname(__DIR__, 2) . '/web/_functions/test_gate.php'; // The rules.
require_once dirname(__DIR__, 2) . '/web/_functions/security.php'; // The redirect check.
require_once dirname(__DIR__, 2) . '/web/_functions/main_site_url.php'; // The copy's addresses.
require_once dirname(__DIR__, 2) . '/web/_functions/test_copy.php'; // Which settings are shared.
require_once dirname(__DIR__, 2) . '/web/_functions/activity_logger.php'; // The staff actions.
require_once dirname(__DIR__, 2) . '/web/_functions/terms.php'; // The Terms check's open places.

/**
 * A file of the repository, as text.
 *
 * @param  string $path  Relative to the repository.
 * @return string
 */
function g2mlSignInChoiceTest_read(string $path): string
{
    return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $path); // Its text.
}

test('#158 D-057: after signing in, a test copy accepts only its own dashboard and the live site only the live one', function (): void
{
    foreach (['alpha', 'beta', 'rc'] as $copy) // Each test copy.
    {
        assert_same('https://' . $copy . '.admin.go2my.link/links', g2ml_safePostLoginRedirectFor('https://' . $copy . '.admin.go2my.link/links', $copy), $copy); // Its own dashboard.
        assert_same('/links', g2ml_safePostLoginRedirectFor('/links', $copy), $copy); // A path on the same address.
        assert_same('', g2ml_safePostLoginRedirectFor('https://admin.go2my.link/', $copy), $copy . ' accepted the live dashboard'); // Never live's.

        foreach (['alpha', 'beta', 'rc'] as $other) // Another copy's dashboard.
        {
            if ($other !== $copy) // Not itself.
            {
                assert_same('', g2ml_safePostLoginRedirectFor('https://' . $other . '.admin.go2my.link/', $copy), $copy . ' accepted ' . $other); // Refused.
            }
        }

        foreach (['https://' . $copy . '.admin.go2my.link.evil.example/', 'https://' . $copy . '.admin.go2my.link:8443/', 'https://u:p@' . $copy . '.admin.go2my.link/', 'http://' . $copy . '.admin.go2my.link/', '//evil.example', "/\t/evil.example"] as $bad) // The usual tricks.
        {
            assert_same('', g2ml_safePostLoginRedirectFor($bad, $copy), json_encode($bad)); // Refused.
        }
    }

    foreach (['production', 'local'] as $environment) // The live site, and local development.
    {
        assert_same('https://admin.go2my.link/', g2ml_safePostLoginRedirectFor('https://admin.go2my.link/', $environment)); // Unchanged.
        assert_same('', g2ml_safePostLoginRedirectFor('https://alpha.admin.go2my.link/', $environment), 'a test dashboard on ' . $environment); // Refused.
    }

    assert_same('https://admin.go2my.link/links', g2ml_safePostLoginRedirect('https://admin.go2my.link/links')); // Outside a page: the live rules, as before.
});

test('#158 D-057: the page a signed-in person is sent to stays on the copy they are on', function (): void
{
    assert_same('https://admin.go2my.link/', g2ml_afterSignInAddressFor('production')); // Live: the dashboard, as before.
    assert_same('https://admin.go2my.link/profile', g2ml_afterSignInAddressFor('production', '/profile')); // Live: the profile page, as before.
    assert_same('https://admin.go2my.link/', g2ml_afterSignInAddressFor('local')); // Local development: as before.

    foreach (['alpha', 'beta', 'rc'] as $copy) // Each test copy.
    {
        assert_same('https://' . $copy . '.go2my.link/test-sites', g2ml_afterSignInAddressFor($copy)); // Its own page of addresses.
        assert_same('https://' . $copy . '.go2my.link/test-sites', g2ml_afterSignInAddressFor($copy, '/profile')); // Whatever was asked for.
    }

    assert_same('https://admin.go2my.link/', g2ml_afterSignInAddress()); // Outside a page: the live site.
});

test('#158: the sign-in page, the dashboard check and the password pages use this copy\'s addresses', function (): void
{
    $login = g2mlSignInChoiceTest_read('web/Go2My.Link/public_html/pages/login/index.php'); // The sign-in page.
    assert_contains("\$afterSignIn = g2ml_afterSignInAddress('/');", $login); // The default.
    assert_contains('$postLoginRedirect = $afterSignIn;', $login); // After signing in.
    assert_contains("header('Location: ' . \$afterSignIn);", $login); // Already signed in.
    assert_false(str_contains($login, "header('Location: https://admin.go2my.link/');"), 'the sign-in page still names the live dashboard'); // Gone.

    foreach (['forgot-password', 'reset-password'] as $page) // The password pages.
    {
        assert_contains("g2ml_afterSignInAddress('/profile')", g2mlSignInChoiceTest_read('web/Go2My.Link/public_html/pages/' . $page . '/index.php'), $page); // This copy's.
    }

    assert_contains("g2ml_afterSignInAddress('/')", g2mlSignInChoiceTest_read('web/Go2My.Link/public_html/pages/register/index.php')); // The sign-up page too.

    $auth = g2mlSignInChoiceTest_read('web/_functions/auth.php'); // requireAuth().
    assert_contains("header('Location: ' . \$loginAddress . '?redirect=' . urlencode(\$redirectURL));", $auth); // This copy's sign-in page.
    assert_false(str_contains($auth, "header('Location: https://go2my.link/login?redirect="), 'requireAuth() still names the live sign-in page'); // Gone.

    $guide = g2mlSignInChoiceTest_read('docs/DEPLOYMENT.md'); // The guide.
    assert_false(str_contains($guide, 'Signing in to the dashboard still goes through the live site'), 'the guide still says signing in goes through the live site'); // Corrected.
});

test('#158 D-057: there are three choices, "stay" first, and anything else is "stay"', function (): void
{
    assert_same(['stay', 'live', 'shared'], g2ml_testSignInModes()); // The three.
    assert_same('live', g2ml_testSignInModeFrom('live')); // Exactly.
    assert_same('shared', g2ml_testSignInModeFrom('shared')); // Exactly.

    foreach ([null, '', 'stay', 'LIVE', ' live', 'shared ', 'Shared', '1', 1, true, ['live'], 'off'] as $value) // Anything else.
    {
        assert_same('stay', g2ml_testSignInModeFrom($value), g2ml_test_export($value)); // The default.
    }

    foreach (['alpha', 'beta', 'rc'] as $copy) // Each test site.
    {
        assert_same('auth.test_signin.' . $copy, g2ml_testSignInSettingName($copy)); // Its setting.
        assert_true(g2ml_testCopySettingIsShared(g2ml_testSignInSettingName($copy)), $copy . ': a test copy could change it'); // Read from live, never changed by a test copy.
    }

    assert_false(g2ml_testSignInModeAllowsLive('stay')); // Its own sign-in.
    assert_true(g2ml_testSignInModeAllowsLive('live')); // go2my.link.
    assert_true(g2ml_testSignInModeAllowsLive('shared')); // go2my.link.
    assert_false(g2ml_testSignInModeAllowsLive('anything')); // Nothing else.
});

test('#158 D-111: a hand-over from go2my.link is accepted only for "live" or "shared", and only on the main address', function (): void
{
    foreach (['alpha', 'beta', 'rc'] as $copy) // Each test site.
    {
        $main = $copy . '.go2my.link'; // Its main address.

        foreach (['stay', 'live', 'shared', 'unknown'] as $mode) // Every choice.
        {
            assert_true(g2ml_testGateHandOverOriginOK('https://' . $main, $copy, $mode, $copy . '.admin.go2my.link'), $copy . ' ' . $mode . ': its own main address'); // Always, as before.
        }

        assert_false(g2ml_testGateHandOverOriginOK('https://go2my.link', $copy, 'stay', $main), $copy . ': go2my.link while "stay"'); // Its own sign-in.
        assert_false(g2ml_testGateHandOverOriginOK('https://go2my.link', $copy), $copy . ': go2my.link with no choice given'); // Unknown or unreadable is "stay".
        assert_true(g2ml_testGateHandOverOriginOK('https://go2my.link', $copy, 'live', $main), $copy . ': go2my.link while "live"'); // Allowed.
        assert_true(g2ml_testGateHandOverOriginOK('https://go2my.link', $copy, 'shared', strtoupper($main) . ':443'), $copy . ': go2my.link while "shared"'); // Allowed, the address as sent.

        foreach ([$copy . '.admin.go2my.link', $copy . '.g2my.link', $copy . '.lnks.page', 'go2my.link', ''] as $otherHost) // Any other address of the copy, or none.
        {
            assert_false(g2ml_testGateHandOverOriginOK('https://go2my.link', $copy, 'shared', $otherHost), $copy . ': go2my.link to ' . $otherHost); // Main address only.
        }

        foreach ([null, '', 'null', 'http://go2my.link', 'https://go2my.link/', 'https://www.go2my.link', 'https://admin.go2my.link', 'https://go2my.link:443', 'https://go2my.link.evil.example', 'https://evil.example', ['https://go2my.link']] as $bad) // Anything else.
        {
            assert_false(g2ml_testGateHandOverOriginOK($bad, $copy, 'shared', $main), $copy . ': ' . g2ml_test_export($bad)); // Refused.
        }
    }
});

test('#158 D-111: go2my.link\'s page hands over only to someone allowed, for "live" or "shared", as each choice says', function (): void
{
    foreach (['stay', 'unknown'] as $mode) // Its own sign-in.
    {
        foreach ([true, false] as $fresh) // Just signed in or not.
        {
            foreach ([true, false] as $pressed) // Pressed or not.
            {
                assert_same('refused', g2ml_testSignInLiveDecision($mode, 'allowed', $fresh, $pressed), $mode); // Never.
            }
        }
    }

    foreach (['live', 'shared'] as $mode) // The go2my.link choices.
    {
        foreach (['refused', 'sign_in', 'unavailable', 'open', ''] as $verdict) // Not named, not signed in, or no answer.
        {
            foreach ([true, false] as $fresh) // Just signed in or not.
            {
                foreach ([true, false] as $pressed) // Pressed or not.
                {
                    assert_same('refused', g2ml_testSignInLiveDecision($mode, $verdict, $fresh, $pressed), $mode . ' ' . $verdict); // Never.
                }
            }
        }

        assert_same('hand_over', g2ml_testSignInLiveDecision($mode, 'allowed', true, false), $mode . ': straight back after the password'); // Straight back.
    }

    assert_same('offer_sign_in', g2ml_testSignInLiveDecision('live', 'allowed', false, false)); // "live": the password again.
    assert_same('offer_sign_in', g2ml_testSignInLiveDecision('live', 'allowed', false, true)); // "live": a press is not enough.
    assert_same('offer_button', g2ml_testSignInLiveDecision('shared', 'allowed', false, false)); // "shared": the button.
    assert_same('hand_over', g2ml_testSignInLiveDecision('shared', 'allowed', false, true)); // "shared": one press.
});

test('#158 D-111: the "just signed in" code works once, for the same test site, in the same session, in time', function (): void
{
    $saved = $_SESSION; // The runner's session.

    try
    {
        $_SESSION = []; // Empty.
        assert_false(g2ml_testSignInTakeFresh('alpha', str_repeat('a', 32)), 'no mark at all'); // Nothing to match.

        $code = g2ml_testSignInMarkFresh('alpha'); // Signed in to go back to alpha.
        assert_same(1, preg_match('/\A[0-9a-f]{32}\z/', $code)); // Its shape.
        assert_false(str_contains(serialize($_SESSION), $code), 'the code itself is kept in the session'); // Only its fingerprint.
        assert_true(g2ml_testSignInTakeFresh('alpha', $code), 'the right code'); // Accepted.
        assert_false(g2ml_testSignInTakeFresh('alpha', $code), 'the same code again'); // Once only.

        $code = g2ml_testSignInMarkFresh('alpha'); // Again.
        assert_false(g2ml_testSignInTakeFresh('beta', $code), 'another test site'); // Refused.
        assert_false(g2ml_testSignInTakeFresh('alpha', $code), 'after a refusal'); // The mark is gone.

        $code = g2ml_testSignInMarkFresh('rc'); // Again.
        assert_false(g2ml_testSignInTakeFresh('rc', str_repeat('0', 32)), 'a forged code'); // Refused.

        foreach ([null, '', strtoupper(str_repeat('ab', 16)), str_repeat('a', 31), str_repeat('a', 33), [str_repeat('a', 32)], 12345] as $bad) // Wrong shapes.
        {
            g2ml_testSignInMarkFresh('rc'); // A fresh mark each time.
            assert_false(g2ml_testSignInTakeFresh('rc', $bad), g2ml_test_export($bad)); // Refused.
        }

        $code = g2ml_testSignInMarkFresh('beta'); // Again.
        $made = (int) $_SESSION['_g2ml_test_signin_fresh']['at']; // When.
        assert_false(g2ml_testSignInTakeFresh('beta', $code, $made + G2ML_TEST_SIGNIN_FRESH_SECONDS + 1), 'too old'); // Expired.

        $code = g2ml_testSignInMarkFresh('beta'); // Again.
        $made = (int) $_SESSION['_g2ml_test_signin_fresh']['at']; // When.
        assert_true(g2ml_testSignInTakeFresh('beta', $code, $made + G2ML_TEST_SIGNIN_FRESH_SECONDS), 'just in time'); // Still in time.

        $code = g2ml_testSignInMarkFresh('beta'); // Again.
        $made = (int) $_SESSION['_g2ml_test_signin_fresh']['at']; // When.
        assert_false(g2ml_testSignInTakeFresh('beta', $code, $made - 5), 'made in the future'); // Refused.

        $_SESSION['_g2ml_test_signin_fresh'] = 'broken'; // A broken mark.
        assert_false(g2ml_testSignInTakeFresh('beta', str_repeat('a', 32)), 'a broken mark'); // Refused.
    }
    finally
    {
        $_SESSION = $saved; // Put back.
    }
});

test('#158: ?copy= and the sign-in page\'s way back name only the three test sites, so nobody can be sent elsewhere', function (): void
{
    foreach (['alpha', 'beta', 'rc'] as $copy) // Each test site.
    {
        assert_same($copy, g2ml_testSignInCopyFromQuery($copy)); // Accepted.
        assert_same('/test-sites?copy=' . $copy, g2ml_testSignInReturnPath($copy)); // The way back.
        assert_same($copy, g2ml_testSignInCopyFromReturn('/test-sites?copy=' . $copy)); // Recognised.
        assert_same('https://go2my.link/login?redirect=%2Ftest-sites%3Fcopy%3D' . $copy, g2ml_testSignInLiveLoginURL($copy)); // The sign-in page on go2my.link.
        assert_same('https://go2my.link/test-sites?copy=' . $copy, g2ml_testSignInLiveContinueURL($copy)); // The page of test sites on go2my.link.
    }

    foreach ([null, '', 'ALPHA', 'alpha ', 'live', 'production', 'evil.example', 'alpha.evil.example', 'https://evil.example', '//evil.example', '../alpha', 'alpha/', ['alpha'], 1] as $bad) // Anything else.
    {
        assert_same(null, g2ml_testSignInCopyFromQuery($bad), g2ml_test_export($bad)); // Refused.
    }

    foreach (['/test-sites?copy=evil', '/test-sites?copy=alpha&x=1', '/test-sites?copy=alpha#x', '/test-sites', 'https://go2my.link/test-sites?copy=alpha', '/Test-Sites?copy=alpha', '//evil.example/test-sites?copy=alpha', ['/test-sites?copy=alpha'], null] as $bad) // Not exactly the way back.
    {
        assert_same(null, g2ml_testSignInCopyFromReturn($bad), g2ml_test_export($bad)); // Not recognised.
    }

    foreach (['alpha', 'beta', 'rc'] as $copy) // Each test site.
    {
        assert_same('https://' . $copy . '.go2my.link/', 'https://' . g2ml_testGateCopyHosts($copy)['main'] . '/'); // The hand-over goes to an address built from the name alone.
    }
});

test('#158: only the live copy acts as go2my.link, and no hand-over can be made for a live address', function (): void
{
    assert_true(g2ml_testSignInLiveSideFor('live', 'production')); // The live copy at a live address.

    foreach ([['live', 'alpha'], ['live', 'rc'], ['alpha', 'production'], ['beta', 'beta'], ['unknown', 'production'], ['unknown', 'local'], ['rc', 'local']] as $case) // Anything else.
    {
        assert_false(g2ml_testSignInLiveSideFor($case[0], $case[1]), implode(' at ', $case)); // Never.
    }

    assert_false(g2ml_testSignInLiveSideHere(), 'a copy nothing identifies acted as go2my.link'); // This repository is not marked live.
    assert_same('', g2ml_testSignInLiveHandOver(5, 'alpha'), 'a hand-over was made off the live copy'); // So nothing is made.

    foreach (['go2my.link', 'admin.go2my.link', 'g2my.link', 'lnks.page', 'www.go2my.link', 'beta.go2my.link'] as $host) // Live addresses, and another copy's.
    {
        assert_same('', g2ml_testGateHandOverCreate(5, 'alpha', $host), $host); // Never: no hand-over can sign anyone in on live.
    }

    $gate = g2mlSignInChoiceTest_read('web/_functions/test_gate.php'); // The gate.
    assert_same(1, substr_count($gate, 'g2ml_testGateHandOverCreate($userUID, $copy, g2ml_testGateCopyHosts($copy)[\'main\'])'), 'go2my.link makes hand-overs for main addresses only'); // One place.
    assert_contains("if (!g2ml_testSignInLiveSideHere() || !in_array(\$copy, g2ml_testAccessCopies(), true)) // Not go2my.link, or not a test site.", $gate); // Live only.
});

test('#158 D-111: the gate reads the choice for a post from go2my.link only, and a hand-over from there lands on /test-sites', function (): void
{
    $gate = g2mlSignInChoiceTest_read('web/_functions/test_gate.php'); // The gate.
    assert_contains('$fromLive  = ($origin === G2ML_TEST_SIGNIN_LIVE_ORIGIN);', $gate); // Only that origin.
    assert_contains("if (\$fromLive) // Only then is the database asked.\n        {\n            \$mode = g2ml_testSignInMode(\$copy);", $gate); // Read only then.
    assert_contains('if (!g2ml_testGateHandOverOriginOK($origin, $copy, $mode, $host))', $gate); // Checked before the hand-over is used.
    assert_contains("\$landing = '/test-sites';", $gate); // Where it lands.
    assert_same('https://go2my.link', G2ML_TEST_SIGNIN_LIVE_ORIGIN); // Exactly.

    // A test site set to a go2my.link choice refuses its own password form, without trying the password.
    // #380: and a choice that cannot be read refuses it too, without trying the password.
    assert_contains("elseif (g2ml_testSignInModeAllowsLive(\$formMode)) // This test site signs people in on go2my.link (#158, D-111).\n        {\n            \$error = g2ml_testGateText('test_signin.gate_no_password'", $gate); // Refused first.
});

test('#158 D-111: a hand-over sign-in is unticked and still meets the account and Terms checks', function (): void
{
    $gate = g2mlSignInChoiceTest_read('web/_functions/test_gate.php'); // The gate.
    assert_contains('`isActive` = 1 AND `isSuspended` = 0 AND `emailVerified` = 1 AND `forcePasswordReset` = 0', $gate); // No forced-reset account.
    assert_contains("createUserSession(\$userUID, false, (string) \$user['role'])", $gate); // Unticked.

    assert_false(g2ml_termsGatePlaceAllowed('A', 'route:test-sites'), 'go2my.link\'s /test-sites page is open to someone who has not accepted the Terms'); // The Terms come first.
    assert_false(g2ml_termsGatePlaceAllowed('A', 'route:'), 'the test site\'s home page is open to someone who has not accepted the Terms'); // On the test site too.
});

test('#158 D-111: the gate page offers go2my.link for "live" and "shared", and its own form only for "stay"', function (): void
{
    $stay = g2ml_testGatePage('sign_in', 'alpha', ''); // The default.
    assert_contains('name="g2ml_test_gate" value="sign_in"', $stay); // Its own form.
    assert_false(str_contains($stay, 'go2my.link/login?redirect'), 'the default offers go2my.link'); // Not offered.

    foreach (['live', 'shared'] as $mode) // The go2my.link choices.
    {
        foreach (['sign_in', 'refused'] as $verdict) // Not signed in, or not named.
        {
            $page = g2ml_testGatePage($verdict, 'beta', '', $mode); // The page.
            assert_false(str_contains($page, 'type="password"'), $mode . ': a password box'); // No password here.
            assert_false(str_contains($page, 'g2ml_test_gate'), $mode . ': its own form'); // No form.
            assert_contains('<a class="button" href="https://go2my.link/login?redirect=%2Ftest-sites%3Fcopy%3Dbeta">Sign in on go2my.link</a>', $page, $mode); // The way there.
            assert_false(str_contains($page, '<script'), $mode . ': a script'); // Nothing to run.
        }
    }

    assert_contains('href="https://go2my.link/test-sites?copy=rc">Continue with your go2my.link sign-in</a>', g2ml_testGatePage('sign_in', 'rc', '', 'shared')); // One press, for "shared".
    assert_false(str_contains(g2ml_testGatePage('sign_in', 'rc', '', 'live'), 'Continue with your go2my.link sign-in'), '"live" offered the one press'); // Not for "live".
    assert_false(str_contains(g2ml_testGatePage('unavailable', 'rc', '', 'shared'), '<a class="button"'), 'a way in while nothing can be checked'); // Nothing.
});

test('#158 D-057: a choice other than "stay" is saved only with the box ticked', function (): void
{
    assert_same('ok', g2ml_testSignInChangeCheck('alpha', 'live', '1', 'stay')); // Ticked.
    assert_same('ok', g2ml_testSignInChangeCheck('beta', 'shared', '1', 'live')); // Ticked.
    assert_same('ok', g2ml_testSignInChangeCheck('rc', 'stay', '', 'shared')); // Back to the default: no tick needed.
    assert_same('not_confirmed', g2ml_testSignInChangeCheck('alpha', 'live', '', 'stay')); // Not ticked.
    assert_same('not_confirmed', g2ml_testSignInChangeCheck('alpha', 'shared', 'yes', 'live')); // Only "1" counts.
    assert_same('not_confirmed', g2ml_testSignInChangeCheck('alpha', 'shared', ['1'], 'stay')); // Not a list.
    assert_same('unchanged', g2ml_testSignInChangeCheck('alpha', 'live', '', 'live')); // Already so.

    foreach ([['live', 'alpha', 'stay'], ['gamma', 'live', '1'], ['', 'live', '1'], ['alpha', 'LIVE', '1'], ['alpha', '', '1'], ['alpha', null, '1'], ['alpha', ['live'], '1']] as $case) // Unknown site or choice.
    {
        assert_same('invalid', g2ml_testSignInChangeCheck((string) $case[0], $case[1], $case[2], 'stay'), g2ml_test_export($case)); // Refused.
    }
});

test('#158: the staff page asks for the tick, refuses on a test copy, and every change is logged', function (): void
{
    $page = g2mlSignInChoiceTest_read('web/Go2My.Link/_admin/public_html/pages/staff/test-access/index.php'); // The staff page.
    $gate = g2mlSignInChoiceTest_read('web/_functions/test_gate.php'); // The rules.

    assert_true(strpos($page, 'if (!$isLiveCopy) // A test copy.') < strpos($page, "if (\$postedChange === 'signin')"), 'the test-copy refusal does not come first'); // Refused first.
    assert_contains("g2ml_validateCSRFToken(\$csrfToken, 'test_signin_' . \$postedCopy)", $page); // Its own form token.
    assert_contains("g2ml_testSignInChangeCheck(\$postedCopy, \$postedMode, g2ml_postedText('understood'), \$currentMode)", $page); // The server checks the tick.
    assert_contains('name="understood" value="1"', $page); // The box.
    assert_contains("<?php if (\$isLiveCopy) { // The form, on the live copy only. ?>", $page); // No form on a test copy.
    assert_contains("logActivity('test_signin_changed', \$status, \$code", $gate); // Logged, saved or not.
    assert_true(in_array('test_signin_changed', g2ml_activityStaffActions(), true), 'not kept as a staff action'); // Always kept.
    assert_contains("if (!function_exists('g2ml_liveSettingSavesAllowed') || !g2ml_liveSettingSavesAllowed()", $gate); // Saved on live only.
});

test('#158 D-111: signing out on go2my.link ends shared test sign-ins first; signing out of a test site touches only that site', function (): void
{
    $auth = g2mlSignInChoiceTest_read('web/_functions/auth.php'); // logoutUser().
    $end  = strpos($auth, 'g2ml_testSignInEndShared((int) $userUID);'); // Shared sign-ins ended.
    $gone = strpos($auth, "    // Destroy the session (DB + PHP)\n    destroyUserSession();"); // The session ended.
    assert_true($end !== false && $gone !== false && $end < $gone, 'shared sign-ins are not ended before the session goes'); // In that order.

    $gate = g2mlSignInChoiceTest_read('web/_functions/test_gate.php'); // The rules.
    assert_contains("if (\$userUID <= 0 || !g2ml_testSignInLiveSideHere()", $gate); // go2my.link only.
    assert_contains("if (\$mode !== null && \$mode !== 'shared') // Known, and not shared.", $gate); // Only shared, or unreadable.
    assert_same(0, g2ml_testSignInEndShared(5), 'ended sign-ins off the live copy'); // Nothing here.

    $session = g2mlSignInChoiceTest_read('web/_functions/session.php'); // Signing out of a test site.
    assert_contains("'UPDATE `tblUserSessions` SET `isActive` = 0 WHERE `userUID` = ? AND `copyName` = ? AND `isActive` = 1',\n            'is',\n            [(int) \$_SESSION['user_uid'], g2ml_signInCopyName()]", $session); // That copy's sign-ins only, never live's.
});

test('#158: the sign-in page on go2my.link brings people back to a test site with a one-time code, on the live copy only', function (): void
{
    $login = g2mlSignInChoiceTest_read('web/Go2My.Link/public_html/pages/login/index.php'); // The sign-in page.
    assert_contains("if (isset(\$_GET['redirect']) && function_exists('g2ml_testSignInCopyFromReturn') && g2ml_testSignInLiveSideHere())", $login); // Live only.
    assert_contains("\$postLoginRedirect = g2ml_testSignInReturnPath(\$testSiteReturn) . '&signed_in=' . g2ml_testSignInMarkFresh(\$testSiteReturn);", $login); // The code.
    assert_contains("if (g2ml_testSignInMode(\$testSiteReturn) !== 'live')", $login); // "live" asks for the password again.

    $sites = g2mlSignInChoiceTest_read('web/Go2My.Link/public_html/pages/test-sites/index.php'); // go2my.link's page.
    assert_contains("if (\$copy === null && g2ml_testSignInLiveSideHere()) // The live copy, at a live address.", $sites); // Live only.
    assert_contains("requireAuth('User');", $sites); // Signed in.
    assert_contains("g2ml_validateCSRFToken(g2ml_postedText('_csrf_token'), 'test_signin_open_' . \$postedCopy)", $sites); // The button's form token.
    assert_contains('g2ml_testGateVerdict($siteCopy, $userUID, g2ml_testGateAccountLookup($userUID, $siteCopy, $sessionToken))', $sites); // Named or a global administrator, through the live sign-in.
    assert_contains('$handOver = g2ml_testSignInLiveHandOver($userUID, $handOverCopy);', $sites); // The only maker.
});

test('#158: seed 123 holds the three settings at "stay" and every new word with the English in the code', function (): void
{
    $seed = g2mlSignInChoiceTest_read('web/_sql/seeds/123_test_signin_choice.sql'); // The seed.
    $code = ''; // The code that uses the words.

    foreach (['web/_functions/test_gate.php', 'web/Go2My.Link/public_html/pages/test-sites/index.php', 'web/Go2My.Link/public_html/pages/login/index.php', 'web/Go2My.Link/_admin/public_html/pages/staff/test-access/index.php'] as $file) // Each file.
    {
        $code .= g2mlSignInChoiceTest_read($file); // Added.
    }

    foreach (['alpha', 'beta', 'rc'] as $copy) // Each test site.
    {
        assert_contains("('auth.test_signin." . $copy . "', 'System', NULL, 'stay', 'stay', ", $seed, $copy); // At the default.
    }

    assert_contains('INSERT IGNORE INTO `tblSettings`', $seed); // A choice already made is kept.

    preg_match_all("/g2ml_testGateText\\('(test_signin\\.[a-z_]+)', '((?:[^'\\\\]|\\\\.)*)'/", $code, $uses, PREG_SET_ORDER); // Every use.
    assert_true(count($uses) > 30, 'too few words found: ' . count($uses)); // The search works.
    assert_same(count($uses), substr_count($code, "g2ml_testGateText('test_signin."), 'a word was not recognised'); // All of them.

    $keys = []; // Every key seen.

    foreach ($uses as $use) // Each use.
    {
        $english = str_replace("\\'", "'", $use[2]); // The text.
        $keys[$use[1]] = true; // Seen.
        assert_contains("('en-GB', '" . $use[1] . "', '" . str_replace("'", "''", $english) . "', 'Test sites: sign-in choice', 1)", $seed, $use[1]); // Seeded the same.
    }

    // test_signin.staff_unreadable stopped being used in #380: its words ("keeps
    // its own sign-in") stopped being true, and test_access.signin_unreadable
    // (seed 124) replaced it. It stays in seed 123, which may already be applied.
    assert_false(isset($keys['test_signin.staff_unreadable']), 'the retired sentence is used again'); // Retired.
    assert_contains("('en-GB', 'test_signin.staff_unreadable', ", $seed); // Still seeded.
    assert_same(count($keys) + 1, substr_count($seed, "('en-GB', '"), 'seed 123 holds words no code uses'); // Nothing extra but the retired one.
});

test('#158: the changed files use no shorthand', function (): void
{
    foreach (['web/_functions/test_gate.php', 'web/Go2My.Link/public_html/pages/test-sites/index.php', 'web/Go2My.Link/_admin/public_html/pages/staff/test-access/index.php', 'tests/unit/test_signin_choice_test.php'] as $file) // Each file.
    {
        $previous = ''; // The last token that is not space or a comment.

        foreach (token_get_all(g2mlSignInChoiceTest_read($file)) as $token) // Each token.
        {
            if (is_array($token)) // A named token.
            {
                assert_false(in_array($token[0], [T_COALESCE, T_COALESCE_EQUAL, T_MATCH, T_ENDIF, T_ENDFOREACH, T_ENDWHILE, T_ENDFOR, T_ENDSWITCH, T_OPEN_TAG_WITH_ECHO], true), $file . ' line ' . $token[2]); // Banned.

                if (!in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) // Real code.
                {
                    $previous = $token[1]; // Remember it.
                }
            }
            else // A single character.
            {
                assert_false($token === '?' && !in_array($previous, ['(', ',', ':'], true), 'a ternary "?" in ' . $file); // No ternary.
                $previous = $token; // Remember it.
            }
        }
    }
});
