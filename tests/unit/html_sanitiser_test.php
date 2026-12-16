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
 * 🧪 Unit tests — user HTML/CSS sanitiser (Component C.6, #49)
 * ============================================================================
 *
 * An adversarial XSS payload battery against g2ml_sanitiseUserHTML() /
 * g2ml_sanitiseUserCSS() (web/_functions/html_sanitiser.php), plus the benign
 * cases that must be PRESERVED, the mXSS fixed-point behaviour, the size caps,
 * and the strict CSP string.
 *
 * These are DB-FREE: the sanitiser only needs ext-dom/libxml and (optionally)
 * g2ml_sanitiseURL() from security.php, both loaded below.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.2.0 — Phase 8 (#49)
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/security.php';
require_once dirname(__DIR__, 2) . '/web/_functions/html_sanitiser.php';

// ----------------------------------------------------------------------------
// Local helpers — "must NOT contain" and a case-insensitive variant.
// ----------------------------------------------------------------------------

/**
 * Assert that a haystack does NOT contain a needle (case-insensitive).
 *
 * @param  string $needle
 * @param  string $haystack
 * @param  string $message
 * @return void
 */
function g2ml_san_assert_not_contains_ci(string $needle, string $haystack, string $message = ''): void
{
    if (stripos($haystack, $needle) !== false)
    {
        $detail = 'Expected NOT to find ' . g2ml_test_export($needle) . ' within ' . g2ml_test_export($haystack);
        throw new G2mlAssertionError(g2ml_test_format_message($detail, $message));
    }
}

/**
 * The core "is this output safe?" smoke check applied to every payload result:
 * no script element, no on* handler, no javascript:/vbscript: scheme, no
 * iframe/object/embed/svg/math, no expression( CSS call.
 *
 * @param  string $output
 * @param  string $context
 * @return void
 */
function g2ml_san_assert_output_is_inert(string $output, string $context): void
{
    g2ml_san_assert_not_contains_ci('<script', $output, $context . ' — no <script');
    g2ml_san_assert_not_contains_ci('</script', $output, $context . ' — no </script');
    g2ml_san_assert_not_contains_ci('<iframe', $output, $context . ' — no <iframe');
    g2ml_san_assert_not_contains_ci('<object', $output, $context . ' — no <object');
    g2ml_san_assert_not_contains_ci('<embed', $output, $context . ' — no <embed');
    g2ml_san_assert_not_contains_ci('<svg', $output, $context . ' — no <svg');
    g2ml_san_assert_not_contains_ci('<math', $output, $context . ' — no <math');
    g2ml_san_assert_not_contains_ci('<form', $output, $context . ' — no <form');
    g2ml_san_assert_not_contains_ci('<meta', $output, $context . ' — no <meta');
    g2ml_san_assert_not_contains_ci('<link', $output, $context . ' — no <link');
    g2ml_san_assert_not_contains_ci('<base', $output, $context . ' — no <base');
    g2ml_san_assert_not_contains_ci('javascript:', $output, $context . ' — no javascript: scheme');
    g2ml_san_assert_not_contains_ci('vbscript:', $output, $context . ' — no vbscript: scheme');
    g2ml_san_assert_not_contains_ci('expression(', $output, $context . ' — no CSS expression(');

    // Fail the test when an event-handler attribute (such as onclick) is left in the output.
    if (preg_match('/\son[a-z]+\s*=/i', $output) === 1)
    {
        throw new G2mlAssertionError($context . ' — an on* event-handler attribute survived: ' . $output);
    }
}

// ============================================================================
// 🧨 XSS payload battery — each must be neutralised
// ============================================================================

// Test: sanitiser: <script> is stripped, surrounding text kept
test('sanitiser: <script> is stripped, surrounding text kept', function (): void
{
    $out = g2ml_sanitiseUserHTML('<script>alert(1)</script>Hello');
    g2ml_san_assert_output_is_inert($out, 'script');
    assert_contains('Hello', $out, 'Benign trailing text must survive');
    assert_false(str_contains($out, 'alert(1)'), 'The script body must not survive as markup');
});

// Test: sanitiser: <img onerror> — the handler is removed
test('sanitiser: <img onerror> — the handler is removed', function (): void
{
    $out = g2ml_sanitiseUserHTML('<img src=x onerror="alert(1)">');
    g2ml_san_assert_output_is_inert($out, 'img onerror');
});

// Test: sanitiser: <svg/onload> is removed entirely
test('sanitiser: <svg/onload> is removed entirely', function (): void
{
    $out = g2ml_sanitiseUserHTML('<svg/onload=alert(1)>');
    g2ml_san_assert_output_is_inert($out, 'svg onload');
    assert_same('', trim($out), 'A bare <svg onload> yields no output at all');
});

// Test: sanitiser: javascript: href is removed
test('sanitiser: javascript: href is removed', function (): void
{
    $out = g2ml_sanitiseUserHTML('<a href="javascript:alert(1)">click</a>');
    g2ml_san_assert_output_is_inert($out, 'js href');
    assert_contains('click', $out, 'The link text is kept even though the href is dropped');
    assert_false(str_contains($out, 'href='), 'No href attribute must remain');
});

test('sanitiser: control-char-obfuscated javascript href is removed', function (): void
{
    // &#9; decodes to a TAB inside "java<TAB>script:" — a classic filter bypass.
    $out = g2ml_sanitiseUserHTML('<a href="java&#9;script:alert(1)">click</a>');
    g2ml_san_assert_output_is_inert($out, 'js href tab');
    assert_false(str_contains($out, 'href='), 'The obfuscated javascript href must be dropped');
});

// Test: sanitiser: entity-encoded javascript href is removed
test('sanitiser: entity-encoded javascript href is removed', function (): void
{
    $out = g2ml_sanitiseUserHTML('<a href="&#106;avascript:alert(1)">x</a>');
    g2ml_san_assert_output_is_inert($out, 'entity handler');
    assert_false(str_contains($out, 'href='), 'The entity-encoded javascript href must be dropped');
});

// Test: sanitiser: vbscript: href is removed
test('sanitiser: vbscript: href is removed', function (): void
{
    $out = g2ml_sanitiseUserHTML('<a href="vbscript:msgbox(1)">x</a>');
    g2ml_san_assert_output_is_inert($out, 'vbscript href');
    assert_false(str_contains($out, 'href='), 'The vbscript href must be dropped');
});

// Test: sanitiser: data:text/html href is removed
test('sanitiser: data:text/html href is removed', function (): void
{
    $out = g2ml_sanitiseUserHTML('<a href="data:text/html,<script>alert(1)</script>">x</a>');
    g2ml_san_assert_output_is_inert($out, 'data html href');
    assert_false(str_contains($out, 'href='), 'A data:text/html href must be dropped');
});

// Test: sanitiser: <iframe> is removed with its subtree
test('sanitiser: <iframe> is removed with its subtree', function (): void
{
    $out = g2ml_sanitiseUserHTML('<iframe src="https://evil.example/x"></iframe>after');
    g2ml_san_assert_output_is_inert($out, 'iframe');
    assert_contains('after', $out, 'Trailing text survives');
});

// Test: sanitiser: <style>@import is removed with its subtree
test('sanitiser: <style>@import is removed with its subtree', function (): void
{
    $out = g2ml_sanitiseUserHTML('<style>@import url(https://evil.example/x.css)</style>body');
    g2ml_san_assert_output_is_inert($out, 'style import');
    assert_contains('body', $out, 'Trailing text survives');
    g2ml_san_assert_not_contains_ci('@import', $out, 'No @import survives');
});

// Test: sanitiser: uppercase OnErRoR is removed
test('sanitiser: uppercase OnErRoR is removed', function (): void
{
    $out = g2ml_sanitiseUserHTML('<IMG SRC=x OnErRoR=alert(1)>');
    g2ml_san_assert_output_is_inert($out, 'mixed-case onerror');
});

// Test: sanitiser: nested/broken markup (mXSS shape) yields no script
test('sanitiser: nested/broken markup (mXSS shape) yields no script', function (): void
{
    $out = g2ml_sanitiseUserHTML('<div><p>hi<script>alert(1)</p></div>');
    g2ml_san_assert_output_is_inert($out, 'nested broken');
    assert_contains('hi', $out, 'Benign text survives');
});

// Test: sanitiser: mXSS via <noscript> raw-text is neutralised
test('sanitiser: mXSS via <noscript> raw-text is neutralised', function (): void
{
    $payload = '<noscript><p title="</noscript><img src=x onerror=alert(1)>">';
    $out     = g2ml_sanitiseUserHTML($payload);
    g2ml_san_assert_output_is_inert($out, 'noscript mXSS');
});

// Test: sanitiser: <form>/<input> are removed with subtree
test('sanitiser: <form>/<input> are removed with subtree', function (): void
{
    $out = g2ml_sanitiseUserHTML('<form action="/x"><input name="a"></form>keep');
    g2ml_san_assert_output_is_inert($out, 'form');
    assert_contains('keep', $out, 'Trailing text survives');
    g2ml_san_assert_not_contains_ci('<input', $out, 'No <input survives');
});

// Test: sanitiser: inline style expression() is neutralised
test('sanitiser: inline style expression() is neutralised', function (): void
{
    $out = g2ml_sanitiseUserHTML('<div style="width:expression(alert(1));color:red">hi</div>');
    g2ml_san_assert_output_is_inert($out, 'style expression');
    assert_contains('hi', $out, 'Content survives');
});

// Test: sanitiser: inline style url(javascript:) is neutralised
test('sanitiser: inline style url(javascript:) is neutralised', function (): void
{
    $out = g2ml_sanitiseUserHTML('<div style="background:url(javascript:alert(1))">hi</div>');
    g2ml_san_assert_output_is_inert($out, 'style url js');
    assert_contains('hi', $out, 'Content survives');
});

// Test: sanitiser: HTML comments (conditional-comment vector) are removed
test('sanitiser: HTML comments (conditional-comment vector) are removed', function (): void
{
    $out = g2ml_sanitiseUserHTML('a<!--[if IE]><script>alert(1)</script><![endif]-->b');
    g2ml_san_assert_output_is_inert($out, 'conditional comment');
    g2ml_san_assert_not_contains_ci('<!--', $out, 'No HTML comment survives');
});

// Test: sanitiser: data:image/svg src is rejected (SVG can carry script)
test('sanitiser: data:image/svg src is rejected (SVG can carry script)', function (): void
{
    $out = g2ml_sanitiseUserHTML('<img src="data:image/svg+xml,<svg onload=alert(1)>">');
    g2ml_san_assert_output_is_inert($out, 'svg data img');
    g2ml_san_assert_not_contains_ci('data:image/svg', $out, 'A data:image/svg src must be dropped');
});

// ============================================================================
// ✅ Benign content must be PRESERVED (a sanitiser that destroys everything is
//    useless — prove it keeps the good parts)
// ============================================================================

// Test: sanitiser: benign rich HTML is preserved
test('sanitiser: benign rich HTML is preserved', function (): void
{
    $in  = '<h1>Title</h1><p class="lead">Hello <strong>world</strong> '
        . '<a href="https://ok.example">link</a></p>'
        . '<img src="https://ok.example/a.png" alt="pic">';
    $out = g2ml_sanitiseUserHTML($in);

    // Harmless HTML must come out inert, with its heading, bold text, link, image source and class all kept.
    g2ml_san_assert_output_is_inert($out, 'benign');
    assert_contains('<h1>Title</h1>', $out, 'Heading preserved');
    assert_contains('<strong>world</strong>', $out, 'Strong preserved');
    assert_contains('href="https://ok.example"', $out, 'https href preserved');
    assert_contains('src="https://ok.example/a.png"', $out, 'https img src preserved');
    assert_contains('class="lead"', $out, 'class attribute preserved');
});

// Test: sanitiser: data:image/png src is allowed
test('sanitiser: data:image/png src is allowed', function (): void
{
    $out = g2ml_sanitiseUserHTML('<img src="data:image/png;base64,iVBORw0KGgo=" alt="p">');
    g2ml_san_assert_output_is_inert($out, 'data png');
    assert_contains('data:image/png;base64', $out, 'A data:image/png src is allowed');
});

// Test: sanitiser: relative and anchor hrefs are allowed
test('sanitiser: relative and anchor hrefs are allowed', function (): void
{
    $out = g2ml_sanitiseUserHTML('<a href="#top">top</a><a href="/about">about</a>');
    g2ml_san_assert_output_is_inert($out, 'relative href');
    assert_contains('href="#top"', $out, 'Anchor href preserved');
    assert_contains('href="/about"', $out, 'Relative href preserved');
});

// Test: sanitiser: protocol-relative href is rejected
test('sanitiser: protocol-relative href is rejected', function (): void
{
    $out = g2ml_sanitiseUserHTML('<a href="//evil.example/x">x</a>');
    assert_false(str_contains($out, 'href='), 'A protocol-relative // href must be dropped');
});

// Test: sanitiser: a table is preserved
test('sanitiser: a table is preserved', function (): void
{
    $out = g2ml_sanitiseUserHTML('<table><tr><td>cell</td></tr></table>');
    assert_contains('<td>cell</td>', $out, 'Table cell content preserved');
});

// Test: sanitiser: UTF-8 content is preserved
test('sanitiser: UTF-8 content is preserved', function (): void
{
    $out = g2ml_sanitiseUserHTML('<p>Héllo — wörld 日本語 😀</p>');
    assert_contains('日本語', $out, 'CJK preserved');
    assert_contains('Héllo', $out, 'Accented Latin preserved');
    assert_contains('😀', $out, 'Emoji preserved');
});

// ============================================================================
// 🧬 mXSS fixed-point, caps, and empties
// ============================================================================

// Test: sanitiser: output is a FIXED POINT (re-sanitising is a no-op)
test('sanitiser: output is a FIXED POINT (re-sanitising is a no-op)', function (): void
{
    $payloads = [
        '<div><p>hi<script>alert(1)</p></div>',
        '<a href="javascript:alert(1)">x</a>',
        '<div style="width:expression(alert(1))">y</div>',
        '<h1>Title</h1><p>Body <a href="https://ok.example">l</a></p>',
        '<img src="data:image/png;base64,AAAA" alt="a">',
    ];

    // Cleaning HTML that has already been cleaned must change nothing.
    foreach ($payloads as $payload)
    {
        $once  = g2ml_sanitiseUserHTML($payload);
        $twice = g2ml_sanitiseUserHTML($once);
        assert_same($once, $twice, 'Sanitising the sanitiser output must not change it: ' . $payload);
    }
});

// Test: sanitiser: null and empty input return an empty string
test('sanitiser: null and empty input return an empty string', function (): void
{
    assert_same('', g2ml_sanitiseUserHTML(null), 'null -> empty');
    assert_same('', g2ml_sanitiseUserHTML(''), 'empty -> empty');
});

// Test: sanitiser: oversized HTML is capped, still inert
test('sanitiser: oversized HTML is capped, still inert', function (): void
{
    $big = str_repeat('<p>x</p>', 40000) . '<script>alert(1)</script>';
    $out = g2ml_sanitiseUserHTML($big);
    assert_true(strlen($out) <= G2ML_CUSTOM_HTML_MAX_BYTES * 2, 'Output is bounded');
    g2ml_san_assert_not_contains_ci('<script', $out, 'Even a capped huge input stays script-free');
});

// ============================================================================
// 🎨 CSS sanitiser
// ============================================================================

// Test: css: @import, expression, url(javascript:), and </style> breakout are neutralised
test('css: @import, expression, url(javascript:), and </style> breakout are neutralised', function (): void
{
    $in  = '@import url(https://evil.example/x.css); '
        . 'body{background:url(javascript:alert(1))} '
        . '.a{width:expression(alert(1))} '
        . '.c{content:"</style><script>alert(1)</script>"}';
    $out = g2ml_sanitiseUserCSS($in);

    g2ml_san_assert_not_contains_ci('@import', $out, 'No @import');
    g2ml_san_assert_not_contains_ci('expression(', $out, 'No expression(');
    g2ml_san_assert_not_contains_ci('javascript:', $out, 'No javascript:');
    // The single most important CSS property: it can never break out of <style>.
    assert_false(str_contains($out, '<'), 'No "<" may survive — a </style> breakout is impossible');
});

// Test: css: url(https) and url(data:image/png) are allowed
test('css: url(https) and url(data:image/png) are allowed', function (): void
{
    $out = g2ml_sanitiseUserCSS('.a{background:url(https://ok.example/i.png)} .b{background:url(data:image/png;base64,AAAA)}');
    assert_contains("url('https://ok.example/i.png')", $out, 'https url allowed');
    assert_contains('data:image/png;base64,AAAA', $out, 'data:image/png url allowed');
});

// Test: css: url(data:image/svg) is rejected
test('css: url(data:image/svg) is rejected', function (): void
{
    $out = g2ml_sanitiseUserCSS('.a{background:url(data:image/svg+xml,<svg onload=alert(1)>)}');
    g2ml_san_assert_not_contains_ci('data:image/svg', $out, 'A data:image/svg CSS url must be dropped');
    assert_false(str_contains($out, '<'), 'No "<" survives');
});

// Test: css: -moz-binding and behavior: are neutralised
test('css: -moz-binding and behavior: are neutralised', function (): void
{
    $out = g2ml_sanitiseUserCSS('.a{-moz-binding:url(https://evil.example/x.xml#y)} .b{behavior:url(x.htc)}');
    g2ml_san_assert_not_contains_ci('-moz-binding', $out, 'No -moz-binding');
    g2ml_san_assert_not_contains_ci('behavior:', $out, 'No behavior:');
});

// Test: css: null and empty return empty
test('css: null and empty return empty', function (): void
{
    assert_same('', g2ml_sanitiseUserCSS(null), 'null -> empty');
    assert_same('', g2ml_sanitiseUserCSS(''), 'empty -> empty');
});

// ----------------------------------------------------------------------------
// #207 — a CSS backslash escape (a browser decodes \69 as 'i' before parsing)
// used to hide a keyword from the checks above. The fix removes every
// backslash before those checks run, which also breaks the escape a browser
// would need to decode it back — so the browser never sees the real keyword
// either. For @import and expression(), that leaves a broken, unrecognised
// token (e.g. 'e78pression('), inert either way, so the tests below check
// for the ABSENCE of the real keyword, not for a specific replacement.
// ----------------------------------------------------------------------------

// Test: css: a backslash-escaped @import (#207) does not survive as @import
test('css: a backslash-escaped @import (#207) does not survive as @import', function (): void
{
    $out = g2ml_sanitiseUserCSS('@\69mport url(\'https://evil.example/x.css\');');
    g2ml_san_assert_not_contains_ci('@import', $out, 'No @import survives the escape');
    assert_false(str_contains($out, '\\'), 'No backslash survives');
});

// Test: css: a backslash-escaped expression() (#207) does not survive as a working call
test('css: a backslash-escaped expression() (#207) does not survive as a working call', function (): void
{
    $out = g2ml_sanitiseUserCSS('width: e\78pression(alert(1));');
    g2ml_san_assert_not_contains_ci('expression(', $out, 'No expression( survives the escape');
    assert_false(str_contains($out, '\\'), 'No backslash survives');
});

test('css: a backslash-escaped url(javascript:) (#207) is neutralised', function (): void
{
    // The javascript:/vbscript: check matches the scheme text anywhere in the
    // string, so it still catches this even though 'u\72l(' is not 'url('.
    $out = g2ml_sanitiseUserCSS('background: u\72l(javascript:alert(1));');
    g2ml_san_assert_not_contains_ci('javascript:', $out, 'No javascript: scheme survives');
    assert_contains('blocked:', $out, 'The javascript: scheme is neutralised in place');
    assert_false(str_contains($out, '\\'), 'No backslash survives');
});

test('css: an entity-encoded backslash in an inline style attribute (#207) is caught', function (): void
{
    // &#92; is decoded to a literal backslash by the DOM parser before the
    // style attribute value ever reaches the CSS cleaner, so it is removed
    // exactly like a literal backslash typed directly.
    $out = g2ml_sanitiseUserHTML('<p style="background:u&#92;72l(javascript:alert(1))">x</p>');
    g2ml_san_assert_not_contains_ci('javascript:', $out, 'No javascript: scheme survives in the inline style');
    assert_false(str_contains($out, '\\'), 'No backslash survives in the inline style');
});

// Test: css: cleaning a backslash-escaped payload twice gives the same result (#207)
test('css: cleaning a backslash-escaped payload twice gives the same result (#207)', function (): void
{
    $payloads = [
        '@\69mport url(\'https://evil.example/x.css\');',
        'width: e\78pression(alert(1));',
        'background: u\72l(javascript:alert(1));',
    ];

    // Cleaning CSS that has already been cleaned must change nothing.
    foreach ($payloads as $payload)
    {
        $once  = g2ml_sanitiseUserCSS($payload);
        $twice = g2ml_sanitiseUserCSS($once);
        assert_same($once, $twice, 'Cleaning the cleaned CSS again must not change it: ' . $payload);
    }
});

// ============================================================================
// 🛡️ The strict CSP backstop
// ============================================================================

// Test: csp: the custom-HTML CSP has script-src none and the required directives
test('csp: the custom-HTML CSP has script-src none and the required directives', function (): void
{
    $csp = g2ml_linkspageCustomHtmlCSP();
    assert_contains("script-src 'none'", $csp, 'script-src none is the backstop');
    assert_contains("object-src 'none'", $csp, 'object-src none');
    assert_contains("base-uri 'none'", $csp, 'base-uri none');
    assert_contains("frame-ancestors 'self'", $csp, 'frame-ancestors self');
    assert_contains("form-action 'self'", $csp, 'form-action self');
    assert_contains("default-src 'self'", $csp, 'default-src self');
    assert_contains("style-src 'self' 'unsafe-inline'", $csp, 'style-src');
    assert_contains("img-src 'self' https: data:", $csp, 'img-src');
});
