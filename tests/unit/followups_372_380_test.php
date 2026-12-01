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
 * Unit tests — follow-ups #372, #376, #377 and #380
 * ============================================================================
 *
 * Without a database:
 *   #372  signing out needs the button's form and token, on both sites; the
 *         signed-in devices page has no English written only in the code.
 *   #376  unread settings never cut a sign-in; Chrome, Firefox and Opera on
 *         an iPhone are recognised; an organisation administrator cannot
 *         remove a global administrator; createOrganisation() keeps the role.
 *   #377  unread settings never switch the anti-robot check off; a site key
 *         may equal no secret key, either way round; no CAPTCHA constants.
 *   #380  an unreadable sign-in choice shows no password box; going back to
 *         "stay" ends the test site's sign-ins; a test site's devices page
 *         touches only its own sign-ins; the hand-over page's policy.
 * The database parts are in tests/integration/followups_372_380_test.php.
 *
 * Code that needs stand-ins runs in a separate PHP process, so the stand-ins
 * never meet the real functions other tests load.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #372, #376, #377, #380
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

require_once dirname(__DIR__, 2) . '/web/_functions/security.php'; // Tokens and words.
require_once dirname(__DIR__, 2) . '/web/_functions/session.php'; // Sign-ins and devices.
require_once dirname(__DIR__, 2) . '/web/_functions/auth.php'; // The sign-out rules.
require_once dirname(__DIR__, 2) . '/web/_functions/captcha_settings.php'; // The key rules (loads captcha.php).
require_once dirname(__DIR__, 2) . '/web/_functions/test_gate.php'; // The test-site gate.

/**
 * A file of the repository, as text.
 *
 * @param  string $path  Relative to the repository.
 * @return string
 */
function g2mlFollowTest_read(string $path): string
{
    return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $path); // The whole file.
}

/**
 * Run PHP code in a separate process and decode the JSON it prints.
 *
 * @param  string $code  The code, without the opening tag.
 * @return mixed
 */
function g2mlFollowTest_run(string $code): mixed
{
    $file = tempnam(sys_get_temp_dir(), 'g2mlfollow'); // A throwaway script.
    file_put_contents($file, "<?php\ndeclare(strict_types=1);\nerror_reporting(E_ALL);\n" . $code); // Written.
    $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 ' . escapeshellarg($file) . ' 2>/dev/null'); // Run; the server log (standard error) is left out.
    unlink($file); // Removed.

    $decoded = json_decode(trim($output), true); // Its answer.

    if ($decoded === null) // Not JSON: show what it printed.
    {
        throw new RuntimeException('The separate process printed: ' . $output); // Stop the test.
    }

    return $decoded; // The answer.
}

/**
 * The text of one function, from its first line to its closing brace.
 *
 * @param  string $source  A file.
 * @param  string $name    The function's name.
 * @return string
 */
function g2mlFollowTest_function(string $source, string $name): string
{
    if (preg_match('/function ' . preg_quote($name, '/') . '\(.*?\n}\n/s', $source, $found) !== 1) // Not found.
    {
        return ''; // Nothing.
    }

    return $found[0]; // The function.
}

// ============================================================================
// #372 — signing out
// ============================================================================

test('#372: only a form with a good token signs anybody out; anything else shows the button', function (): void
{
    assert_same('sign_out', g2ml_signOutAction('POST', true, true)); // The button's form.
    assert_same('sign_out', g2ml_signOutAction('post', true, true)); // Any spelling of the method.
    assert_same('refused', g2ml_signOutAction('POST', true, false)); // Old, used or forged.
    assert_same('confirm', g2ml_signOutAction('GET', true, true)); // A link, even if a token were checked.
    assert_same('confirm', g2ml_signOutAction('GET', true, false)); // A link or an image.
    assert_same('confirm', g2ml_signOutAction('HEAD', true, false)); // Any other method.
    assert_same('signed_out', g2ml_signOutAction('GET', false, false)); // Nobody signed in.
    assert_same('signed_out', g2ml_signOutAction('POST', false, true)); // Nobody to sign out.

    assert_same('/?logged_out=1', g2ml_signOutNextAddress('main', true)); // The home page says so.
    assert_same('/', g2ml_signOutNextAddress('main', false)); // Just the home page.
    assert_same('/logout', g2ml_signOutNextAddress('admin', true)); // The dashboard's own page.
    assert_same('/logout', g2ml_signOutNextAddress('admin', false)); // The same.
});

test('#372: the shared page checks the token only for a form, and signs out only after "sign_out"', function (): void
{
    $page = g2mlFollowTest_read('web/_includes/sign_out_page.php'); // The page.

    assert_contains("if (\$signOutMethod === 'POST' && \$signOutSignedIn)", $page); // A form from a signed-in person only.
    assert_contains("g2ml_validateCSRFToken(g2ml_postedText('_csrf_token'), 'sign_out')", $page); // Its own token name.
    $decide = strpos($page, '$signOutAction = g2ml_signOutAction('); // The decision.
    $logout = strpos($page, 'logoutUser();'); // The sign-out.
    $guard  = strpos($page, "if (\$signOutAction === 'sign_out')"); // Only then.
    assert_true($decide !== false && $guard !== false && $logout !== false && $decide < $guard && $guard < $logout, 'logoutUser() runs before the decision'); // In that order.
    assert_same(1, substr_count($page, 'logoutUser();'), 'logoutUser() is called in more than one place'); // Once.
    assert_contains("header('Location: ' . g2ml_signOutNextAddress(\$signOutSite, true), true, 303);", $page); // A fresh request on the same site.
    assert_contains("header('Cache-Control: no-store, private');", $page); // The token is never stored.
    assert_contains('<form method="post" action="/logout"', $page); // The button's form.
    assert_contains("g2ml_csrfField('sign_out')", $page); // With its token.

    foreach (['web/Go2My.Link/public_html/pages/logout/index.php' => 'main', 'web/Go2My.Link/_admin/public_html/pages/logout/index.php' => 'admin'] as $file => $site) // Both sites.
    {
        $source = g2mlFollowTest_read($file); // The page.
        assert_contains("\$signOutSite = '" . $site . "';", $source, $file); // Its site.
        assert_contains("require G2ML_INCLUDES . DIRECTORY_SEPARATOR . 'sign_out_page.php';", $source, $file); // The shared page.
        assert_false(str_contains($source, 'logoutUser('), $file . ' signs out by itself'); // Only through the shared page.
    }
});

test('#372: both menus post a form with a token to their own site, and nothing links straight to signing out', function (): void
{
    $nav = g2mlFollowTest_read('web/_includes/nav.php'); // The menu.
    assert_contains('<form method="post" action="/logout" class="m-0">', $nav); // A form, on this site.
    assert_contains("g2ml_csrfField('sign_out')", $nav); // With its token.
    assert_contains('<button type="submit" class="dropdown-item">', $nav); // A real button: no JavaScript needed.
    assert_false(str_contains($nav, "href=\"<?php echo g2ml_mainSiteURL('/logout')"), 'The menu still links to signing out'); // No link.

    $terms = g2mlFollowTest_read('web/_includes/terms_accept_page.php'); // The Terms page.
    assert_contains("g2ml_sanitiseOutput('/logout')", $terms); // A link to this site's button page, which still works without JavaScript.

    // The dashboard lets this one page answer people who are not signed in.
    $router = g2mlFollowTest_read('web/Go2My.Link/_admin/public_html/index.php'); // The dashboard's router.
    assert_contains("\$isSignOutPage = (\$resolved['file'] !== null && \$resolved['segments'] === ['logout']);", $router); // Exactly that page.
    assert_contains("if (!\$isSignOutPage)\n{\n    requireAuth('User');", $router); // Everything else is checked.

    // The dashboard's security policy allows forms to post to itself only, so
    // its form, and where the browser goes next, are on the dashboard itself.
    $policy = g2mlFollowTest_read('web/Go2My.Link/_admin/public_html/.htaccess'); // Its headers.
    assert_contains("form-action 'self'\"", $policy); // Itself only.
    assert_same('/logout', g2ml_signOutNextAddress('admin', true)); // A path on the same site.
    assert_true(g2ml_termsGatePlaceAllowed('Admin', 'route:logout'), 'Someone who has not accepted the Terms cannot sign out of the dashboard'); // Open.
});

test('#372: the signed-in devices page writes every message through the words', function (): void
{
    $page = g2mlFollowTest_read('web/Go2My.Link/_admin/public_html/pages/profile/sessions/index.php'); // The page.

    assert_same(0, preg_match("/\\\$action(Success|Error)\\s*=\\s*'[^']/", $page), 'A message is written in English only'); // None.
    assert_same(0, preg_match("/\\\$action(Success|Error)\\s*=\\s*\\\$count\\s*\\./", $page), 'A count message is built in English'); // None.

    foreach (['Session revoked successfully', 'session(s) revoked', 'No other active sessions', 'Unable to identify', 'No active sessions found', 'Revoke this session?', 'Sign out of all other devices? You will remain', '> Revoke', 'Showing <?php', 'Back to Profile', '>Sessions</li>', 'Last active:</strong>', "echo 'Just now'", "echo 'Unknown'"] as $english) // The old English.
    {
        assert_false(str_contains($page, $english), 'Still written in English: ' . $english); // Gone.
    }

    assert_contains("g2ml_sanitiseOutput(\$revokeAllQuestion)", $page); // The question, made safe for the attribute.
    assert_contains("json_encode(g2ml_words('sessions.revoke_all_confirm'", $page); // From the words.
});

test('#372 #376 #377 #380: seed 124 holds every new sentence word for word, and nothing else', function (): void
{
    $seed  = g2mlFollowTest_read('web/_sql/seeds/124_followups_sign_out_and_devices_words.sql'); // The seed.
    $seed .= g2mlFollowTest_read('web/_sql/seeds/126_expiry_and_signout_words.sql'); // The two later sentences (#382).
    $files = [ // Where each family of keys is used.
        'signout.'                              => ['web/_includes/sign_out_page.php', 'web/Go2My.Link/public_html/pages/logout/index.php', 'web/Go2My.Link/_admin/public_html/pages/logout/index.php'],
        'sessions.'                             => ['web/Go2My.Link/_admin/public_html/pages/profile/sessions/index.php'],
        'captcha_settings.warning_open_forms'   => ['web/Go2My.Link/_admin/public_html/pages/staff/captcha/index.php'],
        'org.members_error_remove_global_admin' => ['web/_functions/org.php'],
        'test_access.signin_'                   => ['web/Go2My.Link/_admin/public_html/pages/staff/test-access/index.php'],
    ];
    $used = []; // key => English.

    foreach ($files as $prefix => $paths) // Each family.
    {
        foreach ($paths as $path) // Each file.
        {
            preg_match_all("/(?:g2ml_words|g2ml_testGateText)\\(\\s*'([a-z0-9_.]+)',\\s*'((?:[^'\\\\]|\\\\.)*)'/", g2mlFollowTest_read($path), $calls, PREG_SET_ORDER); // Every use.

            foreach ($calls as $call) // Each use.
            {
                if (str_starts_with($call[1], $prefix)) // One of the new ones.
                {
                    $english = str_replace("\\'", "'", $call[2]); // The text.

                    if (isset($used[$call[1]])) // Used twice.
                    {
                        assert_same($used[$call[1]], $english, $call[1] . ' has two Englishes'); // The same both times.
                    }

                    $used[$call[1]] = $english; // Seen.
                }
            }
        }
    }

    assert_true(count($used) >= 40, 'Too few words found: ' . count($used)); // The search works.

    foreach ($used as $key => $english) // Each key.
    {
        assert_contains("('en-GB', '" . $key . "', '" . str_replace("'", "''", $english) . "', ", $seed, $key); // Seeded the same.
    }

    // 'signout.refused' stays in seed 124; seed 126 replaced it with 'signout.refused_stale' (#382).
    assert_same(count($used) + 1, substr_count($seed, "('en-GB', '"), 'Seeds 124 and 126 hold words no code uses'); // Nothing else extra.
    assert_contains('INSERT IGNORE INTO `tblTranslations`', $seed); // A translation already chosen is kept.
    assert_false((bool) preg_match('/^\s*(UPDATE|DELETE|REPLACE)\b/mi', $seed), 'Seed 124 changes existing rows'); // Plain inserts only.
});

// ============================================================================
// #376 — sign-ins, devices and organisations
// ============================================================================

test('#376: Chrome, Firefox and Opera on an iPhone or iPad are recognised, so a copied cookie is caught', function (): void
{
    $chrome  = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/120.0.6099.119 Mobile/15E148 Safari/604.1'; // Chrome on an iPhone.
    $firefox = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) FxiOS/121.0 Mobile/15E148 Safari/605.1.15'; // Firefox on an iPhone.
    $opera   = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1 OPiOS/16.0.14.122053'; // Opera on an iPhone.
    $safari  = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1'; // Safari on an iPhone.
    $ipad    = 'Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/120.0.6099.119 Mobile/15E148 Safari/604.1'; // Chrome on an iPad.

    assert_same('Chrome on iOS', parseDeviceInfo($chrome)); // Was "Unknown browser on iOS".
    assert_same('Firefox on iOS', parseDeviceInfo($firefox)); // Was "Unknown browser on iOS".
    assert_same('Opera on iOS', parseDeviceInfo($opera)); // Was "Safari on iOS".
    assert_same('Safari on iOS', parseDeviceInfo($safari)); // Unchanged.
    assert_same('Chrome on iOS', parseDeviceInfo($ipad)); // The iPad too.

    assert_true(g2ml_signInDeviceKnown(parseDeviceInfo($chrome)), 'Chrome on an iPhone is still unknown'); // Known now.
    assert_true(g2ml_signInDeviceChanged('Chrome on iOS', parseDeviceInfo($safari)), 'A Chrome cookie copied into Safari is not noticed'); // Caught.
    assert_false(g2ml_signInDeviceChanged('Chrome on iOS', parseDeviceInfo($chrome)), 'The same browser counts as changed'); // The same.
    assert_false(g2ml_signInDeviceChanged('Chrome on macOS', 'Chrome on iOS'), 'Desktop mode counts as another device'); // One family (#368).
    assert_same('Chrome on Windows', parseDeviceInfo('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36')); // Desktop unchanged.
});

test('#376: when the settings cannot be read, no sign-in is cut, ended or renewed by the built-in lengths', function (): void
{
    $root = dirname(__DIR__, 2); // The repository.
    $code = 'function g2ml_settingsReadNow(): bool { return $GLOBALS["read"]; }' . "\n" // Whether the settings were read.
        . 'function dbUpdate(string $sql, string $types = "", array $params = []): int|false { $GLOBALS["writes"][] = $sql; return 1; }' . "\n" // Records every write.
        . '$logFile = tempnam(sys_get_temp_dir(), "g2mllog"); ini_set("error_log", $logFile);' . "\n" // The server log, to count its lines.
        . 'require ' . var_export($root . '/web/_functions/security.php', true) . ';' . "\n" // Tokens.
        . 'require ' . var_export($root . '/web/_functions/session.php', true) . ';' . "\n" // The code under test.
        . '$_SESSION = []; $out = [];' . "\n" // A plain session.
        . '$old = ["accountRole" => "User", "accountOrgHandle" => "[default]", "staysSignedIn" => 0, "secondsLeft" => 3600, "secondsUsed" => 200000, "sessionUID" => 7];' . "\n" // Unticked, older than the built-in 24 hours.
        . '$ticked = ["accountRole" => "User", "accountOrgHandle" => "[default]", "staysSignedIn" => 1, "secondsLeft" => 80 * 86400, "secondsUsed" => 5 * 86400, "secondsIdle" => 3 * 86400, "sessionUID" => 8];' . "\n" // Ticked, longer than the built-in 30 days.
        . 'foreach ([false, true] as $read) { $GLOBALS["read"] = $read; $GLOBALS["writes"] = []; file_put_contents($logFile, "");' . "\n" // Unread, then read.
        . '  $out[] = ["old" => g2ml_signInKeepUp($old, str_repeat("a", 64)), "oldWrites" => count($GLOBALS["writes"])];' . "\n" // The unticked one.
        . '  $GLOBALS["writes"] = [];' . "\n" // Counted afresh.
        . '  $out[] = ["ticked" => g2ml_signInKeepUp($ticked, str_repeat("b", 64)), "tickedWrites" => count($GLOBALS["writes"])];' . "\n" // The ticked one.
        . '  $GLOBALS["writes"] = [];' . "\n" // Counted afresh.
        . '  $out[] = ["cap" => g2ml_signInCapAccount(9, "GlobalAdmin"), "capWrites" => count($GLOBALS["writes"]), "log" => substr_count((string) file_get_contents($logFile), "#376")]; }' . "\n" // A promotion.
        . 'unlink($logFile); echo json_encode($out);'; // The answers.

    $answers = g2mlFollowTest_run($code); // Run.

    assert_same(['old' => true, 'oldWrites' => 0], $answers[0], 'Unread settings ended an unticked sign-in'); // Left alone.
    assert_same(['ticked' => true, 'tickedWrites' => 0], $answers[1], 'Unread settings cut or renewed a ticked sign-in'); // Left alone.
    assert_same(true, $answers[2]['cap'], 'Unread settings: the cut is reported as refused'); // Not a database refusal.
    assert_same(0, $answers[2]['capWrites'], 'Unread settings cut a new global administrator\'s sign-ins'); // Nothing cut.
    assert_true($answers[2]['log'] >= 1, 'Skipping the cut is not logged'); // Written down.

    assert_same(['old' => false, 'oldWrites' => 1], $answers[3], 'Read settings: an unticked sign-in past its length must end'); // Ended, as before.
    assert_same(true, $answers[4]['ticked'], 'Read settings: the ticked sign-in still has time left'); // Still on, after the cut.
    assert_true($answers[4]['tickedWrites'] >= 1, 'Read settings: a too-long ticked sign-in is not cut'); // Cut, as before.
    assert_true($answers[5]['capWrites'] >= 1, 'Read settings: a new global administrator\'s sign-ins are not cut'); // Cut, as before.
});

test('#376: an organisation administrator cannot remove a global administrator; createOrganisation() keeps the role', function (): void
{
    $org = g2mlFollowTest_read('web/_functions/org.php'); // The organisation code.

    $remove = g2mlFollowTest_function($org, 'removeMember'); // Removing a member.
    $read   = strpos($remove, '$memberIsGlobalAdmin = g2ml_orgIsGlobalAdmin($userUID);'); // Read first.
    $refuse = strpos($remove, "if (!hasMinimumRole(\$currentUser['role'], 'GlobalAdmin') && (\$member['role'] === 'GlobalAdmin' || \$memberIsGlobalAdmin))"); // Then refused.
    $write  = strpos($remove, "UPDATE tblUsers SET orgHandle = '[default]'"); // Before anything is written.
    assert_true($read !== false && $refuse !== false && $write !== false && $read < $refuse && $refuse < $write, 'The refusal does not come before the change'); // In that order.

    $create = g2mlFollowTest_function($org, 'createOrganisation'); // Creating one.
    assert_false(str_contains($create, "\$_SESSION['user_role']       = 'Admin';"), 'The session is still lowered to Admin'); // Gone.
    $keep = strpos($create, 'g2ml_orgKeepGlobalAdmin('); // The keep step.
    $role = strpos($create, "\$_SESSION['user_role'] = (string) \$creatorRole['role'];"); // The session follows the stored role.
    assert_true($keep !== false && $role !== false && $keep < $role, 'The session role is not read after the keep step'); // In that order.

    // The stored role is trusted only for an account with no global-administrator type row.
    $condition = g2ml_orgGlobalAdminCondition(); // The test.
    assert_same(4, substr_count('`u`.`userUID` = ? AND ' . $condition, '?'), 'The test does not take four values'); // As g2ml_orgIsGlobalAdmin() passes.
    assert_contains("NOT EXISTS (SELECT 1 FROM `tblUserAccountTypes` `uat2`", $condition); // No row of any kind...
    assert_contains("AND `u`.`role` = 'GlobalAdmin'", $condition); // ...before the stored role counts.
    assert_contains("`uat`.`isActive` = 1 AND (`uat`.`expiresAt` IS NULL OR `uat`.`expiresAt` > NOW())", $condition); // A type row counts only when on and in date.

    // The keep step checks again inside its own UPDATE.
    $keepStep = g2mlFollowTest_function($org, 'g2ml_orgKeepGlobalAdmin'); // The keep step.
    assert_contains("`role` <> 'GlobalAdmin' AND (\"", $keepStep); // Re-checked...
    assert_contains('"EXISTS (SELECT 1 FROM `tblUserAccountTypes` `uat`', $keepStep); // ...against an active type...
    assert_contains("OR NOT EXISTS (SELECT 1 FROM `tblUserAccountTypes` `uat2`", $keepStep); // Or no row at all.
    assert_false(str_contains($keepStep, "\$_SESSION['user_role'] = 'GlobalAdmin';"), 'The session is set without reading the stored role'); // Read back instead.

    // #379 is changing acceptInvitation() on another branch: this one leaves it alone.
    assert_contains('function acceptInvitation(string $token): array', $org); // Still there.
});

// ============================================================================
// #377 — the anti-robot check
// ============================================================================

test('#377: settings that cannot be read never switch the check off; forms that need it are refused', function (): void
{
    $ready = g2ml_captchaConfigFrom('site', 'secret', '', ''); // Keys set.
    assert_same($ready, g2ml_captchaConfigWhenRead(true, $ready)); // Read: as worked out.
    assert_same(['state' => 'unknown', 'provider' => '', 'siteKey' => '', 'secretKey' => ''], g2ml_captchaConfigWhenRead(false, g2ml_captchaConfigFrom('', '', '', ''))); // Unread: never "off".
    assert_same('unknown', g2ml_captchaConfigWhenRead(false, $ready)['state']); // Unread, whatever the values say.

    $root = dirname(__DIR__, 2); // The repository.
    $code = 'function getSetting(string $id, mixed $default = null): mixed { return $default; }' . "\n" // Every key reads as empty, as after a fault.
        . 'function g2ml_settingsReadNow(): bool { return $GLOBALS["read"]; }' . "\n" // Whether they were read.
        . 'function g2ml_getClientIP(): string { return "192.0.2.1"; }' . "\n" // An address.
        . 'require ' . var_export($root . '/web/_functions/captcha.php', true) . ';' . "\n" // The code under test.
        . '$GLOBALS["read"] = false; $unread = [g2ml_captchaCheck([]), g2ml_captchaConfig()["state"], g2ml_captchaPrepareWidget()["type"]];' . "\n" // After a fault.
        . '$GLOBALS["read"] = true; $read = [g2ml_captchaCheck([]), g2ml_captchaConfig()["state"]];' . "\n" // Read, and really empty.
        . 'echo json_encode(["unread" => $unread, "read" => $read]);'; // The answers.

    $answers = g2mlFollowTest_run($code); // Run.
    assert_same(['unavailable', 'unknown', 'none'], $answers['unread'], 'A settings fault let the form through'); // Refused, no box.
    assert_same(['not_configured', 'off'], $answers['read'], 'No keys at all must still mean no check'); // As before.

    // Sign-in counts an unknown check as switched on, so it asks only after failed tries.
    assert_contains("\$captchaConfigured = (g2ml_captchaConfig()['state'] !== 'off');", g2mlFollowTest_read('web/Go2My.Link/public_html/pages/login/index.php')); // Not "off".
    assert_contains("\$configured = (g2ml_captchaConfig()['state'] !== 'off');", g2mlFollowTest_read('web/_functions/test_gate.php')); // The gate's form too.
});

test('#377: the settings are tried once more, and only once, when the first read failed', function (): void
{
    $source = g2mlFollowTest_function(g2mlFollowTest_read('web/_functions/settings.php'), 'g2ml_settingsReadNow'); // The retry.
    assert_contains('static $triedAgain = false;', $source); // Remembered for the request.
    assert_same(1, substr_count($source, 'loadSettingsCache();'), 'Tried more than once'); // One retry.
    assert_contains("return (isset(\$GLOBALS['_g2ml_settings_loaded']['System']) && \$GLOBALS['_g2ml_settings_loaded']['System'] === true);", g2mlFollowTest_function(g2mlFollowTest_read('web/_functions/settings.php'), 'g2ml_settingsLoaded')); // Set only by a good read.
});

test('#377: a site key may be no secret key, whichever of the two is typed last', function (): void
{
    $keys = ['captcha.turnstile_site_key' => '', 'captcha.turnstile_secret_key' => '', 'captcha.recaptcha_site_key' => 'PUBLIC-1', 'captcha.recaptcha_secret_key' => 'rsecret', 'captcha.provider' => '']; // reCAPTCHA's site key is public.

    $secretIsOtherSite = g2ml_captchaSettingsPlan($keys, 'turnstile', 'save', 'tsite', 'PUBLIC-1', true); // A new secret equal to the other site key.
    assert_same('same', $secretIsOtherSite['error'], 'A secret equal to the other provider\'s public site key was let through'); // Refused (#377).
    assert_same([], $secretIsOtherSite['writes']); // Nothing to save.

    $siteIsOtherSecret = g2ml_captchaSettingsPlan($keys, 'turnstile', 'save', 'rsecret', 'tsecret', true); // A site key equal to the other secret.
    assert_same('same', $siteIsOtherSecret['error']); // Refused, as before.

    $ownPair = g2ml_captchaSettingsPlan($keys, 'turnstile', 'save', 'same-text', 'same-text', true); // Its own two keys the same.
    assert_same('same', $ownPair['error']); // Refused, as before.

    $fine = g2ml_captchaSettingsPlan($keys, 'turnstile', 'save', 'tsite', 'tsecret', true); // Different texts.
    assert_same('', $fine['error']); // Allowed.

    assert_true(g2ml_captchaSettingsSiteKeyIsASecret(['captcha.turnstile_site_key' => 'x', 'captcha.turnstile_secret_key' => 'y', 'captcha.recaptcha_site_key' => '', 'captcha.recaptcha_secret_key' => 'x'])); // Across providers.
    assert_false(g2ml_captchaSettingsSiteKeyIsASecret(['captcha.turnstile_site_key' => '', 'captcha.turnstile_secret_key' => '', 'captcha.recaptcha_site_key' => '', 'captcha.recaptcha_secret_key' => ''])); // Empty keys never match.
});

test('#377: no file still describes CAPTCHA constants, and the staff page warns about open forms', function (): void
{
    foreach (['web/_auth_keys/auth_creds.example.php', 'web/Go2My.Link/public_html/install/index.php'] as $file) // Both.
    {
        $text = g2mlFollowTest_read($file); // The file.
        assert_same(0, preg_match('/(RECAPTCHA|TURNSTILE)_(SITE|SECRET)_KEY/', $text), $file . ' still defines a CAPTCHA constant'); // Gone.
        assert_contains('/staff/captcha', $text, $file); // Points to the page instead.
        assert_false(str_contains($text, 'there is no settings screen'), $file . ' says there is no settings page'); // Not true since #374.
    }

    assert_contains("g2ml_words('captcha_settings.warning_open_forms'", g2mlFollowTest_read('web/Go2My.Link/_admin/public_html/pages/staff/captcha/index.php')); // Said on the page.

    $guide = g2mlFollowTest_read('docs/DEPLOYMENT.md'); // The recovery steps.
    assert_false(str_contains($guide, 'If it reports no row changed and the check still uses the wrong service, the'), 'The old wording is still there'); // Replaced.
    assert_contains('"0 rows affected" does not tell you which of two things happened', $guide); // The new wording.
});

// ============================================================================
// #380 — test-site sign-in
// ============================================================================

test('#380: an unreadable sign-in choice shows no password box and takes no password', function (): void
{
    assert_same(['verdict' => 'unavailable', 'mode' => 'stay'], g2ml_testGatePageChoice('sign_in', null)); // Cannot be read.
    assert_same(['verdict' => 'unavailable', 'mode' => 'stay'], g2ml_testGatePageChoice('refused', null)); // Signed in, not named: no "other account" form either.
    assert_same(['verdict' => 'unavailable', 'mode' => 'stay'], g2ml_testGatePageChoice('unavailable', 'stay')); // The check itself failed.
    assert_same(['verdict' => 'sign_in', 'mode' => 'live'], g2ml_testGatePageChoice('sign_in', 'live')); // Known.
    assert_same(['verdict' => 'sign_in', 'mode' => 'stay'], g2ml_testGatePageChoice('sign_in', 'stay')); // Known.

    $page = g2ml_testGatePage('unavailable', 'alpha', '', 'stay'); // What such a visitor sees.
    assert_false(str_contains($page, '<form'), 'The page still has a form'); // No form.
    assert_false(str_contains($page, 'type="password"'), 'The page still has a password box'); // No password.

    $gate = g2mlFollowTest_read('web/_functions/test_gate.php'); // The gate.
    $read = strpos($gate, '$formMode = g2ml_testSignInModeRead($copy);'); // The form reads the choice itself.
    $skip = strpos($gate, 'if ($formMode === null) // Not known'); // Unknown first.
    $try  = strpos($gate, '$error = g2ml_testGateHandleSignIn(); // Try to sign in.'); // Then the password.
    assert_true($read !== false && $skip !== false && $try !== false && $read < $skip && $skip < $try, 'The password is tried before an unknown choice is refused'); // In that order.
    assert_contains('$pageChoice = g2ml_testGatePageChoice($verdict, g2ml_testSignInModeRead($copy));', $gate); // The page uses the rule.
});

test('#380: going back to "stay" ends the test site\'s sign-ins and unused hand-overs', function (): void
{
    assert_true(g2ml_testSignInEndsSignIns('live', 'stay')); // From go2my.link sign-ins.
    assert_true(g2ml_testSignInEndsSignIns('shared', 'stay')); // The same.
    assert_true(g2ml_testSignInEndsSignIns('unknown', 'stay')); // Perhaps from them.
    assert_false(g2ml_testSignInEndsSignIns('stay', 'stay')); // No change.
    assert_false(g2ml_testSignInEndsSignIns('stay', 'live')); // Away from "stay".
    assert_false(g2ml_testSignInEndsSignIns('live', 'shared')); // Still go2my.link sign-ins.

    $gate = g2mlFollowTest_read('web/_functions/test_gate.php'); // The rules.
    $end  = g2mlFollowTest_function($gate, 'g2ml_testSignInEndCopy'); // The ending.
    assert_contains("UPDATE `tblUserSessions` SET `isActive` = 0 WHERE `copyName` = ? AND `isActive` = 1", $end); // That test site only.
    assert_contains("DELETE FROM `tblTestCopyHandOvers` WHERE `copyName` = ? AND `usedAt` IS NULL", $end); // Unused hand-overs too.
    $save = g2mlFollowTest_function($gate, 'g2ml_testSignInSave'); // The save.
    $saved = strpos($save, '$saved = setSetting('); // Saved first.
    $ended = strpos($save, '$ended = g2ml_testSignInEndCopy($copy);'); // Then ended.
    assert_true($saved !== false && $ended !== false && $saved < $ended, 'Sign-ins are ended before the choice is saved'); // In that order.
    assert_false(g2ml_testSignInEndCopy('production') !== false, 'The live site\'s sign-ins could be ended'); // Never.

    $page = g2mlFollowTest_read('web/Go2My.Link/_admin/public_html/pages/staff/test-access/index.php'); // The staff page.
    assert_contains("\$currentMode = 'unknown';", $page); // An unreadable choice can still be set back to "stay".
    assert_false(str_contains($page, "test_signin.staff_unreadable"), 'The old "keeps its own sign-in" sentence is still used'); // Replaced.
});

test('#380: a test site lists and ends only its own sign-ins; a password change still ends them all', function (): void
{
    assert_same(['scope' => 'all', 'copy' => ''], g2ml_signInDevicesScope(false, 'production', true)); // The live site: everything.
    assert_same(['scope' => 'all', 'copy' => ''], g2ml_signInDevicesScope(false, 'local', false)); // Local development too.
    assert_same(['scope' => 'copy', 'copy' => 'alpha'], g2ml_signInDevicesScope(true, 'alpha', true)); // A test site: its own.
    assert_same(['scope' => 'none', 'copy' => 'beta'], g2ml_signInDevicesScope(true, 'beta', false)); // Cannot tell: nothing.

    $page = g2mlFollowTest_read('web/Go2My.Link/_admin/public_html/pages/profile/sessions/index.php'); // The page.
    assert_contains('revokeSession($sessionUID, $userUID, true);', $page); // One device: this copy only.
    assert_contains('revokeAllOtherSessions($userUID, $currentToken, true);', $page); // All others: this copy only.
    assert_contains('listUserSessions($userUID, true);', $page); // The list: this copy only.

    $auth = g2mlFollowTest_read('web/_functions/auth.php'); // A password change.
    assert_contains('revokeAllOtherSessions($userUID, $keepToken)', $auth); // Every copy: the password is shared.

    $session = g2mlFollowTest_read('web/_functions/session.php'); // The functions.
    foreach (['listUserSessions', 'revokeSession', 'revokeAllOtherSessions'] as $name) // Each one.
    {
        assert_contains("AND `copyName` = ?'", g2mlFollowTest_function($session, $name), $name); // Limited by copy.
        assert_contains("\$scope['scope'] === 'none'", g2mlFollowTest_function($session, $name), $name); // And refuses when it cannot tell.
    }
});

test('#380: the hand-over page\'s security policy lets its automatic form post run', function (): void
{
    $policy = g2ml_captchaBasePolicy(); // The main site's policy, which the .htaccess line must match (captcha_test.php).
    assert_contains("'unsafe-inline'", $policy['script-src']); // The page's own small script may run.
    assert_contains("'self'", $policy['form-action']); // Forms on the site itself.

    $htaccess = g2mlFollowTest_read('web/Go2My.Link/public_html/.htaccess'); // The headers.
    assert_contains('Header setifempty Content-Security-Policy', $htaccess); // A policy sent by PHP replaces it.
    assert_contains('"expr=-z %{resp:Content-Security-Policy}"', $htaccess); // Also on hosts that run PHP as CGI.

    $sites = g2mlFollowTest_read('web/Go2My.Link/public_html/pages/test-sites/index.php'); // The page.
    assert_same(2, substr_count($sites, "\$policy['form-action'] .= ' https://' . \$targetHost; // The one address."), 'A hand-over branch does not add its address'); // Both branches.
    assert_same(2, substr_count($sites, "header('Content-Security-Policy: ' . implode('; ', \$parts)); // Sent instead of the usual one."), 'A hand-over branch does not send its policy'); // Both.
    assert_same(2, substr_count($sites, "document.getElementById('g2ml-hand-over').submit();"), 'The automatic post is missing'); // Both.
    assert_same(2, substr_count($sites, 'action="<?php echo g2ml_sanitiseOutput(\'https://\' . $targetHost . \'/\');'), 'The form posts somewhere else'); // To that address.
    assert_false(str_contains($sites, 'does not exist (404)'), 'The comment still overstates the 404'); // Corrected.

    // Where the test address sends the browser after the post: a path on itself.
    $gate = g2mlFollowTest_read('web/_functions/test_gate.php'); // The gate.
    assert_contains("\$landing = '/'; // This address's home page.", $gate); // Its own home page.
    assert_contains("\$landing = '/test-sites';", $gate); // Or its own /test-sites.
    assert_contains("header('Location: ' . \$landing, true, 303);", $gate); // Never another site.
});
