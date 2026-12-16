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
 * 🧪 Unit tests — the list of cookies and browser storage matches the code (#349)
 * ============================================================================
 *
 * The code under web/ is read and compared with
 * web/_functions/browser_storage.php, both ways round. Other people's bundled
 * files (any "vendor" folder) are not read.
 *
 * What it cannot see: a cookie sent by an outside company's script (a CAPTCHA),
 * by a bundled library, by the web server's own settings, or by code that
 * builds a function name or a "Set-Cookie" header from pieces.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #349
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

require_once dirname(__DIR__, 2) . '/web/_functions/browser_storage.php'; // The list.
require_once dirname(__DIR__, 2) . '/web/_functions/security.php'; // Escaping and words, used by the table.

/**
 * Our own files under web/ with one of the given endings.
 *
 * @param  array<int, string> $endings  For example ['php', 'js'].
 * @return array<string, string>        "path under web/" => contents.
 */
function g2mlStorageTest_files(array $endings): array
{
    $web   = dirname(__DIR__, 2) . '/web/'; // The folder read.
    $found = []; // The files.
    $walk  = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS)); // Every file.

    foreach ($walk as $file) // Each one.
    {
        $path = substr($file->getPathname(), strlen($web)); // Its path under web/.

        if (str_contains('/' . $path, '/vendor/') || !in_array($file->getExtension(), $endings, true)) // Not ours, or not wanted.
        {
            continue; // Skip it.
        }

        $found[$path] = (string) file_get_contents($file->getPathname()); // Read it.
    }

    ksort($found); // A steady order.

    return $found; // The files.
}

/**
 * The calls in one PHP file that can send a cookie, as "call" => how often.
 * Comments and text are ignored, because the file is read as PHP words.
 *
 * @param  string $source  PHP source.
 * @return array<string, int>
 */
function g2mlStorageTest_cookieCalls(string $source): array
{
    $words = []; // The meaningful words of the file.

    foreach (token_get_all($source) as $token) // Each word PHP sees.
    {
        if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) // Space or comment.
        {
            continue; // Not code.
        }

        $words[] = $token; // Keep it.
    }

    $calls = []; // What was found.
    $total = count($words); // How many words.

    for ($index = 1; $index < $total; $index++) // Each word after the first.
    {
        $token = $words[$index]; // This word.

        if (!is_array($token) || !in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)) // Not a name.
        {
            continue; // Next word.
        }

        $name = strtolower(ltrim($token[1], '\\')); // The function's name.

        if (!in_array($name, ['setcookie', 'setrawcookie', 'session_start'], true)) // Not one that sends cookies.
        {
            continue; // Next word.
        }

        $before = $words[$index - 1]; // The word in front.

        if (is_array($before) && in_array($before[0], [T_FUNCTION, T_OBJECT_OPERATOR, T_DOUBLE_COLON], true)) // A definition or a method.
        {
            continue; // Not this call.
        }

        if (!isset($words[$index + 1]) || $words[$index + 1] !== '(') // Not a call.
        {
            continue; // Next word.
        }

        $call = $name; // session_start needs no argument.

        if ($name !== 'session_start') // A cookie call: record what names the cookie.
        {
            $first = ''; // The first argument.
            $depth = 0; // How many brackets are open inside it.

            for ($next = $index + 2; $next < $total; $next++) // Read up to the first comma.
            {
                $part = $words[$next]; // The next word.

                if ($depth === 0 && ($part === ',' || $part === ')')) // The argument has ended.
                {
                    break; // Stop.
                }

                if ($part === '(') // A bracket opens.
                {
                    $depth++; // Count it.
                }

                if ($part === ')') // A bracket closes.
                {
                    $depth--; // Count it.
                }

                if (is_array($part)) // A word with text.
                {
                    $first .= $part[1]; // Add its text.
                }
                else
                {
                    $first .= $part; // A single character.
                }
            }

            $call = $name . '(' . $first . ')'; // For example setcookie($name).
        }

        if (!isset($calls[$call])) // The first of its kind.
        {
            $calls[$call] = 0; // Start counting.
        }

        $calls[$call]++; // Count it.
    }

    return $calls; // The calls.
}

test('browser storage #349: every call that sends a cookie is in the shared list, and the list has nothing extra', function (): void // Both directions.
{
    $inCode = []; // "file|call" => how often.

    foreach (g2mlStorageTest_files(['php']) as $path => $source) // Each PHP file.
    {
        foreach (g2mlStorageTest_cookieCalls($source) as $call => $count) // Each cookie call.
        {
            $inCode[$path . '|' . $call] = $count; // Record it.
        }
    }

    $inList = []; // The same, from the list.

    foreach (g2ml_browserStorageList('production', 365) as $entry) // Each entry.
    {
        if ($entry['kind'] !== 'cookie') // Stored files are checked below.
        {
            continue; // Next entry.
        }

        foreach ($entry['set_by'] as $where => $count) // Each place it is sent from.
        {
            if (!isset($inList[$where])) // The first entry naming it.
            {
                $inList[$where] = 0; // Start counting.
            }

            $inList[$where] += $count; // Two entries may share one file and call.
        }
    }

    ksort($inCode); // Same order on both sides.
    ksort($inList); // Same order on both sides.

    assert_same($inList, $inCode, 'Cookie calls differ from web/_functions/browser_storage.php. Add or remove the entry there, its words, and the data inventory.'); // They must match.
});

test('browser storage #349: a literal cookie name in the code is a name on the list', function (): void // Names written out in full.
{
    $names = array_column(g2ml_browserStorageList('production', 365), 'name'); // The listed names.

    foreach (g2mlStorageTest_files(['php']) as $path => $source) // Each PHP file.
    {
        foreach (array_keys(g2mlStorageTest_cookieCalls($source)) as $call) // Each cookie call.
        {
            if (preg_match('/\((?:\'|")([^\'"]+)(?:\'|")\)\z/', $call, $found) === 1) // The name is written out.
            {
                assert_true(in_array($found[1], $names, true), $path . ' sets the cookie ' . $found[1] . ', which the list does not have'); // Listed.
            }
        }
    }
});

test('browser storage #349: nothing writes a cookie or browser storage another way', function (): void // Scripts and raw headers.
{
    $patterns = [ // Ways to store something that the list has no entry for.
        '/document\.cookie\s*=(?!=)/', // A script cookie.
        '/(localStorage|sessionStorage)\s*(\.\s*setItem|\[[^\]]*\]\s*=(?!=))/', // Local or session storage.
        '/indexedDB\s*\.\s*open|cookieStore\s*\.\s*set/', // Other browser stores.
        '/header\s*\(\s*[\'"]Set-Cookie/i', // A hand-written cookie header.
        '/^\s*(Header\s.*Set-Cookie|RewriteRule.*\[[^\]]*\bCO=)/mi', // A cookie from the web server settings.
    ];

    foreach (g2mlStorageTest_files(['php', 'js', 'html', 'htaccess']) as $path => $source) // Each file.
    {
        foreach ($patterns as $pattern) // Each way.
        {
            assert_same(0, preg_match($pattern, $source), $path . ' stores something in the browser in a way the shared list does not cover (' . $pattern . ')'); // None.
        }
    }
});

test('browser storage #349: every service worker cache is listed, and only the shared header registers one', function (): void // Stored files.
{
    $inCode = []; // file => cache name.
    $registering = []; // Files that register a service worker.

    foreach (g2mlStorageTest_files(['php', 'js', 'html']) as $path => $source) // Each file.
    {
        if (str_contains($source, 'caches.open(')) // It stores files.
        {
            assert_same(1, preg_match('/^const CACHE_NAME = \'([^\']+)\';/m', $source, $found), $path . ' opens a cache without a CACHE_NAME line'); // Named.
            $inCode[$path] = $found[1]; // Record the name.
        }

        if (str_contains($source, 'serviceWorker.register(')) // It registers a worker.
        {
            $registering[] = $path; // Record it.
        }
    }

    $inList = []; // The same, from the list.

    foreach (g2ml_browserStorageList('production', 365) as $entry) // Each entry.
    {
        if ($entry['kind'] === 'cache') // Stored files.
        {
            $inList[$entry['file']] = $entry['name']; // Its file and name.
        }
    }

    ksort($inList); // Same order.
    ksort($inCode); // Same order.

    assert_same($inList, $inCode); // They must match.
    assert_same(['_includes/header.php'], $registering, 'A new registration changes which caches the policies must list'); // Main site and dashboard only.
});

test('browser storage #349: test copies show their own cookie names', function (): void // The names follow the copy.
{
    $list = g2ml_browserStorageList('beta', 30); // A test copy.

    assert_same('G2ML_SESSION_BETA', $list['session']['name']); // Sign-in.
    assert_same('G2ML_SIGNIN_BETA', $list['signin']['name']); // "Keep me signed in" (#368).
    assert_same('G2ML_SIGNIN', g2ml_browserStorageList('production', 30)['signin']['name']); // The live name.
    assert_same(['days' => 30, 'hours' => 24], $list['signin']['duration'][2]); // The starting lengths reach the words.
    assert_same(['days' => 10, 'hours' => 6], g2ml_browserStorageList('beta', 30, 10, 6)['signin']['duration'][2]); // The settings reach the words.
    assert_same('g2ml_consent_beta', $list['consent']['name']); // Cookie answer.
    assert_same('g2ml_theme_beta', $list['display']['name']); // Display.
    assert_same(['days' => 30], $list['consent']['duration'][2]); // The setting reaches the words.
});

test('browser storage #349: both policies print the shared list, and seeds 111 and 117 hold its words', function (): void // The pages and the seed.
{
    $root = dirname(__DIR__, 2) . '/web/'; // The folder read.
    $seed = (string) file_get_contents($root . '_sql/seeds/111_cookie_list_translations.sql'); // The new words.

    preg_match_all('/^\(\'en-GB\', \'([a-z0-9_.]+)\', \'((?:[^\']|\'\')*)\',/m', $seed, $rows, PREG_SET_ORDER); // Each row.

    $seeded = []; // key => English.

    foreach ($rows as $row) // Each row.
    {
        $seeded[$row[1]] = str_replace('\'\'', '\'', $row[2]); // Undo the doubled quotes.
    }

    // The "Keep me signed in" cookie's words came later, in seed 116 (#368).
    $later = (string) file_get_contents($root . '_sql/seeds/116_signin_length.sql'); // Its words.

    preg_match_all('/^\(\'en-GB\', \'(legal\.storage_[a-z0-9_.]+)\', \'((?:[^\']|\'\')*)\',/m', $later, $laterRows, PREG_SET_ORDER); // Only the cookie list's rows.

    foreach ($laterRows as $row) // Each row.
    {
        $seeded[$row[1]] = str_replace('\'\'', '\'', $row[2]); // Undo the doubled quotes.
    }

    // Seed 117 (#367) replaces some of those rows and adds two.
    $later = (string) file_get_contents($root . '_sql/seeds/117_policy_storage_words.sql'); // The newer words.

    assert_true(str_contains($later, 'ON DUPLICATE KEY UPDATE `translationValue` = VALUES(`translationValue`);'), 'seed 117 must replace rows that already exist'); // Or old words stay.
    preg_match_all('/^\(\'en-GB\', \'([a-z0-9_.]+)\', \'((?:[^\']|\'\')*)\',/m', $later, $laterRows, PREG_SET_ORDER); // Each row.
    assert_same(5, count($laterRows)); // Three replaced and two new.

    foreach ($laterRows as $row) // Each row.
    {
        $seeded[$row[1]] = str_replace('\'\'', '\'', $row[2]); // The newer words win.
    }

    // Seed 129 (D-152) has a newer direct-contacts sentence; the old one is left unused.
    $newest = (string) file_get_contents($root . '_sql/seeds/129_privacy_direct_contact_words.sql'); // The newest words.

    preg_match_all('/^\(\'en-GB\', \'([a-z0-9_.]+)\', \'((?:[^\']|\'\')*)\',/m', $newest, $newestRows, PREG_SET_ORDER); // Each row.
    assert_same(1, count($newestRows)); // The one sentence.
    $seeded[$newestRows[0][1]] = str_replace('\'\'', '\'', $newestRows[0][2]); // Undo the doubled quotes.
    unset($seeded['legal.privacy_s5_direct']); // Replaced, so no page prints it.

    // Seed 139 (#369) has the session cookie's new purpose and condition; the old two are left unused.
    $session = (string) file_get_contents($root . '_sql/seeds/139_session_cookie_wording.sql'); // The session words.

    preg_match_all('/^\(\'en-GB\', \'([a-z0-9_.]+)\', \'((?:[^\']|\'\')*)\',/m', $session, $sessionRows, PREG_SET_ORDER); // Each row.
    assert_same(2, count($sessionRows)); // The condition and the purpose.

    foreach ($sessionRows as $row) // Each row.
    {
        $seeded[$row[1]] = str_replace('\'\'', '\'', $row[2]); // Undo the doubled quotes.
    }

    unset($seeded['legal.storage_session_purpose'], $seeded['legal.storage_session_condition']); // Replaced, so nothing prints them.

    $used = []; // Every key and English sentence the pages and the list use.

    foreach (g2ml_browserStorageList('production', 365) as $entry) // Each entry.
    {
        foreach (['purpose', 'duration', 'scope', 'condition'] as $part) // Each sentence.
        {
            if (isset($entry[$part])) // Public entries have them.
            {
                $used[$entry[$part][0]] = $entry[$part][1]; // Record it.
            }
        }

        if ($entry['public'] === true) // A public entry.
        {
            assert_true(isset($entry['purpose'], $entry['duration'], $entry['scope'], $entry['condition']), $entry['name'] . ' is missing words'); // All four.
        }
    }

    foreach (['cookies', 'privacy'] as $page) // Both policies.
    {
        $source = (string) file_get_contents($root . 'Go2My.Link/public_html/pages/legal/' . $page . '/index.php'); // The page.

        assert_true(str_contains($source, 'g2ml_browserStorageTable('), $page . ' does not print the shared list'); // Printed.
        assert_false(str_contains($source, 'PHPSESSID') || str_contains($source, 'g2ml_csrf'), $page . ' names a cookie nothing sets'); // Gone.

        preg_match_all('/g2ml_words\(\'(legal\.[a-z0-9_]+)\', \'((?:[^\'\\\\]|\\\\.)*)\'\)/', $source, $calls, PREG_SET_ORDER); // The page's sentences.

        foreach ($calls as $call) // Each sentence.
        {
            if (isset($seeded[$call[1]])) // One of the new ones.
            {
                $used[$call[1]] = stripslashes($call[2]); // Record it.
            }
        }
    }

    foreach ($used as $key => $english) // Each sentence used.
    {
        if (str_starts_with($key, 'legal.privacy_s11_')) // Older words, seeded before #349.
        {
            continue; // Not in this seed.
        }

        assert_true(isset($seeded[$key]), $key . ' is not in seed 111, 117 or 129'); // Seeded.
        assert_same($english, $seeded[$key], $key . ' differs between the code and its seed'); // The same words.
    }

    foreach (array_keys($seeded) as $key) // Nothing seeded for no reason.
    {
        assert_true(isset($used[$key]) || in_array($key, ['legal.storage_col_scope', 'legal.storage_col_condition', 'legal.storage_type_offline'], true), $key . ' is seeded but unused'); // Used.
    }
});

test('browser storage #349: the table shows the public entries of the categories asked for', function (): void // The printed table.
{
    ob_start(); // Catch the output.
    g2ml_browserStorageTable(['essential', 'functional', 'offline']); // Everything public.
    $html = (string) ob_get_clean(); // The table.

    foreach (g2ml_currentBrowserStorageList() as $entry) // Each entry.
    {
        assert_same($entry['public'], str_contains($html, '<code>' . $entry['name'] . '</code>'), $entry['name']); // Public ones only.
    }
});
