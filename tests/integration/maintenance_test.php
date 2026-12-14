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
 * Database tests — maintenance mode over a web server (#383 W5)
 * ============================================================================
 *
 * A temporary live copy of the three sites is served by PHP's built-in server,
 * one server per site, and asked real requests with maintenance switched by the
 * settings, by the private file, and left to run out. Invented data only.
 *
 * Helper names start g2ml_mi_.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (W5)
 * ============================================================================
 */

declare(strict_types=1);

// $db and the connection settings come from tests/run_integration.php.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

require_once dirname(__DIR__, 2) . '/web/_functions/maintenance.php'; // The switches.
require_once dirname(__DIR__) . '/setup_wizard_harness.php'; // Copying and removing folders.

$GLOBALS['g2ml_mi'] = array(
    'settings'  => array('socket' => (string) $socket, 'host' => $host, 'port' => $port, 'database' => $database, 'user' => $user, 'password' => $password),
    'root'      => '',
    'servers'   => array(),
    'processes' => array(),
);

/**
 * Make (once) the temporary live copy and give its web folder.
 *
 * @return string
 */
function g2ml_mi_root(): string
{
    if ($GLOBALS['g2ml_mi']['root'] !== '') // Made already.
    {
        return $GLOBALS['g2ml_mi']['root'];
    }

    $web  = dirname(__DIR__, 2) . '/web'; // The repository's.
    $root = sys_get_temp_dir() . '/g2ml-mi-' . bin2hex(random_bytes(6)) . '/web'; // The copy.

    foreach (array('_functions', '_includes', 'Go2My.Link/_functions', 'Go2My.Link/public_html', 'Go2My.Link/_admin', 'G2My.Link/_functions', 'G2My.Link/public_html', 'Lnks.page/_functions', 'Lnks.page/public_html') as $folder) // Each part.
    {
        g2ml_swh_copyFolder($web . '/' . $folder, $root . '/' . $folder);
    }

    $settings = $GLOBALS['g2ml_mi']['settings'];
    $dbHost   = $settings['host'];

    if ($settings['socket'] !== '') // A socket.
    {
        $dbHost = 'localhost';
    }

    $credentials = "<?php\n";

    foreach (array('DB_HOST' => $dbHost, 'DB_PORT' => $settings['port'], 'DB_USER' => $settings['user'], 'DB_PASS' => $settings['password'], 'DB_NAME' => $settings['database'], 'DB_CHARSET' => 'utf8mb4', 'ENCRYPTION_SALT' => str_repeat('a1b2c3d4', 8), 'ENCRYPTION_KEY_SECONDARY' => str_repeat('9f8e7d6c', 8)) as $name => $value) // Each constant.
    {
        $credentials .= 'if (!defined(' . var_export($name, true) . ')) { define(' . var_export($name, true) . ', ' . var_export($value, true) . "); }\n";
    }

    mkdir($root . '/_auth_keys', 0700);
    file_put_contents($root . '/_auth_keys/auth_creds.php', $credentials);

    foreach (array('Go2My.Link', 'G2My.Link', 'Lnks.page') as $component) // Each site's own file.
    {
        if (!is_dir($root . '/' . $component . '/.auth'))
        {
            mkdir($root . '/' . $component . '/.auth', 0700);
        }

        file_put_contents($root . '/' . $component . '/.auth/auth_creds.php', $credentials);
    }

    file_put_contents($root . '/.g2ml-channel', "live\n"); // The live copy.
    $GLOBALS['g2ml_mi']['root'] = $root;

    return $root;
}

/**
 * Start (once) a web server for one document root.
 *
 * @param  string $folder Under the copy, for example 'Go2My.Link/public_html'.
 * @return string host:port
 */
function g2ml_mi_server(string $folder): string
{
    if (isset($GLOBALS['g2ml_mi']['servers'][$folder]))
    {
        return $GLOBALS['g2ml_mi']['servers'][$folder];
    }

    $root    = g2ml_mi_root();
    $options = array();

    if ($GLOBALS['g2ml_mi']['settings']['socket'] !== '')
    {
        $options = array('-d', 'mysqli.default_socket=' . $GLOBALS['g2ml_mi']['settings']['socket']);
    }

    $probe   = stream_socket_server('tcp://127.0.0.1:0'); // A free port.
    $address = (string) stream_socket_get_name($probe, false);
    fclose($probe);

    $pipes   = array();
    $log     = dirname($root) . '/server.log';
    $process = proc_open(array_merge(array(PHP_BINARY), $options, array('-S', $address, '-t', $root . '/' . $folder)), array(1 => array('file', $log, 'a'), 2 => array('file', $log, 'a')), $pipes);

    if (!is_resource($process))
    {
        throw new RuntimeException('Could not start the web server.');
    }

    $GLOBALS['g2ml_mi']['processes'][] = $process;

    for ($attempt = 0; $attempt < 100; $attempt++)
    {
        $connection = @fsockopen('tcp://' . $address);

        if ($connection !== false)
        {
            fclose($connection);
            $GLOBALS['g2ml_mi']['servers'][$folder] = $address;

            return $address;
        }

        usleep(100000);
    }

    throw new RuntimeException('The web server did not start.');
}

/**
 * One request, redirects not followed.
 *
 * @param  string $folder Document root under the copy.
 * @param  string $host   The Host header.
 * @param  string $method The method.
 * @param  string $path   Path and query.
 * @return array{status: int, retry: string, body: string}
 */
function g2ml_mi_request(string $folder, string $host, string $method, string $path): array
{
    $context = stream_context_create(array('http' => array(
        'method'          => $method,
        'header'          => 'Host: ' . $host . "\r\nContent-Type: application/x-www-form-urlencoded\r\n",
        'content'         => '',
        'follow_location' => 0,
        'ignore_errors'   => true,
        'timeout'         => 30,
    )));
    $body   = (string) file_get_contents('http://' . g2ml_mi_server($folder) . $path, false, $context);
    $status = 0;
    $retry  = '';

    foreach (http_get_last_response_headers() as $line)
    {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $matches) === 1)
        {
            $status = (int) $matches[1];
        }
        elseif (stripos($line, 'Retry-After:') === 0)
        {
            $retry = trim(substr($line, 12));
        }
    }

    return array('status' => $status, 'retry' => $retry, 'body' => $body);
}

/**
 * Both switches off and the test's rows gone.
 *
 * @param  mysqli $db
 * @return void
 */
function g2ml_mi_reset(mysqli $db): void
{
    $path = g2ml_maintenanceFlagPath(g2ml_mi_root());

    foreach (array($path, $path . '.expired') as $file)
    {
        if (is_file($file))
        {
            unlink($file);
        }
    }

    mysqli_query($db, "DELETE FROM `tblSettings` WHERE `settingID` IN ('maintenance.enabled', 'maintenance.until') AND `settingScope` = 'System'");
}

register_shutdown_function(function (): void
{
    foreach ($GLOBALS['g2ml_mi']['processes'] as $process)
    {
        proc_terminate($process);
        proc_close($process);
    }

    if ($GLOBALS['g2ml_mi']['root'] !== '')
    {
        g2ml_swh_remove(dirname($GLOBALS['g2ml_mi']['root']));
    }
});

/**
 * Register the tests.
 */
$g2mlMaintenanceTests = function (mysqli $db): void
{
    $main  = 'Go2My.Link/public_html';
    $admin = 'Go2My.Link/_admin/public_html';

    test('maintenance over the web: switched by the settings, changes get 503 and pages and short links carry on', function () use ($db, $main, $admin): void
    {
        g2ml_mi_reset($db);

        try
        {
            assert_true(g2ml_mi_request($main, 'go2my.link', 'POST', '/index.php?route=contact')['status'] !== 503, 'Open before it is switched on');
            $shortBefore = g2ml_mi_request('G2My.Link/public_html', 'g2my.link', 'GET', '/index.php?code=mi-no-such')['status']; // How an unknown short code is answered when open.
            assert_true($shortBefore !== 503, 'Short link site works before');

            assert_true(g2ml_maintenanceSaveSettings($db, '1', 0));
            assert_true(g2ml_maintenanceSaveSettings($db, '1', 0), 'Saving twice keeps one row');
            assert_true(g2ml_maintenanceStoredOn($db, time()) === true);

            assert_same(200, g2ml_mi_request($main, 'go2my.link', 'GET', '/index.php')['status'], 'The home page');
            assert_same(200, g2ml_mi_request($main, 'go2my.link', 'GET', '/index.php?route=pricing')['status'], 'A read-only page');

            $form = g2ml_mi_request($main, 'go2my.link', 'POST', '/index.php?route=register');
            assert_same(503, $form['status'], 'A form');
            assert_same('600', $form['retry']);
            assert_contains('<h1>Down for maintenance</h1>', $form['body']);
            assert_contains('nothing was saved', $form['body']);

            assert_same(503, g2ml_mi_request($main, 'go2my.link', 'GET', '/index.php?route=verify-email&token=x')['status'], 'A page that changes things when opened');
            assert_true(g2ml_mi_request($main, 'go2my.link', 'GET', '/index.php?route=logout')['status'] !== 503, 'Signing out');
            assert_same(200, g2ml_mi_request($main, 'go2my.link', 'GET', '/offline.php')['status'], 'The offline page');

            $dashboard = g2ml_mi_request($admin, 'admin.go2my.link', 'GET', '/index.php');
            assert_same(503, $dashboard['status'], 'The dashboard');
            assert_contains('Down for maintenance', $dashboard['body']);

            $write = g2ml_mi_request($main, 'go2my.link', 'POST', '/api/v1/index.php?_apiroute=urls');
            assert_same(503, $write['status'], 'An API write');
            $json = json_decode($write['body'], true);
            assert_same(503, $json['error']['code']);
            assert_true(g2ml_mi_request($main, 'go2my.link', 'GET', '/api/v1/index.php?_apiroute=ping')['status'] !== 503, 'An API read');

            $create = g2ml_mi_request($main, 'go2my.link', 'POST', '/api/create/index.php');
            assert_same(503, $create['status'], 'The home page form');

            assert_same($shortBefore, g2ml_mi_request('G2My.Link/public_html', 'g2my.link', 'GET', '/index.php?code=mi-no-such')['status'], 'Short links are never paused');
            assert_true(g2ml_mi_request('Lnks.page/public_html', 'lnks.page', 'GET', '/index.php?slug=mi-no-such')['status'] !== 503, 'lnks.page is never paused');

            // The setup wizard does not load the page that pauses.
            assert_true(!str_contains(g2ml_mi_request($admin, 'admin.go2my.link', 'GET', '/setup/index.php')['body'], 'Down for maintenance'), 'The wizard stays open');
        }
        finally
        {
            g2ml_mi_reset($db);
        }
    });

    test('maintenance over the web: the file alone switches it on, an end time gives Retry-After, and running out reopens (D-127)', function () use ($db, $main): void
    {
        g2ml_mi_reset($db);

        try
        {
            $root = g2ml_mi_root();
            assert_true(g2ml_maintenanceStart($root, null, 'upgrade', 30, time()));
            $form = g2ml_mi_request($main, 'go2my.link', 'POST', '/index.php?route=register');
            assert_same(503, $form['status']);
            assert_true((int) $form['retry'] > 1700 && (int) $form['retry'] <= 1800, 'Retry-After ' . $form['retry']);

            touch(g2ml_maintenanceFlagPath($root), time() - 3600); // No news for an hour.
            assert_true(g2ml_mi_request($main, 'go2my.link', 'POST', '/index.php?route=register')['status'] !== 503, 'Open again');
            assert_true(is_file(g2ml_maintenanceFlagPath($root) . '.expired'), 'Reported once');
        }
        finally
        {
            g2ml_mi_reset($db);
        }
    });

    test('maintenance: the wizard\'s way of ending it clears both switches, and only an import hold is released by the import', function () use ($db): void
    {
        g2ml_mi_reset($db);

        try
        {
            $root = g2ml_mi_root();
            assert_true(g2ml_maintenanceStart($root, $db, 'upgrade', 30, time()));
            assert_false(g2ml_maintenanceEndImportHold($root, $db), 'Not the import\'s hold');
            assert_true(g2ml_maintenanceStoredOn($db, time()) === true);
            assert_true(g2ml_maintenanceEnd($root, $db));
            assert_true(g2ml_maintenanceStoredOn($db, time()) === false);
            assert_false(is_file(g2ml_maintenanceFlagPath($root)));

            assert_true(g2ml_maintenanceStart($root, $db, 'old-import', 0, time()));
            assert_true(g2ml_maintenanceEndImportHold($root, $db));
            assert_true(g2ml_maintenanceStoredOn($db, time()) === false);
        }
        finally
        {
            g2ml_mi_reset($db);
        }
    });
};

$g2mlMaintenanceTests($db);
