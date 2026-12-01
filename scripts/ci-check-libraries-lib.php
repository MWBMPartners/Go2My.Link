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
 * 📚 The checks on the copied libraries (#341) — functions only
 * ============================================================================
 *
 * The project has no Composer or npm list, so Dependabot and "npm audit" see
 * none of the libraries copied into web/. They are listed, with a SHA-256
 * fingerprint for each file, in .github/lint/copied-libraries.json. These
 * functions compare that list with the files, and ask the public OSV database
 * (https://google.github.io/osv.dev/post-v1-querybatch/) about each version.
 * scripts/ci-check-libraries.php runs them.
 *
 * @package    Go2My.Link
 * @since      #341
 * ============================================================================
 */

declare(strict_types=1);

/**
 * Every file inside a "vendor" or "_libraries" folder under web/, as paths
 * from the repository root with forward slashes. The empty .gitkeep markers
 * and the folder's own README.md are not libraries and are left out, and so are
 * the downloaded files git ignores there: the GeoLite2 database (*.mmdb, from
 * scripts/fetch-geoip.sh) and the .DS_Store files macOS makes.
 *
 * @param  string $root The repository root.
 * @return array<int, string>
 */
function g2mlLibraries_files(string $root): array
{
    $found = array(); // The paths collected so far.
    $walker = new RecursiveIteratorIterator( // Walks every folder below web/.
        new RecursiveDirectoryIterator($root . DIRECTORY_SEPARATOR . 'web', FilesystemIterator::SKIP_DOTS) // Without "." and "..".
    );

    foreach ($walker as $entry) // One file at a time.
    {
        $path = str_replace(DIRECTORY_SEPARATOR, '/', substr($entry->getPathname(), strlen($root) + 1)); // From the root.

        if (preg_match('#(^|/)(vendor|_libraries)/#', $path) !== 1) // Not a copied library.
        {
            continue; // Next file.
        }

        if (str_ends_with($path, '.mmdb')) // A downloaded database, never committed (.gitignore).
        {
            continue; // Next file.
        }

        if (basename($path) === '.gitkeep' || basename($path) === '.DS_Store' || $path === 'web/_libraries/README.md') // Markers and notes.
        {
            continue; // Next file.
        }

        $found[] = $path; // A library file.
    }

    sort($found); // The same order every run.

    return $found; // All of them.
}

/**
 * Compare the list with the files on disk.
 *
 * @param  string               $root The repository root.
 * @param  array<string, mixed> $list The decoded list.
 * @return array<int, string>   One sentence per problem; empty when all is well.
 */
function g2mlLibraries_problems(string $root, array $list): array
{
    $problems = array(); // What is wrong.
    $listed = array(); // Every file the list names.

    if (!isset($list['libraries']) || !is_array($list['libraries']) || count($list['libraries']) === 0) // Nothing to check against.
    {
        return array('The list names no libraries.'); // Never a quiet pass.
    }

    foreach ($list['libraries'] as $library) // Each library.
    {
        if (!isset($library['name'], $library['ecosystem'], $library['version'])) // The parts the vulnerability query needs.
        {
            $problems[] = 'An entry lacks a name, ecosystem or version.'; // Say so.
            continue; // Next entry.
        }

        if (!isset($library['files'])) // A library inside a bundle has no files of its own.
        {
            continue; // Next entry.
        }

        foreach ($library['files'] as $path => $expected) // Each of its files.
        {
            $listed[$path] = true; // Remember that it is listed.
            $full = $root . DIRECTORY_SEPARATOR . $path; // Where it should be.

            if (!is_file($full)) // Gone or renamed.
            {
                $problems[] = 'Listed but not there: ' . $path; // Say so.
                continue; // Next file.
            }

            if (hash_file('sha256', $full) !== $expected) // https://www.php.net/manual/en/function.hash-file.php
            {
                $problems[] = 'Changed since it was listed (update its version and fingerprint): ' . $path; // Say so.
            }
        }
    }

    foreach (g2mlLibraries_files($root) as $path) // The other direction.
    {
        if (!isset($listed[$path])) // A library file nobody listed.
        {
            $problems[] = 'Not listed: ' . $path; // Say so.
        }
    }

    return $problems; // Everything found.
}

/**
 * The question to send to OSV: one query per listed library.
 *
 * @param  array<string, mixed> $list The decoded list.
 * @return array{queries: array<int, array<string, mixed>>}
 */
function g2mlLibraries_query(array $list): array
{
    $queries = array(); // One per library.

    foreach ($list['libraries'] as $library) // In the list's order.
    {
        $queries[] = array( // OSV's own shape.
            'package' => array('ecosystem' => $library['ecosystem'], 'name' => $library['name']), // Which package.
            'version' => $library['version'], // Which version.
        );
    }

    return array('queries' => $queries); // The whole question.
}

/**
 * Read OSV's answer. Returns null when the answer is not one result per query,
 * so that a broken answer is never read as "no problems".
 *
 * @param  array<string, mixed> $list   The decoded list.
 * @param  mixed                $answer The decoded answer.
 * @return array<int, string>|null      One line per library with known faults.
 */
function g2mlLibraries_findings(array $list, mixed $answer): ?array
{
    if (!is_array($answer) || !isset($answer['results']) || !is_array($answer['results'])) // Not an answer.
    {
        return null; // Cannot tell.
    }

    if (count($answer['results']) !== count($list['libraries'])) // Results come back in query order.
    {
        return null; // Cannot match them up.
    }

    $lines = array(); // The findings.

    foreach (array_values($list['libraries']) as $number => $library) // The same order as the query.
    {
        if (!isset($answer['results'][$number]) || !is_array($answer['results'][$number])) // A missing result.
        {
            return null; // Cannot tell.
        }

        if (!isset($answer['results'][$number]['vulns'])) // OSV leaves the key out when it knows nothing.
        {
            continue; // Nothing known.
        }

        $identifiers = array(); // The advisory numbers.

        foreach ($answer['results'][$number]['vulns'] as $fault) // Each advisory.
        {
            $identifiers[] = (string) $fault['id']; // For example "GHSA-...".
        }

        $lines[] = $library['name'] . ' ' . $library['version'] . ': ' . implode(', ', $identifiers); // One line.
    }

    return $lines; // May be empty.
}
