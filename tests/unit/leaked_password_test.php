<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * ============================================================================
 * 🧪 Unit test — new passwords against leaked passwords (#351, D-120)
 * ============================================================================
 *
 * The service is never contacted: a stand-in answers for it. The real fetching
 * code is tried only against a server on this machine.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @author     MWBM Partners Ltd (MWservices)
 * @since      v1.0.0 — Launch (#351)
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/leaked_password.php';

// The SHA-1 of "password" is 5BAA61E4C9B93F3F0682250B6CF8331B7EE68FD8, split
// here as the check splits it.
const G2ML_LEAKTEST_PREFIX = '5BAA6';
const G2ML_LEAKTEST_SUFFIX = '1E4C9B93F3F0682250B6CF8331B7EE68FD8';

/**
 * Run a test body with a stand-in service, then put the usual one back.
 *
 * @param  string|false $reply  What the stand-in answers.
 * @param  callable     $body   Given the list of addresses asked, by reference.
 * @return void
 */
function g2mlLeakTest_with(string|false $reply, callable $body): void
{
    $usual = $GLOBALS['g2ml_leaked_password_transport']; // The stand-in from bootstrap.php.
    $asked = []; // The addresses asked.

    $GLOBALS['g2ml_leaked_password_transport'] = function (string $url) use (&$asked, $reply): string|false
    {
        $asked[] = $url; // Note it.

        return $reply; // Answer.
    };

    $logFile  = (string) tempnam(sys_get_temp_dir(), 'g2mlleak'); // Where log lines go meanwhile.
    $previous = ini_set('error_log', $logFile); // Catch them.

    try
    {
        $body($asked, $logFile); // The test itself.
    }
    finally
    {
        $GLOBALS['g2ml_leaked_password_transport'] = $usual; // Put it back.
        ini_set('error_log', (string) $previous); // And the log.
        unlink($logFile); // Remove the file.
    }
}

test('#351: tests start with a stand-in, so none contacts the leaked password service', function (): void
{
    assert_true(is_callable($GLOBALS['g2ml_leaked_password_transport'])); // Set by bootstrap.php.
    assert_same('clear', g2ml_leakedPasswordLookup('password')); // It lists nothing.
});

test('#351: only the first five characters are sent, and a listed password is found', function (): void
{
    $reply = str_repeat('A', 35) . ":4\r\n" . G2ML_LEAKTEST_SUFFIX . ":12\r\n"; // Ours is on the list.

    g2mlLeakTest_with($reply, function (array &$asked): void
    {
        assert_same('listed', g2ml_leakedPasswordLookup('password')); // Found.
        assert_same(['https://api.pwnedpasswords.com/range/' . G2ML_LEAKTEST_PREFIX], $asked); // Nothing else.
    });
});

test('#351: padding lines with a count of 0 and other passwords are not a match', function (): void
{
    assert_same('clear', g2ml_leakedPasswordReadAnswer(G2ML_LEAKTEST_SUFFIX . ':0', G2ML_LEAKTEST_SUFFIX)); // Padding.
    assert_same('clear', g2ml_leakedPasswordReadAnswer(G2ML_LEAKTEST_SUFFIX . ':000', G2ML_LEAKTEST_SUFFIX)); // Still none.
    assert_same('clear', g2ml_leakedPasswordReadAnswer(str_repeat('B', 35) . ':9', G2ML_LEAKTEST_SUFFIX)); // Another.
    assert_same('listed', g2ml_leakedPasswordReadAnswer(strtolower(G2ML_LEAKTEST_SUFFIX) . ":10\n", G2ML_LEAKTEST_SUFFIX)); // Either case.
});

test('#351: no answer or an odd answer accepts the password and logs nothing secret', function (): void
{
    $odd = [false, '', '<html>busy</html>', G2ML_LEAKTEST_SUFFIX . ":3\r\n<oops>", str_repeat('A', 34) . ':1']; // Each way.

    foreach ($odd as $reply)
    {
        g2mlLeakTest_with($reply, function (array &$asked, string $logFile): void
        {
            assert_same('unavailable', g2ml_leakedPasswordLookup('password')); // Cannot say.

            $log = (string) file_get_contents($logFile); // What was written.

            assert_contains('leaked password check', $log); // Noted.
            assert_contains('accepted without it', $log); // And what happened.
            assert_same(0, preg_match('/5BAA6|1E4C9|\/range\//i', $log), 'The log must hold no part of the hash'); // Nothing secret.
        });
    }
});

test('#351: the switch is on unless a "no" value is stored', function (): void
{
    foreach ([null, true, '1', 'true', 'YES', 'on'] as $on)
    {
        assert_true(g2ml_leakedPasswordSettingIsOn($on)); // Checks.
    }

    foreach ([false, '0', 'false', 'no', 'off', ''] as $off)
    {
        assert_false(g2ml_leakedPasswordSettingIsOn($off)); // Does not.
    }
});

/**
 * Serve one prepared answer from this machine and fetch it with the real code.
 *
 * @param  string $send     The PHP that answers the connection in $c.
 * @param  float  $timeout  The time the fetch is given.
 * @return array{0: string|false, 1: float}  The result, and the seconds taken.
 */
function g2mlLeakTest_fetchLocal(string $send, float $timeout): array
{
    $script = '$s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false), "\n"; fflush(STDOUT);'
        . ' $c = stream_socket_accept($s, 10); $request = ""; while (!str_contains($request, "\r\n\r\n")) { $request .= fread($c, 4096); } '
        . $send; // A tiny one-answer server.

    $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes); // Start it.

    try
    {
        $address = trim((string) fgets($pipes[1])); // Where it listens.
        $started = microtime(true); // Time it.
        $result  = g2ml_leakedPasswordHttpGet('http://' . $address . '/', $timeout); // The real code.

        return [$result, microtime(true) - $started]; // What happened.
    }
    finally
    {
        proc_terminate($process); // Stop the server.
        fclose($pipes[1]); // Its output.
        fclose($pipes[2]); // Its errors.
        proc_close($process); // Clear it away.
    }
}

test('#351: the fetch returns a 200 body, and nothing for an error or a redirect', function (): void
{
    [$body] = g2mlLeakTest_fetchLocal('fwrite($c, "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\nthe-body"); fclose($c);', 3.0); // Good.
    assert_same('the-body', $body); // Read whole.

    foreach (['503 Service Unavailable', '429 Too Many Requests', '302 Found'] as $status)
    {
        [$result] = g2mlLeakTest_fetchLocal('fwrite($c, "HTTP/1.1 ' . $status . '\r\nLocation: http://127.0.0.1:1/\r\nConnection: close\r\n\r\nx"); fclose($c);', 3.0); // Not a list.
        assert_same(false, $result, $status); // No answer.
    }
});

test('#351: a silent or trickling service is given up on in time', function (): void
{
    $ways = [ // Each way of being slow.
        'silent'           => 'sleep(8);', // Never answers.
        'trickling answer' => 'fwrite($c, "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\n"); for ($i = 0; $i < 40; $i++) { fwrite($c, "x"); usleep(200000); }', // A little at a time.
        'trickling header' => 'fwrite($c, "HTTP/1.1 200 OK\r\n"); for ($i = 0; $i < 40; $i++) { fwrite($c, "X-A: b\r\n"); usleep(200000); }', // Headers that never end.
    ];

    foreach ($ways as $name => $send)
    {
        [$result, $seconds] = g2mlLeakTest_fetchLocal($send, 1.0); // One second allowed.
        assert_same(false, $result, $name); // Given up.
        assert_true($seconds < 2.5, $name . ' took ' . $seconds . ' seconds'); // In time.
    }
});

test('#351: too many headers, a cut-short answer, pieces, or too much are refused', function (): void
{
    $ways = [ // Each unusable answer.
        'huge headers'  => 'fwrite($c, "HTTP/1.1 200 OK\r\nX-A: " . str_repeat("a", 20000) . "\r\n\r\nbody"); fclose($c);', // Finished, but too big.
        'endless line'  => 'fwrite($c, "HTTP/1.1 200 OK\r\nX-A: " . str_repeat("a", 40000)); sleep(2);', // Never finished.
        'cut short'     => 'fwrite($c, "HTTP/1.1 200 OK\r\nContent-Length: 100\r\n\r\nshort"); fclose($c);', // Less than said.
        'in pieces'     => 'fwrite($c, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n4\r\nbody\r\n0\r\n\r\n"); fclose($c);', // Not asked for.
        'over a megabyte' => 'fwrite($c, "HTTP/1.1 200 OK\r\n\r\n"); for ($i = 0; $i < 200; $i++) { if (@fwrite($c, str_repeat("a", 8192)) === false) { break; } } fclose($c);', // Too big.
        'no headers'    => 'fclose($c);', // Closed at once.
    ];

    foreach ($ways as $name => $send)
    {
        [$result] = g2mlLeakTest_fetchLocal($send, 3.0); // Try it.
        assert_same(false, $result, $name); // Refused.
    }

    [$good] = g2mlLeakTest_fetchLocal('fwrite($c, "HTTP/1.0 200 OK\r\nContent-Length: 20000\r\n\r\n" . str_repeat("a", 20000)); fclose($c);', 3.0); // A long, whole one.
    assert_same(20000, strlen((string) $good)); // Read in full.
});

test('#351: once the stated number of bytes has arrived, the connection is not waited for', function (): void
{
    [$body, $seconds] = g2mlLeakTest_fetchLocal('fwrite($c, "HTTP/1.0 200 OK\r\nContent-Length: 4\r\n\r\nbody"); sleep(8);', 3.0); // Left open.
    assert_same('body', $body); // Read whole.
    assert_true($seconds < 2.0, 'It took ' . $seconds . ' seconds'); // Without waiting out the limit.

    [$empty] = g2mlLeakTest_fetchLocal('fwrite($c, "HTTP/1.0 200 OK\r\nContent-Length: 0\r\n\r\n"); sleep(8);', 3.0); // Nothing to come.
    assert_same('', $empty); // Read as empty, which is then not a list.
});

test('#351: a host that switches off a needed function gets no answer, not a stopped page', function (): void
{
    $file = dirname(__DIR__, 2) . '/web/_functions/leaked_password.php'; // The check.

    foreach (['gethostbynamel', 'stream_context_create', 'stream_socket_client', 'stream_set_blocking', 'stream_socket_enable_crypto', 'stream_select'] as $name)
    {
        $script  = 'require ' . var_export($file, true) . '; var_export(g2ml_leakedPasswordHttpGet("https://127.0.0.1:1/", 1.0));'; // Ask.
        $command = escapeshellarg(PHP_BINARY) . ' -d disable_functions=' . $name . ' -r ' . escapeshellarg($script) . ' 2>&1'; // With one off.

        assert_same('false', trim((string) shell_exec($command)), $name); // No answer, and nothing else printed.
    }
});

test('#351: over an encrypted connection the answer is read, and an untrusted certificate is refused', function (): void
{
    $key  = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]); // A throwaway key.
    $csr  = openssl_csr_new(['commonName' => '127.0.0.1'], $key, ['digest_alg' => 'sha256']); // For this machine.
    $cert = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']); // Signed by itself.
    openssl_x509_export($cert, $certText); // As text.
    openssl_pkey_export($key, $keyText); // As text.
    $certFile = (string) tempnam(sys_get_temp_dir(), 'g2mlcert'); // What the fetch trusts.
    $pairFile = (string) tempnam(sys_get_temp_dir(), 'g2mlpair'); // What the server holds.
    file_put_contents($certFile, $certText); // Written.
    file_put_contents($pairFile, $certText . $keyText); // Written.

    $script = '$x = stream_context_create(["ssl" => ["local_cert" => ' . var_export($pairFile, true) . ']]);'
        . ' $s = stream_socket_server("tcp://127.0.0.1:0", $n, $m, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $x); echo stream_socket_get_name($s, false), "\n"; fflush(STDOUT);'
        . ' for ($i = 0; $i < 2; $i++) { $c = stream_socket_accept($s, 10); if (@stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) { fclose($c); continue; }'
        . ' $r = ""; while (!str_contains($r, "\r\n\r\n")) { $p = fread($c, 4096); if ($p === "" || $p === false) { break; } $r .= $p; }'
        . ' fwrite($c, "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\nsecret-body"); fclose($c); }'; // Two connections.

    $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes); // Start it.

    try
    {
        $address = trim((string) fgets($pipes[1])); // Where it listens.

        assert_same(false, g2ml_leakedPasswordHttpGet('https://' . $address . '/', 3.0)); // Not trusted.
        assert_same('secret-body', g2ml_leakedPasswordHttpGet('https://' . $address . '/', 3.0, $certFile)); // Trusted.
    }
    finally
    {
        proc_terminate($process); // Stop the server.
        fclose($pipes[1]); // Its output.
        fclose($pipes[2]); // Its errors.
        proc_close($process); // Clear it away.
        unlink($certFile); // Remove.
        unlink($pairFile); // Remove.
    }
});

test('#351: every place that sets a new password asks, and sign-in does not', function (): void
{
    $root = dirname(__DIR__, 2) . '/web/'; // The site.
    $auth = (string) file_get_contents($root . '_functions/auth.php'); // The account functions.

    foreach (['registerUser' => true, 'resetPassword' => true, 'changePassword' => true, 'loginUser' => false] as $name => $asks)
    {
        $start = strpos($auth, "\nfunction " . $name . '('); // Where it begins.
        assert_true($start !== false, $name); // It exists.
        $end  = strpos($auth, "\n}\n", (int) $start); // Where it ends.
        $text = substr($auth, (int) $start, (int) $end - (int) $start); // The whole function.

        assert_same($asks, str_contains($text, 'g2ml_newPasswordLeakError('), $name); // As it should be.
    }

    assert_contains('g2ml_installLeakedPasswordError(', (string) file_get_contents($root . '_functions/setup/install_screens.php')); // The setup wizard too.

    // A new file that hashes a password must be looked at, and added here.
    $hashers = []; // Files that make a password hash.

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file)
    {
        $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root))); // Its place under web/.

        if (str_ends_with($path, '.php') && !str_contains($path, 'vendor/') && preg_match('/(g2ml_hashPassword|password_hash)\(/', (string) file_get_contents($file->getPathname())) === 1)
        {
            $hashers[] = $path; // Note it.
        }
    }

    sort($hashers); // A steady order.
    assert_same(['_functions/auth.php', '_functions/security.php', '_functions/setup/install_steps.php'], $hashers); // Only these.
});

test('#351: seed 135 holds the switch (on) and the words written in the code', function (): void
{
    $root    = dirname(__DIR__, 2) . '/web/'; // The site.
    $seed    = (string) file_get_contents($root . '_sql/seeds/135_leaked_password_check.sql'); // The seed.
    $check   = (string) file_get_contents($root . '_functions/leaked_password.php'); // The refusal.
    $privacy = (string) file_get_contents($root . 'Go2My.Link/public_html/pages/legal/privacy/index.php'); // The policy.

    assert_contains("('security.password_leak_check', 'System', NULL, '1', '1'", $seed); // On.

    foreach (['password.error_leaked' => $check, 'legal.privacy_s5_leaked' => $privacy] as $key => $source)
    {
        assert_same(1, preg_match("/\\('en-GB', '" . preg_quote($key, '/') . "', '((?:[^']|'')*)'/", $seed, $inSeed), $key); // Seeded.
        assert_same(1, preg_match("/g2ml_words\\('" . preg_quote($key, '/') . "', '((?:[^'\\\\]|\\\\.)*)'\\)/", $source, $inCode), $key); // Used.
        assert_same(str_replace("''", "'", $inSeed[1]), stripslashes($inCode[1]), $key); // The same words.
    }
});

test('#351: a request run through the wizard test harness never reaches the real leaked password service', function (): void
{
    require_once dirname(__DIR__) . '/setup_wizard_harness.php'; // The harness the wizard tests use.

    if (!g2ml_swh_available()) // No way to start the child process.
    {
        echo "  SKIPPED LOUDLY: shell_exec() is not available, so the harness was not run\n";
        return;
    }

    $copy = g2ml_swh_make(); // A copy laid out like the server.

    try
    {
        // A page that asks for a list the way the wizard does, and prints the answer.
        $probe = $copy['base'] . '/probe.php'; // Its file.
        file_put_contents($probe, "<?php\nrequire_once " . var_export($copy['root'] . '/_functions/leaked_password.php', true) . ";\n"
            . "\$answer = g2ml_leakedPasswordFetch('00000');\n"
            . "echo '[probe=' . (is_string(\$answer) ? \$answer : 'NO ANSWER') . ']';\n"); // Written.
        $copy['page'] = $probe; // Run that instead of the setup page.

        $reply = g2ml_swh_request($copy); // One request through the wrapper.

        // The stand-in's one padding line. The real service, or no answer, would read differently.
        assert_contains('[probe=' . str_repeat('0', 35) . ':0]', $reply['body'], 'The harness child process used something other than the stand-in: ' . $reply['body']);
    }
    finally
    {
        g2ml_swh_remove($copy['base']); // Clear it away.
    }
});
