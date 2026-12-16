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
 * 🧪 Integration tests — who sees the debug panel and error details (#319)
 * ============================================================================
 *
 * D-011: on every web address only a signed-in global administrator sees the
 * debug panel or error details. These tests ask for real pages over HTTP.
 *
 * A copy of web/ is made in a temporary folder, with credentials pointing at
 * the test database and a few deliberately broken pages added. PHP's built-in
 * web server serves it with display_errors switched ON, as a badly set up host
 * would, so the application itself has to keep errors off the screen. Signed-in
 * visitors are made by writing a PHP session file and the matching database
 * session row.
 *
 * The built-in server does not read .htaccess or .user.ini files, so those are
 * checked separately (tests/unit/debug_access_test.php).
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.0.0 — Launch Hardening (#319)
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/environment.php';

// Do nothing when the test runner has not given a database connection.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

/**
 * Copy a folder and everything in it.
 */
function g2mlDebugTest_copy(string $from, string $to): void
{
    mkdir($to, 0700, true);

    foreach (scandir($from) as $name)
    {
        // Server-made folders are never copied: a working copy's own session
        // files and logs (#337) must not reach, or be read by, the test copy.
        if ($name === '.' || $name === '..' || $name === '_uploads' || $name === '_backups' || $name === '_sessions' || $name === '_logs')
        {
            continue;
        }

        // Work out the source and target of this entry.
        $source = $from . '/' . $name;

        // Copy a folder with everything inside it.
        if (is_dir($source))
        {
            g2mlDebugTest_copy($source, $to . '/' . $name);
        }
        else
        {
            copy($source, $to . '/' . $name);
        }
    }
}

/**
 * Delete a folder and everything in it.
 */
function g2mlDebugTest_remove(string $folder): void
{
    foreach (scandir($folder) as $name)
    {
        if ($name === '.' || $name === '..')
        {
            continue;
        }

        // Work out the path of this entry.
        $path = $folder . '/' . $name;

        // Remove a folder with everything inside it.
        if (is_dir($path))
        {
            g2mlDebugTest_remove($path);
        }
        else
        {
            unlink($path);
        }
    }

    // Remove the folder itself.
    rmdir($folder);
}

/**
 * Write the credentials file every component of the copy will load.
 */
function g2mlDebugTest_credentials(string $web, string $databaseHost, string $extra = ''): void
{
    $database = getenv('G2ML_TEST_DB_NAME');

    // Use the project's usual development database when none is given.
    if ($database === false || $database === '')
    {
        $database = 'mwtools_Go2MyLink';
    }

    // Read the database user.
    $user = getenv('G2ML_TEST_DB_USER');

    // Use the administrator account when none is given.
    if ($user === false || $user === '')
    {
        $user = 'root';
    }

    // Read the database password.
    $password = getenv('G2ML_TEST_DB_PASS');

    // An unset password means an empty password.
    if ($password === false)
    {
        $password = '';
    }

    // Read the database port.
    $port = getenv('G2ML_TEST_DB_PORT');

    // Use the standard MySQL port when none is given.
    if ($port === false || $port === '')
    {
        $port = '3306';
    }

    // The database settings for the copy of the site.
    $constants = array(
        'DB_HOST'                  => $databaseHost,
        'DB_PORT'                  => (int) $port,
        'DB_NAME'                  => $database,
        'DB_USER'                  => $user,
        'DB_PASS'                  => $password,
        'DB_CHARSET'               => 'utf8mb4',
        'ENCRYPTION_SALT'          => str_repeat('a1b2c3d4', 8),
        'ENCRYPTION_KEY_SECONDARY' => str_repeat('9f8e7d6c', 8),
    );

    // Start the credentials file.
    $file = "<?php\n";

    // Write each setting as a define.
    foreach ($constants as $name => $value)
    {
        $file .= 'define(' . var_export($name, true) . ', ' . var_export($value, true) . ");\n";
    }

    // Add any extra lines the caller wants.
    $file .= $extra;

    // Write the credentials into each component that has a folder for them.
    foreach (array('Go2My.Link', 'G2My.Link', 'Lnks.page') as $component)
    {
        if (!is_dir($web . '/' . $component . '/.auth'))
        {
            mkdir($web . '/' . $component . '/.auth', 0700);
        }

        // Write them into the component's own folder.
        file_put_contents($web . '/' . $component . '/.auth/auth_creds.php', $file);
    }

    // Write them into the shared folder too.
    file_put_contents($web . '/_auth_keys/auth_creds.php', $file);
}

/**
 * Make the copy of the site once per test run and start one web server for each
 * web root. Everything is removed when the test run ends.
 *
 * @return array{web: string, sessions: string, ports: array<string, int>}
 */
function g2mlDebugTest_site(): array
{
    static $site = null;

    // Reuse the site already made for this run.
    if ($site !== null)
    {
        return $site;
    }

    $base     = sys_get_temp_dir() . '/g2ml_debug319_' . bin2hex(random_bytes(6));
    $web      = $base . '/web';
    // The copy's own session folder, which page_init.php points PHP at
    // (D-093, #337), so a session written here is the one a page reads.
    $sessions = $web . '/_sessions';

    // Copy the site into the temporary folder and make its session folder.
    g2mlDebugTest_copy(dirname(__DIR__, 2) . '/web', $web);
    mkdir($sessions, 0700);

    // Read the database host.
    $databaseHost = getenv('G2ML_TEST_DB_HOST');

    // Use the local machine when no database host is given.
    if ($databaseHost === false || $databaseHost === '')
    {
        $databaseHost = '127.0.0.1';
    }

    // Write the database settings into the copy.
    g2mlDebugTest_credentials($web, $databaseHost);

    // Deliberately broken pages, only ever in this temporary copy.
    $broken = array(
        'zzthrow' => "<?php\nthrow new RuntimeException('SECRET-DETAIL-319');\n",
        'zzfatal' => "<?php\ng2ml_no_such_function_SECRET319();\n",
        'zzwarn'  => "<?php\necho 'PAGE-BODY-319';\ntrigger_error('SECRET-DETAIL-319', E_USER_WARNING);\n",
    );

    // Add each deliberately broken page.
    foreach ($broken as $name => $code)
    {
        mkdir($web . '/Go2My.Link/public_html/pages/' . $name);
        file_put_contents($web . '/Go2My.Link/public_html/pages/' . $name . '/index.php', $code);
    }

    // The web roots to start a server for.
    $roots = array(
        'main'  => $web . '/Go2My.Link/public_html',
        'admin' => $web . '/Go2My.Link/_admin/public_html',
        'short' => $web . '/G2My.Link/public_html',
        'links' => $web . '/Lnks.page/public_html',
    );

    // Start with no ports and no processes.
    $ports     = array();
    $processes = array();

    // Start a PHP web server for each root, on a free port.
    foreach ($roots as $name => $root)
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port  = (int) substr(strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $process = proc_open(
            array(
                PHP_BINARY,
                '-d', 'display_errors=1',
                '-d', 'display_startup_errors=1',
                '-d', 'html_errors=0',
                '-d', 'expose_php=1',
                '-d', 'session.save_path=' . $sessions,
                // Some tests rewrite a file in the copy; read it afresh.
                '-d', 'opcache.enable=0',
                '-S', '127.0.0.1:' . $port,
                '-t', $root,
            ),
            array(
                0 => array('pipe', 'r'),
                1 => array('file', $base . '/' . $name . '.out', 'w'),
                2 => array('file', $base . '/' . $name . '.err', 'w'),
            ),
            $pipes
        );

        // Wait up to five seconds for the server to answer.
        $tries = 0;

        // Keep trying until the server answers or the tries run out.
        while ($tries < 100)
        {
            $connection = @fsockopen('127.0.0.1', $port);

            // When it answers, stop waiting.
            if ($connection !== false)
            {
                fclose($connection);
                break;
            }

            // Wait a little before trying again.
            usleep(50000);
            $tries++;
        }

        // Remember the port and the process.
        $ports[$name] = $port;
        $processes[]  = $process;
    }

    // Stop the servers and remove the copy when the tests end.
    register_shutdown_function(function () use ($processes, $base): void
    {
        foreach ($processes as $process)
        {
            proc_terminate($process);
            proc_close($process);
        }

        // Remove the copy.
        g2mlDebugTest_remove($base);
    });

    // Give back the site details.
    $site = array('web' => $web, 'sessions' => $sessions, 'ports' => $ports);

    return $site;
}

/**
 * Ask for one page.
 *
 * @return array{status: string, headers: string, body: string}
 */
function g2mlDebugTest_get(string $root, string $host, string $path, string $sessionID = ''): array
{
    $site    = g2mlDebugTest_site();
    $headers = 'Host: ' . $host . "\r\n";

    if ($sessionID !== '')
    {
        // Each test copy has its own session cookie name (#158).
        $headers .= 'Cookie: ' . g2ml_sessionCookieName(g2ml_environmentForHost($host)) . '=' . $sessionID . "\r\n";
    }

    // Set up the request options.
    $context = stream_context_create(array('http' => array(
        'header'          => $headers,
        'ignore_errors'   => true,
        'follow_location' => 0,
        'timeout'         => 20,
    )));

    // Make the request.
    $stream = fopen('http://127.0.0.1:' . $site['ports'][$root] . $path, 'r', false, $context);

    // Stop with an error when there was no answer.
    if ($stream === false)
    {
        throw new RuntimeException('No answer for ' . $path);
    }

    // Read the status line and the body, then close the stream.
    $meta = stream_get_meta_data($stream);
    $body = (string) stream_get_contents($stream);
    fclose($stream);

    return array(
        'status'  => (string) $meta['wrapper_data'][0],
        'headers' => implode("\n", $meta['wrapper_data']),
        'body'    => $body,
    );
}

/**
 * One raw request to the temporary copy of the site, with a whole Cookie
 * header, used by g2mlDebugTest_signOut().
 *
 * @param  string                $root    'main', 'admin', 'short' or 'links'.
 * @param  string                $host    The Host header.
 * @param  string                $path    Path and query.
 * @param  string                $cookie  The whole Cookie header, or ''.
 * @param  array<string, string> $post    Form fields; a POST when not empty.
 * @return array{status: int, headers: string, body: string}
 */
function g2mlDebugTest_raw(string $root, string $host, string $path, string $cookie, array $post = array()): array
{
    $site   = g2mlDebugTest_site(); // The servers.
    $header = 'Host: ' . $host . "\r\n"; // The address.

    if ($cookie !== '') // Cookies to send.
    {
        $header .= 'Cookie: ' . $cookie . "\r\n"; // Sent.
    }

    $options = array('header' => $header, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30, 'method' => 'GET'); // A GET.

    if (count($post) > 0) // A form.
    {
        $options['method']  = 'POST'; // Sent by POST.
        $options['header'] .= "Content-Type: application/x-www-form-urlencoded\r\n"; // As a browser sends a form.
        $options['content'] = http_build_query($post); // The fields.
    }

    $stream = fopen('http://127.0.0.1:' . $site['ports'][$root] . $path, 'r', false, stream_context_create(array('http' => $options))); // Ask.

    if ($stream === false) // No answer at all.
    {
        throw new RuntimeException('No answer for ' . $path); // Stop the test.
    }

    $meta = stream_get_meta_data($stream); // The headers.
    $body = (string) stream_get_contents($stream); // The body.
    fclose($stream); // Done.

    preg_match('#^HTTP/\S+ (\d{3})#', (string) $meta['wrapper_data'][0], $status); // The status code.

    return array('status' => (int) $status[1], 'headers' => implode("\n", $meta['wrapper_data']), 'body' => $body); // The answer.
}

/**
 * A Cookie header brought up to date with the cookies an answer set: a new
 * value replaces the old one, and a deleted cookie is left out.
 *
 * @param  string                $cookie    The whole Cookie header, or ''.
 * @param  array{headers: string} $response An answer.
 * @return string
 */
function g2mlDebugTest_mergeCookies(string $cookie, array $response): string
{
    $jar = array(); // name => value, in order.

    foreach (explode(';', $cookie) as $part) // Each cookie sent.
    {
        $pair = explode('=', trim($part), 2); // Name and value.

        if (count($pair) === 2 && $pair[0] !== '') // A real cookie.
        {
            $jar[$pair[0]] = $pair[1]; // Kept.
        }
    }

    preg_match_all('/^Set-Cookie: ([^=;\s]+)=([^;\r\n]*)/mi', $response['headers'], $found, PREG_SET_ORDER); // Each cookie set.

    foreach ($found as $set) // In the order sent; the last one wins.
    {
        if ($set[2] === '' || $set[2] === 'deleted') // Deleted.
        {
            unset($jar[$set[1]]); // Left out.
        }
        else
        {
            $jar[$set[1]] = $set[2]; // The new value.
        }
    }

    $parts = array(); // The header again.

    foreach ($jar as $name => $value) // Each cookie kept.
    {
        $parts[] = $name . '=' . $value; // Name and value.
    }

    return implode('; ', $parts); // The new header.
}

/**
 * Sign out as a browser does since #372: open /logout (which shows the "Sign
 * out" button and signs nobody out), then send its form with its token.
 *
 * @param  string $root    'main' or 'admin'.
 * @param  string $host    The Host header.
 * @param  string $cookie  The whole Cookie header.
 * @return array{confirm: array, out: array, cookie: string}  The page with the
 *         button, the answer to the form, and the cookies sent with the form.
 */
function g2mlDebugTest_signOut(string $root, string $host, string $cookie): array
{
    $confirm = g2mlDebugTest_raw($root, $host, '/index.php?route=logout', $cookie); // The page with the button.
    $cookie  = g2mlDebugTest_mergeCookies($cookie, $confirm); // A session started or renewed by that page.
    $token   = ''; // The form's token.

    foreach (explode('</form>', $confirm['body']) as $form) // Each form.
    {
        if (str_contains($form, 'action="/logout"') && preg_match('/name="_csrf_token" value="([^"]+)"/', $form, $match) === 1) // A sign-out form.
        {
            $token = html_entity_decode($match[1], ENT_QUOTES); // Its token.
        }
    }

    $out = g2mlDebugTest_raw($root, $host, '/index.php?route=logout', $cookie, array('_csrf_token' => $token)); // The form, sent.

    return array('confirm' => $confirm, 'out' => $out, 'cookie' => $cookie); // Both answers.
}

/**
 * Create a user with the given role and sign them in. Returns the PHP session
 * ID to send as a cookie. The user is removed when the test run ends.
 *
 * @param  string $databaseRole  The role stored in tblUsers
 * @param  string $sessionRole   The role copied into the PHP session
 */
function g2mlDebugTest_signIn(mysqli $db, string $databaseRole, string $sessionRole, int $active = 1, int $suspended = 0, int $sessionActive = 1): string
{
    $site   = g2mlDebugTest_site();
    $marker = 'dbg319' . bin2hex(random_bytes(6));
    $email  = $marker . '@debug319.test';

    // Add a test user with the role and state asked for.
    $statement = $db->prepare(
        "INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `firstName`, `lastName`, `role`, `isActive`, `isSuspended`, `emailVerified`, `termsAcceptedAt`) "
        . "VALUES ('[default]', ?, ?, 'x', 'Debug', 'Tester', ?, ?, ?, 1, NOW())"
    );
    $statement->bind_param('sssii', $marker, $email, $databaseRole, $active, $suspended);

    // Stop with the database's message when the user could not be made.
    if ($statement->execute() === false)
    {
        throw new RuntimeException('Could not create a user: ' . $statement->error);
    }

    // Take the new user's number and close the statement.
    $userUID = (int) $statement->insert_id;
    $statement->close();

    // Make a session token and store its hash for the user.
    $token     = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $token);
    $statement = $db->prepare(
        'INSERT INTO `tblUserSessions` (`userUID`, `sessionToken`, `expiresAt`, `isActive`) '
        . 'VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY), ?)'
    );
    $statement->bind_param('isi', $userUID, $tokenHash, $sessionActive);

    // Stop with the database's message when the session could not be made.
    if ($statement->execute() === false)
    {
        throw new RuntimeException('Could not create a session: ' . $statement->error);
    }

    // Close the statement.
    $statement->close();

    // Remove the user when the tests end.
    register_shutdown_function(function () use ($userUID): void
    {
        $connection = g2ml_test_connect(
            getenv('G2ML_TEST_DB_SOCKET'),
            g2ml_test_env('G2ML_TEST_DB_HOST', '127.0.0.1'),
            (int) g2ml_test_env('G2ML_TEST_DB_PORT', '3306'),
            g2ml_test_env('G2ML_TEST_DB_NAME', 'mwtools_Go2MyLink'),
            g2ml_test_env('G2ML_TEST_DB_USER', 'root'),
            g2ml_test_env('G2ML_TEST_DB_PASS', '')
        );

        // Remove the user when the connection could be made.
        if ($connection !== null)
        {
            $connection->query('DELETE FROM `tblUsers` WHERE `userUID` = ' . $userUID);
            $connection->close();
        }
    });

    // The session values the site reads.
    $values = array(
        'user_uid'              => $userUID,
        'session_token'         => $token,
        'user_role'             => $sessionRole,
        'user_email'            => $email,
        'user_first_name'       => 'Debug',
        'user_org_handle'       => '[default]',
        '_g2ml_session_created' => time(),
    );

    // Build the session file's text.
    $data = '';

    // Add each value.
    foreach ($values as $key => $value)
    {
        $data .= $key . '|' . serialize($value);
    }

    // Write the session file under the session's name.
    file_put_contents($site['sessions'] . '/sess_' . $marker, $data);

    // The marker is letters and digits only, so it is also a valid session ID.
    return $marker;
}

/**
 * Fail if a response holds anything that only an administrator may see.
 */
function g2mlDebugTest_assertNothingLeaked(array $response, string $label, bool $checkHeaders = true): void
{
    $everything = $response['body'];

    // When headers are checked too, look at them as well as the page.
    if ($checkHeaders)
    {
        $everything = $response['headers'] . "\n" . $response['body'];
    }

    // Nothing that only an administrator may see may appear.
    foreach (array('g2ml-debug-panel', 'SECRET-DETAIL-319', 'SECRET319', 'Stack Trace:', 'Fatal error', 'X-Powered-By', 'PHP ' . PHP_VERSION, 'FROM tblSettings', '/g2ml_debug319_') as $forbidden)
    {
        assert_true(strpos($everything, $forbidden) === false, $label . ' showed "' . $forbidden . '"');
    }
}

// Test: debug output (#319): a visitor who is not signed in sees no panel on any host
test('debug output (#319): a visitor who is not signed in sees no panel on any host', function (): void
{
    foreach (array('alpha.go2my.link', 'beta.go2my.link', 'localhost', 'go2my.local', 'go2my.link') as $host)
    {
        $response = g2mlDebugTest_get('main', $host, '/index.php?route=about&debug=true');

        // A test address shows the test-site gate to anyone not signed in (#357).
        $expected = '200';

        // A test host answers 401 to a visitor not signed in, any other host 200.
        if (g2ml_isTestEnvironment(g2ml_environmentForHost($host)))
        {
            $expected = '401';
        }

        // The answer must be a complete page with nothing leaked.
        assert_contains($expected, $response['status'], $host);
        assert_contains('</html>', $response['body'], $host);
        g2mlDebugTest_assertNothingLeaked($response, $host);
    }
});

// Test: debug output (#319): signed-in users and organisation admins see no panel
test('debug output (#319): signed-in users and organisation admins see no panel', function () use ($db): void
{
    foreach (array('User', 'Admin') as $role)
    {
        $sessionID = g2mlDebugTest_signIn($db, $role, $role);

        // Check a test host and the live host.
        foreach (array('alpha.go2my.link', 'go2my.link') as $host)
        {
            $response = g2mlDebugTest_get('main', $host, '/index.php?route=about&debug=true', $sessionID);

            // On a test address someone not named for it is refused by the gate (#357).
            $expected = '200';

            // The test host must refuse with 403.
            if ($host === 'alpha.go2my.link')
            {
                $expected = '403';
            }

            // The answer must be the expected one, with nothing leaked.
            assert_contains($expected, $response['status']);
            g2mlDebugTest_assertNothingLeaked($response, $role . ' on ' . $host);
        }

        // The administration dashboard must leak nothing either.
        $response = g2mlDebugTest_get('admin', 'alpha.go2my.link', '/index.php?debug=true', $sessionID);
        g2mlDebugTest_assertNothingLeaked($response, $role . ' on the dashboard');
    }
});

// Test: debug output (#319): a signed-in global administrator sees the panel on test and local hosts
test('debug output (#319): a signed-in global administrator sees the panel on test and local hosts', function () use ($db): void
{
    $sessionID = g2mlDebugTest_signIn($db, 'GlobalAdmin', 'GlobalAdmin');

    // Check each test host.
    foreach (array('alpha.go2my.link', 'beta.go2my.link', 'localhost') as $host)
    {
        $response = g2mlDebugTest_get('main', $host, '/index.php?route=about', $sessionID);

        assert_contains('g2ml-debug-panel', $response['body'], $host);
        assert_contains('PHP ' . PHP_VERSION, $response['body'], $host);
        // The query list is there. Since #368 the settings load before the
        // session check, so before debug mode is decided, and their query is
        // no longer listed; the words' queries come after it.
        assert_contains('tblTranslations', $response['body'], $host);
    }

    // The dashboard must show the panel.
    $response = g2mlDebugTest_get('admin', 'alpha.go2my.link', '/index.php', $sessionID);
    assert_contains('g2ml-debug-panel', $response['body'], 'dashboard');
});

// Test: debug output (#319): on the live site a global administrator has to ask with ?debug=true
test('debug output (#319): on the live site a global administrator has to ask with ?debug=true', function () use ($db): void
{
    $sessionID = g2mlDebugTest_signIn($db, 'GlobalAdmin', 'GlobalAdmin');

    // Without asking for it, no panel must show.
    $response = g2mlDebugTest_get('main', 'go2my.link', '/index.php?route=about', $sessionID);
    assert_true(strpos($response['body'], 'g2ml-debug-panel') === false, 'Not asked for, so not shown');

    // Asking with debug=true must show it.
    $response = g2mlDebugTest_get('main', 'go2my.link', '/index.php?route=about&debug=true', $sessionID);
    assert_contains('g2ml-debug-panel', $response['body']);
});

// Test: debug output (#319): a demoted, switched-off, suspended or signed-out administrator sees nothing
test('debug output (#319): a demoted, switched-off, suspended or signed-out administrator sees nothing', function () use ($db): void
{
    $cases = array(
        'demoted'    => g2mlDebugTest_signIn($db, 'User', 'GlobalAdmin'),
        'inactive'   => g2mlDebugTest_signIn($db, 'GlobalAdmin', 'GlobalAdmin', 0),
        'suspended'  => g2mlDebugTest_signIn($db, 'GlobalAdmin', 'GlobalAdmin', 1, 1),
        'signed out' => g2mlDebugTest_signIn($db, 'GlobalAdmin', 'GlobalAdmin', 1, 0, 0),
    );

    // Check each kind of session on a normal page.
    foreach ($cases as $label => $sessionID)
    {
        $response = g2mlDebugTest_get('main', 'alpha.go2my.link', '/index.php?route=about', $sessionID);
        g2mlDebugTest_assertNothingLeaked($response, $label);

        // Cause an error and check that page too.
        $response = g2mlDebugTest_get('main', 'alpha.go2my.link', '/index.php?route=zzthrow', $sessionID);
        g2mlDebugTest_assertNothingLeaked($response, $label . ' (error page)');
    }
});

// Test: debug output (#319): errors show no details to others, and do to a global administrator
test('debug output (#319): errors show no details to others, and do to a global administrator', function () use ($db): void
{
    $userSession  = g2mlDebugTest_signIn($db, 'User', 'User');
    $adminSession = g2mlDebugTest_signIn($db, 'GlobalAdmin', 'GlobalAdmin');

    // Check each host, signed out and as a plain user.
    foreach (array('alpha.go2my.link', 'localhost', 'go2my.link') as $host)
    {
        foreach (array('', $userSession) as $sessionID)
        {
            foreach (array('zzthrow', 'zzfatal', 'zzwarn') as $page)
            {
                $response = g2mlDebugTest_get('main', $host, '/index.php?route=' . $page . '&debug=true', $sessionID);
                g2mlDebugTest_assertNothingLeaked($response, $page . ' on ' . $host);
            }
        }
    }

    // A local address, because a test address refuses this account at the gate (#357).
    $response = g2mlDebugTest_get('main', 'localhost', '/index.php?route=zzthrow', $userSession);
    assert_contains('500', $response['status']);
    assert_contains('Something went wrong', $response['body']);

    // Cause an error as an administrator; the details must show.
    $response = g2mlDebugTest_get('main', 'alpha.go2my.link', '/index.php?route=zzthrow', $adminSession);
    assert_contains('Stack Trace:', $response['body']);
    assert_contains('SECRET-DETAIL-319', $response['body']);
});

// Test: debug output (#319): with the database down, even an administrator sees nothing
test('debug output (#319): with the database down, even an administrator sees nothing', function () use ($db): void
{
    $sessionID = g2mlDebugTest_signIn($db, 'GlobalAdmin', 'GlobalAdmin');
    $site      = g2mlDebugTest_site();
    $original  = (string) file_get_contents($site['web'] . '/Go2My.Link/.auth/auth_creds.php');

    // Port 1 refuses the connection at once.
    g2mlDebugTest_credentials($site['web'], '127.0.0.1');
    $down = str_replace("define('DB_PORT', ", "define('DB_PORT', 1); // ", (string) file_get_contents($site['web'] . '/Go2My.Link/.auth/auth_creds.php'));
    file_put_contents($site['web'] . '/Go2My.Link/.auth/auth_creds.php', $down);

    try
    {
        foreach (array('about', 'zzthrow', 'zzfatal', 'zzwarn') as $page)
        {
            $response = g2mlDebugTest_get('main', 'alpha.go2my.link', '/index.php?route=' . $page, $sessionID);
            g2mlDebugTest_assertNothingLeaked($response, $page . ' with no database');
        }
    }
    finally
    {
        // Every component's file was rewritten above, so put every one back.
        foreach (array('Go2My.Link/.auth', 'G2My.Link/.auth', 'Lnks.page/.auth', '_auth_keys') as $folder)
        {
            file_put_contents($site['web'] . '/' . $folder . '/auth_creds.php', $original);
        }
    }
});

// Test: debug output (#319): an error before the application has started shows nothing
test('debug output (#319): an error before the application has started shows nothing', function (): void
{
    $site     = g2mlDebugTest_site();
    $path     = $site['web'] . '/Go2My.Link/.auth/auth_creds.php';
    $original = (string) file_get_contents($path);

    // The deliberately broken pages: a warning, an exception and a file that breaks.
    $broken = array(
        'a warning'          => $original . "trigger_error('SECRET-DETAIL-319', E_USER_WARNING);\n",
        'an exception'       => $original . "throw new RuntimeException('SECRET-DETAIL-319');\n",
        'a file that breaks' => "<?php\nthis is not PHP SECRET319(;\n",
    );

    // Load each broken page.
    try
    {
        foreach ($broken as $label => $code)
        {
            file_put_contents($path, $code);

            foreach (array('/index.php?route=about', '/api/v1/index.php', '/api/create/index.php', '/api/consent/index.php', '/offline.php') as $address)
            {
                // api/v1 and api/consent load the shared credentials file.
                file_put_contents($site['web'] . '/_auth_keys/auth_creds.php', $code);

                $response = g2mlDebugTest_get('main', 'alpha.go2my.link', $address);
                // No PHP code can remove the X-Powered-By header when a file
                // does not parse; .htaccess does that on the real server, and
                // the built-in test server does not read it.
                g2mlDebugTest_assertNothingLeaked($response, $label . ' on ' . $address, $label !== 'a file that breaks');
            }
        }
    }
    finally
    {
        file_put_contents($path, $original);
        file_put_contents($site['web'] . '/_auth_keys/auth_creds.php', $original);
    }
});
