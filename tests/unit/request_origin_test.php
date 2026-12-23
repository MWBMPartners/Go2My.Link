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
 * 🧪 Unit tests — "did this request come from our own page?" (#369, D-159)
 * ============================================================================
 *
 * Tests g2ml_requestFromOurOwnPage() in web/_functions/security.php. The cookie
 * banner's answer from a visitor with no session is accepted only when this
 * says yes. A page on another site cannot forge the headers it reads.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #369
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/security.php';

// Sec-Fetch-Site is the browser's own statement and decides on its own.
test('own page: Sec-Fetch-Site same-origin is accepted, every other value refused', function (): void
{
    assert_true(g2ml_requestFromOurOwnPage(['HTTP_SEC_FETCH_SITE' => 'same-origin'], 'go2my.link'), 'same-origin');
    assert_false(g2ml_requestFromOurOwnPage(['HTTP_SEC_FETCH_SITE' => 'same-site'], 'go2my.link'), 'same-site is another subdomain, not this origin');
    assert_false(g2ml_requestFromOurOwnPage(['HTTP_SEC_FETCH_SITE' => 'cross-site'], 'go2my.link'), 'cross-site');
    assert_false(g2ml_requestFromOurOwnPage(['HTTP_SEC_FETCH_SITE' => 'none'], 'go2my.link'), 'none (typed address)');
    assert_false(g2ml_requestFromOurOwnPage(['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ORIGIN' => 'https://evil.example'], ''), 'no host to compare with');
});

// The Origin header must be exactly this site.
test('own page: the Origin header must match this site exactly', function (): void
{
    $secure = ['HTTPS' => 'on'];

    // Each case below is one Origin value.
    assert_true(g2ml_requestFromOurOwnPage($secure + ['HTTP_ORIGIN' => 'https://go2my.link'], 'go2my.link'), 'Same origin');
    assert_true(g2ml_requestFromOurOwnPage($secure + ['HTTP_ORIGIN' => 'https://GO2MY.link'], 'go2my.link'), 'Capitals do not matter');
    assert_false(g2ml_requestFromOurOwnPage($secure + ['HTTP_ORIGIN' => 'https://evil.example'], 'go2my.link'), 'Another host');
    assert_false(g2ml_requestFromOurOwnPage($secure + ['HTTP_ORIGIN' => 'http://go2my.link'], 'go2my.link'), 'Another scheme');
    assert_false(g2ml_requestFromOurOwnPage($secure + ['HTTP_ORIGIN' => 'https://go2my.link:8443'], 'go2my.link'), 'Another port');
    assert_false(g2ml_requestFromOurOwnPage($secure + ['HTTP_ORIGIN' => 'null'], 'go2my.link'), 'The word null');
    assert_false(g2ml_requestFromOurOwnPage($secure + ['HTTP_ORIGIN' => 'https://go2my.link.evil.example'], 'go2my.link'), 'A longer host that starts the same');
    assert_true(g2ml_requestFromOurOwnPage(['HTTP_ORIGIN' => 'http://localhost:8080'], 'localhost:8080'), 'A plain-HTTP local copy');
    assert_true(g2ml_requestFromOurOwnPage(['SERVER_PORT' => '443', 'HTTP_ORIGIN' => 'https://go2my.link'], 'go2my.link'), 'Secure port');
    assert_true(g2ml_requestFromOurOwnPage(['HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_ORIGIN' => 'https://go2my.link'], 'go2my.link'), 'Behind a proxy');
});

// The Referer is used only when no Origin was sent.
test('own page: the Referer must be a page on this host', function (): void
{
    assert_true(g2ml_requestFromOurOwnPage(['HTTP_REFERER' => 'https://go2my.link/pricing?x=1'], 'go2my.link'), 'A page on this host');
    assert_false(g2ml_requestFromOurOwnPage(['HTTP_REFERER' => 'https://evil.example/pricing'], 'go2my.link'), 'Another host');
    assert_false(g2ml_requestFromOurOwnPage(['HTTP_REFERER' => '/\\evil.com'], 'go2my.link'), 'A backslash trick');
    assert_false(g2ml_requestFromOurOwnPage(['HTTP_REFERER' => 'https:evil.com'], 'go2my.link'), 'No host');
    assert_false(g2ml_requestFromOurOwnPage(['HTTP_REFERER' => 'https://user@go2my.link/'], 'go2my.link'), 'A user name');
    assert_false(g2ml_requestFromOurOwnPage(['HTTP_REFERER' => 'ftp://go2my.link/'], 'go2my.link'), 'Not http or https');
    assert_false(g2ml_requestFromOurOwnPage(['HTTP_REFERER' => 'https://go2my.link:8443/'], 'go2my.link'), 'Another port');
});

// The Origin wins over the Referer, and nothing at all is refused.
test('own page: Origin beats Referer, and nothing sent is refused', function (): void
{
    assert_false(g2ml_requestFromOurOwnPage(['HTTPS' => 'on', 'HTTP_ORIGIN' => 'https://evil.example', 'HTTP_REFERER' => 'https://go2my.link/'], 'go2my.link'), 'A foreign Origin is not rescued by a Referer');
    assert_false(g2ml_requestFromOurOwnPage([], 'go2my.link'), 'Nothing sent');
});
