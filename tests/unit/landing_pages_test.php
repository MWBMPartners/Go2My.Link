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
 * 🧪 Check — no coming-soon landing page has a form that throws data away (#211)
 * ============================================================================
 *
 * The lnks.page coming-soon page used to show a live "Notify Me" email
 * sign-up form whose action was "#". No file under any public_html_landing/
 * folder read $_POST or REQUEST_METHOD, so a visitor's address was thrown
 * away the moment the page reloaded. The go2my.link landing page had the
 * same form, commented out. Fixed by removing the live form and the CSS it
 * alone used, and by replacing the commented-out copy with an explanatory
 * comment so nobody brings it back by uncommenting.
 *
 * This check guards the fix: it fails the build if any coming-soon landing
 * page (web/*\/public_html_landing/*.php) gains either a live <form element
 * or the literal text action="#", so the same mistake cannot come back
 * without this test being touched too.
 *
 * WHAT THIS CHECK CANNOT DO
 *
 * It is a plain text search that ignores case. So it also flags a <form
 * inside an HTML comment, and it cannot see a form that JavaScript or PHP
 * string-joining builds while the page runs. It reads only the .php and
 * .html files directly inside each public_html_landing/ folder.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.0.0 (#211)
 * ============================================================================
 */

declare(strict_types=1);

// ============================================================================
// 🗂️ Finding the landing pages to scan.
// ============================================================================

/**
 * Return the absolute paths of every .php and .html file directly inside
 * each component's public_html_landing/ folder under web/ (there is no
 * nested structure to walk today, so this reads one directory per component
 * rather than recursing).
 *
 * @param  string $webRoot  Absolute path to the web/ directory.
 * @return array<int, string>
 */
function _g2mlLandingPagesTestCollectFiles(string $webRoot): array
{
    $collected = array();

    // Find every landing page folder under the web folder.
    $componentDirectories = glob($webRoot . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . 'public_html_landing', GLOB_ONLYDIR);

    // Give back what has been collected so far when the folders could not be listed.
    if ($componentDirectories === false)
    {
        return $collected;
    }

    // Go through each landing page folder.
    foreach ($componentDirectories as $landingDirectory)
    {
        $entries = scandir($landingDirectory);

        // Skip the folder when it could not be listed.
        if ($entries === false)
        {
            continue;
        }

        // Go through each entry in the folder.
        foreach ($entries as $entry)
        {
            if ($entry === '.' || $entry === '..')
            {
                continue;
            }

            // Work out the entry's path and file type.
            $fullPath  = $landingDirectory . DIRECTORY_SEPARATOR . $entry;
            $extension = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));

            // Keep only PHP and HTML files.
            if (is_file($fullPath) && ($extension === 'php' || $extension === 'html'))
            {
                $collected[] = $fullPath;
            }
        }
    }

    // Sort the list so the order is always the same.
    sort($collected);

    return $collected;
}

/**
 * Turn an absolute path into one relative to $rootPath, using '/' separators
 * regardless of platform, so a failure message reads the same on every
 * machine that can run this suite.
 *
 * @param  string $rootPath  The absolute base path (no trailing slash).
 * @param  string $fullPath  An absolute path under $rootPath.
 * @return string
 */
function _g2mlLandingPagesTestRelativePath(string $rootPath, string $fullPath): string
{
    $normalisedRoot = str_replace(DIRECTORY_SEPARATOR, '/', rtrim($rootPath, DIRECTORY_SEPARATOR));
    $normalisedFull = str_replace(DIRECTORY_SEPARATOR, '/', $fullPath);
    $prefix         = $normalisedRoot . '/';

    // Cut the common start off the path when it is there.
    if (strncmp($normalisedFull, $prefix, strlen($prefix)) === 0)
    {
        return substr($normalisedFull, strlen($prefix));
    }

    return $normalisedFull;
}

// ============================================================================
// 🏃 The check itself.
// ============================================================================

// Test: no coming-soon landing page contains a <form or an action="#" (#211)
test('no coming-soon landing page contains a <form or an action="#" (#211)', function (): void
{
    $repositoryRoot = dirname(__DIR__, 2);
    $webRoot         = $repositoryRoot . DIRECTORY_SEPARATOR . 'web';

    // Check the results.
    assert_true(is_dir($webRoot), 'web/ must exist for this check to run: ' . $webRoot);

    // Collect every landing page file.
    $filesScanned = _g2mlLandingPagesTestCollectFiles($webRoot);

    // At least one landing page must have been found, or the whole check is
    // a false pass (an empty $filesScanned would also produce zero findings).
    assert_true(count($filesScanned) > 0, 'No landing pages were found under ' . $webRoot . ' — the collector is wrong or the folders moved.');

    // Start the list of failures.
    $failureLines = array();

    // Go through each landing page file.
    foreach ($filesScanned as $absoluteFilePath)
    {
        $relativeFilePath = 'web/' . _g2mlLandingPagesTestRelativePath($webRoot, $absoluteFilePath);
        $contents          = file_get_contents($absoluteFilePath);

        // Record the file when it could not be read.
        if ($contents === false)
        {
            $failureLines[] = $relativeFilePath . ': could not be read';
            continue;
        }

        // Record the file when it contains a form.
        if (stripos($contents, '<form') !== false)
        {
            $failureLines[] = $relativeFilePath . ': contains a <form — no landing page has a handler for one (#211)';
        }

        // Record the file when it contains a form target that goes nowhere.
        if (stripos($contents, 'action="#"') !== false || stripos($contents, "action='#'") !== false)
        {
            $failureLines[] = $relativeFilePath . ': contains action="#" — a form target that throws its data away (#211)';
        }
    }

    // Check that no landing page failed.
    assert_same(
        array(),
        $failureLines,
        'Found a landing-page form that would throw its data away:' . PHP_EOL . implode(PHP_EOL, $failureLines)
    );
});

// ============================================================================
// 🧪 Self-tests for the collector, proving it actually finds the real
// landing pages and would find a form if one existed.
// ============================================================================

// Test: collector finds all three coming-soon landing pages
test('collector finds all three coming-soon landing pages', function (): void
{
    $repositoryRoot = dirname(__DIR__, 2);
    $webRoot         = $repositoryRoot . DIRECTORY_SEPARATOR . 'web';

    // Collect every landing page file.
    $files = _g2mlLandingPagesTestCollectFiles($webRoot);
    $names = array();

    // Make a list of the files' names relative to the web folder.
    foreach ($files as $file)
    {
        $names[] = _g2mlLandingPagesTestRelativePath($webRoot, $file);
    }

    // Check these results, the first being: Expected G2My.Link/public_html_landing/index.php to be scanned.
    assert_true(in_array('G2My.Link/public_html_landing/index.php', $names, true), 'Expected G2My.Link/public_html_landing/index.php to be scanned.');
    assert_true(in_array('Go2My.Link/public_html_landing/index.php', $names, true), 'Expected Go2My.Link/public_html_landing/index.php to be scanned.');
    assert_true(in_array('Lnks.page/public_html_landing/index.php', $names, true), 'Expected Lnks.page/public_html_landing/index.php to be scanned.');
});

// Test: relative-path helper strips the web root and normalises separators
test('relative-path helper strips the web root and normalises separators', function (): void
{
    $relative = _g2mlLandingPagesTestRelativePath('/repo/web', '/repo/web/Lnks.page/public_html_landing/index.php');

    // Check the results.
    assert_same('Lnks.page/public_html_landing/index.php', $relative);
});

// ============================================================================
// ♿ Timing, movement and contrast on the landing pages (#337).
// ============================================================================

/**
 * The WCAG contrast ratio of two #rrggbb colours.
 *
 * @param  string $first
 * @param  string $second
 * @return float
 */
function _g2mlLandingPagesTestContrast(string $first, string $second): float
{
    $light = array();

    // Work out the brightness of each of the two colours.
    foreach (array($first, $second) as $colour)
    {
        $sum = 0.0;

        // Weights for red, green and blue, from the WCAG formula.
        foreach (array(1 => 0.2126, 3 => 0.7152, 5 => 0.0722) as $position => $weight)
        {
            $channel = hexdec(substr($colour, $position, 2)) / 255;

            // Use the straight-line part of the curve for very dark channels.
            if ($channel <= 0.03928)
            {
                $channel = $channel / 12.92;
            }
            else
            {
                $channel = (($channel + 0.055) / 1.055) ** 2.4;
            }

            // Add this channel to the colour's brightness.
            $sum += $weight * $channel;
        }

        // Keep the colour's brightness.
        $light[] = $sum;
    }

    return (max($light) + 0.05) / (min($light) + 0.05);
}

// Test: no landing page reloads, counts down or moves by itself (#337)
test('no landing page reloads, counts down or moves by itself (#337)', function (): void
{
    foreach (_g2mlLandingPagesTestCollectFiles(dirname(__DIR__, 2) . '/web') as $file)
    {
        $source = (string) file_get_contents($file);

        // Check the page holds none of the banned moving or reloading parts.
        foreach (array('<script', 'http-equiv="refresh"', 'location.reload', 'countdown', 'requestAnimationFrame') as $banned)
        {
            assert_false(stripos($source, $banned) !== false, $file . ' contains ' . $banned);
        }
    }
});

// Test: the landing pages' link, heading and skip-link colours have enough contrast (#337)
test('the landing pages\' link, heading and skip-link colours have enough contrast (#337)', function (): void
{
    $web = dirname(__DIR__, 2) . '/web/';

    // Go through each of the three sites' landing pages.
    foreach (array('Go2My.Link', 'G2My.Link', 'Lnks.page') as $site)
    {
        $source = (string) file_get_contents($web . $site . '/public_html_landing/index.php');
        $values = array();

        // Each variable appears first for light mode and then for dark mode.
        preg_match_all('/(--[a-z-]+): (#[0-9A-Fa-f]{6});/', $source, $matches, PREG_SET_ORDER);

        // Collect each colour variable's values, in the order found.
        foreach ($matches as $match)
        {
            $values[$match[1]][] = $match[2];
        }

        // Check the results.
        assert_true(_g2mlLandingPagesTestContrast('#ffffff', $values['--skip-background'][0]) >= 4.5, $site . ' skip link');
        assert_contains('background: var(--skip-background);', $source, $site);
        assert_same(0, preg_match('/^\s+color: var\(--brand-blue\)/m', $source), $site . ' still writes text in the pale blue');

        foreach (array(0, 1) as $mode)
        {
            // Both ends of the page background, and each end under a translucent white box.
            $backgrounds = array($values['--bg-gradient-start'][$mode], $values['--bg-gradient-end'][$mode]);

            // In dark mode, also add each background with a translucent white box over it.
            if ($mode === 1)
            {
                foreach ($backgrounds as $background)
                {
                    $mixed = '#';

                    // Mix each colour channel of the background with white.
                    foreach (array(1, 3, 5) as $position)
                    {
                        $channel = hexdec(substr($background, $position, 2));
                        $mixed  .= sprintf('%02x', (int) round($channel + (255 - $channel) * 0.08));
                    }

                    // Add the mixed colour to the list of backgrounds.
                    $backgrounds[] = $mixed;
                }
            }

            // Check the link and text colours on each background.
            foreach ($backgrounds as $background)
            {
                assert_true(_g2mlLandingPagesTestContrast($values['--link'][$mode], $background) >= 4.5, $site . ' link on ' . $background);
                assert_true(_g2mlLandingPagesTestContrast($values['--text-secondary'][$mode], $background) >= 4.5, $site . ' grey text on ' . $background);

                // Also check the heading colours for the Go2My.Link site.
                if ($site === 'Go2My.Link')
                {
                    assert_true(_g2mlLandingPagesTestContrast($values['--heading-start'][$mode], $background) >= 3.0, $site . ' heading start on ' . $background);
                    assert_true(_g2mlLandingPagesTestContrast($values['--heading-end'][$mode], $background) >= 3.0, $site . ' heading end on ' . $background);
                }
            }
        }
    }
});
