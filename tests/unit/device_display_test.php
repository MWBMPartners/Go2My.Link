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
 * 🧪 Unit tests — pages that follow the visitor's device (#354, D-079, D-080)
 * ============================================================================
 *
 * Every page that does not use the shared header is listed here. The colours
 * are read from the pages' own CSS and measured for the four things a device
 * can ask for: light or dark, with or without more contrast.
 *
 *   - normal:        text 4.5 to 1, edges and rings 3 to 1;
 *   - more contrast: text 7 to 1, edges and rings 4.5 to 1.
 *
 * What this cannot see: how a real browser or a Windows high-contrast theme
 * draws a page. That needs a person (PRE_LAUNCH_CHECKLIST row A72).
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #354
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

require_once __DIR__ . '/accessibility_contrast_focus_test.php'; // The contrast arithmetic.
require_once __DIR__ . '/display_css_reader.php'; // The style sheet reader.
require_once dirname(__DIR__, 2) . '/web/_functions/device_display.php'; // The shared rules.
require_once dirname(__DIR__, 2) . '/web/Lnks.page/_functions/linkspage_renderer.php'; // LinksPages.
require_once dirname(__DIR__, 2) . '/web/_functions/error_page.php'; // The server fault page.
require_once dirname(__DIR__, 2) . '/web/_functions/test_gate.php'; // The test-copy sign-in page.

/**
 * One file under web/.
 */
function g2mlDeviceTest_read(string $path): string // Read a source file.
{
    $text = file_get_contents(dirname(__DIR__, 2) . '/web/' . $path); // The contents.
    assert_true(is_string($text), 'Cannot read web/' . $path); // It must exist.

    return (string) $text; // As text.
}

/**
 * The text of every <style> element of a page, joined in order.
 */
function g2mlDeviceTest_styles(string $html): string // Pick out the CSS.
{
    preg_match_all('~<style[^>]*>(.*?)</style>~s', $html, $found); // Every style element.
    assert_true(count($found[1]) > 0, 'The page has no style element'); // There must be one.

    return implode("\n", $found[1]); // All of it.
}

/**
 * What one device sees: for each selector, its declarations after every rule
 * that applies, in the order written.
 *
 * @param  array<int, string> $asked  Any of 'dark', 'more', 'forced', 'motion'.
 * @return array<string, array<string, string>>
 */
function g2mlDeviceTest_state(string $css, array $asked): array // Work out one device's rules.
{
    $needs = array( // Each media block, and what the device must ask for.
        '@media (prefers-color-scheme: dark)'                              => array('dark'), // A media block and what it needs.
        '@media (prefers-color-scheme:dark)'                               => array('dark'), // A media block and what it needs.
        '@media (prefers-contrast: more)'                                  => array('more'), // A media block and what it needs.
        '@media (prefers-contrast:more)'                                   => array('more'), // A media block and what it needs.
        '@media (prefers-contrast: more) and (prefers-color-scheme: dark)' => array('more', 'dark'), // A media block and what it needs.
        '@media (prefers-contrast:more) and (prefers-color-scheme:dark)'   => array('more', 'dark'), // A media block and what it needs.
        '@media (forced-colors: active)'                                   => array('forced'), // A media block and what it needs.
        '@media (forced-colors:active)'                                    => array('forced'), // A media block and what it needs.
        '@media (prefers-reduced-motion: reduce)'                          => array('motion'), // A media block and what it needs.
        '@media (prefers-reduced-motion:reduce)'                           => array('motion'), // A media block and what it needs.
    );
    $state = array(); // The answer.

    foreach (g2mlCssReader_rules($css) as $rule) // Every rule, in order.
    {
        $applies = true; // Until a block says otherwise.

        foreach ($rule['media'] as $block) // Each block around the rule.
        {
            if (!isset($needs[$block]) || array_diff($needs[$block], $asked) !== array()) // Unknown block, or not asked for.
            {
                $applies = false; // Left out.
            }
        }

        if (!$applies) // Not for this device.
        {
            continue; // Next rule.
        }

        foreach ($rule['selectors'] as $selector) // Each selector.
        {
            foreach ($rule['declarations'] as $property => $value) // Each declaration.
            {
                $state[$selector][$property] = $value; // The later one wins.
            }
        }
    }

    return $state; // This device's rules.
}

/**
 * The four colour devices, with the limits each must meet.
 *
 * @return array<string, array{asked: array<int, string>, text: float, edge: float}>
 */
function g2mlDeviceTest_devices(): array // Light and dark, normal and more contrast.
{
    return array( // The four devices.
        'light'      => array('asked' => array(), 'text' => 4.5, 'edge' => 3.0), // What the device asks for, and the limits.
        'dark'       => array('asked' => array('dark'), 'text' => 4.5, 'edge' => 3.0), // What the device asks for, and the limits.
        'light more' => array('asked' => array('more'), 'text' => 7.0, 'edge' => 4.5), // What the device asks for, and the limits.
        'dark more'  => array('asked' => array('dark', 'more'), 'text' => 7.0, 'edge' => 4.5), // What the device asks for, and the limits.
    );
}

/**
 * Turn a CSS value into a colour, following var() names.
 *
 * @param  array<string, string> $variables
 * @return array<int, float>
 */
function g2mlDeviceTest_colour(string $value, array $variables): array // Read one colour.
{
    $value = trim(str_replace('!important', '', $value)); // Without "!important".

    for ($depth = 0; $depth < 5 && preg_match('~var\((--[a-z0-9-]+)\)~', $value, $name) === 1; $depth++) // Follow the names.
    {
        assert_true(isset($variables[$name[1]]), 'No value for ' . $name[1]); // The name must exist.
        $value = trim(str_replace($name[0], $variables[$name[1]], $value)); // Put the value in.
    }

    if (preg_match('~^#([0-9a-fA-F])([0-9a-fA-F])([0-9a-fA-F])$~', $value, $short) === 1) // Three digits.
    {
        $value = '#' . $short[1] . $short[1] . $short[2] . $short[2] . $short[3] . $short[3]; // Written out.
    }

    return _g2mlA11yTestColour($value); // As numbers.
}

/**
 * Measure a list of pairs of variables and report every one that falls short.
 *
 * @param  array<string, string>                              $variables
 * @param  array<int, array{0: string, 1: string, 2: string}> $pairs  Front, back, 'text' or 'edge'.
 * @param  array{asked: array<int, string>, text: float, edge: float} $device
 */
function g2mlDeviceTest_pairs(string $label, array $variables, array $pairs, array $device): void // Check one page on one device.
{
    $failed = array(); // The pairs that fall short.

    foreach ($pairs as $pair) // Each pair.
    {
        $front = g2mlDeviceTest_colour('var(' . $pair[0] . ')', $variables); // In front.
        $back  = g2mlDeviceTest_colour('var(' . $pair[1] . ')', $variables); // Behind.
        $ratio = _g2mlA11yTestRatio($front, $back); // The contrast.

        if ($ratio < $device[$pair[2]]) // Too faint.
        {
            $failed[] = $pair[0] . ' on ' . $pair[1] . ' is ' . number_format($ratio, 2) . ' (needs ' . $device[$pair[2]] . ')'; // Remember it.
        }
    }

    assert_same(array(), $failed, $label . ":\n" . implode("\n", $failed)); // None may fall short.
}

/**
 * Measure every rule that writes text, whatever colour name it uses, so a
 * colour meant only for edges cannot be used for words unnoticed.
 *
 * The background is the rule's own when it sets a plain one; otherwise each of
 * the page's backgrounds. A rule for ":hover" or ":focus" starts from the rule
 * without it. What this cannot see: text that sits on a box whose fill is set
 * by a different rule.
 *
 * @param  array<string, array<string, string>> $state      From g2mlDeviceTest_state().
 * @param  array<string, string>                $variables  The colour names.
 * @param  array<int, string>                   $page       The page's background colours.
 * @param  array<int, string>                   $large      Selectors of large text.
 * @param  array{asked: array<int, string>, text: float, edge: float} $device
 */
function g2mlDeviceTest_textRules(string $label, array $state, array $variables, array $page, array $large, array $device): void // Check the text rules.
{
    $failed = array(); // The rules that fall short.

    foreach ($state as $selector => $own) // Each selector.
    {
        $base  = (string) preg_replace('~:(hover|focus-visible|focus|active)~', '', $selector); // The same without its state.
        $rules = $own; // Its own declarations.

        if ($base !== $selector && isset($state[$base])) // It starts from another rule.
        {
            $rules = array_merge($state[$base], $own); // Its own win.
        }

        if (!isset($rules['color'])) // No text colour here.
        {
            continue; // Next rule.
        }

        $text = trim(str_replace('!important', '', $rules['color'])); // The value.

        if (preg_match('~^(var\(|#|rgb)~', $text) !== 1) // "inherit", a system colour and the like.
        {
            continue; // The browser's business.
        }

        $fill = ''; // No fill of its own yet.

        foreach (array('background', 'background-color') as $property) // Either way of writing it.
        {
            if (isset($rules[$property]) && preg_match('~^(var\([^()]+\)|#[0-9a-fA-F]{3,6}|rgba\([^()]+\))( !important)?$~', $rules[$property]) === 1) // A plain colour.
            {
                $fill = $rules[$property]; // Its own fill.
            }
        }

        $minimum = $device['text']; // Ordinary text.

        if (in_array($selector, $large, true)) // Large text.
        {
            $minimum = $device['edge']; // The lower limit.
        }

        foreach ($page as $behind) // Each page colour.
        {
            $back = g2mlDeviceTest_colour($behind, $variables); // The page.

            if ($fill !== '') // The rule paints its own.
            {
                $back = _g2mlA11yTestLayer(g2mlDeviceTest_colour($fill, $variables), $back); // Laid over the page.
            }

            $ratio = _g2mlA11yTestRatio(g2mlDeviceTest_colour($text, $variables), $back); // The contrast.

            if ($ratio < $minimum) // Too faint.
            {
                $failed[] = $selector . ' ' . $text . ' is ' . number_format($ratio, 2) . ' (needs ' . $minimum . ')'; // Remember it.
            }
        }
    }

    assert_same(array(), $failed, $label . ":\n" . implode("\n", $failed)); // None may fall short.
}

/**
 * Run one standalone error page in a separate PHP process, as its site would.
 */
function g2mlDeviceTest_render(string $component, string $page): string // Print a real page.
{
    $web    = dirname(__DIR__, 2) . '/web/'; // The web folder.
    $script = "define('G2ML_COMPONENT', " . var_export($component, true) . ');' // Which site.
        . 'require ' . var_export($web . 'G2My.Link/_functions/error_text.php', true) . ';' // The short-link pages' words.
        . 'function g2ml_sanitiseURL($u) { return $u; }' // The checking page's address check.
        . 'require ' . var_export($web . $page, true) . ';'; // The page.
    $lines  = array(); // Its output.
    $exit   = -1; // Replaced by the real code.
    exec(escapeshellarg(PHP_BINARY) . ' -d error_reporting=E_ALL -d display_errors=1 -r ' . escapeshellarg($script) . ' 2>&1', $lines, $exit); // Run it.
    $html = implode("\n", $lines); // The page.
    assert_same(0, $exit, $page . ":\n" . $html); // It ran.
    assert_false(str_contains($html, 'Warning:') || str_contains($html, 'Fatal error'), $page . ' printed a PHP complaint'); // Cleanly.

    return $html; // The page.
}

test('device #354: every page with its own document is listed, with how it handles display needs', function (): void // The inventory.
{
    $expected = array( // File => words that show it is handled.
        'G2My.Link/public_html/403.php'               => 'g2ml_deviceBootstrapPageCSS()', // Follows the device.
        'G2My.Link/public_html/404.php'               => 'g2ml_deviceBootstrapPageCSS()', // Follows the device.
        'G2My.Link/public_html/500.php'               => 'g2ml_deviceBootstrapPageCSS()', // Follows the device.
        'G2My.Link/public_html/expired.php'           => 'g2ml_deviceBootstrapPageCSS()', // Follows the device.
        'G2My.Link/public_html/validating.php'        => 'g2ml_deviceBootstrapPageCSS()', // Follows the device.
        'G2My.Link/public_html_landing/index.php'     => '@media (prefers-contrast: more)', // Holding page.
        'Go2My.Link/public_html_landing/index.php'    => '@media (prefers-contrast: more)', // Holding page.
        'Go2My.Link/public_html/install/index.php'    => '@media (prefers-contrast: more)', // Installer.
        'Go2My.Link/_admin/public_html/setup/index.php' => 'href="setup.css"', // The setup wizard (#383): its own file, checked in setup_wizard_access_test.php.
        'Go2My.Link/public_html/api/docs/index.php'   => 'api_docs_display.php', // Follows the Display page (redoc_theme_test.php).
        'Go2My.Link/public_html/api/create/response.xsl' => '@media (prefers-contrast: more)', // The create answer drawn as a page.
        'Go2My.Link/public_html/api/docs/swagger/index.php' => 'data-g2ml-', // Follows the Display page.
        'Lnks.page/public_html/index.php'             => 'g2ml_devicePlatformPageCSS()', // Follows the device.
        'Lnks.page/public_html/403.php'               => 'g2ml_devicePlatformPageCSS()', // Follows the device.
        'Lnks.page/public_html/404.php'               => 'g2ml_devicePlatformPageCSS()', // Follows the device.
        'Lnks.page/public_html/500.php'               => 'g2ml_devicePlatformPageCSS()', // Follows the device.
        'Lnks.page/public_html/offline.html'          => '@media (prefers-contrast: more)', // Offline page.
        'Lnks.page/public_html_landing/index.php'     => '@media (prefers-contrast: more)', // Holding page.
        'Lnks.page/_functions/linkspage_renderer.php' => 'g2ml_deviceOwnerPageCSS()', // Owners' pages and the 18-or-older step.
        '_includes/header.php'                        => 'data-g2ml-contrast', // The shared header: the Display page's choices.
        '_includes/offline_page.php'                  => '@media (prefers-contrast: more)', // Offline page.
        '_functions/error_page.php'                   => '@media (forced-colors: active)', // Server fault page.
        '_functions/test_gate.php'                    => '@media (prefers-contrast:more)', // Test-copy sign-in.
        '_functions/auth.php'                         => 'name="color-scheme" content="light dark"', // Unstyled refusal: the browser's own colours.
    );
    $web   = dirname(__DIR__, 2) . '/web/'; // The folder searched.
    $found = array(); // Files that print a whole document.
    $walk  = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS)); // Every file.

    foreach ($walk as $file) // Each one.
    {
        $path = substr($file->getPathname(), strlen($web)); // Its path under web/.

        // Bundled libraries, emails and the brand kit (a design file that no web root serves) are not site pages.
        if (preg_match('~(^|/)(vendor|_libraries|email_templates)/|^assets/~', $path) === 1 || !in_array($file->getExtension(), array('php', 'html', 'xsl', 'xslt'), true)) // Not a site page.
        {
            continue; // Not a page.
        }

        $source = (string) file_get_contents($file->getPathname()); // Its text.
        $sheet  = in_array($file->getExtension(), array('xsl', 'xslt'), true); // A sheet that turns XML into a page.

        // A whole document: it declares one, or it is a transform that writes an <html> element.
        if (stripos($source, '<!DOCTYPE') !== false || ($sheet && stripos($source, '<html') !== false)) // A page.
        {
            $found[] = $path; // Listed.
        }
    }

    sort($found); // A steady order.
    $listed = array_keys($expected); // What is expected.
    sort($listed); // The same order.
    assert_same($listed, $found, 'A page with its own document was added or removed: decide how it follows the device'); // They match.

    foreach ($expected as $path => $words) // Each page.
    {
        assert_contains($words, g2mlDeviceTest_read($path), $path); // Handled.
    }
});

test('device #354: the g2my.link pages are readable on all four devices (Bootstrap plus our rules)', function (): void // Measured.
{
    $vendor = g2mlCssReader_rules(g2mlDeviceTest_read('G2My.Link/public_html/vendor/bootstrap/css/bootstrap.min.css')); // Bootstrap itself.

    foreach (g2mlDeviceTest_devices() as $label => $device) // Each device.
    {
        $variables = array(); // The page's colour variables.
        $buttons   = array('primary' => array(), 'secondary' => array(), 'warning' => array()); // Each button's variables.

        foreach ($vendor as $rule) // Bootstrap's own values first.
        {
            if ($rule['media'] !== array()) // Screen-size rules.
            {
                continue; // Not colours.
            }

            if (in_array(':root', $rule['selectors'], true)) // The page's variables.
            {
                $variables = array_merge($variables, $rule['declarations']); // Taken.
            }

            foreach (array_keys($buttons) as $name) // Each button kind.
            {
                if ($rule['selectors'] === array('.btn-' . $name)) // Its own rule.
                {
                    $buttons[$name] = array_merge($buttons[$name], $rule['declarations']); // Taken.
                }
            }
        }

        $ours      = g2mlDeviceTest_state(g2ml_deviceBootstrapPageCSS(), $device['asked']); // Our rules for this device.
        $variables = array_merge($variables, $ours['html:root']); // Ours replace Bootstrap's.

        foreach (array('body', 'link', 'link-hover') as $name) // Bootstrap draws some colours from numbers.
        {
            $key = '--bs-' . $name . '-color-rgb'; // The numbers.

            if (isset($variables[$key])) // Present.
            {
                $variables['--test-' . $name] = 'rgba(' . $variables[$key] . ', 1)'; // As a colour.
            }
        }

        $variables['--test-bg']      = $variables['--bs-body-bg']; // The page.
        $variables['--test-on-warn'] = '#212529'; // The "text-dark" class on the yellow button.
        $pairs = array( // The pairs that meet on screen.
            array('--bs-body-color', '--test-bg', 'text'), // Front, back and kind.
            array('--bs-secondary-color', '--test-bg', 'text'), // Front, back and kind.
            array('--test-link', '--test-bg', 'text'), // Front, back and kind.
            array('--test-link-hover', '--test-bg', 'text'), // Front, back and kind.
            array('--bs-warning-text-emphasis', '--bs-warning-bg-subtle', 'text'), // Front, back and kind.
            array('--g2ml-device-ring', '--test-bg', 'edge'), // Front, back and kind.
        );

        foreach ($buttons as $name => $values) // Each button.
        {
            if (isset($ours['html .btn-' . $name])) // We change it on this device.
            {
                $values = array_merge($values, $ours['html .btn-' . $name]); // Ours win.
            }

            foreach (array('color', 'bg', 'border-color', 'hover-color', 'hover-bg', 'active-color', 'active-bg') as $part) // Each colour.
            {
                $variables['--test-' . $name . '-' . $part] = $values['--bs-btn-' . $part]; // Filed.
            }

            foreach (array('', 'hover-', 'active-') as $when) // At rest, under the pointer, pressed.
            {
                $pairs[] = array('--test-' . $name . '-' . $when . 'color', '--test-' . $name . '-' . $when . 'bg', 'text'); // Words on the fill.
            }

            if (in_array('more', $device['asked'], true)) // With more contrast a button's edge counts.
            {
                $pairs[] = array('--test-' . $name . '-border-color', '--test-bg', 'edge'); // The edge on the page.
            }
        }

        $pairs[] = array('--test-on-warn', '--test-warning-bg', 'text'); // The dark words on yellow.
        g2mlDeviceTest_pairs('g2my.link ' . $label, $variables, $pairs, $device); // Measure them.

        if (in_array('more', $device['asked'], true)) // The countdown bar.
        {
            assert_same('var(--bs-body-color) !important', $ours['html .progress-bar']['background-color']); // It stands out.
        }
    }
});

test('device #354: the g2my.link pages print the rules, set no theme and store nothing', function (): void // Real pages.
{
    foreach (array('403', '404', '500', 'expired', 'validating') as $page) // Each page.
    {
        $html = g2mlDeviceTest_render('B', 'G2My.Link/public_html/' . $page . '.php'); // As printed.
        assert_contains('--bs-body-bg: #212529;', $html, $page); // Dark, by CSS.
        assert_contains('@media (prefers-contrast: more)', $html, $page); // Contrast.
        assert_contains('@media (prefers-reduced-motion: reduce)', $html, $page); // Movement.
        assert_contains('@media (forced-colors: active)', $html, $page); // Windows high contrast.
        assert_false(preg_match('~<html[^>]*data-~', $html) === 1, $page . ' fixes a theme on the page element'); // The device decides.
        assert_true(strpos($html, 'bootstrap.min.css') < strpos($html, '--bs-body-bg: #212529;'), $page . ': our rules must come after Bootstrap'); // So ours win.

        foreach (array('setItem', 'getItem', 'sessionStorage', 'document.cookie', 'matchMedia', 'data-bs-theme') as $banned) // Nothing kept or decided by script.
        {
            assert_false(str_contains($html, $banned), $page . ' contains ' . $banned); // Absent.
        }
    }
});

test('device #354: lnks.page\'s own pages are readable on all four devices', function (): void // Measured.
{
    $pages = array( // Each page's CSS, as the visitor gets it.
        '403'      => g2mlDeviceTest_styles(g2mlDeviceTest_render('C', 'Lnks.page/public_html/403.php')), // One page.
        '404'      => g2mlDeviceTest_styles(g2mlDeviceTest_render('C', 'Lnks.page/public_html/404.php')), // One page.
        '500'      => g2mlDeviceTest_styles(g2mlDeviceTest_render('C', 'Lnks.page/public_html/500.php')), // One page.
        'age gate' => g2mlDeviceTest_styles(g2ml_linkspageRenderAgeGateInterstitial('example')), // One page.
    );
    // The home page needs the whole application, so its shared rules are put in by hand.
    $home = g2mlDeviceTest_styles(g2mlDeviceTest_read('Lnks.page/public_html/index.php')); // Its CSS.
    assert_same(1, preg_match('~<\?php echo g2ml_devicePlatformPageCSS\(\);.*?\?>~', $home, $tag), 'The home page does not print the shared rules'); // The call.
    $pages['home'] = str_replace($tag[0], g2ml_devicePlatformPageCSS(), $home); // As printed.
    $large = array('.lp-404-code', '.lp-error-code'); // The big error numbers: large text needs less.

    $pairs = array(); // The same colours serve every page.

    foreach (array('--g2ml-lp-background', '--g2ml-lp-panel') as $back) // The page and the card.
    {
        foreach (array('--g2ml-lp-text', '--g2ml-lp-muted', '--g2ml-lp-link') as $front) // Each text colour.
        {
            $pairs[] = array($front, $back, 'text'); // Text.
        }

        $pairs[] = array('--g2ml-lp-ring', $back, 'edge'); // The focus ring.
    }

    $pairs[] = array('--g2ml-lp-button-text', '--g2ml-lp-button', 'text'); // A button.
    $pairs[] = array('--g2ml-lp-button-text', '--g2ml-lp-button-hover', 'text'); // Under the pointer.
    $pairs[] = array('--g2ml-lp-muted', '--g2ml-lp-neutral-hover', 'text'); // The outlined button under the pointer.
    $pairs[] = array('--g2ml-lp-line', '--g2ml-lp-panel', 'edge'); // Its edge.
    $pairs[] = array('--g2ml-lp-number', '--g2ml-lp-background', 'edge'); // The big error number (large text).

    foreach ($pages as $key => $css) // Each page.
    {
        $name = (string) $key; // PHP turns the key "403" into a number.

        // No rule may write a colour of its own, or the device could not change it.
        foreach (g2mlCssReader_rules($css) as $rule) // Every rule.
        {
            foreach ($rule['declarations'] as $property => $value) // Each declaration.
            {
                if (in_array($property, array('color', 'background', 'background-color', 'border', 'outline'), true)) // A colour property.
                {
                    assert_same(0, preg_match('~#[0-9a-fA-F]{3,6}\b|rgba?\(~', $value), $name . ': ' . $property . ' ' . $value . ' is a fixed colour'); // By name only.
                }
            }
        }

        foreach (g2mlDeviceTest_devices() as $label => $device) // Each device.
        {
            $state = g2mlDeviceTest_state($css, $device['asked']); // Its rules.
            g2mlDeviceTest_pairs('lnks.page ' . $name . ' ' . $label, $state[':root'], $pairs, $device); // Measure.
            g2mlDeviceTest_textRules('lnks.page ' . $name . ' ' . $label, $state, $state[':root'], array('var(--g2ml-lp-background)'), $large, $device); // Every rule that writes text.
        }

        $forced = g2mlDeviceTest_state($css, array('forced', 'motion')); // The other two requests.
        assert_same('Highlight', $forced['a:focus-visible']['outline-color'], $name); // The ring.
        assert_same('0.01ms !important', $forced['*']['transition-duration'], $name); // Nothing moves.
        assert_false(str_contains($css, 'data-g2ml-'), $name . ' reads a saved choice'); // Device only.
    }
});

test('device #354: an owner\'s LinksPage keeps its colours and honours only movement and forced colours (D-080)', function (): void // Both kinds of page.
{
    $device = g2ml_deviceOwnerPageCSS(); // What is added.

    foreach (array('prefers-color-scheme', 'prefers-contrast') as $banned) // Not honoured here.
    {
        assert_false(str_contains($device, $banned), 'Owner pages must not follow ' . $banned); // Absent.
    }

    assert_same(0, preg_match('~#[0-9a-fA-F]{3,6}\b~', $device), 'Owner pages must not be given colours of ours'); // No colours.

    foreach (g2mlCssReader_rules($device) as $rule) // Every added rule.
    {
        assert_true($rule['media'] !== array(), 'A rule applies to every visitor: ' . implode(', ', $rule['selectors'])); // Only on request.
    }

    $ownerCSS = '.lp-container { color: #123456; }'; // A template's rule.
    $built    = g2ml_linkspageBuildDocument('Name', '', $ownerCSS, '', '<main class="lp-container"></main>'); // A template page.
    $custom   = g2ml_linkspageBuildCustomDocument(array('customHTML' => '<p>Hello</p>', 'customCSS' => 'p { color: #123456; }', 'pageTitle' => 'Name')); // An owner's own page.

    foreach (array('template' => $built, 'custom' => $custom) as $kind => $html) // Both.
    {
        assert_contains('#123456', $html, $kind); // The owner's colour stays.
        assert_true(strpos($html, '@media (forced-colors: active)') > strpos($html, '#123456'), $kind . ': the device rules must come last'); // So they win.
        assert_contains('@media (prefers-reduced-motion: reduce)', $html, $kind); // Movement.
        assert_false(str_contains($html, 'prefers-color-scheme') || str_contains($html, 'prefers-contrast'), $kind); // Colours untouched.
    }

    $still = g2mlDeviceTest_state($device, array('motion')); // With movement switched off.
    assert_same('none !important', $still['.lp-link-item:hover']['transform']); // A link does not jump.
    assert_same('0.01ms !important', $still['*']['animation-duration']); // Animations end at once, in their final state.
});

test('device #354: the holding, offline, installer, sign-in and fault pages are readable on all four devices', function (): void // The rest.
{
    $landing = array( // The holding pages' shared pairs.
        array('--text-primary', '--bg-gradient-start', 'text'), // Front, back and kind.
        array('--text-primary', '--bg-gradient-end', 'text'), // Front, back and kind.
        array('--text-secondary', '--bg-gradient-start', 'text'), // Front, back and kind.
        array('--text-secondary', '--bg-gradient-end', 'text'), // Front, back and kind.
        array('--link', '--bg-gradient-start', 'text'), // Front, back and kind.
        array('--link', '--bg-gradient-end', 'text'), // Front, back and kind.
        array('--test-white', '--skip-background', 'text'), // Front, back and kind.
    );
    $installer = array( // The installer.
        array('--text', '--bg', 'text'), // Front, back and kind.
        array('--text', '--card', 'text'), // Front, back and kind.
        array('--muted', '--card', 'text'), // Front, back and kind.
        array('--brand-text', '--brand', 'text'), // Front, back and kind.
        array('--ok', '--card', 'text'), // Front, back and kind.
        array('--err', '--card', 'text'), // Front, back and kind.
        array('--warn', '--card', 'text'), // Front, back and kind.
        array('--brand', '--card', 'edge'), // Front, back and kind.
    );
    $gate = array( // The test-copy sign-in page.
        array('--text', '--back', 'text'), // Front, back and kind.
        array('--text', '--panel', 'text'), // Front, back and kind.
        array('--muted', '--back', 'text'), // Front, back and kind.
        array('--accent', '--back', 'text'), // Front, back and kind.
        array('--accent-text', '--accent', 'text'), // Front, back and kind.
        array('--error', '--back', 'text'), // Front, back and kind.
        array('--line', '--panel', 'edge'), // Front, back and kind.
    );
    $fault = array( // The server fault page.
        array('--g2ml-error-text', '--g2ml-error-background', 'text'), // Front, back and kind.
        array('--g2ml-error-muted', '--g2ml-error-background', 'text'), // Front, back and kind.
        array('--g2ml-error-link', '--g2ml-error-background', 'text'), // Front, back and kind.
        array('--g2ml-error-button-text', '--g2ml-error-button', 'text'), // Front, back and kind.
    );
    $xsl = array( // The create answer drawn as a page.
        array('--g2ml-xsl-text', '--g2ml-xsl-card', 'text'), // Front, back and kind.
        array('--g2ml-xsl-muted', '--g2ml-xsl-card', 'text'), // Front, back and kind.
        array('--g2ml-xsl-success', '--g2ml-xsl-card', 'text'), // Front, back and kind.
        array('--g2ml-xsl-error', '--g2ml-xsl-card', 'text'), // Front, back and kind.
        array('--g2ml-xsl-link', '--g2ml-xsl-card', 'text'), // Front, back and kind.
        array('--g2ml-xsl-line', '--g2ml-xsl-page', 'edge'), // Front, back and kind.
    );
    $ends  = array('var(--bg-gradient-start)', 'var(--bg-gradient-end)'); // The holding pages' two page colours.
    $pages = array( // Page => its CSS and pairs.
        'main holding'  => array(g2mlDeviceTest_styles(g2mlDeviceTest_read('Go2My.Link/public_html_landing/index.php')), $landing, $ends), // Its CSS and pairs.
        'short holding' => array(g2mlDeviceTest_styles(g2mlDeviceTest_read('G2My.Link/public_html_landing/index.php')), $landing, $ends), // Its CSS and pairs.
        'links holding' => array(g2mlDeviceTest_styles(g2mlDeviceTest_read('Lnks.page/public_html_landing/index.php')), $landing, $ends), // Its CSS and pairs.
        'installer'     => array(g2mlDeviceTest_styles(g2mlDeviceTest_read('Go2My.Link/public_html/install/index.php')), $installer, array('var(--bg)', 'var(--card)')), // Its CSS and pairs.
        'sign-in'       => array(g2mlDeviceTest_styles(g2ml_testGatePage('unavailable', 'alpha', '')), $gate, array('var(--back)', 'var(--panel)')), // Its CSS and pairs.
        'fault'         => array(g2mlDeviceTest_styles(g2ml_buildFailurePage(500, false)), $fault, array('var(--g2ml-error-background)')), // Its CSS and pairs.
        'create answer' => array(g2mlDeviceTest_styles(g2mlDeviceTest_read('Go2My.Link/public_html/api/create/response.xsl')), $xsl, array('var(--g2ml-xsl-card)')), // Its CSS and pairs.
    );

    foreach ($pages as $name => $page) // Each page.
    {
        foreach (g2mlDeviceTest_devices() as $label => $device) // Each device.
        {
            $state     = g2mlDeviceTest_state($page[0], $device['asked']); // Its rules.
            $variables = $state[':root']; // The colour variables.

            // The fault page writes its dark colours under a selector that also respects a chosen light.
            if (in_array('dark', $device['asked'], true) && isset($state[':root:not([data-bs-theme="light"])'])) // A dark device.
            {
                $variables = array_merge($variables, $state[':root:not([data-bs-theme="light"])']); // Dark colours.
            }

            $variables['--test-white'] = '#ffffff'; // The skip link's words.
            g2mlDeviceTest_pairs($name . ' ' . $label, $variables, $page[1], $device); // Measure.
            g2mlDeviceTest_textRules($name . ' ' . $label, $state, $variables, $page[2], array(), $device); // Every rule that writes text.
        }
    }

    // The two offline pages colour their elements directly.
    $offline = g2mlDeviceTest_styles(g2mlDeviceTest_read('Lnks.page/public_html/offline.html')); // The lnks.page one.

    foreach (g2mlDeviceTest_devices() as $label => $device) // Each device.
    {
        $state     = g2mlDeviceTest_state($offline, $device['asked']); // Its rules.
        $variables = array('--back' => $state['body']['background-color'], '--text' => $state['body']['color'], '--link' => $state['a']['color']); // Its colours.
        g2mlDeviceTest_pairs('lnks.page offline ' . $label, $variables, array(array('--text', '--back', 'text'), array('--link', '--back', 'text')), $device); // Measure.
        g2mlDeviceTest_textRules('lnks.page offline ' . $label, $state, array(), array($state['body']['background-color']), array(), $device); // Every rule that writes text.
    }

    // The main offline page uses the system's colour names, which the browser keeps readable.
    $main = g2mlDeviceTest_state(g2mlDeviceTest_styles(g2mlDeviceTest_read('_includes/offline_page.php')), array('more', 'forced')); // Both requests.
    assert_same('CanvasText', $main['.g2ml-offline-retry']['background-color']); // The strongest pair.
    assert_same('Canvas', $main['.g2ml-offline-retry']['color']); // The strongest pair.
    assert_same('2px solid LinkText', $main['.g2ml-offline-retry']['border']); // An edge without a fill.
});

test('device #354: the shared rules read and write nothing on the visitor\'s side but delete the old item', function (): void // No storage.
{
    $source = g2mlDeviceTest_read('_functions/device_display.php'); // The file.

    foreach (array('setcookie', '$_COOKIE', '$_SESSION', 'setItem', 'getItem', 'sessionStorage', 'document.cookie') as $banned) // Nothing kept.
    {
        assert_false(str_contains($source, $banned), 'device_display.php contains ' . $banned); // Absent.
    }

    assert_contains("localStorage.removeItem('g2ml-theme')", g2ml_deviceOldThemeScript()); // Only the clean-up.
});
