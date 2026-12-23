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
 * 🧪 Unit tests — display choices (#354, D-077, D-078)
 * ============================================================================
 *
 * The values, the reading order, the page attributes and the cache rule are run
 * with the real functions. theme.js is run in node where it is installed.
 * Cookies and the database are tested over real requests in
 * tests/integration/display_choice_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #354
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

// The functions under test.
require_once dirname(__DIR__, 2) . '/web/_functions/display.php';
require_once dirname(__DIR__, 2) . '/web/_functions/cache_headers.php';
require_once __DIR__ . '/display_css_reader.php'; // The style sheet reader.

test('display #354: values are written and read, old one-word values included', function (): void // The stored value.
{
    $all = array('scheme' => 'dark', 'contrast' => 'more', 'colours' => 'cvd', 'motion' => 'reduce'); // Everything chosen.
    assert_same('dark.more.cvd.reduce', g2ml_displayEncode($all)); // The shape.
    assert_same($all, g2ml_displayParse('dark.more.cvd.reduce')); // And back.
    assert_true(strlen('light.auto.standard.reduce') <= 32, 'The longest value must fit the column'); // VARCHAR(32).
    assert_same('auto.auto.standard.auto', g2ml_displayEncode(array('scheme' => 'purple'))); // Unknown becomes the default.

    foreach (array('light', 'dark', 'auto') as $old) // The values stored before #354.
    {
        assert_same($old . '.auto.standard.auto', g2ml_displayEncode((array) g2ml_displayParse($old))); // Still read.
    }

    foreach (array('', 'blue', 'dark.more', 'dark.more.cvd.reduce.x', 'more.dark.cvd.reduce', "dark\n", '"><script>', array('dark'), null, 5) as $bad) // Not ours.
    {
        assert_same(null, g2ml_displayParse($bad)); // Refused.
    }
});

test('display #354: the account, then the allowed cookie, then the session, then the device', function (): void // The reading order.
{
    $session = array(); // The test run's own session, to put back.

    if (isset($_SESSION)) // There is one.
    {
        $session = $_SESSION; // Kept.
    }

    $cookies = $_COOKIE; // The same for cookies.

    try
    {
        $_SESSION = array(); // Nothing held.
        $_COOKIE  = array(); // Nothing sent.
        assert_same('device', g2ml_displayChoice()['source']); // The device decides.
        assert_false(g2ml_displayHasPersonalChoice()); // Nothing personal.

        $_SESSION['g2ml_display'] = 'light.auto.standard.auto'; // Chosen for the visit.
        assert_same('session', g2ml_displayChoice()['source']); // Used.
        assert_true(g2ml_displayHasPersonalChoice()); // Personal.

        // The cookie counts only when the permission rule says yes. Which rule is loaded depends on the other tests.
        $_COOKIE['g2ml_theme'] = 'dark'; // An old-style cookie.
        $expected = 'session'; // Refused: the session still wins.

        if (g2ml_displayCookiesAllowed()) // Allowed.
        {
            $expected = 'cookie'; // The cookie wins.
        }

        // The visit's own choice still has to win unless the permission rule allowed the cookie, as decided just above.
        assert_same($expected, g2ml_displayChoice()['source']);

        $_SESSION['user_display_prefs'] = 'dark.auto.standard.reduce'; // An account value...
        assert_true(g2ml_displayChoice()['source'] !== 'account', 'Nobody is signed in'); // ...counts only when signed in.
        $_SESSION['user_uid'] = 7; // Signed in.
        assert_same('account', g2ml_displayChoice()['source']); // It wins.
        assert_same('reduce', g2ml_displayChoice()['settings']['motion']);

        g2ml_displayAccountForget(); // Signed out.
        assert_same('dark.auto.standard.reduce', $_SESSION['g2ml_display']); // Kept for the visit.
        assert_false(isset($_SESSION['user_display_prefs']));

        g2ml_displayAccountRemember(array('userUID' => 7)); // A database without the column.
        assert_false(isset($_SESSION['user_display_prefs'])); // Nothing remembered.
        g2ml_displayAccountRemember(array('displayPrefs' => 'light')); // An old-shaped value.
        assert_same('light.auto.standard.auto', $_SESSION['user_display_prefs']); // Rewritten.
    }
    finally // Always put the run back as it was.
    {
        $_SESSION = $session;
        $_COOKIE  = $cookies;
    }
});

test('display #354: the page element carries the four settings', function (): void // The attributes.
{
    assert_same( // A device follower.
        ' data-bs-theme="light" data-g2ml-theme-pref="auto" data-g2ml-contrast="auto" data-g2ml-palette="standard" data-g2ml-motion="auto"',
        g2ml_displayHtmlAttributes(g2ml_displayDefaults())
    );
    assert_same( // Everything chosen.
        ' data-bs-theme="dark" data-g2ml-theme-pref="dark" data-g2ml-contrast="more" data-g2ml-palette="cvd" data-g2ml-motion="reduce"',
        g2ml_displayHtmlAttributes((array) g2ml_displayParse('dark.more.cvd.reduce'))
    );
});

test('display #354: a page showing a personal choice is not stored', function (): void // The cache rule.
{
    assert_same(array(), g2ml_privatePageCacheHeaders(false, 'A', array(), false)); // An ordinary public page.
    assert_same('no-store, private', g2ml_privatePageCacheHeaders(false, 'A', array(), true)['Cache-Control']); // A chosen display.
});

test('display #354: test copies use their own cookie name', function (): void // So the live shared cookie is not mistaken for theirs.
{
    require_once dirname(__DIR__, 2) . '/web/_functions/environment.php'; // The real rule.
    assert_same('g2ml_theme', g2ml_displayCookieName('production'));
    assert_same('g2ml_theme_alpha', g2ml_displayCookieName('alpha'));
});

test('display #354: the contrast and colour controls are offered, and their styles exist', function (): void // The page must not offer what does nothing.
{
    $css = (string) file_get_contents(dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/css/style.css'); // The stylesheet.
    $styled = preg_match('~^[^/*\n]*\[data-g2ml-(contrast|palette)=~m', $css) === 1; // A rule for either.
    assert_same($styled, G2ML_DISPLAY_EXTRAS_STYLED, 'Switch G2ML_DISPLAY_EXTRAS_STYLED on together with the styles'); // They change together.
    assert_true(G2ML_DISPLAY_EXTRAS_STYLED); // Both are offered.
    assert_contains('html[data-g2ml-motion="reduce"] *', $css); // Movement has its style.
});

/**
 * Join rules that have the same media conditions and selectors, keeping the
 * later value of each property. This matches a browser only when neither side
 * uses "!important" (a browser would keep an earlier !important value), so the
 * test fails if a folded declaration contains it.
 *
 * @param array $rules Rules as g2mlCssReader_rules() returns them.
 *
 * @return array One rule for each media and selector combination.
 */
function g2mlDisplayTest_foldRules(array $rules): array
{
    $folded = array(); // Keyed by media and selectors.

    foreach ($rules as $rule) // In the order they appear.
    {
        $key = implode(' ', $rule['media']) . '|' . implode(',', $rule['selectors']); // Same place, same elements.

        if (!isset($folded[$key])) // The first rule for this place.
        {
            $folded[$key] = $rule; // Keep it as it is.
            continue;
        }

        foreach ($rule['declarations'] as $property => $value) // Add the later declarations.
        {
            $earlier = ''; // The value already held, if any.

            if (isset($folded[$key]['declarations'][$property])) // This property was set before.
            {
                $earlier = $folded[$key]['declarations'][$property]; // Its value.
            }

            // Keeping the later value would be wrong where !important is involved.
            assert_false(stripos($earlier . $value, '!important') !== false, 'A folded declaration uses !important: ' . $key . ' ' . $property);
            unset($folded[$key]['declarations'][$property]); // So that the later one also takes the later position.
            $folded[$key]['declarations'][$property] = $value; // The later value counts.
        }
    }

    return array_values($folded); // A plain list again.
}

test('display #354: the no-script dark stylesheet repeats every one of the site\'s dark rules', function (): void // The copy must not drift.
{
    foreach (array('web/Go2My.Link/public_html/css/', 'web/Go2My.Link/_admin/public_html/css/') as $folder) // Both sites.
    {
        $folder = dirname(__DIR__, 2) . '/' . $folder; // The full path.
        $copy   = (string) file_get_contents($folder . 'noscript-dark.css'); // The whole copy.
        $parts  = explode('/* >>> display colours (#354) >>> */', $copy); // Bootstrap's part, then ours.
        assert_same(2, count($parts), $folder . ': the mark before the site\'s rules is missing');

        $wanted = array(); // What the copy must hold.
        $light  = array(); // Variables the light page blocks set.
        $dark   = array(); // Variables the dark page blocks set.

        foreach (array('style.css', 'analytics.css') as $name) // The stylesheets with dark rules.
        {
            if (!is_file($folder . $name)) // Only the dashboard has charts.
            {
                continue;
            }

            foreach (g2mlCssReader_rules((string) file_get_contents($folder . $name)) as $rule) // Each rule.
            {
                $copies = array(); // Its selectors that reach the page element in dark mode.

                foreach ($rule['selectors'] as $selector)
                {
                    if (str_starts_with($selector, '[data-bs-theme="dark"]')) // A plain dark rule.
                    {
                        $copies[] = 'html[data-g2ml-theme-pref="auto"]' . substr($selector, strlen('[data-bs-theme="dark"]'));
                    }
                    elseif (preg_match('~^(html(?:\[[^\]]*\])*)\[data-bs-theme="dark"\](.*)$~', $selector, $found) === 1) // A dark state rule.
                    {
                        $copies[] = $found[1] . '[data-g2ml-theme-pref="auto"]' . $found[2];
                    }

                    // The contrast and palette part of a colour block, to compare light with dark.
                    if (preg_match('~^html((?:\[data-g2ml-[a-z]+="[a-z]+"\])+)\[data-bs-theme="(light|dark)"\]$~', $selector, $found) === 1)
                    {
                        $key = implode(' ', $rule['media']) . $found[1];

                        // Record every property this block sets, under the light or the dark list.
                        foreach (array_keys($rule['declarations']) as $property)
                        {
                            if ($found[2] === 'light')
                            {
                                $light[$key][$property] = true;
                            }
                            else
                            {
                                $dark[$key][$property] = true;
                            }
                        }
                    }
                }

                // Keep a no-script copy of the rule only when some selector produced one.
                if ($copies !== array())
                {
                    $wanted[] = array(
                        'media'        => array_merge(array('@media (prefers-color-scheme: dark)'), $rule['media']),
                        'selectors'    => $copies,
                        'declarations' => $rule['declarations'],
                    );
                }
            }
        }

        // Two site rules can turn into the same selector here. The copy writes
        // that selector once, so both sides are folded together before comparing.
        $wanted = g2mlDisplayTest_foldRules($wanted);
        $held   = g2mlDisplayTest_foldRules(g2mlCssReader_rules($parts[1])); // What the copy holds.
        assert_true(count($wanted) > 5, $folder . ': too few dark rules found');
        assert_same(count($wanted), count($held), $folder . 'noscript-dark.css holds a different number of rules');

        foreach ($wanted as $rule) // Each must be there exactly.
        {
            assert_true(in_array($rule, $held, true), $folder . 'noscript-dark.css lacks or differs on ' . implode(', ', $rule['selectors']));
        }

        // Without scripts the page is marked light, so a light block still applies
        // underneath. The dark copy must set everything the light block sets.
        assert_true(count($light) > 0);

        // Every key the light blocks cover must be covered by the dark blocks too.
        foreach ($light as $key => $properties)
        {
            assert_same(array(), array_keys(array_diff_key($properties, $dark[$key])), 'A dark block does not replace these (' . $key . ')');
        }
    }
});

test('display #354: nothing writes local storage, and no script writes the display cookie', function (): void // Local storage is only deleted.
{
    $web   = dirname(__DIR__, 2) . '/web/'; // The web folder.
    $files = array('_includes/header.php', 'Go2My.Link/public_html/js/theme.js', 'Go2My.Link/_admin/public_html/js/theme.js');

    foreach (array('404', '403', '500', 'expired', 'validating') as $page) // The short-link site's pages.
    {
        $files[] = 'G2My.Link/public_html/' . $page . '.php';
    }

    foreach ($files as $file) // Each file.
    {
        $source = (string) file_get_contents($web . $file);
        assert_false(str_contains($source, 'localStorage.setItem'), $file . ' writes local storage');
        assert_false(str_contains($source, 'localStorage.getItem'), $file . ' reads local storage');
        assert_false(str_contains($source, 'document.cookie'), $file . ' touches cookies');
    }
});

test('display #354: theme.js deletes the old item and follows the device only when asked to (skipped without node)', function (): void // Run the real script.
{
    $found = array(); // Where node is.
    $exit  = -1; // Replaced by the real exit code.
    exec('command -v node 2>/dev/null', $found, $exit); // Ask the shell.

    if ($exit !== 0 || count($found) === 0) // Node is missing.
    {
        echo 'SKIPPED: node is not installed' . PHP_EOL; // Say so.
        return;
    }

    $theme = (string) file_get_contents(dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/js/theme.js'); // The real script.
    $answer = array(); // One result per preference.

    foreach (array('auto', 'light') as $preference) // Following, and chosen.
    {
        $script = "var store = { 'g2ml-theme': 'dark' };\n"
            . "var attributes = { 'data-g2ml-theme-pref': '" . $preference . "', 'data-bs-theme': 'light' };\n"
            . "var change = null;\n"
            . "var query = { matches: true, addEventListener: function (n, h) { change = h; } };\n"
            . "global.localStorage = { removeItem: function (k) { delete store[k]; } };\n"
            . "global.window = { matchMedia: function () { return query; } };\n"
            . "global.document = { documentElement: { getAttribute: function (n) { return attributes[n]; }, setAttribute: function (n, v) { attributes[n] = v; } } };\n"
            . $theme . "\n"
            . "var result = [Object.keys(store).length, attributes['data-bs-theme']];\n"
            . "query.matches = false;\n"
            . "if (change !== null) { change(); }\n"
            . "result.push(attributes['data-bs-theme']);\n"
            . "console.log(JSON.stringify(result));\n";
        $file = tempnam(sys_get_temp_dir(), 'g2mljs') . '.js'; // A temporary script.
        file_put_contents($file, $script);
        $lines = array(); // Its output.
        exec(escapeshellarg(trim($found[0])) . ' ' . escapeshellarg($file) . ' 2>&1', $lines, $exit);
        unlink($file); // Tidy up.
        assert_same(0, $exit, implode("\n", $lines));
        $answer[$preference] = json_decode(implode("\n", $lines), true);
    }

    assert_same(array(0, 'dark', 'light'), $answer['auto']); // Deleted, dark, then light as the device changed.
    assert_same(array(0, 'light', 'light'), $answer['light']); // Deleted, and left alone.
});

test('display #354: after sign-out an allowed cookie is brought up to the account\'s choice', function (): void // The browser looks the same.
{
    $session = array(); // The test run's own session, to put back.

    if (isset($_SESSION)) // There is one.
    {
        $session = $_SESSION; // Kept.
    }

    $cookies = $_COOKIE; // The same for cookies.

    try
    {
        $_SESSION = array('user_display_prefs' => 'dark.more.cvd.reduce'); // Signed in a moment ago.
        $_COOKIE  = array('g2ml_theme' => 'light.auto.standard.auto'); // An older choice.
        g2ml_displayAccountForget(); // Signed out.
        $expected = 'light.auto.standard.auto'; // Refused: the cookie is not rewritten here.

        if (g2ml_displayCookiesAllowed()) // Which permission rule is loaded depends on the other tests.
        {
            $expected = 'dark.more.cvd.reduce'; // The cookie follows.
            assert_same('dark.more.cvd.reduce', g2ml_displayEncode(g2ml_displayChoice()['settings'])); // And is what shows.
        }

        assert_same($expected, $_COOKIE['g2ml_theme']);
        assert_same('dark.more.cvd.reduce', $_SESSION['g2ml_display']); // Kept for the visit too.
    }
    finally // Always put the run back as it was.
    {
        $_SESSION = $session;
        $_COOKIE  = $cookies;
    }
});


test('display #354: the server fault page applies all four saved choices without a database', function (): void // D-078.
{
    require_once dirname(__DIR__, 2) . '/web/_functions/error_page.php'; // The page under test.

    $session = array(); // The test run's own session, to put back.

    if (isset($_SESSION)) // There is one.
    {
        $session = $_SESSION; // Kept.
    }

    try // The session is put back whatever happens.
    {
        $_SESSION = array('g2ml_display' => 'dark.more.cvd.reduce'); // Everything chosen, for this visit.
        $chosen   = g2ml_buildFailurePage(500, false); // The page, without the database.
        $_SESSION = array(); // Nothing chosen.
        $device   = g2ml_buildFailurePage(503, false); // The other page.
    }
    finally // Always.
    {
        $_SESSION = $session; // Put back.
    }

    assert_contains(' data-bs-theme="dark" data-g2ml-contrast="more" data-g2ml-palette="cvd" data-g2ml-motion="reduce">', $chosen); // All printed.
    assert_contains('<html lang="en-GB" dir="ltr">', $device); // Nothing printed: the device decides.

    foreach (array(':root[data-g2ml-contrast="more"]', '@media (prefers-contrast: more)', ':root[data-g2ml-palette="cvd"]', ':root[data-g2ml-motion="reduce"]', '@media (prefers-reduced-motion: reduce)') as $rule) // Each has styles.
    {
        assert_contains($rule, $device); // Present.
    }
});

test('display #354: the API console has styles for contrast, colours and movement', function (): void // D-078.
{
    $css = (string) file_get_contents(dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/api/docs/swagger/swagger-ui-theme.css'); // Its sheet.

    foreach (array(':root[data-g2ml-contrast="more"]', ':root[data-g2ml-contrast="auto"]', '@media (prefers-contrast: more)', ':root[data-g2ml-palette="cvd"]', ':root[data-g2ml-motion="reduce"]') as $rule) // Each choice.
    {
        assert_contains($rule, $css); // Styled.
    }
});
