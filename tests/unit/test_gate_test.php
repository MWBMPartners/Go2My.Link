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
 * 🧪 Unit tests — only named people may use the test copies (#357, D-087)
 * ============================================================================
 *
 * The rules in web/_functions/test_gate.php that need no database: which copy
 * is gated (and that the live copy never is, in any combination), the verdict,
 * the hidden pass, the hand-over's shape, that every public PHP file is
 * covered by the gate, and that the upload writes the static-file rule for
 * test copies only. The database side is tested in
 * tests/integration/test_gate_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #357
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

require_once dirname(__DIR__, 2) . '/web/_functions/test_gate.php'; // The code under test.

/**
 * Every address shape worth trying: live, test, custom and local.
 *
 * @return array<int, string>
 */
function g2mlGateUnit_hosts(): array
{
    return [
        'go2my.link', 'www.go2my.link', 'admin.go2my.link', 'g2my.link', 'lnks.page', // Live addresses.
        'alpha.go2my.link', 'beta.go2my.link', 'rc.go2my.link', 'alpha.admin.go2my.link', 'admin.beta.go2my.link', // Test addresses.
        'rc.admin.go2my.link', 'alpha.g2my.link', 'beta.lnks.page', 'RC.LNKS.PAGE', 'alpha.go2my.link:8443', 'alpha.go2my.link.', // More test addresses.
        'alpha.example.com', 'beta.mybrand.co.uk', 'links.example.org', 'alphago2my.link', 'alpha-go2my.link', // Custom domains and look-alikes.
        'localhost', 'localhost:8000', '127.0.0.1', '[::1]', '::1', 'alpha.localhost', 'go2my.local', 'alpha.go2my.local', // Local addresses.
        '', // No address at all.
    ];
}

test('#357: the live copy is never gated, by any address, under any way PHP runs', function (): void
{
    foreach (g2mlGateUnit_hosts() as $host) // Every address.
    {
        foreach (['apache2handler', 'cgi-fcgi', 'fpm-fcgi', 'litespeed', 'cli', 'cli-server'] as $interface) // Every way PHP runs.
        {
            assert_same(null, g2ml_testGateCopyFor('live', $host, $interface), 'live at ' . $host . ' under ' . $interface); // Never gated.
        }
    }
});

test('#357: a copy with no copy for an answer is open, whoever asks and whatever the database says', function (): void
{
    foreach (['admin', 'named', 'not_named', 'no_table', 'no_user', 'db_down', 'something else'] as $lookup) // Every lookup answer.
    {
        foreach ([0, 1, 42] as $userUID) // Nobody, and two accounts.
        {
            assert_same('open', g2ml_testGateVerdict(null, $userUID, $lookup), $lookup . ' ' . $userUID); // Never refused.
        }
    }
});

test('#357: a copy marked as a test copy is gated as itself at every address, except php -S on a local address', function (): void
{
    $local = ['localhost', 'localhost:8000', '127.0.0.1', '[::1]', '::1', 'alpha.localhost', 'go2my.local', 'alpha.go2my.local']; // Local addresses.

    foreach (['alpha', 'beta', 'rc'] as $copy) // Each test copy.
    {
        foreach (g2mlGateUnit_hosts() as $host) // Every address, custom domains and live addresses included.
        {
            foreach (['apache2handler', 'cgi-fcgi', 'fpm-fcgi', 'litespeed', 'cli'] as $interface) // Every way hosting runs PHP.
            {
                assert_same($copy, g2ml_testGateCopyFor($copy, $host, $interface), $copy . ' at ' . $host . ' under ' . $interface); // Gated as itself.
            }

            $expected = $copy; // Gated, unless local development.

            if (in_array($host, $local, true)) // php -S on this machine.
            {
                $expected = null; // Not gated.
            }

            assert_same($expected, g2ml_testGateCopyFor($copy, $host, 'cli-server'), $copy . ' under php -S at ' . $host); // Only local development is open.
        }
    }
});

test('#357: a copy nothing identifies is gated only at a test address on our own domains', function (): void
{
    $expected = [ // Address => copy, for the gated ones.
        'alpha.go2my.link' => 'alpha', 'beta.go2my.link' => 'beta', 'rc.go2my.link' => 'rc', 'alpha.admin.go2my.link' => 'alpha',
        'admin.beta.go2my.link' => 'beta', 'rc.admin.go2my.link' => 'rc', 'alpha.g2my.link' => 'alpha', 'beta.lnks.page' => 'beta',
        'RC.LNKS.PAGE' => 'rc', 'alpha.go2my.link:8443' => 'alpha', 'alpha.go2my.link.' => 'alpha',
    ];

    foreach (g2mlGateUnit_hosts() as $host) // Every address.
    {
        $want = null; // Open unless listed.

        if (isset($expected[$host])) // A test address.
        {
            $want = $expected[$host]; // Gated as that copy.
        }

        foreach (['apache2handler', 'cli-server'] as $interface) // Hosting, and local development.
        {
            assert_same($want, g2ml_testGateCopyFor('unknown', $host, $interface), 'unknown at ' . $host); // As listed.
        }
    }
});

test('#357: the verdict lets in global administrators and named people only, and fails closed', function (): void
{
    foreach (['alpha', 'beta', 'rc'] as $copy) // Each test copy.
    {
        assert_same('allowed', g2ml_testGateVerdict($copy, 5, 'admin')); // A global administrator.
        assert_same('allowed', g2ml_testGateVerdict($copy, 5, 'named')); // Someone named.
        assert_same('refused', g2ml_testGateVerdict($copy, 5, 'not_named')); // Signed in, not named.
        assert_same('refused', g2ml_testGateVerdict($copy, 5, 'no_table')); // No list: only administrators.
        assert_same('sign_in', g2ml_testGateVerdict($copy, 0, 'no_user')); // Nobody signed in.
        assert_same('sign_in', g2ml_testGateVerdict($copy, 5, 'no_user')); // A sign-in that no longer holds.
        assert_same('sign_in', g2ml_testGateVerdict($copy, 0, 'admin')); // No account number, whatever else is said.
        assert_same('unavailable', g2ml_testGateVerdict($copy, 0, 'db_down')); // Database down, nobody signed in.
        assert_same('unavailable', g2ml_testGateVerdict($copy, 5, 'db_down')); // Database down, someone signed in.
        assert_same('unavailable', g2ml_testGateVerdict($copy, 5, 'surprise')); // Anything unexpected.
    }
});

test('#357: the hidden pass has its own cookie per copy and one exact shape', function (): void
{
    assert_same('G2ML_TEST_PASS_ALPHA', g2ml_testGatePassCookieName('alpha')); // Alpha.
    assert_same('G2ML_TEST_PASS_BETA', g2ml_testGatePassCookieName('beta')); // Beta.
    assert_same('G2ML_TEST_PASS_RC', g2ml_testGatePassCookieName('rc')); // Release candidate.

    $code = str_repeat('0123456789abcdef', 4); // 64 characters.

    assert_true(g2ml_testGatePassShapeOK($code)); // As the upload writes it.

    foreach ([strtoupper($code), substr($code, 1), $code . '0', '', null, [$code]] as $bad) // Wrong shapes.
    {
        assert_false(g2ml_testGatePassShapeOK($bad), g2ml_test_export($bad)); // Refused.
    }
});

test('#357: a hand-over is accepted only when posted from the copy\'s main address', function (): void
{
    foreach (['alpha', 'beta', 'rc'] as $copy) // Each test copy.
    {
        assert_true(g2ml_testGateHandOverOriginOK('https://' . $copy . '.go2my.link', $copy), $copy); // The main address.
    }

    foreach ([null, '', 'null', 'http://alpha.go2my.link', 'https://alpha.go2my.link/', 'https://alpha.go2my.link:8443', 'https://alpha.admin.go2my.link', 'https://beta.go2my.link', 'https://go2my.link', 'https://alpha.go2my.link.evil.example', ['https://alpha.go2my.link']] as $bad) // Anything else.
    {
        assert_false(g2ml_testGateHandOverOriginOK($bad, 'alpha'), g2ml_test_export($bad)); // Refused.
    }
});

test('#357: a refused hand-over is logged on one line, with only safe values', function (): void
{
    $log   = (string) tempnam(sys_get_temp_dir(), 'g2mllog357'); // A throwaway log.
    $saved = (string) ini_get('error_log'); // The real one.
    ini_set('error_log', $log); // Write there.

    try
    {
        g2ml_testGateLogHandOverRefused('test reason', 'alpha', "alpha.g2my.link\nforged", "https://evil.example\r\n[Go2My.Link] ERROR forged" . str_repeat('x', 500)); // Hostile values.
        $written = (string) file_get_contents($log); // What was logged.
    }
    finally
    {
        ini_set('error_log', $saved); // Put it back.
        unlink($log); // Tidy up.
    }

    assert_contains('hand-over was refused (test reason)', $written); // Recorded.
    assert_same(1, substr_count(trim($written), "\n") + 1, 'more than one log line: ' . $written); // One line.
    assert_false(str_contains($written, str_repeat('x', 101)), 'the value was not cut short'); // Cut short.
});

test('#357: the missing static-file rule is noticed, whichever file lacks it', function (): void
{
    $fake = g2mlGateUnit_fakeWeb(); // A throwaway web/.
    $web  = $fake . '/web'; // The copy.

    try
    {
        assert_true(g2ml_testGateStaticRuleMissing($web, 'beta'), 'a copy never uploaded by the script'); // No pass file.
        assert_same(0, g2mlGateUnit_runPass('beta', $web, $web . '/.g2ml-static-pass')); // As the upload does it.
        assert_false(g2ml_testGateStaticRuleMissing($web, 'beta'), 'warned although the rule is written'); // All there.
        assert_true(g2ml_testGateStaticRuleMissing($web, 'alpha'), 'another copy\'s rule'); // Wrong cookie name.

        copy(dirname(__DIR__, 2) . '/web/Lnks.page/public_html/.htaccess', $web . '/Lnks.page/public_html/.htaccess'); // One overwritten by another upload.
        assert_true(g2ml_testGateStaticRuleMissing($web, 'beta'), 'one web root lost the rule'); // Noticed.
        unlink($web . '/.g2ml-static-pass'); // Tidy before removal.
    }
    finally
    {
        g2mlGateUnit_remove($fake); // Tidy up.
    }
});

test('#357: the hidden pass is read from .g2ml-static-pass, and a malformed file counts as none', function (): void
{
    $folder = sys_get_temp_dir() . '/g2ml_gate357_' . bin2hex(random_bytes(6)); // A throwaway copy.
    mkdir($folder, 0700); // Make it.
    $file = $folder . '/.g2ml-static-pass'; // The pass file.

    try
    {
        assert_same('', g2ml_testGatePassCode($folder)); // No file.
        file_put_contents($file, str_repeat('ab', 32) . "\n"); // As the upload writes it.
        assert_same(str_repeat('ab', 32), g2ml_testGatePassCode($folder)); // Read without the line end.
        file_put_contents($file, 'short'); // Malformed.
        assert_same('', g2ml_testGatePassCode($folder)); // Treated as none.
    }
    finally
    {
        if (is_file($file)) // Remove it.
        {
            unlink($file); // The file.
        }

        rmdir($folder); // The folder.
    }
});

test('#357: a hand-over is bound to its copy and address, and only its exact shape is accepted', function (): void
{
    $key   = str_repeat('k', 64); // A throwaway key.
    $nonce = str_repeat('1a', 32); // 64 hexadecimal characters.
    $sign  = g2ml_testGateHandOverSignature($key, $nonce, 'alpha', 'alpha.admin.go2my.link'); // The real signature.

    assert_same(64, strlen($sign)); // A SHA-256 in hexadecimal.
    assert_not_same($sign, g2ml_testGateHandOverSignature($key, $nonce, 'beta', 'alpha.admin.go2my.link')); // Another copy.
    assert_not_same($sign, g2ml_testGateHandOverSignature($key, $nonce, 'alpha', 'alpha.g2my.link')); // Another address.
    assert_not_same($sign, g2ml_testGateHandOverSignature(str_repeat('j', 64), $nonce, 'alpha', 'alpha.admin.go2my.link')); // Another key.

    assert_same(['nonce' => $nonce, 'signature' => $sign], g2ml_testGateHandOverParts($nonce . '.' . $sign)); // Split.

    foreach ([null, '', $nonce, $nonce . '.', '.' . $sign, strtoupper($nonce) . '.' . $sign, $nonce . '.' . $sign . 'a', [$nonce . '.' . $sign], $nonce . ':' . $sign] as $bad) // Wrong shapes.
    {
        assert_same(null, g2ml_testGateHandOverParts($bad), g2ml_test_export($bad)); // Refused.
    }

    assert_same(['main' => 'rc.go2my.link', 'admin' => 'rc.admin.go2my.link', 'shortlinks' => 'rc.g2my.link', 'linkspage' => 'rc.lnks.page'], g2ml_testGateCopyHosts('rc')); // The four addresses.
    assert_same('alpha.admin.go2my.link', g2ml_testGateNormaliseHost('Alpha.Admin.Go2My.Link:443')); // As it is signed.
});

test('#357: after signing in, the browser goes back to the same page on this site only', function (): void
{
    $saved = null; // The real value, if any.

    if (isset($_SERVER['REQUEST_URI'])) // Set by the runner.
    {
        $saved = $_SERVER['REQUEST_URI']; // Keep it.
    }

    $cases = [ // Address asked for => where to go back to.
        '/links?page=2' => '/links?page=2', '/' => '/', '//evil.example/x' => '/', '/\\evil.example' => '/',
        'https://evil.example/' => '/', '' => '/', "/a\nLocation: x" => '/', '/a b' => '/',
    ];

    try
    {
        foreach ($cases as $asked => $expected) // Each case.
        {
            $_SERVER['REQUEST_URI'] = $asked; // The request.
            assert_same($expected, g2ml_testGateReturnPath(), g2ml_test_export($asked)); // Where it goes.
        }
    }
    finally
    {
        if ($saved === null) // There was none.
        {
            unset($_SERVER['REQUEST_URI']); // Remove it.
        }
        else
        {
            $_SERVER['REQUEST_URI'] = $saved; // Put it back.
        }
    }
});

test('#357: the gate page has a labelled sign-in form, is not indexed and loads nothing from outside', function (): void
{
    $page = g2ml_testGatePage('sign_in', 'beta', 'A <b>message</b>'); // Nobody signed in.

    assert_contains('<meta name="robots" content="noindex, nofollow">', $page); // Not indexed.
    assert_contains('<label for="g2ml-gate-email">', $page); // A labelled address field.
    assert_contains('<label for="g2ml-gate-password">', $page); // A labelled password field.
    assert_contains('name="g2ml_test_gate" value="sign_in"', $page); // The gate's own form.
    assert_contains('role="alert">A &lt;b&gt;message&lt;/b&gt;', $page); // The message, escaped.
    assert_contains('Beta', $page); // Which copy.
    assert_false(str_contains($page, '<script'), 'no script without a CAPTCHA'); // Nothing to run.
    assert_false(str_contains($page, '<link'), 'no stylesheet file'); // Its styles are inside it.

    $unavailable = g2ml_testGatePage('unavailable', 'rc', ''); // The check could not be made.
    assert_false(str_contains($unavailable, '<form'), 'no form when nothing can be checked'); // Nothing to send.

    $policy = g2ml_testGatePolicy('none'); // The page's security policy.
    assert_contains("default-src 'none'", $policy); // Nothing by default.
    assert_contains("form-action 'self'", $policy); // The form posts here only.
    assert_contains("frame-ancestors 'none'", $policy); // Never framed.
    assert_false(str_contains($policy, 'script-src'), 'no scripts'); // None allowed.
});

/**
 * Whether a file's first code (after comments and an optional strict-types
 * line) is a direct-access guard: the realpath(__FILE__) check, or the
 * "no G2ML_COMPONENT" redirect used by fragments of the short-link site.
 *
 * @param  string $source  The file's text.
 * @return bool
 */
function g2mlGateUnit_guardComesFirst(string $source): bool
{
    $code = ''; // The first code, without spaces or comments.

    foreach (token_get_all($source) as $token) // Each piece of the file.
    {
        if (is_array($token) && in_array($token[0], [T_OPEN_TAG, T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)) // Not code.
        {
            continue; // Skip it.
        }

        if (is_array($token)) // A named piece.
        {
            $code .= $token[1]; // Its text.
        }
        else
        {
            $code .= $token; // A single character.
        }

        if (strlen($code) > 120) // Enough to decide.
        {
            break; // Stop reading.
        }
    }

    $code = (string) preg_replace('/\Adeclare\(strict_types=1\);/', '', $code); // An optional first line.

    return (str_starts_with($code, "if(!defined('G2ML_COMPONENT')){header(") || str_starts_with($code, '$g2mlGuardScriptPath=')); // A guard first.
}

test('#357: every public PHP file is covered by the gate, so none can be missed', function (): void
{
    $web   = dirname(__DIR__, 2) . '/web'; // The site.
    $files = []; // Every public PHP file.

    $walker = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS)); // Every file.

    foreach ($walker as $item) // Each one.
    {
        $path = str_replace('\\', '/', (string) $item); // Forward slashes.

        if (str_ends_with($path, '.php') && preg_match('#/public_html[^/]*/#', $path) === 1) // A PHP file under a web root.
        {
            $files[] = substr($path, strlen($web) + 1); // Relative to web/.
        }
    }

    sort($files); // A steady order.
    assert_true(count($files) > 30, 'too few public PHP files were found'); // Guard against an empty search.

    // Thin wrappers that only pass the request to another entry point.
    $wrappers = [ // Wrapper => the entry point it runs.
        'Go2My.Link/_admin/public_html/api/consent/index.php' => 'Go2My.Link/public_html/api/consent/index.php',
        'Go2My.Link/_admin/public_html/api/display/index.php' => 'Go2My.Link/public_html/api/display/index.php',
    ];

    $uncovered = []; // Anything not covered.

    foreach ($files as $file) // Each file.
    {
        $text = (string) file_get_contents($web . '/' . $file); // Its source.

        if (str_contains($file, '/pages/')) // A page fragment: the front controller loads it, and .htaccess refuses it directly.
        {
            continue; // Covered by the front controller.
        }

        if (preg_match("/require(_once)?\\s[^;]*'page_init\\.php'\\s*;/s", $text) === 1) // Loads page_init.php, where the gate runs.
        {
            continue; // Covered.
        }

        if (preg_match("/require_once\\s[^;]*'test_gate_standalone\\.php'\\s*;/", $text) === 1) // Starts the application on a test copy.
        {
            continue; // Covered.
        }

        if ($file === 'Go2My.Link/public_html/install/index.php' && str_contains($text, 'g2ml_testGateCopyFor(') && str_contains($text, 'The installer does not run on a test copy.')) // The installer refuses on test copies.
        {
            continue; // Covered.
        }

        // The setup wizard (#383 W7a): on a test copy it offers only a global administrator's own sign-in, which is
        // stricter than the gate (the gate lets global administrators in too), and refuses everything else.
        if ($file === 'Go2My.Link/_admin/public_html/setup/index.php' && str_contains($text, 'g2ml_wizardIsTestCopy(') && str_contains($text, "\$g2mlSetupReason === 'test_copy'")) // The wizard's own test-copy rule.
        {
            continue; // Covered.
        }

        if (isset($wrappers[$file]) && str_contains($text, basename(dirname($wrappers[$file]))) && preg_match("/require(_once)?[^;]*'page_init\\.php'/s", (string) file_get_contents($web . '/' . $wrappers[$file])) === 1) // Runs a covered entry point.
        {
            continue; // Covered.
        }

        // A fragment that sends a direct request away before doing anything.
        if (g2mlGateUnit_guardComesFirst($text)) // The guard is its first code.
        {
            continue; // Covered: it only runs inside an entry point.
        }

        $uncovered[] = $file; // Not covered.
    }

    assert_same('', implode(', ', $uncovered), 'These public PHP files are not covered by the test-site gate: ' . implode(', ', $uncovered)); // Name each.
});

test('#357: page_init.php runs the gate last, unguarded, and the API key check uses it too', function (): void
{
    $web  = dirname(__DIR__, 2) . '/web'; // The site.
    $init = (string) file_get_contents($web . '/_includes/page_init.php'); // The start-up.

    assert_contains("require_once G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'test_gate.php';", $init); // Loaded.
    assert_false(str_contains($init, "file_exists(G2ML_FUNCTIONS . DIRECTORY_SEPARATOR . 'test_gate.php')"), 'a missing gate file must not be skipped'); // Not optional.

    $call    = strpos($init, "\ng2ml_testGateEnforce();"); // The call.
    $locale  = strpos($init, "\ndetectLocale();"); // The last step before it.
    $session = strpos($init, "\n    session_start();"); // The session.

    assert_true($call !== false && $locale !== false && $session !== false, 'the gate call or an earlier step is missing'); // All there.
    assert_true($call > $locale && $call > $session, 'the gate must run after the session and the words are ready'); // Order.

    $apiAuth = (string) file_get_contents($web . '/_functions/api_auth.php'); // The key check.
    assert_contains("require_once __DIR__ . DIRECTORY_SEPARATOR . 'test_gate.php';", $apiAuth); // Always loaded.
    assert_contains('if (!g2ml_testGateApiKeyAllowed((int) $row[\'userUID\']))', $apiAuth); // Applied to the key's owner.
});

test('#357: each web root\'s .htaccess holds the marker once, after the HTTPS redirect and before every other rule', function (): void
{
    $web = dirname(__DIR__, 2) . '/web'; // The site.

    foreach (['Go2My.Link/public_html', 'Go2My.Link/_admin/public_html', 'G2My.Link/public_html', 'Lnks.page/public_html'] as $root) // Each web root.
    {
        $lines  = explode("\n", (string) file_get_contents($web . '/' . $root . '/.htaccess')); // Its lines.
        $marker = array_keys($lines, '# G2ML-TEST-PASS-RULE', true); // Where the marker is.

        assert_same(1, count($marker), $root . ': the marker must appear exactly once'); // Once.

        $https = null; // The HTTPS redirect's line.
        $first = null; // The first other rule's line.

        foreach ($lines as $number => $line) // Each line.
        {
            if (str_starts_with($line, 'RewriteRule ^(.*)$ https://')) // The redirect.
            {
                $https = $number; // Found.
            }
            elseif ($first === null && (str_starts_with($line, 'RewriteRule ') || str_starts_with($line, 'RewriteCond ')) && $https !== null && !str_starts_with($line, 'RewriteCond %{HTTPS}')) // The next rule.
            {
                $first = $number; // Found.
            }
        }

        assert_true($https !== null && $https < $marker[0], $root . ': the marker must come after the HTTPS redirect'); // After it.
        assert_true($first === null || $marker[0] < $first, $root . ': the marker must come before every other rule'); // Before them.
    }
});

/**
 * Copy the four web roots' .htaccess files into a throwaway web/ folder.
 *
 * @return string  The folder.
 */
function g2mlGateUnit_fakeWeb(): string
{
    $fake = sys_get_temp_dir() . '/g2ml_pass357_' . bin2hex(random_bytes(6)); // A throwaway folder.

    foreach (['Go2My.Link/public_html', 'Go2My.Link/_admin/public_html', 'G2My.Link/public_html', 'Lnks.page/public_html'] as $root) // Each web root.
    {
        mkdir($fake . '/web/' . $root, 0700, true); // Its folder.
        copy(dirname(__DIR__, 2) . '/web/' . $root . '/.htaccess', $fake . '/web/' . $root . '/.htaccess'); // Its .htaccess.
    }

    return $fake; // The folder.
}

/**
 * Remove a folder and everything in it.
 *
 * @param  string $folder  The folder.
 * @return void
 */
function g2mlGateUnit_remove(string $folder): void
{
    $walker = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST); // Deepest first.

    foreach ($walker as $item) // Each entry.
    {
        if ($item->isDir()) // A folder.
        {
            rmdir((string) $item); // Remove it.
        }
        else
        {
            unlink((string) $item); // Remove the file.
        }
    }

    rmdir($folder); // The folder itself.
}

/**
 * Run scripts/test-copy-pass.sh and return its exit status.
 *
 * @param  string $channel  The copy.
 * @param  string $web      The web folder to change.
 * @param  string $pass     Where the code goes.
 * @return int
 */
function g2mlGateUnit_runPass(string $channel, string $web, string $pass): int
{
    $script = dirname(__DIR__, 2) . '/scripts/test-copy-pass.sh'; // The helper.
    $output = []; // Its words.
    exec('sh ' . escapeshellarg($script) . ' ' . escapeshellarg($channel) . ' ' . escapeshellarg($web) . ' ' . escapeshellarg($pass) . ' 2>&1', $output, $status); // Run it.

    return $status; // Its exit status.
}

test('#357: the upload never writes the static-file rule or the pass for the live copy', function (): void
{
    $fake = g2mlGateUnit_fakeWeb(); // A throwaway web/.

    try
    {
        $before = []; // Each file before.

        foreach (['Go2My.Link/public_html', 'Go2My.Link/_admin/public_html', 'G2My.Link/public_html', 'Lnks.page/public_html'] as $root) // Each web root.
        {
            $file          = $fake . '/web/' . $root . '/.htaccess'; // Its .htaccess.
            $before[$file] = (string) file_get_contents($file); // Its text.
        }

        assert_same(4, count($before), 'the four .htaccess files were not all copied'); // All four.
        assert_same(0, g2mlGateUnit_runPass('live', $fake . '/web', $fake . '/pass')); // It succeeds...
        assert_false(file_exists($fake . '/pass'), 'a pass file was written for the live copy'); // ...writing no code...

        foreach ($before as $file => $text) // ...and changing nothing.
        {
            assert_same($text, (string) file_get_contents($file), $file . ' changed for the live copy'); // Unchanged.
            assert_false(str_contains($text, 'G2ML_TEST_PASS_'), $file . ' already holds a rule'); // The repository has none.
        }
    }
    finally
    {
        g2mlGateUnit_remove($fake); // Tidy up.
    }
});

test('#357: for a test copy the upload writes the rule into all four web roots and a new code each time', function (): void
{
    $codes = []; // The code of each run.

    foreach (['alpha' => 'ALPHA', 'beta' => 'BETA', 'rc' => 'RC', 'alpha ' => 'ALPHA'] as $channel => $cookie) // Each test copy, alpha twice.
    {
        $fake = g2mlGateUnit_fakeWeb(); // A throwaway web/.

        try
        {
            assert_same(0, g2mlGateUnit_runPass(trim($channel), $fake . '/web', $fake . '/pass'), $channel); // It succeeds.
            $code = trim((string) file_get_contents($fake . '/pass')); // The code.
            assert_true(g2ml_testGatePassShapeOK($code), 'the code has the wrong shape: ' . $code); // 64 hexadecimal characters.
            $codes[] = $code; // Kept.

            foreach (['Go2My.Link/public_html', 'Go2My.Link/_admin/public_html', 'G2My.Link/public_html', 'Lnks.page/public_html'] as $root) // Each web root.
            {
                $text = (string) file_get_contents($fake . '/web/' . $root . '/.htaccess'); // Its text now.
                assert_false(str_contains($text, "\n# G2ML-TEST-PASS-RULE\n"), $root . ': the marker is still there'); // Replaced.
                assert_contains('RewriteCond %{HTTP_COOKIE} !(^|;\s*)G2ML_TEST_PASS_' . $cookie . '=' . $code . '(;|$)', $text, $root); // The cookie and code.
                assert_contains('RewriteCond %{REQUEST_URI} !^/\.well-known/', $text, $root); // .well-known stays open.
                assert_contains('RewriteCond %{REQUEST_FILENAME} !\.php$', $text, $root); // PHP is left to PHP.
                assert_contains("RewriteRule ^ - [F]\n", $text, $root); // Refused otherwise.
            }
        }
        finally
        {
            g2mlGateUnit_remove($fake); // Tidy up.
        }
    }

    assert_same(4, count(array_unique($codes)), 'each upload must get a new code'); // All different.
});

test('#357: a failed rule write stops the upload instead of leaving the test copy open', function (): void
{
    $fake = g2mlGateUnit_fakeWeb(); // A throwaway web/.

    try
    {
        unlink($fake . '/web/Lnks.page/public_html/.htaccess'); // One web root has no .htaccess.
        assert_same(1, g2mlGateUnit_runPass('beta', $fake . '/web', $fake . '/pass')); // Refused.
        assert_false(file_exists($fake . '/pass'), 'a pass file was written although the rule was not'); // No code.

        file_put_contents($fake . '/web/Lnks.page/public_html/.htaccess', "RewriteEngine On\n"); // One with no marker.
        assert_same(1, g2mlGateUnit_runPass('beta', $fake . '/web', $fake . '/pass')); // Refused.

        file_put_contents($fake . '/web/Lnks.page/public_html/.htaccess', "# G2ML-TEST-PASS-RULE\n# G2ML-TEST-PASS-RULE\n"); // Two markers.
        assert_same(1, g2mlGateUnit_runPass('beta', $fake . '/web', $fake . '/pass')); // Refused.
        assert_same(1, g2mlGateUnit_runPass('gamma', $fake . '/web', $fake . '/pass')); // An unknown copy.
        assert_false(file_exists($fake . '/pass'), 'a pass file was written by a refused run'); // Still no code.
    }
    finally
    {
        g2mlGateUnit_remove($fake); // Tidy up.
    }
});

test('#357: the upload script calls the helper for test copies only and sends the pass before any code', function (): void
{
    $script = (string) file_get_contents(dirname(__DIR__, 2) . '/scripts/sftp-deploy.sh'); // The upload.

    // The helper runs only inside the "not live" branch, and its failure stops the run.
    assert_true(preg_match('/if \[\[ "\$\{CHANNEL\}" != "live" \]\]\nthen\n(?:(?!\nfi\n).)*if ! sh scripts\/test-copy-pass\.sh "\$\{CHANNEL\}" "\$\{WORK\}\/web" "\$\{PASS_FILE\}"\n    then\n        fail /s', $script) === 1, 'the helper must run only for test copies, and stop the run when it fails'); // Guarded.
    assert_same(1, substr_count($script, 'scripts/test-copy-pass.sh "'), 'the helper must be called exactly once'); // Once.
    assert_contains('SOURCE="web"', $script); // The live copy uploads web/ itself.

    // The pass goes up before the mirrors.
    $put    = strpos($script, '-o \"${TARGET}/.g2ml-static-pass\"'); // The put.
    $mirror = strpos($script, 'mirror --reverse --verbose ${DRY}'); // The first mirror.
    assert_true($put !== false && $mirror !== false && $put < $mirror, 'the pass must be sent before any code'); // Order.

    // The mirrors read the prepared copy, and the existing excludes are all still there.
    assert_contains('\"${SOURCE}/\" \"${TARGET}\"', $script); // Whole copy.
    assert_contains('\"${SOURCE}/${folder}/\" \"${TARGET}/${folder}\"', $script); // Owned folders.

    foreach (["'(^|/)\\.g2ml-static-pass$'", "'(^|/)\\.g2ml-channel$'", "'auth_creds\\.php$'", "'(^|/)_auth_keys/'", "'(^|/)\\.well-known/.'", "'^(_sql/)?migrations_undo/'", "'\\.mmdb$'"] as $pattern) // Kept and new excludes.
    {
        assert_contains($pattern, $script, 'missing exclude ' . $pattern); // Present.
    }
});

test('#357: the pages that do not start the application do so on a test copy only', function (): void
{
    $web = dirname(__DIR__, 2) . '/web'; // The site.

    $pages = [ // Page => its site.
        'Go2My.Link/public_html/api/docs/index.php' => 'main', 'Go2My.Link/public_html/api/docs/swagger/index.php' => 'main',
        'Go2My.Link/public_html_landing/index.php' => 'main', 'G2My.Link/public_html_landing/index.php' => 'short',
        'Lnks.page/public_html_landing/index.php' => 'links',
    ];

    foreach ($pages as $page => $site) // Each page.
    {
        $text = (string) file_get_contents($web . '/' . $page); // Its source.
        assert_contains("\$g2mlGateSite = '" . $site . "';", $text, $page); // Says which site.
        assert_contains("'test_gate_standalone.php'; // The check.", $text, $page); // Runs the check.
    }

    $include = (string) file_get_contents($web . '/_includes/test_gate_standalone.php'); // The check.
    $branch  = strpos($include, 'PHP_SAPI) !== null) // A gated test copy.'); // Where the gated branch opens.
    $start   = strpos($include, "require_once __DIR__ . DIRECTORY_SEPARATOR . 'page_init.php';"); // The start-up.
    $end     = strpos($include, "\n}\n\nunset(\$g2mlGateHost);"); // Where it closes.

    assert_true($branch !== false && $start !== false && $end !== false && $branch < $start && $start < $end, 'page_init.php must be loaded only inside the gated branch'); // Live loads nothing.
    assert_same(1, substr_count($include, "'page_init.php'"), 'page_init.php must be loaded in one place'); // Once.
});
