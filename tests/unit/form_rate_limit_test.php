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
 * 🧪 Unit tests — form rate-limit whitelist and IP hashing (#212)
 * ============================================================================
 *
 * Covers the DB-FREE parts of web/_functions/form_rate_limit.php:
 *
 *   - g2ml_formRateLimitKeyIsValid() — the exact whitelist of form keys.
 *   - g2ml_formRateLimitTake() called with an UNRECOGNISED form key —
 *     this returns before ever touching the database, so it is safe to
 *     exercise here without a test database (a database-backed count for a
 *     RECOGNISED key is covered by tests/integration/form_rate_limit_test.
 *     php instead, where a real tblFormAttempts table exists to count
 *     against).
 *   - g2ml_formRateLimitIpHash() — a 64-character lower-case hex digest that
 *     differs between two different REMOTE_ADDR values.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.2.0 — Phase 8 (#212)
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 1) . '/../web/_functions/security.php';
require_once dirname(__DIR__, 1) . '/../web/_functions/form_rate_limit.php';

// ----------------------------------------------------------------------------
// g2ml_formRateLimitKeyIsValid()
// ----------------------------------------------------------------------------

// Every form key the limiter knows is accepted.
test('g2ml_formRateLimitKeyIsValid: accepts the known keys', function (): void
{
    assert_true(g2ml_formRateLimitKeyIsValid('org_choice'), 'org_choice (#247) is a recognised form key');
    assert_true(g2ml_formRateLimitKeyIsValid('register'), 'register is a recognised form key');
    assert_true(g2ml_formRateLimitKeyIsValid('contact'), 'contact is a recognised form key');
    assert_true(g2ml_formRateLimitKeyIsValid('password_reset'), 'password_reset is a recognised form key');
    assert_true(g2ml_formRateLimitKeyIsValid('login_failure'), 'login_failure is a recognised key (#332)');
    assert_true(g2ml_formRateLimitKeyIsValid('anonymous_link'), 'anonymous_link is a recognised key (#332)');
    assert_true(g2ml_formRateLimitKeyIsValid('login_known'), 'login_known is a recognised key (#455)'); // Known connection, short count.
    assert_true(g2ml_formRateLimitKeyIsValid('login_known_day'), 'login_known_day is a recognised key (#455)'); // Known connections, daily count.
    assert_true(g2ml_formRateLimitKeyIsValid('login_account'), 'login_account is a recognised key (#455)'); // Strangers, daily count.
});

// The value counted against an account is keyed, and a new password starts fresh counts (#455).
test('g2ml_signInCountHash: one value per account and password, never the number itself', function (): void
{
    $hash = g2ml_signInCountHash(7, 'stored-hash-a'); // One account and password.
    assert_same(64, strlen($hash)); // A SHA-256 digest.
    assert_same($hash, g2ml_signInCountHash(7, 'stored-hash-a')); // The same again.
    assert_false($hash === g2ml_signInCountHash(8, 'stored-hash-a')); // Another account.
    assert_false($hash === g2ml_signInCountHash(7, 'stored-hash-b')); // A new password.
    assert_false($hash === g2ml_signInCountHash(7, 'stored-hash-a', '198.51.100.7')); // One connection's own count.
});

// The day's limits come from the two sign-in settings (#455).
test('g2ml_signInDailyLimits: never more in a day than the old lock let through', function (): void
{
    assert_same(['stranger' => 77, 'known' => 19], g2ml_signInDailyLimits(900, 1)); // The default: 96 together.
    assert_same(['stranger' => 77, 'known' => 19], g2ml_signInDailyLimits(60, 1)); // A short lock does not raise it.
    assert_same(['stranger' => 77, 'known' => 19], g2ml_signInDailyLimits(0, 1)); // Nor does none.
    assert_same(['stranger' => 20, 'known' => 4], g2ml_signInDailyLimits(3600, 1)); // An hour: 24.
    assert_same(['stranger' => 1, 'known' => 1], g2ml_signInDailyLimits(43200, 1)); // Half a day: 2.
    assert_same(null, g2ml_signInDailyLimits(43201, 1)); // Under 2 a day cannot be split, so no counts are used.
    assert_same(null, g2ml_signInDailyLimits(172800, 1)); // Two days.
});

// A share smaller than the lock's own tries would refuse new connections sooner than the old lock did (#455).
test('g2ml_signInDailyLimits: no counts when the strangers would get fewer than the lock allows in a row', function (): void
{
    assert_same(['stranger' => 5, 'known' => 1], g2ml_signInDailyLimits(14400, 5)); // Four hours: just enough.
    assert_same(null, g2ml_signInDailyLimits(17280, 5)); // 5 a day: 4 for strangers, too few.
    assert_same(null, g2ml_signInDailyLimits(43200, 5)); // Twelve hours.
    assert_same(['stranger' => 77, 'known' => 19], g2ml_signInDailyLimits(900, 77)); // Exactly the share.
    assert_same(null, g2ml_signInDailyLimits(900, 78)); // One more than the share.

    foreach ([1, 900, 3600, 14400, 21600, 43200, 86400] as $seconds) // Each lock length.
    {
        $limits = g2ml_signInDailyLimits($seconds, 5); // At five tries.

        if ($limits !== null) // Counts are used.
        {
            assert_true($limits['stranger'] >= 5); // Never sooner than the old lock.
            assert_true($limits['stranger'] + $limits['known'] <= max(1, intdiv(86400, $seconds))); // Never more than before.
        }
    }
});

// Anything that is not an exact known key is refused, including near-misses.
test('g2ml_formRateLimitKeyIsValid: refuses anything else, including a near-miss', function (): void
{
    assert_false(g2ml_formRateLimitKeyIsValid('login'), 'login is not one of the recognised keys');
    assert_false(g2ml_formRateLimitKeyIsValid('Register'), 'Matching is exact, not case-insensitive');
    assert_false(g2ml_formRateLimitKeyIsValid(''), 'An empty string is not a valid form key');
    assert_false(g2ml_formRateLimitKeyIsValid('register '), 'Trailing whitespace makes it a different string, not a valid key');
});

// ----------------------------------------------------------------------------
// g2ml_formRateLimitTake() — the unrecognised-key path (no DB touched)
// ----------------------------------------------------------------------------

test('g2ml_formRateLimitTake: an unrecognised form key is refused, not counted', function (): void
{
    // This checks only the outcome (refused). The whitelist itself is
    // covered by the g2ml_formRateLimitKeyIsValid() tests above.
    assert_same('unavailable', g2ml_formRateLimitTake('not_a_real_form', 10), 'An unrecognised formKey is refused rather than silently allowed or counted against the wrong bucket');
});

// ----------------------------------------------------------------------------
// g2ml_formRateLimitIpHash()
// ----------------------------------------------------------------------------

// The visitor hash is a 64-character lower-case hex digest.
test('g2ml_formRateLimitIpHash: returns a 64-character lower-case hex digest', function (): void
{
    $_SERVER['REMOTE_ADDR'] = '203.0.113.10';

    // Hash the visitor address set above.
    $hash = g2ml_formRateLimitIpHash();

    // Check the length and the allowed characters.
    assert_same(64, strlen($hash), 'A SHA-256 HMAC digest in hex is always 64 characters');
    assert_same(1, preg_match('/^[0-9a-f]{64}$/', $hash), 'The digest is lower-case hexadecimal only');
});

// Different visitor addresses give different hashes.
test('g2ml_formRateLimitIpHash: two different visitor addresses hash to two different values', function (): void
{
    $_SERVER['REMOTE_ADDR'] = '203.0.113.10';
    $firstHash = g2ml_formRateLimitIpHash();

    // Change the address and hash again.
    $_SERVER['REMOTE_ADDR'] = '203.0.113.20';
    $secondHash = g2ml_formRateLimitIpHash();

    // The two hashes must differ, so two visitors do not share one counter.
    assert_not_same($firstHash, $secondHash, 'Different IP addresses must not collide onto the same rate-limit bucket');
});

// The same address gives the same hash twice.
test('g2ml_formRateLimitIpHash: the SAME visitor address hashes to the SAME value twice', function (): void
{
    $_SERVER['REMOTE_ADDR'] = '203.0.113.30';
    $firstCall  = g2ml_formRateLimitIpHash();
    $secondCall = g2ml_formRateLimitIpHash();

    // Both hashes must match, or attempts could never be counted.
    assert_same($firstCall, $secondCall, 'The same address must hash the same way on a repeat visit, or counting attempts would never work');
});

// Addresses in the same IPv6 block count as one visitor.
test('g2ml_formRateLimitNormaliseIp: one IPv6 block counts as one visitor', function (): void
{
    assert_same(
        g2ml_formRateLimitNormaliseIp('2001:db8:1:2::1'),
        g2ml_formRateLimitNormaliseIp('2001:db8:1:2:aaaa:bbbb:cccc:dddd'),
        'Addresses sharing the first 64 bits must group together'
    );
    assert_true(
        g2ml_formRateLimitNormaliseIp('2001:db8:1:2::1') !== g2ml_formRateLimitNormaliseIp('2001:db8:1:3::1'),
        'A different block must stay separate'
    );
    assert_same('192.0.2.7', g2ml_formRateLimitNormaliseIp('::ffff:192.0.2.7'), 'IPv4 written as IPv6 becomes IPv4');
    assert_same('192.0.2.7', g2ml_formRateLimitNormaliseIp('192.0.2.7'), 'Plain IPv4 is unchanged');
    assert_same('unknown', g2ml_formRateLimitNormaliseIp('unknown'), 'A non-address is unchanged');
});
