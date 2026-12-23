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
 * 🧪 Check — the product names are spelled Go2My.Link and Lnks.Page (D-013, #321)
 * ============================================================================
 *
 * Decision D-013: in text people read, the names are spelled "Go2My.Link" and
 * "Lnks.Page". The web addresses (go2my.link, lnks.page) and the folder names
 * (the folder called Lnks.page) are not names in text and do not change.
 *
 * This test reads the places where readable text lives (everything under web/
 * except third-party code, docs/ except its history and decisions folders,
 * the top-level assets/ brand kit, the README, the changelog and the
 * developer notes) and fails on "Go2My.link" or "Lnks.page"
 * written as a name. These are NOT counted, so the check has no false alarms:
 *   - a spelling that is part of an address, e-mail address, file name or
 *     folder path: it follows "/", "@", ".", "-", "_" or a letter or digit, or
 *     it is followed by "/", "_" or a letter, or by "." and a letter, or it
 *     starts a brand kit file name (Go2My.link-Logo-...); in a markdown file
 *     a folder name alone in backticks also passes. A name in quotes is
 *     counted, so a folder name in quotes goes on the allow list;
 *   - a line listed in tests/unit/names_spelling_allow.txt (each entry is the
 *     file path, a "|" and a piece of the line; blank lines and lines starting
 *     with "#" are ignored).
 *
 * WHAT THIS CHECK CANNOT DO
 *
 * It does not read the database or any file outside the places named above,
 * and it cannot tell a folder name from a name in a sentence when the folder
 * name sits inside a longer sentence: those lines go in the allow list.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * ============================================================================
 */

declare(strict_types=1);

/**
 * Finds the wrong spellings of the product names in one line of text.
 *
 * A name is NOT counted when it is part of an address, e-mail address, file
 * name or folder path. A name in quotes IS counted: a quoted name is usually
 * text that is shown (a title, a manifest value, a default site name). A
 * folder name in quotes belongs on the allow list instead.
 *
 * @param  string $line        One line of a file.
 * @param  bool   $isMarkdown  True for a markdown file, where a name alone in backticks is a folder name.
 * @return array<int, string>  Each wrong spelling found, as written.
 */
function _g2mlNamesSpellingTestFindInLine(string $line, bool $isMarkdown = false): array
{
    $found = array(); // The wrong spellings found on this line.

    // Look for both wrong spellings, with their positions.
    if (preg_match_all('/Go2My\.link|Lnks\.page/', $line, $matches, PREG_OFFSET_CAPTURE) === 0)
    {
        return $found; // Nothing on this line.
    }

    foreach ($matches[0] as $match)
    {
        $word   = $match[0]; // The spelling as written.
        $start  = (int) $match[1]; // Where it starts.
        $end    = $start + strlen($word); // Where it ends.
        $before = ''; // The character before it, if any.
        $after  = ''; // The character after it, if any.
        $next   = ''; // The character after that, if any.

        if ($start > 0)
        {
            $before = $line[$start - 1]; // Read the character before.
        }

        if ($end < strlen($line))
        {
            $after = $line[$end]; // Read the character after.
        }

        if ($end + 1 < strlen($line))
        {
            $next = $line[$end + 1]; // Read the one after that.
        }

        // Part of an address, e-mail address, file name or folder path.
        if ($before !== '' && preg_match('/[A-Za-z0-9\/@.\-_]/', $before) === 1)
        {
            continue; // Not a name in a sentence.
        }

        if ($after === '/' || $after === '_' || ($after !== '' && preg_match('/[A-Za-z0-9]/', $after) === 1))
        {
            continue; // A folder path or a longer word.
        }

        if ($after === '.' && preg_match('/[A-Za-z]/', $next) === 1)
        {
            continue; // An address such as Go2My.link.example.
        }

        // A brand kit file name such as Go2My.link-Logo-Dark.svg.
        if ($after === '-' && preg_match('/^-(Logo|Favicon|AppIcon|Icon)/', substr($line, $end)) === 1)
        {
            continue; // A file name.
        }

        // In a markdown file, a folder name alone in backticks.
        if ($isMarkdown && $before === '`' && $after === '`')
        {
            continue; // A folder name in a document.
        }

        $found[] = $word; // Counted as a wrong spelling.
    }

    return $found;
}

/**
 * Every file whose readable text this check reads, as paths relative to the
 * repository root.
 *
 * @return array<int, string>
 */
function _g2mlNamesSpellingTestFiles(): array
{
    $root       = dirname(__DIR__, 2); // The repository root.
    $files      = array('README.md', 'CHANGELOG.md', 'DEV_NOTES.md'); // Top-level documents.
    $extensions = array('php', 'sql', 'json', 'html', 'md', 'txt', 'js', 'xml', 'htaccess'); // Text file types.

    // The documents, the brand kit at the top level and the web files.
    foreach (array('docs', 'assets', 'web') as $folder)
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root . '/' . $folder, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $fileInfo)
        {
            $relative  = str_replace(DIRECTORY_SEPARATOR, '/', substr($fileInfo->getPathname(), strlen($root) + 1)); // Path from the root.
            $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION)); // File type.

            if (!in_array($extension, $extensions, true))
            {
                continue; // Not a text file we read.
            }

            if (preg_match('#(^|/)(_libraries|vendor)/#', $relative) === 1)
            {
                continue; // Third-party code.
            }

            if (strpos($relative, 'docs/history/') === 0 || strpos($relative, 'docs/decisions/') === 0)
            {
                continue; // Past records are never rewritten.
            }

            $files[] = $relative; // Read this file.
        }
    }

    // Put the file list in a steady order.
    sort($files);

    return $files;
}

/**
 * The allow list: path and a piece of the line, one pair per entry.
 *
 * @return array<int, array<int, string>>
 */
function _g2mlNamesSpellingTestAllowList(): array
{
    $entries = array();
    $lines   = file(__DIR__ . '/names_spelling_allow.txt', FILE_IGNORE_NEW_LINES);

    // Go through each line of the allow-list file and trim it.
    foreach ($lines as $line)
    {
        $line = trim($line);

        // Skip blank lines, comment lines and lines with no divider.
        if ($line === '' || $line[0] === '#' || strpos($line, '|') === false)
        {
            continue;
        }

        // Split the line into the file name and the text that is allowed.
        $entries[] = explode('|', $line, 2);
    }

    return $entries;
}

// Test: names spelling: the finder counts names in sentences and skips addresses and folders (D-013, #321)
test('names spelling: the finder counts names in sentences and skips addresses and folders (D-013, #321)', function (): void
{
    assert_same(array('Go2My.link'), _g2mlNamesSpellingTestFindInLine('Welcome to Go2My.link today.'));
    assert_same(array('Lnks.page'), _g2mlNamesSpellingTestFindInLine('Powered by Lnks.page'));
    assert_same(array(), _g2mlNamesSpellingTestFindInLine('Welcome to Go2My.Link and Lnks.Page.'));
    assert_same(array(), _g2mlNamesSpellingTestFindInLine('see web/Lnks.page/public_html/index.php'));
    assert_same(array(), _g2mlNamesSpellingTestFindInLine('logos/svg/Go2My.link-Logo-Dark.svg'));
    assert_same(array(), _g2mlNamesSpellingTestFindInLine('write to help@Go2My.link'));
    assert_same(array('Go2My.link'), _g2mlNamesSpellingTestFindInLine('"name": "Go2My.link",'));
    assert_same(array('Go2My.link'), _g2mlNamesSpellingTestFindInLine("\$siteName = 'Go2My.link';"));
    assert_same(array('Lnks.page'), _g2mlNamesSpellingTestFindInLine("getSetting('site.name', 'Lnks.page')"));
    assert_same(array('Go2My.link'), _g2mlNamesSpellingTestFindInLine('<img alt="Go2My.link">'));
    assert_same(array('Go2My.link'), _g2mlNamesSpellingTestFindInLine('a Go2My.link-based page'));
    assert_same(array(), _g2mlNamesSpellingTestFindInLine('logos/svg/Go2My.link-Logo-Dark.svg'));
    assert_same(array(), _g2mlNamesSpellingTestFindInLine('the `Lnks.page` folder', true));
    assert_same(array('Lnks.page'), _g2mlNamesSpellingTestFindInLine('the `Lnks.page` folder', false));
    assert_same(array(), _g2mlNamesSpellingTestFindInLine('Lnks.page/_functions'));
    assert_same(array(), _g2mlNamesSpellingTestFindInLine('https://www.Lnks.page/x'));
});

// Check that the two product names are never written in the wrong spelling in text people read; start with the root, the allow-list and an empty problem list.
test('names spelling: no Go2My.link or Lnks.page written as a name in text people read (D-013, #321)', function (): void
{
    $root      = dirname(__DIR__, 2);
    $allow     = _g2mlNamesSpellingTestAllowList();
    $problems  = array();

    // Read each checked file, one at a time.
    foreach (_g2mlNamesSpellingTestFiles() as $relative)
    {
        $lines = file($root . '/' . $relative, FILE_IGNORE_NEW_LINES);

        // Skip a file that could not be read.
        if ($lines === false)
        {
            continue;
        }

        // Go through every line and skip the ones with no wrong spelling in them.
        foreach ($lines as $number => $line)
        {
            if (_g2mlNamesSpellingTestFindInLine($line, substr($relative, -3) === '.md') === array())
            {
                continue;
            }

            // Start by treating the wrong spelling as not allowed.
            $allowed = false;

            // Allow it when the allow-list names this file and a piece of text found on this line.
            foreach ($allow as $entry)
            {
                if ($entry[0] === $relative && strpos($line, $entry[1]) !== false)
                {
                    $allowed = true;
                    break;
                }
            }

            // Record the file, line number and text of every wrong spelling that is not allowed.
            if (!$allowed)
            {
                $problems[] = $relative . ':' . ($number + 1) . ' ' . trim($line);
            }
        }
    }

    // Fail and list the problems if there are any.
    assert_same(array(), $problems, 'Use Go2My.Link and Lnks.Page in text people read: ' . implode(' || ', array_slice($problems, 0, 5)));
});

// Test: names spelling: every allow-list entry still matches a line (D-013, #321)
test('names spelling: every allow-list entry still matches a line (D-013, #321)', function (): void
{
    $root   = dirname(__DIR__, 2);
    $stale  = array();

    // Go through each allow-list entry and check that its file still holds the allowed text.
    foreach (_g2mlNamesSpellingTestAllowList() as $entry)
    {
        $path = $root . '/' . $entry[0];
        $hit  = is_file($path) && strpos((string) file_get_contents($path), $entry[1]) !== false;

        // Record an entry whose text can no longer be found.
        if (!$hit)
        {
            $stale[] = $entry[0] . '|' . $entry[1];
        }
    }

    // Fail and list any entries that no longer match anything.
    assert_same(array(), $stale, 'Remove the allow-list entries that no longer match: ' . implode(' || ', $stale));
});
