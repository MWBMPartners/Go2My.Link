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
 * 🧪 Check — legal-page links lead somewhere real (#284)
 * ============================================================================
 *
 * The sweep of 2026-10-05 found a "Back to Legal" button pointing at /legal
 * (a 404 until the hub page was added), two links to anchors that did not
 * exist (#dnt, #cookie-preferences), and a hide switch that compared a yes/no
 * setting with the text '1' and so could never work.
 *
 * This check reads the main site's page files and fails if:
 *   - a link to /legal or /legal/<page> has no page file behind it;
 *   - a link to /legal/<page>#<anchor> names an id that page does not have;
 *   - a legal page compares legal.hide_review_placeholders with '1'.
 *
 * WHAT THIS CHECK CANNOT DO
 *
 * It reads links written literally as href="/legal...". A link built up in
 * code from separate pieces is not seen.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * ============================================================================
 */

declare(strict_types=1);

/**
 * Every href="/legal..." in the main site's page files and shared includes,
 * as [file, target] pairs.
 *
 * @return array<int, array{0: string, 1: string}>
 */
function _g2mlLegalLinksTestLinks(): array
{
    $repository = dirname(__DIR__, 2);
    $folders    = array(
        $repository . '/web/Go2My.Link/public_html/pages',
        $repository . '/web/_includes',
    );
    $links = array();

    // Search each folder, file by file, including sub-folders.
    foreach ($folders as $folder)
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)
        );

        // Look at each file found.
        foreach ($iterator as $fileInfo)
        {
            $path = $fileInfo->getPathname();

            // Only PHP files can hold links, so skip the rest.
            if (substr($path, -4) !== '.php')
            {
                continue;
            }

            // Read the file and find every link that points to a legal page.
            $source  = (string) file_get_contents($path);
            $matches = array();
            preg_match_all('#href="(/legal[^"]*)"#', $source, $matches);

            // Record each link with the file it was found in.
            foreach ($matches[1] as $target)
            {
                $links[] = array(substr($path, strlen($repository) + 1), $target);
            }
        }
    }

    return $links;
}

// Test: legal links: every /legal link has a page file, and every #anchor exists on its page (#284)
test('legal links: every /legal link has a page file, and every #anchor exists on its page (#284)', function (): void
{
    $pagesFolder = dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/pages';
    $problems    = array();

    // Check each legal link found.
    foreach (_g2mlLegalLinksTestLinks() as $link)
    {
        $target = $link[1];
        $anchor = '';
        $hash   = strpos($target, '#');

        // Split an anchor (the part after #) from the page address.
        if ($hash !== false)
        {
            $anchor = substr($target, $hash + 1);
            $target = substr($target, 0, $hash);
        }

        // A query string ("?name=value") picks nothing on disk (#345).
        $query = strpos($target, '?');

        if ($query !== false) // There is one.
        {
            $target = substr($target, 0, $query); // Keep the path only.
        }

        // Work out which page file the link points to.
        $pageFile = $pagesFolder . rtrim($target, '/') . '/index.php';

        // A link to a page that does not exist is a problem.
        if (!is_file($pageFile))
        {
            $problems[] = $link[0] . ' links to ' . $link[1] . ', which has no page';
            continue;
        }

        // A link with an anchor is a problem when the page has no element with that id.
        if ($anchor !== '' && strpos((string) file_get_contents($pageFile), 'id="' . $anchor . '"') === false)
        {
            $problems[] = $link[0] . ' links to ' . $link[1] . ', but that page has no id="' . $anchor . '"';
        }
    }

    // There must be no problems.
    assert_same(0, count($problems), implode(' | ', $problems));
});

// Test: legal links: no legal page compares the hide switch with the text '1' (#284)
test('legal links: no legal page compares the hide switch with the text \'1\' (#284)', function (): void
{
    $pagesFolder = dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/pages/legal';
    $problems    = array();

    // Look at every page file.
    foreach (glob($pagesFolder . '/*/index.php') as $pageFile)
    {
        $source = (string) file_get_contents($pageFile);

        // A page that compares the switch with the text '1' is a problem.
        if (preg_match("/hide_review_placeholders'[^;]*===\\s*'1'/", $source) === 1)
        {
            $problems[] = basename(dirname($pageFile));
        }
    }

    // No legal page may do that.
    assert_same(0, count($problems), 'These legal pages compare the switch with \'1\': ' . implode(', ', $problems));
});
