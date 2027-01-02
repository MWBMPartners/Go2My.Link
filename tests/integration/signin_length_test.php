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
 * 🧪 Integration tests — "Keep me signed in" and how long sign-ins last (#368)
 * ============================================================================
 *
 * Real requests to the temporary copy of the site that
 * tests/integration/debug_access_test.php sets up (PHP's built-in server, one
 * per web root, against the test database). That copy carries no
 * .g2ml-channel file, so go2my.link and admin.go2my.link are the live copy
 * ("production") and alpha.* addresses are the alpha test copy.
 *
 * Covered: signing in with and without the tick; the cookie's attributes; a
 * sign-in rebuilt from the cookie alone; every refusal (shape, ended, expired,
 * unticked, other copy, no copy, closed, suspended, unconfirmed, forced reset,
 * erased, another device) and that each deletes the cookie; the ending events
 * (password reset and e-mail confirmation, removal from a test site); renewal
 * at most once a day; the cookie set again for a session that lost it; the
 * global administrators' length, also after a promotion; the per-request
 * account check; signing out; "Sign Out All Others" giving a new token; the
 * staff page; and the code working without migration 058's columns.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #368
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

if (!isset($db) || !($db instanceof mysqli)) // No database to test against.
{
    return; // Skip the file.
}

if (!function_exists('g2mlDebugTest_site')) // The shared copy of the site is set up there.
{
    require_once __DIR__ . '/debug_access_test.php'; // Load its helpers.
}

// The application's own database layer, pointed at the test database, for
// the few steps run in this process (ending every sign-in, removing a name).
foreach (['DB_HOST' => ['G2ML_TEST_DB_HOST', '127.0.0.1'], 'DB_USER' => ['G2ML_TEST_DB_USER', 'root'], 'DB_NAME' => ['G2ML_TEST_DB_NAME', 'mwtools_Go2MyLink']] as $g2mlSignInConstant => $g2mlSignInSource) // Text values.
{
    if (!defined($g2mlSignInConstant)) // Not set by an earlier file.
    {
        define($g2mlSignInConstant, g2ml_test_env($g2mlSignInSource[0], $g2mlSignInSource[1])); // From the environment.
    }
}

if (!defined('DB_PORT')) // Not set by an earlier file.
{
    define('DB_PORT', (int) g2ml_test_env('G2ML_TEST_DB_PORT', '3306')); // A number.
}

if (!defined('DB_PASS')) // Not set by an earlier file.
{
    $g2mlSignInPass = getenv('G2ML_TEST_DB_PASS'); // May be empty.

    if ($g2mlSignInPass === false) // Not set.
    {
        $g2mlSignInPass = ''; // No password.
    }

    define('DB_PASS', $g2mlSignInPass); // Set.
}

if (!defined('DB_CHARSET')) // Not set by an earlier file.
{
    define('DB_CHARSET', 'utf8mb4'); // As the site uses.
}

require_once dirname(__DIR__, 2) . '/web/_functions/db_connect.php'; // getDB().
require_once dirname(__DIR__, 2) . '/web/_functions/db_query.php'; // dbUpdate().
require_once dirname(__DIR__, 2) . '/web/_functions/security.php'; // Password hashing.
require_once dirname(__DIR__, 2) . '/web/_functions/settings.php'; // getSetting().
require_once dirname(__DIR__, 2) . '/web/_functions/activity_logger.php'; // logActivity().
require_once dirname(__DIR__, 2) . '/web/_functions/session.php'; // The code under test.
require_once dirname(__DIR__, 2) . '/web/_functions/auth.php'; // g2ml_endAllUserSessions().
require_once dirname(__DIR__, 2) . '/web/_functions/test_gate.php'; // g2ml_testAccessRevoke().
require_once dirname(__DIR__, 2) . '/web/_functions/account_types.php'; // syncEffectiveRole().
require_once dirname(__DIR__, 2) . '/web/_functions/org.php'; // Organisations and invitations.

/**
 * One request to the temporary copy of the site.
 *
 * @param  string                $root     'main' or 'admin'.
 * @param  string                $host     The Host header.
 * @param  string                $path     Path and query.
 * @param  array<string, string> $post     Form fields; a POST when not empty.
 * @param  string                $cookie   The whole Cookie header, or ''.
 * @param  string                $agent    The User-Agent header, or '' for none.
 * @return array{status: int, headers: string, body: string}
 */
function g2mlSignInIt_request(string $root, string $host, string $path, array $post = [], string $cookie = '', string $agent = ''): array
{
    $site   = g2mlDebugTest_site(); // The servers.
    $header = 'Host: ' . $host . "\r\n"; // The address.

    if ($cookie !== '') // Cookies to send.
    {
        $header .= 'Cookie: ' . $cookie . "\r\n"; // Sent.
    }

    if ($agent !== '') // A browser description.
    {
        $header .= 'User-Agent: ' . $agent . "\r\n"; // Sent.
    }

    $options = ['header' => $header, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30, 'method' => 'GET', 'user_agent' => '']; // A GET.

    if (count($post) > 0) // A form.
    {
        $options['method']  = 'POST'; // Sent by POST.
        $options['header'] .= "Content-Type: application/x-www-form-urlencoded\r\n"; // As a browser sends a form.
        $options['content'] = http_build_query($post); // The fields.
    }

    $stream = fopen('http://127.0.0.1:' . $site['ports'][$root] . $path, 'r', false, stream_context_create(['http' => $options])); // Ask.

    if ($stream === false) // No answer at all.
    {
        throw new RuntimeException('No answer for ' . $path); // Stop the test.
    }

    $meta = stream_get_meta_data($stream); // The headers.
    $body = (string) stream_get_contents($stream); // The body.
    fclose($stream); // Done.

    preg_match('#^HTTP/\S+ (\d{3})#', (string) $meta['wrapper_data'][0], $status); // The status code.

    return ['status' => (int) $status[1], 'headers' => implode("\n", $meta['wrapper_data']), 'body' => $body]; // The answer.
}

/**
 * The whole Set-Cookie line for a cookie name (the last one), or ''.
 *
 * @param  array{headers: string} $response  An answer.
 * @param  string                 $name      The cookie's name.
 * @return string
 */
function g2mlSignInIt_cookieLine(array $response, string $name): string
{
    $line = ''; // None yet.

    if (preg_match_all('/^Set-Cookie: ' . preg_quote($name, '/') . '=[^\r\n]*/mi', $response['headers'], $found) > 0) // One or more.
    {
        $line = (string) end($found[0]); // The last one wins.
    }

    return $line; // The line.
}

/**
 * The value a Set-Cookie line gives, or '' when there is none.
 *
 * @param  array{headers: string} $response  An answer.
 * @param  string                 $name      The cookie's name.
 * @return string
 */
function g2mlSignInIt_cookieValue(array $response, string $name): string
{
    $line = g2mlSignInIt_cookieLine($response, $name); // The line.

    if (preg_match('/^Set-Cookie: [^=]+=([^;]*)/i', $line, $found) !== 1) // No value.
    {
        return ''; // None.
    }

    return $found[1]; // The value.
}

/**
 * The form token in the form that holds the given text, or ''.
 *
 * @param  string $body    A page.
 * @param  string $marker  Text inside the wanted form.
 * @return string
 */
function g2mlSignInIt_token(string $body, string $marker): string
{
    foreach (explode('</form>', $body) as $form) // Each form.
    {
        if (str_contains($form, $marker) && preg_match('/name="_csrf_token" value="([^"]+)"/', $form, $found) === 1) // The wanted one.
        {
            return html_entity_decode($found[1], ENT_QUOTES); // Its token.
        }
    }

    return ''; // Not found.
}

/**
 * A throwaway account; removed with its sign-ins when the run ends.
 *
 * @param  mysqli               $db        The test database.
 * @param  string               $role      'User', 'Admin' or 'GlobalAdmin'.
 * @param  array<string, int>   $flags     isActive, isSuspended, emailVerified, forcePasswordReset.
 * @param  string               $password  Its password.
 * @return array{uid: int, email: string}
 */
function g2mlSignInIt_user(mysqli $db, string $role, array $flags = [], string $password = 'Signin-368-Password!'): array
{
    $values = array_merge(['isActive' => 1, 'isSuspended' => 0, 'emailVerified' => 1, 'forcePasswordReset' => 0], $flags); // The account's state.
    $marker = 'si368' . bin2hex(random_bytes(5)); // Unique.
    $email  = $marker . '@signin368.test'; // Its address.
    $hash   = g2ml_hashPassword($password); // As the site stores it.

    $statement = $db->prepare("INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `firstName`, `lastName`, `role`, `isActive`, `isSuspended`, `emailVerified`, `forcePasswordReset`, `termsAcceptedAt`) VALUES ('[default]', ?, ?, ?, 'Sign', 'Tester', ?, ?, ?, ?, ?, NOW())"); // The account.
    $statement->bind_param('ssssiiii', $marker, $email, $hash, $role, $values['isActive'], $values['isSuspended'], $values['emailVerified'], $values['forcePasswordReset']); // Its values.
    $statement->execute(); // Made.
    $userUID = (int) $statement->insert_id; // Its number.
    $statement->close(); // Done.

    register_shutdown_function(function () use ($userUID): void // Removed at the end.
    {
        $connection = g2ml_test_connect(getenv('G2ML_TEST_DB_SOCKET'), g2ml_test_env('G2ML_TEST_DB_HOST', '127.0.0.1'), (int) g2ml_test_env('G2ML_TEST_DB_PORT', '3306'), g2ml_test_env('G2ML_TEST_DB_NAME', 'mwtools_Go2MyLink'), g2ml_test_env('G2ML_TEST_DB_USER', 'root'), g2ml_test_env('G2ML_TEST_DB_PASS', '')); // A fresh connection.

        if ($connection !== null) // Reached.
        {
            foreach (['tblTestCopyAccess', 'tblTestCopyHandOvers', 'tblUserSessions', 'tblUsers'] as $table) // Everything about it.
            {
                $connection->query('DELETE FROM `' . $table . '` WHERE `userUID` = ' . $userUID); // Removed.
            }

            $connection->close(); // Done.
        }
    });

    return ['uid' => $userUID, 'email' => $email]; // Who.
}

/**
 * A sign-in row written directly, as the site would have written it.
 *
 * @param  mysqli      $db       The test database.
 * @param  int         $userUID  The account.
 * @param  array       $options  ticked (0/1), copy (string|null), active (0/1),
 *                               expires (seconds from now, may be negative),
 *                               device (string|null).
 * @return string                The token (the cookie's value).
 */
function g2mlSignInIt_row(mysqli $db, int $userUID, array $options = []): string
{
    $values = array_merge(['ticked' => 1, 'copy' => 'production', 'active' => 1, 'expires' => 30 * 86400, 'device' => null], $options); // The row.
    $token  = bin2hex(random_bytes(32)); // The token.
    $hash   = hash('sha256', $token); // As stored.

    $statement = $db->prepare('INSERT INTO `tblUserSessions` (`userUID`, `sessionToken`, `deviceInfo`, `expiresAt`, `isActive`, `copyName`, `staysSignedIn`) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND), ?, ?, ?)'); // The row.
    $statement->bind_param('issiisi', $userUID, $hash, $values['device'], $values['expires'], $values['active'], $values['copy'], $values['ticked']); // Its values.
    $statement->execute(); // Written.
    $statement->close(); // Done.

    return $token; // The cookie's value.
}

/**
 * One column of a sign-in row, by token, or null when there is no row.
 *
 * @param  mysqli $db     The test database.
 * @param  string $token  The token.
 * @param  string $what   An expression over the row, such as `isActive`.
 * @return mixed
 */
function g2mlSignInIt_rowValue(mysqli $db, string $token, string $what): mixed
{
    $statement = $db->prepare('SELECT ' . $what . ' AS `value` FROM `tblUserSessions` WHERE `sessionToken` = ?'); // The row.
    $hash      = hash('sha256', $token); // As stored.
    $statement->bind_param('s', $hash); // Which row.
    $statement->execute(); // Run.
    $row = $statement->get_result()->fetch_assoc(); // The row.
    $statement->close(); // Done.

    if (!is_array($row)) // No row.
    {
        return null; // Nothing.
    }

    return $row['value']; // The value.
}

/**
 * A PHP session file holding a sign-in, as PHP writes it. Returns the session
 * number to send as the session cookie.
 *
 * @param  string $token    The sign-in token.
 * @param  int    $userUID  The account.
 * @param  string $role     The role the session holds.
 * @return string
 */
function g2mlSignInIt_session(string $token, int $userUID, string $role): string
{
    $sessionID = 'si368' . bin2hex(random_bytes(6)); // Letters and digits only.
    $values    = ['user_uid' => $userUID, 'session_token' => $token, 'user_role' => $role, 'user_org_handle' => '[default]', 'user_email' => 'x@signin368.test', '_g2ml_session_created' => time()]; // The data.
    $data      = ''; // As PHP writes it.

    foreach ($values as $key => $value) // Each value.
    {
        $data .= $key . '|' . serialize($value); // Written.
    }

    file_put_contents(g2mlDebugTest_site()['sessions'] . '/sess_' . $sessionID, $data); // Saved.

    return $sessionID; // The cookie's value.
}

/**
 * Whether an answer sent the visitor to sign in.
 *
 * @param  array{status: int, headers: string} $response  An answer.
 * @return bool
 */
function g2mlSignInIt_sentToSignIn(array $response): bool
{
    return ($response['status'] === 302 && preg_match('#^Location: https://go2my\.link/login#mi', $response['headers']) === 1); // To the sign-in page.
}

/**
 * Whether an answer deletes the cookie of that name.
 *
 * @param  array{headers: string} $response  An answer.
 * @param  string                 $name      The cookie's name.
 * @return bool
 */
function g2mlSignInIt_deletes(array $response, string $name): bool
{
    return (preg_match('/^Set-Cookie: ' . preg_quote($name, '/') . '=deleted;/mi', $response['headers']) === 1); // PHP's deletion.
}

/**
 * Put a System setting back, or set it, straight in the database.
 *
 * @param  mysqli $db     The test database.
 * @param  string $name   The setting.
 * @param  string $value  Its value.
 * @return void
 */
function g2mlSignInIt_setting(mysqli $db, string $name, string $value): void
{
    $statement = $db->prepare("UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingID` = ? AND `settingScope` = 'System'"); // The row.
    $statement->bind_param('ss', $value, $name); // Its value.
    $statement->execute(); // Written.
    $statement->close(); // Done.
}

$g2mlSignInChrome  = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36'; // Chrome on Windows.
$g2mlSignInFirefox = 'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0'; // Firefox on Linux.

test('#368: ticked, the sign-in page sends a 30-day HttpOnly cookie that alone signs the person in again', function () use ($db): void
{
    g2mlGateTest_mark(''); // The address decides: go2my.link is the live copy.

    $person = g2mlSignInIt_user($db, 'User'); // An account.
    $page   = g2mlSignInIt_request('main', 'go2my.link', '/index.php?route=login'); // The sign-in page.
    $sid    = g2mlSignInIt_cookieValue($page, 'G2ML_SESSION'); // Its session.
    $token  = g2mlSignInIt_token($page['body'], 'id="login-form"'); // Its form token.

    assert_same(200, $page['status']); // Shown.
    assert_true($sid !== '' && $token !== '', 'no session or form token on the sign-in page'); // Both there.
    assert_contains('name="stay_signed_in"', $page['body']); // The box.
    assert_same(0, preg_match('/name="stay_signed_in"[^>]*checked/', $page['body']), 'The box starts unticked (D-100)'); // Unticked.

    $signedIn = g2mlSignInIt_request('main', 'go2my.link', '/index.php?route=login', ['_csrf_token' => $token, 'email' => $person['email'], 'password' => 'Signin-368-Password!', 'stay_signed_in' => '1'], 'G2ML_SESSION=' . $sid); // Ticked.
    assert_same(302, $signedIn['status'], $signedIn['body']); // Sent on.

    $line  = g2mlSignInIt_cookieLine($signedIn, 'G2ML_SIGNIN'); // The new cookie.
    $value = g2mlSignInIt_cookieValue($signedIn, 'G2ML_SIGNIN'); // Its value.
    assert_true(g2ml_signInTokenShapeOK($value), 'No sign-in cookie: ' . $signedIn['headers']); // A token.
    assert_contains('HttpOnly', $line); // Not for scripts.
    assert_contains('SameSite=Lax', $line); // Not with other sites' forms.
    assert_contains('path=/', $line); // The whole site.
    assert_contains('domain=.go2my.link', $line); // Shared with the dashboard on the live site.
    assert_contains('secure', $line); // HTTPS only on the live site.
    assert_same(1, preg_match('/Max-Age=(\d+)/', $line, $age)); // A lifetime.
    assert_true(abs((int) $age[1] - 30 * 86400) < 120, 'Max-Age ' . $age[1]); // Thirty days.

    assert_same(1, (int) g2mlSignInIt_rowValue($db, $value, '`staysSignedIn`')); // Ticked in the database.
    assert_same('production', g2mlSignInIt_rowValue($db, $value, '`copyName`')); // This copy.
    assert_true(abs((int) g2mlSignInIt_rowValue($db, $value, 'TIMESTAMPDIFF(SECOND, NOW(), `expiresAt`)') - 30 * 86400) < 120, 'The row lasts thirty days'); // Thirty days.

    $dashboard = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php', [], 'G2ML_SIGNIN=' . $value); // The cookie alone: no PHP session.
    assert_same(200, $dashboard['status'], 'Not signed in again from the cookie'); // Signed in.
    assert_true(g2mlSignInIt_cookieValue($dashboard, 'G2ML_SESSION') !== '', 'A new PHP session number'); // A fresh session.
    assert_false(g2mlSignInIt_deletes($dashboard, 'G2ML_SIGNIN'), 'The cookie was kept'); // Kept.
});

test('#368: unticked, no sign-in cookie is sent, and one left by an earlier sign-in is deleted', function () use ($db): void
{
    $person = g2mlSignInIt_user($db, 'User'); // An account.
    $page   = g2mlSignInIt_request('main', 'go2my.link', '/index.php?route=login'); // The sign-in page.
    $sid    = g2mlSignInIt_cookieValue($page, 'G2ML_SESSION'); // Its session.
    $token  = g2mlSignInIt_token($page['body'], 'id="login-form"'); // Its form token.
    $old    = str_repeat('ab', 32); // A cookie from an earlier sign-in.

    $signedIn = g2mlSignInIt_request('main', 'go2my.link', '/index.php?route=login', ['_csrf_token' => $token, 'email' => $person['email'], 'password' => 'Signin-368-Password!'], 'G2ML_SESSION=' . $sid . '; G2ML_SIGNIN=' . $old); // Unticked.
    assert_same(302, $signedIn['status'], $signedIn['body']); // Signed in.
    assert_true(g2mlSignInIt_deletes($signedIn, 'G2ML_SIGNIN'), 'The old cookie was not deleted'); // Deleted.
    assert_false(g2ml_signInTokenShapeOK(g2mlSignInIt_cookieValue($signedIn, 'G2ML_SIGNIN')), 'An unticked sign-in sent a cookie'); // None.

    $rows = $db->query('SELECT `staysSignedIn`, TIMESTAMPDIFF(SECOND, `createdAt`, `expiresAt`) AS `length` FROM `tblUserSessions` WHERE `userUID` = ' . $person['uid'])->fetch_all(MYSQLI_ASSOC); // Its sign-in.
    assert_same(1, count($rows)); // One.
    assert_same(0, (int) $rows[0]['staysSignedIn']); // Unticked.
    assert_true(abs((int) $rows[0]['length'] - 86400) < 5, 'Unticked lasts 24 hours as before'); // As before.
});

test('#368: the cookie is refused and deleted for every rule it breaks', function () use ($db, $g2mlSignInChrome, $g2mlSignInFirefox): void
{
    $cases = []; // label => [cookie value, User-Agent].

    $cases['not a token'] = ['not-a-token', '']; // Wrong shape.
    $cases['upper case']  = [strtoupper(bin2hex(random_bytes(32))), '']; // Wrong shape.
    $cases['unknown']     = [bin2hex(random_bytes(32)), '']; // No such sign-in (an erased account looks the same).

    $person = g2mlSignInIt_user($db, 'User'); // An ordinary account.
    $cases['signed out'] = [g2mlSignInIt_row($db, $person['uid'], ['active' => 0]), '']; // Ended.
    $cases['expired']    = [g2mlSignInIt_row($db, $person['uid'], ['expires' => -10]), '']; // Run out.
    $cases['unticked']   = [g2mlSignInIt_row($db, $person['uid'], ['ticked' => 0]), '']; // Never ticked.
    $cases['alpha copy'] = [g2mlSignInIt_row($db, $person['uid'], ['copy' => 'alpha']), '']; // Made on another copy.
    $cases['no copy']    = [g2mlSignInIt_row($db, $person['uid'], ['copy' => null]), '']; // Made before migration 058.

    foreach (['closed' => ['isActive' => 0], 'suspended' => ['isSuspended' => 1], 'unconfirmed' => ['emailVerified' => 0], 'forced reset' => ['forcePasswordReset' => 1]] as $label => $flags) // Accounts that may not sign in.
    {
        $closed = g2mlSignInIt_user($db, 'User', $flags); // The account.
        $cases[$label] = [g2mlSignInIt_row($db, $closed['uid']), '']; // A good sign-in otherwise.
    }

    foreach ($cases as $label => $case) // Each refusal.
    {
        $answer = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php', [], 'G2ML_SIGNIN=' . $case[0], $case[1]); // The dashboard, with the cookie alone.
        assert_true(g2mlSignInIt_sentToSignIn($answer), $label . ': not sent to sign in (' . $answer['status'] . ')'); // Refused.
        assert_true(g2mlSignInIt_deletes($answer, 'G2ML_SIGNIN'), $label . ': the cookie was not deleted'); // Deleted.
    }

    assert_same(0, (int) g2mlSignInIt_rowValue($db, $cases['signed out'][0], '`isActive`')); // Not brought back.

    // Another device: Firefox on Linux uses a cookie made by Chrome on Windows.
    $copied = g2mlSignInIt_row($db, $person['uid'], ['device' => 'Chrome on Windows']); // Made by Chrome.
    $same   = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php', [], 'G2ML_SIGNIN=' . $copied, $g2mlSignInChrome); // The same kind of browser.
    assert_same(200, $same['status'], 'The browser that signed in was refused'); // Let in.

    $other = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php', [], 'G2ML_SIGNIN=' . $copied, $g2mlSignInFirefox); // Another kind.
    assert_true(g2mlSignInIt_sentToSignIn($other), 'Another device was let in'); // Refused.
    assert_true(g2mlSignInIt_deletes($other, 'G2ML_SIGNIN'), 'The copied cookie was not deleted'); // Deleted.
    assert_same(0, (int) g2mlSignInIt_rowValue($db, $copied, '`isActive`'), 'The sign-in was not ended'); // Ended.

    $record = $db->query("SELECT CAST(`logData` AS CHAR) AS `data` FROM `tblActivityLog` WHERE `logAction` = 'login' AND `logStatus` = 'kept_signin_device_changed' AND `userUID` = " . $person['uid'])->fetch_all(MYSQLI_ASSOC); // The security record.
    assert_same(1, count($record), 'No security record'); // Recorded.
    assert_contains('Firefox on Linux', $record[0]['data']); // Which device.

    $again = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php', [], 'G2ML_SIGNIN=' . $copied, $g2mlSignInChrome); // The right browser again.
    assert_true(g2mlSignInIt_sentToSignIn($again), 'An ended sign-in came back'); // Stays ended.
});

test('#368: password reset, e-mail confirmation and removal from a test site end the kept sign-in', function () use ($db): void
{
    $person = g2mlSignInIt_user($db, 'User'); // An account.
    $kept   = g2mlSignInIt_row($db, $person['uid']); // A kept sign-in on live.

    assert_true(g2ml_endAllUserSessions($person['uid']), 'Ending the sign-ins failed'); // What a reset and a confirmation do.
    $answer = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php', [], 'G2ML_SIGNIN=' . $kept); // The cookie.
    assert_true(g2mlSignInIt_sentToSignIn($answer), 'A reset did not end the kept sign-in'); // Ended.

    $named = g2mlSignInIt_user($db, 'User'); // Named for alpha.
    g2mlGateTest_name($db, $named['uid'], 'alpha'); // Named.
    $onAlpha = g2mlSignInIt_row($db, $named['uid'], ['copy' => 'alpha']); // Kept on alpha.
    $onLive  = g2mlSignInIt_row($db, $named['uid']); // Kept on live.

    $before = g2mlSignInIt_request('main', 'alpha.go2my.link', '/index.php?route=about', [], 'G2ML_SIGNIN_ALPHA=' . $onAlpha); // On alpha, with alpha's cookie.
    assert_same(200, $before['status'], 'A named person was not signed in on alpha from the cookie'); // Let in.

    assert_same('removed', g2ml_testAccessRevoke('alpha', $named['uid'], $named['uid'])); // Removed from alpha.
    assert_same(0, (int) g2mlSignInIt_rowValue($db, $onAlpha, '`isActive`'), 'The alpha sign-in was not ended'); // Ended.
    assert_same(1, (int) g2mlSignInIt_rowValue($db, $onLive, '`isActive`'), 'The live sign-in was ended too'); // Untouched.
});

test('#368: each copy reads only its own cookie and its own sign-ins', function () use ($db): void
{
    $admin = g2mlSignInIt_user($db, 'GlobalAdmin'); // Allowed on every copy.
    $live  = g2mlSignInIt_row($db, $admin['uid']); // Kept on live.

    $wrongName = g2mlSignInIt_request('main', 'alpha.go2my.link', '/index.php?route=about', [], 'G2ML_SIGNIN=' . $live); // Live's cookie sent to alpha.
    assert_same(401, $wrongName['status'], 'Alpha read the live cookie'); // Not signed in: the gate.
    assert_false(g2mlSignInIt_deletes($wrongName, 'G2ML_SIGNIN'), 'Alpha touched the live cookie'); // Not even deleted.

    $wrongCopy = g2mlSignInIt_request('main', 'alpha.go2my.link', '/index.php?route=about', [], 'G2ML_SIGNIN_ALPHA=' . $live); // Live's sign-in under alpha's name.
    assert_same(401, $wrongCopy['status'], 'Alpha accepted a live sign-in'); // Refused.
    assert_true(g2mlSignInIt_deletes($wrongCopy, 'G2ML_SIGNIN_ALPHA'), 'The wrong cookie was not deleted'); // Deleted.
    assert_same(1, (int) g2mlSignInIt_rowValue($db, $live, '`isActive`'), 'The live sign-in was ended'); // Untouched.
});

test('#368: a ticked sign-in is renewed once it is a day old, and not before; an ended one never', function () use ($db): void
{
    $person = g2mlSignInIt_user($db, 'User'); // An account.

    $due    = g2mlSignInIt_row($db, $person['uid'], ['expires' => 28 * 86400]); // Two days used.
    $answer = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php', [], 'G2ML_SIGNIN=' . $due); // Used.
    assert_same(200, $answer['status']); // Signed in.
    assert_true(abs((int) g2mlSignInIt_rowValue($db, $due, 'TIMESTAMPDIFF(SECOND, NOW(), `expiresAt`)') - 30 * 86400) < 120, 'Not renewed to thirty days'); // Renewed.
    assert_same(1, preg_match('/Max-Age=(\d+)/', g2mlSignInIt_cookieLine($answer, 'G2ML_SIGNIN'), $age), 'The cookie was not sent again'); // Sent again.
    assert_true(abs((int) $age[1] - 30 * 86400) < 120, 'Max-Age ' . $age[1]); // With the new expiry.

    $fresh  = g2mlSignInIt_row($db, $person['uid'], ['expires' => 30 * 86400 - 3600]); // An hour used.
    $before = (string) g2mlSignInIt_rowValue($db, $fresh, '`expiresAt`'); // Its expiry.
    $sid    = g2mlSignInIt_session($fresh, $person['uid'], 'User'); // A PHP session that still holds it, without the cookie.
    $answer = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php', [], 'G2ML_SESSION=' . $sid); // Used.
    assert_same(200, $answer['status']); // Signed in.
    assert_same($before, (string) g2mlSignInIt_rowValue($db, $fresh, '`expiresAt`'), 'Renewed within the first day'); // Not renewed.
    assert_same($fresh, g2mlSignInIt_cookieValue($answer, 'G2ML_SIGNIN'), 'A ticked sign-in without its cookie did not get it back'); // Set again.

    $ended  = g2mlSignInIt_row($db, $person['uid'], ['expires' => 86400, 'active' => 0]); // Signed out, and due.
    $sid    = g2mlSignInIt_session($ended, $person['uid'], 'User'); // A PHP session that still holds it.
    $before = (string) g2mlSignInIt_rowValue($db, $ended, '`expiresAt`'); // Its expiry.
    $answer = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php', [], 'G2ML_SESSION=' . $sid . '; G2ML_SIGNIN=' . $ended); // Both cookies.
    assert_true(g2mlSignInIt_sentToSignIn($answer), 'An ended sign-in was let in'); // Refused.
    assert_same($before, (string) g2mlSignInIt_rowValue($db, $ended, '`expiresAt`'), 'An ended sign-in was renewed'); // Untouched.
    assert_same(0, (int) g2mlSignInIt_rowValue($db, $ended, '`isActive`')); // Still ended.
});

test('#368: global administrators get their own length, also after a promotion, and the role follows the account', function () use ($db): void
{
    $admin  = g2mlSignInIt_user($db, 'GlobalAdmin'); // A global administrator.
    $kept   = g2mlSignInIt_row($db, $admin['uid'], ['expires' => 29 * 86400]); // Somehow longer than 24 hours.
    $answer = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php', [], 'G2ML_SIGNIN=' . $kept); // Used.
    assert_same(200, $answer['status']); // Signed in.
    assert_true(abs((int) g2mlSignInIt_rowValue($db, $kept, 'TIMESTAMPDIFF(SECOND, NOW(), `expiresAt`)') - 86400) < 120, 'Not cut to 24 hours'); // D-101.

    $person = g2mlSignInIt_user($db, 'User'); // An ordinary account.
    $kept   = g2mlSignInIt_row($db, $person['uid'], ['expires' => 29 * 86400]); // Thirty days.
    $sid    = g2mlSignInIt_session($kept, $person['uid'], 'User'); // Signed in as an ordinary user.
    $db->query("UPDATE `tblUsers` SET `role` = 'GlobalAdmin' WHERE `userUID` = " . $person['uid']); // Promoted while signed in.

    $answer = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=staff/sign-in-length', [], 'G2ML_SESSION=' . $sid); // A staff page.
    assert_same(200, $answer['status'], 'The new role did not reach the session'); // The role follows the account.
    assert_true(g2mlSignInIt_cookieValue($answer, 'G2ML_SESSION') !== '' && g2mlSignInIt_cookieValue($answer, 'G2ML_SESSION') !== $sid, 'No new session number after the role changed'); // Renewed.
    assert_true(abs((int) g2mlSignInIt_rowValue($db, $kept, 'TIMESTAMPDIFF(SECOND, NOW(), `expiresAt`)') - 86400) < 120, 'A promotion did not cut the sign-in to 24 hours'); // D-101.

    $unticked = g2mlSignInIt_row($db, $admin['uid'], ['ticked' => 0, 'expires' => 86400]); // An unticked sign-in.
    $sid      = g2mlSignInIt_session($unticked, $admin['uid'], 'GlobalAdmin'); // Signed in.
    g2mlSignInIt_setting($db, 'security.signin_lifetime_admin_hours', '1'); // One hour for administrators.

    try
    {
        $answer = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php', [], 'G2ML_SESSION=' . $sid); // Used.
        assert_same(200, $answer['status']); // Still signed in: only just begun.
        assert_true((int) g2mlSignInIt_rowValue($db, $unticked, 'TIMESTAMPDIFF(SECOND, NOW(), `expiresAt`)') <= 3600, 'An unticked administrator sign-in was not cut to the shorter length'); // The shorter.
    }
    finally
    {
        g2mlSignInIt_setting($db, 'security.signin_lifetime_admin_hours', '24'); // Back to the starting value.
    }
});

test('#368: every request checks the account, so a suspension signs the person out at once', function () use ($db): void
{
    foreach (['`isSuspended` = 1', '`isActive` = 0', '`forcePasswordReset` = 1', '`emailVerified` = 0'] as $change) // Each closing change.
    {
        $person = g2mlSignInIt_user($db, 'User'); // An account.
        $kept   = g2mlSignInIt_row($db, $person['uid'], ['ticked' => 0, 'expires' => 3600]); // An ordinary sign-in.
        $sid    = g2mlSignInIt_session($kept, $person['uid'], 'User'); // Signed in.

        $answer = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php', [], 'G2ML_SESSION=' . $sid); // Used.
        assert_same(200, $answer['status'], $change . ': not signed in to begin with'); // Signed in.

        $db->query('UPDATE `tblUsers` SET ' . $change . ' WHERE `userUID` = ' . $person['uid']); // Closed by staff.
        $answer = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php', [], 'G2ML_SESSION=' . $sid); // Used again.
        assert_true(g2mlSignInIt_sentToSignIn($answer), $change . ': still signed in'); // Signed out.
    }
});

test('#368: signing out ends the kept sign-in and deletes the cookie; on a test copy, on every address', function () use ($db): void
{
    $person = g2mlSignInIt_user($db, 'User'); // An account.
    $kept   = g2mlSignInIt_row($db, $person['uid']); // Kept on live.
    $answer = g2mlDebugTest_signOut('main', 'go2my.link', 'G2ML_SIGNIN=' . $kept)['out']; // Signing out with the cookie alone, with the button's form (#372).
    assert_true(g2mlSignInIt_deletes($answer, 'G2ML_SIGNIN'), 'The cookie was not deleted'); // Deleted.
    assert_same(0, (int) g2mlSignInIt_rowValue($db, $kept, '`isActive`'), 'The sign-in was not ended'); // Ended.

    $admin    = g2mlSignInIt_user($db, 'GlobalAdmin'); // Allowed on alpha.
    $main     = g2mlSignInIt_row($db, $admin['uid'], ['copy' => 'alpha', 'ticked' => 0, 'expires' => 3600]); // alpha.go2my.link.
    $dash     = g2mlSignInIt_row($db, $admin['uid'], ['copy' => 'alpha', 'ticked' => 0, 'expires' => 3600]); // alpha.admin.go2my.link.
    $liveRow  = g2mlSignInIt_row($db, $admin['uid'], ['ticked' => 0, 'expires' => 3600]); // The live site.
    $sid      = g2mlSignInIt_session($main, $admin['uid'], 'GlobalAdmin'); // Signed in on alpha.go2my.link.
    g2mlDebugTest_signOut('main', 'alpha.go2my.link', 'G2ML_SESSION_ALPHA=' . $sid); // Signed out there, with the button's form (#372).

    assert_same(0, (int) g2mlSignInIt_rowValue($db, $main, '`isActive`')); // Ended.
    assert_same(0, (int) g2mlSignInIt_rowValue($db, $dash, '`isActive`'), 'The other alpha address stayed signed in'); // Ended too.
    assert_same(1, (int) g2mlSignInIt_rowValue($db, $liveRow, '`isActive`'), 'Signing out on alpha ended a live sign-in'); // Untouched.
});

test('#368: "Sign Out All Others" gives this device a new token and cookie, and ends the rest', function () use ($db): void
{
    $person = g2mlSignInIt_user($db, 'User'); // An account.
    $mine   = g2mlSignInIt_row($db, $person['uid']); // This device, ticked.
    $theirs = g2mlSignInIt_row($db, $person['uid']); // Another device.
    $sid    = g2mlSignInIt_session($mine, $person['uid'], 'User'); // Signed in here.
    $cookie = 'G2ML_SESSION=' . $sid . '; G2ML_SIGNIN=' . $mine; // Both cookies.

    $page  = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=profile/sessions', [], $cookie); // The sessions page.
    $token = g2mlSignInIt_token($page['body'], 'value="revoke_all_others"'); // Its form token.
    assert_true($token !== '', 'No "Sign Out All Others" form'); // There.

    $renewed = g2mlSignInIt_cookieValue($page, 'G2ML_SESSION'); // A renewed session number, if the page gave one.

    if ($renewed !== '') // It did.
    {
        $cookie = 'G2ML_SESSION=' . $renewed . '; G2ML_SIGNIN=' . $mine; // The form token lives in that session now.
    }

    $answer = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=profile/sessions', ['action' => 'revoke_all_others', '_csrf_token' => $token], $cookie); // Sign out the others.
    $new    = g2mlSignInIt_cookieValue($answer, 'G2ML_SIGNIN'); // The new cookie.

    assert_same(0, (int) g2mlSignInIt_rowValue($db, $theirs, '`isActive`'), 'The other device is still signed in'); // Ended.
    assert_same(null, g2mlSignInIt_rowValue($db, $mine, '`isActive`'), 'The old token still works'); // Replaced.
    assert_true(g2ml_signInTokenShapeOK($new) && $new !== $mine, 'No new cookie: ' . $answer['headers']); // A new token.
    assert_same(1, (int) g2mlSignInIt_rowValue($db, $new, '`isActive`'), 'This device was signed out'); // Still signed in.
});

test('#368: the staff page sets both lengths, refuses bad values and other people, applies a shorter length at once', function () use ($db): void
{
    $person  = g2mlSignInIt_user($db, 'User'); // Not staff.
    $userSid = g2mlSignInIt_session(g2mlSignInIt_row($db, $person['uid'], ['ticked' => 0, 'expires' => 3600]), $person['uid'], 'User'); // Signed in.
    $refused = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=staff/sign-in-length', [], 'G2ML_SESSION=' . $userSid); // Asked.
    assert_same(403, $refused['status']); // Refused.
    assert_false(str_contains($refused['body'], 'name="admin_hours"'), 'The form was shown to someone who is not staff'); // No form.

    $admin = g2mlSignInIt_user($db, 'GlobalAdmin'); // Staff.
    $sid   = g2mlSignInIt_session(g2mlSignInIt_row($db, $admin['uid'], ['ticked' => 0, 'expires' => 3600]), $admin['uid'], 'GlobalAdmin'); // Signed in.
    $other = g2mlSignInIt_user($db, 'User'); // Somebody with a kept sign-in.
    $long  = g2mlSignInIt_row($db, $other['uid'], ['expires' => 29 * 86400]); // Twenty-nine days left.

    try
    {
        g2mlGateTest_mark('live'); // Only the live copy may change the lengths.
        $page  = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=staff/sign-in-length', [], 'G2ML_SESSION=' . $sid); // The page.
        $token = g2mlSignInIt_token($page['body'], 'name="admin_hours"'); // Its form token.
        assert_same(200, $page['status']); // Shown.
        assert_contains('value="30"', $page['body']); // The days now.
        assert_contains('value="24"', $page['body']); // The hours now.

        $bad = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=staff/sign-in-length', ['_csrf_token' => $token, 'days' => '0', 'admin_hours' => '721'], 'G2ML_SESSION=' . $sid); // Both out of range.
        assert_contains('Days must be a whole number from 1 to 365.', $bad['body']); // Said.
        assert_contains('Hours must be a whole number from 1 to 720.', $bad['body']); // Said.
        assert_same('30', (string) $db->query("SELECT `settingValue` FROM `tblSettings` WHERE `settingID` = 'security.signin_lifetime_days' AND `settingScope` = 'System'")->fetch_row()[0]); // Unchanged.

        $forged = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=staff/sign-in-length', ['_csrf_token' => 'forged', 'days' => '10', 'admin_hours' => '2'], 'G2ML_SESSION=' . $sid); // A forged form.
        assert_contains('open too long', $forged['body']); // Refused.

        $token = g2mlSignInIt_token($bad['body'], 'name="admin_hours"'); // A fresh token.
        $saved = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=staff/sign-in-length', ['_csrf_token' => $token, 'days' => '10', 'admin_hours' => '2'], 'G2ML_SESSION=' . $sid); // Good values.
        assert_same(303, $saved['status'], $saved['body']); // Saved, then sent back to the page.

        $values = $db->query("SELECT `settingID`, `settingValue` FROM `tblSettings` WHERE `settingID` IN ('security.signin_lifetime_days', 'security.signin_lifetime_admin_hours') AND `settingScope` = 'System' ORDER BY 1")->fetch_all(MYSQLI_NUM); // Stored.
        assert_same([['security.signin_lifetime_admin_hours', '2'], ['security.signin_lifetime_days', '10']], $values); // Both saved.
        assert_true((int) g2mlSignInIt_rowValue($db, $long, 'TIMESTAMPDIFF(SECOND, NOW(), `expiresAt`)') <= 10 * 86400, 'A shorter length did not apply at once'); // Cut back.

        $logged = $db->query("SELECT CAST(`logData` AS CHAR) AS `data` FROM `tblActivityLog` WHERE `logAction` = 'signin_length_changed' AND `userUID` = " . $admin['uid'])->fetch_all(MYSQLI_ASSOC); // The record.
        assert_same(1, count($logged), 'The change was not recorded'); // Recorded.
        $details = json_decode($logged[0]['data'], true); // MySQL and MariaDB space the JSON differently.
        assert_same(10, $details['daysTo']); // What changed.
        assert_same(2, $details['adminHoursTo']); // What changed.

        g2mlGateTest_mark(''); // Back to unmarked: alpha.* addresses are the alpha test copy again.

        $alphaSid = g2mlSignInIt_session(g2mlSignInIt_row($db, $admin['uid'], ['ticked' => 0, 'expires' => 3600, 'copy' => 'alpha']), $admin['uid'], 'GlobalAdmin'); // On alpha.
        $alpha    = g2mlSignInIt_request('admin', 'alpha.admin.go2my.link', '/index.php?route=staff/sign-in-length', [], 'G2ML_SESSION_ALPHA=' . $alphaSid); // The page on a test copy.
        assert_same(200, $alpha['status']); // Shown.
        assert_contains('can be read here, but not changed', $alpha['body']); // Read only.
        assert_false(str_contains($alpha['body'], 'name="admin_hours"'), 'A test copy showed the form'); // No form.

        $alphaPost = g2mlSignInIt_request('admin', 'alpha.admin.go2my.link', '/index.php?route=staff/sign-in-length', ['_csrf_token' => 'x', 'days' => '5', 'admin_hours' => '1'], 'G2ML_SESSION_ALPHA=' . $alphaSid); // Tried anyway.
        assert_same(403, $alphaPost['status']); // Refused.
        assert_same('10', (string) $db->query("SELECT `settingValue` FROM `tblSettings` WHERE `settingID` = 'security.signin_lifetime_days' AND `settingScope` = 'System'")->fetch_row()[0]); // Unchanged by the test copy.
    }
    finally
    {
        g2mlGateTest_mark(''); // Back to unmarked.
        g2mlSignInIt_setting($db, 'security.signin_lifetime_days', '30'); // Back to the starting value.
        g2mlSignInIt_setting($db, 'security.signin_lifetime_admin_hours', '24'); // Back to the starting value.
    }
});

test('#368: without migration 058 a ticked sign-in works as an unticked one and sends no cookie', function () use ($db): void
{
    $person = g2mlSignInIt_user($db, 'User'); // An account.

    $db->query('ALTER TABLE `tblUserSessions` DROP COLUMN `staysSignedIn`, DROP COLUMN `copyName`'); // As before the migration.

    try
    {
        $page  = g2mlSignInIt_request('main', 'go2my.link', '/index.php?route=login'); // The sign-in page.
        $sid   = g2mlSignInIt_cookieValue($page, 'G2ML_SESSION'); // Its session.
        $token = g2mlSignInIt_token($page['body'], 'id="login-form"'); // Its form token.

        $signedIn = g2mlSignInIt_request('main', 'go2my.link', '/index.php?route=login', ['_csrf_token' => $token, 'email' => $person['email'], 'password' => 'Signin-368-Password!', 'stay_signed_in' => '1'], 'G2ML_SESSION=' . $sid); // Ticked.
        assert_same(302, $signedIn['status'], 'Signing in failed without the columns'); // Signed in.
        assert_false(g2ml_signInTokenShapeOK(g2mlSignInIt_cookieValue($signedIn, 'G2ML_SIGNIN')), 'A cookie was sent without the columns'); // None.

        $newSid = g2mlSignInIt_cookieValue($signedIn, 'G2ML_SESSION'); // The signed-in session.
        $answer = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php', [], 'G2ML_SESSION=' . $newSid); // The dashboard.
        assert_same(200, $answer['status'], 'The session did not work without the columns'); // Signed in.

        $cookieOnly = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php', [], 'G2ML_SIGNIN=' . bin2hex(random_bytes(32))); // A cookie with no columns to check.
        assert_true(g2mlSignInIt_sentToSignIn($cookieOnly), 'A cookie signed someone in without the columns'); // Refused.
    }
    finally
    {
        $db->query("ALTER TABLE `tblUserSessions` ADD COLUMN `copyName` VARCHAR(16) DEFAULT NULL COMMENT 'Copy of the site the sign-in was made on: production, alpha, beta, rc or local; NULL before migration 058 (#368)' AFTER `isActive`, ADD COLUMN `staysSignedIn` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0 COMMENT '1 when \"Keep me signed in\" was ticked: kept by the sign-in cookie and renewed by use (#368, D-100)' AFTER `copyName`"); // Put back as the schema has them.
    }
});

test('#368 review: an old, unused cookie of someone made a global administrator is refused, not renewed', function () use ($db): void
{
    $person = g2mlSignInIt_user($db, 'User'); // An ordinary account.
    $old    = g2mlSignInIt_row($db, $person['uid'], ['expires' => 25 * 86400]); // Twenty-five days left...
    $db->query('UPDATE `tblUserSessions` SET `lastActivityAt` = DATE_SUB(NOW(), INTERVAL 5 DAY) WHERE `sessionToken` = \'' . hash('sha256', $old) . "'"); // ...but unused for five days.
    $recent = g2mlSignInIt_row($db, $person['uid'], ['expires' => 29 * 86400]); // Used just now.
    $db->query('UPDATE `tblUsers` SET `role` = \'GlobalAdmin\' WHERE `userUID` = ' . $person['uid']); // Promoted (straight in the database, so only the per-request check can act).

    $answer = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php', [], 'G2ML_SIGNIN=' . $old); // The old cookie.
    assert_true(g2mlSignInIt_sentToSignIn($answer), 'An old cookie of a new administrator was let in'); // Refused.
    assert_true(g2mlSignInIt_deletes($answer, 'G2ML_SIGNIN'), 'The old cookie was not deleted'); // Deleted.
    assert_true((int) g2mlSignInIt_rowValue($db, $old, 'TIMESTAMPDIFF(SECOND, NOW(), `expiresAt`)') <= 0, 'The old sign-in was renewed'); // Ended.

    $answer = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php', [], 'G2ML_SIGNIN=' . $recent); // The one in use.
    assert_same(200, $answer['status'], 'A sign-in in use was refused'); // Let in.
    assert_true((int) g2mlSignInIt_rowValue($db, $recent, 'TIMESTAMPDIFF(SECOND, NOW(), `expiresAt`)') <= 86400 + 60, 'Not cut to the administrator length'); // D-101.

    // Promotion through the code also cuts back at once (g2ml_signInCapAccount(), called by syncEffectiveRole()).
    $other   = g2mlSignInIt_user($db, 'User'); // Another account.
    $idle    = g2mlSignInIt_row($db, $other['uid'], ['expires' => 29 * 86400]); // Kept...
    $db->query('UPDATE `tblUserSessions` SET `lastActivityAt` = DATE_SUB(NOW(), INTERVAL 2 DAY) WHERE `sessionToken` = \'' . hash('sha256', $idle) . "'"); // ...unused for two days.
    $fresh   = g2mlSignInIt_row($db, $other['uid'], ['ticked' => 0, 'expires' => 86400]); // An unticked one, begun now.
    assert_true(g2ml_signInCapAccount($other['uid'], 'GlobalAdmin'), 'The database refused'); // Cut back.
    assert_true((int) g2mlSignInIt_rowValue($db, $idle, 'TIMESTAMPDIFF(SECOND, NOW(), `expiresAt`)') <= 0, 'An unused kept sign-in survived the promotion'); // Ended.
    assert_true((int) g2mlSignInIt_rowValue($db, $fresh, 'TIMESTAMPDIFF(SECOND, NOW(), `expiresAt`)') <= 86400, 'An unticked sign-in was lengthened'); // Never longer.
});

test('#368 review: a phone switching to its desktop mode keeps its sign-in and writes no security record', function () use ($db): void
{
    $person = g2mlSignInIt_user($db, 'User'); // An account.
    $phone  = g2mlSignInIt_row($db, $person['uid'], ['device' => 'Safari on iOS']); // Made on an iPhone.
    $agent  = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15'; // The iPhone asking for the desktop site.

    $answer = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php', [], 'G2ML_SIGNIN=' . $phone, $agent); // Used.
    assert_same(200, $answer['status'], 'Desktop mode was treated as another device'); // Let in.
    assert_same(1, (int) g2mlSignInIt_rowValue($db, $phone, '`isActive`')); // Still on.

    $records = $db->query("SELECT COUNT(*) FROM `tblActivityLog` WHERE `logAction` = 'login' AND `logStatus` = 'kept_signin_device_changed' AND `userUID` = " . $person['uid'])->fetch_row(); // Security records.
    assert_same(0, (int) $records[0], 'A security record was written'); // None.
});

test('#368 review: demoted or suspended staff lose every staff page at their next request', function () use ($db): void
{
    $routes = ['staff/test-access', 'staff/contact-messages', 'staff/timed-jobs', 'staff/links', 'staff/sign-in-length', 'security/breach-response']; // Every staff page.

    $admin = g2mlSignInIt_user($db, 'GlobalAdmin'); // Staff.
    $sid   = g2mlSignInIt_session(g2mlSignInIt_row($db, $admin['uid'], ['ticked' => 0, 'expires' => 3600]), $admin['uid'], 'GlobalAdmin'); // Signed in.

    foreach ($routes as $route) // Each page, before the change.
    {
        $answer = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=' . $route, [], 'G2ML_SESSION=' . $sid); // Asked.
        assert_same(200, $answer['status'], $route . ' refused a global administrator'); // Shown.
    }

    foreach ($routes as $route) // Each page, for a session that still says GlobalAdmin.
    {
        $demoted = g2mlSignInIt_user($db, 'User'); // Demoted in the database.
        $old     = g2mlSignInIt_session(g2mlSignInIt_row($db, $demoted['uid'], ['ticked' => 0, 'expires' => 3600]), $demoted['uid'], 'GlobalAdmin'); // An open session from before.
        $answer  = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=' . $route, [], 'G2ML_SESSION=' . $old); // Asked.
        assert_same(403, $answer['status'], $route . ' let a demoted administrator in'); // Refused.

        $suspended = g2mlSignInIt_user($db, 'GlobalAdmin', ['isSuspended' => 1]); // Suspended since signing in.
        $open      = g2mlSignInIt_session(g2mlSignInIt_row($db, $suspended['uid'], ['ticked' => 0, 'expires' => 3600]), $suspended['uid'], 'GlobalAdmin'); // An open session from before.
        $answer    = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=' . $route, [], 'G2ML_SESSION=' . $open); // Asked.
        assert_true(g2mlSignInIt_sentToSignIn($answer), $route . ' let a suspended administrator in (' . $answer['status'] . ')'); // Signed out.
    }
});

test('#368 review: the programming interface starts no session and leaves a signed-in browser signed in', function () use ($db): void
{
    $person = g2mlSignInIt_user($db, 'User'); // An account.
    $kept   = g2mlSignInIt_row($db, $person['uid']); // A kept sign-in.
    $sid    = g2mlSignInIt_session($kept, $person['uid'], 'User'); // And its open session.
    $files  = count((array) glob(g2mlDebugTest_site()['sessions'] . '/sess_*')); // Session files before.

    $bare = g2mlSignInIt_request('main', 'go2my.link', '/api/v1/index.php?_apiroute=ping'); // No cookies at all.
    assert_same('', g2mlSignInIt_cookieLine($bare, 'G2ML_SESSION'), 'The API started a session'); // No session cookie.

    $call = g2mlSignInIt_request('main', 'go2my.link', '/api/v1/index.php?_apiroute=ping', [], 'G2ML_SESSION=' . $sid . '; G2ML_SIGNIN=' . $kept); // From a signed-in browser.
    assert_same('', g2mlSignInIt_cookieLine($call, 'G2ML_SESSION'), 'The API replaced the session cookie'); // Untouched.
    assert_same('', g2mlSignInIt_cookieLine($call, 'G2ML_SIGNIN'), 'The API touched the sign-in cookie'); // Untouched.
    assert_same($files, count((array) glob(g2mlDebugTest_site()['sessions'] . '/sess_*')), 'The API left a session file'); // No new file.

    $after = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php', [], 'G2ML_SESSION=' . $sid); // The browser afterwards.
    assert_same(200, $after['status'], 'The API call signed the browser out'); // Still signed in.
});

test('#368 review: the test-site gate offers the live site\'s password and confirmation pages', function (): void
{
    g2mlGateTest_mark(''); // The address decides.

    $gate = g2mlSignInIt_request('main', 'alpha.go2my.link', '/index.php?route=about'); // Nobody signed in.
    assert_same(401, $gate['status']); // The gate.
    assert_contains('<a href="https://go2my.link/forgot-password">', $gate['body']); // A new password, on live.
    assert_contains('<a href="https://go2my.link/resend-verification">', $gate['body']); // A new link, on live.

    foreach (['/index.php?route=forgot-password', '/index.php?route=resend-verification', '/index.php?route=reset-password', '/index.php?route=verify-email'] as $path) // The account pages on the test copy itself.
    {
        $answer = g2mlSignInIt_request('main', 'alpha.go2my.link', $path); // Asked directly.
        assert_same(401, $answer['status'], $path . ' was opened past the gate'); // Still gated.
    }
});

test('#368 review 2: a cookie unused for longer than the length is refused even when its own expiry is later', function () use ($db): void
{
    $person = g2mlSignInIt_user($db, 'User'); // An ordinary account.
    $stale  = g2mlSignInIt_row($db, $person['uid'], ['expires' => 20 * 86400]); // Twenty days left on its own expiry...
    $db->query('UPDATE `tblUserSessions` SET `lastActivityAt` = DATE_SUB(NOW(), INTERVAL 31 DAY) WHERE `sessionToken` = \'' . hash('sha256', $stale) . "'"); // ...but unused for 31 days (as after a failed shortening).

    $answer = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php', [], 'G2ML_SIGNIN=' . $stale); // The cookie alone.
    assert_true(g2mlSignInIt_sentToSignIn($answer), 'A cookie unused for 31 days signed in'); // Refused.
    assert_true(g2mlSignInIt_deletes($answer, 'G2ML_SIGNIN'), 'The cookie was not deleted'); // Deleted.
    assert_true((int) g2mlSignInIt_rowValue($db, $stale, 'TIMESTAMPDIFF(SECOND, NOW(), `expiresAt`)') <= 0, 'The row was not cut back'); // Ended.

    $open = g2mlSignInIt_row($db, $person['uid'], ['expires' => 20 * 86400]); // The same, with its PHP session still open.
    $db->query('UPDATE `tblUserSessions` SET `lastActivityAt` = DATE_SUB(NOW(), INTERVAL 25 DAY) WHERE `sessionToken` = \'' . hash('sha256', $open) . "'"); // Unused for 25 days.
    $sid    = g2mlSignInIt_session($open, $person['uid'], 'User'); // The open session.
    $answer = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php', [], 'G2ML_SESSION=' . $sid); // Used.
    assert_same(200, $answer['status'], 'Within last use plus 30 days, so still signed in'); // Let in.
    assert_true((int) g2mlSignInIt_rowValue($db, $open, 'TIMESTAMPDIFF(SECOND, NOW(), `expiresAt`)') > 86400, 'Renewed or kept'); // Not ended.
});

test('#368 review 2: creating, joining or leaving an organisation never lowers a global administrator', function () use ($db): void
{
    $saved = $_SESSION; // The run's own session values.
    $orgs  = []; // Organisations to remove afterwards.

    // Sign one account in for this process, as a page would see it.
    $signIn = function (array $account, string $role) use ($db): void
    {
        $token    = g2mlSignInIt_row($db, $account['uid'], ['ticked' => 0, 'expires' => 3600]); // A sign-in.
        $_SESSION = ['user_uid' => $account['uid'], 'session_token' => $token, 'user_role' => $role, 'user_org_handle' => '[default]', 'user_email' => $account['email'], 'email_verified' => 1]; // Its session.
    };

    try
    {
        $founder = g2mlSignInIt_user($db, 'GlobalAdmin'); // Role set directly, with no account-type row.
        $signIn($founder, 'GlobalAdmin'); // Signed in.
        $handle  = 'o368' . bin2hex(random_bytes(3)); // A new organisation.
        $orgs[]  = $handle; // Removed afterwards.
        $created = createOrganisation('Org 368', $handle); // Created.
        $createdError = ''; // The reason the call gave, kept only when it failed.
        if (!$created['success'] && isset($created['error'])) // Only a failed call has a reason to read.
        {
            $createdError = (string) $created['error']; // Keep it as text.
        }
        assert_true($created['success'], $createdError); // Worked.
        assert_same('GlobalAdmin', $db->query('SELECT `role` FROM `tblUsers` WHERE `userUID` = ' . $founder['uid'])->fetch_row()[0], 'Creating an organisation lowered a global administrator'); // Kept.

        foreach (['GlobalAdmin' => 'GlobalAdmin', 'User' => 'Admin'] as $startRole => $expected) // A global administrator, then an ordinary account.
        {
            $invitee = g2mlSignInIt_user($db, $startRole); // Invited.
            $token   = bin2hex(random_bytes(32)); // The invitation's secret.
            $hash    = hash('sha256', $token); // As stored.
            $insert  = $db->prepare("INSERT INTO `tblOrgInvitations` (`orgHandle`, `email`, `role`, `invitationToken`, `invitedByUserUID`, `status`, `expiresAt`) VALUES (?, ?, 'Admin', ?, ?, 'pending', DATE_ADD(NOW(), INTERVAL 1 DAY))"); // The invitation.
            $insert->bind_param('sssi', $handle, $invitee['email'], $hash, $founder['uid']); // Its values.
            $insert->execute(); // Written.
            $insert->close(); // Done.

            $signIn($invitee, $startRole); // The invitee signs in.
            $accepted = acceptInvitation($token); // Accepts.
            $acceptedError = ''; // The reason the call gave, kept only when it failed.
            if (!$accepted['success'] && isset($accepted['error'])) // Only a failed call has a reason to read.
            {
                $acceptedError = (string) $accepted['error']; // Keep it as text.
            }
            assert_true($accepted['success'], $acceptedError); // Worked.
            assert_same($expected, $db->query('SELECT `role` FROM `tblUsers` WHERE `userUID` = ' . $invitee['uid'])->fetch_row()[0], $startRole . ' after joining'); // Kept, or given the invitation's role.
            assert_same($expected, $_SESSION['user_role'], $startRole . ' in the session'); // The same in the session.

            $signIn($founder, 'GlobalAdmin'); // The organisation's founder removes them.
            $removed = removeMember($handle, $invitee['uid']); // Removed.
            $removedError = ''; // The reason the call gave, kept only when it failed.
            if (!$removed['success'] && isset($removed['error'])) // Only a failed call has a reason to read.
            {
                $removedError = (string) $removed['error']; // Keep it as text.
            }
            assert_true($removed['success'], $removedError); // Worked.

            if ($startRole === 'GlobalAdmin') // A global administrator.
            {
                assert_same('GlobalAdmin', $db->query('SELECT `role` FROM `tblUsers` WHERE `userUID` = ' . $invitee['uid'])->fetch_row()[0], 'Leaving an organisation lowered a global administrator'); // Kept.
            }
            else
            {
                assert_same('User', $db->query('SELECT `role` FROM `tblUsers` WHERE `userUID` = ' . $invitee['uid'])->fetch_row()[0], 'An ordinary member kept the organisation role'); // As before.
            }
        }
    }
    finally
    {
        $_SESSION = $saved; // As it was.

        foreach ($orgs as $handle) // Each organisation made here.
        {
            $db->query("UPDATE `tblUsers` SET `orgHandle` = '[default]' WHERE `orgHandle` = '" . $db->real_escape_string($handle) . "'"); // Members back to the default.
            $db->query("DELETE FROM `tblUserAccountTypes` WHERE `orgHandle` = '" . $db->real_escape_string($handle) . "'"); // Their types there.
            $db->query("DELETE FROM `tblOrgInvitations` WHERE `orgHandle` = '" . $db->real_escape_string($handle) . "'"); // Its invitations.
            $db->query("DELETE FROM `tblOrganisations` WHERE `orgHandle` = '" . $db->real_escape_string($handle) . "'"); // The organisation.
        }
    }
});
