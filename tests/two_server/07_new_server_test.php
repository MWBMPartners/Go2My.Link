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
 * 🧪 Two-server tests — the checked, encrypted connection to the NEW server (L8, #383)
 * ============================================================================
 *
 * g2ml_oldSourceOpenEncrypted() (web/_functions/setup/old_source.php) is what
 * the command-line route uses to reach the NEW server with a checked
 * certificate. Against the real NEW server (which has the same self-signed
 * certificate as the old one):
 *   - with the right certificate file it connects and says it is encrypted;
 *   - with no certificate file (a self-signed certificate) it refuses;
 *   - with another certificate file it refuses;
 *   - a server with no encryption at all (the plain one) is refused;
 *   - the session it gives is NOT read-only: a write works.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (L8)
 * ============================================================================
 */

declare(strict_types=1);

/**
 * Make a database user on the NEW server that can sign in with a password and
 * may do anything (the new server's root has no password, and the library
 * wants one). Dropped when the run ends.
 *
 * @return void
 */
function g2ml_ts_make_new_user(): void
{
    global $g2mlTs;

    // If the user was already made earlier in this run, there is nothing to do.
    if (isset($g2mlTs['newUserReady']))
    {
        return;
    }

    // Connect to the new server as its root user.
    $root = g2ml_ts_root('new');

    // Make the user afresh, give it every right, and note it for removal and for later tests.
    g2ml_ts_exec($root, "DROP USER IF EXISTS 'g2ml_ts_newuser'@'%'");
    g2ml_ts_exec($root, "CREATE USER 'g2ml_ts_newuser'@'%' IDENTIFIED BY 'Invented-New-Server-Pass-5'");
    g2ml_ts_exec($root, "GRANT ALL PRIVILEGES ON *.* TO 'g2ml_ts_newuser'@'%'");
    $g2mlTs['newUsers'][]     = 'g2ml_ts_newuser';
    $g2mlTs['newUserReady']   = true;
    $g2mlTs['newUserPass']    = 'Invented-New-Server-Pass-5';
}

/**
 * A certificate file that is NOT the one of the test servers.
 *
 * @return string
 */
function g2ml_ts_other_certificate(): string
{
    global $g2mlTs;

    // If the other certificate was already made earlier in this run, reuse it.
    if (isset($g2mlTs['otherCa']))
    {
        return (string) $g2mlTs['otherCa'];
    }

    // Make a new, throw-away certificate file in the temporary folder and note it for removal.
    $path = sys_get_temp_dir() . '/g2ml_ts_other_ca_' . bin2hex(random_bytes(4)) . '.pem';
    $g2mlTs['files'][] = $path;
    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    $csr = openssl_csr_new(['commonName' => 'invented-other-ca'], $key);
    $crt = openssl_csr_sign($csr, null, $key, 2);
    openssl_x509_export_to_file($crt, $path);
    $g2mlTs['otherCa'] = $path;

    return $path;
}

// The right certificate file must give a working, encrypted, writable connection.
test('#383 L8 new server: with the right certificate file the checked connection works, says it is encrypted, and is NOT read-only', function () use (&$g2mlTs): void
{
    g2ml_ts_make_new_user();
    $server = g2ml_ts_server('new');

    // Open an encrypted connection with the right certificate file, catching any warning PHP raises.
    $opened = g2ml_ts_capture(function () use ($server, $g2mlTs): array
    {
        return g2ml_oldSourceOpenEncrypted((string) $server['host'], (int) $server['port'], 'g2ml_ts_newuser', (string) $g2mlTs['newUserPass'], '', $g2mlTs['caFile']);
    });

    // The connection must have worked, have a link and a server version, and report that it is encrypted.
    assert_same([], g2ml_ts_leaked_warnings());
    assert_true($opened['ok'], $opened['message']);
    assert_true($opened['encrypted'], 'reports encrypted');
    assert_true($opened['link'] instanceof mysqli);
    assert_true($opened['server_version'] !== '');

    // The server itself must report a cipher for the session.
    $cipher = g2ml_ts_rows($opened['link'], "SHOW SESSION STATUS LIKE 'Ssl_cipher'");
    assert_true((string) $cipher[0]['Value'] !== '', 'the server itself reports a cipher');

    // Not read-only: a write works.
    assert_same('0', g2ml_ts_value($opened['link'], 'SELECT @@session.transaction_read_only'));
    $name = 'g2ml_ts_enc_' . $g2mlTs['suffix'];
    g2ml_ts_create_database('new', $name);
    g2ml_ts_exec($opened['link'], 'CREATE TABLE `' . $name . '`.`t` (`id` int NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB');
    g2ml_ts_exec($opened['link'], 'INSERT INTO `' . $name . '`.`t` (`id`) VALUES (1)');
    assert_same('1', g2ml_ts_value(g2ml_ts_root('new'), 'SELECT COUNT(*) FROM `' . $name . '`.`t`'), 'the write is there');

    // A database can be selected too.
    // A database name can be given when connecting, and then it is the selected one.
    $withDb = g2ml_oldSourceOpenEncrypted((string) $server['host'], (int) $server['port'], 'g2ml_ts_newuser', (string) $g2mlTs['newUserPass'], $name, $g2mlTs['caFile']);
    assert_true($withDb['ok'], $withDb['message']);
    assert_same($name, g2ml_ts_value($withDb['link'], 'SELECT DATABASE()'));
    $withDb['link']->close();
    $opened['link']->close();
});

// A missing file or a different certificate file must be refused without leaking the password.
test('#383 L8 new server: no certificate file (a self-signed certificate) and another certificate file are both refused, with no password in the answer', function () use (&$g2mlTs): void
{
    // Make sure the user exists and look up the new server's details.
    g2ml_ts_make_new_user();
    $server = g2ml_ts_server('new');

    // Try each bad certificate choice in turn: no file, then a different certificate file.
    foreach (['' => 'no file', g2ml_ts_other_certificate() => 'another file'] as $file => $label)
    {
        $answer = g2ml_ts_capture(function () use ($server, $g2mlTs, $file): array
        {
            return g2ml_oldSourceOpenEncrypted((string) $server['host'], (int) $server['port'], 'g2ml_ts_newuser', (string) $g2mlTs['newUserPass'], '', (string) $file);
        });

        // Each refusal must be clean: no leaked warnings, no link, the code for an untrusted certificate, and no password in the answer.
        assert_same([], g2ml_ts_leaked_warnings(), $label);
        assert_false($answer['ok'], $label . ' is refused');
        assert_same(null, $answer['link']);
        assert_same('certificate_untrusted', $answer['code'], $label);
        assert_false(str_contains(json_encode($answer), (string) $g2mlTs['newUserPass']), 'no password in the answer');
    }

    // A wrong password with the right file: the usual 1045.
    $wrong = g2ml_oldSourceOpenEncrypted((string) $server['host'], (int) $server['port'], 'g2ml_ts_newuser', 'Wrong-Invented-Pass-1', '', $g2mlTs['caFile']);
    assert_false($wrong['ok']);
    assert_same(1045, $wrong['number']);

    // A file that is not there.
    $missing = g2ml_oldSourceOpenEncrypted((string) $server['host'], (int) $server['port'], 'g2ml_ts_newuser', (string) $g2mlTs['newUserPass'], '', '/certs/no-such-file.pem');
    assert_false($missing['ok']);
    assert_same('ca_file_unreadable', $missing['code']);
});

// A server with no encryption at all must be refused.
test('#383 L8 new server: a server with no encryption at all is refused', function () use (&$g2mlTs): void
{
    // Look up the plain server; stop if it is not part of this run.
    $plain = g2ml_ts_server('plain');

    // Stop the test with a clear message when the plain server is not there.
    if ($plain === null)
    {
        throw new RuntimeException('The plain server is missing');
    }

    // Try an encrypted connection to the plain server, catching any warning.
    $answer = g2ml_ts_capture(function () use ($plain, $g2mlTs): array
    {
        return g2ml_oldSourceOpenEncrypted((string) $plain['host'], (int) $plain['port'], 'root', (string) $plain['password'], '', $g2mlTs['caFile']);
    });

    // The attempt must be refused, with no link, the code for being unable to connect, the driver's usual number and no password in the answer.
    assert_same([], g2ml_ts_leaked_warnings());
    assert_false($answer['ok'], 'refused');
    assert_same(null, $answer['link']);
    assert_same('cannot_connect', $answer['code']);
    assert_same(2006, $answer['number'], 'the same driver answer as for the old-server route ("server has gone away")');
    assert_false(str_contains(json_encode($answer), (string) $plain['password']));
});
