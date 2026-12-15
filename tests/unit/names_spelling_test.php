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
 * except third-party code, the markdown files in docs/, the README, the
 * changelog and the developer notes) and fails on "Go2My.link" or "Lnks.page"
 * written as a name. These are NOT counted, so the check has no false alarms:
 *   - a spelling that is part of an address, e-mail address, file name or
 *     folder path: it follows "/", "@", ".", "-", "_" or a letter or digit, or
 *     it is followed by "/", "_" or a letter, or by "." and a letter;
 *   - a folder name on its own in quotes or backticks ('Lnks.page');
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
 * @param  string $line  One line of a file.
 * @return array<int, string>  Each wrong spelling found, as written.
 */
function _g2mlNamesSpellingTestFindInLine(string $line): array
{
    $found = array();

    if (preg_match_all('/Go2My\.link|Lnks\.page/', $line, $matches, PREG_OFFSET_CAPTURE) === 0)
    {
        return $found;
    }

    foreach ($matches[0] as $match)
    {
        $word   = $match[0];
        $start  = (int) $match[1];
        $end    = $start + strlen($word);
        $before = ($start > 0) ? $line[$start - 1] : '';
        $after  = ($end < strlen($line)) ? $line[$end] : '';
        $next   = ($end + 1 < strlen($line)) ? $line[$end + 1] : '';

        // Part of an address, e-mail address, file name or folder path.
        if ($before !== '' && preg_match('/[A-Za-z0-9\/@.\-_]/', $before) === 1)
        {
            continue;
        }

        if ($after === '/' || $after === '_' || ($after !== '' && preg_match('/[A-Za-z0-9]/', $after) === 1))
        {
            continue;
        }

        if ($after === '.' && preg_match('/[A-Za-z]/', $next) === 1)
        {
            continue;
        }

        if ($after === '-' && preg_match('/[A-Za-z]/', $next) === 1)
        {
            continue;
        }

        // A folder name standing alone in quotes or backticks.
        if (($before === "'" || $before === '"' || $before === '`') && $after === $before)
        {
            continue;
        }

        $found[] = $word;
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
    $root  = dirname(__DIR__, 2);
    $files = array('README.md', 'CHANGELOG.md', 'DEV_NOTES.md');

    foreach (glob($root . '/docs/*.md') as $path)
    {
        $files[] = 'docs/' . basename($path);
    }

    $extensions = array('php', 'sql', 'json', 'html', 'md', 'txt', 'js', 'xml', 'htaccess');
    $iterator   = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root . '/web', FilesystemIterator::SKIP_DOTS)
    );

    foreach ($iterator as $fileInfo)
    {
        $relative  = str_replace(DIRECTORY_SEPARATOR, '/', substr($fileInfo->getPathname(), strlen($root) + 1));
        $extension = strtolower(pathinfo($relative, PATHINFO_EXTENSION));

        if (!in_array($extension, $extensions, true))
        {
            continue;
        }

        if (preg_match('#(^|/)(_libraries|vendor)/#', $relative) === 1)
        {
            continue;
        }

        $files[] = $relative;
    }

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

    foreach ($lines as $line)
    {
        $line = trim($line);

        if ($line === '' || $line[0] === '#' || strpos($line, '|') === false)
        {
            continue;
        }

        $entries[] = explode('|', $line, 2);
    }

    return $entries;
}

test('names spelling: the finder counts names in sentences and skips addresses and folders (D-013, #321)', function (): void
{
    assert_same(array('Go2My.link'), _g2mlNamesSpellingTestFindInLine('Welcome to Go2My.link today.'));
    assert_same(array('Lnks.page'), _g2mlNamesSpellingTestFindInLine('Powered by Lnks.page'));
    assert_same(array(), _g2mlNamesSpellingTestFindInLine('Welcome to Go2My.Link and Lnks.Page.'));
    assert_same(array(), _g2mlNamesSpellingTestFindInLine('see web/Lnks.page/public_html/index.php'));
    assert_same(array(), _g2mlNamesSpellingTestFindInLine('logos/svg/Go2My.link-Logo-Dark.svg'));
    assert_same(array(), _g2mlNamesSpellingTestFindInLine('write to help@Go2My.link'));
    assert_same(array(), _g2mlNamesSpellingTestFindInLine("foreach (array('Go2My.Link', 'Lnks.page') as \$x)"));
    assert_same(array(), _g2mlNamesSpellingTestFindInLine('the `Lnks.page` folder'));
    assert_same(array(), _g2mlNamesSpellingTestFindInLine('Lnks.page/_functions'));
    assert_same(array(), _g2mlNamesSpellingTestFindInLine('https://www.Lnks.page/x'));
});

test('names spelling: no Go2My.link or Lnks.page written as a name in text people read (D-013, #321)', function (): void
{
    $root      = dirname(__DIR__, 2);
    $allow     = _g2mlNamesSpellingTestAllowList();
    $problems  = array();

    foreach (_g2mlNamesSpellingTestFiles() as $relative)
    {
        $lines = file($root . '/' . $relative, FILE_IGNORE_NEW_LINES);

        if ($lines === false)
        {
            continue;
        }

        foreach ($lines as $number => $line)
        {
            if (_g2mlNamesSpellingTestFindInLine($line) === array())
            {
                continue;
            }

            $allowed = false;

            foreach ($allow as $entry)
            {
                if ($entry[0] === $relative && strpos($line, $entry[1]) !== false)
                {
                    $allowed = true;
                    break;
                }
            }

            if (!$allowed)
            {
                $problems[] = $relative . ':' . ($number + 1) . ' ' . trim($line);
            }
        }
    }

    assert_same(array(), $problems, 'Use Go2My.Link and Lnks.Page in text people read: ' . implode(' || ', array_slice($problems, 0, 5)));
});

test('names spelling: every allow-list entry still matches a line (D-013, #321)', function (): void
{
    $root   = dirname(__DIR__, 2);
    $stale  = array();

    foreach (_g2mlNamesSpellingTestAllowList() as $entry)
    {
        $path = $root . '/' . $entry[0];
        $hit  = is_file($path) && strpos((string) file_get_contents($path), $entry[1]) !== false;

        if (!$hit)
        {
            $stale[] = $entry[0] . '|' . $entry[1];
        }
    }

    assert_same(array(), $stale, 'Remove the allow-list entries that no longer match: ' . implode(' || ', $stale));
});
