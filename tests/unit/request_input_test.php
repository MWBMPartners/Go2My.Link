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
 * 🧪 Unit tests — request values of the wrong shape, and the failure words (#292)
 * ============================================================================
 *
 * The database-free half of tests/integration/failure_pages_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.0.0 — Launch Hardening (#292)
 * ============================================================================
 */

declare(strict_types=1);

// Load the two function files this test needs, when they exist.
foreach (array('request_input.php', 'error_page.php') as $g2mlFailureFile)
{
    $g2mlFailurePath = dirname(__DIR__, 2) . '/web/_functions/' . $g2mlFailureFile;

    // Load the file only when it is there.
    if (file_exists($g2mlFailurePath))
    {
        require_once $g2mlFailurePath;
    }
}

// A list given where text is expected must become empty text and be noted.
test('request input (#292): a list where text is expected becomes empty text and is noted', function (): void
{
    $result = g2ml_textOnlyValues(array('code' => array('x'), 'lang' => 'en', 'deep' => array('a' => array('b'))));

    // The list values become empty text, the plain text stays, and the changed names are listed.
    assert_same(array('code' => '', 'lang' => 'en', 'deep' => ''), $result['values']);
    assert_same(array('code', 'deep'), $result['replaced']);
});

// The real list fields keep their text entries and drop anything else.
test('request input (#292): the real list fields keep their text entries only', function (): void
{
    $result = g2ml_textOnlyValues(
        array('scopes' => array('urls:read', array('x')), 'social' => 'not-a-list'),
        G2ML_LIST_POST_FIELDS
    );

    // Text entries stay, a non-list value becomes an empty list, and nothing is noted as replaced.
    assert_same(array('scopes' => array('urls:read'), 'social' => array()), $result['values']);
    assert_same(array(), $result['replaced']);
});

// Every form field named like a list must be on the list of list fields.
test('request input (#292): every form field named as a list is on the list of list fields', function (): void
{
    $found = array();
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/web', FilesystemIterator::SKIP_DOTS));

    // Look at every file under the web folder.
    foreach ($files as $file)
    {
        $path = $file->getPathname();

        // Skip files that are not PHP and files in the copied libraries.
        if (substr($path, -4) !== '.php' || strpos($path, '/_libraries/') !== false)
        {
            continue;
        }

        // Two ways of writing one are searched for: HTML such as
        // name="scopes[]", and a PHP array entry such as
        // 'name' => 'social[' . $key . ']'. A name built any other way is not
        // found by this test.
        $source = (string) file_get_contents($path);

        // Try both ways of writing a list field name.
        foreach (array('/\bname="([A-Za-z0-9_-]+)\[/', '/[\'"]name[\'"]\s*=>\s*[\'"]([A-Za-z0-9_-]+)\[/') as $pattern)
        {
            preg_match_all($pattern, $source, $matches);

            // Remember each name found.
            foreach ($matches[1] as $name)
            {
                $found[$name] = true;
            }
        }
    }

    // The search must still find the two known list fields, and no unlisted name may turn up.
    assert_true(isset($found['scopes']), 'The search no longer finds the API key scopes field');
    assert_true(isset($found['social']), 'The search no longer finds the LinksPage social fields');
    assert_same(array(), array_values(array_diff(array_keys($found), G2ML_LIST_POST_FIELDS)));
});

// A missing translation must give the English text, never the key name.
test('failure words (#292): a missing translation gives the English text, never the key name', function (): void
{
    // Keep the current translations so they can be put back, or start empty when there are none.
    if (isset($GLOBALS['_g2ml_translations']))
    {
        $saved = $GLOBALS['_g2ml_translations'];
    }
    else
    {
        $saved = array();
    }

    // Put the original translations back afterwards, even if a check fails.
    try
    {
        $GLOBALS['_g2ml_translations'] = array();
        assert_same('English', g2ml_errorPageText('errorpage.nothing', 'English', false));

        // Use the site's current language, or British English when none is set.
        if (isset($GLOBALS['_g2ml_locale']))
        {
            $localeRaw = $GLOBALS['_g2ml_locale'];
        }
        else
        {
            $localeRaw = 'en-GB';
        }
        $locale = (string) $localeRaw;
        $GLOBALS['_g2ml_translations'] = array($locale => array('errorpage.nothing' => 'Held in memory'));
        assert_same('Held in memory', g2ml_errorPageText('errorpage.nothing', 'English', false));
    }
    finally
    {
        $GLOBALS['_g2ml_translations'] = $saved;
    }
});

// The seed file must hold the same English words as the code.
test('failure words (#292): the seed holds the same English words as the code', function (): void
{
    $web  = dirname(__DIR__, 2) . '/web';
    $code = (string) file_get_contents($web . '/_functions/error_page.php');
    $seed = (string) file_get_contents($web . '/_sql/seeds/089_error_page_translations.sql');

    // Find every call that gives a translation key and its English text.
    preg_match_all("/g2ml_errorPageText\('(errorpage\.[a-z0-9_]+)', '([^']+)'/", $code, $found, PREG_SET_ORDER);

    // Six keys; the two messages are also used for the website's own API calls.
    assert_same(8, count($found));

    // Each key and English text must appear together in the seed.
    foreach ($found as $match)
    {
        assert_contains("'" . $match[1] . "', '" . $match[2] . "'", $seed, $match[1]);
    }
});
