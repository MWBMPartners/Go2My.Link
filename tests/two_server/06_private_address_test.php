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
 * 🧪 Two-server tests — private and loopback addresses (L6, #383)
 * ============================================================================
 *
 * The form must not become a tool for probing computers inside the hosting
 * company's private network, so a server name that turns into a private,
 * loopback or link-local address is refused unless the owner ticks "the old
 * database is on this hosting's private network". The containers of these tests
 * sit on a private Docker network, so their real addresses are private: the
 * rule is tried against them for real (a real name look-up, no stand-in).
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (L6)
 * ============================================================================
 */

declare(strict_types=1);

// Find the old test server's host name and turn it into an address.
test('#383 L6 private addresses: the old server\'s real Docker name and address are refused without the tick and accepted with it', function () use (&$g2mlTs): void
{
    $server  = g2ml_ts_server('old');
    $name    = (string) $server['host'];
    $address = gethostbyname($name);

    // Check the name gives a real address and that the address is in a private range.
    assert_true(filter_var($address, FILTER_VALIDATE_IP) !== false, 'the name turns into an address: ' . $address);
    assert_false(filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false, 'the address is private, as expected on a Docker network: ' . $address);

    // Go through both the name and the address as the host to try.
    foreach ([$name, $address] as $host)
    {
        $refused = g2ml_ts_open(g2ml_ts_settings(['host' => $host, 'private_network' => false]), $g2mlTs['roPassword']);

        // Check the open attempt without the tick is refused with the public-address reason before any connection is tried.
        assert_false($refused['ok'], 'refused without the tick: ' . $host);
        assert_same('host_not_public', $refused['code']);
        assert_same(g2ml_oldSourceRuleSentence('host_not_public'), $refused['message']);
        assert_same(0, $refused['number'], 'refused before any connection was tried');
        assert_same(null, $refused['link']);

        // Check the address gate alone also refuses the host without the tick.
        $check = g2ml_oldSourceCheckAddress($host, false);
        assert_false($check['ok']);
        assert_same('host_not_public', $check['code']);

        // Check the address gate lets the host through with the tick and names the real address.
        $allowed = g2ml_oldSourceCheckAddress($host, true);
        assert_true($allowed['ok'], 'the address check passes with the tick: ' . $host);
        assert_true(in_array($address, $allowed['addresses'], true), 'and names the real address');
    }

    // With the tick, and an encrypted setting, it connects (the address is only the first gate).
    $open = g2ml_ts_open(g2ml_ts_settings(['host' => $name, 'private_network' => true]), $g2mlTs['roPassword']);
    assert_true($open['ok'], $open['message']);
    $open['link']->close();
});

// Check the new and plain test servers are private too, and the tick lifts only that rule.
test('#383 L6 private addresses: the new server and the plain server are private too, the other private ranges and loopback are refused, and the tick lifts the rule only', function () use (&$g2mlTs): void
{
    foreach (['new', 'plain'] as $which)
    {
        $server = g2ml_ts_server($which);

        // Skip a server that this test run does not have.
        if ($server === null)
        {
            continue;
        }

        // Check the address gate refuses the server without the tick and accepts it with the tick.
        $check = g2ml_oldSourceCheckAddress((string) $server['host'], false);
        assert_false($check['ok'], $which . ' server refused without the tick');
        assert_same('host_not_public', $check['code']);
        assert_true(g2ml_oldSourceCheckAddress((string) $server['host'], true)['ok'], $which . ' server accepted with the tick');
    }

    // Written-out addresses of every kind the plan names, with and without the tick.
    $refusedWithout = ['127.0.0.1', '127.1.2.3', '10.0.0.5', '172.16.0.9', '172.31.255.1', '192.168.1.1', '169.254.169.254', '100.64.0.1', '224.0.0.1', '0.0.0.0', '240.0.0.1'];

    // Try each written-out address without the tick.
    foreach ($refusedWithout as $host)
    {
        $without = g2ml_oldSourceCheckAddress($host, false);

        // Check it is refused with one of the three expected reasons.
        assert_false($without['ok'], 'refused without the tick: ' . $host);
        assert_true(in_array($without['code'], ['host_not_public', 'host_numeric_form', 'host_chars'], true), $host . ' ' . $without['code']);

        // Try the same address with the tick.
        $with = g2ml_oldSourceCheckAddress($host, true);

        // The tick lifts only the public-address rule; a name that is not allowed at all stays refused.
        if ($without['code'] === 'host_not_public')
        {
            assert_true($with['ok'], 'accepted with the tick: ' . $host);
        }
    }

    // "localhost" is refused whatever the tick says (it would use a local socket file).
    foreach ([false, true] as $tick)
    {
        $local = g2ml_oldSourceCheckAddress('localhost', $tick);
        assert_false($local['ok'], 'localhost refused (tick ' . var_export($tick, true) . ')');
        assert_same('host_localhost', $local['code']);
    }

    // A made-up name that does not exist is "not found", not "private".
    $none = g2ml_oldSourceCheckAddress('g2ml-ts-no-such-server.invalid', true);
    assert_false($none['ok']);
    assert_same('host_not_found', $none['code']);
});

// Check loopback is refused without the tick, then passes the address gate with it but finds nothing listening.
test('#383 L6 private addresses: loopback with the tick passes the address gate and then simply finds nothing listening (inside the test container)', function () use (&$g2mlTs): void
{
    $without = g2ml_ts_open(g2ml_ts_settings(['host' => '127.0.0.1', 'private_network' => false]), $g2mlTs['roPassword']);

    // Check the refusal without the tick is for a non-public host.
    assert_false($without['ok']);
    assert_same('host_not_public', $without['code']);

    // Try to open loopback with the tick.
    $with = g2ml_ts_open(g2ml_ts_settings(['host' => '127.0.0.1', 'private_network' => true]), $g2mlTs['roPassword']);

    // Check nothing answered, that it got as far as trying to connect, and that the error number is a connection one (2002 or 2003).
    assert_false($with['ok'], 'nothing listens on the test container\'s own loopback');
    assert_same('cannot_connect', $with['code'], 'it got as far as trying to connect');
    assert_true(in_array($with['number'], [2002, 2003], true), 'number ' . $with['number']);
});
