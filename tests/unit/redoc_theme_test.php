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
 * 🧪 Unit tests — the colours of the API reference page (#354, D-097)
 * ============================================================================
 *
 * redoc-theme.css is read as a browser would read it, for every mix of the
 * saved choice (light or dark, contrast, colour-blind friendly colours) and
 * the device's own settings. Every pair of colours that meet on screen is
 * measured: text 4.5 to 1 (7 with more contrast), edges and rings 3 to 1 (4.5).
 *
 * What this cannot see: a colour that Redoc fixes in its own code and that the
 * sheet does not replace. Only looking in a browser finds those.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #354
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

require_once __DIR__ . '/accessibility_contrast_focus_test.php'; // The contrast arithmetic.
require_once __DIR__ . '/display_css_reader.php'; // The style sheet reader.

/**
 * One file of the API reference page.
 */
function g2mlRedocTest_read(string $name): string // Read a source file.
{
    $text = file_get_contents(dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/api/docs/' . $name); // The contents.
    assert_true(is_string($text), 'Cannot read ' . $name); // It must exist.

    return (string) $text; // As text.
}

/**
 * The colour names in force for one visitor.
 *
 * @param  array<string, string> $attributes  What is printed on <html>.
 * @param  array<int, string>    $device      Any of 'dark' and 'more'.
 * @return array<string, string>
 */
function g2mlRedocTest_colours(array $attributes, array $device): array // Work out the cascade.
{
    $needs = array( // Each media block, and what the device must ask for.
        '@media (prefers-color-scheme: dark)'                              => array('dark'), // Dark.
        '@media (prefers-contrast: more)'                                  => array('more'), // More contrast.
        '@media (prefers-contrast: more) and (prefers-color-scheme: dark)' => array('more', 'dark'), // Both.
    );
    $applying = array(); // The rules that apply, with their weight.

    foreach (g2mlCssReader_rules(g2mlRedocTest_read('redoc-theme.css')) as $order => $rule) // Every rule.
    {
        if ($rule['media'] !== array() && (!isset($needs[$rule['media'][0]]) || array_diff($needs[$rule['media'][0]], $device) !== array())) // Not for this device.
        {
            continue; // Next rule.
        }

        foreach ($rule['selectors'] as $selector) // Each selector.
        {
            // Only the colour blocks: ":root" with attributes and at most one :not().
            if (preg_match('~^:root((?:\[[a-z0-9-]+="[a-z]+"\])*)(?::not\(\[([a-z0-9-]+)="([a-z]+)"\]\))?$~', $selector, $parts) !== 1) // Not a colour block otherwise.
            {
                continue; // Not a colour block.
            }

            preg_match_all('~\[([a-z0-9-]+)="([a-z]+)"\]~', $parts[1], $wanted, PREG_SET_ORDER); // Its attributes.
            $matches = true; // Until one differs.

            foreach ($wanted as $one) // Each attribute asked for.
            {
                if (!isset($attributes[$one[1]]) || $attributes[$one[1]] !== $one[2]) // Not on the page.
                {
                    $matches = false; // A different visitor.
                }
            }

            $weight = count($wanted); // Each attribute counts.

            if (isset($parts[2])) // A :not() part.
            {
                $weight++; // It counts as one attribute.

                if (isset($attributes[$parts[2]]) && $attributes[$parts[2]] === $parts[3]) // The excluded value is present.
                {
                    $matches = false; // Excluded.
                }
            }

            if ($matches) // It applies.
            {
                $applying[] = array($weight, $order, $rule['declarations']); // Remember it.
            }
        }
    }

    usort($applying, static function (array $a, array $b): int // Weakest first.
    {
        if ($a[0] !== $b[0]) // Weight decides.
        {
            return $a[0] <=> $b[0]; // Smaller first.
        }

        return $a[1] <=> $b[1]; // Then the order written.
    });

    $colours = array(); // The answer.

    foreach ($applying as $rule) // Later and stronger rules win.
    {
        foreach ($rule[2] as $property => $value) // Each name.
        {
            if (str_starts_with($property, '--g2ml-redoc-')) // A colour name.
            {
                $colours[substr($property, strlen('--g2ml-redoc-'))] = $value; // Kept.
            }
        }
    }

    return $colours; // This visitor's colours.
}

/**
 * Every pair that meets on screen: front, back, 'text' or 'edge'.
 *
 * Redoc 3 draws the examples in raised boxes ("nested") beside the page, not
 * in the dark column Redoc 2 had, so words are measured on the page, on a
 * raised box and on a row under the pointer ("hover").
 *
 * @return array<int, array{0: string, 1: string, 2: string}>
 */
function g2mlRedocTest_pairs(): array // What to measure.
{
    $pairs = array(); // The list.

    foreach (array('text', 'text-muted', 'link', 'link-hover', 'error', 'warning', 'success', 'info', 'token-key', 'token-boolean', 'token-string', 'token-other') as $front) // Words, in descriptions and examples.
    {
        foreach (array('page', 'nested', 'hover') as $back) // The page, a raised box, a row under the pointer.
        {
            $pairs[] = array($front, $back, 'text'); // Words.
        }
    }

    foreach (array('success', 'error', 'warning', 'info') as $name) // The answer boxes.
    {
        $pairs[] = array($name, $name . '-back', 'text'); // Their heading.
        $pairs[] = array('text', $name . '-back', 'text'); // Their words.
        $pairs[] = array($name, 'page', 'edge'); // Their edge.
    }

    foreach (array('get', 'post', 'put', 'options', 'patch', 'delete', 'basic', 'head') as $method) // Method labels.
    {
        $pairs[] = array('badge-text', $method, 'text'); // Words on the label.
    }

    foreach (array('menu', 'menu-active', 'hover') as $back) // The left-hand menu.
    {
        $pairs[] = array('menu-text', $back, 'text'); // Its words.
        $pairs[] = array('menu-accent', $back, 'text'); // The current row.
    }

    $pairs[] = array('text-muted', 'menu', 'text'); // Hints in the menu.
    $pairs[] = array('code', 'code-back', 'text'); // Code in a sentence.
    $pairs[] = array('text', 'code-back', 'text'); // An example value, a default or a choice, in its small box.
    $pairs[] = array('on-link', 'link', 'text'); // A filled button.
    $pairs[] = array('page', 'text', 'text'); // A small pop-up note: page-coloured words on a word-coloured fill.
    $pairs[] = array('nav-text', 'nav', 'text'); // The top bar.

    foreach (array('page', 'nested', 'menu') as $back) // Where edges are drawn.
    {
        $pairs[] = array('line', $back, 'edge'); // Edges of fields, boxes and the search box.
        $pairs[] = array('ring', $back, 'edge'); // The focus ring.
    }

    $pairs[] = array('ring', 'hover', 'edge'); // The ring on a row under the pointer.

    return $pairs; // All of them.
}

test('redoc #354: every pair of colours passes for every saved choice and device setting', function (): void // D-097.
{
    $measured = 0; // How many pairs were measured.
    $failed   = array(); // Those that fell short.

    foreach (array('auto', 'light', 'dark') as $scheme) // The saved colour scheme.
    {
        foreach (array('auto', 'more') as $contrast) // The saved contrast.
        {
            foreach (array('standard', 'cvd') as $palette) // The saved colours.
            {
                foreach (array(array(), array('dark'), array('more'), array('dark', 'more')) as $device) // The device.
                {
                    $attributes = array('data-g2ml-contrast' => $contrast, 'data-g2ml-palette' => $palette); // As index.php prints them.

                    if ($scheme !== 'auto') // An explicit scheme is printed.
                    {
                        $attributes['data-bs-theme'] = $scheme; // Light or dark.
                    }

                    $colours = g2mlRedocTest_colours($attributes, $device); // What this visitor sees.
                    $label   = $scheme . '/' . $contrast . '/' . $palette . ' device ' . implode('+', $device); // For failures.
                    $dark    = ($scheme === 'dark' || ($scheme === 'auto' && in_array('dark', $device, true))); // Should it be dark.
                    $more    = ($contrast === 'more' || in_array('more', $device, true)); // Should contrast be higher.
                    $text    = 4.5; // The usual text limit.
                    $edge    = 3.0; // The usual edge limit.

                    if ($more) // More contrast.
                    {
                        $text = 7.0; // Stricter text.
                        $edge = 4.5; // Stricter edges.
                    }

                    // The right set of colours was chosen, not merely a readable one.
                    assert_same($dark, _g2mlA11yTestLuminance(_g2mlA11yTestColour($colours['page'])) < 0.2, $label . ': wrong light or dark'); // Scheme.
                    assert_same($more, in_array($colours['text'], array('#000000', '#ffffff'), true), $label . ': wrong contrast'); // Contrast.

                    foreach (g2mlRedocTest_pairs() as $pair) // Each pair.
                    {
                        $measured++; // Count it.
                        $ratio   = _g2mlA11yTestRatio(_g2mlA11yTestColour($colours[$pair[0]]), _g2mlA11yTestColour($colours[$pair[1]])); // The contrast.
                        $minimum = $text; // Text.

                        if ($pair[2] === 'edge') // An edge.
                        {
                            $minimum = $edge; // The edge limit.
                        }

                        if ($ratio < $minimum) // Too faint.
                        {
                            $failed[] = $label . ': ' . $pair[0] . ' on ' . $pair[1] . ' ' . number_format($ratio, 2) . ' (needs ' . $minimum . ')'; // Remember it.
                        }
                    }
                }
            }
        }
    }

    assert_true($measured > 2500, 'Only ' . $measured . ' pairs were measured'); // The loops really ran.
    assert_same(array(), $failed, count($failed) . " pairs fall short:\n" . implode("\n", array_slice($failed, 0, 40))); // None short.
});

test('redoc #354: only colours measured as text are used for words, and every name used exists', function (): void // No gaps.
{
    $asText = array(); // Names measured as text.

    foreach (g2mlRedocTest_pairs() as $pair) // Each pair.
    {
        if ($pair[2] === 'text') // A text pair.
        {
            $asText[$pair[0]] = true; // Safe for words.
        }
    }

    $sheet   = g2mlRedocTest_read('redoc-theme.css'); // The sheet.
    $colours = g2mlRedocTest_colours(array('data-g2ml-contrast' => 'auto', 'data-g2ml-palette' => 'standard'), array()); // Defined names.
    $used    = 0; // Rules that write words.

    foreach (g2mlCssReader_rules($sheet) as $rule) // Every rule.
    {
        foreach ($rule['declarations'] as $property => $value) // Each declaration.
        {
            // Words: "color" itself, and Redoc's names for the colour of words.
            $words = ($property === 'color' || preg_match('~^--(text-color-|link-color-|code-block-tokens-|tree-content-color-|sidebar-text-color|menu-item-color-|inline-code-text-color|tooltip-text-color|input-content-|tag-color$|color-(success|warning|error|info|primary)-(base|text|active|hover|text-hover|text-active)$)~', $property) === 1); // A colour for words.

            if (!$words || str_starts_with($value, 'inherit')) // Not words, or the surrounding colour.
            {
                continue; // Measured elsewhere.
            }

            if (str_starts_with($value, 'var(--tag-color)')) // A method label's words.
            {
                continue; // Set to badge-text on every label, measured there.
            }

            assert_same(1, preg_match('~^var\(--g2ml-redoc-([a-z-]+)\)~', $value, $name), 'A fixed colour for words: ' . $property . ': ' . $value); // By name only.
            assert_true(isset($asText[$name[1]]), $name[1] . ' is used for words but is not measured as text (' . $property . ' in ' . implode(', ', $rule['selectors']) . ')'); // Measured.
            $used++; // Count it.
        }
    }

    assert_true($used > 40, 'Too few word colours were found: ' . $used); // The loop really ran.

    preg_match_all('~var\(--g2ml-redoc-([a-z-]+)\)~', $sheet, $named); // Every name the sheet uses.
    assert_same(array(), array_values(array_diff(array_unique($named[1]), array_keys($colours))), 'The sheet uses names it never defines'); // All there.

    $script = g2mlRedocTest_read('init.js'); // The start-up script.
    $code   = (string) preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $script); // Without comments.
    assert_same(0, preg_match('~#[0-9a-fA-F]{3,6}\b~', $code), 'init.js writes a colour of its own'); // Colours live in the sheet.

    // Redoc's main names are set from ours (a renamed name after an upgrade shows here first).
    foreach (array('--bg-color: var(--g2ml-redoc-page)', '--text-color-primary: var(--g2ml-redoc-text)', '--text-color-secondary: var(--g2ml-redoc-text)', '--border-color-primary: var(--g2ml-redoc-line)', '--link-color-primary: var(--g2ml-redoc-link)', '--sidebar-bg-color: var(--g2ml-redoc-menu)', '--layer-color: var(--g2ml-redoc-nested)', '--color-warm-grey-11: var(--g2ml-redoc-text)') as $line) // The main ones.
    {
        assert_contains($line, $sheet); // Set.
    }
});

test('redoc #354: the page prints the visitor\'s saved choice and loads its styles from this site only', function (): void // The real page.
{
    $page   = dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/api/docs/index.php'; // The page.
    $script = '$_SERVER["HTTP_HOST"] = "go2my.link";' // A live address.
        . '$_COOKIE["g2ml_theme"] = "dark.more.cvd.reduce";' // A saved choice.
        . '$_COOKIE["g2ml_consent"] = "1.0:f1:a0:m0";' // Optional cookies accepted.
        . 'require ' . var_export($page, true) . ';'; // Print it.
    $lines  = array(); // Its output.
    $exit   = -1; // Replaced.
    exec(escapeshellarg(PHP_BINARY) . ' -d error_reporting=E_ALL -d display_errors=1 -r ' . escapeshellarg($script) . ' 2>&1', $lines, $exit); // Run it.
    $html = implode("\n", $lines); // The page.

    assert_same(0, $exit, $html); // It ran.
    assert_false(str_contains($html, 'Warning:') || str_contains($html, 'Fatal error'), $html); // Cleanly.
    assert_contains('<html lang="en-GB" data-bs-theme="dark" data-g2ml-contrast="more" data-g2ml-palette="cvd" data-g2ml-motion="reduce">', $html); // All four saved choices.
    assert_contains('href="/api/docs/redoc-theme.css?v=', $html); // The sheet, from this site.
    assert_false(str_contains($html, '<style'), 'Styles belong in the sheet'); // No inline styles.

    // The site's policy for this folder still allows nothing from elsewhere.
    assert_contains("style-src 'self' 'unsafe-inline';", g2mlRedocTest_read('.htaccess')); // Unchanged.
    assert_false(str_contains(g2mlRedocTest_read('.htaccess'), 'ExpiresByType text/html'), 'A page showing a personal choice must not be cached'); // Never stored.
});

test('redoc #354: every colour Redoc fixes in its own code has been looked at', function (): void // Whites and the rest.
{
    // Redoc 3 takes nearly every colour from its CSS names, which the sheet
    // sets. These are the few written into its code as fixed values.
    // "property: value" => [how often, the words in redoc-theme.css that replace it, or '' with the reason beside it].
    $known = array(
        'background: #0044d4' => array(1, ''), // The "Redoc 3.3.0" note Redoc writes to the browser's console, not the page.
        'background: #ffffff' => array(1, ''), // The same console note.
        'color: #0044d4'      => array(1, ''), // The same console note.
        'color: #fff'         => array(1, ''), // The same console note.
        'color: #999'         => array(1, ''), // The credit line of Redoc's diagram drawer, which our specification never uses.
        'color: #ffffff'      => array(1, ''), // The button on the page Redoc shows if it crashes while drawing; never seen in use.
        'color: grey'         => array(1, ''), // Line numbers with code colours switched off, which this page does not do.
    );
    $bundle = g2mlRedocTest_read('vendor/redoc.standalone.js'); // Redoc itself.
    preg_match_all('~(?<![-\w])(color|background|background-color)\s*:\s*(#[0-9a-fA-F]{3,8}\b|rgba?\([^)]*\)|white\b|black\b|gray\b|grey\b|red\b)~', $bundle, $found, PREG_SET_ORDER); // Every fixed text or fill colour.
    $counted = array(); // How often each appears.

    foreach ($found as $one) // Each one.
    {
        $key = $one[1] . ': ' . strtolower($one[2]); // Property and value.

        if (!isset($counted[$key])) // Not seen yet.
        {
            $counted[$key] = 0; // Start.
        }

        $counted[$key]++; // Count it.
    }

    ksort($counted); // A steady order.
    ksort($known); // The same order.
    assert_same(array_map(static function (array $entry): int { return $entry[0]; }, $known), $counted, 'Redoc\'s fixed colours changed (an upgrade?): look at the page in all colour states, then update this list'); // Unchanged.

    $sheet = g2mlRedocTest_read('redoc-theme.css'); // Our replacements.

    foreach ($known as $key => $entry) // Each colour.
    {
        if ($entry[1] !== '') // It is replaced.
        {
            assert_contains($entry[1], $sheet, $key . ' is no longer replaced'); // The rule is there.
        }
    }

    // Redoc's failure message is written with a colour in its style attribute,
    // which the pattern above does not see; the sheet and init.js replace it.
    assert_contains('.g2ml-docs-problem', $sheet); // Coloured by the sheet.
    assert_contains("classList.add('g2ml-docs-problem')", g2mlRedocTest_read('init.js')); // Marked by the script.
    assert_contains('color-scheme: var(--g2ml-redoc-scheme);', $sheet); // The page declares light or dark.
});

test('redoc #354: no empty session file is made for a cookie that has no session', function (): void // The real page.
{
    // The page looks for sessions where the main site keeps them: the copy's
    // own folder web/_sessions (#337, D-093), or PHP's default folder when
    // that one cannot be written (as on a read-only copy of the code, which
    // is how the Docker test run mounts it). The default is pointed at an
    // empty folder of its own, so the test can see which one was used.
    $folder  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml_docs_sessions_' . bin2hex(random_bytes(6)); // PHP's default for this run.
    $own     = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . '_sessions'; // The copy's own folder (ignored by git).
    $unknown = 'g2mldocsunknown' . bin2hex(random_bytes(6)); // A cookie with no session behind it.
    $known   = 'g2mldocsknown' . bin2hex(random_bytes(6)); // A cookie with a stored choice.
    assert_true(mkdir($folder, 0700), 'Could not make a folder'); // Made.
    $ownUsable = (is_dir($own) || @mkdir($own, 0700, true)) && is_writable($own); // "@": a read-only copy refuses, which is an answer, not a fault.
    $store     = $folder; // Where the page keeps sessions when its own folder cannot be used.

    if ($ownUsable) // The usual case.
    {
        $store = $own; // The same folder page_init.php uses.
    }

    $page = dirname(__DIR__, 2) . '/web/Go2My.Link/public_html/api/docs/index.php'; // The page.
    $run  = static function (string $id) use ($folder, $page): string // Print the page for one session cookie.
    {
        $script = '$_SERVER["HTTP_HOST"] = "go2my.link";' // A live address.
            . '$_COOKIE["G2ML_SESSION"] = ' . var_export($id, true) . ';' // The cookie sent.
            . 'require ' . var_export($page, true) . ';'; // Print it.
        $lines = array(); // Its output.
        $exit  = -1; // Replaced.
        exec(escapeshellarg(PHP_BINARY) . ' -d error_reporting=E_ALL -d display_errors=1 -d session.save_handler=files -d session.serialize_handler=php -d ' . escapeshellarg('session.save_path=' . $folder) . ' -r ' . escapeshellarg($script) . ' 2>&1', $lines, $exit); // Run it.
        assert_same(0, $exit, implode("\n", $lines)); // It ran.

        return implode("\n", $lines); // The page.
    };

    try // The files are removed whatever happens.
    {
        $first = $run($unknown); // A cookie with nothing behind it.
        assert_false(is_file($own . DIRECTORY_SEPARATOR . 'sess_' . $unknown), 'A session file was made for an unknown cookie'); // Nothing made in the own folder.
        assert_same(array(), glob($folder . '/*'), 'A session file was made in PHP\'s default folder'); // Nor in the default one.
        assert_contains('data-g2ml-contrast="auto"', $first); // The device decides.
        assert_false(str_contains($first, 'Warning:'), $first); // Cleanly.

        assert_true(file_put_contents($store . DIRECTORY_SEPARATOR . 'sess_' . $known, 'g2ml_display|s:20:"dark.more.cvd.reduce";') !== false, 'Could not store a session'); // A stored choice, where the main site keeps it.
        $second = $run($known); // Its cookie.
        assert_contains('data-bs-theme="dark" data-g2ml-contrast="more"', $second); // Read from that same folder.

        if ($ownUsable) // The own folder was used.
        {
            assert_same(array(), glob($folder . '/*'), 'The page used PHP\'s default folder, not the copy\'s own'); // Nothing in the default folder.
        }
        else // The fallback was used.
        {
            assert_same(array($folder . DIRECTORY_SEPARATOR . 'sess_' . $known), glob($folder . '/*')); // Nothing new beside the stored one.
        }
    }
    finally // Tidy up.
    {
        foreach (array($own . DIRECTORY_SEPARATOR . 'sess_' . $unknown, $own . DIRECTORY_SEPARATOR . 'sess_' . $known) as $file) // Only this test's files.
        {
            if (is_file($file)) // Left behind.
            {
                unlink($file); // Removed.
            }
        }

        foreach (glob($folder . '/*') as $file) // Each file.
        {
            unlink($file); // Removed.
        }

        rmdir($folder); // And the folder.
    }
});

test('redoc #354: the session check answers "maybe" whenever it cannot tell', function (): void // Safe side.
{
    require_once dirname(__DIR__, 2) . '/web/_functions/session.php'; // The shared rule (#369).

    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_includes/api_docs_display.php'); // The include.
    assert_same(1, preg_match('~^function g2ml_apiDocsSessionMayExist\(.*?\n\}~ms', $source, $function), 'The wrapper was not found'); // Cut it out.

    if (!function_exists('g2ml_apiDocsSessionMayExist')) // Not defined yet in this run.
    {
        eval($function[0]); // Define it alone, without running the include.
    }

    assert_true(g2ml_apiDocsSessionMayExist('redis', '/nowhere', 'abc')); // Another kind of storage.
    assert_true(g2ml_apiDocsSessionMayExist('files', '/no/such/folder/g2ml', 'abc')); // A folder that cannot be seen.
    assert_false(g2ml_apiDocsSessionMayExist('files', sys_get_temp_dir(), 'g2mlnosuchsession')); // Seen, and not there.
    assert_false(g2ml_apiDocsSessionMayExist('files', '2;' . sys_get_temp_dir(), 'a')); // Too short for two levels.
    assert_false(g2ml_apiDocsSessionMayExist('files', '1;0600;' . sys_get_temp_dir(), 'g2mlnosuchsession')); // With a mode too.
});

test('redoc D-152: the actions menu is hidden, usage reports are off and the copy asked for is the listed one', function (): void // Owner's decisions.
{
    $code = (string) preg_replace('~/\*.*?\*/|//[^\n]*~s', '', g2mlRedocTest_read('init.js')); // Without comments.

    assert_same(1, preg_match('~navigation\s*:\s*\{\s*actions\s*:\s*\{\s*hide\s*:\s*true\b~', $code), 'The Copy / "More actions" menu is no longer hidden'); // No menu.
    assert_same(1, preg_match('~disableTelemetry\s*:\s*true\b~', $code), 'Redoc\'s usage reports are no longer switched off'); // Nothing sent.

    $list    = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/.github/lint/copied-libraries.json'), true); // The copied libraries.
    $version = ''; // Not found yet.

    foreach ($list['libraries'] as $library) // Each library.
    {
        if ($library['name'] === 'redoc') // Redoc itself.
        {
            $version = $library['version']; // Its listed version.
        }
    }

    assert_true($version !== '', 'Redoc is not in the list of copied libraries'); // Listed.
    assert_same(1, preg_match('~redoc\.standalone\.js\?v=([0-9A-Za-z.-]+)\x27~', $code, $asked), 'init.js no longer asks for Redoc with ?v='); // The address.
    assert_same($version, $asked[1], 'The ?v= in init.js is not the listed Redoc version'); // In step.
});

test('redoc D-152: nothing is allowed from cdn.redoc.ly and its picture is hidden', function (): void // The logo.
{
    $policy = (string) preg_replace('~^\s*#.*$~m', '', g2mlRedocTest_read('.htaccess')); // Without comments.

    assert_contains('Content-Security-Policy', $policy); // The policy is there.
    assert_false(str_contains($policy, 'redoc.ly'), 'cdn.redoc.ly is back in the page\'s policy'); // Blocked.
    assert_contains('img[src^="https://cdn.redoc.ly/"]', g2mlRedocTest_read('redoc-theme.css')); // Hidden.
});

test('redoc #421: a visitor without the viewer is told where the specification is', function (): void // No endless "Loading".
{
    $script = g2mlRedocTest_read('init.js'); // The start-up script.

    assert_contains('The API specification itself is at /api/openapi.yaml.', $script); // Where to read it.
    assert_contains('}).catch(function ()', $script); // A refused or thrown start is caught.
    assert_same(1, preg_match('~<noscript>.*?href="/api/openapi\.yaml".*?</noscript>~s', g2mlRedocTest_read('index.php'))); // With scripts off.
});
