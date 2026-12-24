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
 * 🧪 Test helper — run the setup wizard's page in a child PHP process (#383 W7a)
 * ============================================================================
 *
 * Used by tests/unit/setup_wizard_access_test.php and
 * tests/integration/setup_wizard_access_test.php. It builds a temporary copy of
 * the folder layout (<copy>/Go2My.Link/_admin/public_html/setup/index.php with
 * <copy>/_functions beside it), then runs the page once per request in a new
 * PHP process, with $_SERVER, $_POST and the session cookie set as a browser
 * would. Each run prints the status the page set and the session number, so a
 * test can follow a browser through several requests.
 *
 * The command line does not send headers, so headers are checked by reading
 * the page's source instead. The runs need shell_exec(); when it is switched
 * off the helper says so and the caller skips loudly.
 *
 * Helper names start g2ml_swh_.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (W7a)
 * ============================================================================
 */

declare(strict_types=1);

/**
 * Whether child processes can be run here.
 *
 * @return bool
 */
function g2ml_swh_available(): bool
{
    if (!function_exists('shell_exec')) // Not built in.
    {
        return false; // No.
    }

    return (strpos((string) ini_get('disable_functions'), 'shell_exec') === false); // Not switched off.
}

/**
 * Copy a folder and everything in it.
 *
 * @param  string $from
 * @param  string $to
 * @return void
 */
function g2ml_swh_copyFolder(string $from, string $to): void
{
    if (!is_dir($to)) // Not there yet.
    {
        mkdir($to, 0700, true); // Made.
    }

    foreach (scandir($from) as $entry) // Each entry.
    {
        if ($entry === '.' || $entry === '..') // Not real entries.
        {
            continue; // Skipped.
        }

        $source = $from . DIRECTORY_SEPARATOR . $entry; // Where it is.
        $target = $to . DIRECTORY_SEPARATOR . $entry;   // Where it goes.

        if (is_dir($source)) // A folder.
        {
            g2ml_swh_copyFolder($source, $target); // Copied whole.
        }
        else
        {
            copy($source, $target); // Copied.
        }
    }
}

/**
 * Remove a folder and everything in it (temporary copies only).
 *
 * @param  string $folder
 * @return void
 */
function g2ml_swh_remove(string $folder): void
{
    if (is_link($folder) || is_file($folder)) // A file or a link.
    {
        @unlink($folder); // Removed.
        return;           // Done.
    }

    if (!is_dir($folder)) // Nothing.
    {
        return; // Done.
    }

    @chmod($folder, 0700); // Readable again if a test locked it.

    foreach (scandir($folder) as $entry) // Each entry.
    {
        if ($entry === '.' || $entry === '..') // Not real entries.
        {
            continue; // Skipped.
        }

        g2ml_swh_remove($folder . DIRECTORY_SEPARATOR . $entry); // Removed.
    }

    @rmdir($folder); // The folder itself.
}

/**
 * Build a temporary copy laid out like the server.
 *
 * @param  string $copyFolder  The copy's folder name ('web', or 'alpha' for a test copy).
 * @return array{base: string, root: string, auth: string, page: string}
 */
function g2ml_swh_make(string $copyFolder = 'web'): array
{
    $repository = dirname(__DIR__); // The repository.
    $base       = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml_swh_' . bin2hex(random_bytes(6)); // A new folder.
    $root       = $base . DIRECTORY_SEPARATOR . $copyFolder; // The copy.
    $setup      = $root . '/Go2My.Link/_admin/public_html/setup'; // The page's folder.

    mkdir($setup, 0700, true); // Made.
    copy($repository . '/web/Go2My.Link/_admin/public_html/setup/index.php', $setup . '/index.php'); // The page.
    g2ml_swh_copyFolder($repository . '/web/_functions', $root . '/_functions'); // Its libraries.
    g2ml_swh_copyFolder($repository . '/web/_sql', $root . '/_sql'); // The database files an installation runs.
    mkdir($root . '/_includes', 0700); // The shared includes...
    g2ml_swh_copyFolder($repository . '/web/_includes/email_templates', $root . '/_includes/email_templates'); // ...of which the wizard needs the e-mail templates (#456).
    mkdir($root . '/G2My.Link', 0700); // The other two components, as uploaded.
    mkdir($root . '/Lnks.page', 0700);
    mkdir($root . '/_auth_keys', 0700); // The private folder.

    $wrapper = "<?php\n"
        . "\$spec = json_decode((string) file_get_contents(\$argv[1]), true);\n"
        . "foreach (\$spec['server'] as \$name => \$value) { \$_SERVER[\$name] = \$value; }\n"
        . "foreach (\$spec['define'] as \$name => \$value) { define(\$name, \$value); }\n"
        . "\$_POST = \$spec['post'];\n"
        . "\$_COOKIE = \$spec['cookie'];\n"
        . "\$_GET = \$spec['get'];\n" // What followed the ? in the address.
        . "\$GLOBALS['g2ml_leaked_password_transport'] = static function (string \$url): string { return str_repeat('0', 35) . ':0'; };\n" // No test contacts the leaked password service (#351, D-120): a stand-in lists nothing.
        . "register_shutdown_function(function () { if (isset(\$_COOKIE['g2ml_old_source_key'])) { echo \"\\n[oldkey=\" . \$_COOKIE['g2ml_old_source_key'] . \"]\"; } });\n" // The old-data stage's key cookie.
        . "register_shutdown_function(function () { echo \"\\n[status=\" . (string) http_response_code() . \"][session=\" . session_id() . \"]\"; });\n"
        . "require \$spec['page'];\n"; // Sets the request, runs the page, prints what a test needs.

    file_put_contents($base . '/wrapper.php', $wrapper); // Written.

    return array('base' => $base, 'root' => $root, 'auth' => $root . '/_auth_keys', 'page' => $setup . '/index.php'); // The places.
}

/**
 * Run one request.
 *
 * @param  array<string, mixed>  $copy     From g2ml_swh_make().
 * @param  string                $method   'GET' or 'POST' (or anything, to test refusals).
 * @param  array<string, string> $post     The form.
 * @param  string                $session  The session cookie ('' for none).
 * @param  array<string, string> $server   $_SERVER values that replace the defaults.
 * @return array{status: int, body: string, session: string}
 */
function g2ml_swh_request(array $copy, string $method = 'GET', array $post = array(), string $session = '', array $server = array()): array
{
    $command = g2ml_swh_command($copy, $method, $post, $session, $server, 'request.json'); // The child process.

    return g2ml_swh_read((string) shell_exec($command . ' 2>&1')); // Run.
}

/**
 * Send the same form twice at once, as a double click does: two PHP processes,
 * the same session cookie, the second started a moment after the first.
 *
 * @param  array<string, mixed>  $copy     From g2ml_swh_make().
 * @param  array<string, string> $post     The form, with its CSRF code.
 * @param  string                $session  The session cookie.
 * @return array<int, array{status: int, body: string, session: string}>  In the order sent.
 */
function g2ml_swh_twice(array $copy, array $post, string $session): array
{
    $pipes = array(); // The two children.

    foreach (array('first.json', 'second.json') as $specName) // Each press.
    {
        $pipes[] = popen(g2ml_swh_command($copy, 'POST', $post, $session, array(), $specName) . ' 2>&1', 'r'); // Started, not waited for.
        usleep(30000); // A quick double click.
    }

    $answers = array(); // What came back.

    foreach ($pipes as $pipe) // Each child.
    {
        $answers[] = g2ml_swh_read((string) stream_get_contents($pipe)); // Everything it printed.
        pclose($pipe); // Finished.
    }

    return $answers; // Both.
}

/**
 * Write one request for the wrapper and give the command that runs it.
 *
 * @param  array<string, mixed>  $copy
 * @param  string                $method
 * @param  array<string, string> $post
 * @param  string                $session
 * @param  array<string, string> $server
 * @param  string                $specName  The request file's name (different for requests running at once).
 * @return string
 */
function g2ml_swh_command(array $copy, string $method, array $post, string $session, array $server, string $specName): string
{
    // Settings a test may give its copy: constants a web request could never define, and PHP settings for the child.
    $define   = array(); // Constants.
    $settings = array(); // PHP settings.

    if (isset($copy['define'])) // Given.
    {
        $define = $copy['define'];
    }

    if (isset($copy['ini'])) // Given.
    {
        $settings = $copy['ini'];
    }

    $ini = ''; // The command line's part.

    foreach ($settings as $name => $value) // Each PHP setting.
    {
        $ini .= ' -d ' . escapeshellarg($name . '=' . $value);
    }

    $defaults = array(
        'REQUEST_METHOD' => $method,             // The method.
        'HTTPS'          => 'on',                // Secure.
        'HTTP_HOST'      => 'admin.go2my.link',  // The live dashboard address.
        'REMOTE_ADDR'    => '203.0.113.10',      // A documentation address.
        'REQUEST_URI'    => '/setup/',           // The page.
    ); // A browser's request.

    foreach ($server as $name => $value) // The test's changes.
    {
        $defaults[$name] = $value; // Replaced.
    }

    $cookie = array(); // No cookie.

    if ($session !== '') // A session to carry on.
    {
        $cookie['g2ml_setup'] = $session; // Its cookie.
    }

    if (isset($copy['cookie'])) // Other cookies the browser holds.
    {
        $cookie = array_merge($cookie, $copy['cookie']);
    }

    $get = array(); // Nothing after the ? in the address.

    if (isset($copy['get'])) // The test asks for something.
    {
        $get = $copy['get'];
    }

    $specFile = $copy['base'] . '/' . $specName; // The request, for the child.
    file_put_contents($specFile, json_encode(array('server' => $defaults, 'define' => (object) $define, 'get' => (object) $get, 'post' => $post, 'cookie' => $cookie, 'page' => $copy['page']))); // Written.

    return escapeshellarg(PHP_BINARY) . $ini . ' ' . escapeshellarg($copy['base'] . '/wrapper.php') . ' ' . escapeshellarg($specFile); // The command.
}

/**
 * Split a child's output into the page, its status and its session number.
 *
 * @param  string $output
 * @return array{status: int, body: string, session: string}
 */
function g2ml_swh_read(string $output): array
{
    $status = 0;  // Not known yet.
    $id     = ''; // Not known yet.
    $found  = array(); // The match.

    if (preg_match('/\n\[status=(\d*)\]\[session=([^\]]*)\]$/', $output, $found) === 1) // The wrapper's last line.
    {
        $status = (int) $found[1]; // The status.
        $id     = $found[2];       // The session number.
        $output = (string) preg_replace('/\n\[status=\d*\]\[session=[^\]]*\]$/', '', $output); // The page alone.
    }

    $key   = '';      // No old-data key cookie.
    $match = array(); // The match.

    if (preg_match('/\n\[oldkey=([0-9a-f]{64})\]/', $output, $match) === 1) // The page holds one.
    {
        $key    = $match[1];
        $output = str_replace($match[0], '', $output);
    }

    return array('status' => $status, 'body' => $output, 'session' => $id, 'oldkey' => $key); // What came back.
}

/**
 * The CSRF code in a page.
 *
 * @param  string $body
 * @return string
 */
function g2ml_swh_csrf(string $body): string
{
    $found = array(); // The match.

    if (preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $body, $found) === 1) // The hidden field.
    {
        return $found[1]; // The code.
    }

    return ''; // None.
}

/**
 * GET the page, then POST a form with the page's CSRF code, as a browser does.
 *
 * @param  array<string, mixed>  $copy
 * @param  string                $session  The session so far ('' for a new browser).
 * @param  array<string, string> $form     The form without the CSRF code.
 * @param  array<string, string> $server   $_SERVER changes for both requests.
 * @return array{status: int, body: string, session: string}
 */
function g2ml_swh_submit(array $copy, string $session, array $form, array $server = array()): array
{
    $page = g2ml_swh_request($copy, 'GET', array(), $session, $server); // The form.
    $form['_csrf'] = g2ml_swh_csrf($page['body']); // Its code.

    return g2ml_swh_request($copy, 'POST', $form, $page['session'], $server); // Sent.
}
