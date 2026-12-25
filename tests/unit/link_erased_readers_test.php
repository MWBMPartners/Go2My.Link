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
 * 🧪 Unit tests — everything that reads links knows about erased ones (#447)
 * ============================================================================
 *
 * An erased link's row stays in tblShortURLs so that its code is never used
 * again. So every PHP file that names that table must either leave erased rows
 * out with g2ml_linkNotErasedSQL(), or be on the list below with the reason it
 * does not need to. A new file that reads links fails here until somebody has
 * thought about it.
 *
 * A text search cannot prove that every query in a file has the condition. It
 * only makes sure no file is forgotten altogether.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #447
 * ============================================================================
 */

declare(strict_types=1);

/**
 * The files that do not need the condition, and why.
 *
 * @return array<string, string>  Path under web/ => reason.
 */
function g2mlErasedReaders_exempt(): array
{
    return [
        'G2My.Link/_functions/redirect_resolver.php'                  => 'Comments only; the lookup is sp_lookupShortURL, which leaves erased rows out.',
        'G2My.Link/public_html/index.php'                             => 'Runs after the lookup found a working link: reads its QR number and counts the click.',
        'Go2My.Link/_admin/public_html/analytics-export.php'          => 'An ownership check before exporting anonymous click counts, which are kept (D-065).',
        'Go2My.Link/_admin/public_html/pages/analytics/index.php'     => 'Shows anonymous click counts, which are kept (D-065); an erased link has no title.',
        'Go2My.Link/_admin/public_html/pages/home.php'                => 'Only the signed-in person\'s links; an erased link has no creator.',
        'Go2My.Link/_admin/public_html/pages/links/index.php'         => 'Only the signed-in person\'s links; an erased link has no creator.',
        'Go2My.Link/_admin/public_html/pages/links/edit/index.php'    => 'Only the signed-in person\'s links; an erased link has no creator.',
        'Go2My.Link/_functions/link_limit.php'                        => 'Counts switched-on links; an erased link is always off.',
        '_functions/api_ratelimit.php'                                => 'Counts the links a key made in the last hour (D-174). An erased one was still made, so it counts: erasing must not give the room back.',
        '_functions/analytics.php'                                    => 'Click counts, which are kept after an erasure (D-065).',
        '_functions/api_response.php'                                 => 'A comment about the width of the code column.',
        '_functions/data_export.php'                                  => 'Only the person\'s own links; an erased link has no creator.',
        '_functions/data_rights.php'                                  => 'Account erasure works on a person\'s links or on switched-on ones; an erased link is neither.',
        '_functions/linkspage_manage.php'                             => 'Only the person\'s switched-on links.',
        '_functions/setup/old_source_fit.php'                         => 'Checks the old service\'s data before it is moved.',
        '_functions/setup/old_verify.php'                             => 'A read-only report comparing moved links with the old service.',
    ];
}

/**
 * Every PHP file under web/ that names tblShortURLs, as a path under web/.
 *
 * @return array<string, string>  Path => its text.
 */
function g2mlErasedReaders_files(): array
{
    $root  = dirname(__DIR__, 2) . '/web/'; // The site.
    $found = []; // Path => text.
    $walk  = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)); // Every file.

    foreach ($walk as $file) // One at a time.
    {
        if ($file->getExtension() !== 'php') // Not PHP.
        {
            continue; // Skip.
        }

        $text = (string) file_get_contents($file->getPathname()); // Its text.

        // The tags table has a longer name that starts the same way.
        if (preg_match('/tblShortURLs(?![A-Za-z])/', $text) === 1)
        {
            $found[str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root)))] = $text; // Keep it.
        }
    }

    ksort($found); // A steady order.

    return $found; // All of them.
}

test('#447: every file that names tblShortURLs leaves erased links out, or says why it need not', function (): void // The test runner's case.
{
    $exempt  = g2mlErasedReaders_exempt(); // The listed files.
    $missing = []; // Files nobody has thought about.

    foreach (g2mlErasedReaders_files() as $path => $text) // Each file.
    {
        if (!isset($exempt[$path]) && !str_contains($text, 'g2ml_linkNotErasedSQL(') && !str_contains($text, 'g2ml_linkErasure')) // Neither.
        {
            $missing[] = $path; // Name it.
        }
    }

    assert_same('', implode(', ', $missing), 'These files read links without saying what happens to an erased one'); // None.
});

test('#447: the list of files that need no condition has nothing stale on it', function (): void // The test runner's case.
{
    $stale = array_diff(array_keys(g2mlErasedReaders_exempt()), array_keys(g2mlErasedReaders_files())); // Listed but no longer reading links.

    assert_same('', implode(', ', $stale), 'Remove these from the list'); // None.
});

test('#447: the redirect lookup leaves erased links out of both of its searches', function (): void // The test runner's case.
{
    $procedure = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/procedures/sp_lookupShortURL.sql'); // The lookup.

    assert_same(2, substr_count($procedure, 'AND s.`erasedAt` IS NULL')); // Once in each.
});
