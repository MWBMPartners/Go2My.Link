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
 * 🧪 Regression tests — the one shared destination check (#205)
 * ============================================================================
 *
 * Before #205 the dashboard's edit-link page ran only ONE of the three
 * checks createShortURL() ran (sanitise the URL; refuse our own short
 * domains; refuse internal/metadata hosts), and the API's PUT handler ran
 * two of the three but skipped the own-domain check. So an existing link
 * could be EDITED to point somewhere its own CREATION would have refused.
 * g2ml_validateLinkDestination() (web/Go2My.Link/_functions/
 * shorturl_create.php) now holds all three checks in one place; this file
 * pins its decisions down so a future change to any one path cannot drift
 * from the others.
 *
 * This runner is DB-free (see tests/run.php), so every test sets
 * $GLOBALS['g2ml_link_destination_custom_domains_override'] before calling
 * the function under test — that global is the function's own documented
 * test seam for supplying "our own registered custom short domains"
 * without a database, and it must be set (even to an empty array) or the
 * function falls through to a live tblOrgShortDomains query that dbSelect()
 * (undefined here) cannot answer.
 *
 * The 'ok' cases look up real DNS names (example.com, en.wikipedia.org)
 * through g2ml_destinationHostIsAllowed() — this mirrors the existing integration
 * suite, which already creates links to https://example.com/... throughout
 * (tests/integration/custom_alias_create_test.php and others), so this test
 * run needs the same DNS/network reachability those already assume.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #205
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 1) . '/../web/_functions/security.php';
require_once dirname(__DIR__, 1) . '/../web/Go2My.Link/_functions/shorturl_create.php';

/**
 * Run g2ml_validateLinkDestination() with the custom-domain test seam set to
 * a known list, so every test in this file is explicit about what "our own
 * domains" means for that call and never depends on a global left over from
 * a previous test.
 *
 * @param  string             $rawURL
 * @param  array<int, string> $customDomains
 * @return array{ok: bool, url: ?string, errorCode: string, error: string}
 */
function _g2mlLinkDestinationTestCheck(string $rawURL, array $customDomains = []): array
{
    $GLOBALS['g2ml_link_destination_custom_domains_override'] = $customDomains;

    return g2ml_validateLinkDestination($rawURL);
}

// ----------------------------------------------------------------------------
// Accepted destination.
// ----------------------------------------------------------------------------

// Test: g2ml_validateLinkDestination: an ordinary public https URL is accepted
test('g2ml_validateLinkDestination: an ordinary public https URL is accepted', function (): void
{
    $result = _g2mlLinkDestinationTestCheck('https://example.com/a');

    // A plain public destination must be accepted and its address returned unchanged.
    assert_true($result['ok'], 'A plain public destination must be accepted');
    assert_same('https://example.com/a', $result['url'], 'The sanitised URL is returned unchanged');
    assert_same('', $result['errorCode'], 'errorCode is empty on success');
});

// ----------------------------------------------------------------------------
// invalid_url.
// ----------------------------------------------------------------------------

// Test: g2ml_validateLinkDestination: javascript: scheme is invalid_url
test('g2ml_validateLinkDestination: javascript: scheme is invalid_url', function (): void
{
    $result = _g2mlLinkDestinationTestCheck('javascript:alert(1)');

    // A javascript: address must be refused as an invalid URL.
    assert_false($result['ok'], 'A javascript: URL must be refused');
    assert_same(null, $result['url'], 'No URL is returned on failure');
    assert_same('invalid_url', $result['errorCode'], 'errorCode identifies the sanitise-URL failure');
});

// ----------------------------------------------------------------------------
// own_domain — built-in domains, exact match and subdomain widening.
// ----------------------------------------------------------------------------

// Test: g2ml_validateLinkDestination: our own g2my.link is own_domain
test('g2ml_validateLinkDestination: our own g2my.link is own_domain', function (): void
{
    $result = _g2mlLinkDestinationTestCheck('https://g2my.link/x');

    // A link back to the short-link domain must be refused as an own-domain link.
    assert_false($result['ok'], 'A link back to g2my.link must be refused');
    assert_same('own_domain', $result['errorCode'], 'errorCode identifies the own-domain failure');
});

// Test: g2ml_validateLinkDestination: www.lnks.page is own_domain (www. is stripped before comparison)
test('g2ml_validateLinkDestination: www.lnks.page is own_domain (www. is stripped before comparison)', function (): void
{
    $result = _g2mlLinkDestinationTestCheck('https://www.lnks.page/');

    // Adding www. to the short-link domain must not get round the own-domain check.
    assert_false($result['ok'], 'The www. prefix must not bypass the own-domain check');
    assert_same('own_domain', $result['errorCode'], 'errorCode identifies the own-domain failure');
});

// Test: g2ml_validateLinkDestination: admin.go2my.link is own_domain (#205 subdomain widening)
test('g2ml_validateLinkDestination: admin.go2my.link is own_domain (#205 subdomain widening)', function (): void
{
    $result = _g2mlLinkDestinationTestCheck('https://admin.go2my.link/');

    // A subdomain of a built-in domain must be refused as an own-domain link.
    assert_false($result['ok'], 'A subdomain of a built-in domain must be refused');
    assert_same('own_domain', $result['errorCode'], 'errorCode identifies the own-domain failure');
});

// ----------------------------------------------------------------------------
// own_domain — a trailing dot on the host must not bypass the check (#205).
// "g2my.link." resolves to the same address as "g2my.link", but as a plain
// string comparison it equals neither 'g2my.link' nor '.g2my.link', so the
// trailing dot is stripped before the own-domain comparison runs.
// ----------------------------------------------------------------------------

// Test: g2ml_validateLinkDestination: g2my.link. (trailing dot) is own_domain
test('g2ml_validateLinkDestination: g2my.link. (trailing dot) is own_domain', function (): void
{
    $result = _g2mlLinkDestinationTestCheck('https://g2my.link./x');

    // A trailing dot after the host must not get round the own-domain check.
    assert_false($result['ok'], 'A trailing dot on the host must not bypass the own-domain check');
    assert_same('own_domain', $result['errorCode'], 'errorCode identifies the own-domain failure');
});

// Test: g2ml_validateLinkDestination: admin.go2my.link. (trailing dot) is own_domain
test('g2ml_validateLinkDestination: admin.go2my.link. (trailing dot) is own_domain', function (): void
{
    $result = _g2mlLinkDestinationTestCheck('https://admin.go2my.link./');

    // A trailing dot must not get round the subdomain check either.
    assert_false($result['ok'], 'A trailing dot must not bypass the subdomain-widening check either');
    assert_same('own_domain', $result['errorCode'], 'errorCode identifies the own-domain failure');
});

// ----------------------------------------------------------------------------
// own_domain — a registered custom short domain, via the test seam.
// ----------------------------------------------------------------------------

// Test: g2ml_validateLinkDestination: a custom short domain from the override is own_domain
test('g2ml_validateLinkDestination: a custom short domain from the override is own_domain', function (): void
{
    $result = _g2mlLinkDestinationTestCheck('https://short.example-org.test/x', ['short.example-org.test']);

    // A registered custom short domain must be refused just like a built-in one.
    assert_false($result['ok'], 'A registered custom short domain must be refused, exactly like a built-in one');
    assert_same('own_domain', $result['errorCode'], 'errorCode identifies the own-domain failure');
});

test('g2ml_validateLinkDestination: a SUBDOMAIN of a custom short domain is NOT own_domain', function (): void
{
    // Deliberate scope limit (see g2ml_validateLinkDestination()'s own doc
    // block): the subdomain widening applies only to the three built-in
    // domains. A custom short domain belongs to a customer, so only the
    // exact host they registered is ours to refuse — a subdomain of it must
    // reach check 3 (the SSRF guard) rather than being refused as our own.
    // en.wikipedia.org is used because it is a real, stable subdomain that
    // resolves to a public address, so a pass here proves the function did
    // NOT treat it as own_domain (own_domain would return 'url' => null
    // without ever reaching the SSRF guard).
    $result = _g2mlLinkDestinationTestCheck('https://en.wikipedia.org/x', ['wikipedia.org']);

    // A subdomain of a custom short domain is a different host, so it is accepted.
    assert_true($result['ok'], 'A subdomain of a CUSTOM short domain is a different host and is not refused as own_domain');
});

// ----------------------------------------------------------------------------
// blocked_destination — the anti-SSRF guard (#100).
// ----------------------------------------------------------------------------

// Test: g2ml_validateLinkDestination: loopback 127.0.0.1 is blocked_destination
test('g2ml_validateLinkDestination: loopback 127.0.0.1 is blocked_destination', function (): void
{
    $result = _g2mlLinkDestinationTestCheck('http://127.0.0.1/');

    // A loopback address must be refused by the server-side request guard.
    assert_false($result['ok'], 'A loopback destination must be refused');
    assert_same('blocked_destination', $result['errorCode'], 'errorCode identifies the SSRF-guard failure');
});

// Test: g2ml_validateLinkDestination: cloud-metadata 169.254.169.254 is blocked_destination
test('g2ml_validateLinkDestination: cloud-metadata 169.254.169.254 is blocked_destination', function (): void
{
    $result = _g2mlLinkDestinationTestCheck('http://169.254.169.254/latest');

    // The cloud metadata address must be refused by that guard.
    assert_false($result['ok'], 'The cloud-metadata endpoint must be refused');
    assert_same('blocked_destination', $result['errorCode'], 'errorCode identifies the SSRF-guard failure');
});

// Test: g2ml_validateLinkDestination: userinfo (user:pass@) is blocked_destination
test('g2ml_validateLinkDestination: userinfo (user:pass@) is blocked_destination', function (): void
{
    $result = _g2mlLinkDestinationTestCheck('http://user:pass@example.com/');

    // An address with a user name or password in it must be refused.
    assert_false($result['ok'], 'A URL carrying userinfo must be refused');
    assert_same('blocked_destination', $result['errorCode'], 'errorCode identifies the SSRF-guard failure');
});

// ----------------------------------------------------------------------------
// Non-English letters are converted BEFORE the own-domain and SSRF checks (#309).
// ----------------------------------------------------------------------------

test('g2ml_validateLinkDestination: a full-width spelling of an own domain is own_domain', function (): void
{
    // Before #309 the full-width letters were deleted and this became the
    // harmless-looking host "gmylink". Now it is read as g2my.link.
    $result = _g2mlLinkDestinationTestCheck('https://g２my．link/x');

    // A full-width spelling of the short-link domain must be refused as an own-domain link.
    assert_false($result['ok'], 'A full-width spelling of g2my.link must be refused');
    assert_same('own_domain', $result['errorCode'], 'errorCode identifies the own-domain failure');
});

// Test: g2ml_validateLinkDestination: full-width letters in a public host are converted and accepted
test('g2ml_validateLinkDestination: full-width letters in a public host are converted and accepted', function (): void
{
    $result = _g2mlLinkDestinationTestCheck('https://ｅｘａｍｐｌｅ．ｃｏｍ/');

    // A full-width spelling of a normal domain is the same host, so it is accepted and returned in plain letters.
    assert_true($result['ok'], 'A full-width spelling of example.com is the same host and is accepted');
    assert_same('https://example.com/', $result['url'], 'The ASCII form is returned');
});

// Test: g2ml_validateLinkDestination: an emoji host and a host with a space are invalid_url
test('g2ml_validateLinkDestination: an emoji host and a host with a space are invalid_url', function (): void
{
    $emoji = _g2mlLinkDestinationTestCheck('https://i❤.ws/');
    assert_false($emoji['ok'], 'An emoji host must be refused');
    assert_same('invalid_url', $emoji['errorCode'], 'Refused with the existing invalid-URL code');

    // A space in the host name must be refused as an invalid URL.
    $space = _g2mlLinkDestinationTestCheck('https://exa mple.com/');
    assert_false($space['ok'], 'A space in the host must be refused');
    assert_same('invalid_url', $space['errorCode'], 'Refused with the existing invalid-URL code');
});

// Test: g2ml_validateLinkDestination: non-English letters in the path are percent-encoded and kept
test('g2ml_validateLinkDestination: non-English letters in the path are percent-encoded and kept', function (): void
{
    $result = _g2mlLinkDestinationTestCheck('https://example.com/straße?q=café');

    // A destination with non-English letters in the path is accepted, and the letters are encoded, not removed.
    assert_true($result['ok'], 'A public destination with non-English letters in the path is accepted');
    assert_same('https://example.com/stra%C3%9Fe?q=caf%C3%A9', $result['url'], 'Letters are encoded, not deleted');
});

// ----------------------------------------------------------------------------
// The stricter link check (#308, F1): a number-looking host is invalid_url on
// every PHP version, and a normal dotted address still reaches the own-network check.
// ----------------------------------------------------------------------------

// Test: g2ml_validateLinkDestination: a number-looking host, an odd port and broken punycode are invalid_url
test('g2ml_validateLinkDestination: a number-looking host, an odd port and broken punycode are invalid_url', function (): void
{
    foreach (['http://1572395022/', 'http://0x7f.1/', 'https://example.123/', 'http://example.com:0x50/', 'http://xn--123.com/'] as $url)
    {
        $result = _g2mlLinkDestinationTestCheck($url);

        // Each of these addresses must be refused as an invalid URL.
        assert_false($result['ok'], 'Must be refused: ' . $url);
        assert_same('invalid_url', $result['errorCode'], 'Refused with the existing invalid-URL code: ' . $url);
    }
});

// Test: g2ml_validateLinkDestination: a normal dotted loopback address is still named blocked_destination
test('g2ml_validateLinkDestination: a normal dotted loopback address is still named blocked_destination', function (): void
{
    $result = _g2mlLinkDestinationTestCheck('http://127.0.0.1/');

    // A loopback address must still be refused, by the safety check.
    assert_false($result['ok'], 'Loopback must be refused');
    assert_same('blocked_destination', $result['errorCode'], 'The stricter check lets a normal dotted address through to the safety check');
});
