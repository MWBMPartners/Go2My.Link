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
 * 🧪 Unit tests — the eight colour states (#354, D-078, D-081)
 * ============================================================================
 *
 * The colours are read from the style sheets themselves. For each of light and
 * dark, with and without high contrast, with and without colour-blind friendly
 * colours, the rules that apply are worked out as a browser would, and every
 * pair of colours that meet on screen is measured.
 *
 *   - standard states: text 4.5 to 1, edges and rings 3 to 1;
 *   - high contrast:   text 7 to 1, edges and rings 4.5 to 1.
 *
 * Colour-blind friendly states are also run through a simulation of the three
 * common kinds of colour blindness.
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
 * The colour variables of one state, for the page element and for a part of
 * the page that is always dark (the top bar and the footer).
 *
 * @return array{page: array<string, string>, dark: array<string, string>}
 */
function g2mlColourTest_state(string $scheme, string $contrast, string $palette, string $folder, string $media = ''): array // Which rules apply, and what they set.
{
    $attributes = array('data-bs-theme' => $scheme, 'data-g2ml-contrast' => $contrast, 'data-g2ml-palette' => $palette); // The page element.
    $found      = array('page' => array(), 'dark' => array()); // Rules that apply, with their weight.
    $order      = 0; // Position in the files.

    foreach (array('style.css', 'analytics.css') as $name) // Both sheets.
    {
        if (!is_file($folder . $name)) // The main site has no charts.
        {
            continue; // No such sheet.
        }

        foreach (g2mlCssReader_rules((string) file_get_contents($folder . $name)) as $rule) // Every rule.
        {
            if (!($rule['media'] === array() || $rule['media'] === array($media))) // Only plain rules, plus the media block asked for.
            {
                continue; // Another media block.
            }

            $order++; // The next position.

            foreach ($rule['selectors'] as $selector) // Each selector of the list.
            {
                if (preg_match('~^(:root|html)?((?:\[data-[a-z0-9-]+="[a-z]+"\])*)( \[data-bs-theme="dark"\])?$~', $selector, $parts) !== 1) // A colour block is chosen by attributes only.
                {
                    continue; // Not a colour block.
                }

                preg_match_all('~\[(data-[a-z0-9-]+)="([a-z]+)"\]~', $parts[2], $wanted, PREG_SET_ORDER); // Its attributes.
                $matches = true; // Until one differs.

                foreach ($wanted as $one) // Each attribute.
                {
                    if (!isset($attributes[$one[1]]) || $attributes[$one[1]] !== $one[2]) // The state lacks this attribute.
                    {
                        $matches = false; // A different state.
                    }
                }

                if (!$matches) // Does not apply.
                {
                    continue; // Next selector.
                }

                $nested = isset($parts[3]) && $parts[3] !== ''; // A selector for an always-dark part.
                $weight = count($wanted) * 10; // Attributes count most.

                if ($parts[1] === 'html') // An element name adds a little.
                {
                    $weight += 1; // One element name.
                }

                if ($parts[1] === ':root') // A pseudo-class weighs like an attribute.
                {
                    $weight += 10; // One pseudo-class.
                }

                $entry = array('weight' => $weight, 'order' => $order, 'body' => $rule['declarations']); // Remember it.

                if ($nested) // Kept apart for the dark parts.
                {
                    $entry['weight'] += 10; // The second attribute.
                    $found['dark'][] = $entry; // Applies to a dark part.
                    continue; // Next selector.
                }

                $found['page'][] = $entry; // Applies to the page element.

                // A lone dark selector also matches an always-dark part.
                if ($parts[1] === '' && count($wanted) === 1 && $wanted[0][1] === 'data-bs-theme' && $wanted[0][2] === 'dark') // Only a lone dark attribute.
                {
                    $found['dark'][] = $entry; // So it counts there too.
                }
            }

            // The dark blocks are read for always-dark parts even on a light page.
            if (in_array('[data-bs-theme="dark"]', $rule['selectors'], true) && $scheme === 'light') // On a light page the rule above was skipped.
            {
                $found['dark'][] = array('weight' => 10, 'order' => $order, 'body' => $rule['declarations']); // Add it for the dark parts.
            }
        }
    }

    $result = array(); // The two answers.

    foreach (array('page', 'dark') as $element) // The page first, because the other inherits from it.
    {
        $rules = $found[$element]; // The rules for this element.
        usort($rules, static function (array $a, array $b): int // Weakest first.
        {
            if ($a['weight'] !== $b['weight']) // Weight decides first.
            {
                return $a['weight'] <=> $b['weight']; // Smaller weight first.
            }

            return $a['order'] <=> $b['order']; // Then the order written.
        });

        $own = array(); // What this element declares itself.

        foreach ($rules as $rule) // Later and stronger rules win.
        {
            foreach ($rule['body'] as $property => $value) // Each declaration in turn.
            {
                $own[$property] = $value; // The later one replaces the earlier.
            }
        }

        $values = $own; // Its own declarations.

        if ($element === 'dark') // A dark part inherits.
        {
            $values = array_merge($result['page'], $own); // Plus what it inherits.
        }

        foreach ($values as $property => $value) // Replace var() with the value it names.
        {
            for ($depth = 0; $depth < 5 && preg_match('~var\((--[a-z0-9-]+)\)~', $values[$property], $name) === 1; $depth++) // A few levels of names are enough.
            {
                assert_true(isset($values[$name[1]]), 'No value for ' . $name[1] . ' in ' . $scheme . ' ' . $contrast . ' ' . $palette); // The name must exist.
                $values[$property] = str_replace($name[0], $values[$name[1]], $values[$property]); // Put the value in its place.
            }
        }

        $result[$element] = $values; // This element is done.
    }

    return $result; // Both elements.
}

/**
 * One variable as [r, g, b, a]. Reads color-mix() as the style sheet writes it.
 *
 * @return array<int, float>
 */
function g2mlColourTest_colour(array $values, string $name): array // Look one colour up.
{
    assert_true(isset($values[$name]), 'No colour for ' . $name); // It must exist.
    $value = trim(str_replace('!important', '', $values[$name])); // The value without "!important".

    if (preg_match('~^color-mix\(in srgb, (#[0-9a-fA-F]{6}) (\d+)%, (white|black)\)$~', $value, $mix) === 1) // A mix of two colours.
    {
        $other = '#000000'; // Mixed with black unless told otherwise.

        if ($mix[3] === 'white') // White was asked for.
        {
            $other = '#ffffff'; // So mix with white.
        }

        return _g2mlA11yTestMix(_g2mlA11yTestColour($mix[1]), _g2mlA11yTestColour($other), (float) $mix[2]); // The mixed colour.
    }

    return _g2mlA11yTestColour($value); // A plain colour.
}

/**
 * The colour one rule of style.css draws, in one state.
 *
 * @param  string                $folder    The site's style sheet folder.
 * @param  string                $selector  The rule's selector, as written.
 * @param  string                $property  The colour property to read.
 * @param  array<string, string> $page      The state's colour values.
 * @return array<int, float>
 */
function g2mlColourTest_ruleColour(string $folder, string $selector, string $property, array $page): array // Read one class.
{
    $value = ''; // Nothing found yet.

    foreach (g2mlCssReader_rules((string) file_get_contents($folder . 'style.css')) as $rule) // Every rule.
    {
        if ($rule['media'] === array() && in_array($selector, $rule['selectors'], true) && isset($rule['declarations'][$property])) // The rule asked for.
        {
            $value = $rule['declarations'][$property]; // A later rule wins.
        }
    }

    assert_true(preg_match('~var\((--[a-z0-9-]+)\)~', $value, $name) === 1, 'No rule with a named colour for ' . $selector . ' ' . $property); // It must use a named colour.

    return g2mlColourTest_colour($page, $name[1]); // The colour in this state.
}

/**
 * All eight states.
 *
 * @return array<int, array<int, string>>
 */
function g2mlColourTest_states(): array // Every combination.
{
    $states = array(); // The answer being built.

    foreach (array('light', 'dark') as $scheme) // Both schemes.
    {
        foreach (array('auto', 'more') as $contrast) // Both contrasts.
        {
            foreach (array('standard', 'cvd') as $palette) // Both palettes.
            {
                $states[] = array($scheme, $contrast, $palette); // One state.
            }
        }
    }

    return $states; // All eight.
}

/**
 * The two style sheet folders.
 *
 * @return array<int, string>
 */
function g2mlColourTest_folders(): array // Where the sheets are.
{
    $root = dirname(__DIR__, 2) . '/web/Go2My.Link/'; // The Go2My.Link web roots.

    return array($root . 'public_html/css/', $root . '_admin/public_html/css/'); // Main site, then dashboard.
}

test('display #354: every pair of colours passes in all eight colour states', function (): void // Contrast.
{
    $measured = 0; // How many pairs were measured.
    $failed   = array(); // The ones that fell short.

    foreach (g2mlColourTest_folders() as $folder) // Each site.
    {
        foreach (g2mlColourTest_states() as $state) // Each state.
        {
            [$scheme, $contrast, $palette] = $state; // Its three parts.
            $label = $scheme . '/' . $contrast . '/' . $palette . ' '; // Used in failure messages.
            $both  = g2mlColourTest_state($scheme, $contrast, $palette, $folder); // The colours that apply.
            $page  = $both['page']; // The page element.
            $dark  = $both['dark']; // An always-dark part.
            $text  = 4.5; // Standard minimums.
            $line  = 3.0; // Edges and rings.

            if ($contrast === 'more') // High contrast minimums.
            {
                $text = 7.0; // Stricter text.
                $line = 4.5; // Stricter edges.
            }

            $check = function (string $what, array $front, array $back, float $minimum) use (&$measured, &$failed, $label): void // Measure one pair.
            {
                $measured++; // Count it.
                $ratio = _g2mlA11yTestRatio($front, $back); // The contrast ratio.

                if ($ratio < $minimum) // Too faint.
                {
                    $failed[] = $label . $what . ' ' . number_format($ratio, 2) . ' (needs ' . $minimum . ')'; // Remember it.
                }
            };
            $c = static function (string $name) use ($page): array // A colour of the page.
            {
                return g2mlColourTest_colour($page, $name); // Looked up.
            };
            $d = static function (string $name) use ($dark): array // A colour of a dark part.
            {
                return g2mlColourTest_colour($dark, $name); // Looked up.
            };

            foreach (array('--bs-body-bg', '--bs-tertiary-bg', '--bs-secondary-bg') as $bg) // The page backgrounds.
            {
                foreach (array('--bs-body-color', '--bs-emphasis-color', '--bs-secondary-color', '--bs-link-color', '--bs-link-hover-color', '--bs-code-color', '--g2ml-ink-primary', '--g2ml-ink-secondary', '--g2ml-success-ink', '--g2ml-danger-ink', '--g2ml-warning-ink', '--g2ml-info-ink', '--bs-form-valid-color', '--bs-form-invalid-color', '--g2ml-brand-success', '--g2ml-brand-danger') as $ink) // Every text colour.
                {
                    $check($ink . ' on ' . $bg, $c($ink), $c($bg), $text); // Measured as text.
                }

                foreach (array('--g2ml-control-border', '--g2ml-focus-color', '--g2ml-brand-primary', '--g2ml-ink-primary', '--g2ml-ink-secondary', '--g2ml-secondary-edge', '--g2ml-success-edge', '--g2ml-danger-edge', '--g2ml-warning-edge', '--g2ml-info-edge', '--bs-form-valid-border-color', '--bs-form-invalid-border-color') as $edge) // Every edge and ring colour.
                {
                    $check($edge . ' edge on ' . $bg, $c($edge), $c($bg), $line); // Measured as an edge.
                }
            }

            $check('quietest text', $c('--bs-tertiary-color'), $c('--bs-body-bg'), $text); // Placeholder-like text.

            $knob = array(); // The knob colour is inside a picture.
            assert_true(preg_match('~fill=\'%23([0-9a-f]{6})\'~', $page['--g2ml-switch-knob'], $knob) === 1, $label . 'no switch knob colour'); // Read it out.
            $check('switch knob', _g2mlA11yTestColour('#' . $knob[1]), $c('--bs-body-bg'), $line); // Measured as an edge.

            foreach (array('secondary', 'success', 'danger', 'warning', 'info') as $name) // Buttons and badges.
            {
                $check($name . ' fill text', $c('--g2ml-' . $name . '-on-fill'), $c('--g2ml-' . $name . '-fill'), $text); // Text on the fill.
                $check($name . ' fill text, pointer over', $c('--g2ml-' . $name . '-on-fill'), $c('--g2ml-' . $name . '-fill-hover'), $text); // Text on the hover fill.
                $listed = array_map('intval', explode(',', $page['--bs-' . $name . '-rgb'])); // Bootstrap's badges use the numbers.
                assert_same(array_map('intval', array_slice($c('--g2ml-' . $name . '-fill'), 0, 3)), $listed, $label . $name . ' rgb does not match the fill'); // The two ways of writing the fill agree.
            }

            foreach (array('secondary', 'success', 'danger') as $name) // Used with Bootstrap's white text class.
            {
                $check('white text class on ' . $name, _g2mlA11yTestColour('#ffffff'), $c('--g2ml-' . $name . '-fill'), $text); // White text.
            }

            foreach (array('warning', 'info') as $name) // Used with Bootstrap's dark text class.
            {
                $check('dark text class on ' . $name, _g2mlA11yTestColour('#212529'), $c('--g2ml-' . $name . '-fill'), $text); // Dark text.
            }

            foreach (array('--g2ml-brand-primary', '--g2ml-brand-primary-hover', '--g2ml-brand-primary-active', '--g2ml-ink-primary', '--g2ml-ink-secondary', '--g2ml-success-ink', '--g2ml-danger-ink') as $fill) // Every primary and outline fill.
            {
                $check('on-brand text on ' . $fill, $c('--g2ml-on-brand'), $c($fill), $text); // Text on it.
            }

            $check('tick and current page number', _g2mlA11yTestColour('#ffffff'), $c('--g2ml-check-fill'), $text); // White tick on its fill.
            $check('skip link', $c('--g2ml-skip-color'), $c('--g2ml-skip-bg'), $text); // The skip link.

            foreach (array('primary', 'secondary', 'success', 'danger', 'warning', 'info') as $name) // Message boxes: their text and links.
            {
                $check($name . ' message', $c('--bs-' . $name . '-text-emphasis'), $c('--bs-' . $name . '-bg-subtle'), $text); // Message text and links.

                if ($contrast === 'more') // Edges count only here.
                {
                    $check($name . ' message edge', $c('--bs-' . $name . '-border-subtle'), $c('--bs-body-bg'), $line); // The box edge.
                }
            }

            if ($contrast === 'more') // In high contrast every box line counts.
            {
                foreach (array('--bs-border-color', '--bs-border-color-translucent') as $edge) // Both box line colours.
                {
                    $check($edge, $c($edge), $c('--bs-body-bg'), $line); // Measured as an edge.
                }
            }

            // Bootstrap's helper classes, as this site's own rules redraw them.
            foreach (array('success', 'danger', 'warning') as $name) // Coloured box lines.
            {
                $border = g2mlColourTest_ruleColour($folder, 'html .border-' . $name, 'border-color', $page); // What the class draws.

                foreach (array('--bs-body-bg', '--bs-tertiary-bg') as $bg) // The page and its panels.
                {
                    $check('.border-' . $name . ' on ' . $bg, $border, $c($bg), $line); // Measured as an edge.
                }
            }

            foreach (array('success', 'danger', 'secondary') as $name) // Coloured links.
            {
                foreach (array('', ':hover', ':focus') as $when) // At rest, under the pointer, focused.
                {
                    $link = g2mlColourTest_ruleColour($folder, 'html .link-' . $name . $when, 'color', $page); // What the class draws.

                    foreach (array('--bs-body-bg', '--bs-tertiary-bg') as $bg) // The page and its panels.
                    {
                        $check('.link-' . $name . $when . ' on ' . $bg, $link, $c($bg), $text); // Measured as text.
                    }
                }
            }

            $badgeText = g2mlColourTest_ruleColour($folder, 'html .text-bg-primary', 'color', $page); // Its words.
            $badgeFill = g2mlColourTest_ruleColour($folder, 'html .text-bg-primary', 'background-color', $page); // Its fill.
            $check('.text-bg-primary words', $badgeText, $badgeFill, $text); // Words on the fill.
            $check('.text-bg-primary fill', $badgeFill, $c('--bs-body-bg'), $line); // The fill on the page.

            if ($contrast === 'more') // A focused field keeps a strong edge.
            {
                foreach (array('.form-control', '.form-select', '.form-check-input') as $field) // Each kind of field.
                {
                    $selector = 'html[data-g2ml-contrast="more"] ' . $field . ':not(.is-valid):not(.is-invalid):focus'; // Beats Bootstrap's :focus rule.
                    $edge     = g2mlColourTest_ruleColour($folder, $selector, 'border-color', $page); // What the rule draws.
                    $check($field . ' focused edge', $edge, $c('--bs-body-bg'), $line); // Measured as an edge.
                }
            }

            // The top bar and the footer are always dark parts of the page.
            $nav = $d('--g2ml-nav-bg'); // The top bar's background.
            $check('bar text', $d('--g2ml-nav-fg'), $nav, $text); // Its text.
            $check('bar links', $d('--g2ml-nav-fg-soft'), $nav, $text); // Its links.
            $footer = _g2mlA11yTestColour('#212529'); // Bootstrap's bg-dark.

            foreach (array('--bs-body-color', '--bs-secondary-color', '--bs-link-color') as $ink) // The footer's text colours.
            {
                $check('footer ' . $ink, $d($ink), $footer, $text); // Measured on the footer.
            }

            $check('footer focus ring', $d('--g2ml-focus-color'), $footer, $line); // The ring there.
            $check('menu text', $d('--bs-body-color'), $d('--bs-body-bg'), $text); // Dropdown menus.
            $menu = $nav; // The current menu row.

            if ($contrast === 'more') // High contrast has its own menu row colour.
            {
                $menu = _g2mlA11yTestColour('#0a3d7a'); // Set by its own rule.
            }

            $check('current menu row', $d('--g2ml-nav-fg'), $menu, $text); // The chosen menu row.

            if (isset($page['--g2ml-chart-surface'])) // The dashboard's charts.
            {
                foreach (array('--g2ml-chart-ink-primary', '--g2ml-chart-ink-secondary', '--g2ml-chart-ink-muted') as $ink) // Chart words.
                {
                    $check($ink, $c($ink), $c('--g2ml-chart-surface'), $text); // Measured as text.
                }

                $check('single series', $c('--g2ml-chart-series-1'), $c('--g2ml-chart-surface'), $line); // The line and bar colour.

                foreach (array(4, 6, 8) as $series) // The key shapes made of lines only (analytics.js).
                {
                    $check('line-only key shape, series ' . $series, $c('--g2ml-chart-series-' . $series), $c('--g2ml-chart-surface'), $line); // The line is all there is to see.
                }

                if ($contrast === 'more' || $palette === 'cvd') // Slices are told apart by their outline.
                {
                    $check('slice outline', $c('--g2ml-chart-slice-edge'), $c('--g2ml-chart-surface'), $line); // The outline between slices.
                }
            }
        }
    }

    assert_true($measured > 2000, 'Only ' . $measured . ' pairs were measured'); // The loop really ran.
    assert_same(array(), $failed, count($failed) . " pairs fall short:\n" . implode("\n", $failed)); // Nothing fell short.
});

/**
 * How a colour looks with one kind of colour blindness (Machado, Oliveira and
 * Fernandes 2009, full strength), as CIE L*a*b* so that distances can be
 * measured.
 *
 * @return array<int, float>
 */
function g2mlColourTest_seen(array $colour, string $kind): array // Simulate one kind of eye.
{
    $matrices = array( // One matrix for each kind.
        'protan' => array(array(0.152286, 1.052583, -0.204868), array(0.114503, 0.786281, 0.099216), array(-0.003882, -0.048116, 1.051998)), // Red-weak.
        'deutan' => array(array(0.367322, 0.860646, -0.227968), array(0.280085, 0.672501, 0.047413), array(-0.011820, 0.042940, 0.968881)), // Green-weak.
        'tritan' => array(array(1.255528, -0.076749, -0.178779), array(-0.078411, 0.930809, 0.147602), array(0.004733, 0.691367, 0.303900)), // Blue-weak.
    );
    $linear = array(); // Light amounts.

    for ($index = 0; $index < 3; $index++) // Red, green, blue.
    {
        $channel = $colour[$index] / 255; // From 0 to 1.

        if ($channel <= 0.04045) // The dark end of the curve.
        {
            $linear[$index] = $channel / 12.92; // A straight line.
        }
        else // Otherwise.
        {
            $linear[$index] = pow(($channel + 0.055) / 1.055, 2.4); // The curve.
        }
    }

    $seen = array(); // After the simulation.

    foreach ($matrices[$kind] as $row) // Each row of the matrix.
    {
        $seen[] = max(0.0, min(1.0, ($row[0] * $linear[0]) + ($row[1] * $linear[1]) + ($row[2] * $linear[2]))); // Kept between 0 and 1.
    }

    $xyz = array( // Relative to white.
        ((0.4124 * $seen[0]) + (0.3576 * $seen[1]) + (0.1805 * $seen[2])) / 0.95047, // X.
        (0.2126 * $seen[0]) + (0.7152 * $seen[1]) + (0.0722 * $seen[2]), // Y.
        ((0.0193 * $seen[0]) + (0.1192 * $seen[1]) + (0.9505 * $seen[2])) / 1.08883, // Z.
    );
    $f = array(); // The three helper values.

    foreach ($xyz as $value) // Each of X, Y, Z.
    {
        if ($value > 0.008856) // The usual case.
        {
            $f[] = pow($value, 1 / 3); // Cube root.
        }
        else // Very dark values.
        {
            $f[] = (7.787 * $value) + (16 / 116); // A straight line.
        }
    }

    return array((116 * $f[1]) - 16, 500 * ($f[0] - $f[1]), 200 * ($f[1] - $f[2])); // L, a and b.
}

/**
 * The distance between two colours as one kind of eye sees them (CIE 1976).
 */
function g2mlColourTest_distance(array $first, array $second, string $kind): float // Measure how different two colours look.
{
    $a = g2mlColourTest_seen($first, $kind); // The first as seen.
    $b = g2mlColourTest_seen($second, $kind); // The second as seen.

    return sqrt((($a[0] - $b[0]) ** 2) + (($a[1] - $b[1]) ** 2) + (($a[2] - $b[2]) ** 2)); // Straight-line distance.
}

test('display #354: colour-blind friendly colours stay apart for protan, deutan and tritan eyes', function (): void // The simulation.
{
    $folder = g2mlColourTest_folders()[1]; // The dashboard has both sheets.
    $failed = array(); // Pairs too close together.
    $least  = array('status' => 1000.0, 'series' => 1000.0); // The closest pairs found.

    foreach (g2mlColourTest_states() as $state) // Each state.
    {
        [$scheme, $contrast, $palette] = $state; // Its three parts.

        if ($palette !== 'cvd') // Only these colours make the promise.
        {
            continue; // Next state.
        }

        $page = g2mlColourTest_state($scheme, $contrast, $palette, $folder)['page']; // Its colours.

        foreach (array('protan', 'deutan', 'tritan') as $kind) // Each kind of eye.
        {
            $label = $scheme . '/' . $contrast . ' ' . $kind . ' '; // Used in failure messages.

            foreach (array('ink', 'fill') as $use) // Success against danger.
            {
                $distance        = g2mlColourTest_distance(g2mlColourTest_colour($page, '--g2ml-success-' . $use), g2mlColourTest_colour($page, '--g2ml-danger-' . $use), $kind); // How far apart they look.
                $least['status'] = min($least['status'], $distance); // The closest seen.

                if ($distance < 20.0) // Too alike.
                {
                    $failed[] = $label . 'success and danger ' . $use . ' ' . number_format($distance, 1); // Remember it.
                }
            }

            for ($first = 1; $first <= 8; $first++) // Every pair of chart series.
            {
                for ($second = $first + 1; $second <= 8; $second++) // Each later series.
                {
                    $distance        = g2mlColourTest_distance(g2mlColourTest_colour($page, '--g2ml-chart-series-' . $first), g2mlColourTest_colour($page, '--g2ml-chart-series-' . $second), $kind); // How far apart they look.
                    $least['series'] = min($least['series'], $distance); // The closest seen.

                    if ($distance < 8.0) // Too alike.
                    {
                        $failed[] = $label . 'series ' . $first . ' and ' . $second . ' ' . number_format($distance, 1); // Remember it.
                    }
                }
            }
        }
    }

    assert_same(array(), $failed, "Too close:\n" . implode("\n", $failed)); // None too close.
    assert_true($least['status'] < 1000.0 && $least['series'] < 1000.0, 'Nothing was compared'); // The loops really ran.
});

test('display #354: each series also has its own shape and line pattern', function (): void // Not colour alone.
{
    $script = (string) file_get_contents(dirname(__DIR__, 2) . '/web/Go2My.Link/_admin/public_html/js/analytics.js'); // The chart script.

    assert_true(preg_match('~var SERIES_SHAPES = \[(.*?)\];~', $script, $shapes) === 1); // The list of shapes.
    assert_same(8, count(array_unique(array_map('trim', explode(',', $shapes[1]))))); // Eight different ones.
    assert_true(preg_match('~var SERIES_DASHES = \[(.*)\];~', $script, $dashes) === 1); // The list of line patterns.
    preg_match_all('~\[[0-9, ]*\]~', $dashes[1], $each); // Each pattern.
    assert_same(8, count(array_unique($each[0]))); // Eight different ones.
    assert_contains('borderDash: lineStyle.dash', $script); // The line chart uses the pattern.
    assert_contains('pointStyle: lineStyle.shape', $script); // And the shape.
    assert_contains('plugins.push(sliceShapesPlugin)', $script); // Ring charts get shapes.
});

test('display #354: "same as my device" follows a request for more contrast with the same rules', function (): void // The two copies.
{
    foreach (g2mlColourTest_folders() as $folder) // Each site.
    {
        foreach (array('style.css', 'analytics.css') as $name) // Both sheets.
        {
            if (!is_file($folder . $name)) // No such sheet.
            {
                continue; // Next.
            }

            $chosen = array(); // Rules for the explicit choice.
            $device = array(); // Rules inside the media block.

            foreach (g2mlCssReader_rules((string) file_get_contents($folder . $name)) as $rule) // Every rule.
            {
                $list = implode(',', $rule['selectors']); // Its selectors as text.

                if ($rule['media'] === array() && str_contains($list, '[data-g2ml-contrast="more"]')) // An explicit high-contrast rule.
                {
                    $chosen[] = array(str_replace('contrast="more"', 'contrast="auto"', $list), $rule['declarations']); // What the copy should be.
                }

                if ($rule['media'] === array('@media (prefers-contrast: more)')) // A rule in the media block.
                {
                    $device[] = array($list, $rule['declarations']); // Remember it.
                }
            }

            assert_true(count($chosen) > 0, $name . ': no high-contrast rules'); // There is something to compare.
            assert_same($chosen, $device, $name . ': the two copies differ'); // The same, in the same order.
        }
    }
});

test('display #354: thick ring, forced colours, underlined links, footer link height and message links', function (): void // The other rules.
{
    foreach (g2mlColourTest_folders() as $folder) // Each site.
    {
        $rules = array(); // Rules by media and selector.

        foreach (g2mlCssReader_rules((string) file_get_contents($folder . 'style.css')) as $rule) // Every rule.
        {
            $rules[implode(' ', $rule['media']) . '|' . implode(',', $rule['selectors'])] = $rule['declarations']; // Filed.
        }

        assert_same('5px !important', $rules['|html[data-g2ml-contrast="more"] *:focus-visible']['outline-width']); // The thick ring.
        assert_same('3px solid Highlight !important', $rules['@media (forced-colors: active)|*:focus-visible']['outline']); // The forced-colours ring.
        assert_same('underline !important', $rules['|html[data-g2ml-palette="cvd"] a:not(.btn):not(.nav-link):not(.navbar-brand):not(.dropdown-item):not(.page-link):not(.list-group-item)']['text-decoration']); // Underlined links.
        assert_same('1.5rem', $rules['|footer ul a']['min-height']); // 24 pixels high.
        assert_same('inline-block', $rules['|footer ul a']['display']); // So the height applies.
        assert_same('underline', $rules['|html .alert a:not(.btn)']['text-decoration']); // Message links.
        assert_same('var(--g2ml-control-border)', $rules['|html .form-control,html .form-select,html .form-check-input']['border-color']); // Visible field edges.
    }
});
