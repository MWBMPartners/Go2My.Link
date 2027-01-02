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
 * Says whether a PHP file carries the direct-access guard. The guard compares
 * the running script's path with this file's own path, so a file that has it
 * must mention both SCRIPT_FILENAME and __FILE__.
 *
 * @param  string $path  The file to check.
 * @return bool          True when the file holds the guard words.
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

    // Both words are needed: the server's script path and this file's own path.
    return str_contains($contents, 'SCRIPT_FILENAME') && str_contains($contents, '__FILE__');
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
 * Files known to lack the guard, as found by #313. Each is listed with its
 * reason and is allowed to stay unguarded for now, so the check can still run
 * for every other file. An entry must be removed as soon as its guard is added;
 * the test below fails if a listed file has gained the guard.
 *
 * @var array<string, string>  Relative path => reason.
 */
$g2mlDirectAccessGuardKnownGaps = array(
    'form_refill.php' => 'Found by #313: this file has no direct-access guard, so opening it directly would run its code rather than stop. Not yet decided whether to add one; reported to the owner.',
);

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

// Test: direct-access guard: a file listed as a known gap must still lack the guard, so the list never goes stale (#313)
test('direct-access guard: a file listed as a known gap must still lack the guard, so the list never goes stale (#313)', function () use ($g2mlDirectAccessGuardKnownGaps): void
{
    // The folder to check, found from this test file's own location.
    $functionsRoot = dirname(__DIR__, 2) . '/web/_functions';

    // Files that have since gained the guard, and so must leave the list.
    $stale = array();

    // Check each listed file.
    foreach (array_keys($g2mlDirectAccessGuardKnownGaps) as $relativePath)
    {
        // A listed file that now has the guard must be taken off the list.
        if (g2ml_directAccessGuard_fileHasGuard($functionsRoot . DIRECTORY_SEPARATOR . $relativePath))
        {
            $stale[] = $relativePath;
        }
    }

    // Fail, naming each file that should be removed from the list.
    assert_true(
        count($stale) === 0,
        'These files now have the guard, so remove them from the known-gap list: ' . implode(', ', $stale)
    );
});

// Test: direct-access guard: a copy of a guarded file with its guard removed is flagged by the check (#313)
test('direct-access guard: a copy of a guarded file with its guard removed is flagged by the check (#313)', function (): void
{
    // The real guarded file, used as the starting point for the copy.
    $guardedPath = dirname(__DIR__, 2) . '/web/_functions/url_ascii.php';

    // The real file must pass the check, or the check itself is broken.
    assert_true(g2ml_directAccessGuard_fileHasGuard($guardedPath), 'url_ascii.php should carry the guard.');

    // Read the real file and take the guard words out of the copy.
    $contents = (string) file_get_contents($guardedPath);
    $copyText = str_replace('SCRIPT_FILENAME', 'REMOVED_GUARD_WORD', $contents);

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

        // The copy without the guard words must be flagged.
        assert_false(g2ml_directAccessGuard_fileHasGuard($copyPath), 'A copy with its guard removed was not flagged.');
    }
    finally
    {
        unlink($copyPath);
    }
});
