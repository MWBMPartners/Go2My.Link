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
 * 🧪 Unit tests — nothing printed after the page starts makes a session (#369)
 * ============================================================================
 *
 * On the main site a session is started only when something needs it, and it
 * can only be started before the page sends its first output. The page body
 * runs inside a buffer, but the header, the menu, the cookie banner and the
 * footer run after output has begun. So none of them may make a form token
 * for a visitor who has no session: the cookie could not be sent, and the
 * token would be lost. This reads those four files to keep that true.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #369
 * ============================================================================
 */

declare(strict_types=1);

/**
 * The text of one shared include.
 *
 * @param  string $name  The file name inside web/_includes.
 * @return string
 */
function g2mlLateWritersTest_read(string $name): string
{
    return (string) file_get_contents(dirname(__DIR__, 2) . '/web/_includes/' . $name);
}

// The header no longer makes a token for an "ajax" meta tag.
test('late writers #369: the header has no security-token meta tag', function (): void
{
    $header = g2mlLateWritersTest_read('header.php');

    // The checks.
    assert_false(str_contains($header, 'name="csrf-token"'), 'The meta tag made a session on every page and nothing read it');
    assert_false(str_contains($header, "g2ml_generateCSRFToken('ajax')"), 'No "ajax" token either');
});

// The banner makes a token only when a session is already active.
test('late writers #369: the cookie banner makes a token only inside an active session', function (): void
{
    $banner = g2mlLateWritersTest_read('cookie_banner.php');

    // The checks.
    assert_same(1, preg_match("~if \\(function_exists\\('g2ml_generateCSRFToken'\\) && session_status\\(\\) === PHP_SESSION_ACTIVE\\)~", $banner), 'The token call must sit behind the session check');
    assert_same(1, substr_count($banner, 'g2ml_generateCSRFToken('), 'One token call only');
});

// The menu's only form is the sign-out one, inside the signed-in branch.
test('late writers #369: the menu makes a token only for the sign-out form of a signed-in person', function (): void
{
    $nav = g2mlLateWritersTest_read('nav.php');

    // The checks.
    assert_same(1, substr_count($nav, 'g2ml_csrfField('), 'One token call only');
    assert_same(1, substr_count($nav, "g2ml_csrfField('sign_out')"), 'It is the sign-out form');

    // The call comes after the signed-in test that opens the account menu.
    $signedIn = strpos($nav, '<?php if ($isLoggedIn) { ?>');
    $call     = strpos($nav, "g2ml_csrfField('sign_out')");

    // The checks.
    assert_true($signedIn !== false && $call !== false && $signedIn < $call, 'The sign-out token is inside the signed-in branch');
});

// The footer makes no token at all.
test('late writers #369: the footer makes no form token', function (): void
{
    $footer = g2mlLateWritersTest_read('footer.php');

    // The checks.
    assert_false(str_contains($footer, 'g2ml_generateCSRFToken('), 'No token call');
    assert_false(str_contains($footer, 'g2ml_csrfField('), 'No token field');
});
