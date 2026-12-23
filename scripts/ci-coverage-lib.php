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
 * 📏 Coverage of changed lines (#341) — functions only
 * ============================================================================
 *
 * "Coverage" is the share of lines the tests actually ran. The standing rule
 * asks for at least 80% of the lines a change adds or alters. Only PHP under
 * web/ is measured: not JavaScript, not SQL, not the copied libraries.
 *
 * Used by scripts/ci-coverage-prepend.php (recording) and
 * scripts/ci-coverage.php (the report).
 *
 * @package    Go2My.Link
 * @since      #341
 * ============================================================================
 */

declare(strict_types=1);

/**
 * Whether a repository path is a PHP file whose coverage is measured.
 *
 * @param  string $path From the repository root, with forward slashes.
 * @return bool
 */
function g2mlCoverage_isMeasured(string $path): bool
{
    if (!str_starts_with($path, 'web/') || !str_ends_with($path, '.php')) // Only the site's PHP.
    {
        return false; // Not measured.
    }

    return preg_match('#(^|/)(vendor|_libraries)/#', $path) !== 1; // Copied libraries are not measured.
}

/**
 * Turn PCOV's result (full path => line => count) into repository paths. A path
 * is cut at its last "/web/", and kept only when the repository holds an
 * identical file there.
 *
 * @param  array<string, array<int, int>> $collected From \pcov\collect().
 * @param  string                         $root      The repository root.
 * @return array<string, array<int, int>> Line => 1 when run, 0 when not.
 */
function g2mlCoverage_mapToRepository(array $collected, string $root): array
{
    $kept = array(); // The result.

    foreach ($collected as $file => $lines) // Each file PCOV saw.
    {
        $slashed = str_replace(DIRECTORY_SEPARATOR, '/', $file); // One kind of slash.
        $at = strrpos($slashed, '/web/'); // Where the web folder begins.

        if ($at === false) // Not part of a web folder.
        {
            continue; // Next file.
        }

        $relative = substr($slashed, $at + 1); // For example "web/_functions/auth.php".
        $own = $root . DIRECTORY_SEPARATOR . $relative; // The repository's file.

        if (!g2mlCoverage_isMeasured($relative) || !is_file($own) || !is_file($file)) // Nothing to match.
        {
            continue; // Next file.
        }

        if ($file !== $own && md5_file($file) !== md5_file($own)) // A copy a test has altered.
        {
            continue; // Its line numbers may differ.
        }

        foreach ($lines as $line => $count) // Each line that can run.
        {
            $run = 0; // Not run, unless the count says so.

            if ($count > 0) // PCOV gives -1 for a line that did not run.
            {
                $run = 1; // Run.
            }

            if (!isset($kept[$relative][$line]) || $run === 1) // Run once anywhere counts.
            {
                $kept[$relative][$line] = $run; // Record it.
            }
        }
    }

    return $kept; // Repository paths only.
}

/**
 * Save one process's recorded lines in the data folder.
 *
 * The file is written under a ".part" name first and then renamed. Tests stop
 * some of their web servers part-way, and a process stopped while writing could
 * leave half a ".json" file, which would make the whole report unreadable. The
 * report reads only ".json" files, so half a file is never read.
 * https://www.php.net/manual/en/function.rename.php
 *
 * @param  string                         $folder Where the data goes.
 * @param  array<string, array<int, int>> $kept   From g2mlCoverage_mapToRepository().
 * @return bool True when the file is in place; false when the data could not be
 *              turned into JSON or could not be written.
 */
function g2mlCoverage_save(string $folder, array $kept): bool
{
    $name = $folder . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16)); // A new name each time.
    $text = json_encode($kept); // The recorded lines.

    if ($text === false) // For example a file name that is not valid UTF-8.
    {
        return false; // Nothing is written.
    }

    if (file_put_contents($name . '.part', $text) !== strlen($text)) // Not all of it was written.
    {
        return false; // Leave the part file, which is never read.
    }

    return rename($name . '.part', $name . '.json'); // Appear all at once.
}

/**
 * The lines a diff adds or alters, read from "git diff --unified=0" output.
 * https://git-scm.com/docs/git-diff#_generating_patch_text_with_p
 *
 * @param  string $diff The diff text.
 * @return array<string, array<int, int>> File => the new line numbers.
 */
function g2mlCoverage_changedLines(string $diff): array
{
    $changed = array(); // The result.
    $file = ''; // The file the next hunks belong to.
    $inHeader = false; // Between "diff --git" and the first hunk.

    foreach (explode("\n", $diff) as $line) // One line of the diff at a time.
    {
        if (str_starts_with($line, 'diff --git ')) // A new file begins.
        {
            $inHeader = true; // Its names follow.
            $file = ''; // Not known yet.
            continue; // Next line.
        }

        if ($inHeader && str_starts_with($line, '+++ b/')) // The new name. An added line of text cannot be mistaken for it here.
        {
            $file = rtrim(substr($line, 6), "\t"); // Git adds a tab after a name with a space.
            continue; // Next line.
        }

        $matches = array(); // The hunk's numbers.

        if (preg_match('/^@@ -\S+ \+(\d+)(?:,(\d+))? @@/', $line, $matches) !== 1) // Not a hunk heading.
        {
            continue; // Next line.
        }

        $inHeader = false; // The header is over.
        $count = 1; // A heading without a count means one line.

        if (isset($matches[2])) // A count was given.
        {
            $count = (int) $matches[2]; // Zero for a pure removal.
        }

        if ($file === '' || !g2mlCoverage_isMeasured($file)) // Not a measured file.
        {
            continue; // Next line.
        }

        for ($i = 0; $i < $count; $i++) // Each new line number.
        {
            $changed[$file][] = (int) $matches[1] + $i; // Record it.
        }
    }

    return $changed; // All the changed lines.
}

/**
 * The lines of a PHP text that hold code, for a file that no test loaded: any
 * line with something other than blanks, comments, braces and punctuation. This
 * is rougher than PCOV's own list and tends to count more lines.
 * https://www.php.net/manual/en/class.phptoken.php
 *
 * @param  string $code The file's text.
 * @return array<int, bool> Line number => true.
 */
function g2mlCoverage_codeLines(string $code): array
{
    $lines = array(); // The result.
    $ignored = array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG, T_INLINE_HTML); // Never counted.

    foreach (PhpToken::tokenize($code) as $token) // Each piece of the file.
    {
        if ($token->is($ignored) || strlen($token->text) === 1 && str_contains('{}()[];,', $token->text)) // Not code by itself.
        {
            continue; // Next piece.
        }

        $last = $token->line + substr_count(rtrim($token->text), "\n"); // A long string covers several lines.

        for ($line = $token->line; $line <= $last; $line++) // Each of them.
        {
            $lines[$line] = true; // Holds code.
        }
    }

    return $lines; // The code lines.
}

/**
 * Compare the changed lines with the lines the tests ran.
 *
 * @param  array<string, array<int, int>> $changed From g2mlCoverage_changedLines().
 * @param  array<string, array<int, int>> $run     File => line => 1 or 0.
 * @param  string                         $root    The repository root.
 * @return array{covered: int, total: int, missed: array<string, array<int, int>>}
 */
function g2mlCoverage_report(array $changed, array $run, string $root): array
{
    $report = array('covered' => 0, 'total' => 0, 'missed' => array()); // Nothing counted yet.

    foreach ($changed as $file => $lines) // Each changed file.
    {
        if (isset($run[$file])) // At least one test loaded it.
        {
            $canRun = $run[$file]; // PCOV's own list of lines.
        }
        else // No test loaded it.
        {
            $canRun = array(); // Build the list from the text.

            foreach (array_keys(g2mlCoverage_codeLines((string) file_get_contents($root . DIRECTORY_SEPARATOR . $file))) as $line) // Each code line.
            {
                $canRun[$line] = 0; // Not run.
            }
        }

        foreach ($lines as $line) // Each changed line.
        {
            if (!isset($canRun[$line])) // A comment, a blank or a brace.
            {
                continue; // Not counted.
            }

            $report['total']++; // A line that should be tested.

            if ($canRun[$line] === 1) // It ran.
            {
                $report['covered']++; // Count it.
            }
            else // It did not.
            {
                $report['missed'][$file][] = $line; // Remember where.
            }
        }
    }

    return $report; // The totals.
}
