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

    foreach (g2mlLibraries_code($list) as $library) // In the list's order, code only.
    {
        $queries[] = array( // OSV's own shape.
            'package' => array('ecosystem' => $library['ecosystem'], 'name' => $library['name']), // Which package.
            'version' => $library['version'], // Which version.
        );
    }

    return array('queries' => $queries); // The whole question.
}

/**
 * The entries that are code. An entry marked "kind": "data" (such as the
 * GeoLite2 database) is not a package, so the vulnerability database is not
 * asked about it.
 *
 * @param  array<string, mixed> $list The decoded list.
 * @return array<int, array<string, mixed>>
 */
function g2mlLibraries_code(array $list): array
{
    $code = array(); // The code entries.

    foreach ($list['libraries'] as $library) // Each entry.
    {
        if (isset($library['kind']) && $library['kind'] === 'data') // Not a package.
        {
            continue; // Leave it out.
        }

        $code[] = $library; // Keep it.
    }

    return $code; // In the list's order.
}

/**
 * The licences B14 approves without asking (.llm-rules/standards/B14-licences.md).
 *
 * @return array<int, string>
 */
function g2mlLibraries_approvedLicences(): array
{
    return array('MIT', 'BSD-2-Clause', 'BSD-3-Clause', 'Apache-2.0', 'ISC', 'Zlib', 'Unlicense', 'CC0-1.0'); // The approved set.
}

/**
 * The licence check (B14). Fails when an entry has no licence, when a licence is
 * not approved and the entry names no owner decision, or when the notices file
 * does not name the entry and its version on one line.
 *
 * A licence written "A AND B" needs every part approved (or a decision).
 *
 * @param  array<string, mixed> $list    The decoded list.
 * @param  string               $notices The text of THIRD-PARTY-NOTICES.md.
 * @return array<int, string>   One sentence per problem; empty when all is well.
 */
function g2mlLibraries_licenceProblems(array $list, string $notices): array
{
    $problems = array(); // What is wrong.

    if (!isset($list['libraries']) || !is_array($list['libraries']) || count($list['libraries']) === 0) // Nothing to check.
    {
        return array('The list names no libraries.'); // Never a quiet pass.
    }

    if (trim($notices) === '') // Missing or empty file.
    {
        $problems[] = 'THIRD-PARTY-NOTICES.md is missing or empty.'; // Say so.
    }

    foreach ($list['libraries'] as $library) // Each entry.
    {
        $name = '(no name)'; // For the messages, unless the entry has one.

        if (isset($library['name'])) // It has a name.
        {
            $name = (string) $library['name']; // Use it.
        }

        $version = ''; // For the messages, unless the entry has one.

        if (isset($library['version'])) // It has a version.
        {
            $version = (string) $library['version']; // Use it.
        }
        $label = $name . ' ' . $version; // Name and version.

        if (!isset($library['licence']) || trim((string) $library['licence']) === '') // No licence written down.
        {
            $problems[] = 'No licence is recorded for ' . $label; // Say so.
        }
        else // A licence is there.
        {
            $unapproved = false; // Whether any part is off the approved list.

            foreach (explode(' AND ', (string) $library['licence']) as $part) // Each part.
            {
                if (!in_array(trim($part), g2mlLibraries_approvedLicences(), true)) // Not approved.
                {
                    $unapproved = true; // Note it.
                }
            }

            if ($unapproved && (!isset($library['decision']) || preg_match('/^D-[0-9]+$/', (string) $library['decision']) !== 1)) // No decision to point to.
            {
                $problems[] = 'The licence ' . $library['licence'] . ' of ' . $label . ' is not approved and no decision number is recorded'; // Say so.
            }
        }

        if (trim($notices) !== '' && $version !== '') // The notices file can be searched.
        {
            $named = false; // Whether one line holds both the name and the version.

            foreach (explode("\n", $notices) as $line) // Each line.
            {
                if (str_contains($line, $name) && str_contains($line, $version)) // Both on the line.
                {
                    $named = true; // Found.
                    break; // No need to look further.
                }
            }

            if (!$named) // Not in the notices.
            {
                $problems[] = 'THIRD-PARTY-NOTICES.md does not name ' . $label; // Say so.
            }
        }
    }

    return $problems; // Everything found.
}

/**
 * Every library link in some text: jsDelivr (cdn.jsdelivr.net/npm/name@version)
 * and cdnjs (cdnjs.cloudflare.com/ajax/libs/name/version).
 *
 * @param  string $text The text of a file.
 * @return array<int, array{0: string, 1: string}> Name and version pairs.
 */
function g2mlLibraries_cdnLinks(string $text): array
{
    $found = array(); // Name and version pairs.

    if (preg_match_all('#cdn\.jsdelivr\.net/npm/((?:@[a-z0-9._-]+/)?[a-z0-9._-]+)@([0-9][A-Za-z0-9.+-]*)#', $text, $matches, PREG_SET_ORDER) > 0) // jsDelivr.
    {
        foreach ($matches as $match) // Each link.
        {
            $found[] = array($match[1], $match[2]); // Name, version.
        }
    }

    if (preg_match_all('#cdnjs\.cloudflare\.com/ajax/libs/([a-z0-9._-]+)/([0-9][A-Za-z0-9.+-]*)#', $text, $matches, PREG_SET_ORDER) > 0) // cdnjs.
    {
        foreach ($matches as $match) // Each link.
        {
            $found[] = array($match[1], $match[2]); // Name, version.
        }
    }

    return $found; // In the order met.
}

/**
 * The CDN check: a library loaded from a CDN must be a list entry with that
 * name (or one of its "cdnNames") and that version.
 *
 * @param  string               $root The repository root.
 * @param  array<string, mixed> $list The decoded list.
 * @return array<int, string>   One sentence per problem; empty when all is well.
 */
function g2mlLibraries_cdnProblems(string $root, array $list): array
{
    $problems = array(); // What is wrong.
    $known = array(); // "name@version" for every accepted spelling.

    foreach ($list['libraries'] as $library) // Each entry.
    {
        if (!isset($library['name'], $library['version'])) // Incomplete entry.
        {
            continue; // Reported elsewhere.
        }

        $names = array((string) $library['name']); // The listed name.

        if (isset($library['cdnNames']) && is_array($library['cdnNames'])) // Other names for the same library.
        {
            $names = array_merge($names, $library['cdnNames']); // Add them.
        }

        foreach ($names as $name) // Each spelling.
        {
            $known[strtolower((string) $name) . '@' . $library['version']] = true; // Accept it.
        }
    }

    $walker = new RecursiveIteratorIterator( // Walks every folder below web/.
        new RecursiveDirectoryIterator($root . DIRECTORY_SEPARATOR . 'web', FilesystemIterator::SKIP_DOTS) // Without "." and "..".
    );

    foreach ($walker as $entry) // One file at a time.
    {
        $path = str_replace(DIRECTORY_SEPARATOR, '/', substr($entry->getPathname(), strlen($root) + 1)); // From the root.

        if (!preg_match('/\.(php|js|html|htm|css|md)$/', $path)) // Only text that can hold a link.
        {
            continue; // Next file.
        }

        if (preg_match('#(^|/)(vendor|_libraries)/#', $path) === 1 && !str_ends_with($path, '.php') && !str_ends_with($path, '.md')) // A copied library's own text.
        {
            continue; // Its inner links are not ours.
        }

        foreach (g2mlLibraries_cdnLinks((string) file_get_contents($entry->getPathname())) as $link) // Each CDN link.
        {
            if (!isset($known[strtolower($link[0]) . '@' . $link[1]])) // Not on the list.
            {
                $problems[] = $path . ' loads ' . $link[0] . ' ' . $link[1] . ' from a CDN, and the list has no such library and version'; // Say so.
            }
        }
    }

    sort($problems); // The same order every run.

    return array_values(array_unique($problems)); // Each once.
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

    $code = g2mlLibraries_code($list); // The entries that were asked about.

    if (count($answer['results']) !== count($code)) // Results come back in query order.
    {
        return null; // Cannot match them up.
    }

    $lines = array(); // The findings.

    foreach ($code as $number => $library) // The same order as the query.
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
