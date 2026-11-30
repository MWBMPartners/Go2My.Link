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
 * 🧪 Check — the safety check page's countdown can be stopped (#337, D-074)
 * ============================================================================
 *
 * Builds validating.php in a separate PHP process and reads the HTML.
 *
 * WHAT THIS CHECK CANNOT DO
 *
 * It does not run the script in a browser or use a screen reader.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.0.0 (#337)
 * ============================================================================
 */

declare(strict_types=1);

/**
 * The HTML of the safety check page.
 *
 * @param  string|null $delay        Value of redirect.fallback_delay; null for no setting.
 * @param  string      $destination  The destination address.
 * @return string
 */
function _g2mlCheckingPageRender(?string $delay = null, string $destination = 'https://example.com/page'): string
{
    // The repository's top folder.
    $root = dirname(__DIR__, 2);
    // A small program that provides what index.php would, then builds the page.
    $program = 'define("G2ML_COMPONENT", "B");'
        . 'function getSetting($key, $default = null) { global $delay; if ($key === "redirect.fallback_delay" && $delay !== null) { return $delay; } return $default; }'
        . 'function getDomainFallbackURL($handle) { return "https://example.com/safe"; }'
        . 'require ' . var_export($root . '/web/_functions/security.php', true) . ';'
        . 'require ' . var_export($root . '/web/G2My.Link/_functions/error_text.php', true) . ';'
        . '$delay = ' . var_export($delay, true) . ';'
        . '$destination = ' . var_export($destination, true) . ';'
        . '$orgHandle = null; $shortCode = "abc";'
        . 'require ' . var_export($root . '/web/G2My.Link/public_html/validating.php', true) . ';';

    // Run it and collect what it printed.
    $output = array();
    $status = 1;
    exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($program) . ' 2>&1', $output, $status);
    $html = implode("\n", $output);

    // A failure to build the page fails the test.
    assert_same(0, $status, $html);

    return $html;
}

test('#337: the countdown is 30 seconds by default, and a chosen number is used', function (): void
{
    assert_contains('var remaining      = 30;', _g2mlCheckingPageRender());
    assert_contains('var remaining      = 45;', _g2mlCheckingPageRender('45'));
    assert_contains('var remaining      = 20;', _g2mlCheckingPageRender('5'), 'Never shorter than twenty seconds');
    assert_contains('var remaining      = 25;', _g2mlCheckingPageRender('25'));
    assert_contains('var remaining      = 30;', _g2mlCheckingPageRender('0'), 'Zero would move the visitor on at once');

    $seed = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_sql/seeds/006_phase3_settings.sql');
    assert_contains("'30', '30', 'Seconds counted down", $seed);
});

test('#337: a native button stops the countdown and comes before the other links', function (): void
{
    $html = _g2mlCheckingPageRender();

    assert_contains('<button type="button" id="countdown-stop"', $html);
    assert_contains('Stop the countdown', $html);
    assert_true(strpos($html, 'id="countdown-stop"') < strpos($html, 'Proceed Anyway'), 'Tab reaches Stop first');
    assert_contains("stopEl.addEventListener('click'", $html);
    assert_contains('Go Somewhere Safe', $html);
});

test('#337: without JavaScript the page does not move and offers a link to the safe page', function (): void
{
    $html = _g2mlCheckingPageRender();

    assert_false(str_contains($html, 'http-equiv="refresh"'), 'No automatic refresh');
    assert_same(1, preg_match('#<noscript>(.*?)</noscript>#s', $html, $found));
    assert_contains('href="https://example.com/safe"', $found[1]);
    assert_false(str_contains($found[1], 'example.com/page'), 'Not the unchecked destination');
    assert_same(1, preg_match('#<div id="countdown-block"[^>]*\shidden>#', $html), 'No countdown is shown without the script');
});

test('#337: screen readers get one polite reminder and one "stopped" message', function (): void
{
    $html = _g2mlCheckingPageRender();

    assert_same(1, substr_count($html, 'aria-live='), 'One live region');
    assert_contains('aria-live="polite" role="status"', $html);
    assert_false(str_contains($html, 'role="progressbar"'), 'The moving bar is not announced');
    assert_same(2, substr_count($html, 'statusEl.textContent ='), 'Two messages at most');
    assert_contains('remaining === 10', $html);
    assert_contains('prefers-reduced-motion: reduce', $html);
});

test('#337: an address containing a closing script tag cannot end the script', function (): void
{
    $html = _g2mlCheckingPageRender(null, 'https://example.com/</script><script>alert(1)</script>');

    assert_false(str_contains($html, '<script>alert(1)'), 'The address is encoded');
    // The theme script and the countdown script: any third closing tag (even in a comment) cuts a script short.
    assert_same(2, substr_count($html, '</script>'), 'Each script ends only where it should');
});
