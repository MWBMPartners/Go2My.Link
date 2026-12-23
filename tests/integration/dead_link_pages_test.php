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
 * 🧪 Integration tests — links that do not open show a page (#290, D-006)
 * ============================================================================
 *
 * Makes real web requests to g2my.link's and lnks.page's own entry points and
 * reads the status, headers and page that come back.
 *
 * How: the web folder is copied to a temporary folder, a credentials file
 * pointing at the test database is written there, and PHP's built-in web
 * server is started on it. A second server is given a database port nothing
 * listens on, to see what visitors get when the database is down.
 *
 * WHAT THESE TESTS CANNOT DO
 *
 * The built-in server does not read .htaccess, so the Apache rules that turn
 * g2my.link/CODE into index.php?code=CODE are not exercised. The requests use
 * the ?code= form those rules produce. No browser draws the pages.
 *
 * Helper names start g2ml_dlp_ so they cannot clash with other test files.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.0.0 (#290)
 * ============================================================================
 */

declare(strict_types=1);

// $db and the connection settings come from tests/run_integration.php, which
// includes this file at its top level.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

// Keep the database settings, the temporary folders, the web server processes and the servers for the whole run.
$GLOBALS['g2ml_dlp'] = [
    'settings' => [
        'socket'   => (string) $socket,
        'host'     => $host,
        'port'     => $port,
        'database' => $database,
        'user'     => $user,
        'password' => $password,
    ],
    'folders'   => [],
    'processes' => [],
    'servers'   => [],
];

/**
 * Run a prepared statement that returns no rows.
 *
 * @param  mysqli $db
 * @param  string $sql
 * @param  array  $params  All bound as strings (NULL stays NULL).
 * @return void
 */
function g2ml_dlp_run(mysqli $db, string $sql, array $params = []): void
{
    $statement = mysqli_prepare($db, $sql);

    // Stop with the database's message when the statement could not be prepared.
    if ($statement === false)
    {
        throw new RuntimeException('Prepare failed: ' . mysqli_error($db) . ' — SQL: ' . $sql);
    }

    // Bind the values as text when there are any.
    if (count($params) > 0)
    {
        mysqli_stmt_bind_param($statement, str_repeat('s', count($params)), ...$params);
    }

    // Stop with the database's message when the statement failed.
    if (mysqli_stmt_execute($statement) === false)
    {
        throw new RuntimeException('Execute failed: ' . mysqli_stmt_error($statement) . ' — SQL: ' . $sql);
    }

    // Close the statement.
    mysqli_stmt_close($statement);
}

/**
 * The default organisation's fallback address as stored now.
 *
 * @param  mysqli $db
 * @return string|null
 */
function g2ml_dlp_default_fallback(mysqli $db): ?string
{
    $result = mysqli_query($db, "SELECT `orgFallbackURL` FROM `tblOrganisations` WHERE `orgHandle` = '[default]'");
    $row    = mysqli_fetch_assoc($result);
    mysqli_free_result($result);

    return $row['orgFallbackURL'];
}

/**
 * Run migration 048 against the test database.
 *
 * @param  mysqli $db
 * @param  string $database
 * @return void
 */
function g2ml_dlp_migrate(mysqli $db, string $database): void
{
    $path = dirname(__DIR__, 2) . '/web/_sql/migrations/048_default_org_dead_link_page.sql';

    // Stop when the migration file is missing.
    if (!is_file($path))
    {
        throw new RuntimeException('Migration 048 is missing');
    }

    // Point the migration at the test database.
    $sql = str_replace('USE `mwtools_Go2MyLink`;', 'USE `' . $database . '`;', (string) file_get_contents($path));

    // Run it, and stop with the database's message when it failed.
    if (mysqli_multi_query($db, $sql) === false)
    {
        throw new RuntimeException('Migration 048 failed: ' . mysqli_error($db));
    }

    // Go through the rest of the results, stopping on the first that failed.
    while (mysqli_more_results($db))
    {
        if (mysqli_next_result($db) === false)
        {
            throw new RuntimeException('Migration 048 failed: ' . mysqli_error($db));
        }
    }
}

/**
 * Create the organisations, domains, links and page the tests use. The default
 * organisation is put in the state an older install is in, then migrated.
 *
 * @param  mysqli $db
 * @return void
 */
function g2ml_dlp_seed(mysqli $db): void
{
    g2ml_dlp_clean($db);

    // Remember what the shared default organisation held, so that
    // g2ml_dlp_clean() can put it back for the test files that follow.
    $GLOBALS['g2ml_dlp']['defaultFallback'] = [g2ml_dlp_default_fallback($db)];

    // Make sure the free tier exists.
    g2ml_dlp_run($db, "INSERT INTO `tblSubscriptionTiers` (`tierID`, `tierName`) VALUES ('free', 'Free') ON DUPLICATE KEY UPDATE `tierID` = `tierID`");

    // Make sure the default organisation and the two test organisations exist.
    g2ml_dlp_run(
        $db,
        "INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `orgFallbackURL`, `tierID`, `isActive`) VALUES "
        . "('[default]', 'Default Test Org', 'https://go2my.link', 'free', 1), "
        . "('dlporg', 'Dead link org with fallback', 'https://example.com/dlp-fallback', 'free', 1), "
        . "('dlpnofb', 'Dead link org without fallback', NULL, 'free', 1) "
        . "ON DUPLICATE KEY UPDATE `orgFallbackURL` = VALUES(`orgFallbackURL`), `isActive` = 1"
    );

    // Make sure the short domains the tests use exist.
    g2ml_dlp_run(
        $db,
        "INSERT INTO `tblOrgShortDomains` (`orgHandle`, `shortDomain`, `isDefault`, `isActive`, `verificationStatus`) VALUES "
        . "('[default]', 'g2my.link', 1, 1, 'verified'), "
        . "('dlporg', 'dlp-own.test', 1, 1, 'verified'), "
        . "('dlpnofb', 'dlp-unverified.test', 1, 1, 'pending') "
        . "ON DUPLICATE KEY UPDATE `isActive` = 1, `verificationStatus` = VALUES(`verificationStatus`)"
    );

    // code, owner, destination, active, start, end, alias
    $links = [
        ['dlpok',      '[default]', 'https://example.com/dlp-ok',     '1', null, null, null],
        ['dlpoff',     '[default]', 'https://example.com/dlp-off',    '0', null, null, null],
        ['dlpold',     '[default]', 'https://example.com/dlp-old',    '1', null, '2001-01-01 00:00:00', null],
        ['dlpsoon',    '[default]', 'https://example.com/dlp-soon',   '1', '2099-01-01 00:00:00', null, null],
        ['dlpempty',   '[default]', '',                               '1', null, null, null],
        ['dlphop1',    '[default]', '',                               '1', null, null, 'dlphop2'],
        ['dlphop2',    '[default]', '',                               '1', null, null, 'dlphop3'],
        ['dlphop3',    '[default]', '',                               '1', null, null, 'dlphop4'],
        ['dlphop4',    '[default]', 'https://example.com/dlp-hops',   '1', null, null, null],
        ['dlporgoff',  'dlporg',    'https://example.com/dlp-orgoff', '0', null, null, null],
        ['dlpnofboff', 'dlpnofb',   'https://example.com/dlp-nofb',   '0', null, null, null],
    ];

    // Add each test short link.
    foreach ($links as $link)
    {
        g2ml_dlp_run(
            $db,
            'INSERT INTO `tblShortURLs` (`shortCode`, `sharedShortCode`, `orgHandle`, `destinationURL`, `destinationType`, `isActive`, `startDate`, `endDate`, `redirectAlias`) '
            . "VALUES (?, ?, ?, ?, 'url', ?, ?, ?, ?)",
            [$link[0], $link[0], $link[1], $link[2], $link[3], $link[4], $link[5], $link[6]]
        );
    }

    // Add a published page for the LinksPage test.
    g2ml_dlp_run($db, "INSERT INTO `tblLinksPages` (`slug`, `pageTitle`, `isPublished`, `isActive`) VALUES ('dlp-page', 'Dead link test page', 1, 1)");

    // Run the migration so the database is in the state it leaves it.
    g2ml_dlp_migrate($db, $GLOBALS['g2ml_dlp']['settings']['database']);
}

/**
 * Remove the rows g2ml_dlp_seed() added, and put the default organisation's
 * fallback address back as it was. The shared default organisation and
 * g2my.link rows stay, as other test files use them. Every test calls this
 * from "finally", so a failing test cannot leave its changes behind.
 *
 * @param  mysqli $db
 * @return void
 */
function g2ml_dlp_clean(mysqli $db): void
{
    // Held inside an array, because the address itself may be NULL.
    if (isset($GLOBALS['g2ml_dlp']['defaultFallback']))
    {
        g2ml_dlp_run(
            $db,
            "UPDATE `tblOrganisations` SET `orgFallbackURL` = ? WHERE `orgHandle` = '[default]'",
            $GLOBALS['g2ml_dlp']['defaultFallback']
        );
        unset($GLOBALS['g2ml_dlp']['defaultFallback']);
    }

    // Remove everything the tests added.
    g2ml_dlp_run($db, "DELETE FROM `tblShortURLs` WHERE `shortCode` LIKE 'dlp%'");
    g2ml_dlp_run($db, "DELETE FROM `tblLinksPages` WHERE `slug` = 'dlp-page'");
    g2ml_dlp_run($db, "DELETE FROM `tblOrgShortDomains` WHERE `shortDomain` LIKE 'dlp-%'");
    g2ml_dlp_run($db, "DELETE FROM `tblOrganisations` WHERE `orgHandle` IN ('dlporg', 'dlpnofb')");
}

/**
 * Copy a folder and everything in it.
 *
 * @param  string $from
 * @param  string $to
 * @return void
 */
function g2ml_dlp_copy(string $from, string $to): void
{
    if (!is_dir($to) && !mkdir($to, 0700, true))
    {
        throw new RuntimeException('Cannot create ' . $to);
    }

    // Copy each entry of the folder.
    foreach (new FilesystemIterator($from, FilesystemIterator::SKIP_DOTS) as $entry)
    {
        $target = $to . '/' . $entry->getFilename();

        // Copy a folder with everything inside it.
        if ($entry->isDir())
        {
            g2ml_dlp_copy($entry->getPathname(), $target);
        }
        else
        {
            copy($entry->getPathname(), $target);
        }
    }
}

/**
 * Start (once) a web server for one site, and return its address.
 *
 * @param  string $component     'G2My.Link' or 'Lnks.page'.
 * @param  bool   $databaseDown  True: the credentials point where nothing listens.
 * @return string                host:port
 */
function g2ml_dlp_server(string $component, bool $databaseDown = false): string
{
    $name = $component . '|' . var_export($databaseDown, true);

    // Reuse a server already started for this component.
    if (isset($GLOBALS['g2ml_dlp']['servers'][$name]))
    {
        return $GLOBALS['g2ml_dlp']['servers'][$name];
    }

    // Make a temporary folder and note where the web files come from.
    $settings = $GLOBALS['g2ml_dlp']['settings'];
    $root     = sys_get_temp_dir() . '/g2ml-dlp-' . bin2hex(random_bytes(6));
    $web      = dirname(__DIR__, 2) . '/web';

    // Remember the folder so it is removed at the end.
    $GLOBALS['g2ml_dlp']['folders'][] = $root;

    // Copy the shared and component folders into it.
    foreach (['_functions', '_includes', 'G2My.Link/_functions', 'G2My.Link/public_html', 'Lnks.page/_functions', 'Lnks.page/public_html'] as $folder)
    {
        g2ml_dlp_copy($web . '/' . $folder, $root . '/web/' . $folder);
    }

    // Work out the database host and port, defaulting to the test ones.
    $dbHost  = $settings['host'];
    $dbPort  = $settings['port'];
    $options = [];

    // Use the local socket when the tests use one.
    if ($settings['socket'] !== '')
    {
        $dbHost  = 'localhost';
        $options = ['-d', 'mysqli.default_socket=' . $settings['socket']];
    }

    // When the database is to be down, point at a port where nothing listens.
    if ($databaseDown)
    {
        $dbHost = '127.0.0.1';
        $dbPort = 1;
    }

    // The database settings for the copy.
    $constants = [
        'DB_HOST'                  => $dbHost,
        'DB_PORT'                  => $dbPort,
        'DB_USER'                  => $settings['user'],
        'DB_PASS'                  => $settings['password'],
        'DB_NAME'                  => $settings['database'],
        'DB_CHARSET'               => 'utf8mb4',
        'ENCRYPTION_SALT'          => str_repeat('a1b2c3d4', 8),
        'ENCRYPTION_KEY_SECONDARY' => str_repeat('9f8e7d6c', 8),
    ];

    // Start the credentials file.
    $credentials = "<?php\n";

    // Write each setting as a define.
    foreach ($constants as $constant => $value)
    {
        $credentials .= 'define(' . var_export($constant, true) . ', ' . var_export($value, true) . ");\n";
    }

    // Write the credentials into the component's own folder.
    mkdir($root . '/web/' . $component . '/.auth', 0700, true);
    file_put_contents($root . '/web/' . $component . '/.auth/auth_creds.php', $credentials);

    // Ask the system for a free port, then hand it to the web server.
    $probe   = stream_socket_server('tcp://127.0.0.1:0');
    $address = (string) stream_socket_get_name($probe, false);
    fclose($probe);

    // Build the command to start PHP's built-in web server on the copy.
    $command = array_merge(
        [PHP_BINARY],
        $options,
        ['-S', $address, '-t', $root . '/web/' . $component . '/public_html']
    );
    $pipes   = [];
    $process = proc_open($command, [1 => ['file', $root . '/server.log', 'a'], 2 => ['file', $root . '/server.log', 'a']], $pipes);

    // Stop with an error when the server could not be started.
    if (!is_resource($process))
    {
        throw new RuntimeException('Could not start the web server.');
    }

    // Remember the process so it is stopped at the end.
    $GLOBALS['g2ml_dlp']['processes'][] = $process;

    // Wait up to ten seconds for the server to answer.
    for ($attempt = 0; $attempt < 100; $attempt++)
    {
        $connection = @fsockopen('tcp://' . $address);

        // When it answers, remember its address.
        if ($connection !== false)
        {
            fclose($connection);
            $GLOBALS['g2ml_dlp']['servers'][$name] = $address;

            // Give the address.
            return $address;
        }

        // Wait a tenth of a second before trying again.
        usleep(100000);
    }

    // Stop with the server's log when it never started.
    throw new RuntimeException('The web server did not start: ' . file_get_contents($root . '/server.log'));
}

/**
 * GET one address without following redirects.
 *
 * @param  string $server    From g2ml_dlp_server().
 * @param  string $hostName  The Host header.
 * @param  string $path      Path and query.
 * @return array{status: int, headers: array<string, string>, body: string}
 */
function g2ml_dlp_get(string $server, string $hostName, string $path): array
{
    $context = stream_context_create([
        'http' => [
            'header'          => 'Host: ' . $hostName . "\r\n",
            'follow_location' => 0,
            'ignore_errors'   => true,
            'timeout'         => 30,
        ],
    ]);

    // Fetch the page.
    $body = file_get_contents('http://' . $server . $path, false, $context);

    // Stop with an error when the request failed.
    if ($body === false)
    {
        throw new RuntimeException('The request failed: ' . $path);
    }

    // Read the status and headers of the answer.
    $lines   = http_get_last_response_headers();
    $status  = 0;
    $headers = [];

    // Go through the response lines.
    foreach ($lines as $line)
    {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $matches) === 1)
        {
            $status = (int) $matches[1];
        }
        elseif (str_contains($line, ':'))
        {
            [$headerName, $headerValue] = explode(':', $line, 2);
            $headers[strtolower($headerName)] = trim($headerValue);
        }
    }

    return ['status' => $status, 'headers' => $headers, 'body' => $body];
}

/**
 * Check one answer is an explanation page and not a redirect.
 *
 * @param  array  $answer  From g2ml_dlp_get().
 * @param  int    $status  The expected HTTP status.
 * @param  string $title   The expected heading.
 * @return void
 */
function g2ml_dlp_assert_page(array $answer, int $status, string $title): void
{
    assert_same($status, $answer['status'], $title . ': status');
    assert_false(isset($answer['headers']['location']), $title . ': must not redirect');
    assert_contains('<h1 class="h3 mb-3">' . $title . '</h1>', $answer['body'], $title . ': heading');
    assert_contains('href="https://go2my.link"', $answer['body'], $title . ': homepage link');
    assert_contains('Go to the ', $answer['body'], $title . ': homepage link words');
    assert_contains('<meta name="robots" content="noindex, nofollow">', $answer['body'], $title . ': noindex');
    assert_false(str_contains($answer['body'], 'http-equiv="refresh"'), $title . ': no timed move');
    assert_false(str_contains($answer['body'], 'window.location'), $title . ': no scripted move');
    assert_same(0, preg_match('/>\s*(shortlink|error)\.[a-z0-9_]+/', $answer['body']), $title . ': a key name is showing');
    assert_same(0, preg_match('/(Warning|Notice|Deprecated|Fatal error)<\/b>:/', $answer['body']), $title . ': PHP message on the page');
}

// Stop the web servers and remove the temporary folders when the tests end.
register_shutdown_function(function (): void
{
    foreach ($GLOBALS['g2ml_dlp']['processes'] as $process)
    {
        proc_terminate($process);
        proc_close($process);
    }

    // Remove each temporary folder.
    foreach ($GLOBALS['g2ml_dlp']['folders'] as $folder)
    {
        if (!is_dir($folder))
        {
            continue;
        }

        // Walk the folder, deepest entries first.
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        // Remove each entry.
        foreach ($entries as $entry)
        {
            if ($entry->isDir())
            {
                rmdir($entry->getPathname());
            }
            else
            {
                unlink($entry->getPathname());
            }
        }

        // Remove the folder itself.
        rmdir($folder);
    }
});

// Test: #290: migration 048 clears the seeded address, keeps a chosen one, and is safe to repeat
test('#290: migration 048 clears the seeded address, keeps a chosen one, and is safe to repeat', function () use ($db, $database): void
{
    $set    = "UPDATE `tblOrganisations` SET `orgFallbackURL` = ? WHERE `orgHandle` = '[default]'";

    // Seed the old state, then run the migration.
    try
    {
        g2ml_dlp_seed($db);

        // A seeded address must be cleared, whether or not it ends with a slash.
        foreach (['https://go2my.link', 'https://go2my.link/'] as $seeded)
        {
            g2ml_dlp_run($db, $set, [$seeded]);
            g2ml_dlp_migrate($db, $database);
            assert_same(null, g2ml_dlp_default_fallback($db), 'Cleared: ' . $seeded);
            g2ml_dlp_migrate($db, $database);
            assert_same(null, g2ml_dlp_default_fallback($db), 'Still clear after a second run');
        }

        // An address the organisation chose must be kept.
        foreach (['https://example.com/chosen', 'https://go2my.link/help'] as $chosen)
        {
            g2ml_dlp_run($db, $set, [$chosen]);
            g2ml_dlp_migrate($db, $database);
            assert_same($chosen, g2ml_dlp_default_fallback($db), 'An owner\'s choice is kept');
        }

        // Another organisation's own address must be untouched.
        $result = mysqli_query($db, "SELECT `orgFallbackURL` FROM `tblOrganisations` WHERE `orgHandle` = 'dlporg'");
        assert_same('https://example.com/dlp-fallback', mysqli_fetch_assoc($result)['orgFallbackURL'], 'Other organisations are untouched');
        mysqli_free_result($result);
    }
    finally
    {
        g2ml_dlp_clean($db);
    }
});

// Test: #290: each kind of link that does not open shows its own page with the right status
test('#290: each kind of link that does not open shows its own page with the right status', function () use ($db): void
{
    try
    {
        g2ml_dlp_seed($db);

        // Start the server for the short-link site.
        $server = g2ml_dlp_server('G2My.Link');

        // Each kind of link that does not open, with its status and heading.
        $cases = [
            'dlpnosuchcode' => [404, 'Link Not Found'],
            'dlpoff'        => [410, 'Link Switched Off'],
            'dlpold'        => [410, 'Link Expired'],
            'dlpsoon'       => [404, 'Link Not Yet Active'],
            'dlpempty'      => [404, 'Link Not Configured'],
            'dlphop1'       => [404, 'Link Cannot Be Followed'],
            'dlpnofboff'    => [410, 'Link Switched Off'],
        ];

        // Each case must show its own page.
        foreach ($cases as $code => $expected)
        {
            $answer = g2ml_dlp_get($server, 'g2my.link', '/?code=' . $code);

            g2ml_dlp_assert_page($answer, $expected[0], $expected[1]);
            if (isset($answer['headers']['cache-control'])) // The answer carries the cache-control header.
            {
                $cacheControlHeader = $answer['headers']['cache-control']; // Use its value.
            }
            else // The answer has no such header.
            {
                $cacheControlHeader = ''; // Use an empty value, which the check below rejects.
            }

            // The answer must not be cached.
            assert_contains('no-store', $cacheControlHeader, $code . ': the answer must not be cached');
        }

        // A domain that is not set up and a bad error code must show their own pages.
        g2ml_dlp_assert_page(g2ml_dlp_get($server, 'dlp-unverified.test', '/?code=dlpok'), 404, 'Domain Not Configured');
        g2ml_dlp_assert_page(g2ml_dlp_get($server, 'g2my.link', '/?http_error=404'), 404, 'Link Not Found');
    }
    finally
    {
        g2ml_dlp_clean($db);
    }
});

// Test: #290: an organisation that set its own fallback address still sends visitors there
test('#290: an organisation that set its own fallback address still sends visitors there', function () use ($db): void
{
    try
    {
        g2ml_dlp_seed($db);

        // Start the server for the short-link site.
        $server = g2ml_dlp_server('G2My.Link');

        // Visit an organisation's switched-off link and its missing code.
        foreach ([['g2my.link', 'dlporgoff'], ['dlp-own.test', 'dlpnosuchcode']] as $case)
        {
            $answer = g2ml_dlp_get($server, $case[0], '/?code=' . $case[1]);

            assert_same(302, $answer['status'], $case[1] . ' on ' . $case[0]);
            if (isset($answer['headers']['location'])) // The answer carries the location header.
            {
                $locationHeader = $answer['headers']['location']; // Use its value.
            }
            else // The answer has no such header.
            {
                $locationHeader = ''; // Use an empty value, which the check below rejects.
            }

            // The answer must send the visitor to the organisation's own address.
            assert_same('https://example.com/dlp-fallback', $locationHeader, 'The organisation\'s own address');
        }
    }
    finally
    {
        g2ml_dlp_clean($db);
    }
});

// Test: #290: a slash on the end of a code or a LinksPage name makes no difference
test('#290: a slash on the end of a code or a LinksPage name makes no difference', function () use ($db): void
{
    try
    {
        g2ml_dlp_seed($db);

        // Start the server for the short-link site.
        $server = g2ml_dlp_server('G2My.Link');

        // A slash or two on the end of a code must make no difference.
        foreach (['dlpok', 'dlpok/', 'dlpok//'] as $code)
        {
            $answer = g2ml_dlp_get($server, 'g2my.link', '/?code=' . $code);

            assert_same(302, $answer['status'], $code);
            if (isset($answer['headers']['location'])) // The answer carries the location header.
            {
                $locationHeader = $answer['headers']['location']; // Use its value.
            }
            else // The answer has no such header.
            {
                $locationHeader = ''; // Use an empty value, which the check below rejects.
            }

            // The visitor must go to the link's destination.
            assert_same('https://example.com/dlp-ok', $locationHeader, $code);
        }

        // Start the server for the LinksPage site.
        $pages = g2ml_dlp_server('Lnks.page');

        // A slash on the end of a page name must make no difference.
        foreach (['dlp-page', 'dlp-page/'] as $slug)
        {
            $answer = g2ml_dlp_get($pages, 'lnks.page', '/?slug=' . $slug);

            // The page must open with its title.
            assert_same(200, $answer['status'], $slug);
            assert_contains('Dead link test page', $answer['body'], $slug);
        }

        // A page that does not exist must still be missing.
        assert_same(404, g2ml_dlp_get($pages, 'lnks.page', '/?slug=dlp-none/')['status'], 'A missing page is still missing');
    }
    finally
    {
        g2ml_dlp_clean($db);
    }
});

// Test: #290: the page shows the translated words from the database
test('#290: the page shows the translated words from the database', function () use ($db): void
{
    try
    {
        g2ml_dlp_seed($db);

        // Start the server and read the stored words.
        $server = g2ml_dlp_server('G2My.Link');
        $select = "SELECT `translationValue` FROM `tblTranslations` WHERE `localeCode` = 'en-GB' AND `translationKey` = 'shortlink.expired_title'";
        $update = "UPDATE `tblTranslations` SET `translationValue` = ? WHERE `localeCode` = 'en-GB' AND `translationKey` = 'shortlink.expired_title'";

        // Read the stored words.
        $result = mysqli_query($db, $select);
        $row    = mysqli_fetch_assoc($result);
        mysqli_free_result($result);

        // The words must be there.
        assert_true($row !== null, 'Seed 081 has been imported');

        // Change the words in the database, load the page, then put them back.
        g2ml_dlp_run($db, $update, ['Words from the database']);
        $answer = g2ml_dlp_get($server, 'g2my.link', '/?code=dlpold');
        g2ml_dlp_run($db, $update, [$row['translationValue']]);

        // The page must show the words from the database.
        g2ml_dlp_assert_page($answer, 410, 'Words from the database');
    }
    finally
    {
        g2ml_dlp_clean($db);
    }
});

// Test: #290: the two fallback settings are described as they now behave
test('#290: the two fallback settings are described as they now behave', function () use ($db): void
{
    $expected = [
        'redirect.fallback_url'   => 'Where a visit to a short domain with no code goes',
        'redirect.fallback_delay' => 'Seconds counted down on the destination safety check page',
    ];

    // Read the description of each setting.
    foreach ($expected as $setting => $start)
    {
        $result = mysqli_query($db, "SELECT `settingDescription` FROM `tblSettings` WHERE `settingID` = '" . $setting . "'");
        $rows   = mysqli_fetch_all($result, MYSQLI_ASSOC);
        mysqli_free_result($result);

        // Each setting must exist.
        assert_true(count($rows) > 0, $setting . ' exists');

        // Each description must start with the new wording.
        foreach ($rows as $row)
        {
            assert_true(str_starts_with((string) $row['settingDescription'], $start), $setting . ': ' . $row['settingDescription']);
        }
    }
});

test('#337: seed 104 moves the old default of 5 seconds to 30 and keeps a chosen number', function () use ($db): void
{
    // Seed 104, run against whichever database the tests use.
    $database = (string) mysqli_fetch_row(mysqli_query($db, 'SELECT DATABASE()'))[0];
    $seed     = str_replace('USE `mwtools_Go2MyLink`;', 'USE `' . $database . '`;', (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/seeds/104_checking_page_countdown.sql'));
    $where    = " WHERE `settingID` = 'redirect.fallback_delay' AND `settingScope` = 'System'";

    // Run the seed and check it gave no error.
    $apply = function () use ($db, $seed): void
    {
        mysqli_multi_query($db, $seed);

        // Read each result of the seed.
        do
        {
            $result = mysqli_store_result($db);

            // Free each result.
            if ($result !== false)
            {
                mysqli_free_result($result);
            }
        }
        while (mysqli_more_results($db) && mysqli_next_result($db));

        // The seed must have given no error.
        assert_same(0, mysqli_errno($db), mysqli_error($db));
    };

    // Read the setting's value and default.
    $read = function () use ($db, $where): array
    {
        return mysqli_fetch_row(mysqli_query($db, 'SELECT `settingValue`, `settingDefault` FROM `tblSettings`' . $where));
    };

    try
    {
        // Each case: value before, default before, value expected after.
        foreach ([['5', '5', '30'], ['12', '5', '12'], ['5', '30', '5']] as $case)
        {
            mysqli_query($db, "UPDATE `tblSettings` SET `settingValue` = '" . $case[0] . "', `settingDefault` = '" . $case[1] . "'" . $where);
            $apply();
            assert_same([$case[2], '30'], $read(), 'From value ' . $case[0] . ', default ' . $case[1]);
            $apply();
            assert_same([$case[2], '30'], $read(), 'A second run changes nothing');
        }
    }
    finally
    {
        mysqli_query($db, "UPDATE `tblSettings` SET `settingValue` = '30', `settingDefault` = '30'" . $where);
    }
});

// Test: #290: with the database down, g2my.link answers 503 with Retry-After, in words
test('#290: with the database down, g2my.link answers 503 with Retry-After, in words', function (): void
{
    $server = g2ml_dlp_server('G2My.Link', true);
    $answer = g2ml_dlp_get($server, 'g2my.link', '/?code=dlpok');

    g2ml_dlp_assert_page($answer, 503, 'Service Temporarily Unavailable');
    if (isset($answer['headers']['retry-after'])) // The answer carries the retry-after header.
    {
        $retryAfterHeader = $answer['headers']['retry-after']; // Use its value.
    }
    else // The answer has no such header.
    {
        $retryAfterHeader = ''; // Use an empty value, which the check below rejects.
    }

    // The answer must tell the visitor when to try again.
    assert_same('120', $retryAfterHeader, 'Retry-After says when to try again');
});

test('#363: every answer at a short address says no-store and noindex', function () use ($db): void
{
    try
    {
        g2ml_dlp_seed($db); // The invented links.
        $server = g2ml_dlp_server('G2My.Link'); // The redirect site.

        // path => status: a redirect, a missing code, a switched-off code, an
        // expired one, the organisation's fallback address, and the root address.
        $cases = ['/dlpok' => 302, '/dlpnone' => 404, '/dlpoff' => 410, '/dlpold' => 410, '/dlporgoff' => 302, '/' => 302];

        foreach ($cases as $path => $status) // Each one.
        {
            $host = 'g2my.link'; // The shared domain.

            if ($path === '/dlporgoff') // The organisation with a fallback address.
            {
                $host = 'dlp-own.test'; // Its own domain.
            }

            $answer = g2ml_dlp_get($server, $host, '/index.php?code=' . ltrim($path, '/')); // As .htaccess routes it.

            assert_same($status, $answer['status'], $path . ': status'); // What it is.
            assert_same('no-store, private', $answer['headers']['cache-control'], $path . ': never kept'); // #363.
            assert_same('noindex', $answer['headers']['x-robots-tag'], $path . ': never indexed'); // #363.
        }

        $down = g2ml_dlp_get(g2ml_dlp_server('G2My.Link', true), 'g2my.link', '/index.php?code=dlpok'); // No database.
        assert_same(503, $down['status'], 'database down: status'); // A fault.
        assert_same('no-store, private', $down['headers']['cache-control'], 'database down: never kept'); // #363.
        assert_same('noindex', $down['headers']['x-robots-tag'], 'database down: never indexed'); // #363.
    }
    finally
    {
        g2ml_dlp_clean($db); // Leave nothing.
    }
});
