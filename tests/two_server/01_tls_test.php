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
 * 🧪 Two-server tests — real encryption on the way (L6, #383)
 * ============================================================================
 *
 * The old server has a SELF-SIGNED certificate. This checks the three
 * encryption settings of web/_functions/setup/old_source.php against it:
 *
 *   verify    refuses the self-signed certificate unless the file of the
 *             certificate is given as "ca_file"; with it, connects encrypted;
 *   noverify  connects encrypted without checking the certificate;
 *   none      connects with no encryption at all, and only when the private
 *             network tick is on.
 *
 * It also checks that the library's own answer "was it really encrypted?"
 * (the 'encrypted' value) is true when the old server says the session is
 * encrypted and false when it says it is not, and that a server which offers
 * no encryption is refused for verify and noverify.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (L6)
 * ============================================================================
 */

declare(strict_types=1);

test('#383 L6 TLS: the warning check itself works (a warning that nothing catches is reported, one that is caught is not)', function (): void
{
    // Nothing raised: nothing reported.
    g2ml_ts_capture(function (): void
    {
    });
    assert_same([], g2ml_ts_leaked_warnings());

    // A warning raised with nothing catching it: reported, from the recorded list and from what was printed.
    g2ml_ts_capture(function (): void
    {
        trigger_error('Peer certificate invented warning', E_USER_WARNING);
    });
    $leaked = g2ml_ts_leaked_warnings();
    assert_true(count($leaked) >= 1, 'a loose warning is reported');
    assert_true(str_contains(implode(' ', $leaked), 'Peer certificate'), implode(' | ', $leaked));

    // A warning the work catches itself (as the library does around a connect): not reported.
    g2ml_ts_capture(function (): void
    {
        set_error_handler(static function (): bool
        {
            return true;
        }, E_USER_WARNING);
        trigger_error('Peer certificate invented warning', E_USER_WARNING);
        restore_error_handler();
    });
    assert_same([], g2ml_ts_leaked_warnings());
});

// Without a certificate file the self-signed certificate is refused.
test('#383 L6 TLS verify: the self-signed certificate is refused when no certificate file is given', function () use (&$g2mlTs): void
{
    $settings = g2ml_ts_settings(['ca_file' => '']);
    $answer   = g2ml_ts_open($settings, $g2mlTs['roPassword']);

    // It is refused with a plain sentence that names the certificate, hands over no connection and holds no password.
    assert_same([], g2ml_ts_leaked_warnings(), 'no PHP warning text reaches the output');
    assert_false($answer['ok'], 'refused');
    assert_same(null, $answer['link'], 'no connection is handed over');
    assert_same('certificate_untrusted', $answer['code']);
    assert_same(g2ml_oldSourceRuleSentence('certificate_untrusted') . ' (error ' . $answer['number'] . ')', $answer['message']);
    assert_contains('certificate', $answer['message']);
    assert_same(2002, $answer['number'], 'the driver\'s "cannot connect using SSL"');
    assert_false(str_contains(json_encode($answer['message']), $g2mlTs['roPassword']), 'no password in the sentence');
});

// A trusted certificate is accepted, and one that is not trusted is refused.
test('#383 L6 TLS verify: a certificate that is trusted (the file given as authority) is accepted, and one that is not trusted is refused with no warning text printed', function () use (&$g2mlTs): void
{
    $ok = g2ml_ts_open(g2ml_ts_settings(), $g2mlTs['roPassword']);
    assert_true($ok['ok'], $ok['message']);
    $ok['link']->close();

    // Another certificate file given as the authority: the old server's is not trusted by it.
    $other = sys_get_temp_dir() . '/g2ml_ts_other_ca_' . bin2hex(random_bytes(4)) . '.pem';
    $g2mlTs['files'][] = $other;
    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    $csr = openssl_csr_new(['commonName' => 'invented-other-ca'], $key);
    $crt = openssl_csr_sign($csr, null, $key, 2);
    openssl_x509_export_to_file($crt, $other);

    // Use another certificate file as the authority; the old server's certificate is not trusted by it.
    $wrong = g2ml_ts_open(g2ml_ts_settings(['ca_file' => $other]), $g2mlTs['roPassword']);
    assert_same([], g2ml_ts_leaked_warnings(), 'no PHP warning text reaches the output');
    assert_false($wrong['ok']);
    assert_same('certificate_untrusted', $wrong['code']);
});

// With the certificate file as the authority it connects encrypted.
test('#383 L6 TLS verify: with the certificate file given as the authority, it connects encrypted', function () use (&$g2mlTs): void
{
    $answer = g2ml_ts_open(g2ml_ts_settings(), $g2mlTs['roPassword']);

    // The connection works, is encrypted, and the server itself reports a cipher.
    assert_true($answer['ok'], $answer['message']);
    assert_true($answer['encrypted'], 'the library says the session is encrypted');
    assert_true($answer['link'] instanceof mysqli);
    $cipher = g2ml_ts_guarded($answer['link'], "SHOW SESSION STATUS LIKE 'Ssl_cipher'");
    assert_true($cipher['ok'], $cipher['message']);
    $values = array_values($cipher['rows'][0]);
    assert_true((string) $values[1] !== '', 'the old server itself reports a cipher: ' . (string) $values[1]);
    assert_true($answer['server_version'] !== '', 'the old server\'s version is given');
    $answer['link']->close();
});

// A name that is not in the certificate is refused even with the right authority.
test('#383 L6 TLS verify: a name that is not in the certificate is refused even with the right authority', function () use (&$g2mlTs): void
{
    $server  = g2ml_ts_server('old');
    $address = gethostbyname((string) $server['host']);

    // The server's container name must turn into a number address.
    assert_true(filter_var($address, FILTER_VALIDATE_IP) !== false, 'the old server\'s container name turns into an address: ' . $address);

    // Connect by the number address instead of by name.
    $answer = g2ml_ts_open(g2ml_ts_settings(['host' => $address]), $g2mlTs['roPassword']);

    // The certificate names the server and not its number, so it is refused.
    assert_same([], g2ml_ts_leaked_warnings(), 'no PHP warning text reaches the output');
    assert_false($answer['ok'], 'the certificate names the old server, not its number, so the check refuses it');
    assert_same(2002, $answer['number']);
    assert_same('certificate_untrusted', $answer['code']);

    // The same address still works when the certificate is not checked.
    $open = g2ml_ts_open(g2ml_ts_settings(['host' => $address, 'encryption' => G2ML_OLD_SOURCE_ENCRYPTION_NOVERIFY]), $g2mlTs['roPassword']);
    assert_true($open['ok'], $open['message']);
    assert_true($open['encrypted']);
    $open['link']->close();
});

// Without checking the certificate it connects encrypted, and no certificate file is needed.
test('#383 L6 TLS noverify: connects encrypted, without checking the certificate (no certificate file needed)', function () use (&$g2mlTs): void
{
    $answer = g2ml_ts_open(g2ml_ts_settings(['encryption' => G2ML_OLD_SOURCE_ENCRYPTION_NOVERIFY, 'ca_file' => '']), $g2mlTs['roPassword']);

    // It connects and the session is encrypted.
    assert_true($answer['ok'], $answer['message']);
    assert_true($answer['encrypted']);

    // The server itself must report a cipher.
    $cipher = g2ml_ts_guarded($answer['link'], "SHOW SESSION STATUS LIKE 'Ssl_cipher'");
    $values = array_values($cipher['rows'][0]);
    assert_true((string) $values[1] !== '', 'the old server itself reports a cipher');
    $answer['link']->close();
});

// Without the private-network tick an unencrypted connection is refused and nothing is sent.
test('#383 L6 TLS none: refused without the private-network tick, and nothing is sent', function () use (&$g2mlTs): void
{
    $root   = g2ml_ts_root('old');
    $before = (int) g2ml_ts_connections($root);

    // Ask for no encryption without the tick.
    $answer = g2ml_ts_open(g2ml_ts_settings(['encryption' => G2ML_OLD_SOURCE_ENCRYPTION_NONE, 'private_network' => false]), $g2mlTs['roPassword']);

    // The library refuses before any connection is made.
    assert_false($answer['ok']);
    assert_same('encryption_none_not_allowed', $answer['code']);
    assert_same(null, $answer['link']);
    assert_same(0, $answer['number'], 'refused by the library before any connection');

    // The old server must have seen no new connection.
    $after = (int) g2ml_ts_connections($root);
    assert_same($before, $after, 'the old server saw no new connection');
});

test('#383 L6 TLS none: with the private-network tick it connects with no encryption, and the library says so', function () use (&$g2mlTs): void
{
    // The first sign-in of a user on MySQL 8.4 (the standard sign-in method keeps
    // a short-term memory of passwords) needs either encryption or a public key
    // exchange. The earlier tests have already signed this user in over
    // encryption, so the unencrypted sign-in below uses that memory.
    $answer = g2ml_ts_open(g2ml_ts_settings(['encryption' => G2ML_OLD_SOURCE_ENCRYPTION_NONE, 'ca_file' => '']), $g2mlTs['roPassword']);

    // It connects, and the library says the session is not encrypted.
    assert_true($answer['ok'], $answer['message'] . ' (error ' . $answer['number'] . ')');
    assert_false($answer['encrypted'], 'the library says the session is NOT encrypted');

    // The old server itself must report no cipher.
    $cipher = g2ml_ts_guarded($answer['link'], "SHOW SESSION STATUS LIKE 'Ssl_cipher'");
    $values = array_values($cipher['rows'][0]);
    assert_same('', (string) $values[1], 'the old server itself reports no cipher');
    $answer['link']->close();
});

// A server that offers no encryption is refused for verify and noverify, and reached with none.
test('#383 L6 TLS: a server that offers no encryption is refused for verify and noverify, and reached with none', function () use (&$g2mlTs): void
{
    $plain = g2ml_ts_server('plain');

    // Fail if the plain server is missing.
    if ($plain === null || g2ml_ts_root('plain') === null)
    {
        throw new RuntimeException('The plain server is missing');
    }

    // Make a database and a user on the plain server that can only read it.
    $root = g2ml_ts_root('plain');
    g2ml_ts_create_database('plain', 'g2ml_ts_plain_' . $g2mlTs['suffix']);
    g2ml_ts_exec($root, "DROP USER IF EXISTS 'g2ml_ts_plain'@'%'");
    g2ml_ts_exec($root, "CREATE USER 'g2ml_ts_plain'@'%' IDENTIFIED BY 'Invented-Plain-Pass-3'");
    $g2mlTs['plainUsers'][] = 'g2ml_ts_plain';
    g2ml_ts_exec($root, 'GRANT SELECT ON `g2ml_ts_plain_' . $g2mlTs['suffix'] . "`.* TO 'g2ml_ts_plain'@'%'");

    // The connection settings for the plain server.
    $base = [
        'host'            => $plain['host'],
        'port'            => $plain['port'],
        'database'        => 'g2ml_ts_plain_' . $g2mlTs['suffix'],
        'user'            => 'g2ml_ts_plain',
        'private_network' => true,
        'ca_file'         => '',
    ];

    // With verify and with noverify the plain server is refused, with no warning text and no password in the message.
    foreach ([G2ML_OLD_SOURCE_ENCRYPTION_VERIFY, G2ML_OLD_SOURCE_ENCRYPTION_NOVERIFY] as $choice)
    {
        $settings               = $base;
        $settings['encryption'] = $choice;
        $answer                 = g2ml_ts_open($settings, 'Invented-Plain-Pass-3');

        assert_same([], g2ml_ts_leaked_warnings(), $choice . ': no PHP warning text reaches the output');
        assert_false($answer['ok'], $choice . ' refuses a server with no encryption');
        assert_same(null, $answer['link']);
        // REAL behaviour, measured on PHP 8.4, 8.5 and 8.6 against MariaDB 11.4 with encryption off: the
        // driver gives only error 2006 with the text "MySQL server has gone away" (no word about
        // SSL, certificates or encryption, and no PHP warning), so the library cannot tell it from a
        // dropped connection by the text. It answers 'cannot_connect' with the 2006 sentence. If the
        // library learns to say 'no_encryption' here (for example from error 2006 while encryption
        // was asked for), this is the line to change.
        assert_same('cannot_connect', $answer['code'], $choice);
        assert_same(2006, $answer['number'], $choice);
        assert_contains('(error 2006)', $answer['message'], $choice);
        assert_false(str_contains(json_encode($answer['message']), 'Invented-Plain-Pass-3'));
    }

    // Ask for no encryption.
    $settings               = $base;
    $settings['encryption'] = G2ML_OLD_SOURCE_ENCRYPTION_NONE;
    $answer                 = g2ml_ts_open($settings, 'Invented-Plain-Pass-3');

    // It connects, and the library says the session is not encrypted.
    assert_true($answer['ok'], $answer['message']);
    assert_false($answer['encrypted'], 'no encryption, and the library says so');
    $answer['link']->close();
});

// Even a user's very first sign-in works with no encryption.
test('#383 L6 TLS none: even a user\'s very first sign-in works with no encryption (MySQL 8.4\'s standard sign-in method asks for the server\'s public key)', function () use (&$g2mlTs): void
{
    $root = g2ml_ts_root('old');

    // Make a user that nothing has signed in before.
    g2ml_ts_exec($root, "DROP USER IF EXISTS 'g2ml_ts_cold'@'%'");
    g2ml_ts_exec($root, "CREATE USER 'g2ml_ts_cold'@'%' IDENTIFIED BY 'Invented-Cold-Pass-4'");
    $g2mlTs['users'][] = 'g2ml_ts_cold';
    g2ml_ts_exec($root, 'GRANT SELECT ON `' . $g2mlTs['oldDb'] . "`.* TO 'g2ml_ts_cold'@'%'");

    // Nothing has signed this user in before, so the server holds no short-term memory of its password.
    $none = g2ml_ts_open(g2ml_ts_settings(['user' => 'g2ml_ts_cold', 'encryption' => G2ML_OLD_SOURCE_ENCRYPTION_NONE, 'ca_file' => '']), 'Invented-Cold-Pass-4');

    // The first sign-in works and is not encrypted.
    assert_true($none['ok'], 'first sign-in with no encryption: ' . $none['message']);
    assert_false($none['encrypted']);
    $none['link']->close();
});
