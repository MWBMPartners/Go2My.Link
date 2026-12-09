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
 * Go2My.Link — Reaching the old MWlink database from the install wizard (L3)
 * ============================================================================
 *
 * Work item L3 of docs/plans/2026-12-08-installer-live-import-from-old-database.md
 * (decision D-131). The wizard asks the owner how to reach the OLD database,
 * which may be on another server, and reads it. This file is the safe doorway
 * to that old database. It holds:
 *
 *   1. The rules for what the owner may type: server name, address, port,
 *      database name, user name and password. A form that connects wherever it
 *      is told could be used to probe computers inside the hosting company's
 *      private network ("server-side request forgery"), so a server name must
 *      be a plain public name and every address it turns into must be public.
 *   2. Connecting, with three choices for encryption on the way and time
 *      limits, and at most a few tries (counted in the session and in a file).
 *   3. The read-only guard: only SELECT, SHOW and SET SESSION statements are
 *      ever sent to the old database, and every read runs inside a read-only
 *      transaction, so even a user that is allowed to write cannot change it.
 *   4. Plain sentences for each error. The text the database sends back is
 *      NEVER shown, because it can carry the user name, the host or more.
 *   5. The secret store: the password lives through about 130 web requests,
 *      encrypted with a key held ONLY in a browser cookie, while the encrypted
 *      text is held only in the server-side session. Neither half alone is
 *      enough. It is wiped at the end, on cancel, on sign-out, when a step
 *      fails, and 60 minutes after it was typed.
 *
 * This file does NOT check who is asking (the wizard does that first), does not
 * read any table, and writes nothing anywhere except the session bag it is given
 * and the small attempts file.
 *
 * Every parameter that carries the password is marked #[\SensitiveParameter],
 * which hides its value from error traces.
 *
 * Dependencies: security.php (g2ml_encrypt, g2ml_decrypt), log_redaction.php
 *               (g2ml_serverLog).
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #383 (L3)
 * ============================================================================
 */

// Direct access guard: compare the real resolved paths (#198).
$g2mlGuardScriptPath = ''; // No script path yet.

if (isset($_SERVER['SCRIPT_FILENAME'])) // The server names the script being run.
{
    $g2mlGuardScriptPath = (string) $_SERVER['SCRIPT_FILENAME']; // Its path.
}

// https://www.php.net/manual/en/function.realpath.php
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__)) // This file was asked for itself.
{
    header('Location: https://go2my.link'); // Send the visitor to the site.
    exit; // Run nothing.
}

unset($g2mlGuardScriptPath); // Not needed again.

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'log_redaction.php'; // g2ml_serverLog().
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'security.php'; // g2ml_encrypt(), g2ml_decrypt().

/** Seconds to wait for the old server to answer a connection. */
const G2ML_OLD_SOURCE_CONNECT_SECONDS = 5;

/** Seconds to wait for each read from the old server. */
const G2ML_OLD_SOURCE_READ_SECONDS = 30;

/** Most connection tries in one wizard session within the window below. */
const G2ML_OLD_SOURCE_TRIES_PER_WINDOW = 10;

/** The window, in seconds, for the tries above (15 minutes). */
const G2ML_OLD_SOURCE_WINDOW_SECONDS = 900;

/** Most connection tries in one day, all sessions together. */
const G2ML_OLD_SOURCE_TRIES_PER_DAY = 30;

/** How long the password may be kept, in seconds (60 minutes). */
const G2ML_OLD_SOURCE_SECRET_SECONDS = 3600;

/** The name of the browser cookie that holds the key half of the secret. */
const G2ML_OLD_SOURCE_COOKIE_NAME = 'g2ml_old_source_key';

/** The session entry that holds the encrypted half of the secret. */
const G2ML_OLD_SOURCE_SESSION_KEY = 'g2ml_old_source_secret';

/** The session entry that holds the fingerprint of the settings of the last counted open. */
const G2ML_OLD_SOURCE_FINGERPRINT_KEY = 'g2ml_old_source_fingerprint';

/** The session entry that holds the times of recent connection tries. */
const G2ML_OLD_SOURCE_ATTEMPTS_KEY = 'g2ml_old_source_attempts';

/** Encryption choice: encrypted, the server's certificate is checked. The default. */
const G2ML_OLD_SOURCE_ENCRYPTION_VERIFY = 'verify';

/** Encryption choice: encrypted, the certificate is not checked. */
const G2ML_OLD_SOURCE_ENCRYPTION_NOVERIFY = 'noverify';

/** Encryption choice: not encrypted. Only with the private network tick. */
const G2ML_OLD_SOURCE_ENCRYPTION_NONE = 'none';

// ============================================================================
// 1. Plain sentences
// ============================================================================

/**
 * The plain sentence for one of this library's own rule codes.
 *
 * @param  string $code  A code such as 'host_localhost'.
 * @return string
 */
function g2ml_oldSourceRuleSentence(string $code): string
{
    $sentences = [
        'host_empty'          => 'Type the name of the old database server.',
        'host_too_long'       => 'That server name is too long.',
        'host_chars'          => 'A server name may only hold letters, numbers, dots and hyphens. Do not type a web address, a path, a user name, a port or a prefix.',
        'host_localhost'      => 'The server name "localhost" is not allowed here. Type the real name of the old server.',
        'host_numeric_form'   => 'That server name looks like a number written in an unusual way. Type the usual dotted form, or a proper host name.',
        'host_ipv6_only'      => 'That server name has only an IPv6 address. Only servers that also have an IPv4 address are supported here.',
        'host_not_found'      => 'That server name could not be looked up. Check the spelling.',
        'host_not_public'     => 'That server name points at a private or reserved address. Only public addresses are allowed, unless you tick that the old database is on this hosting\'s private network.',
        'port_invalid'        => 'The port must be 3306, or a number from 1024 to 65535.',
        'database_invalid'    => 'A database name may only hold letters, numbers, underscores, hyphens and dollar signs, up to 64 characters.',
        'user_invalid'        => 'A user name may only hold letters, numbers, underscores, dots, hyphens and dollar signs, up to 32 characters.',
        'password_invalid'    => 'Type the password for the old database user (up to 256 characters).',
        'encryption_invalid'  => 'Choose one of the three encryption settings.',
        'encryption_none_not_allowed' => 'An unencrypted connection is only offered when you tick that the old database is on this hosting\'s private network.',
        'too_many_tries'      => 'Too many connection tries. Wait a few minutes and try again.',
        'too_many_tries_day'  => 'Too many connection tries today. Try again tomorrow.',
        'not_encrypted'       => 'The old server did not set up an encrypted connection, so the connection was closed. Choose a different encryption setting only if you understand what it means.',
        'cannot_connect'      => 'The old server could not be reached.',
        'statement_refused'   => 'That request was refused, because only reading is allowed on the old database.',
        'no_read_only_transaction' => 'That request was refused, because it was not inside a read-only transaction.',
        'certificate_untrusted' => 'The old server\'s security certificate was not accepted: it is not trusted, or it does not match the name you typed. Safer fixes first: give the old server\'s certificate file; or type the name the certificate holds (not an IP address). Last resort, only if you trust the network between the two servers: choose "encrypted, certificate not checked". The data is still encrypted, but the old server\'s identity is not confirmed, so someone in between could read or change the traffic.',
        'no_encryption'       => 'The old server does not offer an encrypted connection. Ask for encryption to be turned on at the old server. Only if the old database is on this hosting\'s private network, tick that and choose "not encrypted" (the password and the data then cross the network readable).',
        'ca_not_found'        => 'This server has no list of trusted certificate authorities that can be found, so the old server\'s certificate cannot be checked. Safer fix first: give the old server\'s certificate file. Last resort, only if you trust the network between the two servers: choose "encrypted, certificate not checked". The data is still encrypted, but the old server\'s identity is not confirmed, so someone in between could read or change the traffic.',
        'ca_file_unreadable'  => 'The certificate file you gave cannot be read.',
        'settings_changed'    => 'The connection settings are not the ones used when the password was typed. Test the connection again and type the password.',
        'secret_missing'      => 'The old database password is no longer held. Type it again to carry on from where the copy stopped.',
        'secret_expired'      => 'The old database password was held for 60 minutes and has been forgotten. Type it again to carry on.',
    ];

    if (isset($sentences[$code]))
    {
        return $sentences[$code];
    }

    return 'The old database could not be used.';
}

/**
 * The plain sentence for a database error number. The text the database sent
 * is never used, because it can name the user, the host or more.
 *
 * @param  int $number  A MySQL or MariaDB error number (0 when none is known).
 * @return string
 */
function g2ml_oldSourceErrorSentence(int $number): string
{
    $sentences = [
        1044 => 'The user is not allowed to use that database.',
        1045 => 'The user name or password was not accepted by the old server.',
        1049 => 'The old server has no database with that name.',
        1130 => 'The old server does not allow connections from this server. Add this server to the old user\'s allowed hosts.',
        1142 => 'The user is not allowed to read that table.',
        1143 => 'The user is not allowed to read that column.',
        1146 => 'The old database has no table with that name.',
        1226 => 'The old user has reached a limit set on its account.',
        2002 => 'The old server could not be reached. Check the server name and port.',
        2003 => 'The old server could not be reached. Check the server name and port, and that it allows this server in.',
        2005 => 'That server name could not be found.',
        2006 => 'The old server closed the connection.',
        2013 => 'The connection to the old server was lost, or took too long.',
        2026 => 'The encrypted connection to the old server could not be set up.',
    ];

    if (isset($sentences[$number]))
    {
        return $sentences[$number] . ' (error ' . $number . ')';
    }

    if ($number === 0)
    {
        return 'The old database could not be used.';
    }

    return 'The old database could not be used. (error ' . $number . ')';
}

/**
 * Pull out the address the old server says it saw, from its "not allowed"
 * message (error 1130), so the owner can be told which address to allow. Only
 * a valid IP address or a plain host name is returned, never other text.
 *
 * @param  string $serverMessage  The text the server sent.
 * @return string                 The address, or '' when none is found.
 */
function g2ml_oldSourceSeenAddress(string $serverMessage): string
{
    $matches = [];

    if (preg_match('/^Host \'([0-9A-Za-z:.\-]{1,255})\' is not allowed/', $serverMessage, $matches) !== 1)
    {
        return '';
    }

    $found = $matches[1];

    if (filter_var($found, FILTER_VALIDATE_IP) !== false)
    {
        return $found;
    }

    if (preg_match('/^[A-Za-z0-9]([A-Za-z0-9.\-]*[A-Za-z0-9])?$/D', $found) === 1)
    {
        return $found;
    }

    return '';
}

// ============================================================================
// 2. The rules for what the owner types
// ============================================================================

/**
 * Whether a packed IP address (4 or 16 bytes) is inside a range.
 *
 * @param  string $packed    The address from inet_pton().
 * @param  string $baseText  The range's first address, written normally.
 * @param  int    $bits      How many leading bits must match.
 * @return bool
 */
function g2ml_oldSourceIpInRange(string $packed, string $baseText, int $bits): bool
{
    $base = inet_pton($baseText);

    if ($base === false || strlen($base) !== strlen($packed))
    {
        return false;
    }

    $wholeBytes = intdiv($bits, 8);

    if ($wholeBytes > 0)
    {
        if (substr($packed, 0, $wholeBytes) !== substr($base, 0, $wholeBytes))
        {
            return false;
        }
    }

    $leftOver = $bits % 8;

    if ($leftOver === 0)
    {
        return true;
    }

    $mask = (0xFF << (8 - $leftOver)) & 0xFF;

    return (ord($packed[$wholeBytes]) & $mask) === (ord($base[$wholeBytes]) & $mask);
}

/**
 * Whether an address is a public one that may be connected to.
 *
 * Refused: loopback, private ranges, link-local (which includes the cloud
 * servers' secret-settings address 169.254.169.254), the shared carrier range
 * 100.64.0.0/10, multicast, documentation and other reserved ranges, and the
 * IPv6 forms of all of these, including IPv4 addresses written inside IPv6
 * (mapped, NAT64 and 6to4 forms). Anything that cannot be read is refused.
 *
 * @param  string $address  An IPv4 or IPv6 address as text.
 * @return bool
 */
function g2ml_oldSourceIsPublicAddress(string $address): bool
{
    if (filter_var($address, FILTER_VALIDATE_IP) === false)
    {
        return false;
    }

    $packed = inet_pton($address);

    if ($packed === false)
    {
        return false;
    }

    if (strlen($packed) === 4)
    {
        return g2ml_oldSourceIsPublicIpv4($packed);
    }

    if (strlen($packed) !== 16)
    {
        return false;
    }

    // IPv4 written inside IPv6: judge the IPv4 part.
    if (g2ml_oldSourceIpInRange($packed, '::ffff:0:0', 96))
    {
        return g2ml_oldSourceIsPublicIpv4(substr($packed, 12, 4));
    }

    if (g2ml_oldSourceIpInRange($packed, '64:ff9b::', 96))
    {
        return g2ml_oldSourceIsPublicIpv4(substr($packed, 12, 4));
    }

    if (g2ml_oldSourceIpInRange($packed, '2002::', 16))
    {
        return g2ml_oldSourceIsPublicIpv4(substr($packed, 2, 4));
    }

    // Only global unicast (2000::/3) can be public.
    if (!g2ml_oldSourceIpInRange($packed, '2000::', 3))
    {
        return false;
    }

    $refused = [
        ['2001::', 32],      // Teredo tunnels.
        ['2001:2::', 48],    // Benchmarking.
        ['2001:10::', 28],   // Old ORCHID.
        ['2001:20::', 28],   // ORCHID v2.
        ['2001:db8::', 32],  // Documentation.
        ['3ffe::', 16],      // Old 6bone test network.
    ];

    foreach ($refused as $range)
    {
        if (g2ml_oldSourceIpInRange($packed, $range[0], $range[1]))
        {
            return false;
        }
    }

    return true;
}

/**
 * Whether a packed IPv4 address (4 bytes) is public.
 *
 * @param  string $packed
 * @return bool
 */
function g2ml_oldSourceIsPublicIpv4(string $packed): bool
{
    $refused = [
        ['0.0.0.0', 8],        // "This network".
        ['10.0.0.0', 8],       // Private.
        ['100.64.0.0', 10],    // Shared carrier range.
        ['127.0.0.0', 8],      // Loopback.
        ['169.254.0.0', 16],   // Link-local, including 169.254.169.254.
        ['172.16.0.0', 12],    // Private.
        ['192.0.0.0', 24],     // Protocol assignments.
        ['192.0.2.0', 24],     // Documentation.
        ['192.88.99.0', 24],   // Old 6to4 relay.
        ['192.168.0.0', 16],   // Private.
        ['198.18.0.0', 15],    // Benchmarking.
        ['198.51.100.0', 24],  // Documentation.
        ['203.0.113.0', 24],   // Documentation.
        ['224.0.0.0', 4],      // Multicast.
        ['240.0.0.0', 4],      // Reserved, and the broadcast address.
    ];

    foreach ($refused as $range)
    {
        if (g2ml_oldSourceIpInRange($packed, $range[0], $range[1]))
        {
            return false;
        }
    }

    return true;
}

/**
 * Check the shape of a server name or address typed by the owner. This does
 * not look anything up; see g2ml_oldSourceCheckAddress() for that.
 *
 * Allowed: a plain host name (letters, numbers, dots, hyphens) or an IPv4
 * address in the usual dotted form. Refused: anything with a slash, "@", ":"
 * (which also stops the "p:" prefix mysqli uses for long-lived connections),
 * spaces or non-ASCII letters; "localhost" (mysqli would then use a local
 * socket file); and numbers written in unusual ways such as 2130706433 or
 * 127.1, which the system would turn into an address.
 *
 * @param  string $host
 * @return array{ok: bool, code: string, message: string}
 */
function g2ml_oldSourceCheckHostName(string $host): array
{
    $code = g2ml_oldSourceHostNameProblem($host);

    if ($code === '')
    {
        return ['ok' => true, 'code' => '', 'message' => ''];
    }

    return ['ok' => false, 'code' => $code, 'message' => g2ml_oldSourceRuleSentence($code)];
}

/**
 * The code of the first problem with a server name, or '' when it is fine.
 *
 * @param  string $host
 * @return string
 */
function g2ml_oldSourceHostNameProblem(string $host): string
{
    if ($host === '')
    {
        return 'host_empty';
    }

    if (strlen($host) > 253)
    {
        return 'host_too_long';
    }

    if (preg_match('/^[A-Za-z0-9.\-]+$/D', $host) !== 1)
    {
        return 'host_chars';
    }

    $lower = strtolower($host);

    if ($lower === 'localhost' || substr($lower, -10) === '.localhost')
    {
        return 'host_localhost';
    }

    // A proper dotted IPv4 address is fine (its range is checked later).
    if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false)
    {
        return '';
    }

    $labels = explode('.', $lower);

    foreach ($labels as $label)
    {
        if ($label === '' || strlen($label) > 63)
        {
            return 'host_chars';
        }

        if ($label[0] === '-' || substr($label, -1) === '-')
        {
            return 'host_chars';
        }
    }

    // The last label of a real name is never a number or a hex number. A name
    // that ends that way is a number in disguise (for example 127.1).
    $lastLabel = $labels[count($labels) - 1];

    if (preg_match('/^[0-9]+$/D', $lastLabel) === 1 || preg_match('/^0x[0-9a-f]*$/D', $lastLabel) === 1)
    {
        return 'host_numeric_form';
    }

    return '';
}

/**
 * Look a server name up the way the connection will, and return every address
 * found, from two look-ups: the DNS look-up (IPv4 and IPv6), and the system's
 * own look-up (gethostbynamel), which is the path the database connection takes
 * and which also reads the computer's hosts file. Every address from both is
 * returned, so each can be checked.
 *
 * If the DNS look-up fails outright (rather than finding nothing), the answer
 * is empty, which makes the caller refuse the name. A failed IPv6 look-up is
 * not quietly treated as "IPv4 only". When only the system look-up fails and
 * DNS found only IPv6 addresses, those are returned, and the caller refuses
 * the name with the "IPv6 only" sentence (only servers with an IPv4 address
 * are supported).
 *
 * @param  string $host  A name that passed g2ml_oldSourceCheckHostName().
 * @return array<int, string>  The addresses; empty when refused or not found.
 */
function g2ml_oldSourceResolveHost(string $host): array
{
    $found = [];

    // Quiet any warning the look-ups raise; the empty answer says enough.
    set_error_handler(
        static function (): bool
        {
            return true;
        }
    );

    $records = dns_get_record($host, DNS_A | DNS_AAAA);
    $plain   = gethostbynamel($host);

    restore_error_handler();

    if ($records === false)
    {
        return [];
    }

    foreach ($records as $record)
    {
        if (isset($record['ip']))
        {
            $found[] = (string) $record['ip'];
        }

        if (isset($record['ipv6']))
        {
            $found[] = (string) $record['ipv6'];
        }
    }

    if ($plain === false)
    {
        // The system look-up failed. When DNS found only IPv6 addresses, hand
        // them back so the caller can say "IPv6 only"; any IPv4 address found
        // by DNS alone is a disagreement, and the name is refused.
        foreach ($found as $address)
        {
            if (strpos($address, ':') === false)
            {
                return [];
            }
        }

        return array_values(array_unique($found));
    }

    foreach ($plain as $address)
    {
        $found[] = (string) $address;
    }

    return array_values(array_unique($found));
}

/**
 * Check a server name AND every address it turns into.
 *
 * Every address must be public, unless the owner ticked that the old database
 * is on this hosting's private network ($privateNetworkAllowed), which lifts
 * the address rule only; the name rules still apply.
 *
 * What is left over: the name could point somewhere else between this check
 * and the connection ("DNS rebinding"). The plan accepts that, because only the
 * signed-in owner can use the form, tries are limited and ports are limited.
 *
 * @param  string        $host
 * @param  bool          $privateNetworkAllowed
 * @param  callable|null $resolver  Takes a name, returns a list of addresses
 *                                  (for tests). Default: a real look-up.
 * @return array{ok: bool, code: string, message: string, addresses: array<int, string>}
 */
function g2ml_oldSourceCheckAddress(string $host, bool $privateNetworkAllowed, ?callable $resolver = null): array
{
    $nameCheck = g2ml_oldSourceCheckHostName($host);

    if ($nameCheck['ok'] !== true)
    {
        return ['ok' => false, 'code' => $nameCheck['code'], 'message' => $nameCheck['message'], 'addresses' => []];
    }

    $addresses = [];

    if (filter_var($host, FILTER_VALIDATE_IP) !== false)
    {
        $addresses[] = $host;
    }
    else
    {
        if ($resolver === null)
        {
            $addresses = g2ml_oldSourceResolveHost($host);
        }
        else
        {
            $addresses = array_values($resolver($host));
        }
    }

    if (count($addresses) === 0)
    {
        return ['ok' => false, 'code' => 'host_not_found', 'message' => g2ml_oldSourceRuleSentence('host_not_found'), 'addresses' => []];
    }

    $hasIpv4 = false;

    foreach ($addresses as $address)
    {
        if (strpos((string) $address, ':') === false)
        {
            $hasIpv4 = true;
        }
    }

    if ($hasIpv4 !== true)
    {
        return ['ok' => false, 'code' => 'host_ipv6_only', 'message' => g2ml_oldSourceRuleSentence('host_ipv6_only'), 'addresses' => []];
    }

    if ($privateNetworkAllowed !== true)
    {
        foreach ($addresses as $address)
        {
            if (!g2ml_oldSourceIsPublicAddress((string) $address))
            {
                return ['ok' => false, 'code' => 'host_not_public', 'message' => g2ml_oldSourceRuleSentence('host_not_public'), 'addresses' => []];
            }
        }
    }

    return ['ok' => true, 'code' => '', 'message' => '', 'addresses' => $addresses];
}

/**
 * Check a port: 3306, or any from 1024 to 65535.
 *
 * @param  int|string $port  As typed.
 * @return int|false         The port as a number, or false when not allowed.
 */
function g2ml_oldSourceCheckPort(int|string $port): int|false
{
    if (is_string($port))
    {
        if (preg_match('/^[0-9]{1,5}$/D', $port) !== 1)
        {
            return false;
        }

        $port = (int) $port;
    }

    if ($port === 3306)
    {
        return 3306;
    }

    if ($port >= 1024 && $port <= 65535)
    {
        return $port;
    }

    return false;
}

/**
 * Whether a database name is acceptable: letters, numbers, underscore, hyphen
 * and dollar sign, 1 to 64 characters. (No dots, spaces or quotes.)
 *
 * @param  string $name
 * @return bool
 */
function g2ml_oldSourceCheckDatabaseName(string $name): bool
{
    return preg_match('/^[A-Za-z0-9_$\-]{1,64}$/D', $name) === 1;
}

/**
 * Whether a database user name is acceptable: letters, numbers, underscore,
 * dot, hyphen and dollar sign, 1 to 32 characters.
 *
 * @param  string $name
 * @return bool
 */
function g2ml_oldSourceCheckUserName(string $name): bool
{
    return preg_match('/^[A-Za-z0-9_.$\-]{1,32}$/D', $name) === 1;
}

/**
 * Whether a password is acceptable: 1 to 256 bytes and no zero byte. Any other
 * character is allowed.
 *
 * @param  string $password
 * @return bool
 */
function g2ml_oldSourceCheckPassword(#[\SensitiveParameter] string $password): bool
{
    if ($password === '' || strlen($password) > 256)
    {
        return false;
    }

    return strpos($password, "\0") === false;
}

/**
 * Check the whole form without touching the network (no look-up, no password).
 *
 * Keys read from $settings: host, port, database, user, encryption
 * ('verify', 'noverify' or 'none') and private_network (true or false).
 *
 * @param  array<string, mixed> $settings
 * @return array{ok: bool, errors: array<string, string>, port: int}
 *         errors: field name => rule code. port: the checked number (0 when bad).
 */
function g2ml_oldSourceCheckSettings(array $settings): array
{
    $errors  = [];
    $private = false;

    if (isset($settings['private_network']) && $settings['private_network'] === true)
    {
        $private = true;
    }

    $host = '';

    if (isset($settings['host']) && is_string($settings['host']))
    {
        $host = $settings['host'];
    }

    $hostCheck = g2ml_oldSourceCheckHostName($host);

    if ($hostCheck['ok'] !== true)
    {
        $errors['host'] = $hostCheck['code'];
    }

    $portNumber = 0;
    $portInput  = '';

    if (isset($settings['port']) && (is_int($settings['port']) || is_string($settings['port'])))
    {
        $portInput = $settings['port'];
    }

    $portChecked = g2ml_oldSourceCheckPort($portInput);

    if ($portChecked === false)
    {
        $errors['port'] = 'port_invalid';
    }
    else
    {
        $portNumber = $portChecked;
    }

    $database = '';

    if (isset($settings['database']) && is_string($settings['database']))
    {
        $database = $settings['database'];
    }

    if (!g2ml_oldSourceCheckDatabaseName($database))
    {
        $errors['database'] = 'database_invalid';
    }

    $user = '';

    if (isset($settings['user']) && is_string($settings['user']))
    {
        $user = $settings['user'];
    }

    if (!g2ml_oldSourceCheckUserName($user))
    {
        $errors['user'] = 'user_invalid';
    }

    $encryption = '';

    if (isset($settings['encryption']) && is_string($settings['encryption']))
    {
        $encryption = $settings['encryption'];
    }

    $known = [
        G2ML_OLD_SOURCE_ENCRYPTION_VERIFY,
        G2ML_OLD_SOURCE_ENCRYPTION_NOVERIFY,
        G2ML_OLD_SOURCE_ENCRYPTION_NONE,
    ];

    if (!in_array($encryption, $known, true))
    {
        $errors['encryption'] = 'encryption_invalid';
    }
    elseif ($encryption === G2ML_OLD_SOURCE_ENCRYPTION_NONE && $private !== true)
    {
        $errors['encryption'] = 'encryption_none_not_allowed';
    }

    return ['ok' => count($errors) === 0, 'errors' => $errors, 'port' => $portNumber];
}

/**
 * The facts about a connection that may be logged. Never the password, and the
 * user name is cut to its first letter.
 *
 * @param  array<string, mixed> $settings
 * @param  bool                 $encrypted  Whether encryption was really in use.
 * @return array<string, string>
 */
function g2ml_oldSourceLogFacts(array $settings, bool $encrypted): array
{
    $user = '';

    if (isset($settings['user']) && is_string($settings['user']))
    {
        $user = $settings['user'];
    }

    $maskedUser = '';

    if ($user !== '')
    {
        $maskedUser = substr($user, 0, 1) . '***';
    }

    $encryptionChoice = '';

    if (isset($settings['encryption']) && is_string($settings['encryption']))
    {
        $encryptionChoice = $settings['encryption'];
    }

    $encryptedText = 'no';

    if ($encrypted === true)
    {
        $encryptedText = 'yes';
    }

    $checkedText = 'no';

    if ($encryptionChoice === G2ML_OLD_SOURCE_ENCRYPTION_VERIFY)
    {
        $checkedText = 'yes';
    }

    $host = '';

    if (isset($settings['host']) && is_string($settings['host']))
    {
        $host = $settings['host'];
    }

    $port = '';

    if (isset($settings['port']) && (is_int($settings['port']) || is_string($settings['port'])))
    {
        $port = (string) $settings['port'];
    }

    $database = '';

    if (isset($settings['database']) && is_string($settings['database']))
    {
        $database = $settings['database'];
    }

    return [
        'host'                => $host,
        'port'                => $port,
        'database'            => $database,
        'user'                => $maskedUser,
        'encrypted'           => $encryptedText,
        'certificate_checked' => $checkedText,
    ];
}

// ============================================================================
// 3. Counting connection tries
// ============================================================================

/**
 * Count one connection try and say whether it may go ahead. At most 10 tries
 * per 15 minutes in one wizard session, and 30 a day in all (counted in a
 * file). The try is counted even when it is refused, so refusals cannot be
 * used to probe for free.
 *
 * @param  array<string, mixed> $session    The wizard's session bag.
 * @param  string               $dailyFile  Path of the small counting file.
 * @param  int                  $now        The time now (Unix seconds).
 * @return array{ok: bool, code: string, message: string}
 */
function g2ml_oldSourceCountTry(array &$session, string $dailyFile, int $now): array
{
    $recent = [];

    if (isset($session[G2ML_OLD_SOURCE_ATTEMPTS_KEY]) && is_array($session[G2ML_OLD_SOURCE_ATTEMPTS_KEY]))
    {
        foreach ($session[G2ML_OLD_SOURCE_ATTEMPTS_KEY] as $time)
        {
            if (is_int($time) && ($now - $time) < G2ML_OLD_SOURCE_WINDOW_SECONDS)
            {
                $recent[] = $time;
            }
        }
    }

    $recent[] = $now;
    $session[G2ML_OLD_SOURCE_ATTEMPTS_KEY] = $recent;

    if (count($recent) > G2ML_OLD_SOURCE_TRIES_PER_WINDOW)
    {
        return ['ok' => false, 'code' => 'too_many_tries', 'message' => g2ml_oldSourceRuleSentence('too_many_tries')];
    }

    $today = gmdate('Y-m-d', $now);
    $count = g2ml_oldSourceBumpDailyCount($dailyFile, $today);

    if ($count > G2ML_OLD_SOURCE_TRIES_PER_DAY)
    {
        return ['ok' => false, 'code' => 'too_many_tries_day', 'message' => g2ml_oldSourceRuleSentence('too_many_tries_day')];
    }

    return ['ok' => true, 'code' => '', 'message' => ''];
}

/**
 * Add one to today's count in the counting file, under a lock, and return the
 * new count. A new day starts again at one. When the file cannot be used the
 * count is the limit plus one, so a broken file stops tries rather than
 * allowing them without limit.
 *
 * @param  string $dailyFile
 * @param  string $today      The day as Y-m-d (UTC).
 * @return int
 */
function g2ml_oldSourceBumpDailyCount(string $dailyFile, string $today): int
{
    $failed = G2ML_OLD_SOURCE_TRIES_PER_DAY + 1;

    if (!is_dir(dirname($dailyFile)))
    {
        return $failed;
    }

    // Quiet the warning when the file cannot be opened; false says enough.
    set_error_handler(
        static function (): bool
        {
            return true;
        }
    );

    $handle = fopen($dailyFile, 'c+');

    restore_error_handler();

    if ($handle === false)
    {
        return $failed;
    }

    if (!flock($handle, LOCK_EX))
    {
        fclose($handle);

        return $failed;
    }

    $text    = stream_get_contents($handle);
    $stored  = [];
    $current = 0;

    if (is_string($text) && $text !== '')
    {
        $decoded = json_decode($text, true);

        if (is_array($decoded))
        {
            $stored = $decoded;
        }
    }

    if (isset($stored['day']) && $stored['day'] === $today && isset($stored['count']) && is_int($stored['count']))
    {
        $current = $stored['count'];
    }

    $current = $current + 1;

    $saved = ftruncate($handle, 0) && rewind($handle);

    if ($saved === true)
    {
        $encoded = (string) json_encode(['day' => $today, 'count' => $current]);
        $written = fwrite($handle, $encoded);
        $saved   = $written === strlen($encoded) && fflush($handle);
    }

    flock($handle, LOCK_UN);
    fclose($handle);

    if ($saved !== true)
    {
        return $failed;
    }

    return $current;
}

// ============================================================================
// 4. The read-only guard
// ============================================================================

/**
 * Take the quoted parts out of a statement (replacing each with a harmless
 * placeholder), so later checks look only at the statement's own words.
 * Understands '..', ".." and `..` with backslash escapes and doubled quotes.
 *
 * @param  string $sql
 * @return string|false  The statement with quoted parts removed, or false when
 *                       a quote is never closed.
 */
function g2ml_oldSourceStripQuoted(string $sql): string|false
{
    $length = strlen($sql);
    $out    = '';
    $index  = 0;

    while ($index < $length)
    {
        $char = $sql[$index];

        if ($char !== "'" && $char !== '"' && $char !== '`')
        {
            $out   = $out . $char;
            $index = $index + 1;

            continue;
        }

        $quote  = $char;
        $closed = false;
        $index  = $index + 1;

        while ($index < $length)
        {
            $inside = $sql[$index];

            if ($inside === '\\' && $quote !== '`')
            {
                $index = $index + 2;

                continue;
            }

            if ($inside === $quote)
            {
                if ($index + 1 < $length && $sql[$index + 1] === $quote)
                {
                    $index = $index + 2;

                    continue;
                }

                $closed = true;
                $index  = $index + 1;

                break;
            }

            $index = $index + 1;
        }

        if ($closed !== true)
        {
            return false;
        }

        if ($quote === '`')
        {
            $out = $out . ' G2MLBACKTICK '; // A quoted name: checked for a "(" after it.
        }
        else
        {
            $out = $out . ' Q ';
        }
    }

    return $out;
}

/**
 * Whether a statement may be sent to the old database. Only SELECT, SHOW and
 * SET SESSION are allowed.
 *
 * Also refused, in the statement's own words (quoted text is ignored): a second
 * statement (";"), any comment ("--", "#", "/*", which is also how code is
 * hidden), INTO (which writes files or variables), locking reads, and the
 * functions that sleep, take locks or read files. SET SESSION may not switch
 * the connection to read-write.
 *
 * This is a second defence. The first is that every read runs inside a
 * read-only transaction. A statement that is not "obviously only reading" is
 * refused; nothing is guessed.
 *
 * @param  string $sql
 * @return bool
 */
function g2ml_oldSourceStatementAllowed(string $sql): bool
{
    if (strpos($sql, "\0") !== false || strpos($sql, '\\') !== false)
    {
        return false; // No zero byte, and no backslash anywhere: values go through "?".
    }

    $stripped = g2ml_oldSourceStripQuoted($sql);

    if ($stripped === false)
    {
        return false;
    }

    $stripped = trim($stripped);

    if ($stripped === '')
    {
        return false;
    }

    if (strpos($stripped, ';') !== false || strpos($stripped, '#') !== false)
    {
        return false;
    }

    if (strpos($stripped, '--') !== false || strpos($stripped, '/*') !== false || strpos($stripped, '*/') !== false)
    {
        return false;
    }

    if (stripos($sql, 'G2MLBACKTICK') !== false)
    {
        return false; // The stripper's own marker may not appear in a statement.
    }

    $isSelect = preg_match('/^SELECT\b/i', $stripped) === 1;
    $isShow   = preg_match('/^SHOW\b/i', $stripped) === 1;

    if ($isSelect !== true && $isShow !== true)
    {
        // Only the two SET statements this library itself uses are allowed.
        $words = strtolower(preg_replace('/\s*=\s*/', '=', preg_replace('/\s+/', ' ', $sql) ?? '') ?? '');

        if ($words === "set session time_zone='+00:00'" || $words === 'set session transaction read only')
        {
            return true;
        }
    }

    if ($isSelect !== true && $isShow !== true)
    {
        return false;
    }

    if (preg_match('/\bINTO\b/i', $stripped) === 1)
    {
        return false;
    }

    if (preg_match('/\bFOR\s+(UPDATE|SHARE)\b|\bLOCK\s+IN\s+SHARE\s+MODE\b/i', $stripped) === 1)
    {
        return false;
    }

    $badFunctions = '/\b(SLEEP|BENCHMARK|GET_LOCK|RELEASE_LOCK|RELEASE_ALL_LOCKS|IS_FREE_LOCK|IS_USED_LOCK|LOAD_FILE|MASTER_POS_WAIT|SOURCE_POS_WAIT|WAIT_FOR_EXECUTED_GTID_SET)\s*\(/i';

    if (preg_match($badFunctions, $stripped) === 1)
    {
        return false;
    }

    // A quoted name followed by "(" is a function call written in quotes, for
    // example `SLEEP`(1), which would get past the word list above.
    if (preg_match('/G2MLBACKTICK\s*\(/', $stripped) === 1)
    {
        return false;
    }

    return true;
}

/**
 * Run one reading statement on the old database, through a prepared statement.
 * The statement is refused first when the guard does not allow it. Values are
 * always passed as data, never put into the text.
 *
 * @param  mysqli                $link
 * @param  string                $sql     Use ? for each value.
 * @param  array<int, mixed>     $values  Values for the ? marks, sent as text.
 * @return array{ok: bool, rows: array<int, array<string, mixed>>, number: int, code: string, message: string}
 */
function g2ml_oldSourceQuery(mysqli $link, string $sql, array $values = []): array
{
    if (!g2ml_oldSourceReadOnlyOpen($link, null))
    {
        return [
            'ok'      => false,
            'rows'    => [],
            'number'  => 0,
            'code'    => 'no_read_only_transaction',
            'message' => g2ml_oldSourceRuleSentence('no_read_only_transaction'),
        ];
    }

    return g2ml_oldSourceRunStatement($link, $sql, $values);
}

/**
 * Run one guarded statement without requiring a read-only transaction. Used
 * only by this library's own connection set-up, whose few statements are
 * allowed by the guard's exact list. Everything else goes through
 * g2ml_oldSourceQuery().
 *
 * @param  mysqli            $link
 * @param  string            $sql
 * @param  array<int, mixed> $values
 * @return array{ok: bool, rows: array<int, array<string, mixed>>, number: int, code: string, message: string}
 */
function g2ml_oldSourceRunStatement(mysqli $link, string $sql, array $values = []): array
{
    if (!g2ml_oldSourceStatementAllowed($sql))
    {
        return [
            'ok'      => false,
            'rows'    => [],
            'number'  => 0,
            'code'    => 'statement_refused',
            'message' => g2ml_oldSourceRuleSentence('statement_refused'),
        ];
    }

    $rows = [];

    try
    {
        $statement = $link->prepare($sql);

        if ($statement === false)
        {
            return g2ml_oldSourceQueryFailure($link->errno);
        }

        if (count($values) > 0)
        {
            $types  = str_repeat('s', count($values));
            $params = [];

            foreach ($values as $value)
            {
                $params[] = (string) $value;
            }

            $statement->bind_param($types, ...$params);
        }

        if ($statement->execute() !== true)
        {
            $number = $statement->errno;
            $statement->close();

            return g2ml_oldSourceQueryFailure($number);
        }

        $result = $statement->get_result();

        if ($result instanceof mysqli_result)
        {
            $row = $result->fetch_assoc();

            while ($row !== null && $row !== false)
            {
                $rows[] = $row;
                $row = $result->fetch_assoc();
            }

            $result->free();
        }

        $statement->close();
    }
    catch (mysqli_sql_exception $exception)
    {
        return g2ml_oldSourceQueryFailure((int) $exception->getCode());
    }

    return ['ok' => true, 'rows' => $rows, 'number' => 0, 'code' => '', 'message' => ''];
}

/**
 * The answer for a reading statement that failed. Only the number is kept.
 *
 * @param  int $number
 * @return array{ok: bool, rows: array<int, array<string, mixed>>, number: int, code: string, message: string}
 */
function g2ml_oldSourceQueryFailure(int $number): array
{
    return [
        'ok'      => false,
        'rows'    => [],
        'number'  => $number,
        'code'    => 'query_failed',
        'message' => g2ml_oldSourceErrorSentence($number),
    ];
}

/**
 * Remember, or ask, whether a read-only transaction is open on a connection.
 * Pass null to ask; pass true or false to set. Kept per connection object.
 *
 * For THIS FILE ONLY (g2ml_oldSourceReadOnly() sets it). It tracks what PHP
 * believes, not what the server knows: it is a guard against forgetting the
 * transaction, not proof of one. Nothing else may call it with true or false.
 *
 * @param  mysqli    $link
 * @param  bool|null $set
 * @return bool
 */
function g2ml_oldSourceReadOnlyOpen(mysqli $link, ?bool $set): bool
{
    static $open = [];

    $id = spl_object_id($link);

    if ($set === true)
    {
        $open[$id] = true;
    }
    elseif ($set === false)
    {
        unset($open[$id]);
    }

    return isset($open[$id]);
}

/**
 * Run some reading inside a read-only transaction on the old database, always
 * ending it by rolling back (nothing is ever kept). The old server refuses any
 * write inside such a transaction, whatever rights the user has.
 *
 * @param  mysqli   $link
 * @param  callable $work  Called with the link; its result is returned.
 * @return mixed           What $work returned, or false when the read-only
 *                         transaction could not be started.
 */
function g2ml_oldSourceReadOnly(mysqli $link, callable $work): mixed
{
    if (g2ml_oldSourceReadOnlyOpen($link, null))
    {
        return $work($link); // Already inside one: the outer call ends it.
    }

    try
    {
        if ($link->begin_transaction(MYSQLI_TRANS_START_READ_ONLY) !== true)
        {
            return false;
        }
    }
    catch (\Throwable $exception)
    {
        return false;
    }

    g2ml_oldSourceReadOnlyOpen($link, true);

    try
    {
        return $work($link);
    }
    finally
    {
        g2ml_oldSourceReadOnlyOpen($link, false);

        try
        {
            $link->rollback();
        }
        catch (\Throwable $exception)
        {
            // A link closed inside $work must not change what is returned.
            g2ml_serverLog('[Go2My.Link] old source: rollback of a read-only transaction failed (' . (int) $exception->getCode() . ').');
        }
    }
}

// ============================================================================
// 5. Connecting
// ============================================================================

/**
 * Connect to the old database.
 *
 * Order: the form is checked; this try is counted; the name is looked up and
 * every address checked; then the connection is made with the chosen
 * encryption, a 5 second connection limit and a 30 second read limit. After
 * connecting: the time zone is set to UTC, the character set to utf8mb4 and
 * the whole session to read-only, and (unless encryption was switched off) it
 * is confirmed that encryption is really in use.
 *
 * On failure no database text is returned, only a plain sentence and the error
 * number. The password is never part of any returned value.
 *
 * Optional setting 'ca_file': a path to a certificate authority file, used to
 * check the server's certificate when the system's own list is not enough.
 *
 * @param  array<string, mixed> $settings     As for g2ml_oldSourceCheckSettings().
 * @param  string               $password
 * @param  array<string, mixed> $session      The wizard's session bag (counts tries).
 * @param  string               $dailyFile    Path of the daily counting file.
 * @param  callable|null        $resolver     For tests: name => list of addresses.
 * @param  int|null             $now          For tests: the time now.
 * @return array{ok: bool, link: mysqli|null, code: string, number: int, message: string, encrypted: bool, seen_address: string, server_version: string}
 */
function g2ml_oldSourceOpen(array $settings, #[\SensitiveParameter] string $password, array &$session, string $dailyFile, ?callable $resolver = null, ?int $now = null): array
{
    $result = g2ml_oldSourceOpenInternal($settings, $password, $session, $dailyFile, $resolver, $now, true);

    if ($result['ok'] === true)
    {
        // Remember which settings were used by this typed-in, counted open, so
        // that a resume can be tied to them.
        $session[G2ML_OLD_SOURCE_FINGERPRINT_KEY] = g2ml_oldSourceFingerprint($settings);
    }
    else
    {
        // A failed counted open must not leave a held password tied to the
        // settings of an EARLIER open: forget the fingerprint, so a resume is
        // refused until a counted open succeeds again.
        unset($session[G2ML_OLD_SOURCE_FINGERPRINT_KEY]);
    }

    return $result;
}

/**
 * Carry on a copy: reconnect with the held password, without counting a try.
 *
 * It takes no password. It reads the held one itself (needs the cookie key,
 * and the secret must still be held and under 60 minutes old), and refuses
 * unless the settings are the very ones used at the last counted open (a
 * keyed fingerprint is compared; the settings themselves are never stored
 * here). The name and address check still runs.
 *
 * @param  array<string, mixed> $settings
 * @param  string|null          $cookieKey  The key cookie's value.
 * @param  array<string, mixed> $session
 * @param  callable|null        $resolver   For tests.
 * @param  int|null             $now        For tests.
 * @return array{ok: bool, link: mysqli|null, code: string, number: int, message: string, encrypted: bool, seen_address: string, server_version: string}
 */
function g2ml_oldSourceResume(array $settings, ?string $cookieKey, array &$session, ?callable $resolver = null, ?int $now = null): array
{
    $failure = [
        'ok'             => false,
        'link'           => null,
        'code'           => '',
        'number'         => 0,
        'message'        => '',
        'encrypted'      => false,
        'seen_address'   => '',
        'server_version' => '',
    ];

    $time = time();

    if ($now !== null)
    {
        $time = $now;
    }

    if (!g2ml_oldSourceSecretHeld($session, $time))
    {
        // Not held: say whether it ran out (and wipe it) or was never there.
        $why  = '';
        $read = g2ml_oldSourceSecretRead($session, $cookieKey, $time, $why);

        if ($read !== false || $why === '')
        {
            $why = 'secret_missing';
        }

        $failure['code']    = $why;
        $failure['message'] = g2ml_oldSourceRuleSentence($why);

        return $failure;
    }

    $expected = '';

    if (isset($session[G2ML_OLD_SOURCE_FINGERPRINT_KEY]) && is_string($session[G2ML_OLD_SOURCE_FINGERPRINT_KEY]))
    {
        $expected = $session[G2ML_OLD_SOURCE_FINGERPRINT_KEY];
    }

    $actual = g2ml_oldSourceFingerprint($settings);

    if ($expected === '' || $actual === '' || !hash_equals($expected, $actual))
    {
        $failure['code']    = 'settings_changed';
        $failure['message'] = g2ml_oldSourceRuleSentence('settings_changed');

        return $failure;
    }

    $reason   = '';
    $password = g2ml_oldSourceSecretRead($session, $cookieKey, $time, $reason);

    if ($password === false)
    {
        $failure['code']    = $reason;
        $failure['message'] = g2ml_oldSourceRuleSentence($reason);

        return $failure;
    }

    $dummyFile = '';

    return g2ml_oldSourceOpenInternal($settings, $password, $session, $dummyFile, $resolver, $time, false);
}

/**
 * A keyed fingerprint of the connection settings (host, port, user, database,
 * encryption, private network tick and certificate file). Never the settings
 * or the password themselves.
 *
 * @param  array<string, mixed> $settings
 * @return string  64 hex characters, or '' when no site key is available.
 */
function g2ml_oldSourceFingerprint(array $settings): string
{
    if (!defined('ENCRYPTION_SALT') || ENCRYPTION_SALT === '')
    {
        return '';
    }

    $parts = [];

    foreach (['host', 'port', 'user', 'database', 'encryption', 'private_network', 'ca_file'] as $name)
    {
        $value = '';

        if (isset($settings[$name]) && (is_string($settings[$name]) || is_int($settings[$name]) || is_bool($settings[$name])))
        {
            $value = (string) $settings[$name];
        }

        $parts[] = $value;
    }

    return hash_hmac('sha256', implode("\n", $parts), ENCRYPTION_SALT . 'old-source-settings');
}

/**
 * The shared opening code for the counted and the resumed open. Use
 * g2ml_oldSourceOpen() or g2ml_oldSourceResume(); do not call this directly.
 *
 * @param  array<string, mixed> $settings
 * @param  string               $password
 * @param  array<string, mixed> $session
 * @param  string               $dailyFile
 * @param  callable|null        $resolver
 * @param  int|null             $now
 * @param  bool                 $countThisTry
 * @return array{ok: bool, link: mysqli|null, code: string, number: int, message: string, encrypted: bool, seen_address: string, server_version: string}
 */
function g2ml_oldSourceOpenInternal(array $settings, #[\SensitiveParameter] string $password, array &$session, string $dailyFile, ?callable $resolver, ?int $now, bool $countThisTry): array
{
    $failure = [
        'ok'             => false,
        'link'           => null,
        'code'           => '',
        'number'         => 0,
        'message'        => '',
        'encrypted'      => false,
        'seen_address'   => '',
        'server_version' => '',
    ];

    $checked = g2ml_oldSourceCheckSettings($settings);

    if ($checked['ok'] !== true)
    {
        $fields = array_keys($checked['errors']);
        $first  = $checked['errors'][$fields[0]];

        $failure['code']    = $first;
        $failure['message'] = g2ml_oldSourceRuleSentence($first);

        return $failure;
    }

    if (!g2ml_oldSourceCheckPassword($password))
    {
        $failure['code']    = 'password_invalid';
        $failure['message'] = g2ml_oldSourceRuleSentence('password_invalid');

        return $failure;
    }

    $time = time();

    if ($now !== null)
    {
        $time = $now;
    }

    // Only a try made from typed input counts towards the limits. A copy that
    // carries on with the held password and unchanged settings reconnects
    // about 130 times, and must not use the limit up. The name and address
    // check below still runs on every connection.
    if ($countThisTry === true)
    {
        $counted = g2ml_oldSourceCountTry($session, $dailyFile, $time);

        if ($counted['ok'] !== true)
        {
            $failure['code']    = $counted['code'];
            $failure['message'] = $counted['message'];

            return $failure;
        }
    }

    $private = false;

    if (isset($settings['private_network']) && $settings['private_network'] === true)
    {
        $private = true;
    }

    $address = g2ml_oldSourceCheckAddress((string) $settings['host'], $private, $resolver);

    if ($address['ok'] !== true)
    {
        $failure['code']    = $address['code'];
        $failure['message'] = $address['message'];

        return $failure;
    }

    // Make the database library throw instead of printing warnings while we
    // connect, and put the setting back to what it was afterwards (the
    // installer relies on quiet "false" answers elsewhere).
    $driver  = new mysqli_driver();
    $oldMode = $driver->report_mode;

    $driver->report_mode = MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT;

    try
    {
        return g2ml_oldSourceConnectNow($settings, $password, $checked['port'], $failure);
    }
    finally
    {
        $driver->report_mode = $oldMode;
    }
}

/**
 * Decide, from the text the database driver gave, which of a few fixed
 * problems a failed encrypted connection is. The text is ONLY used to choose;
 * it is never returned or shown.
 *
 * @param  string $driverText  The driver's exception text plus any warnings it printed.
 * @return string  'certificate', 'no_encryption', or '' when it is neither.
 */
function g2ml_oldSourceConnectProblemKind(string $driverText): string
{
    if (preg_match('/certificate|did not match|subjectaltname|self.signed|verify failed|unable to get local issuer/i', $driverText) === 1)
    {
        return 'certificate';
    }

    if (preg_match('/(does not|doesn\'t|not) (support|offer|have)[^.]{0,20}(ssl|tls|encrypt)|ssl[^.]{0,30}(not supported|not available|disabled)|server does not support|no ssl/i', $driverText) === 1)
    {
        return 'no_encryption';
    }

    return '';
}

/**
 * The failure answer for a failed connection. The driver's text only chooses
 * between fixed sentences.
 *
 * @param  array<string, mixed> $failure
 * @param  int                  $number      The error number.
 * @param  string               $driverText  The driver's text (never returned).
 * @param  string               $encryption  The encryption setting in use.
 * @return array<string, mixed>
 */
function g2ml_oldSourceConnectFailure(array $failure, int $number, string $driverText, string $encryption): array
{
    $failure['code']    = 'cannot_connect';
    $failure['number']  = $number;
    $failure['message'] = g2ml_oldSourceErrorSentence($number);

    if ($encryption !== G2ML_OLD_SOURCE_ENCRYPTION_NONE)
    {
        $kind = g2ml_oldSourceConnectProblemKind($driverText);

        if ($kind === 'certificate' && $encryption === G2ML_OLD_SOURCE_ENCRYPTION_VERIFY)
        {
            $failure['code']    = 'certificate_untrusted';
            $failure['message'] = g2ml_oldSourceRuleSentence('certificate_untrusted') . ' (error ' . $number . ')';
        }
        elseif ($kind === '' && $number === 2006)
        {
            $failure['message'] = $failure['message'] . ' With encryption asked for, this can also mean the old server does not offer encryption: ask for encryption to be turned on there.';
        }
        elseif ($kind === 'no_encryption')
        {
            $failure['code']    = 'no_encryption';
            $failure['message'] = g2ml_oldSourceRuleSentence('no_encryption') . ' (error ' . $number . ')';
        }
    }

    return $failure;
}

/**
 * Find a list of trusted certificate authorities on this server: the file or
 * folder OpenSSL itself uses, then a few well-known places. PHP's database
 * driver (mysqlnd) does NOT check a server certificate unless a certificate
 * authority file or folder is also given, so "verify" needs one.
 *
 * @param  array<int, string> $extraFiles  Extra file paths to try (for tests).
 * @return array{file: string, dir: string}  Empty strings when none is found.
 */
function g2ml_oldSourceSystemCaLocations(array $extraFiles = []): array
{
    $files = $extraFiles;
    $dirs  = [];
    $found = openssl_get_cert_locations();

    if (isset($found['default_cert_file']) && is_string($found['default_cert_file']))
    {
        $files[] = $found['default_cert_file'];
    }

    if (isset($found['default_cert_dir']) && is_string($found['default_cert_dir']))
    {
        $dirs[] = $found['default_cert_dir'];
    }

    $files[] = '/etc/ssl/certs/ca-certificates.crt';
    $files[] = '/etc/pki/tls/certs/ca-bundle.crt';
    $files[] = '/etc/ssl/cert.pem';
    $files[] = '/etc/ssl/ca-bundle.pem';
    $dirs[]  = '/etc/ssl/certs';

    foreach ($files as $file)
    {
        if ($file !== '' && is_file($file) && is_readable($file) && filesize($file) > 0)
        {
            return ['file' => $file, 'dir' => ''];
        }
    }

    foreach ($dirs as $dir)
    {
        if ($dir !== '' && is_dir($dir) && is_readable($dir))
        {
            $entries = scandir($dir);

            if (is_array($entries) && count($entries) > 2)
            {
                return ['file' => '', 'dir' => $dir];
            }
        }
    }

    return ['file' => '', 'dir' => ''];
}

/**
 * Set up certificate checking on a connection that is not yet open: the given
 * certificate authority file, or else the system's list. The driver (mysqlnd)
 * checks nothing unless one of these is set.
 *
 * @param  mysqli $link    From mysqli_init(), not yet connected.
 * @param  string $caFile  A certificate authority file, or '' for the system's.
 * @return string  '' when set up; 'ca_file_unreadable' or 'ca_not_found' when
 *                 checking cannot be done (the caller must then refuse).
 */
function g2ml_oldSourceApplyVerify(mysqli $link, string $caFile): string
{
    if ($caFile !== '')
    {
        if (!is_readable($caFile))
        {
            return 'ca_file_unreadable';
        }

        $link->ssl_set(null, null, $caFile, null, null);

        return '';
    }

    $locations = g2ml_oldSourceSystemCaLocations();

    if ($locations['file'] === '' && $locations['dir'] === '')
    {
        return 'ca_not_found';
    }

    $systemFile = null;
    $systemDir  = null;

    if ($locations['file'] !== '')
    {
        $systemFile = $locations['file'];
    }

    if ($locations['dir'] !== '')
    {
        $systemDir = $locations['dir'];
    }

    $link->ssl_set(null, null, $systemFile, $systemDir, null);

    return '';
}

/**
 * Open an ENCRYPTED, certificate-CHECKED connection to any database server,
 * for example the NEW server in the command-line route. It is not for the old
 * server: it does no host-name or address check, counts no tries, and does not
 * make the session read-only (the caller may need to write).
 *
 * Same refusals as for the old server: no certificate list or an unreadable
 * certificate file is refused ('ca_not_found', 'ca_file_unreadable'), and the
 * connection is closed with 'not_encrypted' unless the server reports a cipher
 * in use. The time limits are the same (5 seconds to connect, 30 per read).
 * Only plain sentences are returned; the driver's text and the password never
 * are. The database library's report mode is put back afterwards.
 *
 * @param  string $host      Server name.
 * @param  int    $port
 * @param  string $user
 * @param  string $password
 * @param  string $database  Database to select ('' for none).
 * @param  string $caFile    A certificate authority file, or '' for the system's list.
 * @return array{ok: bool, link: mysqli|null, code: string, number: int, message: string, encrypted: bool, server_version: string}
 */
function g2ml_oldSourceOpenEncrypted(string $host, int $port, string $user, #[\SensitiveParameter] string $password, string $database, string $caFile = ''): array
{
    $failure = [
        'ok'             => false,
        'link'           => null,
        'code'           => 'cannot_connect',
        'number'         => 0,
        'message'        => g2ml_oldSourceRuleSentence('cannot_connect'),
        'encrypted'      => false,
        'server_version' => '',
    ];

    $driver  = new mysqli_driver();
    $oldMode = $driver->report_mode;

    $driver->report_mode = MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT;

    $caught    = '';
    $handlerOn = false;
    $link      = mysqli_init();

    if ($link === false)
    {
        $driver->report_mode = $oldMode;

        return $failure;
    }

    try
    {
        $link->options(MYSQLI_OPT_CONNECT_TIMEOUT, G2ML_OLD_SOURCE_CONNECT_SECONDS);
        $link->options(MYSQLI_OPT_READ_TIMEOUT, G2ML_OLD_SOURCE_READ_SECONDS);
        $link->options(MYSQLI_OPT_SSL_VERIFY_SERVER_CERT, true);

        $problem = g2ml_oldSourceApplyVerify($link, $caFile);

        if ($problem !== '')
        {
            $failure['code']    = $problem;
            $failure['message'] = g2ml_oldSourceRuleSentence($problem);

            return $failure;
        }

        $handlerOn = true;

        set_error_handler(
            static function (int $level, string $text) use (&$caught): bool
            {
                $caught = $caught . ' ' . $text;

                return true;
            }
        );

        $link->real_connect($host, $user, $password, $database, $port, null, MYSQLI_CLIENT_SSL);
        $link->set_charset('utf8mb4');

        $cipher = $link->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
        $row    = [];

        if ($cipher instanceof mysqli_result)
        {
            $fetched = $cipher->fetch_row();

            if (is_array($fetched))
            {
                $row = $fetched;
            }

            $cipher->free();
        }

        if (!isset($row[1]) || !is_string($row[1]) || $row[1] === '')
        {
            $link->close();
            $failure['code']    = 'not_encrypted';
            $failure['number']  = 2026;
            $failure['message'] = g2ml_oldSourceRuleSentence('not_encrypted');

            return $failure;
        }

        return [
            'ok'             => true,
            'link'           => $link,
            'code'           => '',
            'number'         => 0,
            'message'        => '',
            'encrypted'      => true,
            'server_version' => (string) $link->server_info,
        ];
    }
    catch (mysqli_sql_exception $exception)
    {
        $number = (int) $exception->getCode();
        $result = g2ml_oldSourceConnectFailure($failure, $number, $exception->getMessage() . ' ' . $caught, G2ML_OLD_SOURCE_ENCRYPTION_VERIFY);

        return $result;
    }
    finally
    {
        if ($handlerOn === true)
        {
            restore_error_handler();
        }

        $driver->report_mode = $oldMode;
    }
}

/**
 * Make the connection itself, once the form, the tries and the address have
 * been checked. The caller has already made the library throw on errors.
 *
 * @param  array<string, mixed> $settings
 * @param  string               $password
 * @param  int                  $port
 * @param  array<string, mixed> $failure   The failure answer to fill in on error.
 * @return array<string, mixed>
 */
function g2ml_oldSourceConnectNow(array $settings, #[\SensitiveParameter] string $password, int $port, array $failure): array
{
    $encryption = (string) $settings['encryption'];
    $flags      = 0;

    if ($encryption === G2ML_OLD_SOURCE_ENCRYPTION_VERIFY)
    {
        $flags = MYSQLI_CLIENT_SSL;
    }
    elseif ($encryption === G2ML_OLD_SOURCE_ENCRYPTION_NOVERIFY)
    {
        $flags = MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_DONT_VERIFY_SERVER_CERT;
    }

    $link = mysqli_init();

    if ($link === false)
    {
        $failure['code']    = 'cannot_connect';
        $failure['message'] = g2ml_oldSourceRuleSentence('cannot_connect');

        return $failure;
    }

    $caught    = '';
    $handlerOn = false;

    try
    {
        $link->options(MYSQLI_OPT_CONNECT_TIMEOUT, G2ML_OLD_SOURCE_CONNECT_SECONDS);
        $link->options(MYSQLI_OPT_READ_TIMEOUT, G2ML_OLD_SOURCE_READ_SECONDS);

        if ($encryption === G2ML_OLD_SOURCE_ENCRYPTION_VERIFY)
        {
            $link->options(MYSQLI_OPT_SSL_VERIFY_SERVER_CERT, true);

            // The driver checks nothing unless a certificate authority file or
            // folder is set (see g2ml_oldSourceApplyVerify()). If none can be
            // found (a host with no list of authorities), "verify" is refused
            // rather than quietly accepting any certificate.
            $caFileGiven = '';

            if (isset($settings['ca_file']) && is_string($settings['ca_file']))
            {
                $caFileGiven = $settings['ca_file'];
            }

            $caProblem = g2ml_oldSourceApplyVerify($link, $caFileGiven);

            if ($caProblem !== '')
            {
                $failure['code']    = $caProblem;
                $failure['message'] = g2ml_oldSourceRuleSentence($caProblem);

                return $failure;
            }
        }

        // The driver prints warnings of its own on a failed encrypted
        // connection (for example about the certificate name). Catch them so
        // they never reach the page; they are only used to pick a sentence.
        $handlerOn = true;

        set_error_handler(
            static function (int $level, string $text) use (&$caught): bool
            {
                $caught = $caught . ' ' . $text;

                return true;
            }
        );

        $link->real_connect(
            (string) $settings['host'],
            (string) $settings['user'],
            $password,
            (string) $settings['database'],
            $port,
            null,
            $flags
        );
    }
    catch (mysqli_sql_exception $exception)
    {
        $number  = (int) $exception->getCode();
        $failure = g2ml_oldSourceConnectFailure($failure, $number, $exception->getMessage() . ' ' . $caught, $encryption);

        $failure['seen_address'] = '';

        if ($number === 1130)
        {
            $failure['seen_address'] = g2ml_oldSourceSeenAddress($exception->getMessage());
        }

        return $failure;
    }
    finally
    {
        if ($handlerOn === true)
        {
            restore_error_handler();
        }
    }

    return g2ml_oldSourceFinishConnect($link, $encryption, $failure);
}

/**
 * Set up a fresh connection (UTC, utf8mb4, read-only) and confirm encryption.
 *
 * @param  mysqli                $link
 * @param  string                $encryption  The chosen encryption setting.
 * @param  array<string, mixed>  $failure     The failure answer to fill in on error.
 * @return array<string, mixed>
 */
function g2ml_oldSourceFinishConnect(mysqli $link, string $encryption, array $failure): array
{
    $setup = [
        "SET SESSION time_zone = '+00:00'",
        'SET SESSION TRANSACTION READ ONLY',
    ];

    foreach ($setup as $statement)
    {
        $done = g2ml_oldSourceRunStatement($link, $statement);

        if ($done['ok'] !== true)
        {
            $link->close();
            $failure['code']    = $done['code'];
            $failure['number']  = $done['number'];
            $failure['message'] = $done['message'];

            return $failure;
        }
    }

    try
    {
        if ($link->set_charset('utf8mb4') !== true)
        {
            $link->close();
            $failure['code']    = 'cannot_connect';
            $failure['message'] = g2ml_oldSourceRuleSentence('cannot_connect');

            return $failure;
        }
    }
    catch (mysqli_sql_exception $exception)
    {
        $link->close();
        $failure['code']    = 'cannot_connect';
        $failure['number']  = (int) $exception->getCode();
        $failure['message'] = g2ml_oldSourceErrorSentence($failure['number']);

        return $failure;
    }

    $encrypted = false;
    $cipher    = g2ml_oldSourceRunStatement($link, "SHOW SESSION STATUS LIKE 'Ssl_cipher'");

    if ($cipher['ok'] === true && count($cipher['rows']) > 0)
    {
        $values = array_values($cipher['rows'][0]);

        if (isset($values[1]) && is_string($values[1]) && $values[1] !== '')
        {
            $encrypted = true;
        }
    }

    if ($encryption !== G2ML_OLD_SOURCE_ENCRYPTION_NONE && $encrypted !== true)
    {
        $link->close();
        $failure['code']    = 'not_encrypted';
        $failure['number']  = 2026;
        $failure['message'] = g2ml_oldSourceRuleSentence('not_encrypted');

        return $failure;
    }

    return [
        'ok'             => true,
        'link'           => $link,
        'code'           => '',
        'number'         => 0,
        'message'        => '',
        'encrypted'      => $encrypted,
        'seen_address'   => '',
        'server_version' => (string) $link->server_info,
    ];
}

// ============================================================================
// 6. The split-key secret store
// ============================================================================

/**
 * Keep the old database password for the length of the run, in two halves.
 *
 * A new random key is made. The password is encrypted with it (AES-256-GCM,
 * through g2ml_encrypt()) and ONLY the encrypted text goes into the session
 * bag. The key is returned, and the caller must send it to the browser ONLY as
 * the cookie described by g2ml_oldSourceCookieOptions(). Someone who reads the
 * session files has no key; someone who steals the cookie has no password.
 *
 * Any earlier secret in the bag is replaced.
 *
 * @param  array<string, mixed> $session   The wizard's session bag.
 * @param  string               $password
 * @param  int                  $now       The time now (Unix seconds).
 * @return string|false  The key (64 hex characters) for the cookie, or false
 *                       when the password could not be encrypted.
 */
function g2ml_oldSourceSecretStore(array &$session, #[\SensitiveParameter] string $password, int $now): string|false
{
    // Replace any earlier secret, but KEEP the settings fingerprint: it belongs
    // to the last counted open, which may have come just before this call. So
    // "open, then store" and "store, then open" both leave a resume possible.
    // (A wipe, at the end, on cancel or on failure, still forgets both.)
    unset($session[G2ML_OLD_SOURCE_SESSION_KEY]);

    $key        = bin2hex(random_bytes(32));
    $ciphertext = g2ml_encrypt($password, $key);

    if ($ciphertext === false)
    {
        return false;
    }

    $session[G2ML_OLD_SOURCE_SESSION_KEY] = [
        'cipher' => $ciphertext,
        'stored' => $now,
    ];

    return $key;
}

/**
 * Get the password back, given the key from the browser's cookie.
 *
 * Returns false (and says why in $reason) when nothing is held, when it is
 * older than 60 minutes (it is then wiped), when no key was sent, when the key
 * is the wrong shape or wrong, or when the stored text was tampered with. A
 * wrong key does not wipe the store.
 *
 * @param  array<string, mixed> $session
 * @param  string|null          $cookieKey  The cookie's value, or null if absent.
 * @param  int                  $now
 * @param  string               $reason     Set to a rule code on failure, '' on success.
 * @return string|false
 */
function g2ml_oldSourceSecretRead(#[\SensitiveParameter] array &$session, #[\SensitiveParameter] ?string $cookieKey, int $now, string &$reason): string|false
{
    $reason = '';

    if (!isset($session[G2ML_OLD_SOURCE_SESSION_KEY]) || !is_array($session[G2ML_OLD_SOURCE_SESSION_KEY]))
    {
        $reason = 'secret_missing';

        return false;
    }

    $held = $session[G2ML_OLD_SOURCE_SESSION_KEY];

    if (!isset($held['cipher'], $held['stored']) || !is_string($held['cipher']) || !is_int($held['stored']))
    {
        g2ml_oldSourceSecretWipe($session);
        $reason = 'secret_missing';

        return false;
    }

    $age = $now - $held['stored'];

    if ($age >= G2ML_OLD_SOURCE_SECRET_SECONDS || $age < 0)
    {
        g2ml_oldSourceSecretWipe($session);
        $reason = 'secret_expired';

        return false;
    }

    if ($cookieKey === null || preg_match('/^[0-9a-f]{64}$/D', $cookieKey) !== 1)
    {
        $reason = 'secret_missing';

        return false;
    }

    $password = g2ml_decrypt($held['cipher'], $cookieKey);

    if ($password === false)
    {
        $reason = 'secret_missing';

        return false;
    }

    return $password;
}

/**
 * Forget the held password. Call this at the end of the stage, on cancel, on
 * sign-out, when a step fails and needs the owner, and when expired. A request
 * merely cut off by the time limit does NOT wipe it.
 *
 * @param  array<string, mixed> $session
 * @return void
 */
function g2ml_oldSourceSecretWipe(array &$session): void
{
    if (isset($session[G2ML_OLD_SOURCE_SESSION_KEY]))
    {
        // Remove the entry. (PHP cannot scrub memory; the encrypted text is
        // useless without the key, which is never stored here.)
        unset($session[G2ML_OLD_SOURCE_SESSION_KEY]);
    }

    unset($session[G2ML_OLD_SOURCE_FINGERPRINT_KEY]);
}

/**
 * Whether a password is currently held (and not older than 60 minutes). It
 * does not need the key and does not decrypt anything.
 *
 * @param  array<string, mixed> $session
 * @param  int                  $now
 * @return bool
 */
function g2ml_oldSourceSecretHeld(array $session, int $now): bool
{
    if (!isset($session[G2ML_OLD_SOURCE_SESSION_KEY]) || !is_array($session[G2ML_OLD_SOURCE_SESSION_KEY]))
    {
        return false;
    }

    $held = $session[G2ML_OLD_SOURCE_SESSION_KEY];

    if (!isset($held['stored']) || !is_int($held['stored']))
    {
        return false;
    }

    $age = $now - $held['stored'];

    return $age >= 0 && $age < G2ML_OLD_SOURCE_SECRET_SECONDS;
}

/**
 * The cookie settings for the key half of the secret: only over HTTPS, not
 * readable by scripts, sent only to the wizard's own pages and only from the
 * site itself, and gone when the browser closes (no expiry set).
 *
 * @param  string $path  The wizard's own web path, for example '/setup'.
 * @return array{expires: int, path: string, secure: bool, httponly: bool, samesite: string}
 */
function g2ml_oldSourceCookieOptions(string $path): array
{
    return [
        'expires'  => 0,
        'path'     => $path,
        'secure'   => true,
        'httponly' => true,
        'samesite' => 'Strict',
    ];
}

/**
 * The options that make the browser drop the key cookie at once.
 *
 * @param  string $path
 * @return array{expires: int, path: string, secure: bool, httponly: bool, samesite: string}
 */
function g2ml_oldSourceCookieWipeOptions(string $path): array
{
    $options            = g2ml_oldSourceCookieOptions($path);
    $options['expires'] = 1;

    return $options;
}
