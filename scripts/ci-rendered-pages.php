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
 * 🖥️ Serve the site locally and save the pages it builds (#341)
 * ============================================================================
 *
 * Usage: php scripts/ci-rendered-pages.php <output folder> [command...]
 *
 * Reuses the test suite's own helpers (tests/integration/debug_access_test.php):
 * a temporary copy of web/ served by PHP's built-in web server, pointed at the
 * TEST database named by the G2ML_TEST_DB_* environment variables. Never point
 * it at a real database: it adds two test accounts and removes them afterwards.
 *
 * It saves each page's HTML into <output>/html/, and writes
 * <output>/pa11y-ci.json (settings for the accessibility scan, with the
 * sign-in cookies) and <output>/public-urls.txt (pages open to anyone). The
 * command, when given, runs while the servers are still up, with
 * G2ML_PAGES_DIR set to the output folder.
 *
 * LIMITS: only the pages listed below, in their first state. The built-in web
 * server does not read .htaccess, so headers Apache would add are missing.
 *
 * A page that redirects is reported and left out, without failing the run,
 * unless every page for one kind of visitor was left out (for example because
 * signing in no longer works).
 *
 * Exit status: that of the command, or 0; 2 when a page answered with anything
 * else than 200 or a redirect, or a kind of visitor got no page at all.
 *
 * @package    Go2My.Link
 * @since      #341
 * ============================================================================
 */

declare(strict_types=1);

$g2mlRoot = dirname(__DIR__); // The repository root.

require_once $g2mlRoot . '/tests/bootstrap.php'; // The test() function the helper file expects.
require_once $g2mlRoot . '/tests/database_helpers.php'; // Environment and connection helpers.

if ($argc < 2) // No output folder.
{
    echo 'Usage: php scripts/ci-rendered-pages.php <output folder> [command...]' . PHP_EOL; // Say how.
    exit(2); // Could not run.
}

// Loaded with no $db set, the file declares its helper functions and returns before registering any test.
require_once $g2mlRoot . '/tests/integration/debug_access_test.php';

mysqli_report(MYSQLI_REPORT_OFF); // Failures are read from return values.
$db = g2ml_test_connect( // The same settings as the integration tests.
    getenv('G2ML_TEST_DB_SOCKET'), // Optional socket.
    g2ml_test_env('G2ML_TEST_DB_HOST', '127.0.0.1'), // Host.
    (int) g2ml_test_env('G2ML_TEST_DB_PORT', '3306'), // Port.
    g2ml_test_env('G2ML_TEST_DB_NAME', 'mwtools_Go2MyLink'), // Database.
    g2ml_test_env('G2ML_TEST_DB_USER', 'root'), // User.
    g2ml_test_env('G2ML_TEST_DB_PASS', '') // Password.
);

if ($db === null) // No database.
{
    echo 'No test database could be reached, so no pages were built.' . PHP_EOL; // Say so.
    exit(2); // Could not run.
}

// Who sees which pages. "public" needs no sign-in.
$g2mlPages = array(
    'public' => array( // The main site.
        'root'   => 'main',
        'routes' => array('', 'about', 'features', 'pricing', 'help', 'contact', 'login', 'register', 'forgot-password', 'resend-verification', 'display', 'legal', 'legal/terms', 'legal/privacy', 'legal/cookies', 'legal/accessibility', 'legal/acceptable-use', 'legal/copyright'),
    ),
    'user' => array( // The dashboard, as an ordinary account.
        'root'   => 'admin',
        'routes' => array('', 'links', 'links/create', 'analytics', 'linkspage', 'org', 'profile', 'profile/sessions', 'privacy', 'privacy/consent', 'privacy/export', 'privacy/delete', 'display'),
    ),
    'admin' => array( // The staff pages, as a global administrator.
        'root'   => 'admin',
        'routes' => array('staff/links', 'staff/api-key-limits', 'staff/captcha', 'staff/contact-messages', 'staff/global-administrators', 'staff/org-administrators', 'staff/sign-in-length', 'staff/test-access', 'staff/test-copy', 'staff/timed-jobs'),
    ),
);

$g2mlOutput = rtrim($argv[1], '/'); // The output folder.

if (!is_dir($g2mlOutput . '/html') && !mkdir($g2mlOutput . '/html', 0700, true)) // https://www.php.net/manual/en/function.mkdir.php
{
    echo 'Could not make the output folder.' . PHP_EOL; // Say so.
    exit(2); // Could not run.
}

$g2mlSite = g2mlDebugTest_site(); // Copy web/ and start the four servers.

// An installed copy carries its channel in .g2ml-channel. An unmarked copy is
// refused by pages that depend on it (staff/test-copy answers 403), so mark this
// temporary copy as the live one, as an upload to the live site would.
// A live copy also clears out old records on about 1 page visit in 500, so that
// route is closed below for the run, and the setting is put back afterwards.
if (file_put_contents($g2mlSite['web'] . '/.g2ml-channel', 'live') === false) // https://www.php.net/manual/en/function.file-put-contents.php
{
    echo 'Could not mark the temporary copy as live.' . PHP_EOL; // Say so.
    exit(2); // Could not run.
}

// The same steps as tests/run_integration.php.
$g2mlDivisorResult = mysqli_query($db, "SELECT `settingValue` FROM `tblSettings` WHERE `settingID` = 'retention.probabilistic_divisor' AND `settingScope` = 'System'"); // The value now.

if ($g2mlDivisorResult === false) // It could not be read, so the clean-up could not be switched off.
{
    echo 'Could not read the clean-up setting, so no pages were built.' . PHP_EOL; // Say so.
    exit(2); // Could not run.
}

$g2mlDivisorRow = mysqli_fetch_assoc($g2mlDivisorResult); // The one row, if there is one.

if (is_array($g2mlDivisorRow)) // Only a row that exists is changed and put back.
{
    // Runs at the end of the script, also after a fatal error: https://www.php.net/manual/en/function.register-shutdown-function.php
    register_shutdown_function(static function () use ($db, $g2mlDivisorRow): void
    {
        $statement = mysqli_prepare($db, "UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingID` = 'retention.probabilistic_divisor' AND `settingScope` = 'System'"); // The saved value goes back.
        mysqli_stmt_bind_param($statement, 's', $g2mlDivisorRow['settingValue']); // As text.
        mysqli_stmt_execute($statement); // Write it.
        mysqli_stmt_close($statement); // Release the statement.
    });

    if (mysqli_query($db, "UPDATE `tblSettings` SET `settingValue` = '0' WHERE `settingID` = 'retention.probabilistic_divisor' AND `settingScope` = 'System'") !== true) // Close the route.
    {
        echo 'Could not switch the clean-up off, so no pages were built.' . PHP_EOL; // Say so.
        exit(2); // Could not run.
    }
}

$g2mlSessions = array( // The session cookie value for each kind of visitor.
    'public' => '',
    'user'   => g2mlDebugTest_signIn($db, 'User', 'User'),
    'admin'  => g2mlDebugTest_signIn($db, 'GlobalAdmin', 'GlobalAdmin'),
);
$g2mlCookieName = g2ml_sessionCookieName(g2ml_environmentForHost('127.0.0.1')); // The name the pages expect.
$g2mlScan = array(); // The pages for the accessibility scan.
$g2mlPublic = array(); // The public addresses, for the speed check.
$g2mlFailed = 0; // Pages that answered neither 200 nor a redirect.
$g2mlRedirected = 0; // Pages that redirected.

foreach ($g2mlPages as $kind => $group) // Each kind of visitor.
{
    $built = 0; // Pages built for this visitor.

    foreach ($group['routes'] as $route) // Each page.
    {
        $path = '/'; // The front page.

        if ($route !== '') // Any other page.
        {
            $path = '/index.php?route=' . $route; // How the router is asked without .htaccess.
        }

        $headers = ''; // No cookie for a visitor.
        $cookie = ''; // The cookie text.

        if ($g2mlSessions[$kind] !== '') // A signed-in visitor.
        {
            $cookie = $g2mlCookieName . '=' . $g2mlSessions[$kind]; // name=value.
            $headers = 'Cookie: ' . $cookie . "\r\n"; // The request header.
        }

        $url = 'http://127.0.0.1:' . $g2mlSite['ports'][$group['root']] . $path; // The full address.
        $context = stream_context_create(array('http' => array( // Do not follow redirects.
            'header' => $headers, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 30,
        )));
        $body = file_get_contents($url, false, $context); // Ask for the page.
        $status = 'no answer'; // Until we know better.

        if ($body !== false) // An answer came.
        {
            $status = http_get_last_response_headers()[0]; // The status line (PHP 8.4 or newer).
        }

        if ($body !== false && preg_match('/ 30[12378]\b/', $status) === 1) // The page sends the visitor elsewhere.
        {
            $target = ''; // Where to, when the answer says.

            foreach (http_get_last_response_headers() as $line) // Each header.
            {
                if (stripos($line, 'Location:') === 0) // The address header.
                {
                    $target = ' to ' . trim(substr($line, 9)); // The new address.
                }
            }

            echo 'REDIRECTED ' . $kind . ' "' . $route . '"' . $target . ' (not checked)' . PHP_EOL; // Report it.
            $g2mlRedirected++; // Count it.
            continue; // There is no page to check.
        }

        if ($body === false || preg_match('/ 200\b/', $status) !== 1) // Not a normal page.
        {
            echo 'NOT BUILT  ' . $kind . ' "' . $route . '": ' . $status . PHP_EOL; // Say which.
            $g2mlFailed++; // Count it.
            continue; // Checking an error page would prove nothing.
        }

        $name = $kind . '-' . str_replace('/', '-', $route); // The file name.
        file_put_contents($g2mlOutput . '/html/' . rtrim($name, '-') . '.html', $body); // Save the HTML.
        echo 'built      ' . $kind . ' "' . $route . '"' . PHP_EOL; // Say so.
        $entry = array('url' => $url); // For the scan.

        if ($cookie !== '') // Signed in.
        {
            $entry['headers'] = array('Cookie' => $cookie); // The scan sends the same cookie.
        }
        else // Public.
        {
            $g2mlPublic[] = $url; // Also checked for speed.
        }

        $g2mlScan[] = $entry; // Remember it.
        $built++; // One more for this visitor.
    }

    if ($built === 0) // Nothing at all for this visitor.
    {
        echo 'NO PAGE was built for: ' . $kind . PHP_EOL; // Say so.
        $g2mlFailed++; // That is a failure, redirects or not.
    }
}

$g2mlChrome = getenv('CHROME_PATH'); // The browser already on the runner.
$g2mlLaunch = array('args' => array('--no-sandbox')); // Needed on GitHub's runners.

if ($g2mlChrome !== false && $g2mlChrome !== '') // A browser was named.
{
    $g2mlLaunch['executablePath'] = $g2mlChrome; // Use it; nothing is downloaded.
}

// The scan's window is very tall (30000 pixels) so that every page ends above the
// cookie banner, which is fixed to the bottom. With page content behind the
// banner, the checker cannot work out the contrast of its words and reports it.
file_put_contents($g2mlOutput . '/pa11y-ci.json', (string) json_encode(array( // The scan's settings.
    'defaults' => array('standard' => 'WCAG2AA', 'runners' => array('axe'), 'viewport' => array('width' => 1280, 'height' => 30000), 'timeout' => 60000, 'concurrency' => 1, 'chromeLaunchConfig' => $g2mlLaunch),
    'urls'     => $g2mlScan,
), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
file_put_contents($g2mlOutput . '/public-urls.txt', implode("\n", $g2mlPublic) . "\n"); // One address per line.

echo count($g2mlScan) . ' page(s) built, ' . $g2mlRedirected . ' redirected, ' . $g2mlFailed . ' failure(s).' . PHP_EOL; // The totals.

$g2mlStatus = 0; // The command's exit status.

if ($argc > 2 && count($g2mlScan) > 0) // A command to run while the servers are up.
{
    putenv('G2ML_PAGES_DIR=' . $g2mlOutput); // The command reads the folder from here.
    passthru(implode(' ', array_map('escapeshellarg', array_slice($argv, 2))), $g2mlStatus); // Show its output.
}

if ($g2mlFailed > 0 && $g2mlStatus === 0) // Missing pages are a failure too.
{
    $g2mlStatus = 2; // The pages could not all be built.
}

exit($g2mlStatus); // The servers stop and the copy is removed on exit.
