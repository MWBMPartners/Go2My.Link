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
 * 🧪 Regression tests — direct-access guards compare paths, not names (#198)
 * ============================================================================
 *
 * Every library file in this codebase opens with a guard meant to send
 * somebody away if they point a browser straight at it: "if this file is the
 * one Apache is running, redirect and stop." The guard used to compare only
 * FILE NAMES (basename($_SERVER['SCRIPT_FILENAME']) === basename(__FILE__)).
 * That broke the moment a real endpoint happened to share a name with a
 * library — web/Go2My.Link/_admin/public_html/cron.php loading the library
 * web/_functions/cron.php is the case that was actually live: both files are
 * called "cron.php", so the guard decided the library was being opened
 * directly and redirected before the endpoint's job code ran. The
 * scheduled-jobs endpoint — GDPR account deletion (#163) and data retention
 * (#167) — was completely dead as a result.
 *
 * The fix compares the REAL, RESOLVED path (realpath()) instead of the bare
 * name, so two different files that merely share a name are told apart.
 *
 * WHY A CHILD PROCESS IS THE ONLY MEANINGFUL PROOF
 *
 * When the guard fires it calls exit, which stops everything after the
 * require and ends the process with status 0. The test therefore runs the
 * require in a child process and looks for a marker printed after it: the
 * marker appears only if the guard let execution continue.
 *
 * WHAT THIS FILE CANNOT DO
 *
 * It cannot exercise the guard as PHP-FPM or Apache's mod_php would run it —
 * only what a bare `php <script>` CLI invocation with SCRIPT_FILENAME forced
 * by hand reproduces. It also does not run when the CLI's exec() is
 * disabled; that condition is reported as SKIPPED rather than silently
 * passed or silently failed.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.0.0 — Launch Hardening (#198)
 * ============================================================================
 */

declare(strict_types=1);

// ============================================================================
// 🧰 Helpers
// ============================================================================

/**
 * Runs a short, throwaway PHP script in a brand-new child process and
 * returns its combined stdout+stderr together with its real exit code.
 *
 * A child process is needed because when the guard fires it calls exit,
 * which would end the whole test run.
 *
 * @param  string $scriptBody  PHP code (no opening "<?php" tag) to run.
 * @return array{output: string, exitCode: int}
 */
function g2ml_directAccessGuard_runChildScript(string $scriptBody): array
{
    $script = '<?php' . "\n" . 'declare(strict_types=1);' . "\n" . $scriptBody;

    // Make a temporary file to hold the script.
    $tempFile = tempnam(sys_get_temp_dir(), 'g2ml_guard_');

    // Give up with an error result when the temporary file could not be made.
    if ($tempFile === false)
    {
        return array(
            'output'   => '',
            'exitCode' => -1,
        );
    }

    // Write the script to the file; remove the file afterwards whatever happens.
    try
    {
        file_put_contents($tempFile, $script);

        // Build the command that runs the script with this PHP, with errors included in the output.
        $command     = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tempFile) . ' 2>&1';
        $outputLines = array();
        $exitCode    = -1;

        // Run the command and keep its output lines and exit code.
        exec($command, $outputLines, $exitCode);

        // Give back the output as one text and the exit code.
        return array(
            'output'   => implode("\n", $outputLines),
            'exitCode' => $exitCode,
        );
    }
    finally
    {
        unlink($tempFile);
    }
}

/**
 * Whether this PHP environment can shell out via exec(). Some hosts disable
 * it; when they do, function_exists() returns false for it, which is the
 * standard, documented way to detect a disabled function without relying on
 * parsing php.ini's disable_functions string by hand.
 *
 * @return bool
 */
function g2ml_directAccessGuard_execAvailable(): bool
{
    return function_exists('exec');
}

// ============================================================================
// (a) Static check — the old name-only guard must be gone everywhere under
//     web/, except the vendored _libraries folders (root and per-component),
//     which this codebase does not own and does not guard.
// ============================================================================

// Test: direct-access guard: no file under web/ outside _libraries uses the old basename()-only comparison (#198)
test('direct-access guard: no file under web/ outside _libraries uses the old basename()-only comparison (#198)', function (): void
{
    $webRoot   = dirname(__DIR__, 2) . '/web';
    $offenders = array();

    // The old guard's text can sit in a file's raw bytes two different ways.
    // Most files carry it as ordinary PHP code, where $_SERVER is a bare
    // dollar sign. setup/install_steps.php's two auth_creds.php templates instead
    // build the guard inside a heredoc that writes another PHP file to
    // disk, where the dollar has to be escaped with a backslash or the
    // heredoc would try to interpolate $_SERVER itself — so the raw bytes
    // there read basename(\$_SERVER[...], not basename($_SERVER[...]. Both
    // forms are checked, so the old guard cannot come back inside a heredoc
    // template unnoticed.
    $offendingPatterns = array(
        "basename(\$_SERVER['SCRIPT_FILENAME']",
        'basename(\\$_SERVER[\'SCRIPT_FILENAME\']',
    );

    // Walk through every folder under the web root.
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($webRoot, FilesystemIterator::SKIP_DOTS)
    );

    // Skip anything that is not a PHP file.
    foreach ($iterator as $fileInfo)
    {
        if ($fileInfo->getExtension() !== 'php')
        {
            continue;
        }

        // Take the full path of the file.
        $path = $fileInfo->getPathname();

        // Skip the copied libraries.
        if (str_contains($path, '_libraries'))
        {
            continue;
        }

        // Read the file.
        $contents = file_get_contents($path);

        // Skip a file that could not be read.
        if ($contents === false)
        {
            continue;
        }

        // Record the file when it still holds one of the old-style guard patterns.
        foreach ($offendingPatterns as $offendingPattern)
        {
            if (str_contains($contents, $offendingPattern))
            {
                $offenders[] = $path;
                break;
            }
        }
    }

    // Fail and list the files that still use the old guard.
    assert_true(
        count($offenders) === 0,
        'Old-style basename()-only guard still present in: ' . implode(', ', $offenders)
    );
});

// ============================================================================
// (b) + (c) — web/_functions/cron.php versus the admin cron endpoint, the
//     case that was actually live and broken (#198's own repro).
// ============================================================================

// Test: direct-access guard: web/_functions/cron.php runs past its guard when the admin cron endpoint is the running script
test('direct-access guard: web/_functions/cron.php runs past its guard when the admin cron endpoint is the running script', function (): void
{
    if (!g2ml_directAccessGuard_execAvailable())
    {
        echo 'SKIPPED: exec disabled' . PHP_EOL;
        return;
    }

    // Find the library file and the admin endpoint file.
    $libraryPath  = dirname(__DIR__, 2) . '/web/_functions/cron.php';
    $endpointPath = dirname(__DIR__, 2) . '/web/Go2My.Link/_admin/public_html/cron.php';

    // Build a script that sets the running file to the admin endpoint, loads the library, then prints a marker.
    $scriptBody  = '$_SERVER[\'SCRIPT_FILENAME\'] = ' . var_export($endpointPath, true) . ';' . "\n";
    $scriptBody .= 'require ' . var_export($libraryPath, true) . ';' . "\n";
    $scriptBody .= 'echo \'AFTER_REQUIRE_OK\';' . "\n";

    // Run the script in a child process.
    $result = g2ml_directAccessGuard_runChildScript($scriptBody);

    // Check the marker was printed, so the guard let the load through.
    assert_contains(
        'AFTER_REQUIRE_OK',
        $result['output'],
        'Requiring cron.php with SCRIPT_FILENAME set to the admin endpoint must reach the line after the require — output was: ' . $result['output']
    );
});

// Test: direct-access guard: web/_functions/cron.php still stops when it is itself the running script
test('direct-access guard: web/_functions/cron.php still stops when it is itself the running script', function (): void
{
    if (!g2ml_directAccessGuard_execAvailable())
    {
        echo 'SKIPPED: exec disabled' . PHP_EOL;
        return;
    }

    // Find the library file.
    $libraryPath = dirname(__DIR__, 2) . '/web/_functions/cron.php';

    // Build a script that sets the running file to the library itself, loads it, then prints a marker.
    $scriptBody  = '$_SERVER[\'SCRIPT_FILENAME\'] = ' . var_export($libraryPath, true) . ';' . "\n";
    $scriptBody .= 'require ' . var_export($libraryPath, true) . ';' . "\n";
    $scriptBody .= 'echo \'AFTER_REQUIRE_OK\';' . "\n";

    // Run the script in a child process.
    $result = g2ml_directAccessGuard_runChildScript($scriptBody);

    // Check the marker was not printed, so the guard stopped the direct open.
    assert_false(
        str_contains($result['output'], 'AFTER_REQUIRE_OK'),
        'cron.php opened directly (SCRIPT_FILENAME pointing at itself) must still be stopped by the guard — output was: ' . $result['output']
    );
});

// ============================================================================
// (d) — web/_functions/analytics.php versus the API handler that shares its
//     name (identified in #198 as one rename away from the same failure,
//     though never actually reachable that way — the handler is only ever
//     loaded through api/v1/index.php, never served directly by Apache).
// ============================================================================

// Test: direct-access guard: web/_functions/analytics.php runs past its guard when the API analytics handler is the running script
test('direct-access guard: web/_functions/analytics.php runs past its guard when the API analytics handler is the running script', function (): void
{
    if (!g2ml_directAccessGuard_execAvailable())
    {
        echo 'SKIPPED: exec disabled' . PHP_EOL;
        return;
    }

    // Find the library file and the API handler file.
    $libraryPath = dirname(__DIR__, 2) . '/web/_functions/analytics.php';
    $handlerPath = dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/api/v1/handlers/analytics.php';

    // Build a script that sets the running file to the API handler, loads the library, then prints a marker.
    $scriptBody  = '$_SERVER[\'SCRIPT_FILENAME\'] = ' . var_export($handlerPath, true) . ';' . "\n";
    $scriptBody .= 'require ' . var_export($libraryPath, true) . ';' . "\n";
    $scriptBody .= 'echo \'AFTER_REQUIRE_OK\';' . "\n";

    // Run the script in a child process.
    $result = g2ml_directAccessGuard_runChildScript($scriptBody);

    // Check the marker was printed, so the guard let the load through.
    assert_contains(
        'AFTER_REQUIRE_OK',
        $result['output'],
        'Requiring analytics.php with SCRIPT_FILENAME set to the API handler must reach the line after the require — output was: ' . $result['output']
    );
});

// ============================================================================
// (e) — every function file under web/_functions/ (subfolders included) carries
//     the direct-access guard, so a new file cannot be added without one (#313).
// ============================================================================

/**
 * Says whether a PHP file carries the direct-access guard. Looking for the
 * words alone is not enough: a comment, or a text that writes another PHP file
 * (a heredoc), would satisfy that. So the file is read as PHP tokens (the
 * pieces PHP splits code into), comments and heredoc text are thrown away, and
 * what is left must hold both:
 *
 *   - a read of $_SERVER['SCRIPT_FILENAME'], and
 *   - an "if" block at the start of a line that compares a path with
 *     realpath(__FILE__) using === and ends the script with exit.
 *
 * 📖 Reference: https://www.php.net/manual/en/function.token-get-all.php
 *
 * @param  string $path  The file to check.
 * @return bool          True when the file holds the guard.
 */
function g2ml_directAccessGuard_fileHasGuard(string $path): bool
{
    // Read the whole file; a file that cannot be read cannot be shown to have the guard.
    $contents = file_get_contents($path);

    // An unreadable file is reported as having no guard.
    if ($contents === false)
    {
        return false;
    }

    // Rebuild the code here without comments or heredoc text.
    $code = '';

    // Go through every piece of the file.
    foreach (token_get_all($contents) as $token)
    {
        // A single character such as "{" arrives as plain text.
        if (!is_array($token))
        {
            $code .= $token;
            continue;
        }

        // Leave out comments and the text inside heredocs and double-quoted strings.
        if (in_array($token[0], array(T_COMMENT, T_DOC_COMMENT, T_ENCAPSED_AND_WHITESPACE), true))
        {
            continue;
        }

        // Keep everything else as written.
        $code .= $token[1];
    }

    // The guard must read the running script's path.
    if (!str_contains($code, "\$_SERVER['SCRIPT_FILENAME']"))
    {
        return false;
    }

    // And must stop the script when that path is this file's own path.
    return preg_match('/^if \([^\n{]*===\s*realpath\(__FILE__\)\)\s*\{[^{}]*\bexit;\s*\}/m', $code) === 1;
}

/**
 * Lists every PHP file under web/_functions/, at any depth, as paths relative
 * to that folder (for example "setup/backup.php"), in sorted order.
 *
 * @param  string $functionsRoot  The web/_functions folder.
 * @return array<int, string>     The relative paths.
 */
function g2ml_directAccessGuard_listFunctionFiles(string $functionsRoot): array
{
    // Collect the files here, as relative paths.
    $found = array();

    // Walk every folder under the root, skipping the dot entries.
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($functionsRoot, FilesystemIterator::SKIP_DOTS)
    );

    // Keep only the PHP files, and make each path relative to the root.
    foreach ($iterator as $fileInfo)
    {
        // Skip anything that is not a PHP file.
        if ($fileInfo->getExtension() !== 'php')
        {
            continue;
        }

        // Cut the root folder off the front of the full path.
        $found[] = ltrim(substr($fileInfo->getPathname(), strlen(rtrim($functionsRoot, '/\\'))), '/\\');
    }

    // Sort, so the result and any failure message are always in the same order.
    sort($found);

    return $found;
}

/**
 * Files that are meant to run when opened directly in a browser. None today:
 * every file in web/_functions is a library that other code loads. If one is
 * ever added, it goes here with a plain-English reason, and it is exempt from
 * the guard check.
 *
 * @var array<string, string>  Relative path => reason.
 */
$g2mlDirectAccessGuardRunsDirectly = array();

/**
 * Files known to lack the guard. Each is listed with its reason and is allowed
 * to stay unguarded for now, so the check can still run for every other file.
 * None today. An entry must be removed as soon as its guard is added, or its
 * file is gone; the test below fails otherwise.
 *
 * @var array<string, string>  Relative path => reason.
 */
$g2mlDirectAccessGuardKnownGaps = array();

/**
 * Says which known-gap entries are out of date: the file no longer exists, or
 * it now has the guard.
 *
 * @param  string                $root       The folder the paths are relative to.
 * @param  array<string, string> $knownGaps  Relative path => reason.
 * @return array<int, string>                The out-of-date paths.
 */
function g2ml_directAccessGuard_staleKnownGaps(string $root, array $knownGaps): array
{
    // Collect the out-of-date entries here.
    $stale = array();

    // Check each listed file.
    foreach (array_keys($knownGaps) as $relativePath)
    {
        // The full path of the listed file.
        $path = $root . DIRECTORY_SEPARATOR . $relativePath;

        // A listed file that is gone must be taken off the list.
        if (!is_file($path))
        {
            $stale[] = $relativePath;
            continue;
        }

        // So must one that now has the guard.
        if (g2ml_directAccessGuard_fileHasGuard($path))
        {
            $stale[] = $relativePath;
        }
    }

    return $stale;
}

// Test: direct-access guard: every PHP file under web/_functions/, subfolders included, has the guard, except the listed known gaps (#313)
test('direct-access guard: every PHP file under web/_functions/, subfolders included, has the guard, except the listed known gaps (#313)', function () use ($g2mlDirectAccessGuardRunsDirectly, $g2mlDirectAccessGuardKnownGaps): void
{
    // The folder to check, found from this test file's own location.
    $functionsRoot = dirname(__DIR__, 2) . '/web/_functions';

    // The files with no guard that are not on either allow-list.
    $missing = array();

    // Check each PHP file under the folder.
    foreach (g2ml_directAccessGuard_listFunctionFiles($functionsRoot) as $relativePath)
    {
        // Files meant to run directly, and known gaps, are exempt here.
        if (array_key_exists($relativePath, $g2mlDirectAccessGuardRunsDirectly))
        {
            continue;
        }
        if (array_key_exists($relativePath, $g2mlDirectAccessGuardKnownGaps))
        {
            continue;
        }

        // Record the file when it has no guard.
        if (!g2ml_directAccessGuard_fileHasGuard($functionsRoot . DIRECTORY_SEPARATOR . $relativePath))
        {
            $missing[] = $relativePath;
        }
    }

    // Fail, naming every file without the guard.
    assert_true(
        count($missing) === 0,
        'These files under web/_functions/ have no direct-access guard: ' . implode(', ', $missing)
    );
});

// Test: direct-access guard: a file listed as a known gap must still exist and still lack the guard (#313)
test('direct-access guard: a file listed as a known gap must still exist and still lack the guard, so the list never goes stale (#313)', function () use ($g2mlDirectAccessGuardKnownGaps): void
{
    // The folder to check, found from this test file's own location.
    $functionsRoot = dirname(__DIR__, 2) . '/web/_functions';

    // Entries whose file is gone or now guarded.
    $stale = g2ml_directAccessGuard_staleKnownGaps($functionsRoot, $g2mlDirectAccessGuardKnownGaps);

    // Fail, naming each file that should be removed from the list.
    assert_true(
        count($stale) === 0,
        'These files are gone or now have the guard, so remove them from the known-gap list: ' . implode(', ', $stale)
    );

    // Prove both kinds of out-of-date entry are caught, using made-up entries.
    $madeUp = array(
        'no_such_file.php' => 'Made up: this file does not exist.',
        'url_ascii.php'    => 'Made up: this file has the guard.',
    );

    // Both made-up entries must come back as out of date.
    assert_true(
        g2ml_directAccessGuard_staleKnownGaps($functionsRoot, $madeUp) === array('no_such_file.php', 'url_ascii.php'),
        'A known-gap entry for a missing or guarded file must be reported as stale.'
    );
});

// Test: direct-access guard: a copy of a guarded file with its guard removed is flagged by the check (#313)
test('direct-access guard: a copy of a guarded file with its guard removed is flagged by the check (#313)', function (): void
{
    // Real guarded files, used as the starting points for the copies.
    $guardedFiles = array('url_ascii.php', 'setup/install_steps.php');

    // Check each one in turn.
    foreach ($guardedFiles as $relativePath)
    {
        // The full path of the real file.
        $guardedPath = dirname(__DIR__, 2) . '/web/_functions/' . $relativePath;

        // The real file must pass the check, or the check itself is broken.
        assert_true(g2ml_directAccessGuard_fileHasGuard($guardedPath), $relativePath . ' should carry the guard.');

        // Read the real file and cut the real guard block out of the copy.
        $contents = (string) file_get_contents($guardedPath);
        $copyText = (string) preg_replace('/^if \([^\n]*=== realpath\(__FILE__\)\)[^\n]*\n\{.*?^\}[^\n]*\n/ms', '', $contents, 1);

        // The copy must differ, or nothing was removed and the check below proves nothing.
        assert_true($copyText !== $contents, 'No guard block was removed from the copy of ' . $relativePath . '.');

        // Write the copy to a temporary file, removed again whatever happens.
        $copyPath = tempnam(sys_get_temp_dir(), 'g2ml_guard_copy_');

        // Give up with a clear failure when the temporary file could not be made.
        if ($copyPath === false)
        {
            assert_true(false, 'Could not make a temporary file for the copy.');
            return;
        }

        // Write the copy, check it, and remove the copy afterwards.
        try
        {
            file_put_contents($copyPath, $copyText);

            // The copy without the guard block must be flagged.
            assert_false(g2ml_directAccessGuard_fileHasGuard($copyPath), 'A copy of ' . $relativePath . ' with its guard removed was not flagged.');
        }
        finally
        {
            unlink($copyPath);
        }
    }
});

// ============================================================================
// (f) — files in any _includes folder under web/ that only define functions
//     need the guard too (#313).
// ============================================================================

/**
 * Says whether a PHP file only defines functions. The rule: it declares at
 * least one function, prints no HTML, and everything outside the function
 * bodies is a require or include, declare, const or define(), or part of the
 * direct-access guard itself (a statement naming $g2mlGuard... or
 * SCRIPT_FILENAME). Any other statement means the file also does work when
 * loaded, such as a page or a page set-up file.
 *
 * @param  string $contents  The file's PHP code.
 * @return bool              True when the file only defines functions.
 */
function g2ml_directAccessGuard_onlyDefinesFunctions(string $contents): bool
{
    // The pieces PHP splits the code into.
    $tokens = token_get_all($contents);

    // How many functions were seen, and the statements found outside them.
    $functionCount = 0;
    $statements    = array();

    // The statement being collected, and how many braces are open inside it.
    $statement = '';
    $depth     = 0;

    // True while inside a function declared at the top level.
    $inFunction = false;

    // Go through every piece of the file.
    foreach ($tokens as $token)
    {
        // Split the token into its kind and its text.
        if (is_array($token))
        {
            $kind = $token[0];
            $text = $token[1];
        }
        else
        {
            $kind = null;
            $text = $token;
        }

        // Comments and tags are not statements.
        if (in_array($kind, array(T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG), true))
        {
            continue;
        }

        // Any visible text outside PHP tags means the file prints a page.
        if ($kind === T_INLINE_HTML)
        {
            if (trim($text) !== '')
            {
                return false;
            }
            continue;
        }

        // A "function" word at the top level starts a function declaration.
        if ($kind === T_FUNCTION && $depth === 0 && trim($statement) === '')
        {
            $inFunction = true;
            $functionCount++;
        }

        // Keep the text of the current statement.
        $statement .= $text;

        // Count opening braces, including the two kinds used inside strings.
        if ($text === '{' || $kind === T_CURLY_OPEN || $kind === T_DOLLAR_OPEN_CURLY_BRACES)
        {
            $depth++;
            continue;
        }

        // A closing brace that returns to the top level ends a block.
        if ($text === '}')
        {
            $depth--;

            if ($depth === 0)
            {
                // A finished function is dropped; any other block is kept.
                if (!$inFunction)
                {
                    $statements[] = trim($statement);
                }
                $inFunction = false;
                $statement  = '';
            }
            continue;
        }

        // A semicolon at the top level ends a simple statement.
        if ($text === ';' && $depth === 0)
        {
            $statements[] = trim($statement);
            $statement    = '';
        }
    }

    // A file with no functions is not a library of functions.
    if ($functionCount === 0)
    {
        return false;
    }

    // Every statement outside the functions must be of an allowed kind.
    foreach ($statements as $found)
    {
        // Loading other files, declarations and constants only define things.
        if (preg_match('/^(require|require_once|include|include_once|declare|const|define)\b/', $found) === 1)
        {
            continue;
        }

        // The guard's own statements.
        if (str_contains($found, '$g2mlGuard') || str_contains($found, 'SCRIPT_FILENAME'))
        {
            continue;
        }

        // Any other statement means the file does work when loaded.
        return false;
    }

    return true;
}

// Test: direct-access guard: every file in an _includes folder under web/ that only defines functions has the guard (#313)
test('direct-access guard: every file in an _includes folder under web/ that only defines functions has the guard (#313)', function (): void
{
    // The web folder, found from this test file's own location.
    $webRoot = dirname(__DIR__, 2) . '/web';

    // The function-only files found, and those of them with no guard.
    $checked = array();
    $missing = array();

    // Look at every PHP file under web/.
    foreach (g2ml_directAccessGuard_listFunctionFiles($webRoot) as $relativePath)
    {
        // Use forward slashes so the folder test works everywhere.
        $normalised = '/' . str_replace('\\', '/', $relativePath);

        // Only files in an _includes folder, and never the copied libraries.
        if (!str_contains($normalised, '/_includes/') || str_contains($normalised, '_libraries'))
        {
            continue;
        }

        // The full path of the file.
        $path = $webRoot . DIRECTORY_SEPARATOR . $relativePath;

        // Skip files that do more than define functions.
        if (!g2ml_directAccessGuard_onlyDefinesFunctions((string) file_get_contents($path)))
        {
            continue;
        }

        // Count it, so the test can show it checked something.
        $checked[] = $relativePath;

        // Record the file when it has no guard.
        if (!g2ml_directAccessGuard_fileHasGuard($path))
        {
            $missing[] = $relativePath;
        }
    }

    // The rule must match at least one real file, or it is checking nothing.
    assert_true(count($checked) > 0, 'No function-only file was found in any _includes folder.');

    // Fail, naming every file without the guard.
    assert_true(
        count($missing) === 0,
        'These function-only files in _includes folders have no direct-access guard: ' . implode(', ', $missing)
    );
});

// Test: direct-access guard: the "only defines functions" rule tells a function library from a file that does work (#313)
test('direct-access guard: the "only defines functions" rule tells a function library from a file that does work (#313)', function (): void
{
    // A file that only loads another file and declares a function.
    $library = "<?php\nrequire_once 'a.php';\nfunction g2mlExample(): string\n{\n    return 'x';\n}\n";

    // The library must be recognised.
    assert_true(g2ml_directAccessGuard_onlyDefinesFunctions($library), 'A function library was not recognised.');

    // The same file with a statement that does work when loaded.
    assert_false(g2ml_directAccessGuard_onlyDefinesFunctions($library . "g2mlExample();\n"), 'A file that calls a function was treated as a library.');
});
