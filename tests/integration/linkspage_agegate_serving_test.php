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
 * 🧪 Integration tests — the 18-or-older step on every public address (#229)
 * ============================================================================
 *
 * Asks for LinksPages over HTTP, the way a visitor's browser does, on both
 * public addresses:
 *
 *   - a partner's own verified domain (served by G2My.Link), at the root and
 *     at a path that is not a short code;
 *   - lnks.page/<name>.
 *
 * A page with a link marked as adult content must show the confirmation step
 * first, show no link before the visitor confirms, accept the confirmation
 * only with a valid form token, and then show the page. The cookies must work
 * on the address that set them (no Domain attribute).
 *
 * Uses the copy of the site made by debug_access_test.php (g2mlDebugTest_*)
 * and the database helpers in linkspage_custom_domain_fallback_test.php
 * (g2ml_lpcdf_*). The runner loads every test file before running any test,
 * so both are available here.
 *
 * Not covered: Apache and the .htaccess files (the built-in server does not
 * read them), HTTPS, and a real browser.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.0.0 — Launch Hardening (#229)
 * ============================================================================
 */

declare(strict_types=1);

// Do nothing when there is no database connection.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

/**
 * Start one web server for each public web root, once per test run.
 *
 * @return array<string, int>  Web root name => port.
 */
function g2mlAgeServeTest_ports(): array
{
    static $ports = null;

    // Find the test site.
    $site = g2mlDebugTest_site();

    // Other tests rewrite the credentials in the shared copy (one points them
    // at an address with no database), so write the good ones each time.
    g2mlDebugTest_credentials($site['web'], g2ml_test_env('G2ML_TEST_DB_HOST', '127.0.0.1'));

    // Return the ports already found when the servers are running.
    if ($ports !== null)
    {
        return $ports;
    }

    // List the two web roots to serve.
    $roots = array(
        'short' => $site['web'] . '/G2My.Link/public_html',
        'pages' => $site['web'] . '/Lnks.page/public_html',
    );

    // Start empty lists of ports and server processes.
    $ports     = array();
    $processes = array();

    // For each web root, find a free port.
    foreach ($roots as $name => $root)
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $port  = (int) substr(strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $log     = $site['sessions'] . '/agegate_' . $name;
        $process = proc_open(
            array(
                PHP_BINARY,
                '-d', 'display_errors=1',
                '-d', 'html_errors=0',
                '-d', 'session.save_path=' . $site['sessions'],
                // The credentials file is rewritten above; read it afresh.
                '-d', 'opcache.enable=0',
                '-S', '127.0.0.1:' . $port,
                '-t', $root,
            ),
            array(
                0 => array('pipe', 'r'),
                1 => array('file', $log . '.out', 'w'),
                2 => array('file', $log . '.err', 'w'),
            ),
            $pipes
        );

        // Count the tries to reach the server.
        $tries = 0;

        // Try to connect to the new server, up to 100 times.
        while ($tries < 100)
        {
            $connection = @fsockopen('127.0.0.1', $port);

            // Stop trying once the server answers.
            if ($connection !== false)
            {
                fclose($connection);
                break;
            }

            // Wait briefly and count the try.
            usleep(50000);
            $tries++;
        }

        // Remember the port and the process for this web root.
        $ports[$name] = $port;
        $processes[]  = $process;
    }

    // The log files are inside the copy's folder, which the shutdown function
    // in g2mlDebugTest_site() removes.
    register_shutdown_function(function () use ($processes): void
    {
        foreach ($processes as $process)
        {
            proc_terminate($process);
            proc_close($process);
        }
    });

    return $ports;
}

/**
 * Send one request. Redirects are not followed.
 *
 * @param  array<string, string>  $cookies  Cookie name => value.
 * @param  array<string, mixed>|null $post  Form fields; null means a GET.
 * @return array{status: int, headers: array<int, string>, body: string}
 */
function g2mlAgeServeTest_request(string $root, string $host, string $path, array $cookies = array(), ?array $post = null): array
{
    $ports   = g2mlAgeServeTest_ports();
    $headers = 'Host: ' . $host . "\r\n";

    // Add a cookie header when there are cookies to send.
    if (count($cookies) > 0)
    {
        $pairs = array();

        // Join each cookie name and value.
        foreach ($cookies as $name => $value)
        {
            $pairs[] = $name . '=' . $value;
        }

        // Add the joined cookies to the headers.
        $headers .= 'Cookie: ' . implode('; ', $pairs) . "\r\n";
    }

    // Start with a plain GET request that does not follow redirects.
    $options = array(
        'method'          => 'GET',
        'ignore_errors'   => true,
        'follow_location' => 0,
        'timeout'         => 20,
    );

    // Turn it into a form POST when there is data to send.
    if ($post !== null)
    {
        $options['method']  = 'POST';
        $options['content'] = http_build_query($post);
        $headers           .= "Content-Type: application/x-www-form-urlencoded\r\n";
    }

    // Add the headers to the options.
    $options['header'] = $headers;

    // Open the address on the local server.
    $stream = fopen(
        'http://127.0.0.1:' . $ports[$root] . $path,
        'r',
        false,
        stream_context_create(array('http' => $options))
    );

    // Stop with an error when there was no answer.
    if ($stream === false)
    {
        throw new RuntimeException('No answer for ' . $host . $path);
    }

    // Read the headers and body, then close the stream.
    $meta = stream_get_meta_data($stream);
    $body = (string) stream_get_contents($stream);
    fclose($stream);

    // Read the status code from the first header line.
    preg_match('/^HTTP\/\S+ (\d{3})/', (string) $meta['wrapper_data'][0], $matches);

    // Use the status code the pattern found, or 0 when it found none.
    $statusCode = 0; // No status code found yet.
    if (isset($matches[1]))
    {
        $statusCode = (int) $matches[1]; // The code from the first header line.
    }

    // Give back the status, the headers and the body.
    return array(
        'status'  => $statusCode,
        'headers' => $meta['wrapper_data'],
        'body'    => $body,
    );
}

/**
 * The Set-Cookie line for one cookie (the last one, as a browser would keep),
 * or '' when the response did not set it.
 *
 * @param array{headers: array<int, string>} $response
 */
function g2mlAgeServeTest_setCookieLine(array $response, string $name): string
{
    $found = '';

    // Find the last Set-Cookie line for this cookie name.
    foreach ($response['headers'] as $line)
    {
        if (stripos($line, 'Set-Cookie: ' . $name . '=') === 0)
        {
            $found = $line;
        }
    }

    return $found;
}

/**
 * The value part of a Set-Cookie line, exactly as sent.
 */
function g2mlAgeServeTest_cookieValue(string $line): string
{
    $pair = explode(';', substr($line, strlen('Set-Cookie: ')))[0];

    // Split the pair at the first equals sign.
    $cookiePairParts = explode('=', $pair, 2);

    // Give back the value part when there is one.
    if (isset($cookiePairParts[1]))
    {
        return $cookiePairParts[1]; // The value after the equals sign.
    }

    // There was no equals sign, so there is no value.
    return '';
}

/**
 * The form token in a confirmation page, or ''.
 */
function g2mlAgeServeTest_formToken(string $body): string
{
    if (preg_match('/name="_csrf_token" value="([0-9a-f]+)"/', $body, $matches) === 1)
    {
        return $matches[1];
    }

    return '';
}

/**
 * Make a published page with two links (one marked adult), on a verified
 * domain. Removed again when the test run ends.
 */
function g2mlAgeServeTest_fixture(mysqli $db, string $domain, string $slug, int $adult): void
{
    g2ml_lpcdf_exec(
        $db,
        "INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `tierID`, `isActive`) "
        . "VALUES ('agegateserveorg', 'Age Gate Serving Test Org', 'free', 1) "
        . "ON DUPLICATE KEY UPDATE `orgName` = VALUES(`orgName`)"
    );

    // Remove any earlier test domain and page.
    g2ml_lpcdf_delete_short_domain($db, $domain);
    g2ml_lpcdf_delete_page($db, $slug);

    // Make a template and a published page.
    $templateUID = g2ml_lpcdf_insert_template($db, 'lpcdf-test-template');
    $pageUID     = g2ml_lpcdf_insert_page($db, 'agegateserveorg', $slug, 'Age Serve Page Title', $templateUID, 1, 1);

    // Add one plain link and one link that will be marked.
    g2ml_lpcdf_insert_item($db, $pageUID, 'Plain Link Title', 'https://example.com/plain-destination');
    g2ml_lpcdf_insert_item($db, $pageUID, 'Marked Link Title', 'https://example.com/marked-destination');

    // Mark the second link as needing the age check, using the given flag.
    $statement = mysqli_prepare(
        $db,
        'UPDATE `tblLinksPageItems` SET `requiresAgeGate` = ? WHERE `pageUID` = ? AND `itemTitle` = ?'
    );
    $markedTitle = 'Marked Link Title';
    mysqli_stmt_bind_param($statement, 'iis', $adult, $pageUID, $markedTitle);
    mysqli_stmt_execute($statement);
    mysqli_stmt_close($statement);

    // Add a verified domain for the page.
    g2ml_lpcdf_insert_verified_domain($db, 'agegateserveorg', $domain, $pageUID);
}

/**
 * Remove what g2mlAgeServeTest_fixture() made.
 */
function g2mlAgeServeTest_cleanUp(mysqli $db, string $domain, string $slug): void
{
    g2ml_lpcdf_delete_short_domain($db, $domain);
    g2ml_lpcdf_delete_page($db, $slug);
}

/**
 * Fail unless the response is the confirmation step and shows nothing from the
 * page itself.
 *
 * @param array{status: int, body: string} $response
 */
function g2mlAgeServeTest_assertGated(array $response, string $label): void
{
    assert_same(200, $response['status'], $label . ': status');
    assert_contains('lp-agegate-confirm', $response['body'], $label . ': the confirmation step is shown');

    // Check none of the hidden texts appear before the visitor confirms.
    foreach (array('plain-destination', 'marked-destination', 'Plain Link Title', 'Marked Link Title', 'Age Serve Page Title') as $hidden)
    {
        assert_true(strpos($response['body'], $hidden) === false, $label . ': must not show "' . $hidden . '" before confirmation');
    }
}

/**
 * The whole visit on one address: gate, refused confirmations, a good
 * confirmation, then the page.
 *
 * @param string $root         'short' or 'pages'
 * @param string $host         The address the visitor uses
 * @param string $entryPath    Where the visitor first arrives
 * @param string $confirmPath  Where the form must send the confirmation, and
 *                             where the visitor is sent afterwards
 * @param string $confirmRequest  The same, as the built-in server needs it
 */
function g2mlAgeServeTest_visit(string $root, string $host, string $entryPath, string $confirmPath, string $confirmRequest): void
{
    $sessionName = g2ml_sessionCookieName(g2ml_environmentForHost($host));
    $label       = $host . $entryPath;

    // Visit the entry address, check the age gate is shown and the form posts to the right address.
    $first = g2mlAgeServeTest_request($root, $host, $entryPath);
    g2mlAgeServeTest_assertGated($first, $label . ' first visit');
    assert_contains('<form method="POST" action="' . $confirmPath . '">', $first['body'], $label . ': form address');

    // The session cookie must be one this host's browser will keep.
    $sessionLine = g2mlAgeServeTest_setCookieLine($first, $sessionName);
    assert_true($sessionLine !== '', $label . ': a session cookie is set');
    assert_true(stripos($sessionLine, 'domain=') === false, $label . ': the session cookie carries no Domain: ' . $sessionLine);
    assert_true(stripos($sessionLine, '; secure') !== false, $label . ': the session cookie is Secure');
    assert_true(stripos($sessionLine, 'HttpOnly') !== false, $label . ': the session cookie is HttpOnly');

    // Read the form's token.
    $token = g2mlAgeServeTest_formToken($first['body']);
    assert_true($token !== '', $label . ': the form carries a token');

    // Keep the session cookie the first visit gave.
    $cookies = array($sessionName => g2mlAgeServeTest_cookieValue($sessionLine));

    // A confirmation with no token, a wrong token, a token sent as a list, or
    // a good token without the visitor's session is refused.
    $refused = array(
        'no token'      => array($cookies, array('g2ml_agegate_confirm' => '1')),
        'wrong token'   => array($cookies, array('g2ml_agegate_confirm' => '1', '_csrf_token' => str_repeat('0', 64))),
        'token as list' => array($cookies, array('g2ml_agegate_confirm' => '1', '_csrf_token' => array('x'))),
        'no session'    => array(array(), array('g2ml_agegate_confirm' => '1', '_csrf_token' => $token)),
    );

    // Try each refused confirmation.
    foreach ($refused as $name => $case)
    {
        $response = g2mlAgeServeTest_request($root, $host, $confirmRequest, $case[0], $case[1]);

        // Check the refusal sets no confirmation cookie, shows no link and redirects.
        assert_same('', g2mlAgeServeTest_setCookieLine($response, 'g2ml_agegate'), $label . ' ' . $name . ': no confirmation cookie');
        assert_true(strpos($response['body'], 'destination') === false, $label . ' ' . $name . ': no link in the answer');
        assert_true($response['status'] >= 300 && $response['status'] < 400, $label . ' ' . $name . ': redirects, got ' . $response['status']);
    }

    // A made-up cookie does not open the page.
    $forged = $cookies;
    $forged['g2ml_agegate'] = 'v1.' . (time() + 3600) . '.' . str_repeat('a', 64);
    g2mlAgeServeTest_assertGated(g2mlAgeServeTest_request($root, $host, $entryPath, $forged), $label . ' forged cookie');

    // Ask for a fresh form, then confirm it properly.
    $again = g2mlAgeServeTest_request($root, $host, $entryPath, $cookies);
    $token = g2mlAgeServeTest_formToken($again['body']);

    // Send a good confirmation with the token and the session.
    $confirmed = g2mlAgeServeTest_request(
        $root,
        $host,
        $confirmRequest,
        $cookies,
        array('g2ml_agegate_confirm' => '1', '_csrf_token' => $token)
    );

    // Check the good confirmation redirects to the right place.
    assert_true($confirmed['status'] >= 300 && $confirmed['status'] < 400, $label . ': a good confirmation redirects, got ' . $confirmed['status']);
    assert_true(in_array('Location: ' . $confirmPath, $confirmed['headers'], true), $label . ': redirects to ' . $confirmPath);

    // Check the confirmation cookie is set, and has no Domain, and is Secure and HttpOnly.
    $gateLine = g2mlAgeServeTest_setCookieLine($confirmed, 'g2ml_agegate');
    assert_true($gateLine !== '', $label . ': the confirmation cookie is set');
    assert_true(stripos($gateLine, 'domain=') === false, $label . ': the confirmation cookie carries no Domain: ' . $gateLine);
    assert_true(stripos($gateLine, '; secure') !== false, $label . ': the confirmation cookie is Secure');
    assert_true(stripos($gateLine, 'HttpOnly') !== false, $label . ': the confirmation cookie is HttpOnly');

    // Keep the confirmation cookie with the session cookie.
    $cookies['g2ml_agegate'] = g2mlAgeServeTest_cookieValue($gateLine);

    // Visit the entry address again with the cookies.
    $page = g2mlAgeServeTest_request($root, $host, $entryPath, $cookies);

    // Check the page is now shown, with both links.
    assert_same(200, $page['status'], $label . ': the page after confirmation');
    assert_contains('https://example.com/marked-destination', $page['body'], $label . ': the marked link is shown');
    assert_contains('https://example.com/plain-destination', $page['body'], $label . ': the other link is shown');
}

// Test: age gate (#229): the root of a partner domain asks for confirmation before showing the page
test('age gate (#229): the root of a partner domain asks for confirmation before showing the page', function () use ($db): void
{
    g2mlAgeServeTest_fixture($db, 'agegate-root.test', 'agegate-root-page', 1);

    // Visit the root of the partner domain and always clean up afterwards.
    try
    {
        g2mlAgeServeTest_visit('short', 'agegate-root.test', '/', '/', '/');
    }
    finally
    {
        g2mlAgeServeTest_cleanUp($db, 'agegate-root.test', 'agegate-root-page');
    }
});

// Test: age gate (#229): an unknown path on a partner domain asks for confirmation too
test('age gate (#229): an unknown path on a partner domain asks for confirmation too', function () use ($db): void
{
    g2mlAgeServeTest_fixture($db, 'agegate-path.test', 'agegate-path-page', 1);

    try
    {
        // What .htaccess turns agegate-path.test/nosuchcode into.
        g2mlAgeServeTest_visit('short', 'agegate-path.test', '/index.php?code=agegatenosuchcode', '/', '/');
    }
    finally
    {
        g2mlAgeServeTest_cleanUp($db, 'agegate-path.test', 'agegate-path-page');
    }
});

// Make the test page that needs the age check.
test('age gate (#229): lnks.page asks for confirmation as before', function () use ($db): void
{
    g2mlAgeServeTest_fixture($db, 'agegate-main.test', 'agegate-main-page', 1);

    try
    {
        // What .htaccess turns lnks.page/agegate-main-page into.
        $path = '/index.php?slug=agegate-main-page';
        g2mlAgeServeTest_visit('pages', 'lnks.page', $path, '/agegate-main-page', $path);
    }
    finally
    {
        g2mlAgeServeTest_cleanUp($db, 'agegate-main.test', 'agegate-main-page');
    }
});

// Test: age gate (#229): a page with no adult link is shown straight away on a partner domain
test('age gate (#229): a page with no adult link is shown straight away on a partner domain', function () use ($db): void
{
    g2mlAgeServeTest_fixture($db, 'agegate-open.test', 'agegate-open-page', 0);

    // Visit the root and an unknown path, and always clean up afterwards.
    try
    {
        foreach (array('/', '/index.php?code=agegatenosuchcode') as $path)
        {
            $response = g2mlAgeServeTest_request('short', 'agegate-open.test', $path);

            // Check the page is shown at once with the adult link and no confirmation step.
            assert_same(200, $response['status'], $path);
            assert_contains('https://example.com/marked-destination', $response['body'], $path);
            assert_true(strpos($response['body'], 'lp-agegate-confirm') === false, $path . ': no confirmation step');
        }
    }
    finally
    {
        g2mlAgeServeTest_cleanUp($db, 'agegate-open.test', 'agegate-open-page');
    }
});
