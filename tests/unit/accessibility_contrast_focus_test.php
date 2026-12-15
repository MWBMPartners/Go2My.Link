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
 * 🧪 Check — contrast, focus rings, the cookie banner and small fixes (#287)
 * ============================================================================
 *
 * The sweep of 2026-10-05 found:
 *   - the main navigation bar was light blue in both colour modes, so its
 *     white text measured only 2.4 to 2.65 to 1 (the minimum is 4.5 to 1);
 *   - in dark mode, filled and outlined buttons were 2.65 to 3.4 to 1;
 *   - the clear 3px keyboard focus ring only reached plain links, so buttons,
 *     menu links, text boxes and tick boxes kept Bootstrap's faint glow;
 *   - the cookie banner came after the footer in the tab order, covered a
 *     quarter of a phone screen, put a level 2 heading after the footer's
 *     level 6 headings and had a link called only "Learn more";
 *   - some alert boxes had no role, copy buttons kept their old name after
 *     the words on them changed, two pages used the same element ids, and
 *     links that open a new tab did not say so.
 *
 * This check reads the style sheet and the page files and fails if any of
 * that comes back:
 *   - contrast ratios are worked out from the colours actually written in
 *     style.css (not copied into this file), for every pair of text colour
 *     and background that the button and navigation rules produce;
 *   - one rule must give each kind of control the 3px focus ring, and
 *     nothing may switch the ring off again;
 *   - the cookie banner is printed by header.php, is a labelled region with
 *     no heading of its own, has a link whose name says what it opens, and
 *     every element cookie-consent.js looks for is still there;
 *   - every alert box has a role, every link that opens a new tab says so,
 *     copy buttons rename themselves, and the consent page reuses no id;
 *   - every new piece of wording is in seed 072 with the same English as the
 *     fallback written at the place that uses it.
 *
 * WHAT THIS CHECK CANNOT DO
 *
 * It reads files and runs the cookie banner in a separate process with
 * stand-in functions. It does not draw a page, so it cannot see how a rule
 * wins over Bootstrap's own, how wide anything wraps, or whether a ring is
 * really visible on screen. Those were measured in a real browser when the
 * change was made, but a browser is not part of this check. The contrast
 * check also uses Bootstrap's own page colours (#ffffff, #f8f9fa, #212529,
 * #2b3035), which are written into this file because Bootstrap is not read.
 * The banner process needs PHP's shell_exec(), which some hosts switch off.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.2.0 — Accessibility (#287)
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_includes/accessibility.php';

// ============================================================================
// 🧰 Helpers
// ============================================================================

/**
 * Read a file from the repository as text.
 *
 * @param  string $relative  Path from the repository root.
 * @return string
 */
function _g2mlA11yTestRead(string $relative): string
{
    $path = dirname(__DIR__, 2) . '/' . $relative;

    // Stop the test when the file does not exist.
    assert_true(is_file($path), 'Expected file not found: ' . $relative);

    // Read the file.
    $text = file_get_contents($path);

    // Stop the test when it could not be read.
    assert_true($text !== false, 'Could not read the file: ' . $relative);

    return $text;
}

/**
 * Collapse every run of spaces and line breaks to one space, so a check does
 * not depend on how the style sheet lines its values up.
 *
 * @param  string $text
 * @return string
 */
function _g2mlA11yTestFlat(string $text): string
{
    return trim((string) preg_replace('~\s+~', ' ', $text));
}

/**
 * The main site's style sheet with its comments taken out, so a word that
 * only appears in a comment cannot make a check pass.
 *
 * @return string
 */
function _g2mlA11yTestCss(): string
{
    $css = preg_replace('~/\*.*?\*/~s', '', _g2mlA11yTestRead('web/Go2My.Link/public_html/css/style.css'));

    // Stop the test when the style sheet text could not be prepared.
    assert_true(is_string($css), 'The style sheet could not be read');

    return $css;
}

/**
 * Every rule in the style sheet as [selector list, body] pairs. A rule inside
 * an @media block is included on its own.
 *
 * @param  string $css  Style sheet text with comments already removed.
 * @return array<int, array{0: array<int, string>, 1: string}>
 */
function _g2mlA11yTestRules(string $css): array
{
    $matches = array();
    preg_match_all('~([^{}]+)\{([^{}]*)\}~s', $css, $matches, PREG_SET_ORDER);

    // Collect the rules.
    $rules = array();

    // Go through each rule found.
    foreach ($matches as $match)
    {
        $selectors = array();

        // Trim each selector.
        foreach (explode(',', $match[1]) as $selector)
        {
            $selectors[] = trim($selector);
        }

        // Keep the selectors with the body.
        $rules[] = array($selectors, $match[2]);
    }

    return $rules;
}

/**
 * The body of the first rule whose whole selector list is exactly this one
 * selector.
 *
 * @param  string $css       Style sheet text with comments already removed.
 * @param  string $selector  For example ".btn.btn-primary".
 * @return string
 */
function _g2mlA11yTestRuleBody(string $css, string $selector): string
{
    foreach (_g2mlA11yTestRules($css) as $rule)
    {
        if (count($rule[0]) === 1 && $rule[0][0] === $selector)
        {
            return $rule[1];
        }
    }

    // Fail the test when no rule has this selector on its own.
    assert_true(false, 'The style sheet has no rule for ' . $selector);

    return '';
}

/**
 * The inside of the light-mode or dark-mode colour block.
 *
 * @param  string $css   Style sheet text with comments already removed.
 * @param  string $mode  "light" or "dark".
 * @return string
 */
function _g2mlA11yTestColourBlock(string $css, string $mode): string
{
    if ($mode === 'light')
    {
        $found = preg_match('~:root,\s*\[data-bs-theme="light"\]\s*\{(.*?)\n\}~s', $css, $matches);
    }
    else
    {
        $found = preg_match('~\n\[data-bs-theme="dark"\]\s*\{(.*?)\n\}~s', $css, $matches);
    }

    // Check the colour block was found.
    assert_same(1, $found, 'The ' . $mode . '-mode colour block was not found');

    return $matches[1];
}

/**
 * The value of a colour variable in one block (the first declaration, which
 * is the plain colour; the hover and pressed ones are checked separately).
 *
 * @param  string $block  Text of one colour block.
 * @param  string $name   For example "--g2ml-on-brand".
 * @return string
 */
function _g2mlA11yTestVariable(string $block, string $name): string
{
    $found = preg_match('~' . preg_quote($name, '~') . ':\s*([^;]+);~', $block, $matches);

    // Check the variable is defined in the block.
    assert_same(1, $found, 'The variable ' . $name . ' is not defined in that block');

    return trim($matches[1]);
}

/**
 * Turn "#rrggbb" or "rgba(r, g, b, a)" into [r, g, b, a].
 *
 * @param  string $value
 * @return array<int, float>
 */
function _g2mlA11yTestColour(string $value): array
{
    $value = trim($value);

    // A six-digit hex colour gives red, green and blue, with full opacity.
    if (preg_match('~^#([0-9a-fA-F]{6})$~', $value, $matches) === 1)
    {
        return array(
            (float) hexdec(substr($matches[1], 0, 2)),
            (float) hexdec(substr($matches[1], 2, 2)),
            (float) hexdec(substr($matches[1], 4, 2)),
            1.0,
        );
    }

    // An rgba colour gives its four numbers.
    if (preg_match('~^rgba\(\s*(\d+),\s*(\d+),\s*(\d+),\s*([0-9.]+)\s*\)$~', $value, $matches) === 1)
    {
        return array((float) $matches[1], (float) $matches[2], (float) $matches[3], (float) $matches[4]);
    }

    // Fail the test when the colour is in neither form.
    assert_true(false, 'Cannot read the colour: ' . $value);

    return array(0.0, 0.0, 0.0, 1.0);
}

/**
 * Lay a colour (which may be see-through) over a solid one.
 *
 * @param  array<int, float> $front
 * @param  array<int, float> $back
 * @return array<int, float>
 */
function _g2mlA11yTestLayer(array $front, array $back): array
{
    $alpha = $front[3];

    return array(
        ($front[0] * $alpha) + ($back[0] * (1 - $alpha)),
        ($front[1] * $alpha) + ($back[1] * (1 - $alpha)),
        ($front[2] * $alpha) + ($back[2] * (1 - $alpha)),
        1.0,
    );
}

/**
 * Mix two colours the way color-mix(in srgb, A pct%, B) does, rounding each
 * channel to a whole number as a browser does when it paints.
 *
 * @param  array<int, float> $first
 * @param  array<int, float> $second
 * @param  float             $percent  How much of the first colour (0 to 100).
 * @return array<int, float>
 */
function _g2mlA11yTestMix(array $first, array $second, float $percent): array
{
    $share = $percent / 100;

    return array(
        (float) round(($first[0] * $share) + ($second[0] * (1 - $share))),
        (float) round(($first[1] * $share) + ($second[1] * (1 - $share))),
        (float) round(($first[2] * $share) + ($second[2] * (1 - $share))),
        1.0,
    );
}

/**
 * WCAG relative luminance of a solid colour.
 *
 * @param  array<int, float> $colour
 * @return float
 */
function _g2mlA11yTestLuminance(array $colour): float
{
    $parts = array();

    // Go through red, green and blue.
    for ($index = 0; $index < 3; $index++)
    {
        $channel = $colour[$index] / 255;

        // Use the straight-line part of the curve for very dark channels.
        if ($channel <= 0.03928)
        {
            $parts[$index] = $channel / 12.92;
        }
        else
        {
            $parts[$index] = pow(($channel + 0.055) / 1.055, 2.4);
        }
    }

    return (0.2126 * $parts[0]) + (0.7152 * $parts[1]) + (0.0722 * $parts[2]);
}

/**
 * WCAG contrast ratio of a colour (laid over the background first if it is
 * see-through) against a solid background.
 *
 * @param  array<int, float> $foreground
 * @param  array<int, float> $background
 * @return float
 */
function _g2mlA11yTestRatio(array $foreground, array $background): float
{
    $solid = _g2mlA11yTestLayer($foreground, $background);
    $first = _g2mlA11yTestLuminance($solid);
    $other = _g2mlA11yTestLuminance($background);

    // Put the brighter of the two first.
    if ($first < $other)
    {
        $swap  = $first;
        $first = $other;
        $other = $swap;
    }

    return ($first + 0.05) / ($other + 0.05);
}

/**
 * Fail unless a pair of colours reaches the minimum ratio.
 *
 * @param  string            $label       Plain description of the pair.
 * @param  array<int, float> $foreground
 * @param  array<int, float> $background
 * @param  float             $minimum     4.5 for text, 3.0 for icons, outlines and rings.
 * @return void
 */
function _g2mlA11yTestAssertContrast(string $label, array $foreground, array $background, float $minimum): void
{
    $ratio = _g2mlA11yTestRatio($foreground, $background);

    // Fail the test when the ratio is below the minimum.
    assert_true(
        $ratio >= $minimum,
        $label . ' measures ' . number_format($ratio, 2) . ' to 1, but needs ' . number_format($minimum, 1) . ' to 1'
    );
}

/**
 * The hover or pressed colour of the primary brand colour in one block, worked
 * out from the color-mix() written in the style sheet.
 *
 * @param  string $block  Text of one colour block.
 * @param  string $name   "--g2ml-brand-primary-hover" or "--g2ml-brand-primary-active".
 * @return array<int, float>
 */
function _g2mlA11yTestMixedPrimary(string $block, string $name): array
{
    $found = preg_match(
        '~' . preg_quote($name, '~') . ':\s*color-mix\(in srgb, var\(--g2ml-brand-primary\) (\d+)%, (white|black)\);~',
        $block,
        $matches
    );

    // Check the colour-mix line was found.
    assert_same(1, $found, 'The color-mix() for ' . $name . ' was not found');

    // Read the brand colour.
    $primary = _g2mlA11yTestColour(_g2mlA11yTestVariable($block, '--g2ml-brand-primary'));

    // Pick white or black as the colour to mix the brand colour with.
    if ($matches[2] === 'white')
    {
        $other = array(255.0, 255.0, 255.0, 1.0);
    }
    else
    {
        $other = array(0.0, 0.0, 0.0, 1.0);
    }

    return _g2mlA11yTestMix($primary, $other, (float) $matches[1]);
}

/**
 * Every .php file under some folders of the repository (given relative to the
 * repository root), as paths relative to the repository root.
 *
 * @param  array<int, string> $folders
 * @param  array<int, string> $skipFragments  A file whose path contains any of these is left out.
 * @return array<int, string>
 */
function _g2mlA11yTestPhpFiles(array $folders, array $skipFragments): array
{
    $root  = dirname(__DIR__, 2);
    $files = array();

    // Go through each folder to be searched.
    foreach ($folders as $folder)
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root . '/' . $folder, FilesystemIterator::SKIP_DOTS)
        );

        // Go through each file found.
        foreach ($iterator as $fileInfo)
        {
            $path = str_replace('\\', '/', $fileInfo->getPathname());

            // Leave out files that are not PHP files.
            if (substr($path, -4) !== '.php')
            {
                continue;
            }

            // Work out the path relative to the root.
            $relative = substr($path, strlen($root) + 1);
            $skip     = false;

            // Check whether the path holds any fragment to be skipped.
            foreach ($skipFragments as $fragment)
            {
                if (strpos('/' . $relative, $fragment) !== false)
                {
                    $skip = true;
                }
            }

            // Keep the file when nothing says to skip it.
            if ($skip === false)
            {
                $files[] = $relative;
            }
        }
    }

    // Sort the list so the order is always the same.
    sort($files);

    return $files;
}

/**
 * The rows of seed 072 as key => English text.
 *
 * @return array<string, string>
 */
function _g2mlA11yTestSeedRows(): array
{
    $seed = _g2mlA11yTestRead('web/_sql/seeds/072_accessibility_translations.sql');
    $rows = array();

    // Pick out the English wording rows from the seed text.
    $matches = array();
    preg_match_all("~\\('en-GB', '([^']+)', '((?:[^']|'')*)', '([^']*)', 1\\)~", $seed, $matches, PREG_SET_ORDER);

    // Go through each row found.
    foreach ($matches as $match)
    {
        $rows[$match[1]] = str_replace("''", "'", $match[2]);
    }

    return $rows;
}

/**
 * Run a short PHP script in a separate process and give back its output.
 *
 * @param  string $body  PHP code without the opening tag.
 * @return string        Output, or an empty string if the process did not run.
 */
function _g2mlA11yTestChild(string $body): string
{
    $tempFile = tempnam(sys_get_temp_dir(), 'g2ml_a11y_');

    // Give back an empty string when no file could be made.
    if ($tempFile === false)
    {
        return '';
    }

    // Write a small PHP script into the file.
    file_put_contents($tempFile, '<?php' . "\n" . 'declare(strict_types=1);' . "\n" . $body);

    // Run the script and keep what it printed.
    $output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tempFile) . ' 2>/dev/null');

    // Delete the temporary file.
    unlink($tempFile);

    // Give back an empty string when the script could not be run.
    if (!is_string($output))
    {
        return '';
    }

    return $output;
}

/**
 * Print the cookie banner file in a separate process and return what it
 * printed. The stand-in functions say that consent is needed.
 *
 * @param  bool $withTranslate  True to define __() so that it echoes "[T:key]".
 * @return string               The HTML, or an empty string if the process failed.
 */
function _g2mlA11yTestBannerHtml(bool $withTranslate): string
{
    $root = dirname(__DIR__, 2);

    // Write the setup lines for a test script: stand-ins for the functions the banner needs.
    $body  = 'define(\'G2ML_INCLUDES\', ' . var_export($root . '/web/_includes', true) . ');' . "\n";
    $body .= 'function getSetting($key, $default = null) { return $default; }' . "\n";
    $body .= 'function g2ml_hasValidConsent() { return false; }' . "\n";
    $body .= 'function g2ml_generateCSRFToken($name) { return \'token\'; }' . "\n";
    $body .= 'function g2ml_mainSiteURL($path) { return $path; }' . "\n";

    // Add a stand-in for the translating function only when asked.
    if ($withTranslate === true)
    {
        $body .= 'function __(string $key, array $replacements = []): string { return \'[T:\' . $key . \']\'; }' . "\n";
    }

    // Capture the banner's output and print it as JSON.
    $body .= 'ob_start();' . "\n";
    $body .= 'require G2ML_INCLUDES . \'/cookie_banner.php\';' . "\n";
    $body .= 'echo json_encode([\'html\' => ob_get_clean()]);' . "\n";

    // Run the script and decode what it printed.
    $decoded = json_decode(_g2mlA11yTestChild($body), true);

    // Give back an empty string when the output could not be decoded.
    if (!is_array($decoded))
    {
        return '';
    }

    return (string) $decoded['html'];
}

// ============================================================================
// 🧭 Navigation bar: one constant colour, readable in both modes
// ============================================================================

// The navigation bar has one constant colour in both modes.
test('navigation bar: it has one constant colour in both modes, and everything on it passes 4.5 to 1 (#287)', function (): void
{
    $css   = _g2mlA11yTestCss();
    $light = _g2mlA11yTestColourBlock($css, 'light');
    $dark  = _g2mlA11yTestColourBlock($css, 'dark');

    // The three bar colours are written once, in the light block, and the dark
    // block must not repeat them: if it did, the bar could differ by mode again.
    foreach (array('--g2ml-nav-bg', '--g2ml-nav-fg', '--g2ml-nav-fg-soft') as $name)
    {
        _g2mlA11yTestVariable($light, $name);
        assert_false(strpos($dark, $name . ':') !== false, 'The dark block redefines ' . $name . ', so the bar could change with the colour mode');
    }

    // Check the bar takes its colour from the variable.
    $barRule = _g2mlA11yTestRuleBody($css, '.navbar.bg-primary');
    assert_contains('background-color: var(--g2ml-nav-bg) !important;', $barRule, 'The bar does not take its colour from --g2ml-nav-bg');

    // Read the bar colours.
    $bar  = _g2mlA11yTestColour(_g2mlA11yTestVariable($light, '--g2ml-nav-bg'));
    $text = _g2mlA11yTestColour(_g2mlA11yTestVariable($light, '--g2ml-nav-fg'));
    $soft = _g2mlA11yTestColour(_g2mlA11yTestVariable($light, '--g2ml-nav-fg-soft'));

    // Check the white text on the bar.
    _g2mlA11yTestAssertContrast('White text and icons on the bar', $text, $bar, 4.5);
    _g2mlA11yTestAssertContrast('The softer white of inactive links on the bar', $soft, $bar, 4.5);

    // Bootstrap's own "light" outline button is what Sign Up uses on the bar.
    _g2mlA11yTestAssertContrast('The Sign Up outline button on the bar', _g2mlA11yTestColour('#f8f9fa'), $bar, 4.5);

    // Menus that open from the bar are dark (Bootstrap's dark menu colours).
    _g2mlA11yTestAssertContrast('Menu text on the dark menu', _g2mlA11yTestColour('#dee2e6'), _g2mlA11yTestColour('#212529'), 4.5);
    _g2mlA11yTestAssertContrast('The current row of a menu', $text, $bar, 4.5);
});

// Navigation bar rules use the bar colours.
test('navigation bar: the inactive link, toggler and menu rules use the bar colours (#287)', function (): void
{
    $css = _g2mlA11yTestCss();

    // Check the inactive link uses the soft colour.
    $inactive = _g2mlA11yTestRuleBody($css, '.navbar[data-bs-theme="dark"] .nav-link:not(.active)');
    assert_contains('var(--g2ml-nav-fg-soft)', $inactive);

    // The signed-in name is a dropdown toggle; it must get the same colour.
    assert_false(strpos($css, ':not(.dropdown-toggle)') !== false, 'The user-menu toggle is excluded from the readable nav-link colour again');

    // Check the bar's own variables.
    $variables = _g2mlA11yTestFlat(_g2mlA11yTestRuleBody($css, 'nav.navbar[data-bs-theme="dark"]'));
    assert_contains('--bs-navbar-color: var(--g2ml-nav-fg-soft);', $variables);
    assert_contains('--bs-navbar-toggler-border-color: var(--g2ml-nav-fg-soft);', $variables);
    assert_contains('--g2ml-focus-color: var(--g2ml-nav-fg);', $variables, 'The ring on the bar is no longer white');

    // Check the menu icon is solid white.
    $icon = _g2mlA11yTestRuleBody($css, 'nav.navbar[data-bs-theme="dark"] .navbar-toggler-icon');
    assert_contains('rgb%28255, 255, 255%29', $icon, 'The menu icon is no longer solid white');

    // Check the dropdown menu uses the bar colour for its active row.
    $menu = _g2mlA11yTestFlat(_g2mlA11yTestRuleBody($css, 'nav.navbar .dropdown-menu'));
    assert_contains('--bs-dropdown-link-active-bg: var(--g2ml-nav-bg);', $menu);
});

// The navigation markup keeps its fallback classes and its logo sizes.
test('navigation bar: the markup keeps its fallback classes, and the logo has real sizes on a white chip (#287)', function (): void
{
    $nav = _g2mlA11yTestRead('web/_includes/nav.php');

    // bg-primary stays so the bar still has a colour if the style sheet fails to load.
    assert_contains('<nav class="navbar navbar-expand-lg bg-primary" data-bs-theme="dark"', $nav);
    assert_contains('<span class="d-inline-block bg-white rounded px-2 py-1">', $nav, 'The nav logo is no longer on a white chip');
    assert_false(strpos($nav, 'width="auto"') !== false, 'The nav logo has width="auto", which is not a valid value');

    // Read the footer file and check its logo.
    $footer = _g2mlA11yTestRead('web/_includes/footer.php');
    assert_contains('bg-white rounded px-2 py-1', $footer, 'The footer logo is no longer on a white chip');
    assert_false(strpos($footer, 'width="auto"') !== false, 'The footer logo has width="auto", which is not a valid value');
});

// ============================================================================
// 🔘 Buttons: every state passes in both modes
// ============================================================================

// Buttons in light mode.
test('buttons: in light mode every button state passes (#287)', function (): void
{
    $css   = _g2mlA11yTestCss();
    $block = _g2mlA11yTestColourBlock($css, 'light');

    // Read the colours for the buttons.
    $onBrand  = _g2mlA11yTestColour(_g2mlA11yTestVariable($block, '--g2ml-on-brand'));
    $primary  = _g2mlA11yTestColour(_g2mlA11yTestVariable($block, '--g2ml-brand-primary'));
    $hover    = _g2mlA11yTestMixedPrimary($block, '--g2ml-brand-primary-hover');
    $pressed  = _g2mlA11yTestMixedPrimary($block, '--g2ml-brand-primary-active');
    $inkOne   = _g2mlA11yTestColour(_g2mlA11yTestVariable($block, '--g2ml-ink-primary'));
    $inkTwo   = _g2mlA11yTestColour(_g2mlA11yTestVariable($block, '--g2ml-ink-secondary'));
    $focus    = _g2mlA11yTestColour(_g2mlA11yTestVariable($block, '--g2ml-focus-color'));

    // Bootstrap's page backgrounds in light mode: body, light panels, and the grey of tables and cards.
    $pages = array('#ffffff', '#f8f9fa', '#e9ecef');

    // Check each button state's text on its fill.
    _g2mlA11yTestAssertContrast('Primary button text (normal)', $onBrand, $primary, 4.5);
    _g2mlA11yTestAssertContrast('Primary button text (hover)', $onBrand, $hover, 4.5);
    _g2mlA11yTestAssertContrast('Primary button text (pressed)', $onBrand, $pressed, 4.5);
    _g2mlA11yTestAssertContrast('Outline-primary hover text on its fill', $onBrand, $inkOne, 4.5);
    _g2mlA11yTestAssertContrast('Outline-secondary hover text on its fill', $onBrand, $inkTwo, 4.5);

    // Check the outline and ring colours on each page background.
    foreach ($pages as $page)
    {
        $background = _g2mlA11yTestColour($page);

        // Check the contrast on this background.
        _g2mlA11yTestAssertContrast('Outline-primary text on ' . $page, $inkOne, $background, 4.5);
        _g2mlA11yTestAssertContrast('Outline-secondary text on ' . $page, $inkTwo, $background, 4.5);
        _g2mlA11yTestAssertContrast('Primary button edge on ' . $page, $primary, $background, 3.0);
        _g2mlA11yTestAssertContrast('Focus ring on ' . $page, $focus, $background, 3.0);
    }
});

// Buttons in dark mode.
test('buttons: in dark mode every button state passes (#287)', function (): void
{
    $css   = _g2mlA11yTestCss();
    $block = _g2mlA11yTestColourBlock($css, 'dark');

    // Read the colours for the buttons.
    $onBrand = _g2mlA11yTestColour(_g2mlA11yTestVariable($block, '--g2ml-on-brand'));
    $primary = _g2mlA11yTestColour(_g2mlA11yTestVariable($block, '--g2ml-brand-primary'));
    $hover   = _g2mlA11yTestMixedPrimary($block, '--g2ml-brand-primary-hover');
    $pressed = _g2mlA11yTestMixedPrimary($block, '--g2ml-brand-primary-active');
    $inkOne  = _g2mlA11yTestColour(_g2mlA11yTestVariable($block, '--g2ml-ink-primary'));
    $inkTwo  = _g2mlA11yTestColour(_g2mlA11yTestVariable($block, '--g2ml-ink-secondary'));
    $danger  = _g2mlA11yTestColour(_g2mlA11yTestVariable($block, '--g2ml-brand-danger'));
    $success = _g2mlA11yTestColour(_g2mlA11yTestVariable($block, '--g2ml-brand-success'));
    $focus   = _g2mlA11yTestColour(_g2mlA11yTestVariable($block, '--g2ml-focus-color'));

    // Check each primary button state.
    _g2mlA11yTestAssertContrast('Primary button text (normal)', $onBrand, $primary, 4.5);
    _g2mlA11yTestAssertContrast('Primary button text (hover)', $onBrand, $hover, 4.5);
    _g2mlA11yTestAssertContrast('Primary button text (pressed)', $onBrand, $pressed, 4.5);

    // Check the hover text of each outline button on its fill.
    foreach (array('Outline-primary' => $inkOne, 'Outline-secondary' => $inkTwo, 'Outline-danger' => $danger, 'Outline-success' => $success) as $name => $ink)
    {
        _g2mlA11yTestAssertContrast($name . ' hover text on its fill', $onBrand, $ink, 4.5);
    }

    // Bootstrap's page backgrounds in dark mode: body, and the slightly lighter panels.
    foreach (array('#212529', '#2b3035') as $page)
    {
        $background = _g2mlA11yTestColour($page);

        // Check the contrast on this background.
        _g2mlA11yTestAssertContrast('Outline-primary text on ' . $page, $inkOne, $background, 4.5);
        _g2mlA11yTestAssertContrast('Outline-secondary text on ' . $page, $inkTwo, $background, 4.5);
        _g2mlA11yTestAssertContrast('Outline-danger text on ' . $page, $danger, $background, 4.5);
        _g2mlA11yTestAssertContrast('Outline-success text on ' . $page, $success, $background, 4.5);
        _g2mlA11yTestAssertContrast('Primary button edge on ' . $page, $primary, $background, 3.0);
        _g2mlA11yTestAssertContrast('Focus ring on ' . $page, $focus, $background, 3.0);
    }
});

// Each button rule sets the text colour for every state.
test('buttons: each button rule sets the text colour for normal, hover, pressed and disabled (#287)', function (): void
{
    $css = _g2mlA11yTestCss();

    // Bootstrap's keyboard-focus colours copy its hover colours, so setting
    // the four colours here is what makes a focused button follow the brand.
    $selectors = array(
        '.btn.btn-primary',
        '.btn.btn-outline-primary',
        '.btn.btn-outline-secondary',
        '[data-bs-theme="dark"] .btn.btn-outline-danger',
        '[data-bs-theme="dark"] .btn.btn-outline-success',
    );

    // Go through each button selector.
    foreach ($selectors as $selector)
    {
        $body = _g2mlA11yTestRuleBody($css, $selector);

        // Check each of the four colour properties is set.
        foreach (array('--bs-btn-color:', '--bs-btn-hover-color:', '--bs-btn-active-color:', '--bs-btn-disabled-color:') as $property)
        {
            assert_contains($property, $body, $selector . ' does not set ' . $property);
        }
    }

    // The filled button must not fall back to Bootstrap's white text in dark mode.
    assert_contains('--bs-btn-color: var(--g2ml-on-brand);', _g2mlA11yTestFlat(_g2mlA11yTestRuleBody($css, '.btn.btn-primary')));
});

// ============================================================================
// 🔦 Focus ring: every kind of control gets it, and nothing turns it off
// ============================================================================

// One rule gives each kind of control the 3px ring.
test('focus ring: one rule gives buttons, menu links, text boxes and tick boxes the 3px ring (#287)', function (): void
{
    $css   = _g2mlA11yTestCss();
    $found = false;

    // The controls that must be listed.
    $needed = array(
        '.btn:focus-visible',
        '.btn-close:focus-visible',
        '.nav-link:focus-visible',
        '.navbar-toggler:focus-visible',
        '.form-control:focus-visible',
        '.form-select:focus-visible',
        '.form-check-input:focus-visible',
        '.form-range:focus-visible',
        '.dropdown-item:focus-visible',
    );

    // Go through each rule that draws the 3px ring.
    foreach (_g2mlA11yTestRules($css) as $rule)
    {
        if (strpos($rule[1], 'outline: 3px solid var(--g2ml-focus-color);') === false)
        {
            continue;
        }

        // Collect the selectors that start with the word html.
        $listed = array();

        foreach ($rule[0] as $selector)
        {
            // The leading "html " makes each rule outweigh Bootstrap's own focus rules.
            if (substr($selector, 0, 5) === 'html ')
            {
                $listed[] = substr($selector, 5);
            }
        }

        // Work out which needed controls are missing from the rule.
        $missing = array_diff($needed, $listed);

        // When none is missing, the rule is the one wanted.
        if (count($missing) === 0)
        {
            $found = true;

            // Bootstrap draws its own faint glow with box-shadow; two rings would stack.
            assert_contains('box-shadow: none;', $rule[1], 'The ring rule leaves Bootstrap\'s faint glow switched on');
        }
    }

    // Check a matching rule was found.
    assert_true($found, 'No rule gives every one of these controls the 3px ring: ' . implode(', ', $needed));

    // The plain rule for links and everything else stays.
    $plain = _g2mlA11yTestRuleBody($css, '*:focus-visible');
    assert_contains('outline: 3px solid var(--g2ml-focus-color);', $plain);
});

// Nothing switches the outline off.
test('focus ring: nothing switches the outline off on a focused control (#287)', function (): void
{
    foreach (_g2mlA11yTestRules(_g2mlA11yTestCss()) as $rule)
    {
        $focused = false;

        // Go through the rule's selectors.
        foreach ($rule[0] as $selector)
        {
            if (strpos($selector, ':focus') !== false)
            {
                $focused = true;
            }
        }

        // Skip rules that are not about focus.
        if ($focused === false)
        {
            continue;
        }

        // Check whether the rule turns the outline off.
        $switchedOff = preg_match('~outline(-width)?:\s*(none|0)\s*(;|$)~', $rule[1]) === 1;

        // Fail when a focus rule turns the outline off.
        assert_false($switchedOff, 'A focus rule turns the outline off: ' . implode(', ', $rule[0]));
    }
});

// The ring colours reach 3 to 1.
test('focus ring: the ring colours reach 3 to 1 on the bar and on both page backgrounds (#287)', function (): void
{
    $css   = _g2mlA11yTestCss();
    $light = _g2mlA11yTestColourBlock($css, 'light');
    $bar   = _g2mlA11yTestColour(_g2mlA11yTestVariable($light, '--g2ml-nav-bg'));
    $white = _g2mlA11yTestColour(_g2mlA11yTestVariable($light, '--g2ml-nav-fg'));

    // Check the white ring on the navigation bar.
    _g2mlA11yTestAssertContrast('The white ring on the navigation bar', $white, $bar, 3.0);

    // The skip link is the same blue as the bar, so its ring is white too.
    $skip = _g2mlA11yTestRuleBody($css, '.skip-to-content:focus-visible');
    assert_contains('outline-color: var(--g2ml-skip-color);', $skip);
    _g2mlA11yTestAssertContrast('The white ring on the skip link', _g2mlA11yTestColour(_g2mlA11yTestVariable($light, '--g2ml-skip-color')), _g2mlA11yTestColour(_g2mlA11yTestVariable($light, '--g2ml-skip-bg')), 3.0);
});

// ============================================================================
// 🦶 Footer headings
// ============================================================================

// The footer's two column titles are level 2 headings.
test('footer: the two column titles are level 2 headings drawn at the old size, with no level 6 left (#287)', function (): void
{
    $footer = _g2mlA11yTestRead('web/_includes/footer.php');

    // Check the footer has no level 6 heading and has two level 2 titles.
    assert_false(strpos($footer, '<h6') !== false, 'The footer still has an h6, which skips heading levels');
    assert_same(2, substr_count($footer, '<h2 class="h6">'), 'The footer should have two h2 titles drawn with the h6 class');
});

// ============================================================================
// 🍪 Cookie banner
// ============================================================================

// The cookie banner is printed straight after the skip link.
test('cookie banner: header.php prints it straight after the skip link, and footer.php no longer does (#287)', function (): void
{
    $header = _g2mlA11yTestRead('web/_includes/header.php');
    $footer = _g2mlA11yTestRead('web/_includes/footer.php');

    // Find where the skip link and the banner are printed in the header.
    $skipPosition   = strpos($header, 'echo skipToContent();');
    $bannerPosition = strpos($header, "'cookie_banner.php'");

    // Check both are there, in the right order.
    assert_true($skipPosition !== false, 'header.php no longer prints the skip link');
    assert_true($bannerPosition !== false, 'header.php does not include the cookie banner');
    assert_true($bannerPosition > $skipPosition, 'The cookie banner is printed before the skip link');

    // Check the footer no longer prints the banner.
    assert_same(0, preg_match('~require(_once)?[^;]*cookie_banner\\.php~', $footer), 'footer.php prints the banner again');
});

// The cookie banner is a labelled region below the dialog backdrop.
test('cookie banner: it is a labelled region with no heading of its own, below the dialog backdrop (#287)', function (): void
{
    $html = _g2mlA11yTestBannerHtml(false);

    // Check the banner process returned some HTML.
    assert_true($html !== '', 'The banner process did not return any HTML');

    // Find where the preferences dialog starts.
    $dialogPosition = strpos($html, 'id="g2ml-cookie-modal"');
    assert_true($dialogPosition !== false, 'The preferences dialog is missing from the banner file');

    // Keep only the banner part, before the dialog.
    $bannerOnly = substr($html, 0, (int) $dialogPosition);

    // Check the banner has no heading, and that it is labelled.
    assert_same(0, preg_match('~<h[1-6]\b~i', $bannerOnly), 'The banner has a heading element, which would come before the page\'s own heading');
    assert_contains('role="region"', $bannerOnly);
    assert_contains('aria-labelledby="cookie-banner-title"', $bannerOnly);
    assert_contains('id="cookie-banner-title"', $bannerOnly, 'The element that names the banner is missing');
    assert_contains('id="cookie-banner-desc"', $bannerOnly);

    // Bootstrap's dialog backdrop is 1050 and the dialog is 1055.
    assert_same(1, preg_match('~z-index:\s*(\d+)~', $bannerOnly, $matches), 'The banner has no z-index');
    assert_true((int) $matches[1] < 1050, 'The banner sits above the preferences dialog backdrop');
    assert_true((int) $matches[1] > 1030, 'The banner must sit above anything Bootstrap pins with fixed-top (z-index 1030)');

    // The dialog's own title is a level 2 heading, and the dialog is separate from the page outline.
    assert_contains('<h2 class="modal-title h5" id="cookie-modal-title">', $html);
});

// The cookie banner's link says what it opens, and its words are translated.
test('cookie banner: the link says what it opens, and the words are translated (#287)', function (): void
{
    $plain = _g2mlA11yTestBannerHtml(false);

    // Find the cookie policy link.
    assert_same(1, preg_match('~<a href="/legal/cookies"[^>]*>(.*?)</a>~s', $plain, $matches), 'The cookie policy link was not found');

    // Read the link's visible name with the markup stripped.
    $name = trim((string) preg_replace('~\s+~', ' ', strip_tags($matches[1])));
    assert_same('Learn more about our cookie policy', $name, 'The link\'s name does not say what it opens');
    assert_contains('<span class="visually-hidden"> about our cookie policy</span>', $matches[1], 'The extra words are not hidden');

    // Make the banner again with the translating function present.
    $translated = _g2mlA11yTestBannerHtml(true);

    // Check both pieces of wording go through the translating function.
    assert_contains('[T:cookie.learn_more]', $translated);
    assert_contains('[T:cookie.learn_more_suffix]', $translated, 'The hidden words do not go through __()');
});

// Every element the cookie script looks for is still in the banner.
test('cookie banner: every element cookie-consent.js looks for is still there (#287)', function (): void
{
    $script = _g2mlA11yTestRead('web/Go2My.Link/public_html/js/cookie-consent.js');
    $html   = _g2mlA11yTestBannerHtml(false);

    // Check the banner process returned some HTML.
    assert_true($html !== '', 'The banner process did not return any HTML');

    // Find every element name the script looks up.
    $found = preg_match_all("~getElementById\\('([^']+)'\\)~", $script, $matches);
    assert_true($found > 0, 'cookie-consent.js does not look for any element');

    // main-content belongs to the page, not to the banner.
    foreach (array_unique($matches[1]) as $id)
    {
        if ($id === 'main-content')
        {
            continue;
        }

        // Check the banner has that element.
        assert_contains('id="' . $id . '"', $html, 'cookie-consent.js looks for #' . $id . ', which the banner no longer prints');
    }
});

// The banner's height is shared with the page.
test('cookie banner: its height is shared with the page so keyboard focus is not hidden behind it (#287)', function (): void
{
    $script = _g2mlA11yTestRead('web/Go2My.Link/public_html/js/cookie-consent.js');
    $css    = _g2mlA11yTestCss();

    // Check the script sets and removes the height variable.
    assert_contains("'--g2ml-cookie-banner-height'", $script);
    assert_contains("removeProperty('--g2ml-cookie-banner-height')", $script, 'The space is not given back when the banner is dismissed');

    // Check the style sheet uses the height variable and limits the banner's height.
    assert_contains('scroll-padding-bottom: var(--g2ml-cookie-banner-height, 0px);', $css);
    assert_contains('padding-bottom: var(--g2ml-cookie-banner-height, 0px);', $css);
    assert_contains('max-height: 40vh;', _g2mlA11yTestRuleBody($css, '#g2ml-cookie-banner'), 'The banner may grow taller than 40% of the window');
});

// ============================================================================
// 🔔 Alert boxes
// ============================================================================

// Every alert box in the site has a role.
test('alert boxes: every one in the site has a role (#287)', function (): void
{
    $files    = _g2mlA11yTestPhpFiles(array('web'), array('/_libraries/', '/email_templates/', '/assets/'));
    $problems = array();

    // Go through every PHP file found.
    foreach ($files as $file)
    {
        $source  = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);
        $matches = array();

        // The tag may hold a PHP block, and the end of that block must not end the tag early.
        preg_match_all('~<(?:div|p|span|section|aside)\b((?:\?>|[^>])*)>~', $source, $matches, PREG_SET_ORDER);

        // Go through each tag found.
        foreach ($matches as $match)
        {
            if (preg_match('~\bclass="([^"]*)"~', $match[1], $classMatch) !== 1)
            {
                continue;
            }

            // Split the tag's classes.
            $classes = preg_split('~\s+~', trim($classMatch[1]));

            // Record the tag when it is an alert with no role.
            if (is_array($classes) && in_array('alert', $classes, true) && strpos($match[1], 'role=') === false)
            {
                $problems[] = $file . ': ' . substr(_g2mlA11yTestFlat($match[0]), 0, 80);
            }
        }
    }

    // Check no alert box was missing a role.
    assert_same(0, count($problems), 'These alert boxes have no role: ' . implode(' | ', $problems));
});

// ============================================================================
// 🔗 Links that open a new tab
// ============================================================================

// The new-tab notice helper adds hidden words only to links that open a new tab.
test('new-tab notice: the helper adds visually hidden words, and only to links that open a new tab (#287)', function (): void
{
    assert_same('<span class="visually-hidden"> (opens in a new tab)</span>', newTabNotice());
    assert_same('<span id="note" class="visually-hidden"> (opens in a new tab)</span>', newTabNotice('note'));

    // Check the helper on a sample of links.
    $notice = newTabNotice();
    $input  = 'See <a href="/a" target="_blank" rel="noopener">One</a> and <a rel="x" href="/b">Two</a> and <a rel="x" target="_blank" href="/c">Three</a>.';
    $wanted = 'See <a href="/a" target="_blank" rel="noopener">One' . $notice . '</a> and <a rel="x" href="/b">Two</a> and <a rel="x" target="_blank" href="/c">Three' . $notice . '</a>.';

    // Check the links are changed as wanted and a text with no links is left alone.
    assert_same($wanted, newTabNoticeInLinks($input));
    assert_same('No links here.', newTabNoticeInLinks('No links here.'));
});

// When the translation comes back as its own key, the English is used instead.
test('new-tab notice: when the translation comes back as its own key, the English is used instead (#287)', function (): void
{
    $root = dirname(__DIR__, 2);

    // Run the helper with a translating function that returns the key.
    $body  = 'function __(string $key, array $replacements = []): string { return $key; }' . "\n";
    $body .= 'require ' . var_export($root . '/web/_includes/accessibility.php', true) . ';' . "\n";
    $body .= 'echo newTabNotice();' . "\n";

    // Check the English is used.
    assert_same('<span class="visually-hidden"> (opens in a new tab)</span>', _g2mlA11yTestChild($body));

    // Run the helper with a translating function that wraps the key.
    $body  = 'function __(string $key, array $replacements = []): string { return \'[T:\' . $key . \']\'; }' . "\n";
    $body .= 'require ' . var_export($root . '/web/_includes/accessibility.php', true) . ';' . "\n";
    $body .= 'echo newTabNotice();' . "\n";

    // Check the notice goes through the translating function.
    assert_contains('[T:common.opens_new_tab]', _g2mlA11yTestChild($body), 'The notice does not go through __()');
});

// Every link that opens a new tab, outside LinksPages, says so.
test('new-tab notice: every link that opens a new tab, outside LinksPages, says so (#287)', function (): void
{
    $files    = _g2mlA11yTestPhpFiles(
        array('web/_includes', 'web/Go2My.Link/public_html/pages', 'web/Go2My.Link/_admin/public_html/pages'),
        array('/web/_includes/accessibility.php', '/email_templates/')
    );
    $problems = array();
    $checked  = 0;

    // Go through every PHP file found.
    foreach ($files as $file)
    {
        $source  = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);
        $matches = array();

        // The opening tag may hold a PHP block, and the end of that block must not end the tag early.
        preg_match_all('~<a\b((?:\?>|[^>])*?\btarget="_blank"(?:\?>|[^>])*)>(.*?)</a>~is', $source, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        // Go through each new-tab link found.
        foreach ($matches as $match)
        {
            $checked++;

            // Read the link's opening tag and its text.
            $opening = $match[1][0];
            $inside  = $match[2][0];

            // A link that already has the notice is fine.
            if (strpos($inside, 'newTabNotice(') !== false)
            {
                continue;
            }

            // A link whose text is filled in by JavaScript points at a hidden note beside it.
            if (preg_match('~aria-describedby="([^"]+)"~', $opening, $described) === 1 && strpos($source, "newTabNotice('" . $described[1] . "')") !== false)
            {
                continue;
            }

            // A sentence held in a PHP string goes through the helper that adds the words to every such link.
            $lineStart  = (int) strrpos(substr($source, 0, $match[0][1]), "\n");
            $linePrefix = substr($source, $lineStart, $match[0][1] - $lineStart);

            // A link in a sentence held in a PHP string is fine when the file uses the helper for sentences.
            if (strpos($source, 'echo newTabNoticeInLinks(') !== false && strpos($linePrefix, "= '") !== false)
            {
                continue;
            }

            // Record the link as one that does not say it opens a new tab.
            $problems[] = $file . ': ' . substr(_g2mlA11yTestFlat($match[0][0]), 0, 80);
        }
    }

    // Eleven links in plain HTML and one inside a PHP string were there when this check was written.
    assert_true($checked >= 12, 'Only ' . $checked . ' target="_blank" links were found, so this check may be looking in the wrong place');
    assert_same(0, count($problems), 'These links open a new tab without saying so: ' . implode(' | ', $problems));
});

// ============================================================================
// 📋 Copy buttons, repeated ids and long addresses
// ============================================================================

// The copy buttons' accessible names change along with their words.
test('copy buttons: the accessible name changes along with the words on the button (#287)', function (): void
{
    $app = _g2mlA11yTestRead('web/Go2My.Link/public_html/js/app.js');

    // Check the home page script keeps the button's name in step.
    assert_contains("copyBtn.setAttribute('aria-label', copiedText);", $app, 'The home page copy button keeps its old name after copying');
    assert_contains("copyBtn.setAttribute('aria-label', originalLabel);", $app, 'The home page copy button does not get its name back');

    // The pages that have copy buttons.
    $pages = array(
        'web/Go2My.Link/public_html/pages/home.php',
        'web/Go2My.Link/_admin/public_html/pages/api-keys/index.php',
        'web/Go2My.Link/_admin/public_html/pages/links/create/index.php',
    );

    // Check each page translates its copied wording.
    foreach ($pages as $page)
    {
        $source = _g2mlA11yTestRead($page);

        // Check the page has the translated wording and uses it.
        assert_contains('data-copied-text="', $source, $page . ' has no translated "Copied!" for its copy button');
        assert_contains("__('common.copied')", $source, $page . ' does not translate "Copied!"');
    }

    // The two dashboard buttons rename themselves in their own click code.
    foreach (array_slice($pages, 1) as $page)
    {
        assert_contains("b.setAttribute('aria-label',t)", _g2mlA11yTestRead($page), $page . ' does not rename its copy button');
    }
});

// The consent page reuses no id from the cookie banner.
test('consent page: it reuses no id from the cookie banner, and every aria-describedby points at an id it has (#287)', function (): void
{
    $banner  = _g2mlA11yTestRead('web/_includes/cookie_banner.php');
    $consent = _g2mlA11yTestRead('web/Go2My.Link/_admin/public_html/pages/privacy/consent/index.php');

    // Collect the ids used in the banner.
    preg_match_all('~\bid="([^"]+)"~', $banner, $bannerIds);
    assert_true(count($bannerIds[1]) > 0, 'No ids were found in the cookie banner');

    // Check the consent page uses none of them.
    foreach (array_unique($bannerIds[1]) as $id)
    {
        assert_false(strpos($consent, 'id="' . $id . '"') !== false, 'The consent page uses id="' . $id . '", which the cookie banner also uses');
    }

    // Collect what the consent page's descriptions point at.
    preg_match_all('~aria-describedby="([^"]+)"~', $consent, $described);

    // Check each of those ids exists on the page.
    foreach (array_unique($described[1]) as $id)
    {
        assert_contains('id="' . $id . '"', $consent, 'aria-describedby points at #' . $id . ', which the consent page does not have');
    }
});

// The LinksPage editor lets a long address wrap.
test('long addresses: the LinksPage editor lets a long address wrap instead of widening the page (#287)', function (): void
{
    $source = _g2mlA11yTestRead('web/Go2My.Link/_admin/public_html/pages/linkspage/edit/index.php');

    // Find the wrapper and the address in the editor's source.
    $wrapper = strpos($source, '<div class="text-break">');
    $address = strpos($source, "\$itemRow['itemURL']");

    // Check both exist and the address is inside the wrapper.
    assert_true($wrapper !== false, 'The link list has no text-break wrapper');
    assert_true($address !== false, 'The link list no longer prints the address');
    assert_true($wrapper < $address && ($address - $wrapper) < 2500, 'The address is not inside the text-break wrapper');

    // Check the public address line wraps too.
    assert_contains('<p class="text-body-secondary text-break">', $source, 'The public address line does not wrap');
});

// ============================================================================
// 🌍 Seed 072: every new piece of wording, with the same English as the fallback
// ============================================================================

// Seed 072 holds exactly the three new keys.
test('seed 072: it holds exactly the three new keys, INSERT IGNORE, en-GB and verified (#287)', function (): void
{
    $seed = _g2mlA11yTestRead('web/_sql/seeds/072_accessibility_translations.sql');
    $rows = _g2mlA11yTestSeedRows();

    // Read the keys the seed defines.
    $keys = array_keys($rows);
    sort($keys);

    // Check they are exactly the three new keys.
    assert_same(
        array('common.copied', 'common.opens_new_tab', 'cookie.learn_more_suffix'),
        $keys,
        'Seed 072 does not hold exactly the three new keys'
    );

    // Check the seed's row count and its insert style.
    assert_same(3, count($rows));
    assert_contains('INSERT IGNORE INTO tblTranslations (localeCode, translationKey, translationValue, context, isVerified)', $seed);
    assert_same(0, preg_match('~^\s*INSERT\s+INTO~mi', $seed), 'The seed has a plain INSERT, which would fail on a second run');

    // No other seed may define the same keys.
    foreach (glob(dirname(__DIR__, 2) . '/web/_sql/seeds/*.sql') as $other)
    {
        if (basename($other) === '072_accessibility_translations.sql')
        {
            continue;
        }

        // Read the other seed file.
        $text = (string) file_get_contents($other);

        // Check this seed does not define any of the same keys.
        foreach (array_keys($rows) as $key)
        {
            assert_false(strpos($text, "'en-GB', '" . $key . "'") !== false, basename($other) . ' also defines ' . $key);
        }
    }
});

// The English matches the fallback written where each key is used.
test('seed 072: the English matches the fallback written where each key is used (#287)', function (): void
{
    $rows = _g2mlA11yTestSeedRows();

    // Check the helper's English and translating call.
    $accessibility = _g2mlA11yTestRead('web/_includes/accessibility.php');
    assert_contains("\$notice = '" . $rows['common.opens_new_tab'] . "';", $accessibility, 'The helper\'s English differs from the seed');
    assert_contains("__('common.opens_new_tab')", $accessibility);

    // Check the banner's English and translating call.
    $banner = _g2mlA11yTestRead('web/_includes/cookie_banner.php');
    assert_contains("__('cookie.learn_more_suffix')", $banner);
    assert_contains("echo '" . $rows['cookie.learn_more_suffix'] . "';", $banner, 'The banner\'s English differs from the seed');

    // The pages that have copy buttons.
    $copyPages = array(
        'web/Go2My.Link/public_html/pages/home.php',
        'web/Go2My.Link/_admin/public_html/pages/api-keys/index.php',
        'web/Go2My.Link/_admin/public_html/pages/links/create/index.php',
    );

    // Check each page's English for the copied wording.
    foreach ($copyPages as $page)
    {
        assert_contains("echo '" . $rows['common.copied'] . "';", _g2mlA11yTestRead($page), $page . ' has different English for the copied message');
    }

    // Check the home page script's English.
    assert_contains("copiedText = '" . $rows['common.copied'] . "';", _g2mlA11yTestRead('web/Go2My.Link/public_html/js/app.js'), 'app.js has different English for the copied message');
});
