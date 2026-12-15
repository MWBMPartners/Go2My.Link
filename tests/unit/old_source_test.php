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
 * Unit tests — reaching the old MWlink database from the wizard (L3, D-131)
 * ============================================================================
 *
 * No database server is needed. These check, on their own:
 *   - the server name, address, port, database and user name rules, including
 *     every refused address range (IPv6, and IPv4 written inside IPv6);
 *   - the read-only guard: only SELECT, SHOW and SET SESSION get through, and
 *     statements hidden behind comments, quotes or a second statement do not;
 *   - the plain error sentences, which never carry the server's own text;
 *   - the counting of connection tries;
 *   - the split-key secret store: round trip, wrong key, tampered text, wipe
 *     and the 60 minute limit;
 *   - that every parameter holding a password is marked #[\SensitiveParameter],
 *     and that an error thrown inside such a function does not show it;
 *   - that a connection to a closed port fails with a plain sentence that has
 *     no password in it.
 * Everything that needs a real old server (encryption, the read-only
 * transaction, the real error numbers) waits for the two-server Docker tests
 * of work item L6.
 *
 * All names, addresses and passwords here are invented.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #383 (L3)
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/setup/old_source.php';

/** A made-up password used to prove it never shows up anywhere. */
const G2ML_OLD_SOURCE_TEST_PASSWORD = 'Zq7-invented-pass-for-tests-8xv';

/**
 * A made-up good form.
 *
 * @param  array<string, mixed> $changes  Values to change.
 * @return array<string, mixed>
 */
function g2mlOldSourceTest_settings(array $changes = []): array
{
    $settings = [
        'host'            => 'db.example.com',
        'port'            => '3306',
        'database'        => 'old_example_db',
        'user'            => 'reader_user',
        'encryption'      => 'verify',
        'private_network' => false,
    ];

    // Copy each change over the matching setting.
    foreach ($changes as $name => $value)
    {
        $settings[$name] = $value;
    }

    return $settings;
}

// ----------------------------------------------------------------------------
// Server names
// ----------------------------------------------------------------------------

// Plain public host names and dotted addresses must pass the name rules.
test('old source: plain public host names and dotted addresses pass the name rules', function (): void
{
    foreach (['db.example.com', 'mysql.example.org', 'a-b.example.net', 'DB1.Example.COM', '8.8.8.8', 'dbhost'] as $name)
    {
        $result = g2ml_oldSourceCheckHostName($name);
        assert_true($result['ok'], 'Should pass: ' . $name);
    }
});

// Odd server names must be refused, each with its own reason code.
test('old source: odd server names are refused with a reason', function (): void
{
    $cases = [
        ''                          => 'host_empty',
        'localhost'                 => 'host_localhost',
        'LOCALHOST'                 => 'host_localhost',
        'db.localhost'              => 'host_localhost',
        'p:db.example.com'          => 'host_chars',
        'db.example.com:3306'       => 'host_chars',
        'user@db.example.com'       => 'host_chars',
        'db.example.com/path'       => 'host_chars',
        'https://db.example.com'    => 'host_chars',
        'db.example.com '           => 'host_chars',
        'db example.com'            => 'host_chars',
        "db.example.com\n"          => 'host_chars',
        'dbé.example.com'           => 'host_chars',
        'db_x.example.com'          => 'host_chars',
        '[::1]'                     => 'host_chars',
        '::1'                       => 'host_chars',
        'db..example.com'           => 'host_chars',
        '.example.com'              => 'host_chars',
        'example.com.'              => 'host_chars',
        '-db.example.com'           => 'host_chars',
        'db-.example.com'           => 'host_chars',
        '2130706433'                => 'host_numeric_form',
        '127.1'                     => 'host_numeric_form',
        '0x7f.1'                    => 'host_numeric_form',
        '0x7f000001'                => 'host_numeric_form',
        '10.1'                      => 'host_numeric_form',
        '1.2.3.4.5'                 => 'host_numeric_form',
    ];

    // Check each name: it must be refused, with the right code and a plain sentence.
    foreach ($cases as $name => $code)
    {
        $result = g2ml_oldSourceCheckHostName((string) $name);
        assert_false($result['ok'], 'Should be refused: ' . $name);
        assert_same($code, $result['code'], 'Reason for: ' . $name);
        assert_true($result['message'] !== '', 'A sentence is given for: ' . $name);
    }
});

// A name over 253 characters and a label over 63 characters must be refused.
test('old source: a name over 253 characters or a label over 63 is refused', function (): void
{
    assert_same('host_too_long', g2ml_oldSourceCheckHostName(str_repeat('a', 254))['code']);
    assert_same('host_chars', g2ml_oldSourceCheckHostName(str_repeat('a', 64) . '.example.com')['code']);
});

// ----------------------------------------------------------------------------
// Addresses
// ----------------------------------------------------------------------------

// Public IPv4 and IPv6 addresses, including ones wrapped inside other forms, must be allowed.
test('old source: public IPv4 and IPv6 addresses are allowed', function (): void
{
    foreach (['8.8.8.8', '93.184.216.34', '1.1.1.1', '2606:4700:4700::1111', '2a00:1450:4009:81f::200e', '::ffff:8.8.8.8', '2002:0808:0808::1', '64:ff9b::8.8.8.8'] as $address)
    {
        assert_true(g2ml_oldSourceIsPublicAddress($address), 'Should be public: ' . $address);
    }
});

// Every private, loopback, link-local and reserved range must be refused.
test('old source: every private, loopback, link-local and reserved range is refused', function (): void
{
    $refused = [
        '0.0.0.0', '0.1.2.3', '10.0.0.1', '10.255.255.255', '100.64.0.1', '100.127.255.255',
        '127.0.0.1', '127.255.255.254', '169.254.169.254', '169.254.0.1', '172.16.0.1', '172.31.255.255',
        '192.0.0.1', '192.0.2.5', '192.168.1.1', '198.18.0.1', '198.19.255.255', '198.51.100.7',
        '203.0.113.9', '224.0.0.1', '239.255.255.255', '240.0.0.1', '255.255.255.255',
        '::', '::1', 'fe80::1', 'fc00::1', 'fd12:3456::1', 'ff02::1', '2001:db8::1', '2001::1',
        '::ffff:127.0.0.1', '::ffff:10.0.0.1', '::ffff:169.254.169.254', '::ffff:7f00:1',
        '64:ff9b::169.254.169.254', '64:ff9b::10.0.0.1', '2002:7f00:0001::1', '2002:a9fe:a9fe::1',
        '::127.0.0.1', '3ffe::1', '100::1',
    ];

    // Each of those addresses must be refused.
    foreach ($refused as $address)
    {
        assert_false(g2ml_oldSourceIsPublicAddress($address), 'Should be refused: ' . $address);
    }
});

// Text that is not an address must be refused as an address.
test('old source: things that are not addresses are refused as addresses', function (): void
{
    foreach (['', 'example.com', '1.2.3', '256.1.1.1', '127.1', '0x7f.0.0.1', '1.2.3.4/8', 'fe80::1%eth0'] as $text)
    {
        assert_false(g2ml_oldSourceIsPublicAddress($text), 'Should be refused: ' . $text);
    }
});

// A name is accepted only when every address it gives is public.
test('old source: a name is accepted only when every address it gives is public', function (): void
{
    $good = static function (string $name): array
    {
        return ['93.184.216.34', '2606:4700:4700::1111'];
    };
    $mixed = static function (string $name): array
    {
        return ['93.184.216.34', '10.0.0.5'];
    };
    $metadata = static function (string $name): array
    {
        return ['169.254.169.254'];
    };
    $none = static function (string $name): array
    {
        return [];
    };

    // Public addresses are accepted, and both are kept.
    $result = g2ml_oldSourceCheckAddress('db.example.com', false, $good);
    assert_true($result['ok']);
    assert_same(2, count($result['addresses']));

    // Mixed, metadata-service and empty answers are refused, and so are private addresses typed in directly.
    assert_same('host_not_public', g2ml_oldSourceCheckAddress('db.example.com', false, $mixed)['code']);
    assert_same('host_not_public', g2ml_oldSourceCheckAddress('db.example.com', false, $metadata)['code']);
    assert_same('host_not_found', g2ml_oldSourceCheckAddress('db.example.com', false, $none)['code']);
    assert_same('host_not_public', g2ml_oldSourceCheckAddress('127.0.0.1', false)['code']);
    assert_same('host_not_public', g2ml_oldSourceCheckAddress('169.254.169.254', false)['code']);
});

// The private network tick lifts the address rule but not the name rules.
test('old source: the private network tick lifts the address rule but not the name rules', function (): void
{
    $internal = static function (string $name): array
    {
        return ['10.0.0.5'];
    };

    // Private addresses pass with the tick, but a bad name still fails.
    assert_true(g2ml_oldSourceCheckAddress('db.example.com', true, $internal)['ok']);
    assert_true(g2ml_oldSourceCheckAddress('10.0.0.5', true)['ok']);
    assert_same('host_localhost', g2ml_oldSourceCheckAddress('localhost', true)['code']);
    assert_same('host_chars', g2ml_oldSourceCheckAddress('p:db.example.com', true)['code']);
    assert_same('host_numeric_form', g2ml_oldSourceCheckAddress('2130706433', true)['code']);
});

// ----------------------------------------------------------------------------
// Ports, database names, user names, passwords, the whole form
// ----------------------------------------------------------------------------

// Ports must be 3306, or between 1024 and 65535.
test('old source: ports are 3306 or 1024 to 65535', function (): void
{
    assert_same(3306, g2ml_oldSourceCheckPort(3306));
    assert_same(3306, g2ml_oldSourceCheckPort('3306'));
    assert_same(1024, g2ml_oldSourceCheckPort('1024'));
    assert_same(65535, g2ml_oldSourceCheckPort(65535));
    assert_same(33060, g2ml_oldSourceCheckPort('33060'));

    // Ports outside the range, or written oddly, must be refused.
    foreach ([0, 22, 80, 443, 1023, 65536, -1, '', '0', '22', '1023', '65536', '3306 ', '33 06', '3306.0', '+3306', '0x0CEA', '003306', 'abc', "3306\n"] as $bad)
    {
        assert_false(g2ml_oldSourceCheckPort($bad), 'Should be refused: ' . g2ml_test_export($bad));
    }
});

// Database and user names allow only safe characters.
test('old source: database and user names allow only safe characters', function (): void
{
    assert_true(g2ml_oldSourceCheckDatabaseName('mwtools_mwlink'));
    assert_true(g2ml_oldSourceCheckDatabaseName('old-db$1'));
    assert_true(g2ml_oldSourceCheckUserName('reader_user'));
    assert_true(g2ml_oldSourceCheckUserName('read.only-1'));

    // Database names with unsafe characters or the wrong length must be refused.
    foreach (['', 'a b', 'a`b', 'a;b', "a'b", 'a.b', 'a/b', str_repeat('a', 65), "a\n"] as $bad)
    {
        assert_false(g2ml_oldSourceCheckDatabaseName($bad), 'Database name refused: ' . $bad);
    }

    // User names with unsafe characters or the wrong length must be refused.
    foreach (['', 'a b', 'a`b', 'a;b', "a'b", 'a@b', 'a/b', str_repeat('a', 33), "a\n"] as $bad)
    {
        assert_false(g2ml_oldSourceCheckUserName($bad), 'User name refused: ' . $bad);
    }
});

// A password may hold any character, but not be empty, too long or hold a zero byte.
test('old source: passwords may hold any character but not be empty, too long or hold a zero byte', function (): void
{
    assert_true(g2ml_oldSourceCheckPassword(G2ML_OLD_SOURCE_TEST_PASSWORD));
    assert_true(g2ml_oldSourceCheckPassword("p'a\"s s;--é"));
    assert_false(g2ml_oldSourceCheckPassword(''));
    assert_false(g2ml_oldSourceCheckPassword(str_repeat('a', 257)));
    assert_false(g2ml_oldSourceCheckPassword("ab\0cd"));
});

// The whole form must be checked, with each problem named by its field.
test('old source: the whole form is checked, with each problem named by field', function (): void
{
    $good = g2ml_oldSourceCheckSettings(g2mlOldSourceTest_settings());
    assert_true($good['ok']);
    assert_same(3306, $good['port']);

    // A form full of faults must name each field that is wrong.
    $bad = g2ml_oldSourceCheckSettings(g2mlOldSourceTest_settings([
        'host' => 'localhost', 'port' => '22', 'database' => 'a b', 'user' => '', 'encryption' => 'maybe',
    ]));
    assert_false($bad['ok']);
    assert_same('host_localhost', $bad['errors']['host']);
    assert_same('port_invalid', $bad['errors']['port']);
    assert_same('database_invalid', $bad['errors']['database']);
    assert_same('user_invalid', $bad['errors']['user']);
    assert_same('encryption_invalid', $bad['errors']['encryption']);

    // An empty form must give an error for each of the five fields.
    $empty = g2ml_oldSourceCheckSettings([]);
    assert_false($empty['ok']);
    assert_same(5, count($empty['errors']));
});

// The three encryption choices must be accepted, and none only with the private network tick.
test('old source: the three encryption choices, and "none" only with the private network tick', function (): void
{
    assert_true(g2ml_oldSourceCheckSettings(g2mlOldSourceTest_settings(['encryption' => 'verify']))['ok']);
    assert_true(g2ml_oldSourceCheckSettings(g2mlOldSourceTest_settings(['encryption' => 'noverify']))['ok']);

    // Choosing no encryption without the tick must be refused.
    $noneAlone = g2ml_oldSourceCheckSettings(g2mlOldSourceTest_settings(['encryption' => 'none']));
    assert_false($noneAlone['ok']);
    assert_same('encryption_none_not_allowed', $noneAlone['errors']['encryption']);

    // Choosing no encryption with the tick must be accepted.
    $nonePrivate = g2ml_oldSourceCheckSettings(g2mlOldSourceTest_settings(['encryption' => 'none', 'private_network' => true]));
    assert_true($nonePrivate['ok']);
});

// The log facts must cut the user name to its first letter and hold no password.
test('old source: what may be logged has the user name cut to its first letter and no password', function (): void
{
    $facts = g2ml_oldSourceLogFacts(g2mlOldSourceTest_settings(), true);

    // The facts must show the cut user name, the host and the encryption state.
    assert_same('r***', $facts['user']);
    assert_same('db.example.com', $facts['host']);
    assert_same('yes', $facts['encrypted']);
    assert_same('yes', $facts['certificate_checked']);
    assert_false(strpos(json_encode($facts), 'reader_user') !== false, 'Full user name must not be logged.');

    // With the certificate not checked, the facts must say so.
    $loose = g2ml_oldSourceLogFacts(g2mlOldSourceTest_settings(['encryption' => 'noverify']), false);
    assert_same('no', $loose['encrypted']);
    assert_same('no', $loose['certificate_checked']);
});

// ----------------------------------------------------------------------------
// Read-only guard
// ----------------------------------------------------------------------------

// The guard must let plain reading statements through.
test('old source: the guard lets plain reading statements through', function (): void
{
    $allowed = [
        'SELECT 1',
        '  select `logUID`, `logData` from `tblActivityLog` where `logUID` > ? order by `logUID` limit 100',
        "SELECT COUNT(*) FROM `tblShortURLs` WHERE `urlCode` = 'a--b;c#d /* x */'",
        'SHOW GRANTS FOR CURRENT_USER()',
        "SHOW SESSION STATUS LIKE 'Ssl_cipher'",
        'SHOW COLUMNS FROM `tblShortURLs`',
        'SHOW TABLE STATUS',
        'SELECT `TABLE_NAME` AS `tableName`, `ENGINE` AS `engine`, `TABLE_COLLATION` AS `collation`, `TABLE_ROWS` AS `roughRows` FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = ? AND `TABLE_TYPE` = ? ORDER BY `TABLE_NAME`',
        'SELECT `TABLE_NAME` AS `tableName`, `COLUMN_NAME` AS `columnName`, `COLUMN_TYPE` AS `columnType`, `DATA_TYPE` AS `dataType`, `CHARACTER_SET_NAME` AS `characterSet`, `COLLATION_NAME` AS `collation`, `DATETIME_PRECISION` AS `precision`, `ORDINAL_POSITION` AS `position` FROM `information_schema`.`COLUMNS` WHERE `TABLE_SCHEMA` = ? ORDER BY `TABLE_NAME`, `ORDINAL_POSITION`',
        'SELECT `SCHEMA_NAME` AS `schemaName` FROM `information_schema`.`SCHEMATA` WHERE `SCHEMA_NAME` = ?',
        'SELECT COUNT(*) FROM `tblActivityLog`',
        "SET SESSION time_zone = '+00:00'",
        'SET SESSION TRANSACTION READ ONLY',
        "set session  time_zone='+00:00'",
        "SELECT 'it''s' AS `x`",
    ];

    // Each of these statements must be allowed.
    foreach ($allowed as $sql)
    {
        assert_true(g2ml_oldSourceStatementAllowed($sql), 'Should be allowed: ' . $sql);
    }
});

// The guard must refuse writes, other commands, hidden code and second statements.
test('old source: the guard refuses writes, other commands, hidden code and second statements', function (): void
{
    $refused = [
        '',
        '   ',
        'INSERT INTO `t` VALUES (1)',
        'UPDATE `t` SET `a` = 1',
        'DELETE FROM `t`',
        'REPLACE INTO `t` VALUES (1)',
        'DROP TABLE `t`',
        'TRUNCATE `t`',
        'ALTER TABLE `t` ADD `c` INT',
        'CREATE TABLE `x` (`a` INT)',
        'CALL `p`()',
        'GRANT ALL ON *.* TO `x`',
        'LOAD DATA INFILE \'/x\' INTO TABLE `t`',
        'USE `other`',
        'START TRANSACTION',
        'COMMIT',
        'SET GLOBAL read_only = 0',
        'SET @a = 1',
        'SET SESSION TRANSACTION READ WRITE',
        'SET SESSION TRANSACTION   read   write',
        'SET SESSION transaction_read_only = OFF',
        'SET SESSION tx_read_only = 0',
        "SET SESSION time_zone = 'UTC'",
        "SET SESSION time_zone = '+00:00', `x` = 1",
        'SET GLOBAL read_only = 0',
        "SET SESSION sql_mode = 'NO_BACKSLASH_ESCAPES'",
        "SET SESSION sql_mode = ''",
        "SELECT 'back\\'slash' AS `x`",
        'SELECT \\',
        'SELECT 1; DROP TABLE `t`',
        'SELECT 1;',
        'SELECT 1 /* hidden */',
        'SELECT 1 -- hidden',
        'SELECT 1 # hidden',
        '/*! DROP TABLE `t` */ SELECT 1',
        '/**/INSERT INTO `t` VALUES (1)',
        '-- x' . "\n" . 'DROP TABLE `t`',
        "(SELECT 1) UNION SELECT 2 INTO OUTFILE '/tmp/x'",
        "SELECT `a` INTO OUTFILE '/tmp/x' FROM `t`",
        "SELECT `a` INTO DUMPFILE '/tmp/x' FROM `t`",
        'SELECT `a` INTO @x FROM `t`',
        'SELECT * FROM `t` FOR UPDATE',
        'SELECT * FROM `t` FOR SHARE',
        'SELECT * FROM `t` LOCK IN SHARE MODE',
        'SELECT `SLEEP`(1)',
        "SELECT `GET_LOCK`('a',1)",
        "SELECT `LOAD_FILE`('x')",
        'SELECT `BENCHMARK` (1,1)',
        'SELECT G2MLBACKTICK (1)',
        'SELECT SLEEP(100)',
        'SELECT sleep (100)',
        'SELECT BENCHMARK(100000000, MD5(1))',
        "SELECT GET_LOCK('x', 10)",
        "SELECT LOAD_FILE('/etc/passwd')",
        "SELECT 'unclosed",
        'SELECT `unclosed',
        "SELECT 'a' \\ 'b'",
        "SELECT 1\0",
        'SELECT1',
        'EXPLAIN SELECT 1',
        'WITH `a` AS (SELECT 1) DELETE FROM `t`',
        'selectx',
        'XSELECT 1',
    ];

    // Each of these statements must be refused.
    foreach ($refused as $sql)
    {
        assert_false(g2ml_oldSourceStatementAllowed($sql), 'Should be refused: ' . str_replace("\n", '\\n', $sql));
    }
});

test('old source: a refused statement never reaches the server', function (): void
{
    // A link that was never opened would throw if it were used at all.
    $link = new mysqli();

    // A refused statement must come back as refused, with no rows.
    $result = g2ml_oldSourceRunStatement($link, 'DELETE FROM `tblShortURLs`');

    // The result must say it failed, give the refused code, and hold no rows.
    assert_false($result['ok']);
    assert_same('statement_refused', $result['code']);
    assert_same(0, count($result['rows']));
});

test('old source: even a plain SELECT is refused when no read-only transaction is open', function (): void
{
    $link = new mysqli(); // Never opened: would throw if it were used at all.

    // A plain SELECT must still be refused when no read-only transaction is open.
    $result = g2ml_oldSourceQuery($link, 'SELECT 1');

    // The result must say it failed, with the no-transaction code.
    assert_false($result['ok']);
    assert_same('no_read_only_transaction', $result['code']);
    assert_false(g2ml_oldSourceReadOnlyOpen($link, null));
});

// ----------------------------------------------------------------------------
// Error sentences
// ----------------------------------------------------------------------------

// Each known error number must have its own plain sentence, with the number kept.
test('old source: each known error number has its own plain sentence with the number kept', function (): void
{
    $numbers = [1044, 1045, 1049, 1130, 1142, 1143, 1146, 1226, 2002, 2003, 2005, 2006, 2013, 2026];
    $seen    = [];

    // Each sentence must name its number and be different from the others.
    foreach ($numbers as $number)
    {
        $sentence = g2ml_oldSourceErrorSentence($number);
        assert_contains('(error ' . $number . ')', $sentence);
        assert_false(isset($seen[$sentence]), 'Each sentence is different: ' . $number);
        $seen[$sentence] = true;
    }

    // Spot checks of the wording for three well-known errors, an unknown number and zero.
    assert_contains('user name or password', g2ml_oldSourceErrorSentence(1045));
    assert_contains('allowed hosts', g2ml_oldSourceErrorSentence(1130));
    assert_contains('no database with that name', g2ml_oldSourceErrorSentence(1049));
    assert_contains('(error 9999)', g2ml_oldSourceErrorSentence(9999));
    assert_same('The old database could not be used.', g2ml_oldSourceErrorSentence(0));
});

// The address the old server saw is picked out only when it is safe text.
test('old source: the address the old server saw is picked out only when it is safe text', function (): void
{
    assert_same('203.0.113.9', g2ml_oldSourceSeenAddress("Host '203.0.113.9' is not allowed to connect to this MySQL server"));
    assert_same('web.example.com', g2ml_oldSourceSeenAddress("Host 'web.example.com' is not allowed to connect to this MySQL server"));
    assert_same('2001:db8::5', g2ml_oldSourceSeenAddress("Host '2001:db8::5' is not allowed to connect to this MySQL server"));
    assert_same('', g2ml_oldSourceSeenAddress("Access denied for user 'x'@'y' (using password: YES)"));
    assert_same('', g2ml_oldSourceSeenAddress("Host '<script>' is not allowed to connect"));
    assert_same('', g2ml_oldSourceSeenAddress(''));
});

// ----------------------------------------------------------------------------
// Counting tries
// ----------------------------------------------------------------------------

// At most 10 tries in 15 minutes per session, then it opens again.
test('old source: at most 10 tries in 15 minutes per session, then it opens again', function (): void
{
    $file    = tempnam(sys_get_temp_dir(), 'g2mlold');
    $session = [];
    $start   = 1800000000;

    // The first ten tries must be allowed.
    for ($index = 1; $index <= 10; $index = $index + 1)
    {
        assert_true(g2ml_oldSourceCountTry($session, $file, $start + $index)['ok'], 'Try ' . $index);
    }

    // The eleventh try must be stopped.
    $eleventh = g2ml_oldSourceCountTry($session, $file, $start + 11);
    assert_false($eleventh['ok']);
    assert_same('too_many_tries', $eleventh['code']);

    // After the 15 minute window, counting starts again.
    $later = g2ml_oldSourceCountTry($session, $file, $start + 11 + G2ML_OLD_SOURCE_WINDOW_SECONDS + 100);
    assert_true($later['ok'], 'Old tries stop counting after 15 minutes.');

    // Remove the counting file.
    unlink($file);
});

// At most 30 tries a day across all sessions, counted in a file, and a new day starts again.
test('old source: at most 30 tries a day in all sessions, counted in a file, and a new day starts again', function (): void
{
    $file  = tempnam(sys_get_temp_dir(), 'g2mlold');
    $start = 1800000000;

    for ($index = 1; $index <= 30; $index = $index + 1)
    {
        $session = []; // A fresh session each time.
        assert_true(g2ml_oldSourceCountTry($session, $file, $start + $index)['ok'], 'Try ' . $index);
    }

    // The next try, in a fresh session, must be stopped for the day.
    $session = [];
    $result  = g2ml_oldSourceCountTry($session, $file, $start + 31);
    assert_false($result['ok']);
    assert_same('too_many_tries_day', $result['code']);

    // The next day, a try must be allowed again.
    $session = [];
    assert_true(g2ml_oldSourceCountTry($session, $file, $start + 86400)['ok'], 'The next day starts again.');

    // Remove the counting file.
    unlink($file);
});

// A counting file that cannot be used must stop tries instead of allowing them.
test('old source: a counting file that cannot be used stops tries instead of allowing them', function (): void
{
    $session = [];
    $result  = g2ml_oldSourceCountTry($session, sys_get_temp_dir() . '/g2ml-no-such-folder-xyz/count.json', 1800000000);

    // The try must not be allowed.
    assert_false($result['ok']);
});

// Opening must refuse a bad form, a private address and a missing password before any connection.
test('old source: opening refuses a bad form, a private address and too many tries before any connection', function (): void
{
    $file    = tempnam(sys_get_temp_dir(), 'g2mlold');
    $session = [];
    $private = static function (string $name): array
    {
        return ['10.1.2.3'];
    };

    // A bad port must be refused and not counted as a try.
    $badForm = g2ml_oldSourceOpen(g2mlOldSourceTest_settings(['port' => '22']), G2ML_OLD_SOURCE_TEST_PASSWORD, $session, $file);
    assert_false($badForm['ok']);
    assert_same('port_invalid', $badForm['code']);
    assert_same(0, count($session), 'A bad form is not counted as a try.');

    // A private address must be refused, with no link.
    $privateResult = g2ml_oldSourceOpen(g2mlOldSourceTest_settings(), G2ML_OLD_SOURCE_TEST_PASSWORD, $session, $file, $private);
    assert_false($privateResult['ok']);
    assert_same('host_not_public', $privateResult['code']);
    assert_same(null, $privateResult['link']);

    // An empty password must be refused.
    $noPassword = g2ml_oldSourceOpen(g2mlOldSourceTest_settings(), '', $session, $file, $private);
    assert_same('password_invalid', $noPassword['code']);

    // Remove the counting file.
    unlink($file);
});

// Resumed opens must never be stopped by the try limit, but typed-in tries must be.
test('old source: 40 resumed opens are never stopped by the try limit, while typed-in tries are', function (): void
{
    $file     = tempnam(sys_get_temp_dir(), 'g2mlold');
    $session  = [];
    $public   = static function (string $name): array
    {
        return ['93.184.216.34'];
    };
    $settings = g2mlOldSourceTest_settings(['host' => '127.0.0.1', 'port' => '59873', 'private_network' => true, 'encryption' => 'none']);
    $now      = 1800000000;
    $key      = (string) g2ml_oldSourceSecretStore($session, G2ML_OLD_SOURCE_TEST_PASSWORD, $now);

    // A typed-in open that reached the server would have stored this.
    $session[G2ML_OLD_SOURCE_FINGERPRINT_KEY] = g2ml_oldSourceFingerprint($settings);
    assert_same(64, strlen($session[G2ML_OLD_SOURCE_FINGERPRINT_KEY]));

    // Resumed opens. There is no server here, so each ends in "cannot reach";
    // what matters is that none is "too many tries" and none is refused.
    for ($index = 1; $index <= 40; $index = $index + 1)
    {
        $result = g2ml_oldSourceResume($settings, $key, $session, $public, $now + $index);

        // None of the resumed opens may be stopped or refused.
        assert_same('cannot_connect', $result['code'], 'Resumed open ' . $index);
    }

    // Resumed opens must leave no count behind, in the session or in the daily file.
    assert_false(isset($session[G2ML_OLD_SOURCE_ATTEMPTS_KEY]), 'Resumed opens leave no count in the session.');
    assert_same(0, (int) filesize($file), 'Resumed opens leave nothing in the daily file.');

    // Typed-in tries are still limited.
    $stopped = '';

    // Open with typed-in tries twelve times, remembering the last answer.
    for ($index = 1; $index <= 12; $index = $index + 1)
    {
        $result  = g2ml_oldSourceOpen($settings, G2ML_OLD_SOURCE_TEST_PASSWORD, $session, $file, $public, $now + $index);
        $stopped = $result['code'];
    }

    // The try limit must have stopped the later ones.
    assert_same('too_many_tries', $stopped);

    // Remove the counting file.
    unlink($file);
});

// A resume must be refused for a changed setting, no secret, a wrong key, or an expired secret.
test('old source: a resume is refused for a changed setting, no secret, a wrong key, or an expired secret', function (): void
{
    $session  = [];
    $now      = 1800000000;
    $public   = static function (string $name): array
    {
        return ['93.184.216.34'];
    };
    $private  = static function (string $name): array
    {
        return ['10.1.2.3'];
    };
    $settings = g2mlOldSourceTest_settings(['host' => 'db.example.com', 'encryption' => 'noverify']);

    // No secret at all.
    assert_same('secret_missing', g2ml_oldSourceResume($settings, str_repeat('a', 64), $session, $public, $now)['code']);

    // Store a secret and keep its key.
    $key = (string) g2ml_oldSourceSecretStore($session, G2ML_OLD_SOURCE_TEST_PASSWORD, $now);

    // A secret, but no counted open ever stored a fingerprint.
    assert_same('settings_changed', g2ml_oldSourceResume($settings, $key, $session, $public, $now)['code']);

    // Remember the settings, as a counted open would.
    $session[G2ML_OLD_SOURCE_FINGERPRINT_KEY] = g2ml_oldSourceFingerprint($settings);

    // Every part of the settings is tied to the fingerprint.
    foreach (['host' => 'other.example.com', 'port' => '3307', 'user' => 'someone', 'database' => 'other_db', 'encryption' => 'verify', 'private_network' => true] as $name => $value)
    {
        $changed = g2mlOldSourceTest_settings(['host' => 'db.example.com', 'encryption' => 'noverify']);
        $changed[$name] = $value;

        // Changing any one setting must refuse the resume.
        assert_same('settings_changed', g2ml_oldSourceResume($changed, $key, $session, $public, $now)['code'], 'Changed ' . $name);
    }

    // The wrong cookie key, a missing one, and an expired secret.
    assert_same('secret_missing', g2ml_oldSourceResume($settings, bin2hex(random_bytes(32)), $session, $public, $now)['code']);
    assert_same('secret_missing', g2ml_oldSourceResume($settings, null, $session, $public, $now)['code']);

    // The address check still runs on a resume.
    assert_same('host_not_public', g2ml_oldSourceResume($settings, $key, $session, $private, $now)['code']);

    // An expired secret must be refused and wiped.
    assert_same('secret_expired', g2ml_oldSourceResume($settings, $key, $session, $public, $now + 3600)['code'], 'Exactly 60 minutes is expired.');
    assert_false(isset($session[G2ML_OLD_SOURCE_SESSION_KEY]), 'And it is wiped.');

    // A wipe forgets the fingerprint too.
    g2ml_oldSourceSecretStore($session, G2ML_OLD_SOURCE_TEST_PASSWORD, $now);
    $session[G2ML_OLD_SOURCE_FINGERPRINT_KEY] = 'x';
    g2ml_oldSourceSecretWipe($session);
    assert_false(isset($session[G2ML_OLD_SOURCE_FINGERPRINT_KEY]));
});

// Open then store, and store then open, must both leave a resume possible.
test('old source: open then store, and store then open, both leave a resume possible', function (): void
{
    $settings = g2mlOldSourceTest_settings(['encryption' => 'noverify']);
    $now      = 1800000000;

    // Order 1: a counted open wrote the fingerprint, then the secret is stored.
    $first = [G2ML_OLD_SOURCE_FINGERPRINT_KEY => g2ml_oldSourceFingerprint($settings)];
    $key   = g2ml_oldSourceSecretStore($first, G2ML_OLD_SOURCE_TEST_PASSWORD, $now);
    assert_same(g2ml_oldSourceFingerprint($settings), $first[G2ML_OLD_SOURCE_FINGERPRINT_KEY]);
    assert_true(is_string($key));

    // Order 2: the secret is stored, then the counted open writes the fingerprint.
    $second = [];
    g2ml_oldSourceSecretStore($second, G2ML_OLD_SOURCE_TEST_PASSWORD, $now);
    $second[G2ML_OLD_SOURCE_FINGERPRINT_KEY] = g2ml_oldSourceFingerprint($settings);
    assert_same($first[G2ML_OLD_SOURCE_FINGERPRINT_KEY], $second[G2ML_OLD_SOURCE_FINGERPRINT_KEY]);

    // Both are ready for a resume: neither is refused for its settings.
    $public = static function (string $name): array
    {
        return ['93.184.216.34'];
    };
    $answer = g2ml_oldSourceResume($settings, (string) $key, $first, $public, $now + 1);
    assert_false($answer['code'] === 'settings_changed' || $answer['code'] === 'secret_missing', $answer['code']);

    // A wipe still forgets both.
    g2ml_oldSourceSecretWipe($first);
    assert_false(isset($first[G2ML_OLD_SOURCE_FINGERPRINT_KEY]));
    assert_false(isset($first[G2ML_OLD_SOURCE_SESSION_KEY]));
});

// The driver's text must only choose between fixed sentences.
test('old source: the driver\'s text only chooses between fixed sentences', function (): void
{
    assert_same('certificate', g2ml_oldSourceConnectProblemKind("mysqli::real_connect(): Peer certificate CN=`x' did not match expected CN=`y'"));
    assert_same('certificate', g2ml_oldSourceConnectProblemKind('SSL operation failed: certificate verify failed'));
    assert_same('certificate', g2ml_oldSourceConnectProblemKind('self-signed certificate'));
    assert_same('no_encryption', g2ml_oldSourceConnectProblemKind("The server doesn't support SSL"));
    assert_same('no_encryption', g2ml_oldSourceConnectProblemKind('Server does not support SSL connections'));
    assert_same('', g2ml_oldSourceConnectProblemKind('Connection refused'));
    assert_same('', g2ml_oldSourceConnectProblemKind(''));

    // Set up an empty result, a made-up password and a driver message that holds it.
    $base    = ['ok' => false, 'link' => null, 'code' => '', 'number' => 0, 'message' => '', 'encrypted' => false, 'seen_address' => '', 'server_version' => ''];
    $secret  = G2ML_OLD_SOURCE_TEST_PASSWORD;
    $raw     = "Peer certificate CN=`host' did not match, password " . $secret;

    // A certificate failure must give the certificate sentence without the driver text or the password.
    $cert = g2ml_oldSourceConnectFailure($base, 2002, $raw, 'verify');
    assert_same('certificate_untrusted', $cert['code']);
    assert_contains('certificate', $cert['message']);
    assert_contains('(error 2002)', $cert['message']);
    assert_false(strpos($cert['message'], $secret) !== false, 'The driver text is never returned.');
    assert_false(strpos($cert['message'], 'CN=') !== false);

    // With "not checked" a certificate complaint is not a certificate sentence.
    assert_same('cannot_connect', g2ml_oldSourceConnectFailure($base, 2002, $raw, 'noverify')['code']);

    // A server that does not support encryption must give the no-encryption sentence when the certificate is not being checked.
    $plain = g2ml_oldSourceConnectFailure($base, 2006, "The server doesn't support SSL", 'noverify');
    assert_same('no_encryption', $plain['code']);
    assert_contains('private network', $plain['message']);

    // With no encryption asked for, the sentence must say the server could not be reached.
    $none = g2ml_oldSourceConnectFailure($base, 2003, "The server doesn't support SSL", 'none');
    assert_same('cannot_connect', $none['code']);
    assert_contains('could not be reached', $none['message']);
});

// The trusted authority list must come from a given file, and nothing is accepted when none exists.
test('old source: a list of trusted authorities is found from a given file, and nothing is accepted when none exists', function (): void
{
    $file = tempnam(sys_get_temp_dir(), 'g2mlca');
    file_put_contents($file, "not a real certificate, only a stand-in for the test\n");

    // A file with some content must be found.
    $found = g2ml_oldSourceSystemCaLocations([$file]);
    assert_same($file, $found['file']);

    // An empty file must not be used, and unreadable places give nothing.
    $empty = tempnam(sys_get_temp_dir(), 'g2mlca');
    $none  = g2ml_oldSourceSystemCaLocations([$empty, '/no/such/file.pem']);
    assert_false($none['file'] === $empty, 'An empty file is not used.');

    // Remove the two test files.
    unlink($file);
    unlink($empty);

    // Each rule sentence must be long enough to be useful.
    foreach (['ca_not_found', 'ca_file_unreadable', 'certificate_untrusted', 'no_encryption'] as $code)
    {
        assert_true(strlen(g2ml_oldSourceRuleSentence($code)) > 30, $code);
    }
});

// An unreadable certificate file must be refused before connecting.
test('old source: an unreadable certificate file is refused before connecting', function (): void
{
    $file     = tempnam(sys_get_temp_dir(), 'g2mlold');
    $session  = [];
    $public   = static function (string $name): array
    {
        return ['93.184.216.34'];
    };
    $settings = g2mlOldSourceTest_settings(['ca_file' => '/no/such/authority.pem']);

    // Try to open with a certificate file that does not exist.
    $result = g2ml_oldSourceOpen($settings, G2ML_OLD_SOURCE_TEST_PASSWORD, $session, $file, $public, 1800000000);

    // It must be refused with the unreadable-file code, before any connection number.
    assert_same('ca_file_unreadable', $result['code']);
    assert_same(0, $result['number']);

    // Remove the counting file.
    unlink($file);
});

// A failed counted open must forget the fingerprint, so an older password cannot be resumed.
test('old source: a failed counted open forgets the fingerprint, so an older password cannot be resumed', function (): void
{
    $now      = 1800000000;
    $file     = tempnam(sys_get_temp_dir(), 'g2mlold');
    $session  = [];
    $public   = static function (string $name): array
    {
        return ['93.184.216.34'];
    };
    $first    = g2mlOldSourceTest_settings();
    $second   = g2mlOldSourceTest_settings(['host' => 'other.example.com']);

    // The first settings had a good counted open; a new password is then stored.
    $session[G2ML_OLD_SOURCE_FINGERPRINT_KEY] = g2ml_oldSourceFingerprint($first);
    $key = (string) g2ml_oldSourceSecretStore($session, 'second-invented-pass', $now);

    // A counted open with new settings fails (a bad port, so before connecting).
    $second['port'] = '22';
    $failed = g2ml_oldSourceOpen($second, 'second-invented-pass', $session, $file, $public, $now);
    assert_false($failed['ok']);
    assert_false(isset($session[G2ML_OLD_SOURCE_FINGERPRINT_KEY]), 'The old fingerprint is gone.');

    // So a resume with the FIRST settings is refused and sends nothing anywhere.
    $resume = g2ml_oldSourceResume($first, $key, $session, $public, $now + 1);
    assert_same('settings_changed', $resume['code']);
    assert_same(null, $resume['link']);

    // Remove the counting file.
    unlink($file);
});

// The certificate sentences must give the safer fixes first and name the risk.
test('old source: the certificate and no-certificate-list sentences give the safer fixes first and name the risk', function (): void
{
    foreach (['certificate_untrusted', 'ca_not_found'] as $code)
    {
        $sentence = g2ml_oldSourceRuleSentence($code);
        $safer    = strpos($sentence, 'certificate file');
        $last     = strpos($sentence, 'Last resort');

        // The safer fix must come before the last resort.
        assert_true($safer !== false && $last !== false && $safer < $last, $code . ': safer fix before the last resort');
        assert_contains('read or change the traffic', $sentence);
    }

    // The certificate sentence must tell the person to type the name the certificate holds.
    assert_contains('type the name the certificate holds', g2ml_oldSourceRuleSentence('certificate_untrusted'));
});

// Error 2006 with encryption asked for must hint at missing encryption, without suggesting none.
test('old source: error 2006 with encryption asked for hints at missing encryption, without relabelling or suggesting "none"', function (): void
{
    $base = ['ok' => false, 'link' => null, 'code' => '', 'number' => 0, 'message' => '', 'encrypted' => false, 'seen_address' => '', 'server_version' => ''];

    // For both encrypted choices the hint must be given and none must never be suggested.
    foreach (['verify', 'noverify'] as $choice)
    {
        $answer = g2ml_oldSourceConnectFailure($base, 2006, 'MySQL server has gone away', $choice);

        // It must be a cannot-connect answer with the encryption hint.
        assert_same('cannot_connect', $answer['code']);
        assert_contains('does not offer encryption', $answer['message']);
        assert_contains('turned on', $answer['message']);
        assert_false(stripos($answer['message'], 'not encrypted') !== false, 'It never suggests the unencrypted choice.');
    }

    // With no encryption asked for, the hint must not be given.
    $none = g2ml_oldSourceConnectFailure($base, 2006, 'MySQL server has gone away', 'none');
    assert_false(strpos($none['message'], 'does not offer encryption') !== false);
});

// The encrypted-connection helper must refuse without a certificate file it can read, and show no password.
test('old source: the encrypted-connection helper refuses without a certificate file it can read, and shows no password', function (): void
{
    $answer = g2ml_oldSourceOpenEncrypted('db.example.com', 3306, 'writer', G2ML_OLD_SOURCE_TEST_PASSWORD, 'new_db', '/no/such/authority.pem');

    // The answer must be a refusal with the unreadable-file code, no link and no password.
    assert_false($answer['ok']);
    assert_same('ca_file_unreadable', $answer['code']);
    assert_same(null, $answer['link']);
    assert_false(strpos(json_encode($answer), G2ML_OLD_SOURCE_TEST_PASSWORD) !== false);

    // The database library's report mode must be put back afterwards.
    $driver = new mysqli_driver();
    $before = $driver->report_mode;
    g2ml_oldSourceOpenEncrypted('127.0.0.1', 59873, 'writer', G2ML_OLD_SOURCE_TEST_PASSWORD, 'new_db', '/no/such/authority.pem');
    assert_same($before, $driver->report_mode, 'The report mode is put back.');
});

// A name with only IPv6 addresses must get its own sentence.
test('old source: a name with only IPv6 addresses gets its own sentence', function (): void
{
    $onlySix = static function (string $name): array
    {
        return ['2606:4700:4700::1111'];
    };

    // Check the name that gives only IPv6 addresses.
    $result = g2ml_oldSourceCheckAddress('db.example.com', false, $onlySix);

    // It must be refused with the IPv6-only code and a sentence that names IPv4.
    assert_false($result['ok']);
    assert_same('host_ipv6_only', $result['code']);
    assert_contains('IPv4', $result['message']);
    assert_same('host_ipv6_only', g2ml_oldSourceCheckAddress('db.example.com', true, $onlySix)['code']);
});

test('old source: a read-only wrapper survives a link closed inside the work', function (): void
{
    $link = new mysqli(); // Never opened: begin_transaction cannot work.

    // The wrapper must say it failed and leave no flag behind.
    assert_false(g2ml_oldSourceReadOnly($link, static function (mysqli $inner): string
    {
        return 'unused';
    }));
    assert_false(g2ml_oldSourceReadOnlyOpen($link, null), 'No flag is left behind.');
});

// Opening must put the database library's report mode back as it found it.
test('old source: opening puts the database library\'s report mode back as it found it', function (): void
{
    $driver   = new mysqli_driver();
    $before   = $driver->report_mode;
    $file     = tempnam(sys_get_temp_dir(), 'g2mlold');
    $session  = [];
    $settings = g2mlOldSourceTest_settings(['host' => '127.0.0.1', 'port' => '59873', 'private_network' => true, 'encryption' => 'none']);

    // Set the report mode, open, and read the mode afterwards.
    $driver->report_mode = MYSQLI_REPORT_OFF;
    g2ml_oldSourceOpen($settings, G2ML_OLD_SOURCE_TEST_PASSWORD, $session, $file);
    $after = $driver->report_mode;
    $driver->report_mode = $before;

    // Remove the counting file.
    unlink($file);

    // The mode must have been put back to what the open call left.
    assert_same(MYSQLI_REPORT_OFF, $after);
});

// Both the DNS look-up and the system look-up must be used.
test('old source: both the DNS look-up and the system look-up are used', function (): void
{
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/setup/old_source.php');

    // The source must call both look-ups and handle each one failing.
    assert_contains('dns_get_record($host, DNS_A | DNS_AAAA)', $source);
    assert_contains('gethostbynamel($host)', $source);
    assert_contains('$records === false', $source);
    assert_contains('$plain === false', $source);
});

// A connection to a closed port must fail with a plain sentence that holds no password.
test('old source: a connection to a closed port fails with a plain sentence that has no password in it', function (): void
{
    $file     = tempnam(sys_get_temp_dir(), 'g2mlold');
    $session  = [];
    $settings = g2mlOldSourceTest_settings(['host' => '127.0.0.1', 'port' => '59873', 'private_network' => true, 'encryption' => 'none']);

    // Try to open a connection to a port with nothing listening.
    $result = g2ml_oldSourceOpen($settings, G2ML_OLD_SOURCE_TEST_PASSWORD, $session, $file);

    // It must fail with no link, with a cannot-reach sentence, and with no password or user name in it.
    assert_false($result['ok']);
    assert_same(null, $result['link']);
    assert_true(in_array($result['number'], [2002, 2003], true), 'Expected a "cannot reach" number, got ' . $result['number']);
    assert_contains('could not be reached', $result['message']);
    assert_false(strpos(json_encode($result), G2ML_OLD_SOURCE_TEST_PASSWORD) !== false, 'The password must not appear in the answer.');
    assert_false(strpos($result['message'], 'reader_user') !== false, 'The user name must not appear in the message.');

    // Remove the counting file.
    unlink($file);
});

// ----------------------------------------------------------------------------
// The split-key secret store
// ----------------------------------------------------------------------------

// The secret store must round trip, keeping the key out of the session.
test('old source: the secret store round trips, keeping the key out of the session', function (): void
{
    $session = [];
    $now     = 1800000000;

    // Store the secret, which gives back a key.
    $key = g2ml_oldSourceSecretStore($session, G2ML_OLD_SOURCE_TEST_PASSWORD, $now);

    // The key must be 64 hexadecimal characters, and the secret must be held.
    assert_true(is_string($key));
    assert_same(1, preg_match('/^[0-9a-f]{64}$/', (string) $key));
    assert_true(g2ml_oldSourceSecretHeld($session, $now));

    // The session must hold neither the plain password nor the key.
    $dump = serialize($session);
    assert_false(strpos($dump, G2ML_OLD_SOURCE_TEST_PASSWORD) !== false, 'The session holds no plain password.');
    assert_false(strpos($dump, (string) $key) !== false, 'The session holds no key.');

    // Reading with the right key must give the password back.
    $reason = 'x';
    $back   = g2ml_oldSourceSecretRead($session, $key, $now + 60, $reason);
    assert_same(G2ML_OLD_SOURCE_TEST_PASSWORD, $back);
    assert_same('', $reason);
});

// The wrong cookie, no cookie, a badly shaped cookie and tampered text must all refuse.
test('old source: the wrong cookie, no cookie, a badly shaped cookie and tampered text all refuse', function (): void
{
    $session = [];
    $now     = 1800000000;
    $key     = (string) g2ml_oldSourceSecretStore($session, G2ML_OLD_SOURCE_TEST_PASSWORD, $now);
    $reason  = '';

    // A wrong key, no key, a badly shaped key and a key in capitals must all refuse, without wiping the store.
    assert_false(g2ml_oldSourceSecretRead($session, bin2hex(random_bytes(32)), $now + 1, $reason));
    assert_same('secret_missing', $reason);
    assert_false(g2ml_oldSourceSecretRead($session, null, $now + 1, $reason));
    assert_false(g2ml_oldSourceSecretRead($session, 'not-a-key', $now + 1, $reason));
    assert_false(g2ml_oldSourceSecretRead($session, strtoupper($key), $now + 1, $reason));
    assert_true(g2ml_oldSourceSecretHeld($session, $now + 1), 'A wrong cookie does not wipe the store.');

    // Flip one character of the stored encrypted text.
    $cipher    = (string) $session[G2ML_OLD_SOURCE_SESSION_KEY]['cipher'];
    $position  = 40;
    $changed   = 'A';
    if ($cipher[$position] === 'A')
    {
        $changed = 'B';
    }
    $session[G2ML_OLD_SOURCE_SESSION_KEY]['cipher'] = substr($cipher, 0, $position) . $changed . substr($cipher, $position + 1);

    // Altering the stored encrypted text must make the read fail.
    assert_false(g2ml_oldSourceSecretRead($session, $key, $now + 1, $reason), 'Tampered text is refused.');
});

// The secret must be wiped on request, leaving nothing to read.
test('old source: the secret is wiped on request and nothing is left to read', function (): void
{
    $session = ['other' => 'kept'];
    $now     = 1800000000;
    $key     = (string) g2ml_oldSourceSecretStore($session, G2ML_OLD_SOURCE_TEST_PASSWORD, $now);

    // Wipe the secret.
    g2ml_oldSourceSecretWipe($session);

    // The secret must be gone, other session values kept, and no secret held.
    assert_false(isset($session[G2ML_OLD_SOURCE_SESSION_KEY]));
    assert_same('kept', $session['other']);
    assert_false(g2ml_oldSourceSecretHeld($session, $now));

    // Reading after the wipe must say the secret is missing.
    $reason = '';
    assert_false(g2ml_oldSourceSecretRead($session, $key, $now, $reason));
    assert_same('secret_missing', $reason);

    g2ml_oldSourceSecretWipe($session); // Wiping twice is harmless.
    assert_true(true);
});

// The secret is forgotten at 60 minutes, and storing again replaces the old one.
test('old source: the secret is forgotten at 60 minutes, and storing again replaces the old one', function (): void
{
    $session = [];
    $now     = 1800000000;
    $key     = (string) g2ml_oldSourceSecretStore($session, G2ML_OLD_SOURCE_TEST_PASSWORD, $now);
    $reason  = '';

    // The secret must be held until 59 minutes 59 seconds, and gone at 60 minutes.
    assert_same(G2ML_OLD_SOURCE_TEST_PASSWORD, g2ml_oldSourceSecretRead($session, $key, $now + 3599, $reason), 'Still held at 59 minutes 59 seconds.');
    assert_false(g2ml_oldSourceSecretRead($session, $key, $now + 3600, $reason), 'Gone at 60 minutes.');
    assert_same('secret_expired', $reason);
    assert_false(isset($session[G2ML_OLD_SOURCE_SESSION_KEY]), 'Expiry wipes it.');

    // Store twice, and only the second key must work.
    $firstKey  = (string) g2ml_oldSourceSecretStore($session, 'first-invented-pass', $now);
    $secondKey = (string) g2ml_oldSourceSecretStore($session, 'second-invented-pass', $now);

    // The two keys must differ, and the first must no longer open it.
    assert_not_same($firstKey, $secondKey);
    assert_false(g2ml_oldSourceSecretRead($session, $firstKey, $now, $reason), 'The old key no longer opens it.');
    assert_same('second-invented-pass', g2ml_oldSourceSecretRead($session, $secondKey, $now, $reason));
});

// The key cookie must be secure, hidden from scripts, same-site and end with the browser.
test('old source: the key cookie is secure, hidden from scripts, same-site and ends with the browser', function (): void
{
    $options = g2ml_oldSourceCookieOptions('/setup');

    // The options must say a session cookie, on the given path, secure, hidden from scripts and strict.
    assert_same(0, $options['expires']);
    assert_same('/setup', $options['path']);
    assert_true($options['secure']);
    assert_true($options['httponly']);
    assert_same('Strict', $options['samesite']);

    // The wipe options must expire the cookie straight away and stay secure.
    $wipe = g2ml_oldSourceCookieWipeOptions('/setup');
    assert_same(1, $wipe['expires']);
    assert_true($wipe['secure']);
});

// ----------------------------------------------------------------------------
// The password never shows
// ----------------------------------------------------------------------------

// Every parameter that can hold a password must be marked as sensitive.
test('old source: every parameter that can hold a password is marked as sensitive', function (): void
{
    $functions = get_defined_functions()['user'];
    $checked   = 0;

    // Look at every function of the old source library.
    foreach ($functions as $name)
    {
        if (strpos($name, 'g2ml_oldsource') !== 0)
        {
            continue;
        }

        // Read the details of this function.
        $reflection = new ReflectionFunction($name);

        // Check each parameter whose name suggests a password or secret.
        foreach ($reflection->getParameters() as $parameter)
        {
            if (preg_match('/password|secret|plain/i', $parameter->getName()) !== 1)
            {
                continue;
            }

            // Count this parameter, which must carry the sensitive marker.
            $checked = $checked + 1;
            assert_true(count($parameter->getAttributes(\SensitiveParameter::class)) === 1, $name . '($' . $parameter->getName() . ') needs #[\\SensitiveParameter]');
        }
    }

    // At least three password parameters must have been found.
    assert_true($checked >= 3, 'Expected to find the password parameters, found ' . $checked);
});

// An error thrown inside a function that holds the password must not show it.
test('old source: an error thrown inside a function that holds the password does not show it', function (): void
{
    $previous = ini_set('zend.exception_ignore_args', '0');
    $notArray = 'oops';
    $trace    = '';

    try
    {
        // A wrong type for the first argument makes PHP throw a TypeError
        // whose trace would normally list every argument, password included.
        g2ml_oldSourceSecretStore($notArray, G2ML_OLD_SOURCE_TEST_PASSWORD, 1);
    }
    catch (TypeError $error)
    {
        $trace = $error->getTraceAsString() . $error->getMessage();

        // Collect the arguments of every frame of the error's trace.
        foreach ($error->getTrace() as $frame)
        {
            if (isset($frame['args']))
            {
                $trace = $trace . print_r($frame['args'], true);
            }
        }
    }

    // Put the old setting back.
    if ($previous !== false)
    {
        ini_set('zend.exception_ignore_args', $previous);
    }

    // The call must have thrown, and the password must not be in the trace.
    assert_true($trace !== '', 'The call should have thrown.');
    assert_false(strpos($trace, G2ML_OLD_SOURCE_TEST_PASSWORD) !== false, 'The password must not appear in the trace.');
});

// ----------------------------------------------------------------------------
// The file itself
// ----------------------------------------------------------------------------

// The library must hold no password text, no write statements and no shorthand.
test('old source: the library holds no password text, no write statements and no shorthand', function (): void
{
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/web/_functions/setup/old_source.php');

    // Check the library's source for each banned item.
    assert_false(strpos($source, '?:') !== false, 'No short ternary.');
    assert_false(strpos($source, '<?=') !== false, 'No short echo.');
    assert_false(strpos($source, 'INSERT INTO') !== false, 'No write statements.');
    assert_false(strpos($source, 'error_log(') !== false, 'Logging only through g2ml_serverLog().');
    assert_false(strpos($source, 'getMessage()') !== false && strpos($source, 'echo') !== false, 'No echoing of error text.');
});
