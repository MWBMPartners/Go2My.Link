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

foreach (array('request_input.php', 'error_page.php') as $g2mlFailureFile)
{
    $g2mlFailurePath = dirname(__DIR__, 2) . '/web/_functions/' . $g2mlFailureFile;

    if (file_exists($g2mlFailurePath))
    {
        require_once $g2mlFailurePath;
    }
}

test('request input (#292): a list where text is expected becomes empty text and is noted', function (): void
{
    $result = g2ml_textOnlyValues(array('code' => array('x'), 'lang' => 'en', 'deep' => array('a' => array('b'))));

    assert_same(array('code' => '', 'lang' => 'en', 'deep' => ''), $result['values']);
    assert_same(array('code', 'deep'), $result['replaced']);
});

test('request input (#292): the real list fields keep their text entries only', function (): void
{
    $result = g2ml_textOnlyValues(
        array('scopes' => array('urls:read', array('x')), 'social' => 'not-a-list'),
        G2ML_LIST_POST_FIELDS
    );

    assert_same(array('scopes' => array('urls:read'), 'social' => array()), $result['values']);
    assert_same(array(), $result['replaced']);
});

test('request input (#292): every form field named as a list is on the list of list fields', function (): void
{
    $found = array();
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/web', FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file)
    {
        $path = $file->getPathname();

        if (substr($path, -4) !== '.php' || strpos($path, '/_libraries/') !== false)
        {
            continue;
        }

        // Two ways of writing one are searched for: HTML such as
        // name="scopes[]", and a PHP array entry such as
        // 'name' => 'social[' . $key . ']'. A name built any other way is not
        // found by this test.
        $source = (string) file_get_contents($path);

        foreach (array('/\bname="([A-Za-z0-9_-]+)\[/', '/[\'"]name[\'"]\s*=>\s*[\'"]([A-Za-z0-9_-]+)\[/') as $pattern)
        {
            preg_match_all($pattern, $source, $matches);

            foreach ($matches[1] as $name)
            {
                $found[$name] = true;
            }
        }
    }

    assert_true(isset($found['scopes']), 'The search no longer finds the API key scopes field');
    assert_true(isset($found['social']), 'The search no longer finds the LinksPage social fields');
    assert_same(array(), array_values(array_diff(array_keys($found), G2ML_LIST_POST_FIELDS)));
});

test('failure words (#292): a missing translation gives the English text, never the key name', function (): void
{
    $saved = $GLOBALS['_g2ml_translations'] ?? array();

    try
    {
        $GLOBALS['_g2ml_translations'] = array();
        assert_same('English', g2ml_errorPageText('errorpage.nothing', 'English', false));

        $locale = (string) ($GLOBALS['_g2ml_locale'] ?? 'en-GB');
        $GLOBALS['_g2ml_translations'] = array($locale => array('errorpage.nothing' => 'Held in memory'));
        assert_same('Held in memory', g2ml_errorPageText('errorpage.nothing', 'English', false));
    }
    finally
    {
        $GLOBALS['_g2ml_translations'] = $saved;
    }
});

test('failure words (#292): the seed holds the same English words as the code', function (): void
{
    $web  = dirname(__DIR__, 2) . '/web';
    $code = (string) file_get_contents($web . '/_functions/error_page.php');
    $seed = (string) file_get_contents($web . '/_sql/seeds/089_error_page_translations.sql');

    preg_match_all("/g2ml_errorPageText\('(errorpage\.[a-z0-9_]+)', '([^']+)'/", $code, $found, PREG_SET_ORDER);

    // Six keys; the two messages are also used for the website's own API calls.
    assert_same(8, count($found));

    foreach ($found as $match)
    {
        assert_contains("'" . $match[1] . "', '" . $match[2] . "'", $seed, $match[1]);
    }
});
