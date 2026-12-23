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
 * 🧪 Unit tests — "Keep me signed in" and how long sign-ins last (#368)
 * ============================================================================
 *
 * Owner decisions D-099 (30 days, renewed by use, set by a global
 * administrator), D-100 (an unticked "Keep me signed in" box) and D-101 (global
 * administrators have their own, shorter length).
 *
 * Covered here without a database: the cookie's name on each copy, reading the
 * three lengths (and falling back on every bad value), the length for each kind
 * of sign-in, when a sign-in is renewed or cut back, which cookie values are
 * looked up at all, the device comparison, and source checks that hold the
 * code to the rules (one place sends the cookie, the order of page start-up,
 * the conditions of every look-up, the staff page's refusals, the words in
 * seed 116, migration 058 and its undo). The real requests are in
 * tests/integration/signin_length_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #368
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

require_once dirname(__DIR__, 2) . '/web/_functions/security.php'; // Tokens, words.
require_once dirname(__DIR__, 2) . '/web/_functions/session.php'; // The code under test.
require_once dirname(__DIR__, 2) . '/web/_functions/activity_logger.php'; // The lists of records always kept.

/**
 * A file of the repository, as text.
 *
 * @param  string $path  Path from the top of the repository.
 * @return string
 */
function g2mlSignInTest_read(string $path): string
{
    // The whole file.
    return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $path);
}

/**
 * The text of one function, from "function name(" to the next line holding
 * only a closing brace.
 *
 * @param  string $source  PHP source.
 * @param  string $name    The function's name.
 * @return string          '' when it is not there.
 */
function g2mlSignInTest_function(string $source, string $name): string
{
    // From its first line to its closing brace.
    if (preg_match('/function ' . preg_quote($name, '/') . '\(.*?\n}\n/s', $source, $found) !== 1)
    {
        return ''; // Not found.
    }

    // The function.
    return $found[0];
}

/**
 * Every shorthand token in PHP source: ??, ??=, match, the alternative syntax
 * endings, and a ternary "?".
 *
 * @param  string $source  PHP source (with its opening tag).
 * @return array<int, string>  One line per shorthand found.
 */
function g2mlSignInTest_shorthand(string $source): array
{
    $found    = []; // What was found.
    $previous = ''; // The last token that is not space or a comment.

    foreach (token_get_all($source) as $token) // Each token.
    {
        if (is_array($token)) // A token with text.
        {
            if (in_array($token[0], [T_COALESCE, T_COALESCE_EQUAL, T_MATCH, T_ENDIF, T_ENDFOREACH, T_ENDWHILE, T_ENDFOR, T_ENDSWITCH], true)) // Banned.
            {
                $found[] = token_name($token[0]) . ' on line ' . $token[2]; // Recorded.
            }

            if (!in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML], true)) // Meaningful.
            {
                $previous = $token[1]; // Remembered.
            }
        }
        else
        {
            // A "?" after "(", "," or ":" starts a nullable type such as ?int; anywhere else it is a ternary.
            if ($token === '?' && !in_array($previous, ['(', ',', ':'], true))
            {
                $found[] = 'a ternary "?" after ' . $previous; // Recorded.
            }

            $previous = $token; // Remembered.
        }
    }

    return $found; // Everything found.
}

test('#368: the sign-in cookie has its own name on each test copy', function (): void
{
    assert_same('G2ML_SIGNIN', g2ml_signInCookieName('production')); // Live.
    assert_same('G2ML_SIGNIN', g2ml_signInCookieName('local')); // Local development.
    assert_same('G2ML_SIGNIN_ALPHA', g2ml_signInCookieName('alpha')); // Alpha.
    assert_same('G2ML_SIGNIN_BETA', g2ml_signInCookieName('beta')); // Beta.
    assert_same('G2ML_SIGNIN_RC', g2ml_signInCookieName('rc')); // Release candidate.
    assert_not_same(g2ml_sessionCookieName('production'), g2ml_signInCookieName('production')); // Never the session cookie.
});

test('#368: a length is read only from a whole number inside its limits', function (): void
{
    assert_same(30, g2ml_signInWholeNumber(30, 1, 365, 7)); // A number.
    assert_same(30, g2ml_signInWholeNumber('30', 1, 365, 7)); // Digits.
    assert_same(30, g2ml_signInWholeNumber(' 30 ', 1, 365, 7)); // Spaces around.
    assert_same(1, g2ml_signInWholeNumber('1', 1, 365, 7)); // The lowest.
    assert_same(365, g2ml_signInWholeNumber('365', 1, 365, 7)); // The highest.

    foreach (['0', '366', '-5', '2.5', '1e2', '30 days', '', ' ', '0x1E', '١٢', '99999999999'] as $bad) // Text that is not allowed.
    {
        assert_same(7, g2ml_signInWholeNumber($bad, 1, 365, 7), 'accepted ' . json_encode($bad)); // The fallback.
    }

    foreach ([null, true, false, 2.0, [30], 0, 366, -1] as $bad) // Other values.
    {
        assert_same(7, g2ml_signInWholeNumber($bad, 1, 365, 7), 'accepted ' . json_encode($bad)); // The fallback.
    }
});

test('#368: each setting falls back to its starting value when missing or bad', function (): void
{
    assert_same(30, g2ml_signInDaysFrom(null)); // Missing.
    assert_same(30, g2ml_signInDaysFrom('nonsense')); // Bad.
    assert_same(30, g2ml_signInDaysFrom(0)); // Too low.
    assert_same(30, g2ml_signInDaysFrom(400)); // Too high.
    assert_same(12, g2ml_signInDaysFrom(12)); // Good.

    assert_same(24, g2ml_signInAdminHoursFrom(null)); // Missing.
    assert_same(24, g2ml_signInAdminHoursFrom(721)); // Too high (over 30 days).
    assert_same(24, g2ml_signInAdminHoursFrom(-3)); // Negative.
    assert_same(720, g2ml_signInAdminHoursFrom('720')); // The highest.
    assert_same(1, g2ml_signInAdminHoursFrom(1)); // The lowest.

    assert_same(86400, g2ml_signInUntickedSecondsFrom(null)); // Missing.
    assert_same(86400, g2ml_signInUntickedSecondsFrom(0)); // Zero would sign everyone out at once.
    assert_same(86400, g2ml_signInUntickedSecondsFrom(59)); // Under a minute.
    assert_same(3600, g2ml_signInUntickedSecondsFrom(3600)); // An hour.
});

test('#368: the length follows the tick and the role (D-099, D-100, D-101)', function (): void
{
    // Ticked: the days, or a global administrator's own hours.
    assert_same(30 * 86400, g2ml_signInLengthFor(true, false, 86400, 30, 24)); // Everyone else.
    assert_same(24 * 3600, g2ml_signInLengthFor(true, true, 86400, 30, 24)); // A global administrator.
    assert_same(5 * 86400, g2ml_signInLengthFor(true, false, 86400, 5, 2)); // Changed days.
    assert_same(2 * 3600, g2ml_signInLengthFor(true, true, 86400, 5, 2)); // Changed hours.

    // Unticked: as before #368, but never longer than an administrator's own length.
    assert_same(86400, g2ml_signInLengthFor(false, false, 86400, 30, 1)); // Everyone else ignores the staff length.
    assert_same(3600, g2ml_signInLengthFor(false, true, 86400, 30, 1)); // Administrator: the shorter.
    assert_same(1800, g2ml_signInLengthFor(false, true, 1800, 30, 24)); // Administrator: the shorter again.
});

test('#368: a ticked sign-in is renewed at most about once a day', function (): void
{
    $month = 30 * 86400; // Thirty days.

    assert_false(g2ml_signInRenewalDue($month, $month), 'Just renewed'); // Not due.
    assert_false(g2ml_signInRenewalDue($month - 86400, $month), 'Exactly a day used'); // Not due yet.
    assert_true(g2ml_signInRenewalDue($month - 86401, $month), 'A day and a second used'); // Due.
    assert_true(g2ml_signInRenewalDue(60, $month), 'Nearly over'); // Due.

    // A 24-hour length: half of it, twelve hours.
    assert_false(g2ml_signInRenewalDue(12 * 3600, 86400), 'Twelve hours used'); // Not due yet.
    assert_true(g2ml_signInRenewalDue(12 * 3600 - 1, 86400), 'Just over twelve hours used'); // Due.

    // A one-hour length: half an hour.
    assert_true(g2ml_signInRenewalDue(1799, 3600)); // Due.
    assert_false(g2ml_signInRenewalDue(1800, 3600)); // Not due.
});

test('#368: a sign-in ending later than its last use plus its length is noticed, with a minute of leeway', function (): void
{
    assert_false(g2ml_signInPastLastUseLimit(86400, 0, 86400)); // Exactly right.
    assert_false(g2ml_signInPastLastUseLimit(86460, 0, 86400)); // Within a minute.
    assert_true(g2ml_signInPastLastUseLimit(86461, 0, 86400)); // Over.
    assert_true(g2ml_signInPastLastUseLimit(29 * 86400, 0, 86400), 'A 30-day sign-in of someone just made a global administrator'); // Cut back.
    assert_true(g2ml_signInPastLastUseLimit(20 * 86400, 15 * 86400, 30 * 86400), 'Unused for 15 days after the length was cut to 30, with 20 left'); // Cut back.
    assert_false(g2ml_signInPastLastUseLimit(10 * 86400, 15 * 86400, 30 * 86400), 'Within the limit'); // Fine.
});

test('#368 review: ordinary use with daily renewal never counts as past the last-use limit', function (): void
{
    $length = 30 * 86400; // Thirty days.
    $now    = 0; // Seconds since signing in.
    $expiry = $length; // Set at sign-in.
    $used   = 0; // Last use: signing in.

    mt_srand(368); // The same gaps every run.

    for ($step = 0; $step < 2000; $step++) // Two thousand visits.
    {
        $now += mt_rand(1, 3 * 86400); // The next visit, up to three days later.
        $left = $expiry - $now; // Time left at this visit.

        if ($left <= 0) // Ran out: the person signs in again.
        {
            $expiry = $now + $length; // A new sign-in.
            $used   = $now; // Used now.
            continue; // Next visit.
        }

        assert_false(g2ml_signInPastLastUseLimit($left, $now - $used, $length), 'Visit ' . $step . ' tripped the limit'); // Never.

        if (g2ml_signInRenewalDue($left, $length)) // Renewed as the code does.
        {
            $expiry = $now + $length; // From now.
        }

        $used = $now; // refreshUserSession() records the use.
    }

    assert_false(g2ml_signInPastLastUseLimit(86400 - 30, 30, 86400), 'Renewed, then used half a minute later'); // Never.
});

test('#368: only a value of exactly 64 lower-case hexadecimal characters is ever looked up', function (): void
{
    $good = str_repeat('0123456789abcdef', 4); // 64 characters.

    assert_true(g2ml_signInTokenShapeOK($good)); // Good.
    assert_true(g2ml_signInTokenShapeOK(g2ml_generateToken(32))); // What the sign-in makes.

    foreach ([strtoupper($good), substr($good, 1), $good . 'a', $good . "\n", ' ' . $good, str_repeat('g', 64), '', 'deleted'] as $bad) // Wrong shapes.
    {
        assert_false(g2ml_signInTokenShapeOK($bad), 'accepted ' . json_encode($bad)); // Refused.
    }

    foreach ([null, 123, [$good], true] as $bad) // Not text.
    {
        assert_false(g2ml_signInTokenShapeOK($bad), 'accepted ' . json_encode($bad)); // Refused.
    }
});

test('#368: a cookie used by another kind of browser or system is noticed, unknown ones are not compared', function (): void
{
    $chrome  = parseDeviceInfo('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36'); // Chrome on Windows.
    $chrome2 = parseDeviceInfo('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Safari/537.36'); // A later version.
    $firefox = parseDeviceInfo('Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0'); // Firefox on Linux.

    assert_same('Chrome on Windows', $chrome); // As summarised.
    assert_false(g2ml_signInDeviceChanged($chrome, $chrome2), 'A browser update is the same device'); // Not changed.
    assert_true(g2ml_signInDeviceChanged($chrome, $firefox), 'Another browser and system'); // Changed.
    assert_false(g2ml_signInDeviceChanged('', $firefox), 'Nothing saved'); // Not compared.
    assert_false(g2ml_signInDeviceChanged('Unknown device', $firefox), 'Unknown at sign-in'); // Not compared.
    assert_false(g2ml_signInDeviceChanged($chrome, parseDeviceInfo('')), 'Unknown now'); // Not compared.
    assert_false(g2ml_signInDeviceChanged('Chrome on Unknown OS', 'Firefox on Linux'), 'Partly unknown'); // Not compared.
});

test('#368 review: a phone switching to its "desktop site" mode is the same device', function (): void
{
    $iphone  = parseDeviceInfo('Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1'); // Safari on an iPhone.
    $desktop = parseDeviceInfo('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15'); // The same, in desktop mode.
    $android = parseDeviceInfo('Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36'); // Chrome on Android.
    $linux   = parseDeviceInfo('Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36'); // The same, in desktop mode.

    assert_same('Safari on iOS', $iphone); // As summarised.
    assert_same('Safari on macOS', $desktop); // As summarised.
    assert_same('Chrome on Android', $android); // As summarised.
    assert_same('Chrome on Linux', $linux); // As summarised.

    assert_false(g2ml_signInDeviceChanged($iphone, $desktop), 'iPhone to desktop mode'); // Same device.
    assert_false(g2ml_signInDeviceChanged($desktop, $iphone), 'Desktop mode back to iPhone'); // Same device.
    assert_false(g2ml_signInDeviceChanged($android, $linux), 'Android to desktop mode'); // Same device.
    assert_false(g2ml_signInDeviceChanged($linux, $android), 'Desktop mode back to Android'); // Same device.

    assert_true(g2ml_signInDeviceChanged($iphone, 'Chrome on macOS'), 'Another browser on a Mac'); // Changed.
    assert_true(g2ml_signInDeviceChanged($android, 'Chrome on Windows'), 'Android to Windows'); // Changed.
    assert_true(g2ml_signInDeviceChanged($iphone, $linux), 'Apple to Linux'); // Changed.
    assert_true(g2ml_signInDeviceChanged('Safari on iOS', 'Safari on Windows'), 'Apple to Windows'); // Changed.
    assert_same('Apple', g2ml_signInSystemFamily('iOS')); // One family.
    assert_same('Windows', g2ml_signInSystemFamily('Windows')); // Its own.
});

test('#368 review: an overlong sign-in is cut to its last use plus the length, and ends when that has passed', function (): void
{
    $day = 86400; // One day.

    assert_same(20 * 3600, g2ml_signInCappedSecondsLeft(29 * $day, 4 * 3600, $day), 'Used four hours ago'); // Twenty hours left.
    assert_same(0, g2ml_signInCappedSecondsLeft(29 * $day, $day, $day), 'Unused for exactly the length'); // Ended.
    assert_true(g2ml_signInCappedSecondsLeft(25 * $day, 5 * $day, $day) < 0, 'Unused for five days'); // Ended.
    assert_same(3600, g2ml_signInCappedSecondsLeft(3600, 0, $day), 'Never longer than it already was'); // Not lengthened.

    $session = g2mlSignInTest_read('web/_functions/session.php'); // The code.
    $keepUp  = g2mlSignInTest_function($session, 'g2ml_signInKeepUp'); // The upkeep.
    $cut     = strpos($keepUp, 'g2ml_signInCapFromLastUse($sessionUID, $length);'); // The cut.
    $ended   = strpos($keepUp, 'if ($secondsLeft <= 0)'); // The end.
    $renew   = strpos($keepUp, 'g2ml_signInRenew($sessionUID, $length)'); // Renewal.
    assert_true($cut !== false && $ended !== false && $renew !== false && $cut < $ended && $ended < $renew, 'Cut back, refused if past, and only then renewed'); // Order.
    assert_false(str_contains($keepUp, 'g2ml_signInRenewalDue($secondsLeft, $length) || g2ml_signInTooLong'), 'A too-long sign-in is never renewed from its old expiry'); // Gone.
    assert_contains('LEAST(`expiresAt`, DATE_ADD(`lastActivityAt`, INTERVAL ? SECOND))', g2mlSignInTest_function($session, 'g2ml_signInCapFromLastUse')); // From its last use.
    assert_contains('`secondsIdle`', g2mlSignInTest_function($session, 'validateUserSession')); // Read with the row.
    assert_contains('`secondsIdle`', g2mlSignInTest_function($session, 'g2ml_signInRebuild')); // Read with the row.

    $sync = g2mlSignInTest_function(g2mlSignInTest_read('web/_functions/account_types.php'), 'syncEffectiveRole'); // Promotions.
    assert_contains("\$effectiveRole === 'GlobalAdmin' && function_exists('g2ml_signInCapAccount')", $sync); // Cut back at once.
});

test('#368 review: the staff page reports and records a failed shortening instead of "Saved"', function (): void
{
    $page = g2mlSignInTest_read('web/Go2My.Link/_admin/public_html/pages/staff/sign-in-length/index.php'); // The page.

    assert_same(2, substr_count($page, '$cutFailed = true;'), 'Both groups can fail'); // Noted.
    assert_contains("\$logStatus = 'shorten_failed';", $page); // Recorded as not a success.
    assert_contains("'shortenFailed'  => \$cutFailed,", $page); // In the record.
    assert_true(strpos($page, 'if ($saved && $cutFailed)') < strpos($page, "\$actionSuccess = g2ml_words('signin_length.saved'"), 'The failure is checked before "Saved"'); // Order.
    assert_contains("if (\$daysCut === false || \$hoursCut === false)", $page); // Saving the same lengths retries.
});

test('#368 review: the programming interface starts no session, and account e-mails from a test copy open the live site', function (): void
{
    $pageInit = g2mlSignInTest_read('web/_includes/page_init.php'); // The start-up.
    $api      = strpos($pageInit, "if (defined('G2ML_NO_LONG_SESSION'))\n{\n    \$_SESSION = [];"); // The API branch.
    $start    = strpos($pageInit, 'session_start();'); // The session.
    assert_true($api !== false && $start !== false && $api < $start, 'The API branch comes before session_start() and replaces it'); // Order.
    assert_contains("elseif (session_status() === PHP_SESSION_NONE)", $pageInit); // Everything else as before.

    require_once dirname(__DIR__, 2) . '/web/_functions/main_site_url.php'; // The helper.

    foreach (['alpha', 'beta', 'rc', 'production'] as $environment) // The copies on the server.
    {
        assert_same('https://go2my.link', g2ml_accountLinkBaseURL($environment), $environment); // The live main site.
    }

    assert_same(g2ml_siteBaseURL('main', 'local'), g2ml_accountLinkBaseURL('local')); // Local development keeps its own.

    $auth = g2mlSignInTest_read('web/_functions/auth.php'); // The e-mails.
    assert_contains("g2ml_accountLinkURL('/verify-email?token=' . urlencode(\$token))", $auth); // Confirmation.
    assert_contains("g2ml_accountLinkURL('/reset-password?token=' . urlencode(\$token))", $auth); // New password.
    assert_false(str_contains($auth, "g2ml_currentSiteURL('main', '/reset-password") || str_contains($auth, "g2ml_currentSiteURL('main', '/verify-email"), 'An old link builder is left'); // None.
    assert_contains("g2ml_accountLinkURL('/reset-password?token=' . urlencode(\$token))", g2mlSignInTest_read('web/_functions/breach_response.php')); // Breach resets too.

    $gate = g2mlSignInTest_function(g2mlSignInTest_read('web/_functions/test_gate.php'), 'g2ml_testGatePage'); // The gate page.
    assert_contains('<a href="https://go2my.link/forgot-password">', $gate); // A new password, on live.
    assert_contains('<a href="https://go2my.link/resend-verification">', $gate); // A new link, on live.
});

test('#368: outside a page nothing keeps a sign-in, and the copy is the live one', function (): void
{
    if (!defined('G2ML_COMPONENT')) // The usual case in the test run.
    {
        assert_false(g2ml_signInKeptHere()); // No cookie is sent from a command.
    }

    if (!function_exists('g2ml_getEnvironment')) // page_init.php is not loaded.
    {
        assert_same('production', g2ml_signInCopyName()); // The live copy.
    }

    assert_same('', g2ml_signInCookieValue()); // A command carries no cookie.
});

test('#368: the role and organisation follow the account, without a new session number when nothing was held', function (): void
{
    $saved = $_SESSION; // Put back at the end.

    try
    {
        $_SESSION = ['user_uid' => 5]; // Nothing held yet.
        g2ml_signInRefreshAccount('User', '[default]'); // First fill.
        assert_same('User', $_SESSION['user_role']); // Filled.
        assert_same('[default]', $_SESSION['user_org_handle']); // Filled.
        assert_false(isset($_SESSION['_g2ml_session_created']), 'No new session number for a first fill'); // Not renewed.

        if (!function_exists('getUserAccountTypes')) // The account types would need the database.
        {
            g2ml_signInRefreshAccount('GlobalAdmin', '[default]'); // Promoted.
            assert_same('GlobalAdmin', $_SESSION['user_role']); // Follows the account.
        }
    }
    finally
    {
        $_SESSION = $saved; // As it was.
    }
});

test('#368: the cookie is sent from one place only, with HttpOnly, SameSite=Lax and the session cookie\'s rules', function (): void
{
    $session = g2mlSignInTest_read('web/_functions/session.php'); // The code.
    $send    = g2mlSignInTest_function($session, 'g2ml_signInCookieSend'); // The one sender.

    assert_true($send !== '', 'g2ml_signInCookieSend() is missing'); // There.
    assert_same(1, substr_count($session, 'setcookie($cookieName,'), 'One call sends the sign-in cookie'); // Only one.
    assert_true(strpos($send, 'headers_sent()') < strpos($send, 'setcookie('), 'headers_sent() is checked first'); // Guarded.
    assert_contains("'httponly' => true", $send); // Never readable by a script.
    assert_contains("'samesite' => 'Lax'", $send); // Not with forms from other sites.
    assert_contains("'path'     => '/'", $send); // The whole site.
    assert_contains('g2ml_sessionCookieDomain($environment, $componentDomain)', $send); // The session cookie's Domain rule.
    assert_contains('g2ml_sessionCookieSecure($environment, $_SERVER)', $send); // The session cookie's Secure rule.

    $total = 0; // Every file under web/ that names the cookie sender.

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/web/', FilesystemIterator::SKIP_DOTS)) as $file) // Each file.
    {
        if ($file->getExtension() === 'php') // PHP only.
        {
            $total += substr_count((string) file_get_contents($file->getPathname()), 'setcookie($cookieName,'); // Counted (the list's own entry ends with a bracket).
        }
    }

    assert_same(1, $total, 'Nothing else under web/ sends it'); // One place.
});

test('#368: page start-up loads the settings, checks the session, then tries the cookie, then the test-site gate', function (): void
{
    $pageInit = g2mlSignInTest_read('web/_includes/page_init.php'); // The start-up.
    $code     = ''; // Without comments, so a comment naming a step does not count.

    foreach (token_get_all($pageInit) as $token) // Each token.
    {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) // A comment.
        {
            continue; // Left out.
        }

        if (is_array($token)) // A token with text.
        {
            $code .= $token[1]; // Kept.
        }
        else
        {
            $code .= $token; // Kept.
        }
    }

    $start    = strpos($code, 'session_start();'); // The session.
    $settings = strpos($code, 'loadSettingsCache();'); // The settings.
    $check    = strpos($code, 'validateUserSession()'); // The session check.
    $rebuild  = strpos($code, 'g2ml_signInRebuild()'); // The cookie.
    $gate     = strpos($code, 'g2ml_testGateEnforce();'); // The gate.

    assert_true($start !== false && $settings !== false && $check !== false && $rebuild !== false && $gate !== false, 'A step is missing'); // All there.
    assert_true($start < $settings, 'The session starts before the settings load'); // Order.
    assert_true($settings < $check, 'The settings load before the session check, which needs the lengths'); // Order.
    assert_true($check < $rebuild, 'The cookie is tried only after the session check'); // Order.
    assert_true($rebuild < $gate, 'The test-site gate sees a sign-in made from the cookie'); // Order.
    assert_same(1, substr_count($code, 'loadSettingsCache();'), 'The settings are loaded once'); // Once.
});

test('#368: every sign-in check refuses closed accounts, and renewal never revives an ended sign-in', function (): void
{
    $session = g2mlSignInTest_read('web/_functions/session.php'); // The code.

    foreach (['validateUserSession', 'g2ml_signInRebuild'] as $name) // Both look-ups.
    {
        $body = g2mlSignInTest_function($session, $name); // The function.

        foreach (['`s`.`isActive` = 1', '`s`.`expiresAt` > NOW()', '`u`.`isActive` = 1', '`u`.`isSuspended` = 0', '`u`.`emailVerified` = 1', '`u`.`forcePasswordReset` = 0'] as $condition) // Each rule.
        {
            assert_contains($condition, $body, $name); // In the statement.
        }
    }

    assert_contains('WHERE `sessionUID` = ? AND `isActive` = 1 AND `expiresAt` > NOW()', g2mlSignInTest_function($session, 'g2ml_signInRenew')); // Inside the same statement.
    assert_contains('AND `isActive` = 1 AND `expiresAt` > NOW()', g2mlSignInTest_function($session, 'g2ml_signInRotateToken')); // The same for a new token.
});

test('#368: the cookie is refused, and deleted, on every failed rule; a database fault keeps it', function (): void
{
    $rebuild = g2mlSignInTest_function(g2mlSignInTest_read('web/_functions/session.php'), 'g2ml_signInRebuild'); // The rebuild.

    $shape  = strpos($rebuild, 'g2ml_signInTokenShapeOK($cookieToken)'); // The shape check.
    $lookup = strpos($rebuild, 'dbSelectOne('); // The look-up.
    assert_true($shape !== false && $lookup !== false && $shape < $lookup, 'A badly shaped cookie never reaches the database'); // Order.

    assert_contains("if (!isset(\$row['staysSignedIn']) || (int) \$row['staysSignedIn'] !== 1)", $rebuild); // Ticked only.
    assert_contains("if (!isset(\$row['copyName']) || (string) \$row['copyName'] !== g2ml_signInCopyName())", $rebuild); // This copy only.
    assert_contains('g2ml_signInDeviceChanged($deviceThen, $deviceNow)', $rebuild); // The device.
    assert_contains("logActivity('login', 'kept_signin_device_changed', 403", $rebuild); // A security record.
    assert_same(7, substr_count($rebuild, 'g2ml_signInCookieForget();'), 'Shape, no row, unticked, other copy, unused too long, other device, safety net'); // Each refusal deletes it.
    assert_contains("if (\$row === false)\n    {\n        return false; // The cookie is kept.", $rebuild); // A fault keeps it.

    // What a successful rebuild does, in order.
    $steps = ['g2ml_signInFreshStart(', "\$_SESSION['session_token'] = \$cookieToken;", 'g2ml_signInFillSession(', "logActivity('login', 'success', 200", 'g2ml_signInKeepUp('];
    $last  = 0; // Where the previous step was.

    foreach ($steps as $step) // Each step.
    {
        $where = strpos($rebuild, $step); // Where it is.
        assert_true($where !== false && $where > $last, $step . ' is missing or out of order'); // In order.
        $last = (int) $where; // Next.
    }

    assert_false(str_contains($rebuild, 'g2ml_sendEmail') || str_contains($rebuild, '_g2ml_sendNewLoginAlert'), 'No new-device e-mail'); // None.
    assert_contains('two-step sign-in', $rebuild); // The note for later.
    assert_contains('D-095', $rebuild); // Says where D-095 is enforced instead (#365).
    assert_contains('g2ml_termsGateEnforce()', $rebuild); // Names the check that does it.

    $fresh = g2mlSignInTest_function(g2mlSignInTest_read('web/_functions/session.php'), 'g2ml_signInFreshStart'); // The first steps.

    foreach (['session_regenerate_id(true);', 'g2ml_csrfForgetResults();', 'g2ml_formStashKeepOnlyFor($userUID);', "unset(\$_SESSION['_g2ml_signin_ended_uid']);"] as $step) // Each one.
    {
        assert_contains($step, $fresh); // Done.
    }
});

test('#368: every way of signing in shares the first steps and the filling of the session', function (): void
{
    $auth = g2mlSignInTest_read('web/_functions/auth.php'); // Sign-in by password.
    $gate = g2mlSignInTest_read('web/_functions/test_gate.php'); // The test-site hand-over.

    $login = g2mlSignInTest_function($auth, 'loginUser'); // The password sign-in.
    assert_contains('g2ml_signInFreshStart((int) $user[\'userUID\']);', $login); // First steps.
    assert_contains('createUserSession((int) $user[\'userUID\'], $staysSignedIn, (string) $user[\'role\']);', $login); // The tick is passed on.
    assert_contains('g2ml_signInFillSession($user);', $login); // Filled.
    assert_false(str_contains($login, "\$_SESSION['user_role']"), 'loginUser() fills nothing itself'); // Shared.

    $handOver = g2mlSignInTest_function($gate, 'g2ml_testGateSignInUser'); // The hand-over.
    assert_contains('g2ml_signInFreshStart($userUID);', $handOver); // First steps.
    assert_contains('createUserSession($userUID, false, (string) $user[\'role\']);', $handOver); // Never ticked.
    assert_contains('g2ml_signInFillSession($user);', $handOver); // Filled.
});

test('#368: signing out deletes the cookie; a password change and "sign out all others" give a new token', function (): void
{
    $session = g2mlSignInTest_read('web/_functions/session.php'); // The code.
    $destroy = g2mlSignInTest_function($session, 'destroyUserSession'); // Signing out.

    assert_contains('g2ml_signInCookieForget();', $destroy); // Deleted.
    assert_contains('UPDATE `tblUserSessions` SET `isActive` = 0 WHERE `sessionToken` = ?', $destroy); // Its sign-in ended.
    assert_contains('UPDATE `tblUserSessions` SET `isActive` = 0 WHERE `userUID` = ? AND `copyName` = ? AND `isActive` = 1', $destroy); // A test copy's other addresses too.

    $change = g2mlSignInTest_function(g2mlSignInTest_read('web/_functions/auth.php'), 'changePassword'); // Password change.
    assert_true(strpos($change, "if (\$outcome !== 'saved')") < strpos($change, 'g2ml_signInRotateToken();'), 'A new token only once the password is saved'); // Order.

    assert_contains('g2ml_signInRotateToken();', g2mlSignInTest_read('web/Go2My.Link/_admin/public_html/pages/profile/sessions/index.php')); // Sign out all others.
    assert_contains("UPDATE `tblUserSessions` SET `isActive` = 0 WHERE `userUID` = ? AND `copyName` = ? AND `isActive` = 1", g2mlSignInTest_function(g2mlSignInTest_read('web/_functions/test_gate.php'), 'g2ml_testAccessRevoke')); // Removed from a test site.
});

test('#368: the sign-in page has a "Keep me signed in" box that starts unticked (D-100)', function (): void
{
    $page = g2mlSignInTest_read('web/Go2My.Link/public_html/pages/login/index.php'); // The page.

    assert_contains('type="checkbox" name="stay_signed_in" id="login-stay-signed-in" value="1" aria-describedby="login-stay-signed-in-help"', $page); // The box, described.
    assert_contains('<label class="form-check-label" for="login-stay-signed-in">', $page); // Labelled.
    assert_contains("<?php if (\$staySignedInTicked) { echo ' checked=\"checked\"'; }", $page); // Ticked only when the person ticked it.
    assert_contains("\$staySignedInTicked = (isset(\$_POST['stay_signed_in']) && \$_POST['stay_signed_in'] === '1');", $page); // Only an exact "1".
    assert_contains('loginUser($email, $password, $staysSignedIn);', $page); // Passed on.
    assert_same(1, substr_count($page, 'checked="checked"'), 'Nothing else ticks it'); // Once.
});

test('#368: the staff page is for global administrators only, read-only on a test copy, and records each change', function (): void
{
    $page = g2mlSignInTest_read('web/Go2My.Link/_admin/public_html/pages/staff/sign-in-length/index.php'); // The page.

    $refuse = strpos($page, "if (!hasMinimumRole(\$staffUserRole, 'GlobalAdmin'))"); // Role check.
    $post   = strpos($page, "if (\$_SERVER['REQUEST_METHOD'] === 'POST')"); // The form.
    assert_true($refuse !== false && $post !== false && $refuse < $post, 'Refused before anything else'); // Order.
    assert_contains('g2ml_renderAccessDenied(', $page); // With a 403.

    $testCopy = strpos($page, 'if (!$isLiveCopy)'); // Test copies.
    $token    = strpos($page, "g2ml_validateCSRFToken(\$csrfToken, 'signin_length')"); // Form token.
    $save     = strpos($page, 'setSetting('); // Saving.
    assert_true($testCopy !== false && $token !== false && $save !== false && $testCopy < $token && $token < $save, 'Test copy, then token, then saving'); // Order.
    assert_contains('http_response_code(403);', $page); // A test copy answers 403.
    assert_contains("logActivity('signin_length_changed', \$logStatus, \$logCode", $page); // Recorded.
    assert_contains('g2ml_signInApplyShorterLength(false, $newDays * 86400)', $page); // Shorter applies at once.
    assert_contains('g2ml_signInApplyShorterLength(true, $newHours * 3600)', $page); // For administrators too.
    assert_contains('<label for="signin-length-days"', $page); // Labelled.
    assert_contains('<label for="signin-length-admin-hours"', $page); // Labelled.
    assert_contains('min="1" max="365"', $page); // The limits.
    assert_contains('min="1" max="720"', $page); // The limits.

    assert_contains('/staff/sign-in-length', g2mlSignInTest_read('web/_includes/nav.php')); // In the menu.
    assert_true(in_array('signin_length_changed', g2ml_activityStaffActions(), true), 'Kept as a staff action'); // Always kept.
    assert_true(in_array('kept_signin_device_changed', g2ml_activitySecurityRecords()['login'], true), 'Kept as a security record'); // Always kept.
});

test('#368: the new code uses no shorthand', function (): void
{
    $session = g2mlSignInTest_read('web/_functions/session.php'); // The code.
    $section = substr($session, (int) strpos($session, '// 🍪 "Keep me signed in" (#368')); // The new section.

    // Each piece of new code to be checked for shorthand, labelled by where it comes from.
    $parts = [
        'session.php #368 section' => '<?php ' . $section,
        'createUserSession'        => '<?php ' . g2mlSignInTest_function($session, 'createUserSession'),
        'validateUserSession'      => '<?php ' . g2mlSignInTest_function($session, 'validateUserSession'),
        'destroyUserSession'       => '<?php ' . g2mlSignInTest_function($session, 'destroyUserSession'),
        'staff page'               => g2mlSignInTest_read('web/Go2My.Link/_admin/public_html/pages/staff/sign-in-length/index.php'),
    ];

    foreach ($parts as $label => $source) // Each part.
    {
        assert_same([], g2mlSignInTest_shorthand($source), $label); // None.
    }
});

test('#368: seed 116 holds every new word with the same English as the code, and the two settings', function (): void
{
    $seed = g2mlSignInTest_read('web/_sql/seeds/116_signin_length.sql'); // The seed.

    preg_match_all("~^\\('en-GB', '([a-z0-9_.]+)', '((?:[^']|'')*)',~m", $seed, $rows, PREG_SET_ORDER); // Each row.

    $seeded = []; // Key to English.

    foreach ($rows as $row) // Each row.
    {
        $seeded[$row[1]] = str_replace("''", "'", $row[2]); // Undo the doubled quote.
    }

    $files = [
        'web/Go2My.Link/_admin/public_html/pages/staff/sign-in-length/index.php', // The staff page.
        'web/Go2My.Link/public_html/pages/login/index.php', // The tick box.
        'web/Go2My.Link/public_html/pages/help/index.php', // The help answer.
        'web/Go2My.Link/public_html/pages/legal/accessibility/index.php', // The statement.
        'web/_functions/test_gate.php', // The gate's links to the live site.
    ];

    $checked = 0; // How many sentences were compared.

    foreach ($files as $file) // Each file.
    {
        preg_match_all("~(?:g2ml_words|g2ml_testGateText)\\('((?:signin_length|login\\.stay_signed_in|help\\.home\\.qa_form_time_a|accessibility\\.known_idle|test_gate\\.(?:account_help|forgot_password|resend_confirmation))[a-z0-9_.]*)', '((?:[^'\\\\]|\\\\.)*)'~", g2mlSignInTest_read($file), $calls, PREG_SET_ORDER); // Its new sentences.

        foreach ($calls as $call) // Each sentence.
        {
            assert_true(isset($seeded[$call[1]]), $call[1] . ' has no row in seed 116'); // Seeded.
            assert_same($seeded[$call[1]], stripslashes($call[2]), $call[1] . ' differs between ' . $file . ' and seed 116'); // The same words.
            $checked++; // Counted.
        }
    }

    assert_true($checked >= 35, 'Only ' . $checked . ' sentences were found'); // The pages have their words.
    assert_contains("'nav.staff_signin_length', 'Staff: how long sign-ins last'", $seed); // The menu.
    assert_contains("echo 'Staff: how long sign-ins last';", g2mlSignInTest_read('web/_includes/nav.php')); // The same English in the menu.

    foreach (['security.signin_lifetime_days', 'security.signin_lifetime_admin_hours'] as $setting) // Each new setting.
    {
        assert_contains("('" . $setting . "', 'System', NULL,", $seed); // Seeded.
    }

    assert_contains("('security.signin_lifetime_days', 'System', NULL,\n '30', '30',", $seed); // Thirty days (D-099).
    assert_contains("('security.signin_lifetime_admin_hours', 'System', NULL,\n '24', '24',", $seed); // Twenty-four hours (D-101).
    assert_same(2, substr_count($seed, "\nON DUPLICATE KEY UPDATE"), 'Settings keep their values; the two rewritten sentences are replaced'); // Both kinds.
    assert_contains("ON DUPLICATE KEY UPDATE `translationValue` = VALUES(`translationValue`);", $seed); // The rewritten sentences.
});

test('#368: migration 058 adds both columns the safe way, with an undo, and the schema has them', function (): void
{
    $migration = g2mlSignInTest_read('web/_sql/migrations/058_signin_length.sql'); // The migration.
    $undo      = g2mlSignInTest_read('web/_sql/migrations_undo/058_signin_length.sql'); // Its undo.
    $schema    = g2mlSignInTest_read('web/_sql/schema/013_core_users.sql'); // A new site.

    assert_contains("AND `COLUMN_NAME`  = 'copyName'", $migration); // Checked first.
    assert_contains("AND `COLUMN_NAME`  = 'staysSignedIn'", $migration); // Checked first.
    assert_contains('ADD COLUMN `copyName` VARCHAR(16) DEFAULT NULL', $migration); // Added.
    assert_contains('ADD COLUMN `staysSignedIn` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0', $migration); // Added, unticked for existing rows.
    assert_contains('DROP PROCEDURE IF EXISTS `sp_migration_058_add_signin_columns`;', $migration); // Tidied up.

    assert_contains('`staysSignedIn` = 1 AND `isActive` = 1 AND `expiresAt` > NOW()', $undo); // Refuses while kept sign-ins are on.
    assert_contains('DROP COLUMN `staysSignedIn`', $undo); // Removes.
    assert_contains('DROP COLUMN `copyName`', $undo); // Removes.

    assert_contains('`copyName`              VARCHAR(16)         DEFAULT NULL', $schema); // New sites.
    assert_contains('`staysSignedIn`         TINYINT(1) UNSIGNED NOT NULL DEFAULT 0', $schema); // New sites.
});

test('#368 review 2: organisation changes never lower a global administrator, and invitations open the live site from a test copy', function (): void
{
    require_once dirname(__DIR__, 2) . '/web/_functions/org.php'; // The code under test.

    assert_same('GlobalAdmin', g2ml_orgRoleToStore(true, 'Admin')); // Kept.
    assert_same('GlobalAdmin', g2ml_orgRoleToStore(true, 'User')); // Kept.
    assert_same('Admin', g2ml_orgRoleToStore(false, 'Admin')); // The organisation role.
    assert_same('User', g2ml_orgRoleToStore(false, 'User')); // The organisation role.

    $org = g2mlSignInTest_read('web/_functions/org.php'); // The code.

    foreach (['createOrganisation' => 'creatorIsGlobalAdmin', 'acceptInvitation' => 'inviteeIsGlobalAdmin', 'removeMember' => 'memberIsGlobalAdmin'] as $name => $flag) // Each change that writes a role.
    {
        $body  = g2mlSignInTest_function($org, $name); // The function.
        $read  = strpos($body, '$' . $flag . ' = g2ml_orgIsGlobalAdmin('); // Read before anything changes.
        $write = strpos($body, 'UPDATE tblUsers SET orgHandle'); // The role is written.

        // New SQL is written with backticked names (#379).
        if ($write === false)
        {
            $write = strpos($body, 'UPDATE `tblUsers` SET `orgHandle`'); // The same, backticked.
        }

        $keep  = strpos($body, 'g2ml_orgKeepGlobalAdmin('); // Put back after the account types.
        assert_true($read !== false && $write !== false && $keep !== false && $read < $write && $write < $keep, $name . ': read, write, then keep'); // Order.
        assert_contains('g2ml_orgRoleToStore($' . $flag, $body, $name); // The role written.
    }

    assert_false(str_contains($org, "role = 'Admin' WHERE"), 'A fixed Admin role is still written'); // Gone.
    assert_false(str_contains($org, "role = 'User' WHERE"), 'A fixed User role is still written'); // Gone.
    assert_contains("g2ml_accountLinkURL('/invite?token=' . urlencode(\$token))", g2mlSignInTest_function($org, 'inviteMember')); // The live site from a test copy.
});
