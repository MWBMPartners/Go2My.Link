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
 * 🧪 Integration tests — requests that cannot be finished (#292)
 * ============================================================================
 *
 * Real HTTP requests against a temporary copy of the site: the 500 page, the
 * half-built page being thrown away, the 503 when the database cannot be
 * reached, and lists sent where text is expected.
 *
 * Uses the copy of the site, the web servers and the signed-in visitors made by
 * debug_access_test.php (the g2mlDebugTest_* helpers). The runner loads every
 * test file before running any test, so they are available here.
 *
 * Not covered: the .htaccess files (the built-in server does not read them),
 * so Apache's own ErrorDocument answers are not exercised.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.0.0 — Launch Hardening (#292)
 * ============================================================================
 */

declare(strict_types=1);

// Do nothing when the test runner has not given a database connection.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

/**
 * Send one request with any method, headers and body.
 *
 * @param  array<int, string> $extraHeaders
 * @return array{status: int, headers: string, body: string}
 */
function g2mlFailTest_request(string $root, string $host, string $path, array $extraHeaders = array(), ?string $body = null, string $sessionID = ''): array
{
    $site    = g2mlDebugTest_site();
    $headers = array_merge(array('Host: ' . $host), $extraHeaders);
    $method  = 'GET';

    // Send the session cookie when a session is given.
    if ($sessionID !== '')
    {
        $headers[] = 'Cookie: ' . g2ml_sessionCookieName(g2ml_environmentForHost($host)) . '=' . $sessionID;
    }

    // The options for the request.
    $http = array('ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30);

    // A request with a body is a POST.
    if ($body !== null)
    {
        $method          = 'POST';
        $http['content'] = $body;
    }

    // Set the method and the headers.
    $http['method'] = $method;
    $http['header'] = implode("\r\n", $headers) . "\r\n";

    // Make the request.
    $stream = fopen(
        'http://127.0.0.1:' . $site['ports'][$root] . $path,
        'r',
        false,
        stream_context_create(array('http' => $http))
    );

    // Stop with an error when there was no answer.
    if ($stream === false)
    {
        throw new RuntimeException('No answer for ' . $path);
    }

    // Read the status line and the body, then close the stream.
    $meta   = stream_get_meta_data($stream);
    $answer = (string) stream_get_contents($stream);
    fclose($stream);

    return array(
        'status'  => (int) substr((string) $meta['wrapper_data'][0], 9, 3),
        'headers' => implode("\n", $meta['wrapper_data']),
        'body'    => $answer,
    );
}

/**
 * Run $callback with some files of the temporary copy replaced, then put them
 * back (or remove the ones that did not exist).
 *
 * @param array<string, string> $files  Path below web/ => new contents.
 */
function g2mlFailTest_withFiles(array $files, callable $callback): void
{
    $web       = g2mlDebugTest_site()['web'];
    $originals = array();

    // Write each file into the copy, remembering what it replaced.
    foreach ($files as $path => $contents)
    {
        $full = $web . '/' . $path;

        // Make the folder when it is missing.
        if (!is_dir(dirname($full)))
        {
            mkdir(dirname($full), 0700, true);
        }

        // Remember what the file held, when it existed.
        if (file_exists($full))
        {
            $originals[$full] = (string) file_get_contents($full);
        }
        else
        {
            $originals[$full] = null;
        }

        // Write the new contents.
        file_put_contents($full, $contents);
    }

    // Run the callback, then put every file back.
    try
    {
        $callback();
    }
    finally
    {
        foreach ($originals as $full => $contents)
        {
            if ($contents === null)
            {
                unlink($full);
            }
            else
            {
                file_put_contents($full, $contents);
            }
        }
    }
}

/**
 * A copy of one file with $code added straight after $after.
 */
function g2mlFailTest_inserted(string $path, string $after, string $code): string
{
    $source = (string) file_get_contents(g2mlDebugTest_site()['web'] . '/' . $path);
    $at     = strpos($source, $after);

    // Stop with an error when the place to break the file cannot be found.
    if ($at === false)
    {
        throw new RuntimeException('Cannot find the place to break in ' . $path);
    }

    return substr($source, 0, $at + strlen($after)) . "\n" . $code . "\n" . substr($source, $at + strlen($after));
}

/**
 * Run $callback while no component can reach the database.
 */
function g2mlFailTest_withoutDatabase(callable $callback): void
{
    $web   = g2mlDebugTest_site()['web'];
    $files = array();

    // Point each component's credentials at a port where nothing listens.
    foreach (array('Go2My.Link/.auth', 'G2My.Link/.auth', 'Lnks.page/.auth', '_auth_keys') as $folder)
    {
        $path = $folder . '/auth_creds.php';

        // Port 1 refuses the connection at once.
        $files[$path] = str_replace(
            "define('DB_PORT', ",
            "define('DB_PORT', 1); // ",
            (string) file_get_contents($web . '/' . $path)
        );
    }

    // Run the callback with those files in place.
    g2mlFailTest_withFiles($files, $callback);
}

/**
 * Fail if the visible words of a page include a translation key name.
 */
function g2mlFailTest_assertNoKeyNames(string $body, string $label): void
{
    $visible = strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>#s', '', $body));
    $found   = array();

    // Find any text in the page that looks like a translation key name.
    preg_match('/(?<![\w\/.-])(errorpage|error|shortlink|redirect|linkspage|nav|footer|home|form)\.[a-z0-9_]+(\.[a-z0-9_]+)?/', $visible, $found);

    if (isset($found[0])) // The page shows something that looks like a key name.
    {
        $foundKeyName = $found[0]; // Keep it, so the failure message can show it.
    }
    else // Nothing of that shape shows.
    {
        $foundKeyName = null; // Nothing found, which is what the check below wants.
    }

    // No such text may show.
    assert_same(null, $foundKeyName, $label . ' shows a translation key name');
}

/**
 * Fail unless this is the 500 or 503 web page, with nothing from the request
 * that failed.
 */
function g2mlFailTest_assertPage(array $response, int $status, string $label): void
{
    assert_same($status, $response['status'], $label);
    assert_contains('<!DOCTYPE html>', $response['body'], $label);
    assert_contains('<h1>', $response['body'], $label);
    assert_contains('noindex', $response['body'], $label);
    assert_contains('prefers-color-scheme: dark', $response['body'], $label);
    assert_contains('Try again', $response['body'], $label);
    assert_contains('no-store', $response['headers'], $label);
    assert_same(1, substr_count($response['body'], '<!DOCTYPE'), $label);
    assert_true(strpos($response['body'], 'HALF-BUILT-292') === false, $label . ' kept half-built output');
    g2mlFailTest_assertNoKeyNames($response['body'], $label);
    g2mlDebugTest_assertNothingLeaked($response, $label);
}

/**
 * The broken pages these tests put into the temporary copy.
 *
 * @return array<string, string>
 */
function g2mlFailTest_brokenPages(): array
{
    $half = "<?php\necho '<div>HALF-BUILT-292</div>';\nob_start();\necho 'HALF-BUILT-292 inner';\n";

    return array(
        'zz292throw'    => $half . "throw new RuntimeException('SECRET-DETAIL-319');\n",
        'zz292fatal'    => $half . "g2ml_no_such_function_SECRET319();\n",
        'zz292memory'   => $half . "ini_set('memory_limit', '48M');\n\$fill = array();\nwhile (true) { \$fill[] = str_repeat('x', 1048576); }\n",
        'zz292smallmem' => $half . "ini_set('memory_limit', '32M');\n\$fill = array();\nwhile (true) { \$fill[] = str_repeat('y', 2000) . count(\$fill); }\n",
        'zz292compile'  => $half . "function g2ml_zz292() {}\nrequire __DIR__ . '/again.inc';\n",
        'zz292redirect' => $half . "header('Location: https://example.com/');\nheader('Content-Disposition: attachment');\nthrow new RuntimeException('x');\n",
        'zz292gone'     => $half . "throw new mysqli_sql_exception('SECRET-DETAIL-319', 2006);\n",
    );
}

// Test: failure pages (#292): a broken page on the main site gives the branded 500, with nothing half-built
test('failure pages (#292): a broken page on the main site gives the branded 500, with nothing half-built', function (): void
{
    foreach (g2mlFailTest_brokenPages() as $name => $code)
    {
        $files = array(
            'Go2My.Link/public_html/pages/' . $name . '/index.php' => $code,
            'Go2My.Link/public_html/pages/' . $name . '/again.inc' => "<?php\nfunction g2ml_zz292() {}\n",
        );

        // Put the broken page and the file it needs in place, then check it.
        g2mlFailTest_withFiles($files, function () use ($name): void
        {
            $expected = 500;

            // The page that loses the database gives a 503; every other broken page gives a 500.
            if ($name === 'zz292gone')
            {
                $expected = 503;
            }

            // Check the page on each host.
            foreach (array('go2my.link', 'localhost') as $host)
            {
                $response = g2mlFailTest_request('main', $host, '/index.php?route=' . $name);
                g2mlFailTest_assertPage($response, $expected, $name . ' on ' . $host);
                assert_true(stripos($response['headers'], "\nLocation:") === false, $name . ' kept a redirect');
                assert_true(stripos($response['headers'], 'Content-Disposition') === false, $name . ' kept a download header');

                // A 503 must tell the visitor when to try again.
                if ($expected === 503)
                {
                    assert_contains('Retry-After: 120', $response['headers']);
                }
            }
        });
    }
});

// Test: failure pages (#292): a fault in the footer, after the page body, still gives only the 500 page
test('failure pages (#292): a fault in the footer, after the page body, still gives only the 500 page', function (): void
{
    $footer = g2mlFailTest_inserted('_includes/footer.php', '<?php', "echo 'HALF-BUILT-292';\ng2ml_no_such_function_SECRET319();");

    // Break the footer file and check the main page still gives only the 500 page.
    g2mlFailTest_withFiles(array('_includes/footer.php' => $footer), function (): void
    {
        g2mlFailTest_assertPage(g2mlFailTest_request('main', 'go2my.link', '/index.php?route=about'), 500, 'footer');
    });
});

// Test: failure pages (#292): the saved light or dark choice is used, and nothing else from the cookie
test('failure pages (#292): the saved light or dark choice is used, and nothing else from the cookie', function (): void
{
    g2mlFailTest_withFiles(array('Go2My.Link/public_html/pages/zz292throw/index.php' => g2mlFailTest_brokenPages()['zz292throw']), function (): void
    {
        $dark = g2mlFailTest_request('main', 'go2my.link', '/index.php?route=zz292throw', array('Cookie: g2ml_theme=dark'));
        assert_contains('<html lang="en-GB" dir="ltr" data-bs-theme="dark">', $dark['body']);

        // Send an odd theme cookie; the page must still carry its normal language and direction.
        $odd = g2mlFailTest_request('main', 'go2my.link', '/index.php?route=zz292throw', array('Cookie: g2ml_theme="><script>'));
        assert_contains('<html lang="en-GB" dir="ltr">', $odd['body']);
    });
});

// Test: failure pages (#292): the dashboard, short links and LinksPage give the 500 page too
test('failure pages (#292): the dashboard, short links and LinksPage give the 500 page too', function () use ($db): void
{
    $sessionID = g2mlDebugTest_signIn($db, 'User', 'User');

    // Break the dashboard page and check the 500 page.
    g2mlFailTest_withFiles(array('Go2My.Link/_admin/public_html/pages/zz292fatal/index.php' => g2mlFailTest_brokenPages()['zz292fatal']), function () use ($sessionID): void
    {
        $response = g2mlFailTest_request('admin', 'admin.go2my.link', '/index.php?route=zz292fatal', array(), null, $sessionID);
        g2mlFailTest_assertPage($response, 500, 'dashboard');
    });

    // The line that breaks a file part way through its work.
    $break = "echo 'HALF-BUILT-292';\ng2ml_no_such_function_SECRET319();";

    // Break the short-link resolver.
    $files = array('G2My.Link/_functions/redirect_resolver.php' => g2mlFailTest_inserted('G2My.Link/_functions/redirect_resolver.php', '<?php', $break));

    // Check the short-link site gives the 500 page.
    g2mlFailTest_withFiles($files, function (): void
    {
        $response = g2mlFailTest_request('short', 'g2my.link', '/index.php?code=abc292');
        g2mlFailTest_assertPage($response, 500, 'short links');
        assert_contains('href="https://go2my.link/"', $response['body']);
    });

    // Break the LinksPage resolver.
    $files = array('Lnks.page/_functions/linkspage_resolver.php' => g2mlFailTest_inserted('Lnks.page/_functions/linkspage_resolver.php', '<?php', $break));

    // Check the LinksPage site gives the 500 page.
    g2mlFailTest_withFiles($files, function (): void
    {
        $response = g2mlFailTest_request('links', 'lnks.page', '/index.php?slug=abc292');
        g2mlFailTest_assertPage($response, 500, 'LinksPage');
        assert_contains('href="https://go2my.link/"', $response['body']);
    });
});

// Test: failure pages (#292): the API answers a fault with its own JSON or XML
test('failure pages (#292): the API answers a fault with its own JSON or XML', function (): void
{
    $bootstrap = "require_once G2ML_ROOT . DIRECTORY_SEPARATOR . '_includes' . DIRECTORY_SEPARATOR . 'page_init.php';";
    $break     = "echo 'HALF-BUILT-292';\ng2ml_no_such_function_SECRET319();";
    $path      = 'Go2My.Link/public_html/api/v1/index.php';

    // Break the API start-up and check it answers in its own format.
    g2mlFailTest_withFiles(array($path => g2mlFailTest_inserted($path, $bootstrap, $break)), function (): void
    {
        $response = g2mlFailTest_request('main', 'localhost', '/api/v1/index.php?_apiroute=ping');
        assert_same(500, $response['status']);
        assert_contains('application/json', $response['headers']);
        $answer = json_decode($response['body'], true); // Decoded.
        assert_true(isset($answer['meta']['requestId']), 'The fault reply carries a request id (#437)'); // In the body.
        assert_contains('X-Request-Id: ' . $answer['meta']['requestId'], $response['headers']); // And the header.
        unset($answer['meta']); // Checked above.
        assert_same(
            array('status' => 'error', 'error' => array('code' => 500, 'message' => 'An unexpected error occurred.', 'field' => null, 'error_code' => 'internal_error')),
            $answer // What this step gave.
        );

        // Ask for the XML format and check it answers in XML.
        $xml = g2mlFailTest_request('main', 'localhost', '/api/v1/index.php?_apiroute=ping&format=xml');
        assert_same(500, $xml['status']);
        assert_contains('application/xml', $xml['headers']);
        assert_contains('<code>500</code>', $xml['body']);
        assert_true(strpos($xml['body'], 'HALF-BUILT') === false);
    });

    // Break the create endpoint by loading a missing function.
    $path = 'Go2My.Link/public_html/api/create/index.php';
    $load = "require_once \$componentFunctionsDir . DIRECTORY_SEPARATOR . 'shorturl_create.php';";

    g2mlFailTest_withFiles(array($path => g2mlFailTest_inserted($path, $load, $break)), function (): void
    {
        $ajax = g2mlFailTest_request('main', 'localhost', '/api/create/index.php', array('X-Requested-With: XMLHttpRequest'));
        assert_same(500, $ajax['status']);
        // The home page shows this to the visitor, so it is the translated text.
        assert_same(
            array('success' => false, 'error' => 'We could not finish this request. If you were saving something, check whether it was saved before you try again.'),
            json_decode($ajax['body'], true)
        );

        // The home page form without JavaScript wants a page.
        $form = g2mlFailTest_request('main', 'localhost', '/api/create/index.php', array('Accept: text/html,application/xml;q=0.9'));
        g2mlFailTest_assertPage($form, 500, 'api/create form');
    });
});

// Test: database down (#292): the main site and the dashboard answer 503 with Retry-After and plain words
test('database down (#292): the main site and the dashboard answer 503 with Retry-After and plain words', function () use ($db): void
{
    $sessionID = g2mlDebugTest_signIn($db, 'User', 'User');

    // With no database, check the main site and the dashboard.
    g2mlFailTest_withoutDatabase(function () use ($sessionID): void
    {
        $pages = array(
            array('main', 'go2my.link', '/index.php'),
            array('main', 'go2my.link', '/index.php?route=about'),
            array('main', 'go2my.link', '/index.php?route=login'),
            array('main', 'go2my.link', '/index.php?route=no-such-page'),
            array('main', 'go2my.link', '/index.php?route=errors/500'),
            array('admin', 'admin.go2my.link', '/index.php'),
            array('admin', 'admin.go2my.link', '/index.php?route=links'),
            array('admin', 'admin.go2my.link', '/analytics-export.php?type=totals'),
            array('links', 'lnks.page', '/index.php'),
            array('links', 'lnks.page', '/index.php?slug=abc292'),
            array('links', 'lnks.page', '/index.php?http_error=404'),
        );

        // Check each page.
        foreach ($pages as $page)
        {
            $response = g2mlFailTest_request($page[0], $page[1], $page[2], array(), null, $sessionID);
            $label    = $page[0] . ' ' . $page[2];

            // Each page must answer 503 with a wait time and plain words.
            g2mlFailTest_assertPage($response, 503, $label);
            assert_contains('Retry-After: 120', $response['headers'], $label);
            assert_contains('Service temporarily unavailable', $response['body'], $label);
        }
    });

    // The timed-jobs address answers a scheduler, so in plain text.
    g2mlFailTest_withoutDatabase(function (): void
    {
        $cron = g2mlFailTest_request('admin', 'admin.go2my.link', '/cron.php');
        assert_same(503, $cron['status']);
        assert_contains('Retry-After: 120', $cron['headers']);
        assert_contains('text/plain', $cron['headers']);
        assert_same('Service Unavailable', $cron['body']);
    });

    // Nobody was signed out because the database could not be asked.
    $stored = (string) file_get_contents(g2mlDebugTest_site()['sessions'] . '/sess_' . $sessionID);
    assert_contains('user_uid|', $stored);
});

// Test: database down (#292): the API answers 503 with a JSON body and Retry-After
test('database down (#292): the API answers 503 with a JSON body and Retry-After', function (): void
{
    g2mlFailTest_withoutDatabase(function (): void
    {
        $v1 = g2mlFailTest_request('main', 'localhost', '/api/v1/index.php?_apiroute=urls', array('X-API-Key: g2ml_nothing'));
        assert_same(503, $v1['status']);
        assert_contains('Retry-After: 120', $v1['headers']);
        assert_contains('application/json', $v1['headers']);
        assert_same(503, json_decode($v1['body'], true)['error']['code']);

        // The API's create endpoint must answer 503 as JSON with a wait time.
        $ajax = g2mlFailTest_request('main', 'go2my.link', '/api/create/index.php', array('X-Requested-With: XMLHttpRequest', 'Content-Type: application/x-www-form-urlencoded'), 'longURL=x');
        assert_same(503, $ajax['status']);
        assert_contains('Retry-After: 120', $ajax['headers']);
        assert_same(false, json_decode($ajax['body'], true)['success']);
        assert_same('We cannot reach part of our system just now. Please try again in a few minutes.', json_decode($ajax['body'], true)['error']);

        // The consent endpoint must answer 503 on both sites.
        foreach (array(array('main', 'go2my.link'), array('admin', 'admin.go2my.link')) as $site)
        {
            $consent = g2mlFailTest_request($site[0], $site[1], '/api/consent/index.php', array('Content-Type: application/json'), '{}');
            assert_same(503, $consent['status'], $site[0]);
            assert_same(false, json_decode($consent['body'], true)['success'], $site[0]);
        }
    });
});

// Test: database down (#292): the short-link site keeps its own 503, and its helpers still answer
test('database down (#292): the short-link site keeps its own 503, and its helpers still answer', function (): void
{
    g2mlFailTest_withoutDatabase(function (): void
    {
        $link = g2mlFailTest_request('short', 'g2my.link', '/index.php?code=abc292');
        assert_same(503, $link['status']);
        assert_contains('Retry-After: 120', $link['headers']);
        assert_contains('We cannot look up this link just now', $link['body']);
        g2mlFailTest_assertNoKeyNames($link['body'], 'short link');

        // The short-link site must still show its own error pages.
        foreach (array('403', '404', '500') as $code)
        {
            $document = g2mlFailTest_request('short', 'g2my.link', '/index.php?http_error=' . $code);
            assert_same((int) $code, $document['status']);
            g2mlFailTest_assertNoKeyNames($document['body'], 'short link ' . $code);
        }

        // The robots file and the offline pages must still answer.
        assert_same(200, g2mlFailTest_request('short', 'g2my.link', '/robots.php')['status']);
        assert_same(200, g2mlFailTest_request('main', 'go2my.link', '/offline.php')['status']);
        assert_same(200, g2mlFailTest_request('admin', 'admin.go2my.link', '/offline.php')['status']);
    });
});

/**
 * Every name the code reads from the query string or a form, found by reading
 * the files, so that a new field is covered without editing this test.
 *
 * @return array<int, string>
 */
function g2mlFailTest_inputNames(string $superglobal): array
{
    $names = array();
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/web', FilesystemIterator::SKIP_DOTS));

    // Look at each PHP file.
    foreach ($files as $file)
    {
        if (substr($file->getPathname(), -4) !== '.php')
        {
            continue;
        }

        // Find every name the code reads from this request array.
        preg_match_all('/\$_' . $superglobal . "\['([A-Za-z0-9_-]+)'\]/", (string) file_get_contents($file->getPathname()), $found);

        // Remember each name.
        foreach ($found[1] as $name)
        {
            $names[$name] = true;
        }
    }

    return array_keys($names);
}

/**
 * Every page address below a pages/ folder.
 *
 * @return array<int, string>
 */
function g2mlFailTest_routes(string $pagesFolder): array
{
    $routes = array('');
    $files  = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($pagesFolder, FilesystemIterator::SKIP_DOTS));

    // Look at each page file.
    foreach ($files as $file)
    {
        $path = substr($file->getPathname(), strlen($pagesFolder) + 1);

        // errors/ pages set their own error status; zz pages are broken on purpose.
        if (substr($path, -4) !== '.php' || strpos($path, 'errors/') === 0 || strpos($path, 'zz') === 0)
        {
            continue;
        }

        // Turn the file path into the route name.
        $routes[] = (string) preg_replace('#(/index)?\.php$#', '', $path);
    }

    // Put the routes in order.
    sort($routes);

    return $routes;
}

// Test: list values (#292): a list in any query or form field never causes a 500, on any site
test('list values (#292): a list in any query or form field never causes a 500, on any site', function () use ($db): void
{
    $web       = dirname(__DIR__, 2) . '/web';
    $user      = g2mlDebugTest_signIn($db, 'User', 'User');
    $admin     = g2mlDebugTest_signIn($db, 'GlobalAdmin', 'GlobalAdmin');
    $failures  = array();
    $queryList = array();
    $formList  = array();

    foreach (g2mlFailTest_inputNames('GET') as $name)
    {
        // route decides which page is asked for, so it is tested on its own.
        if ($name !== 'route')
        {
            $queryList[] = $name . '%5B%5D=x';
        }
    }

    // Make a list-shaped form field for each form name.
    foreach (g2mlFailTest_inputNames('POST') as $name)
    {
        $formList[] = $name . '%5Ba%5D%5Bb%5D=x';
    }

    // Join the lists into a query and a form, with the form content type.
    $query = implode('&', $queryList);
    $form  = implode('&', $formList);
    $type  = array('Content-Type: application/x-www-form-urlencoded');

    // The check that notes any answer that is a 500 or shows a fatal error.
    $check = function (string $label, array $response) use (&$failures): void
    {
        if ($response['status'] === 500 || strpos($response['body'], 'Fatal error') !== false)
        {
            $failures[] = $label;
        }
    };

    // Start with no targets.
    $targets = array();

    // Add each main site page, signed out and as a user.
    foreach (g2mlFailTest_routes($web . '/Go2My.Link/public_html/pages') as $route)
    {
        $targets[] = array('main', 'go2my.link', '/index.php?route=' . $route, '');
        $targets[] = array('main', 'go2my.link', '/index.php?route=' . $route, $user);
    }

    // Add each dashboard page as an administrator.
    foreach (g2mlFailTest_routes($web . '/Go2My.Link/_admin/public_html/pages') as $route)
    {
        $targets[] = array('admin', 'admin.go2my.link', '/index.php?route=' . $route, $admin);
    }

    // Add the API and consent endpoints and the offline page.
    $targets[] = array('main', 'go2my.link', '/api/create/index.php?z=1', '');
    $targets[] = array('main', 'go2my.link', '/api/consent/index.php?z=1', '');
    $targets[] = array('main', 'localhost', '/api/v1/index.php?z=1', '');
    $targets[] = array('main', 'go2my.link', '/offline.php?z=1', '');
    $targets[] = array('admin', 'admin.go2my.link', '/analytics-export.php?z=1', $user);
    $targets[] = array('admin', 'admin.go2my.link', '/cron.php?z=1', '');
    $targets[] = array('admin', 'admin.go2my.link', '/api/consent/index.php?z=1', '');
    $targets[] = array('short', 'g2my.link', '/index.php?z=1', '');
    $targets[] = array('short', 'g2my.link', '/robots.php?z=1', '');
    $targets[] = array('short', 'g2my.link', '/favicon.php?z=1', '');
    $targets[] = array('links', 'lnks.page', '/index.php?z=1', '');

    // Check every target.
    foreach ($targets as $target)
    {
        $label = $target[0] . ' ' . $target[2];

        // Send the lists as a query and as a form, and check each answer.
        $check('GET ' . $label, g2mlFailTest_request($target[0], $target[1], $target[2] . '&' . $query, array(), null, $target[3]));
        $check('POST ' . $label, g2mlFailTest_request($target[0], $target[1], $target[2], $type, $form, $target[3]));
    }

    // The route itself, and cookies, sent as lists.
    $cookie = array('Cookie: g2ml_theme[]=x; g2ml_locale[]=x; g2ml_agegate[]=x; g2ml_consent[]=x; ' . g2ml_sessionCookieName(g2ml_environmentForHost('go2my.link')) . '[]=x');

    // Send the lists in the route, code, slug and cookie names to each site.
    foreach (array(array('main', 'go2my.link'), array('admin', 'admin.go2my.link'), array('short', 'g2my.link'), array('links', 'lnks.page')) as $site)
    {
        $check('route list ' . $site[0], g2mlFailTest_request($site[0], $site[1], '/index.php?route%5B%5D=x&code%5B%5D=x&slug%5B%5D=x'));
        $check('cookie lists ' . $site[0], g2mlFailTest_request($site[0], $site[1], '/index.php', $cookie));
    }

    // No request may have answered 500.
    assert_same(array(), $failures, 'These requests answered 500: ' . implode('; ', $failures));
});
