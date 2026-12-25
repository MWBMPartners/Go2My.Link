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
 * 🧪 Integration tests — only named people may use the test copies (#357)
 * ============================================================================
 *
 * Real requests to the temporary copy of the site that
 * tests/integration/debug_access_test.php sets up (PHP's built-in server, one
 * per web root, against the test database). That copy carries no
 * .g2ml-channel file, so it is gated only when reached by a test address;
 * some tests mark it "live" for a while, as the timed-jobs tests do.
 *
 * Covered: the gate page for web pages, JSON for the API and text for the
 * timed-job address; global administrators and named people let in, others
 * refused; the live copy never gated; the gate's own sign-in form; the
 * one-time hand-over; API keys; the staff page (and its refusal on a test
 * copy); account export and erasure; and the database lookup itself.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #357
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

/**
 * One request to the temporary copy of the site.
 *
 * @param  string                $root     'main', 'admin', 'short' or 'links'.
 * @param  string                $host     The Host header.
 * @param  string                $path     Path and query.
 * @param  array<string, string> $post     Form fields; a POST when not empty.
 * @param  string                $cookie   The whole Cookie header, or ''.
 * @param  array<string, string> $headers  More headers.
 * @return array{status: int, headers: string, body: string}
 */
function g2mlGateTest_request(string $root, string $host, string $path, array $post = [], string $cookie = '', array $headers = []): array
{
    $site   = g2mlDebugTest_site(); // The servers.
    $header = 'Host: ' . $host . "\r\n"; // The address.

    if ($cookie !== '') // Cookies to send.
    {
        $header .= 'Cookie: ' . $cookie . "\r\n"; // Sent.
    }

    foreach ($headers as $name => $value) // More headers.
    {
        $header .= $name . ': ' . $value . "\r\n"; // One header.
    }

    $options = ['header' => $header, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30, 'method' => 'GET']; // A GET.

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
 * The value of the last cookie of that name the answer set, or ''.
 *
 * @param  array{headers: string} $response  An answer.
 * @param  string                 $name      The cookie's name.
 * @return string
 */
function g2mlGateTest_setCookie(array $response, string $name): string
{
    $value = ''; // None yet.

    if (preg_match_all('/^Set-Cookie: ' . preg_quote($name, '/') . '=([^;\r\n]*)/mi', $response['headers'], $found) > 0) // One or more.
    {
        $value = (string) end($found[1]); // The last one wins.
    }

    return $value; // The value.
}

/**
 * The form token in the form that holds the given text, or ''.
 *
 * @param  string $body   A page.
 * @param  string $marker Text inside the wanted form.
 * @return string
 */
function g2mlGateTest_token(string $body, string $marker, string $marker2 = ''): string
{
    foreach (explode('</form>', $body) as $form) // Each form.
    {
        if (str_contains($form, $marker) && str_contains($form, $marker2) && preg_match('/name="_csrf_token" value="([^"]+)"/', $form, $found) === 1) // The wanted one.
        {
            return html_entity_decode($found[1], ENT_QUOTES); // Its token.
        }
    }

    return ''; // Not found.
}

/**
 * A throwaway account; removed with everything about it when the run ends.
 *
 * @param  mysqli $db        The test database.
 * @param  string $role      'User', 'Admin' or 'GlobalAdmin'.
 * @param  string $password  Its password.
 * @return array{uid: int, email: string}
 */
function g2mlGateTest_user(mysqli $db, string $role, string $password = 'Gate-357-Password!'): array
{
    $marker = 'gate357' . bin2hex(random_bytes(5)); // Unique.
    $email  = $marker . '@gate357.test'; // Its address.
    $hash   = g2ml_hashPassword($password); // As the site stores it.

    $statement = $db->prepare("INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `firstName`, `lastName`, `role`, `isActive`, `isSuspended`, `emailVerified`, `termsAcceptedAt`) VALUES ('[default]', ?, ?, ?, 'Gate', 'Tester', ?, 1, 0, 1, NOW())"); // The account.
    $statement->bind_param('ssss', $marker, $email, $hash, $role); // Its values.
    $statement->execute(); // Made.
    $userUID = (int) $statement->insert_id; // Its number.
    $statement->close(); // Done.

    register_shutdown_function(function () use ($userUID): void // Removed at the end.
    {
        $connection = g2ml_test_connect(getenv('G2ML_TEST_DB_SOCKET'), g2ml_test_env('G2ML_TEST_DB_HOST', '127.0.0.1'), (int) g2ml_test_env('G2ML_TEST_DB_PORT', '3306'), g2ml_test_env('G2ML_TEST_DB_NAME', 'mwtools_Go2MyLink'), g2ml_test_env('G2ML_TEST_DB_USER', 'root'), g2ml_test_env('G2ML_TEST_DB_PASS', '')); // A fresh connection.

        if ($connection !== null) // Reached.
        {
            foreach (['tblTestCopyAccess', 'tblTestCopyHandOvers', 'tblUserSessions', 'tblAPIKeys', 'tblUsers'] as $table) // Everything about it.
            {
                $connection->query('DELETE FROM `' . $table . '` WHERE `userUID` = ' . $userUID); // Removed.
            }

            $connection->close(); // Done.
        }
    });

    return ['uid' => $userUID, 'email' => $email]; // Who.
}

/**
 * Sign an account in: a database session and the PHP session file that goes
 * with it. Returns the PHP session number to send as the cookie.
 */
function g2mlGateTest_session(mysqli $db, int $userUID, string $role): string
{
    $token = bin2hex(random_bytes(32)); // The session token.
    $db->query('INSERT INTO `tblUserSessions` (`userUID`, `sessionToken`, `expiresAt`, `isActive`) VALUES (' . $userUID . ", '" . hash('sha256', $token) . "', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY), 1)"); // In the database.
    $sessionID = 'gate357' . bin2hex(random_bytes(6)); // Letters and digits only.
    file_put_contents(g2mlDebugTest_site()['sessions'] . '/sess_' . $sessionID, 'user_uid|' . serialize($userUID) . 'session_token|' . serialize($token) . 'user_role|' . serialize($role) . '_g2ml_session_created|' . serialize(time())); // Written as PHP writes it.

    return $sessionID; // The cookie's value.
}

/**
 * Name an account for a test copy.
 */
function g2mlGateTest_name(mysqli $db, int $userUID, string $copy): void
{
    $statement = $db->prepare('INSERT INTO `tblTestCopyAccess` (`userUID`, `copyName`) VALUES (?, ?)'); // The name.
    $statement->bind_param('is', $userUID, $copy); // Who and where.
    $statement->execute(); // Added.
    $statement->close(); // Done.
}

/**
 * Mark the temporary copy as a channel, or remove the mark ('').
 */
function g2mlGateTest_mark(string $channel): void
{
    $file = g2mlDebugTest_site()['web'] . '/.g2ml-channel'; // The marker.

    if (is_file($file)) // An old one.
    {
        unlink($file); // Removed.
    }

    if ($channel !== '') // A new one.
    {
        file_put_contents($file, $channel . "\n"); // Written.
    }
}

test('#357: anyone not signed in gets the gate on every test address, and never on a live or local one', function (): void
{
    g2mlGateTest_mark(''); // A copy nothing identifies: the address decides.

    foreach ([['main', 'alpha.go2my.link', '/index.php?route=about'], ['admin', 'beta.admin.go2my.link', '/index.php'], ['short', 'rc.g2my.link', '/index.php?code=abc'], ['links', 'alpha.lnks.page', '/index.php?slug=someone']] as $case) // Each web root.
    {
        $answer = g2mlGateTest_request($case[0], $case[1], $case[2]); // Asked for.
        assert_same(401, $answer['status'], $case[1]); // Not signed in.
        assert_contains('name="g2ml_test_gate" value="sign_in"', $answer['body'], $case[1]); // The sign-in form.
        assert_contains('Cache-Control: no-store', $answer['headers'], $case[1]); // Never stored.
        assert_contains('X-Robots-Tag: noindex', $answer['headers'], $case[1]); // Never indexed.
        assert_false(str_contains($answer['headers'], 'G2ML_TEST_PASS_'), $case[1] . ' gave a pass'); // No hidden pass.
    }

    foreach (['go2my.link', 'localhost', 'www.go2my.link', 'alpha.example.com'] as $host) // Live, local and custom addresses.
    {
        $answer = g2mlGateTest_request('main', $host, '/index.php?route=about'); // Asked for.
        assert_false(str_contains($answer['body'], 'g2ml_test_gate'), $host . ' showed the gate'); // No gate.
        assert_true($answer['status'] !== 401 && $answer['status'] !== 403, $host . ' answered ' . $answer['status']); // Not refused.
    }
});

test('#357: the timed-job address answers a line of text, and the API answers JSON', function (): void
{
    g2mlGateTest_mark(''); // The address decides.

    $cron = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', '/cron.php?job=retention'); // A timed-job call.
    assert_same(403, $cron['status']); // Refused.
    assert_same('Forbidden', $cron['body']); // One line.

    $api = g2mlGateTest_request('main', 'beta.go2my.link', '/api/v1/index.php?_apiroute=ping'); // No key, no sign-in.
    assert_same(401, $api['status']); // Refused.
    assert_contains('application/json', $api['headers']); // JSON.
    $decoded = json_decode($api['body'], true); // The answer.
    assert_same('error', $decoded['status']); // The API's error shape.
    assert_contains('private test site', $decoded['error']['message']); // Why.
    assert_true(isset($decoded['meta']['requestId'], $decoded['meta']['timestamp']), 'the refusal carries meta (#437)'); // As every API error.
    assert_contains('X-Request-Id: ' . $decoded['meta']['requestId'], $api['headers']); // The same id as the header.
});

test('#357: a global administrator and a named person are let in; anyone else is refused', function () use ($db): void
{
    g2mlGateTest_mark(''); // The address decides.

    $admin   = g2mlDebugTest_signIn($db, 'GlobalAdmin', 'GlobalAdmin'); // An administrator's session.
    $page    = g2mlDebugTest_get('main', 'alpha.go2my.link', '/index.php?route=about', $admin); // Asked for.
    assert_true(str_starts_with($page['status'], 'HTTP/1.1 200') || str_contains($page['status'], ' 200'), 'administrator: ' . $page['status']); // Let in.
    assert_false(str_contains($page['body'], 'g2ml_test_gate'), 'the administrator saw the gate'); // No gate.

    $person  = g2mlGateTest_user($db, 'User'); // An ordinary account.
    $userUID = $person['uid']; // Its number.
    $user    = g2mlGateTest_session($db, $userUID, 'User'); // Signed in.
    $page    = g2mlDebugTest_get('main', 'alpha.go2my.link', '/index.php?route=about', $user); // Asked for.
    assert_contains(' 403', $page['status']); // Signed in, not named.
    assert_contains('not on the list for this test site', $page['body']); // Says why.
    g2mlGateTest_name($db, $userUID, 'beta'); // Named for beta only.
    $page = g2mlDebugTest_get('main', 'alpha.go2my.link', '/index.php?route=about', $user); // Still alpha.
    assert_contains(' 403', $page['status']); // Not for alpha.

    $beta = g2mlDebugTest_get('main', 'beta.go2my.link', '/index.php?route=about', $user); // On beta, where the account is named.
    assert_contains(' 200', $beta['status']); // Let in there.

    g2mlGateTest_name($db, $userUID, 'alpha'); // Now named for alpha.
    $page = g2mlDebugTest_get('main', 'alpha.go2my.link', '/index.php?route=about', $user); // Asked again.
    assert_contains(' 200', $page['status']); // Let in.

    $db->query('DELETE FROM `tblTestCopyAccess` WHERE `userUID` = ' . $userUID); // Name removed.
    $page = g2mlDebugTest_get('main', 'alpha.go2my.link', '/index.php?route=about', $user); // Asked again.
    assert_contains(' 403', $page['status']); // Refused at once.
});

test('#357: a copy marked live is never gated, even at a test address and for nobody', function () use ($db): void
{
    g2mlGateTest_mark('live'); // The live copy.

    try
    {
        foreach (['alpha.go2my.link', 'beta.go2my.link', 'rc.go2my.link'] as $host) // Test addresses.
        {
            $answer = g2mlGateTest_request('main', $host, '/index.php?route=about'); // Nobody signed in.
            assert_false(str_contains($answer['body'], 'g2ml_test_gate'), $host . ' showed the gate on the live copy'); // No gate.
            assert_true($answer['status'] !== 401 && $answer['status'] !== 403, $host . ' answered ' . $answer['status']); // Not refused.
        }
    }
    finally
    {
        g2mlGateTest_mark(''); // Back to unmarked.
    }

    g2mlGateTest_mark('beta'); // A copy marked as beta.

    try
    {
        foreach (['go2my.link', 'beta.go2my.link', 'alpha.example.com'] as $host) // Any address at all.
        {
            $answer = g2mlGateTest_request('main', $host, '/index.php?route=about'); // Nobody signed in.
            assert_same(401, $answer['status'], $host); // Gated as beta.
        }
    }
    finally
    {
        g2mlGateTest_mark(''); // Back to unmarked.
    }
});

test('#357: the gate\'s own sign-in form signs a named person in and sends them back to the page', function () use ($db): void
{
    g2mlGateTest_mark(''); // The address decides.

    $person = g2mlGateTest_user($db, 'User', 'Gate-357-Password!'); // A named account.
    g2mlGateTest_name($db, $person['uid'], 'rc'); // Named for rc.

    $gate   = g2mlGateTest_request('main', 'rc.go2my.link', '/index.php?route=about'); // The gate.
    $sid    = g2mlGateTest_setCookie($gate, 'G2ML_SESSION_RC'); // The session it started.
    $token  = g2mlGateTest_token($gate['body'], 'g2ml_test_gate'); // Its form token.
    assert_true($sid !== '' && $token !== '', 'no session or form token on the gate page'); // Both there.

    $wrong = g2mlGateTest_request('main', 'rc.go2my.link', '/index.php?route=about', ['g2ml_test_gate' => 'sign_in', '_csrf_token' => $token, 'email' => $person['email'], 'password' => 'wrong'], 'G2ML_SESSION_RC=' . $sid); // A wrong password.
    assert_same(401, $wrong['status']); // Still the gate.
    assert_contains('Invalid email or password.', $wrong['body']); // Says so.

    $token = g2mlGateTest_token($wrong['body'], 'g2ml_test_gate'); // A fresh token.
    $right = g2mlGateTest_request('main', 'rc.go2my.link', '/index.php?route=about', ['g2ml_test_gate' => 'sign_in', '_csrf_token' => $token, 'email' => $person['email'], 'password' => 'Gate-357-Password!'], 'G2ML_SESSION_RC=' . $sid); // The right one.
    assert_same(303, $right['status']); // Sent on.
    assert_contains('Location: /index.php?route=about', $right['headers']); // To the same page.

    $newSid = g2mlGateTest_setCookie($right, 'G2ML_SESSION_RC'); // A new session number after signing in.
    assert_true($newSid !== '' && $newSid !== $sid, 'the session number did not change on sign-in'); // Against fixation.

    $page = g2mlGateTest_request('main', 'rc.go2my.link', '/index.php?route=about', [], 'G2ML_SESSION_RC=' . $newSid); // Back to the page.
    assert_same(200, $page['status']); // Let in.

    $forged = g2mlGateTest_request('main', 'rc.go2my.link', '/index.php?route=about', ['g2ml_test_gate' => 'sign_in', '_csrf_token' => 'forged', 'email' => $person['email'], 'password' => 'Gate-357-Password!']); // No session, a forged token.
    assert_same(401, $forged['status']); // Refused.
    assert_contains('open too long', $forged['body']); // The form-token message.
});

test('#357: a hand-over works once, only on its own address, and only for someone still allowed', function () use ($db): void
{
    g2mlGateTest_mark(''); // The address decides.

    $from   = ['Origin' => 'https://alpha.go2my.link']; // As a browser posts it from the main test site.
    $person = g2mlGateTest_user($db, 'User'); // A named account.
    g2mlGateTest_name($db, $person['uid'], 'alpha'); // Named for alpha.

    $cookie = 'G2ML_SESSION_ALPHA=' . g2mlGateTest_session($db, $person['uid'], 'User'); // Signed in on the main test site.

    $choices = g2mlGateTest_request('main', 'alpha.go2my.link', '/index.php?route=test-sites', [], $cookie); // The page of addresses.
    assert_same(200, $choices['status']); // Let in.
    assert_contains('alpha.admin.go2my.link', $choices['body']); // The dashboard is offered.

    $made = g2mlGateTest_request('main', 'alpha.go2my.link', '/index.php?route=test-sites', ['site' => 'admin', '_csrf_token' => g2mlGateTest_token($choices['body'], 'value="admin"')], $cookie); // Ask for a hand-over.
    assert_same(200, $made['status']); // The forwarding page.
    assert_contains('action="https://alpha.admin.go2my.link/"', $made['body']); // Posts to that address only.
    assert_contains('form-action', $made['headers']); // Its own security policy...
    assert_contains('https://alpha.admin.go2my.link', $made['headers']); // ...naming that address.
    assert_true(preg_match('/name="g2ml_test_handover" value="([0-9a-f]{64}\.[0-9a-f]{64})"/', $made['body'], $found) === 1, 'no hand-over on the page'); // The hand-over.
    $handOver = $found[1]; // Kept.

    $stored = $db->query("SELECT `tokenHash` FROM `tblTestCopyHandOvers` WHERE `userUID` = " . $person['uid'])->fetch_all(MYSQLI_ASSOC); // What the database holds.
    assert_same(1, count($stored)); // One.
    assert_false(str_contains($handOver, $stored[0]['tokenHash']), 'the database holds the hand-over itself'); // Only a fingerprint.

    $elsewhere = g2mlGateTest_request('short', 'alpha.g2my.link', '/index.php', ['g2ml_test_handover' => $handOver], '', $from); // Used on another address.
    assert_same(401, $elsewhere['status']); // Refused.
    assert_contains('could not be used', $elsewhere['body']); // Says so.

    foreach ([[], ['Origin' => 'https://evil.example'], ['Origin' => 'null'], ['Origin' => 'https://alpha.admin.go2my.link'], ['Origin' => 'https://beta.go2my.link']] as $wrong) // Posted from nowhere, or from elsewhere.
    {
        $refused = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', '/index.php', ['g2ml_test_handover' => $handOver], '', $wrong); // Tried.
        assert_same(401, $refused['status'], g2ml_test_export($wrong)); // Refused.
        assert_same('', g2mlGateTest_setCookie($refused, 'G2ML_TEST_PASS_ALPHA'), 'a pass was given'); // Nothing given.
    }

    $unused = $db->query('SELECT COUNT(*) AS `n` FROM `tblTestCopyHandOvers` WHERE `userUID` = ' . $person['uid'] . ' AND `usedAt` IS NULL')->fetch_assoc(); // Still waiting?
    assert_same(1, (int) $unused['n'], 'a refused post used the hand-over up'); // Not used up.

    $used = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', '/index.php', ['g2ml_test_handover' => $handOver], '', $from); // Used where it was meant for.
    assert_same(303, $used['status']); // Signed in and sent on.
    assert_contains('Location: /', $used['headers']); // To that address's home page, nowhere else.
    $adminSid = g2mlGateTest_setCookie($used, 'G2ML_SESSION_ALPHA'); // The new session there.
    assert_true($adminSid !== '', 'no session on the dashboard'); // Signed in.

    $home = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', '/index.php', [], 'G2ML_SESSION_ALPHA=' . $adminSid); // The dashboard.
    assert_true($home['status'] !== 401 && $home['status'] !== 403, 'the dashboard refused the handed-over sign-in: ' . $home['status']); // Let in.

    $again = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', '/index.php', ['g2ml_test_handover' => $handOver], '', $from); // The same hand-over again.
    assert_same(401, $again['status']); // Works once only.

    $forged = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', '/index.php', ['g2ml_test_handover' => str_repeat('a', 64) . '.' . str_repeat('b', 64)], '', $from); // A made-up one.
    assert_same(401, $forged['status']); // Refused.

    // A hand-over made for someone who is removed before using it.
    $made2 = g2mlGateTest_request('main', 'alpha.go2my.link', '/index.php?route=test-sites', ['site' => 'linkspage', '_csrf_token' => g2mlGateTest_token(g2mlGateTest_request('main', 'alpha.go2my.link', '/index.php?route=test-sites', [], $cookie)['body'], 'value="linkspage"')], $cookie); // Another hand-over.
    assert_true(preg_match('/name="g2ml_test_handover" value="([0-9a-f.]+)"/', $made2['body'], $found2) === 1, 'no second hand-over'); // Made.
    $db->query('DELETE FROM `tblTestCopyAccess` WHERE `userUID` = ' . $person['uid']); // Name removed.
    $late = g2mlGateTest_request('links', 'alpha.lnks.page', '/index.php', ['g2ml_test_handover' => $found2[1]], '', $from); // Then used.
    assert_same(401, $late['status']); // Refused.
});

/**
 * Check an API key in a separate process run as one copy of the site, as the
 * public API does (which only answers over HTTPS, so it cannot be asked
 * through the test web server at a test address).
 *
 * @param  string $channel  'live', 'alpha', 'beta', 'rc' or 'unknown'.
 * @param  string $host     The Host header.
 * @param  string $key      The key.
 * @return string           'ok', or the refusal reason ('' when generic).
 */
function g2mlGateTest_verifyKey(string $channel, string $host, string $key): string
{
    $functions = dirname(__DIR__, 2) . '/web/_functions/'; // The real code.
    $script    = "<?php\n"; // The program text.

    foreach (['DB_HOST', 'DB_PORT', 'DB_USER', 'DB_PASS', 'DB_NAME', 'DB_CHARSET'] as $name) // Same database.
    {
        $script .= 'define(' . var_export($name, true) . ', ' . var_export(constant($name), true) . ");\n"; // One constant.
    }

    $script .= 'define("G2ML_COPY_CHANNEL", ' . var_export($channel, true) . ");\n"; // Which copy.
    $script .= '$_SERVER["HTTP_HOST"] = ' . var_export($host, true) . ";\n"; // Which address.

    foreach (['effective_role.php', 'log_redaction.php', 'db_connect.php', 'db_query.php', 'security.php', 'settings.php', 'api_auth.php'] as $file) // What the key check needs.
    {
        $script .= 'require_once ' . var_export($functions . $file, true) . ";\n"; // Load it.
    }

    $script .= '$reason = null; $row = g2ml_apiVerifyKey(' . var_export($key, true) . ', $reason);' . "\n"; // Check the key.
    $script .= 'if (is_array($row)) { echo "\nRESULT:ok"; } else { echo "\nRESULT:" . (string) $reason; }' . "\n"; // The outcome.

    $path = (string) tempnam(sys_get_temp_dir(), 'g2mlgate'); // A throwaway file.
    file_put_contents($path, $script); // Save it.
    $lines = []; // Its output.
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($path) . ' 2>/dev/null', $lines, $exit); // Run it.
    unlink($path); // Remove it.

    $last = (string) end($lines); // The result line.

    if ($exit !== 0 || !str_starts_with($last, 'RESULT:')) // It did not finish.
    {
        throw new G2mlAssertionError('Child process failed: ' . implode("\n", $lines)); // Show why.
    }

    return substr($last, 7); // The outcome.
}

test('#357: on a test copy an API key works only when its owner may use that copy', function () use ($db): void
{
    require_once __DIR__ . '/settings_scope_dedupe_test.php'; // Defines the DB_ constants.

    $owner   = g2mlGateTest_user($db, 'GlobalAdmin'); // Keys are made by an administrator...
    $created = g2ml_apiGenerateKey($owner['uid'], '[default]', 'Gate 357 key', ['account:read'], null); // The key.
    assert_true($created['success'], 'the key was not made'); // Made.
    $key = $created['plaintextKey']; // The key itself.

    try
    {
        assert_same('ok', g2mlGateTest_verifyKey('alpha', 'alpha.go2my.link', $key)); // A global administrator's key works.

        $db->query("UPDATE `tblUsers` SET `role` = 'Admin' WHERE `userUID` = " . $owner['uid']); // Now an organisation administrator only.

        foreach ([['alpha', 'alpha.go2my.link'], ['alpha', 'go2my.link'], ['unknown', 'beta.go2my.link'], ['rc', 'api.example.com']] as $case) // Gated copies.
        {
            assert_same('test_copy', g2mlGateTest_verifyKey($case[0], $case[1], $key), implode(' at ', $case)); // Refused, saying why.
        }

        foreach ([['live', 'go2my.link'], ['live', 'alpha.go2my.link'], ['unknown', 'go2my.link'], ['unknown', 'links.example.com']] as $case) // Never gated.
        {
            assert_same('ok', g2mlGateTest_verifyKey($case[0], $case[1], $key), implode(' at ', $case)); // Works as before.
        }

        g2mlGateTest_name($db, $owner['uid'], 'alpha'); // Named for alpha.
        assert_same('ok', g2mlGateTest_verifyKey('alpha', 'alpha.go2my.link', $key)); // Works there now.
        assert_same('test_copy', g2mlGateTest_verifyKey('beta', 'beta.go2my.link', $key)); // Not on beta.

        $api = (string) file_get_contents(dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/api/v1/index.php'); // The API front controller.
        assert_contains("if (\$g2mlApiRefusalReason === 'test_copy')", $api); // Gives the reason.
    }
    finally
    {
        $db->query('DELETE FROM `tblAPIKeys` WHERE `apiKeyUID` = ' . (int) $created['apiKeyUID']); // Tidy up.
    }
});

test('#357: the database lookup knows administrators, named people, closed accounts and a missing table', function () use ($db): void
{
    $admin  = g2mlGateTest_user($db, 'GlobalAdmin'); // An administrator.
    $person = g2mlGateTest_user($db, 'User'); // An ordinary account.

    assert_same('admin', g2ml_testGateAccountLookup($admin['uid'], 'alpha', null)); // Always allowed.
    assert_same('not_named', g2ml_testGateAccountLookup($person['uid'], 'alpha', null)); // Not named.
    g2mlGateTest_name($db, $person['uid'], 'alpha'); // Named.
    assert_same('named', g2ml_testGateAccountLookup($person['uid'], 'alpha', null)); // Now named.
    assert_same('not_named', g2ml_testGateAccountLookup($person['uid'], 'beta', null)); // For alpha only.
    assert_same('no_user', g2ml_testGateAccountLookup($person['uid'], 'alpha', 'not-a-real-session')); // A session that does not exist.

    $db->query('UPDATE `tblUsers` SET `isSuspended` = 1 WHERE `userUID` = ' . $person['uid']); // Suspended.
    assert_same('no_user', g2ml_testGateAccountLookup($person['uid'], 'alpha', null)); // Treated as nobody.
    $db->query('UPDATE `tblUsers` SET `isSuspended` = 0 WHERE `userUID` = ' . $person['uid']); // Back.

    $db->query('RENAME TABLE `tblTestCopyAccess` TO `tblTestCopyAccess_gate357`'); // The table goes missing.

    try
    {
        assert_same('no_table', g2ml_testGateAccountLookup($person['uid'], 'alpha', null)); // Only administrators then.
        assert_same('admin', g2ml_testGateAccountLookup($admin['uid'], 'alpha', null)); // Still allowed.
        assert_same('refused', g2ml_testGateVerdict('alpha', $person['uid'], g2ml_testGateAccountLookup($person['uid'], 'alpha', null))); // Refused.
        assert_same(false, g2ml_testAccessList()); // The staff list says it cannot be read.
    }
    finally
    {
        $db->query('RENAME TABLE `tblTestCopyAccess_gate357` TO `tblTestCopyAccess`'); // Put back.
    }
});

test('#357: the staff page adds and removes names on the live copy, logged, and only shows them on a test copy', function () use ($db): void
{
    $staff  = g2mlDebugTest_signIn($db, 'GlobalAdmin', 'GlobalAdmin'); // An administrator's session.
    $person = g2mlGateTest_user($db, 'User'); // Someone to name.

    g2mlGateTest_mark('live'); // The live copy: changes allowed.

    try
    {
        $cookie = 'G2ML_SESSION=' . $staff; // The live cookie name.
        $page   = g2mlGateTest_request('admin', 'admin.go2my.link', '/index.php?route=staff/test-access', [], $cookie); // The page.
        assert_same(200, $page['status']); // Shown.
        assert_contains('Release candidate', $page['body']); // One card per copy.

        $token = g2mlGateTest_token($page['body'], 'name="copy" value="beta"', 'name="change" value="add"'); // The beta add form's token.
        $added = g2mlGateTest_request('admin', 'admin.go2my.link', '/index.php?route=staff/test-access', ['change' => 'add', 'copy' => 'beta', 'email' => strtoupper($person['email']), '_csrf_token' => $token], $cookie); // Add, in capitals.
        assert_same(200, $added['status']); // Shown.
        assert_contains('was added to Beta', $added['body']); // Says so.
        assert_same(1, (int) $db->query("SELECT COUNT(*) FROM `tblTestCopyAccess` WHERE `copyName` = 'beta' AND `userUID` = " . $person['uid'])->fetch_row()[0]); // Saved.
        assert_true((int) $db->query("SELECT COUNT(*) FROM `tblActivityLog` WHERE `logAction` = 'test_access_granted'")->fetch_row()[0] > 0, 'the change was not logged'); // Logged.

        $unknown = g2mlGateTest_request('admin', 'admin.go2my.link', '/index.php?route=staff/test-access', ['change' => 'add', 'copy' => 'beta', 'email' => 'nobody-357@example.invalid', '_csrf_token' => g2mlGateTest_token($added['body'], 'name="copy" value="beta"', 'name="change" value="add"')], $cookie); // An address with no account.
        assert_contains('No account uses that e-mail address', $unknown['body']); // Says so.

        $removeToken = g2mlGateTest_token($unknown['body'], 'name="user_uid" value="' . $person['uid'] . '"'); // The remove form's token.
        $removed = g2mlGateTest_request('admin', 'admin.go2my.link', '/index.php?route=staff/test-access', ['change' => 'remove', 'copy' => 'beta', 'user_uid' => (string) $person['uid'], '_csrf_token' => $removeToken], $cookie); // Remove.
        assert_contains('was removed from Beta', $removed['body']); // Says so.
        assert_same(0, (int) $db->query('SELECT COUNT(*) FROM `tblTestCopyAccess` WHERE `userUID` = ' . $person['uid'])->fetch_row()[0]); // Gone.
        assert_true((int) $db->query("SELECT COUNT(*) FROM `tblActivityLog` WHERE `logAction` = 'test_access_removed'")->fetch_row()[0] > 0, 'the removal was not logged'); // Logged.
    }
    finally
    {
        g2mlGateTest_mark(''); // Back to unmarked.
    }

    g2mlGateTest_mark('alpha'); // A test copy: look only.

    try
    {
        $cookie = 'G2ML_SESSION_ALPHA=' . $staff; // The test cookie name.
        $page   = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', '/index.php?route=staff/test-access', [], $cookie); // The page.
        assert_same(200, $page['status']); // An administrator is let in.
        assert_contains('can be read here, but not changed', $page['body']); // Says so.
        assert_false(str_contains($page['body'], 'name="change" value="add"'), 'an add form was shown on a test copy'); // No forms.

        $refused = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', '/index.php?route=staff/test-access', ['change' => 'add', 'copy' => 'alpha', 'email' => $person['email'], '_csrf_token' => 'x'], $cookie); // Tried anyway.
        assert_same(403, $refused['status']); // Refused.
        assert_same(0, (int) $db->query('SELECT COUNT(*) FROM `tblTestCopyAccess` WHERE `userUID` = ' . $person['uid'])->fetch_row()[0]); // Nothing saved.
    }
    finally
    {
        g2mlGateTest_mark(''); // Back to unmarked.
    }
});

test('#357: account export lists the test sites a person is named for, and erasure removes them', function () use ($db): void
{
    $person = g2mlGateTest_user($db, 'User'); // The account.
    $staff  = g2mlGateTest_user($db, 'GlobalAdmin'); // The one who named someone.
    $other  = g2mlGateTest_user($db, 'User'); // Someone else they named.

    g2mlGateTest_name($db, $person['uid'], 'alpha'); // Named for alpha.
    g2mlGateTest_name($db, $person['uid'], 'rc'); // And rc.
    $db->query("INSERT INTO `tblTestCopyAccess` (`userUID`, `copyName`, `grantedByUserUID`) VALUES (" . $other['uid'] . ", 'beta', " . $person['uid'] . ")"); // The person named someone else.
    $db->query("INSERT INTO `tblTestCopyHandOvers` (`tokenHash`, `userUID`, `copyName`, `targetHost`, `expiresAt`) VALUES (REPEAT('c', 64), " . $person['uid'] . ", 'alpha', 'alpha.g2my.link', NOW())"); // A hand-over.

    $exported = g2ml_testAccessExport($db, $person['uid']); // As the export gathers it.
    assert_same(['alpha', 'rc'], array_column($exported, 'copyName')); // Both copies.

    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/data_rights.php'); // The export and erasure.
    assert_contains("\$userData['test_site_access'] = g2ml_testAccessExport(\$db, \$userUID);", $source); // In the export.
    assert_contains('g2ml_testAccessErase($db, $userUID);', $source); // In the erasure.

    assert_true(g2ml_anonymiseUserData($person['uid']), 'the erasure failed'); // Erase the account.
    assert_same(0, (int) $db->query('SELECT COUNT(*) FROM `tblTestCopyAccess` WHERE `userUID` = ' . $person['uid'])->fetch_row()[0]); // Names gone.
    assert_same(0, (int) $db->query('SELECT COUNT(*) FROM `tblTestCopyHandOvers` WHERE `userUID` = ' . $person['uid'])->fetch_row()[0]); // Hand-overs gone.
    $kept = $db->query('SELECT `grantedByUserUID` FROM `tblTestCopyAccess` WHERE `userUID` = ' . $other['uid'])->fetch_all(MYSQLI_ASSOC); // The name they added.
    assert_same([['grantedByUserUID' => null]], $kept); // Kept, without them.
});

test('#357: someone let in gets the hidden pass, and nobody else does', function () use ($db): void
{
    g2mlGateTest_mark(''); // The address decides.

    $passFile = g2mlDebugTest_site()['web'] . '/.g2ml-static-pass'; // Where the upload puts the code.
    $code     = bin2hex(random_bytes(32)); // A code for this test.
    file_put_contents($passFile, $code . "\n"); // As the upload writes it.

    try
    {
        $anonymous = g2mlGateTest_request('main', 'alpha.go2my.link', '/index.php?route=about'); // Nobody signed in.
        assert_same('', g2mlGateTest_setCookie($anonymous, 'G2ML_TEST_PASS_ALPHA'), 'a pass was given to nobody'); // No pass.

        $admin = g2mlDebugTest_signIn($db, 'GlobalAdmin', 'GlobalAdmin'); // An administrator.
        $page  = g2mlGateTest_request('main', 'alpha.go2my.link', '/index.php?route=about', [], 'G2ML_SESSION_ALPHA=' . $admin); // Let in.
        assert_same(200, $page['status']); // Shown.
        assert_same($code, g2mlGateTest_setCookie($page, 'G2ML_TEST_PASS_ALPHA')); // The pass, with this copy's code.
        assert_true(preg_match('/^Set-Cookie: G2ML_TEST_PASS_ALPHA=[^\r\n]*HttpOnly/mi', $page['headers']) === 1, 'the pass is readable by scripts'); // Not readable by scripts.

        $kept = g2mlGateTest_request('main', 'alpha.go2my.link', '/index.php?route=about', [], 'G2ML_SESSION_ALPHA=' . $admin . '; G2ML_TEST_PASS_ALPHA=' . $code); // Already holds it.
        assert_same('', g2mlGateTest_setCookie($kept, 'G2ML_TEST_PASS_ALPHA'), 'the pass was sent again'); // Not sent again.

        $taken = g2mlGateTest_request('main', 'alpha.go2my.link', '/index.php?route=about', [], 'G2ML_TEST_PASS_ALPHA=' . $code); // Holds a pass but is not signed in.
        assert_same(401, $taken['status']); // The gate.
        assert_contains('G2ML_TEST_PASS_ALPHA=deleted', $taken['headers']); // The pass is taken away.

    }
    finally
    {
        unlink($passFile); // Tidy up.
    }
});

/**
 * One request to a holding page, through its own throwaway web server on the
 * temporary copy.
 *
 * @param  string $folder  The component's folder under web/.
 * @param  string $host    The Host header.
 * @param  string $cookie  The whole Cookie header, or ''.
 * @return array{status: int, headers: string, body: string}
 */
function g2mlGateTest_landing(string $folder, string $host, string $cookie = ''): array
{
    $site  = g2mlDebugTest_site(); // The temporary copy.
    $probe = stream_socket_server('tcp://127.0.0.1:0'); // A free port.
    $port  = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1); // Its number.
    fclose($probe); // Release it.

    $process = proc_open( // The server.
        [PHP_BINARY, '-d', 'session.save_path=' . $site['sessions'], '-S', '127.0.0.1:' . $port, '-t', $site['web'] . '/' . $folder . '/public_html_landing'],
        [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes
    );

    try
    {
        for ($attempt = 0; $attempt < 100; $attempt++) // Wait for it.
        {
            $socket = @fsockopen('127.0.0.1', $port); // Listening yet?

            if ($socket !== false) // Yes.
            {
                fclose($socket); // Done.
                break; // Ready.
            }

            usleep(50000); // A moment.
        }

        $header = 'Host: ' . $host . "\r\n"; // The address.

        if ($cookie !== '') // Cookies to send.
        {
            $header .= 'Cookie: ' . $cookie . "\r\n"; // Sent.
        }

        $stream = fopen('http://127.0.0.1:' . $port . '/index.php', 'r', false, stream_context_create(['http' => ['header' => $header, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30]])); // Ask.

        if ($stream === false) // No answer.
        {
            throw new RuntimeException('No answer from the holding page of ' . $folder); // Stop the test.
        }

        $meta = stream_get_meta_data($stream); // The headers.
        $body = (string) stream_get_contents($stream); // The body.
        fclose($stream); // Done.
        preg_match('#^HTTP/\S+ (\d{3})#', (string) $meta['wrapper_data'][0], $status); // The status code.

        return ['status' => (int) $status[1], 'headers' => implode("\n", $meta['wrapper_data']), 'body' => $body]; // The answer.
    }
    finally
    {
        proc_terminate($process); // Stop the server.
        proc_close($process); // Release it.
    }
}

test('#357: the API reference and holding pages refuse a removed person on a test copy, and are unchanged on live', function () use ($db): void
{
    g2mlGateTest_mark(''); // The address decides.

    $passFile = g2mlDebugTest_site()['web'] . '/.g2ml-static-pass'; // Where the upload puts the code.
    $code     = bin2hex(random_bytes(32)); // A code for this test.
    file_put_contents($passFile, $code . "\n"); // As the upload writes it.

    $person = g2mlGateTest_user($db, 'User'); // A named account.
    g2mlGateTest_name($db, $person['uid'], 'alpha'); // Named for alpha.
    $cookie = 'G2ML_SESSION_ALPHA=' . g2mlGateTest_session($db, $person['uid'], 'User') . '; G2ML_TEST_PASS_ALPHA=' . $code; // Signed in, holding the pass.

    // Each page, asked for at a host with the cookies given.
    $pages = [
        'api reference'  => function (string $host, string $send): array { return g2mlGateTest_request('main', $host, '/api/docs/index.php', [], $send); },
        'api console'    => function (string $host, string $send): array { return g2mlGateTest_request('main', $host, '/api/docs/swagger/index.php', [], $send); },
        'main holding'   => function (string $host, string $send): array { return g2mlGateTest_landing('Go2My.Link', $host, $send); },
        'short holding'  => function (string $host, string $send): array { return g2mlGateTest_landing('G2My.Link', $host, $send); },
        'links holding'  => function (string $host, string $send): array { return g2mlGateTest_landing('Lnks.page', $host, $send); },
    ];

    try
    {
        foreach ($pages as $name => $ask) // While named.
        {
            $page = $ask('alpha.go2my.link', $cookie); // Asked for.
            assert_same(200, $page['status'], $name . ' while named'); // Shown.
            assert_false(str_contains($page['body'], 'g2ml_test_gate'), $name . ' showed the gate to a named person'); // The page itself.

            $nobody = $ask('alpha.go2my.link', 'G2ML_TEST_PASS_ALPHA=' . $code); // A pass but no sign-in.
            assert_same(401, $nobody['status'], $name . ' with only a pass'); // The gate.
            assert_contains('name="g2ml_test_gate" value="sign_in"', $nobody['body'], $name); // With its form.
        }

        $db->query('DELETE FROM `tblTestCopyAccess` WHERE `userUID` = ' . $person['uid']); // Removed.

        foreach ($pages as $name => $ask) // After removal, still holding the pass.
        {
            $page = $ask('alpha.go2my.link', $cookie); // Asked again.
            assert_same(403, $page['status'], $name . ' after removal'); // Refused at once.
            assert_contains('not on the list for this test site', $page['body'], $name); // Says why.
        }

        g2mlGateTest_mark('live'); // The live copy.

        foreach ($pages as $name => $ask) // Nobody signed in.
        {
            foreach (['go2my.link', 'alpha.go2my.link'] as $host) // A live address, and a test one.
            {
                $page = $ask($host, ''); // Asked for.
                assert_same(200, $page['status'], $name . ' on live at ' . $host); // Shown.
                assert_false(str_contains($page['body'], 'g2ml_test_gate'), $name . ' gated the live copy'); // No gate.
                assert_false(str_contains($page['headers'], 'Set-Cookie'), $name . ' started a session on live'); // Nothing started.
                assert_false(str_contains($page['headers'], 'X-Robots-Tag'), $name . ' sent a robots header on live'); // No new header.
            }
        }
    }
    finally
    {
        g2mlGateTest_mark(''); // Back to unmarked.
        unlink($passFile); // Tidy up.
    }
});

test('#357: the timed clean-up deletes hand-overs a day after they expire, with the switch off', function () use ($db): void
{
    $person = g2mlGateTest_user($db, 'User'); // An account.
    $old    = hash('sha256', random_bytes(16)); // An old fingerprint.
    $recent = hash('sha256', random_bytes(16)); // A recent one.

    $statement = $db->prepare("INSERT INTO `tblTestCopyHandOvers` (`tokenHash`, `userUID`, `copyName`, `targetHost`, `expiresAt`) VALUES (?, ?, 'alpha', 'alpha.g2my.link', DATE_SUB(NOW(), INTERVAL ? HOUR))"); // A row.

    foreach ([[$old, 25], [$recent, 23]] as $row) // Over and under a day.
    {
        $statement->bind_param('sii', $row[0], $person['uid'], $row[1]); // Its values.
        $statement->execute(); // Added.
    }

    $statement->close(); // Done.

    $saved = getSetting('retention.enforcement_enabled', false); // The switch as it was.
    setSetting('retention.enforcement_enabled', false, 'System'); // Off.

    try
    {
        $report = g2ml_cronRunRetentionJob(10, 100); // The timed job.
    }
    finally
    {
        setSetting('retention.enforcement_enabled', $saved, 'System'); // Put it back.
    }

    assert_true(isset($report['testHandOvers']), 'the job does not report the hand-overs'); // Reported.
    assert_false(isset($report['failed']), 'a sweep failed'); // No fault.

    $left = $db->query('SELECT `tokenHash` FROM `tblTestCopyHandOvers` WHERE `userUID` = ' . $person['uid'])->fetch_all(MYSQLI_ASSOC); // What remains.
    assert_same([['tokenHash' => $recent]], $left); // Only the recent one.
});
