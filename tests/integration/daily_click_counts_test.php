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
 * 🧪 Integration tests — daily click counts with no personal detail (#256)
 * ============================================================================
 *
 * Owner decision D-044 and #243 decisions 7 and 30. Proves, against the test
 * database:
 *
 *   - migration 050 is safe to run twice;
 *   - g2ml_analyticsCountUnloggedClick() adds 1 per call and never throws;
 *   - Global Privacy Control alone stops the detailed record (it used not to);
 *   - every counting function adds the daily numbers, and the plan's window
 *     still leaves older days out;
 *   - the purge keeps a day's click counts before it deletes the day's rows,
 *     and the age clean-up changes no count;
 *   - REAL REDIRECTS through g2my.link's own entry point, served by PHP's
 *     built-in web server from a temporary copy of the site (the method of
 *     dead_link_pages_test.php): with Do Not Track, with Global Privacy
 *     Control and with logging off, the visitor is still redirected, no
 *     detailed row is written and the day's count goes up; with none of them
 *     a detailed row is written and the day's count does not move.
 *
 * WHAT THESE TESTS CANNOT DO
 *   - Watch the IP address lookup during a real redirect: the built-in server
 *     sees the visitor as 127.0.0.1, which is never looked up anyway. That the
 *     lookup sits only inside the logging branch is a source check in
 *     tests/unit/daily_click_counts_test.php.
 *   - Apache's .htaccess rules are not used; the requests use ?code=.
 *   - The purge tests use rows 4,000 days old, so that rows other test files
 *     made are not touched.
 *
 * Helper names start g2mlDaily_ so they cannot clash with other files.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #256
 * ============================================================================
 */

declare(strict_types=1);

// Without the database handle from the test runner there is nothing to register.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

// Only define the host if no earlier test file already did.
if (!defined('DB_HOST'))
{
    define('DB_HOST', $host);
}

// Only define the port if no earlier test file already did.
if (!defined('DB_PORT'))
{
    define('DB_PORT', $port);
}

// Only define the user if no earlier test file already did.
if (!defined('DB_USER'))
{
    define('DB_USER', $user);
}

// Only define the password if no earlier test file already did.
if (!defined('DB_PASS'))
{
    define('DB_PASS', $password);
}

// Only define the database name if no earlier test file already did.
if (!defined('DB_NAME'))
{
    define('DB_NAME', $database);
}

// Only define the character set if no earlier test file already did.
if (!defined('DB_CHARSET'))
{
    define('DB_CHARSET', 'utf8mb4');
}

require_once dirname(__DIR__, 2) . '/web/_functions/security.php';
require_once dirname(__DIR__, 2) . '/web/_functions/db_connect.php';
require_once dirname(__DIR__, 2) . '/web/_functions/db_query.php';
require_once dirname(__DIR__, 2) . '/web/_functions/settings.php';
require_once dirname(__DIR__, 2) . '/web/_functions/dnt.php';
require_once dirname(__DIR__, 2) . '/web/_functions/activity_logger.php';
require_once dirname(__DIR__, 2) . '/web/_functions/analytics.php';
require_once dirname(__DIR__, 2) . '/web/_functions/data_rights.php';
require_once dirname(__DIR__, 2) . '/web/_functions/session.php';
require_once dirname(__DIR__, 2) . '/web/_functions/cron.php';

// Keep the connection details, the folders and servers to clean up, and the web server address, in one place.
$GLOBALS['g2mlDaily'] = [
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
    'server'    => null,
];

/**
 * Run a statement or stop the case.
 */
function g2mlDaily_run(string $sql, string $types = '', array $params = []): void
{
    $affected = dbUpdate($sql, $types, $params);

    // A statement that fails is a fault in the test setup, so stop with the statement.
    if ($affected === false || $affected < 0)
    {
        throw new RuntimeException('Setup statement failed: ' . $sql);
    }
}

/**
 * One number from a query.
 */
function g2mlDaily_number(string $sql, string $types = '', array $params = []): int
{
    $row = dbSelectOne($sql, $types, $params);

    // A query that fails is a fault in the test, so stop with the query.
    if (!is_array($row))
    {
        throw new RuntimeException('Query failed: ' . $sql);
    }

    return (int) array_values($row)[0];
}

/**
 * Make an organisation, a person and two links in it. Returns their names.
 *
 * @return array{org: string, user: int, otherUser: int, a: string, b: string, aUID: int, bUID: int}
 */
function g2mlDaily_fixture(): array
{
    $marker = 'dcc' . bin2hex(random_bytes(4));
    $org    = $marker;

    // Make the organisation that owns the test data.
    g2mlDaily_run(
        "INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `tierID`, `isActive`) VALUES (?, 'Daily counts test', 'free', 1)",
        's',
        [$org]
    );

    // Make two throwaway users, so one person's links can be told from another's.
    $users = [];

    // Add each user to the organisation, with made-up details.
    foreach (['u1', 'u2'] as $suffix)
    {
        $userUID = dbInsert(
            'INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `role`, `isActive`, `isSuspended`, `emailVerified`, `termsAcceptedAt`) '
            . "VALUES (?, ?, ?, 'x', 'User', 1, 0, 1, NOW())",
            'sss',
            [$org, $marker . $suffix, $marker . $suffix . '@daily256.test']
        );

        // Stop if a user could not be made.
        if ($userUID === false)
        {
            throw new RuntimeException('Could not make a user');
        }

        // Keep the new user's number.
        $users[] = (int) $userUID;
    }

    // Make one link for each user.
    $links = [];

    // Each link belongs to one of the users.
    foreach (['a' => $users[0], 'b' => $users[1]] as $letter => $owner)
    {
        $code   = $marker . $letter;
        $urlUID = dbInsert(
            'INSERT INTO `tblShortURLs` (`orgHandle`, `shortCode`, `destinationURL`, `isActive`, `createdByUserUID`) '
            . "VALUES (?, ?, 'https://example.com/daily256', 1, ?)",
            'ssi',
            [$org, $code, $owner]
        );

        // Stop if a link could not be made.
        if ($urlUID === false)
        {
            throw new RuntimeException('Could not make a link');
        }

        // Remember the link's code and number by letter.
        $links[$letter] = ['code' => $code, 'uid' => (int) $urlUID];
    }

    return [
        'org'       => $org,
        'user'      => $users[0],
        'otherUser' => $users[1],
        'a'         => $links['a']['code'],
        'b'         => $links['b']['code'],
        'aUID'      => $links['a']['uid'],
        'bUID'      => $links['b']['uid'],
    ];
}

/**
 * Remove everything a fixture made.
 */
function g2mlDaily_clean(array $fixture): void
{
    dbUpdate('DELETE FROM `tblActivityLog` WHERE `orgHandle` = ?', 's', [$fixture['org']]);
    dbUpdate('DELETE FROM `tblDailyClickCounts` WHERE `orgHandle` = ?', 's', [$fixture['org']]);
    dbUpdate('DELETE FROM `tblShortURLs` WHERE `orgHandle` = ?', 's', [$fixture['org']]);
    dbUpdate('DELETE FROM `tblUsers` WHERE `orgHandle` = ?', 's', [$fixture['org']]);
    dbUpdate('DELETE FROM `tblOrganisations` WHERE `orgHandle` = ?', 's', [$fixture['org']]);
}

/**
 * Add detailed click rows for a link, $daysAgo days ago (at the same time of
 * day as now, or at 12:00 UTC for an old day).
 */
function g2mlDaily_logClicks(string $org, string $code, int $count, int $daysAgo, string $action = 'redirect', string $status = 'success'): void
{
    for ($index = 0; $index < $count; $index++)
    {
        g2mlDaily_run(
            'INSERT INTO `tblActivityLog` (`logAction`, `logStatus`, `statusCode`, `orgHandle`, `shortCode`, `ipAddress`, `isBot`, `createdAt`) '
            . "VALUES (?, ?, 302, ?, ?, '192.0.2.56', 0, ?)",
            'sssss',
            [$action, $status, $org, $code, g2mlDaily_moment($daysAgo)]
        );
    }
}

/**
 * A moment $daysAgo days ago: now for 0, otherwise 12:00 UTC on that day.
 */
function g2mlDaily_moment(int $daysAgo): string
{
    if ($daysAgo === 0)
    {
        return gmdate('Y-m-d H:i:s');
    }

    return gmdate('Y-m-d 12:00:00', time() - ($daysAgo * 86400));
}

/**
 * Set a day's numbers for a link directly.
 */
function g2mlDaily_setDay(string $org, string $code, int $daysAgo, int $unlogged, int $purged = 0): void
{
    g2mlDaily_run(
        'INSERT INTO `tblDailyClickCounts` (`orgHandle`, `shortCode`, `statDate`, `unloggedClicks`, `purgedClicks`) VALUES (?, ?, ?, ?, ?) '
        . 'ON DUPLICATE KEY UPDATE `unloggedClicks` = ?, `purgedClicks` = ?',
        'sssiiii',
        [$org, $code, gmdate('Y-m-d', time() - ($daysAgo * 86400)), $unlogged, $purged, $unlogged, $purged]
    );
}

/**
 * Switch activity logging on ('1') or off ('0'). The setting is seeded once,
 * at the Default level, as a yes/no value.
 */
function g2mlDaily_loggingSwitch(string $value): void
{
    g2mlDaily_run(
        "UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingID` = 'analytics.log_activity' AND `settingScope` = 'Default'",
        's',
        [$value]
    );

    // A setting at System level would override the Default one this test changes, so stop if there is one.
    if (g2mlDaily_number("SELECT COUNT(*) FROM `tblSettings` WHERE `settingID` = 'analytics.log_activity' AND `settingScope` = 'System'") !== 0)
    {
        throw new RuntimeException('A System-level analytics.log_activity row would override this test\'s switch');
    }
}

/**
 * Run migration 050 against the test database.
 */
function g2mlDaily_migrate(mysqli $db, string $database): void
{
    $sql = str_replace(
        'USE `mwtools_Go2MyLink`;',
        'USE `' . $database . '`;',
        (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/migrations/050_daily_click_counts.sql')
    );

    // Run every statement of the migration file.
    if (mysqli_multi_query($db, $sql) === false)
    {
        throw new RuntimeException('Migration 050 failed: ' . mysqli_error($db));
    }

    // Read every result so any later error is noticed.
    while (mysqli_more_results($db))
    {
        if (mysqli_next_result($db) === false)
        {
            throw new RuntimeException('Migration 050 failed: ' . mysqli_error($db));
        }
    }
}

// ----------------------------------------------------------------------------
// The web server for the real redirects (see dead_link_pages_test.php).
// ----------------------------------------------------------------------------

/**
 * Copy a folder and everything in it.
 */
function g2mlDaily_copy(string $from, string $to): void
{
    if (!is_dir($to) && !mkdir($to, 0700, true))
    {
        throw new RuntimeException('Cannot create ' . $to);
    }

    // Visit each file and folder inside the source folder.
    foreach (new FilesystemIterator($from, FilesystemIterator::SKIP_DOTS) as $entry)
    {
        $target = $to . '/' . $entry->getFilename();

        // Copy folders by calling this function again, and files directly.
        if ($entry->isDir())
        {
            g2mlDaily_copy($entry->getPathname(), $target);
        }
        else
        {
            copy($entry->getPathname(), $target);
        }
    }
}

/**
 * Start (once) a web server for g2my.link and return its address.
 */
function g2mlDaily_server(): string
{
    if ($GLOBALS['g2mlDaily']['server'] !== null)
    {
        return $GLOBALS['g2mlDaily']['server'];
    }

    // The saved settings, a fresh temporary folder and the site's own source folder.
    $settings = $GLOBALS['g2mlDaily']['settings'];
    $root     = sys_get_temp_dir() . '/g2ml-daily-' . bin2hex(random_bytes(6));
    $web      = dirname(__DIR__, 2) . '/web';

    // Remember the folder so it is deleted when the tests end.
    $GLOBALS['g2mlDaily']['folders'][] = $root;

    // Copy each needed folder of the site.
    foreach (['_functions', '_includes', 'G2My.Link/_functions', 'G2My.Link/public_html'] as $folder)
    {
        g2mlDaily_copy($web . '/' . $folder, $root . '/web/' . $folder);
    }

    // Use the real database host, or the socket when one is given.
    $dbHost  = $settings['host'];
    $options = [];

    // A socket is used through the local host name with the socket path given to PHP.
    if ($settings['socket'] !== '')
    {
        $dbHost  = 'localhost';
        $options = ['-d', 'mysqli.default_socket=' . $settings['socket']];
    }

    // The made-up database settings and keys the copied site will read.
    $constants = [
        'DB_HOST'                  => $dbHost,
        'DB_PORT'                  => $settings['port'],
        'DB_USER'                  => $settings['user'],
        'DB_PASS'                  => $settings['password'],
        'DB_NAME'                  => $settings['database'],
        'DB_CHARSET'               => 'utf8mb4',
        'ENCRYPTION_SALT'          => str_repeat('a1b2c3d4', 8),
        'ENCRYPTION_KEY_SECONDARY' => str_repeat('9f8e7d6c', 8),
    ];

    // Write them into the copied site's own credentials file.
    $credentials = "<?php\n";

    // One define line for each setting.
    foreach ($constants as $constant => $value)
    {
        $credentials .= 'define(' . var_export($constant, true) . ', ' . var_export($value, true) . ");\n";
    }

    // Make the folder for the credentials file and write it.
    mkdir($root . '/web/G2My.Link/.auth', 0700, true);
    file_put_contents($root . '/web/G2My.Link/.auth/auth_creds.php', $credentials);

    // Find a free port by asking the system for one, then let it go.
    $probe   = stream_socket_server('tcp://127.0.0.1:0');
    $address = (string) stream_socket_get_name($probe, false);
    fclose($probe);

    // Start PHP's own web server on that address, writing its messages to a log in the temporary folder.
    $command = array_merge([PHP_BINARY], $options, ['-S', $address, '-t', $root . '/web/G2My.Link/public_html']);
    $pipes   = [];
    $process = proc_open($command, [1 => ['file', $root . '/server.log', 'a'], 2 => ['file', $root . '/server.log', 'a']], $pipes);

    // Stop if the server could not be started.
    if (!is_resource($process))
    {
        throw new RuntimeException('Could not start the web server.');
    }

    // Remember the server process so it can be stopped at the end.
    $GLOBALS['g2mlDaily']['processes'][] = $process;

    // Wait up to ten seconds for the server to accept connections.
    for ($attempt = 0; $attempt < 100; $attempt++)
    {
        $connection = @fsockopen('tcp://' . $address);

        // Once it answers, remember the address and return it.
        if ($connection !== false)
        {
            fclose($connection);
            $GLOBALS['g2mlDaily']['server'] = $address;

            // Give back the address of the working server.
            return $address;
        }

        // Wait a tenth of a second before trying again.
        usleep(100000);
    }

    // If it never answered, stop and show the server's log.
    throw new RuntimeException('The web server did not start: ' . file_get_contents($root . '/server.log'));
}

/**
 * Follow a short link once, without following the redirect.
 *
 * @param  string        $code
 * @param  array<string> $extraHeaders  For example ['DNT: 1'].
 * @return array{status: int, location: string}
 */
function g2mlDaily_follow(string $code, array $extraHeaders): array
{
    $headerLines = array_merge(['Host: g2my.link', 'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) Firefox/140.0'], $extraHeaders);

    // Ask for the page without following the redirect, so the redirect itself can be seen.
    $context = stream_context_create([
        'http' => [
            'header'          => implode("\r\n", $headerLines) . "\r\n",
            'follow_location' => 0,
            'ignore_errors'   => true,
            'timeout'         => 30,
        ],
    ]);

    // Request the short link from the test server.
    $body = file_get_contents('http://' . g2mlDaily_server() . '/index.php?code=' . rawurlencode($code), false, $context);

    // A failed request is a fault in the test, so stop.
    if ($body === false)
    {
        throw new RuntimeException('The request failed for ' . $code);
    }

    // Read the status and the destination from the response headers.
    $status   = 0;
    $location = '';

    // Look at each header line the server sent.
    foreach (http_get_last_response_headers() as $line)
    {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $matches) === 1)
        {
            $status = (int) $matches[1];
        }
        elseif (stripos($line, 'Location:') === 0)
        {
            $location = trim(substr($line, 9));
        }
    }

    return ['status' => $status, 'location' => $location];
}

// When the tests end, stop the web servers and delete the temporary folders.
register_shutdown_function(function (): void
{
    foreach ($GLOBALS['g2mlDaily']['processes'] as $process)
    {
        proc_terminate($process);
        proc_close($process);
    }

    // Look at each temporary folder made.
    foreach ($GLOBALS['g2mlDaily']['folders'] as $folder)
    {
        if (!is_dir($folder))
        {
            continue;
        }

        // List everything inside the folder, deepest items first.
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        // Remove each file and folder found.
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

        // Finally remove the folder itself.
        rmdir($folder);
    }
});

// ----------------------------------------------------------------------------
// The cases.
// ----------------------------------------------------------------------------

// Check migration 050 can run twice and leaves the table as the schema made it.
test('daily counts (#256): migration 050 runs twice without error and leaves the table as the schema made it', function () use ($db, $database): void
{
    g2mlDaily_migrate($db, $database);
    g2mlDaily_migrate($db, $database);

    // Read the table's column names in order.
    $columns = dbSelect(
        'SELECT `COLUMN_NAME` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = ? AND `TABLE_NAME` = ? ORDER BY `ORDINAL_POSITION`',
        'ss',
        [$database, 'tblDailyClickCounts']
    );

    // The table must have exactly the columns the schema describes.
    assert_same(['orgHandle', 'shortCode', 'statDate', 'unloggedClicks', 'purgedClicks', 'updatedAt'], array_column((array) $columns, 'COLUMN_NAME'));
});

// Check each click with no record adds 1 to today's row and bad values are refused without an error.
test('daily counts (#256): each unlogged click adds 1 to today\'s row; a bad value is refused without throwing', function (): void
{
    $fixture = g2mlDaily_fixture();

    // Always remove the test data, even when a check fails.
    try
    {
        assert_true(g2ml_analyticsCountUnloggedClick($fixture['org'], $fixture['a']));
        assert_true(g2ml_analyticsCountUnloggedClick($fixture['org'], $fixture['a']));
        assert_true(g2ml_analyticsCountUnloggedClick($fixture['org'], $fixture['b']));

        // Check today's row holds the right numbers for each link.
        assert_same(2, g2mlDaily_number('SELECT `unloggedClicks` FROM `tblDailyClickCounts` WHERE `orgHandle` = ? AND `shortCode` = ? AND `statDate` = UTC_DATE()', 'ss', [$fixture['org'], $fixture['a']]));
        assert_same(1, g2mlDaily_number('SELECT `unloggedClicks` FROM `tblDailyClickCounts` WHERE `orgHandle` = ? AND `shortCode` = ? AND `statDate` = UTC_DATE()', 'ss', [$fixture['org'], $fixture['b']]));
        assert_same(0, g2mlDaily_number('SELECT `purgedClicks` FROM `tblDailyClickCounts` WHERE `orgHandle` = ? AND `shortCode` = ?', 'ss', [$fixture['org'], $fixture['a']]));

        // Missing, empty and too long values must be refused, and leave no extra row.
        assert_false(g2ml_analyticsCountUnloggedClick(null, $fixture['a']), 'No organisation');
        assert_false(g2ml_analyticsCountUnloggedClick($fixture['org'], ''), 'No code');
        assert_false(g2ml_analyticsCountUnloggedClick($fixture['org'], str_repeat('x', 300)), 'A code longer than the column is refused, not thrown');
        assert_same(2, g2mlDaily_number('SELECT COUNT(*) FROM `tblDailyClickCounts` WHERE `orgHandle` = ?', 's', [$fixture['org']]), 'No row for the refused calls');
    }
    finally
    {
        g2mlDaily_clean($fixture);
    }
});

// Check Global Privacy Control, Do Not Track and logging off each stop the detailed record.
test('daily counts (#256): Global Privacy Control, Do Not Track and logging off each stop the detailed record', function (): void
{
    $saved = $_SERVER;

    // Always put the request headers and settings back, even when a check fails.
    try
    {
        unset($_SERVER['HTTP_DNT'], $_SERVER['HTTP_SEC_GPC']);
        loadSettingsCache();
        assert_true(g2ml_redirectShouldLog(), 'No signal, logging on (the seeded defaults)');

        // Global Privacy Control alone must stop the detailed record.
        $_SERVER['HTTP_SEC_GPC'] = '1';
        assert_false(g2ml_redirectShouldLog(), 'Global Privacy Control alone');

        // Do Not Track alone must also stop it.
        unset($_SERVER['HTTP_SEC_GPC']);
        $_SERVER['HTTP_DNT'] = '1';
        assert_false(g2ml_redirectShouldLog(), 'Do Not Track');

        // Switching logging off in the settings must stop it too.
        unset($_SERVER['HTTP_DNT']);
        g2mlDaily_loggingSwitch('0');
        loadSettingsCache();
        assert_false(g2ml_redirectShouldLog(), 'Logging switched off');
    }
    finally
    {
        $_SERVER = $saved;
        g2mlDaily_loggingSwitch('1');
        loadSettingsCache();
    }
});

// Check totals, chart, ranking and link counts all add the daily numbers to the detailed rows.
test('daily counts (#256): totals, the chart, the ranking and the link counts all add the daily numbers', function (): void
{
    $fixture = g2mlDaily_fixture();

    try
    {
        // Link a: 3 detailed clicks today, 4 counted only today, and an old
        // day (40 days ago) with 1 detailed and 7 counted only.
        // Link b: 5 detailed clicks today and 1 counted only.
        g2mlDaily_logClicks($fixture['org'], $fixture['a'], 3, 0);
        g2mlDaily_logClicks($fixture['org'], $fixture['b'], 5, 0);
        g2mlDaily_logClicks($fixture['org'], $fixture['a'], 1, 40);
        g2mlDaily_logClicks($fixture['org'], $fixture['a'], 2, 0, 'redirect', 'not_found');
        g2mlDaily_setDay($fixture['org'], $fixture['a'], 0, 4);
        g2mlDaily_setDay($fixture['org'], $fixture['b'], 0, 1);
        g2mlDaily_setDay($fixture['org'], $fixture['a'], 40, 7);

        // Work out the start of the 30 day window, of a 60 day window, and the end.
        $windowStart = (string) g2ml_analyticsEarliestAllowed(30, time());
        $longAgo     = (string) g2ml_analyticsEarliestAllowed(60, time());
        $now         = gmdate('Y-m-d H:i:s', time() + 60);

        // The totals for the whole organisation in the window, counted-only clicks included.
        $totals = g2ml_analyticsTotals($fixture['org'], null, $windowStart, $now);
        assert_same(13, $totals['totalClicks'], 'Org total in the window: 3 + 5 detailed, 4 + 1 counted only');
        assert_same(5, $totals['totalOnlyClicks']);
        assert_same(8, $totals['humanClicks'], 'The human figure has only the detailed clicks');
        assert_same(1, $totals['uniqueIPs'], 'The visitor figure has only the detailed clicks');

        // The totals for one link, for the longer window, and for one person's links.
        assert_same(7, g2ml_analyticsTotals($fixture['org'], $fixture['a'], $windowStart, $now)['totalClicks'], 'One link');
        assert_same(15, g2ml_analyticsTotals($fixture['org'], $fixture['a'], $longAgo, $now)['totalClicks'], 'One link, the old day included');
        assert_same(7, g2ml_analyticsTotals($fixture['org'], null, $windowStart, $now, $fixture['user'])['totalClicks'], 'Narrowed to one person\'s links');

        // The chart must show today and the old day, and leave the old day out of the short window.
        $series = g2ml_analyticsClicksOverTime($fixture['org'], null, $longAgo, $now, 'day');
        $byDay  = array_column($series, 'clicks', 'bucket');
        assert_same(13, $byDay[gmdate('Y-m-d')], 'Today in the chart');
        assert_same(8, $byDay[gmdate('Y-m-d', time() - 40 * 86400)], 'The old day in the chart');
        assert_false(isset(array_column(g2ml_analyticsClicksOverTime($fixture['org'], null, $windowStart, $now, 'day'), 'clicks', 'bucket')[gmdate('Y-m-d', time() - 40 * 86400)]), 'The old day is outside the window');

        // The ranking must count the counted-only clicks as well.
        $top = g2ml_analyticsTopLinks($fixture['org'], $windowStart, $now, 10);
        assert_same([['shortCode' => $fixture['a'], 'clicks' => 7], ['shortCode' => $fixture['b'], 'clicks' => 6]], $top, 'Link a ranks first only with its counted-only clicks');

        // The counts for each link in the short and the long window.
        assert_same([$fixture['aUID'] => 7, $fixture['bUID'] => 6], g2ml_analyticsLinkClicksSince([$fixture['aUID'], $fixture['bUID']], $windowStart), 'Link counts in the window');
        assert_same([$fixture['aUID'] => 15, $fixture['bUID'] => 6], g2ml_analyticsLinkClicksSince([$fixture['aUID'], $fixture['bUID']], $longAgo), 'Link counts over 60 days');

        // The counts for each person's links.
        assert_same(7, g2ml_analyticsUserClicksSince($fixture['user'], $windowStart), 'One person\'s links in the window');
        assert_same(6, g2ml_analyticsUserClicksSince($fixture['otherUser'], $windowStart), 'The other person\'s links');
    }
    finally
    {
        g2mlDaily_clean($fixture);
    }
});

// Check the purge keeps a day's counts before it deletes the day's rows.
test('daily counts (#256): the purge keeps a day\'s click counts before deleting it, and the clean-up changes no count', function (): void
{
    $fixture = g2mlDaily_fixture();

    try
    {
        // 4,000 days ago: 3 clicks on a, 1 on b, 1 failed visit and 1 other
        // action, plus 2 earlier counted-only clicks on a that day.
        g2mlDaily_logClicks($fixture['org'], $fixture['a'], 3, 4000);
        g2mlDaily_logClicks($fixture['org'], $fixture['b'], 1, 4000);
        g2mlDaily_logClicks($fixture['org'], $fixture['a'], 1, 4000, 'redirect', 'expired');
        g2mlDaily_logClicks($fixture['org'], $fixture['a'], 1, 4000, 'create_link', 'success');
        g2mlDaily_logClicks($fixture['org'], $fixture['a'], 2, 0);
        g2mlDaily_setDay($fixture['org'], $fixture['a'], 4000, 2);

        // Read the link counts before anything is cleaned or purged.
        $since  = (string) g2ml_analyticsEarliestAllowed(4100, time());
        $uids   = [$fixture['aUID'], $fixture['bUID']];
        $before = g2ml_analyticsLinkClicksSince($uids, $since);
        assert_same([$fixture['aUID'] => 7, $fixture['bUID'] => 1], $before);

        // The age clean-up must reach the old rows but change no count.
        $anonymised = g2ml_retentionAnonymiseActivityLog(3999, 500, microtime(true) + 30);
        assert_true($anonymised['swept'] >= 6, 'The clean-up reached the old rows');
        assert_same($before, g2ml_analyticsLinkClicksSince($uids, $since), 'The clean-up changed no count');

        // The purge deletes the old rows but keeps today's.
        $report = g2ml_retentionPurgeActivityLog(3999, 500, microtime(true) + 30);
        assert_true($report['swept'] >= 6, 'The old day\'s rows were deleted');
        assert_same(0, g2mlDaily_number('SELECT COUNT(*) FROM `tblActivityLog` WHERE `orgHandle` = ? AND `createdAt` < DATE_SUB(UTC_DATE(), INTERVAL 3999 DAY)', 's', [$fixture['org']]));
        assert_same(2, g2mlDaily_number('SELECT COUNT(*) FROM `tblActivityLog` WHERE `orgHandle` = ?', 's', [$fixture['org']]), 'Today\'s rows are kept');

        // The deleted day's clicks must now be kept as counts.
        $oldDay = gmdate('Y-m-d', time() - 4000 * 86400);
        assert_same(3, g2mlDaily_number('SELECT `purgedClicks` FROM `tblDailyClickCounts` WHERE `orgHandle` = ? AND `shortCode` = ? AND `statDate` = ?', 'sss', [$fixture['org'], $fixture['a'], $oldDay]), 'Only real clicks are kept as counts');
        assert_same(2, g2mlDaily_number('SELECT `unloggedClicks` FROM `tblDailyClickCounts` WHERE `orgHandle` = ? AND `shortCode` = ? AND `statDate` = ?', 'sss', [$fixture['org'], $fixture['a'], $oldDay]), 'The counted-only clicks are untouched');
        assert_same($before, g2ml_analyticsLinkClicksSince($uids, $since), 'The purge changed no count');

        // Running the purge a second time must change nothing.
        $again = g2ml_retentionPurgeActivityLog(3999, 500, microtime(true) + 30);
        assert_same($before, g2ml_analyticsLinkClicksSince($uids, $since), 'Running the purge again changes nothing');
        assert_same(0, g2mlDaily_number('SELECT COUNT(*) FROM `tblActivityLog` WHERE `orgHandle` = ? AND `createdAt` < DATE_SUB(UTC_DATE(), INTERVAL 3999 DAY)', 's', [$fixture['org']]));
        assert_true(isset($again['swept']));
    }
    finally
    {
        g2mlDaily_clean($fixture);
    }
});

// Check the purge deletes nothing when it cannot keep the counts.
test('daily counts (#256): the purge deletes nothing when it cannot keep the counts', function (): void
{
    $fixture = g2mlDaily_fixture();

    // Always put the table's name back and remove the test data.
    try
    {
        g2mlDaily_logClicks($fixture['org'], $fixture['a'], 2, 4000);

        // Make the count impossible to keep: the table's name is changed for
        // the length of this case.
        g2mlDaily_run('RENAME TABLE `tblDailyClickCounts` TO `tblDailyClickCountsHidden256`');

        // Run the purge while the counts table cannot be found.
        try
        {
            g2ml_retentionPurgeActivityLog(3999, 500, microtime(true) + 30);
        }
        finally
        {
            g2mlDaily_run('RENAME TABLE `tblDailyClickCountsHidden256` TO `tblDailyClickCounts`');
        }

        // The detailed rows must all still be there.
        assert_same(2, g2mlDaily_number('SELECT COUNT(*) FROM `tblActivityLog` WHERE `orgHandle` = ?', 's', [$fixture['org']]), 'The rows are still there');
    }
    finally
    {
        g2mlDaily_clean($fixture);
    }
});

// Check a visitor's page load never runs the purge, even with the purge switched on.
test('daily counts (#256): a visitor\'s page load never runs the purge, even when the purge is on', function (): void
{
    $fixture = g2mlDaily_fixture();
    $saved   = [
        'retention.enforcement_enabled'     => getSetting('retention.enforcement_enabled', false),
        'retention.activity_log_purge_days' => getSetting('retention.activity_log_purge_days', 0),
        'retention.probabilistic_divisor'   => getSetting('retention.probabilistic_divisor', 500),
    ];

    // Always put the settings back and remove the test data.
    try
    {
        g2mlDaily_logClicks($fixture['org'], $fixture['a'], 2, 4000);

        // Switch the purge on, and make the page-load fallback certain to run.
        setSetting('retention.enforcement_enabled', true, 'System');
        setSetting('retention.activity_log_purge_days', 3999, 'System');
        setSetting('retention.probabilistic_divisor', 1, 'System');

        // The page-load fallback, made certain to run (1 in 1).
        g2ml_cronMaybeRunProbabilisticRetention('production', 'live');
        assert_same(2, g2mlDaily_number('SELECT COUNT(*) FROM `tblActivityLog` WHERE `orgHandle` = ?', 's', [$fixture['org']]), 'The page-load path deleted nothing');

        // Only the scheduled job may purge, so it reports that and still deletes nothing here.
        $report = g2ml_cronRunRetentionJob(30, 500, false);
        assert_same('scheduled_job_only', $report['purge']['skipped']);
        assert_same(2, g2mlDaily_number('SELECT COUNT(*) FROM `tblActivityLog` WHERE `orgHandle` = ?', 's', [$fixture['org']]));
    }
    finally
    {
        foreach ($saved as $settingID => $value)
        {
            setSetting($settingID, $value, 'System');
        }

        // Remove the test data.
        g2mlDaily_clean($fixture);
    }
});

// Check real redirects count by the day only when no tracking, GPC or logging off applies.
test('daily counts (#256): real redirects — no tracking, Global Privacy Control and logging off are counted by the day only', function (): void
{
    g2mlDaily_run("INSERT INTO `tblSubscriptionTiers` (`tierID`, `tierName`) VALUES ('free', 'Free') ON DUPLICATE KEY UPDATE `tierID` = `tierID`");
    g2mlDaily_run(
        "INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `tierID`, `isActive`) VALUES ('[default]', 'Default Test Org', 'free', 1) "
        . 'ON DUPLICATE KEY UPDATE `isActive` = 1'
    );
    g2mlDaily_run(
        "INSERT INTO `tblOrgShortDomains` (`orgHandle`, `shortDomain`, `isDefault`, `isActive`, `verificationStatus`) VALUES ('[default]', 'g2my.link', 1, 1, 'verified') "
        . "ON DUPLICATE KEY UPDATE `isActive` = 1, `verificationStatus` = 'verified'"
    );

    // Make a short link in the default organisation, with a made-up code.
    $code = 'dccweb' . bin2hex(random_bytes(3));

    // Insert the link.
    g2mlDaily_run(
        'INSERT INTO `tblShortURLs` (`shortCode`, `sharedShortCode`, `orgHandle`, `destinationURL`, `destinationType`, `isActive`) '
        . "VALUES (?, ?, '[default]', 'https://example.com/daily256', 'url', 1)",
        'ss',
        [$code, $code]
    );

    // A helper that counts the detailed rows for the link.
    $logged = function () use ($code): int
    {
        return g2mlDaily_number("SELECT COUNT(*) FROM `tblActivityLog` WHERE `shortCode` = ? AND `logAction` = 'redirect' AND `logStatus` = 'success'", 's', [$code]);
    };

    // A helper that adds up the day counts for the link.
    $daily = function () use ($code): int
    {
        return g2mlDaily_number("SELECT COALESCE(SUM(`unloggedClicks`), 0) FROM `tblDailyClickCounts` WHERE `orgHandle` = '[default]' AND `shortCode` = ?", 's', [$code]);
    };

    // A helper that reads the link's all-time counter.
    $counter = function () use ($code): int
    {
        return g2mlDaily_number("SELECT `clickCount` FROM `tblShortURLs` WHERE `orgHandle` = '[default]' AND `shortCode` = ?", 's', [$code]);
    };

    // Always remove the test data at the end.
    try
    {
        $cases = [
            ['label' => 'No signal',                 'headers' => [],               'loggingOff' => false, 'logged' => 1, 'daily' => 0],
            ['label' => 'Do Not Track',              'headers' => ['DNT: 1'],       'loggingOff' => false, 'logged' => 1, 'daily' => 1],
            ['label' => 'Global Privacy Control',    'headers' => ['Sec-GPC: 1'],   'loggingOff' => false, 'logged' => 1, 'daily' => 2],
            ['label' => 'Activity logging off',      'headers' => [],               'loggingOff' => true,  'logged' => 1, 'daily' => 3],
        ];

        // The all-time counter must go up by one on every visit.
        $expectedCounter = 0;

        // Visit the link once for each case.
        foreach ($cases as $case)
        {
            if ($case['loggingOff'])
            {
                g2mlDaily_loggingSwitch('0');
            }

            // Always switch logging back on, even if the visit fails.
            try
            {
                $answer = g2mlDaily_follow($code, $case['headers']);
            }
            finally
            {
                g2mlDaily_loggingSwitch('1');
            }

            // One more visit has been made.
            $expectedCounter = $expectedCounter + 1;

            // The visitor must still be redirected, the rows and counts must match the case, and the counter must go up.
            assert_same(302, $answer['status'], $case['label'] . ': still redirected');
            assert_same('https://example.com/daily256', $answer['location'], $case['label'] . ': to the destination');
            assert_same($case['logged'], $logged(), $case['label'] . ': detailed rows');
            assert_same($case['daily'], $daily(), $case['label'] . ': counted by the day');
            assert_same($expectedCounter, $counter(), $case['label'] . ': the all-time counter still goes up');
        }

        // Nothing about the visitor is in the day's row: it has no column for it.
        $row = dbSelectOne("SELECT * FROM `tblDailyClickCounts` WHERE `orgHandle` = '[default]' AND `shortCode` = ?", 's', [$code]);
        assert_same(['orgHandle', 'shortCode', 'statDate', 'unloggedClicks', 'purgedClicks', 'updatedAt'], array_keys((array) $row));

        // The 30 day count must include all four clicks.
        $window = g2ml_analyticsLinkClicksSince([g2mlDaily_number("SELECT `urlUID` FROM `tblShortURLs` WHERE `orgHandle` = '[default]' AND `shortCode` = ?", 's', [$code])], (string) g2ml_analyticsEarliestAllowed(30, time()));
        assert_same([4], array_values((array) $window), 'The 30-day count has all four clicks');
    }
    finally
    {
        dbUpdate('DELETE FROM `tblActivityLog` WHERE `shortCode` = ?', 's', [$code]);
        dbUpdate("DELETE FROM `tblDailyClickCounts` WHERE `orgHandle` = '[default]' AND `shortCode` = ?", 's', [$code]);
        dbUpdate("DELETE FROM `tblShortURLs` WHERE `orgHandle` = '[default]' AND `shortCode` = ?", 's', [$code]);
    }
});
