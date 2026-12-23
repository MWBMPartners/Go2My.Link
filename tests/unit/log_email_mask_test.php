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
 * 🧪 Go2My.Link — E-mail addresses are masked in logs (#347)
 * ============================================================================
 *
 * Checks the masking in web/_functions/log_redaction.php, that account erasure
 * finds the masked form (and only the right person's), and that nothing writes
 * to the server's log without going through g2ml_serverLog().
 * ============================================================================
 */

require_once dirname(__DIR__, 2) . '/web/_functions/log_redaction.php'; // The code under test.
require_once dirname(__DIR__, 2) . '/web/_functions/data_rights.php'; // Erasure's search.

test('log e-mail masking (#347): the stand-in keeps the first letter or digit and domain and nothing else', function (): void
{
    $token = g2ml_maskedEmailToken('  Sample.Person@Example.COM '); // Capitals and spaces.

    assert_same(1, preg_match('/^\[email:s\*\*\*\(at\)example\.com:[0-9a-f]{24}\]$/D', $token), $token); // The shape.
    assert_same($token, g2ml_maskedEmailToken('sample.person@example.com'), 'The same address gives the same stand-in'); // Stable.
    assert_not_same($token, g2ml_maskedEmailToken('sample.persons@example.com'), 'Another address differs'); // Distinct.
    assert_not_same($token, g2ml_maskedEmailToken('sample.person@example.com', 'other key'), 'The key matters'); // Keyed.
    assert_same($token, g2ml_maskLogEmails($token), 'Masking twice changes nothing'); // Stable text.
    assert_same(1, preg_match('/^[\x20-\x7E]+$/D', g2ml_maskedEmailToken("\u{00E9}ric@b\u{00FC}cher.example")), 'Plain characters only'); // Searchable in any database.
});

test('log e-mail masking (#347): addresses are masked in text, quotes, web addresses and the %40 form', function (): void
{
    $token = g2ml_maskedEmailToken('bob@example.com'); // Expected stand-in.

    assert_same("Duplicate entry '" . $token . "' for key", g2ml_redactLogText("Duplicate entry 'bob@example.com' for key")); // Database error.
    assert_same('failed for ' . $token . '.', g2ml_redactLogText('failed for Bob@Example.com.')); // End of sentence.
    assert_same('/u/' . $token . '/x', g2ml_redactLogURL('/u/bob@example.com/x')); // In a path.
    assert_same('/u/' . $token, g2ml_redactLogURL('/u/bob%40example.com')); // Encoded in a path.
    assert_same('/p?utm_term=' . $token, g2ml_redactLogURL('/p?utm_term=bob%40example.com')); // Kept campaign value.
    assert_false(str_contains(g2ml_maskLogEmails('a=%22bob%2540example.com%22'), 'bob'), 'Encoded twice, in quotes'); // Nested.
    assert_same('no address @ here, logo@2 and user@localhost', g2ml_maskLogEmails('no address @ here, logo@2 and user@localhost')); // Not addresses.
});

test('log e-mail masking (#347): log details are masked at every depth, and tokens are never kept', function (): void
{
    $secret = str_repeat('ab12', 16); // Looks like a reset token.
    $data   = g2ml_redactLogData([
        'email'          => 'sam@example.org',
        'nested'         => ['recipient' => 'bob@example.com', 'note' => 'sent /reset-password?token=' . $secret],
        'trackingParams' => ['utm_term' => 'bob@example.com'],
        'attempts'       => 2,
    ]);
    $json = (string) json_encode($data); // As text.

    assert_same(g2ml_maskedEmailToken('sam@example.org'), $data['email'], 'A valid address is masked whole'); // Field rule.
    assert_same(g2ml_maskedEmailToken('bob@example.com'), $data['nested']['recipient']); // Nested.
    assert_same(g2ml_maskedEmailToken('bob@example.com'), $data['trackingParams']['utm_term']); // Campaign value.
    assert_false(str_contains($json, '@'), $json); // No address left.
    assert_false(str_contains($json, $secret), 'No token'); // No secret left.
    assert_same(2, $data['attempts']); // Numbers unchanged.
});

test('log e-mail masking (#348): nothing of a value that is not a valid address is kept under an address name', function (): void
{
    $typed = ['Secret-Passw0rd!', 'Pa55@word!', 'sam@localhost', 'bob@example.com and Secret-Passw0rd', 'Secret%40Passw0rd', '[email:Secret-Passw0rd']; // Typed into the wrong box.

    foreach (['email', 'recipient', 'senderEmail'] as $name) // Each address name.
    {
        foreach ($typed as $value) // Each value.
        {
            $data = g2ml_redactLogData([$name => $value]); // As the logger does it.
            assert_same('[not an email address]', $data[$name], $name . ': ' . $value); // The fixed marker only.
            assert_same($data, g2ml_redactLogData($data), 'Cleaning twice changes nothing'); // Stable.
        }
    }

    $token = g2ml_maskedEmailToken('bob@example.com'); // A stand-in made earlier.
    assert_same($token, g2ml_maskLogEmailField($token)); // Kept.
    assert_same('', g2ml_maskLogEmailField('')); // Nothing stays nothing.
});

test('form limits (#348): "limit reached" is recorded only when the answer is "limited"', function (): void
{
    $library = var_export(dirname(__DIR__, 2) . '/web/_functions/form_rate_limit.php', true); // The code under test.
    // Stand-ins for the database: the first window is full, and the second count fails when asked to.
    $standIns = 'function g2ml_getClientIP() { return "192.0.2.1"; }'
        . 'function g2ml_logRateLimitRefusal($k) { $GLOBALS["recorded"]++; }'
        . 'function dbSelectOne($sql, $types = "", $values = []) {'
        . ' if (str_contains($sql, "GET_LOCK")) { return ["gotLock" => 1]; }'
        . ' if (str_contains($sql, "RELEASE_LOCK")) { return ["released" => 1]; }'
        . ' if ($values[2] === 60) { return ["attemptCount" => 5]; }'
        . ' if ($GLOBALS["fail"]) { return false; }'
        . ' return ["attemptCount" => 0]; }';
    $run = '$GLOBALS["recorded"] = 0; $GLOBALS["fail"] = %s; $a = g2ml_formRateLimitReserve("contact", [60 => 1, 3600 => 10]);'
        . ' echo json_encode([$a["outcome"], $GLOBALS["recorded"]]);';

    foreach (['true' => ['unavailable', 0], 'false' => ['limited', 1]] as $fail => $expected) // Both answers.
    {
        $code   = 'define("ENCRYPTION_KEY_SECONDARY", "test"); ' . $standIns . ' require ' . $library . '; ' . sprintf($run, $fail); // A fresh process.
        $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1'); // Run it.
        assert_same($expected, json_decode($output, true), $output); // As expected.
    }
});

test('log e-mail masking (#347): erasure replaces this person\'s stand-in and nobody else\'s', function (): void
{
    $terms  = g2ml_erasureSearchTerms('bob@example.com'); // The person erased.
    $own    = g2ml_maskedEmailToken('bob@example.com'); // Theirs.
    $others = [g2ml_maskedEmailToken('jimbob@example.com'), g2ml_maskedEmailToken("o'bob@example.com"), g2ml_maskedEmailToken('bob@example.com.au'), g2ml_maskedEmailToken('b@example.com')]; // Look alike.

    assert_same('x[erased]y', g2ml_erasureScrubText('x' . $own . 'y', $terms), 'Theirs, wherever it sits'); // Found.
    assert_true(g2ml_erasureIsOwnSignedOutAction('login', (string) json_encode(['email' => $own]), 'bob@example.com'), 'Their own sign-in'); // Recognised.

    foreach ($others as $other) // Each look-alike.
    {
        assert_same($other, g2ml_erasureScrubText($other, $terms), 'Somebody else stays'); // Untouched.
        assert_false(g2ml_erasureIsOwnSignedOutAction('login', (string) json_encode(['email' => $other]), 'bob@example.com')); // Not theirs.
    }
});

test('log e-mail masking (#347): the server log line is masked', function (): void
{
    $file   = (string) tempnam(sys_get_temp_dir(), 'g2ml'); // Capture file.
    $before = (string) ini_get('error_log'); // Remember.
    ini_set('error_log', $file); // Send the log there.
    g2ml_serverLog('registerUser failed for email: bob@example.com'); // The line from the issue.
    ini_set('error_log', $before); // Put back.
    $written = (string) file_get_contents($file); // Read.
    unlink($file); // Tidy.

    assert_false(str_contains($written, 'bob@example.com'), $written); // Masked.
    assert_true(str_contains($written, g2ml_maskedEmailToken('bob@example.com')), $written); // Stand-in present.
});

test('log e-mail masking (#347): decoding never puts a control character into a log', function (): void
{
    $whole = g2ml_maskedEmailToken('bob%0Aevil@x.com'); // The encoded new line stays part of the name.

    assert_same($whole, g2ml_maskLogEmails('bob%0Aevil%40x.com'), 'Not split at the new line'); // One address.

    // Build several encoded line breaks and control characters, as they might arrive in a log line.
    $texts = [
        g2ml_maskLogEmails('bob%0D%0Afake%20line%40x.com'),
        g2ml_maskLogEmails('a%2500%40x.com%250Aforged'),
        g2ml_maskLogEmails('a%40x.com%E2%80%A8forged%C2%85'),
        (string) g2ml_redactLogURL('/u/x%0Aforged%00%40a.com'),
        (string) g2ml_redactLogURL('/u/bob@a.com%0Aforged'),
    ];

    foreach ($texts as $text) // Each result.
    {
        assert_same(0, preg_match('/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]|\xE2\x80[\xA8\xA9]/', $text), rawurlencode($text)); // None.
        assert_false(str_contains($text, 'bob@'), $text); // No address.
    }
});

test('log e-mail masking (#347): without a stable secret key there is no code, and erasure searches for none', function (): void
{
    $library = var_export(dirname(__DIR__, 2) . '/web/_functions/log_redaction.php', true); // The code under test.
    $report  = 'echo json_encode([g2ml_maskedEmailToken("bob@example.com"), g2ml_logEmailTokens("bob@example.com")]);'; // What the child says.
    $cases   = [
        'nothing set'   => '',
        'salt only'     => 'define("ENCRYPTION_SALT", "' . str_repeat('ab', 32) . '");',
        'example text'  => 'define("ENCRYPTION_KEY_SECONDARY", "CHANGE_ME_TO_ANOTHER_64_CHAR_HEX_STRING");',
        'blank'         => 'define("ENCRYPTION_KEY_SECONDARY", "");',
    ];

    foreach ($cases as $name => $setUp) // Each setting.
    {
        $code   = 'require ' . $library . '; ' . $setUp . $report; // A fresh process, so the constants can differ.
        $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1'); // Run it.
        assert_same(['[email:b***(at)example.com:nocode]', []], json_decode($output, true), $name . ': ' . $output); // No code.
    }

    $previous = 'define("G2ML_LOG_KEY_PREVIOUS", "old key");'; // Only an earlier key.
    $output   = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('require ' . $library . '; ' . $previous . $report) . ' 2>&1'); // Run it.
    assert_same(['[email:b***(at)example.com:nocode]', [g2ml_maskedEmailToken('bob@example.com', 'old key')]], json_decode($output, true), $output); // Searched, not written.
});

/**
 * Every PHP file of the application, as real pieces of code (no comments or
 * spaces), keyed by its path under web/.
 *
 * @return array<string, array<int, PhpToken>>
 */
function g2mlLogMaskTest_codeFiles(): array
{
    $web   = dirname(__DIR__, 2) . '/web'; // The application.
    $files = []; // Path => pieces.

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS)) as $file) // Every file.
    {
        if (substr($file->getFilename(), -4) !== '.php' || $file->getFilename() === 'log_redaction.php') // Not code to check.
        {
            continue; // Skip.
        }

        $tokens = PhpToken::tokenize((string) file_get_contents($file->getPathname())); // Real code only, not text.
        $files[substr($file->getPathname(), strlen($web) + 1)] = array_values(array_filter($tokens, function (PhpToken $token): bool
        {
            return !$token->isIgnorable(); // Drop comments and spaces.
        }));
    }

    return $files; // All of them.
}

/**
 * The entry points that write one fixed line with error_log() because nothing
 * is loaded yet, and the words that line must hold.
 *
 * @return array<string, string>
 */
function g2mlLogMaskTest_earlyLines(): array
{
    $missing = 'auth_creds.php not found'; // The usual words.

    return [
        'G2My.Link/public_html/index.php'                       => $missing,
        'Go2My.Link/public_html/index.php'                      => $missing,
        'Lnks.page/public_html/index.php'                       => $missing,
        'Go2My.Link/_admin/public_html/index.php'               => $missing,
        'Go2My.Link/_admin/public_html/cron.php'                => $missing,
        'Go2My.Link/_admin/public_html/analytics-export.php'    => $missing,
        'Go2My.Link/public_html/api/v1/index.php'               => $missing,
        'Go2My.Link/public_html/api/create/index.php'           => $missing,
        'Go2My.Link/_admin/public_html/api/consent/index.php'   => 'Cookie consent endpoint not found',
        'Go2My.Link/_admin/public_html/api/display/index.php'   => 'Display endpoint not found',
    ];
}

test('log e-mail masking (#347): error_log() is called directly only before the application is loaded', function (): void
{
    $allowed = g2mlLogMaskTest_earlyLines(); // The exceptions.
    $found   = []; // Offending calls.
    $used    = []; // Exceptions seen.

    foreach (g2mlLogMaskTest_codeFiles() as $path => $tokens) // Each file.
    {
        foreach ($tokens as $index => $token) // Each piece.
        {
            if (!$token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) || ltrim($token->text, '\\') !== 'error_log') // Not the call.
            {
                continue; // Next.
            }

            $argument = $tokens[$index + 2]->text; // The first piece of the message.

            if (isset($allowed[$path]) && !isset($used[$path]) && str_contains($argument, $allowed[$path])) // The one fixed line.
            {
                $used[$path] = true; // Once only.
                continue; // Allowed.
            }

            $found[] = $path . ':' . $token->line; // Note it.
        }
    }

    assert_same([], $found, 'Use g2ml_serverLog()'); // None.
    assert_same(count($allowed), count($used), 'Every listed exception still exists'); // No stale entry.
});

test('log e-mail masking (#347): no file calls a log_redaction.php function before loading it', function (): void
{
    $library = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/log_redaction.php'); // Where they are.
    preg_match_all('/^function (\w+)\(/m', $library, $matches); // Their names.
    assert_true(in_array('g2ml_serverLog', $matches[1], true), 'The names were read'); // Sanity.

    $found = []; // Offending calls.

    foreach (g2mlLogMaskTest_codeFiles() as $path => $tokens) // Each file.
    {
        $depth  = 0; // How many braces deep.
        $loaded = false; // Whether an earlier top-level line loads the functions.

        foreach ($tokens as $index => $token) // Each piece.
        {
            if ($token->text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) // A block opens.
            {
                $depth++; // Deeper.
            }
            elseif ($token->text === '}') // A block closes.
            {
                $depth--; // Shallower.
            }
            elseif ($depth === 0 && $token->is([T_REQUIRE, T_REQUIRE_ONCE])) // A load that always happens.
            {
                $statement = ''; // The whole line of code.

                for ($next = $index + 1; isset($tokens[$next]) && $tokens[$next]->text !== ';'; $next++) // To its end.
                {
                    $statement .= $tokens[$next]->text; // Gather it.
                }

                if (str_contains($statement, "'log_redaction.php'") || str_contains($statement, "'page_init.php'")) // Either brings them.
                {
                    $loaded = true; // From here on.
                }
            }
            elseif (!$loaded && $token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && in_array(ltrim($token->text, '\\'), $matches[1], true) && $tokens[$index + 1]->text === '(') // Called too soon.
            {
                $found[] = $path . ':' . $token->line . ' ' . $token->text; // Note it.
            }
        }
    }

    assert_same([], $found, 'require_once log_redaction.php (or page_init.php) at the top level first'); // None.
});

test('log e-mail masking (#347): every entry point survives a missing credentials file far enough to say so', function (): void
{
    $web  = dirname(__DIR__, 2) . '/web'; // The application.
    $copy = sys_get_temp_dir() . '/g2ml-nocreds-' . bin2hex(random_bytes(6)); // A copy with no credentials.

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS)) as $file) // Every file.
    {
        if (substr($file->getFilename(), -4) !== '.php' || $file->getFilename() === 'auth_creds.php') // Code only, no credentials.
        {
            continue; // Skip.
        }

        $target = $copy . substr($file->getPathname(), strlen($web)); // Its place in the copy.

        if (!is_dir(dirname($target))) // No folder yet.
        {
            mkdir(dirname($target), 0700, true); // Make it.
        }

        copy($file->getPathname(), $target); // Copy it.
    }

    try
    {
        // The dashboard's consent address reports the main site's file instead; run it last, without that file.
        foreach (g2mlLogMaskTest_earlyLines() as $path => $words) // Each entry point.
        {
            if ($words === 'Cookie consent endpoint not found') // The last one.
            {
                unlink($copy . '/Go2My.Link/public_html/api/consent/index.php'); // Make it missing.
            }

            if ($words === 'Display endpoint not found') // The same kind of address (#354).
            {
                unlink($copy . '/Go2My.Link/public_html/api/display/index.php'); // Make it missing.
            }

            $log     = $copy . '/server.log'; // Where the server's log goes.
            $command = escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d log_errors=1 -d error_log=' . escapeshellarg($log) . ' ' . escapeshellarg($copy . '/' . $path) . ' 2>&1'; // Run it.
            $output  = (string) shell_exec($command); // What it printed.
            $written = ''; // What it logged.

            if (is_file($log)) // It logged something.
            {
                $written = (string) file_get_contents($log); // Read it.
                unlink($log); // Fresh for the next one.
            }

            assert_contains($words, $written, $path . ': ' . $output); // It said what was wrong.
            assert_false(str_contains($written . $output, 'undefined function'), $path . ': ' . $written . $output); // And did not die on a missing function.
        }
    }
    finally
    {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($copy, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) // Inside out.
        {
            if ($item->isDir()) // A folder.
            {
                rmdir($item->getPathname()); // Remove.
            }
            else
            {
                unlink($item->getPathname()); // A file.
            }
        }

        rmdir($copy); // The copy itself.
    }
});
