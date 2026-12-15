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

    // A known code gets its own sentence.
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

    // A known error number gets its sentence, with the number added so support can look it up.
    if (isset($sentences[$number]))
    {
        return $sentences[$number] . ' (error ' . $number . ')';
    }

    // Number 0 means no error number is known, so give the general sentence without a number.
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

    // Look for the address the server names, in the form the "not allowed" message uses. Nothing found means no address.
    if (preg_match('/^Host \'([0-9A-Za-z:.\-]{1,255})\' is not allowed/', $serverMessage, $matches) !== 1)
    {
        return '';
    }

    // The address or host name the server named.
    $found = $matches[1];

    // A valid IP address is safe to return.
    if (filter_var($found, FILTER_VALIDATE_IP) !== false)
    {
        return $found;
    }

    // A plain host name (letters, digits, dots and hyphens, not starting or ending with a dot or hyphen) is safe to return too.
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

    // The range could not be read, or it is a different kind of address (IPv4 against IPv6), so it cannot match.
    if ($base === false || strlen($base) !== strlen($packed))
    {
        return false;
    }

    // How many whole bytes the range fixes.
    $wholeBytes = intdiv($bits, 8);

    // If any whole bytes are fixed, they must match exactly.
    if ($wholeBytes > 0)
    {
        if (substr($packed, 0, $wholeBytes) !== substr($base, 0, $wholeBytes))
        {
            return false;
        }
    }

    // How many bits are left over after the whole bytes.
    $leftOver = $bits % 8;

    // No bits left over, so the whole bytes already matched.
    if ($leftOver === 0)
    {
        return true;
    }

    // A mask with the leftover leading bits set, to compare only those bits of the next byte.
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

    // Turn the address text into its packed bytes (4 for IPv4, 16 for IPv6).
    $packed = inet_pton($address);

    // A packed form that cannot be made means the address cannot be judged, so refuse it.
    if ($packed === false)
    {
        return false;
    }

    // Four bytes is an IPv4 address, judged by its own list of ranges.
    if (strlen($packed) === 4)
    {
        return g2ml_oldSourceIsPublicIpv4($packed);
    }

    // Anything that is not 4 or 16 bytes cannot be an address, so refuse it.
    if (strlen($packed) !== 16)
    {
        return false;
    }

    // IPv4 written inside IPv6: judge the IPv4 part.
    if (g2ml_oldSourceIpInRange($packed, '::ffff:0:0', 96))
    {
        return g2ml_oldSourceIsPublicIpv4(substr($packed, 12, 4));
    }

    // An IPv4 address in the NAT64 form (64:ff9b::/96): judge the IPv4 part.
    if (g2ml_oldSourceIpInRange($packed, '64:ff9b::', 96))
    {
        return g2ml_oldSourceIsPublicIpv4(substr($packed, 12, 4));
    }

    // An IPv4 address in the 6to4 form (2002::/16): judge the IPv4 part, which sits in bytes 2 to 5.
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

    // Refuse the address if it falls inside any of these ranges.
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

    // Refuse the address if it falls inside any of these ranges.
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

    // No problem found, so the name is acceptable.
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

    // A name longer than 253 characters cannot be a real host name.
    if (strlen($host) > 253)
    {
        return 'host_too_long';
    }

    // Only letters, digits, dots and hyphens are allowed.
    if (preg_match('/^[A-Za-z0-9.\-]+$/D', $host) !== 1)
    {
        return 'host_chars';
    }

    // Compare names in lower case.
    $lower = strtolower($host);

    // "localhost" and names ending in ".localhost" mean this very server, so refuse them.
    if ($lower === 'localhost' || substr($lower, -10) === '.localhost')
    {
        return 'host_localhost';
    }

    // A proper dotted IPv4 address is fine (its range is checked later).
    if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false)
    {
        return '';
    }

    // Split the name into its labels, the parts between the dots.
    $labels = explode('.', $lower);

    // Check each label.
    foreach ($labels as $label)
    {
        if ($label === '' || strlen($label) > 63)
        {
            return 'host_chars';
        }

        // A label may not start or end with a hyphen.
        if ($label[0] === '-' || substr($label, -1) === '-')
        {
            return 'host_chars';
        }
    }

    // The last label of a real name is never a number or a hex number. A name
    // that ends that way is a number in disguise (for example 127.1).
    $lastLabel = $labels[count($labels) - 1];

    // A name ending in a number or a hex number is a number in disguise.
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

    // Look the name up in two ways to compare the answers: a DNS look-up of IPv4 and IPv6 records, and the system's own IPv4 look-up.
    $records = dns_get_record($host, DNS_A | DNS_AAAA);
    $plain   = gethostbynamel($host);

    // Put the normal error handling back.
    restore_error_handler();

    // The DNS look-up failed outright, so there is no answer.
    if ($records === false)
    {
        return [];
    }

    // Collect each address that DNS gave, IPv4 or IPv6.
    foreach ($records as $record)
    {
        if (isset($record['ip']))
        {
            $found[] = (string) $record['ip'];
        }

        // The record holds an IPv6 address.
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

        // Only IPv6 addresses were found, so return them without repeats. The caller can then say "IPv6 only".
        return array_values(array_unique($found));
    }

    // Add the addresses the system look-up found.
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

    // A name that fails its own rules is refused with that sentence.
    if ($nameCheck['ok'] !== true)
    {
        return ['ok' => false, 'code' => $nameCheck['code'], 'message' => $nameCheck['message'], 'addresses' => []];
    }

    // The addresses the name stands for, filled in below.
    $addresses = [];

    // A name that is already an IP address stands for itself.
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

    // No address was found, so the name could not be looked up.
    if (count($addresses) === 0)
    {
        return ['ok' => false, 'code' => 'host_not_found', 'message' => g2ml_oldSourceRuleSentence('host_not_found'), 'addresses' => []];
    }

    // Work out whether any of the addresses is an IPv4 one (it has no colon).
    $hasIpv4 = false;

    // Look at each address.
    foreach ($addresses as $address)
    {
        if (strpos((string) $address, ':') === false)
        {
            $hasIpv4 = true;
        }
    }

    // With no IPv4 address at all, the name is refused.
    if ($hasIpv4 !== true)
    {
        return ['ok' => false, 'code' => 'host_ipv6_only', 'message' => g2ml_oldSourceRuleSentence('host_ipv6_only'), 'addresses' => []];
    }

    // Unless the owner said the old database is on the private network, every address must be public.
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

        // Turn the text into a number.
        $port = (int) $port;
    }

    // 3306 is the usual port, so it is always allowed.
    if ($port === 3306)
    {
        return 3306;
    }

    // Any other port must be from 1024 to 65535.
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

    // Only an exact true in the private network setting counts.
    if (isset($settings['private_network']) && $settings['private_network'] === true)
    {
        $private = true;
    }

    // The host name starts empty.
    $host = '';

    // Use the host setting when it holds text.
    if (isset($settings['host']) && is_string($settings['host']))
    {
        $host = $settings['host'];
    }

    // Check the host name by its own rules.
    $hostCheck = g2ml_oldSourceCheckHostName($host);

    // A host name that fails is an error, recorded under its problem code.
    if ($hostCheck['ok'] !== true)
    {
        $errors['host'] = $hostCheck['code'];
    }

    // The port as a number, and the port as it was typed.
    $portNumber = 0;
    $portInput  = '';

    // Use the typed port when it is a number or text.
    if (isset($settings['port']) && (is_int($settings['port']) || is_string($settings['port'])))
    {
        $portInput = $settings['port'];
    }

    // Check the typed port.
    $portChecked = g2ml_oldSourceCheckPort($portInput);

    // A bad port is an error. Otherwise keep the checked number.
    if ($portChecked === false)
    {
        $errors['port'] = 'port_invalid';
    }
    else
    {
        $portNumber = $portChecked;
    }

    // The database name starts empty.
    $database = '';

    // Use the database setting when it holds text.
    if (isset($settings['database']) && is_string($settings['database']))
    {
        $database = $settings['database'];
    }

    // A database name that breaks the rules is an error.
    if (!g2ml_oldSourceCheckDatabaseName($database))
    {
        $errors['database'] = 'database_invalid';
    }

    // The user name starts empty.
    $user = '';

    // Use the user setting when it holds text.
    if (isset($settings['user']) && is_string($settings['user']))
    {
        $user = $settings['user'];
    }

    // A user name that breaks the rules is an error.
    if (!g2ml_oldSourceCheckUserName($user))
    {
        $errors['user'] = 'user_invalid';
    }

    // The encryption choice starts empty.
    $encryption = '';

    // Use the encryption setting when it holds text.
    if (isset($settings['encryption']) && is_string($settings['encryption']))
    {
        $encryption = $settings['encryption'];
    }

    // The three encryption choices that are known.
    $known = [
        G2ML_OLD_SOURCE_ENCRYPTION_VERIFY,
        G2ML_OLD_SOURCE_ENCRYPTION_NOVERIFY,
        G2ML_OLD_SOURCE_ENCRYPTION_NONE,
    ];

    // An unknown choice is an error. "Not encrypted" is an error unless the private network box is ticked.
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

    // Use the user setting when it holds text.
    if (isset($settings['user']) && is_string($settings['user']))
    {
        $user = $settings['user'];
    }

    // The user name is shown masked, never whole.
    $maskedUser = '';

    // Keep only the first character and hide the rest.
    if ($user !== '')
    {
        $maskedUser = substr($user, 0, 1) . '***';
    }

    // The encryption choice that was made.
    $encryptionChoice = '';

    // Use the encryption setting when it holds text.
    if (isset($settings['encryption']) && is_string($settings['encryption']))
    {
        $encryptionChoice = $settings['encryption'];
    }

    // Whether the connection was encrypted, in words.
    $encryptedText = 'no';

    // The caller says it was encrypted.
    if ($encrypted === true)
    {
        $encryptedText = 'yes';
    }

    // Whether the server's certificate was checked, in words.
    $checkedText = 'no';

    // Only the "verify" choice checks the certificate.
    if ($encryptionChoice === G2ML_OLD_SOURCE_ENCRYPTION_VERIFY)
    {
        $checkedText = 'yes';
    }

    // The host name starts empty.
    $host = '';

    // Use the host setting when it holds text.
    if (isset($settings['host']) && is_string($settings['host']))
    {
        $host = $settings['host'];
    }

    // The port, as text, starts empty.
    $port = '';

    // Use the port setting when it is a number or text.
    if (isset($settings['port']) && (is_int($settings['port']) || is_string($settings['port'])))
    {
        $port = (string) $settings['port'];
    }

    // The database name starts empty.
    $database = '';

    // Use the database setting when it holds text.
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

    // Keep the earlier tries from this session that are still inside the time window.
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

    // Add this try to the list and save it in the session.
    $recent[] = $now;
    $session[G2ML_OLD_SOURCE_ATTEMPTS_KEY] = $recent;

    // More tries than the window allows, so refuse.
    if (count($recent) > G2ML_OLD_SOURCE_TRIES_PER_WINDOW)
    {
        return ['ok' => false, 'code' => 'too_many_tries', 'message' => g2ml_oldSourceRuleSentence('too_many_tries')];
    }

    // Count today's tries, from every session together, in the shared file.
    $today = gmdate('Y-m-d', $now);
    $count = g2ml_oldSourceBumpDailyCount($dailyFile, $today);

    // More tries than one day allows, so refuse.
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

    // The folder for the file is missing, so count it as over the limit.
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

    // Open the file for reading and writing, creating it if it is missing, without emptying it.
    $handle = fopen($dailyFile, 'c+');

    // Put the normal error handling back.
    restore_error_handler();

    // The file could not be opened, so count it as over the limit.
    if ($handle === false)
    {
        return $failed;
    }

    // Take the lock so that no other request counts at the same moment. Without it, count it as over the limit.
    if (!flock($handle, LOCK_EX))
    {
        fclose($handle);

        // Count it as over the limit.
        return $failed;
    }

    // Read what the file holds: the day and the number of tries.
    $text    = stream_get_contents($handle);
    $stored  = [];
    $current = 0;

    // Read the stored text as JSON, if there is any.
    if (is_string($text) && $text !== '')
    {
        $decoded = json_decode($text, true);

        // Use it only when it gave a list.
        if (is_array($decoded))
        {
            $stored = $decoded;
        }
    }

    // Use the stored count only when it is for today.
    if (isset($stored['day']) && $stored['day'] === $today && isset($stored['count']) && is_int($stored['count']))
    {
        $current = $stored['count'];
    }

    // Count this try.
    $current = $current + 1;

    // Empty the file and go back to its start, ready for the new count.
    $saved = ftruncate($handle, 0) && rewind($handle);

    // Write the new day and count, and check that all of it was written.
    if ($saved === true)
    {
        $encoded = (string) json_encode(['day' => $today, 'count' => $current]);
        $written = fwrite($handle, $encoded);
        $saved   = $written === strlen($encoded) && fflush($handle);
    }

    // Let go of the lock and close the file.
    flock($handle, LOCK_UN);
    fclose($handle);

    // The new count could not be written, so count it as over the limit.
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

    // Go through the text one character at a time.
    while ($index < $length)
    {
        $char = $sql[$index];

        // Not a quote mark, so copy it as it is and move on.
        if ($char !== "'" && $char !== '"' && $char !== '`')
        {
            $out   = $out . $char;
            $index = $index + 1;

            // Go back for the next character.
            continue;
        }

        // This is a quote mark. Note which kind, and find where the quoted piece ends.
        $quote  = $char;
        $closed = false;
        $index  = $index + 1;

        // Read inside the quoted piece.
        while ($index < $length)
        {
            $inside = $sql[$index];

            // A backslash (outside backticks) hides the next character, so skip both.
            if ($inside === '\\' && $quote !== '`')
            {
                $index = $index + 2;

                // Go back for the next character inside the piece.
                continue;
            }

            // The kind of quote mark that opened the piece was found.
            if ($inside === $quote)
            {
                if ($index + 1 < $length && $sql[$index + 1] === $quote)
                {
                    $index = $index + 2;

                    // Go back for the next character inside the piece.
                    continue;
                }

                // A single quote mark of that kind closes the piece.
                $closed = true;
                $index  = $index + 1;

                // Leave the inner loop, because the piece has ended.
                break;
            }

            // An ordinary character inside the piece, so move past it.
            $index = $index + 1;
        }

        // The piece was never closed, so the text cannot be checked and is refused.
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

    // Take the quoted pieces out of the text, so that what is inside quotes cannot fool the checks below.
    $stripped = g2ml_oldSourceStripQuoted($sql);

    // Text with a quote that is never closed cannot be checked, so refuse it.
    if ($stripped === false)
    {
        return false;
    }

    // Trim blank characters from both ends of what is left.
    $stripped = trim($stripped);

    // Nothing is left to run, so refuse it.
    if ($stripped === '')
    {
        return false;
    }

    // A semicolon would allow a second statement and a hash starts a comment, so refuse both.
    if (strpos($stripped, ';') !== false || strpos($stripped, '#') !== false)
    {
        return false;
    }

    // Comment markers can hide part of a statement, so refuse them.
    if (strpos($stripped, '--') !== false || strpos($stripped, '/*') !== false || strpos($stripped, '*/') !== false)
    {
        return false;
    }

    if (stripos($sql, 'G2MLBACKTICK') !== false)
    {
        return false; // The stripper's own marker may not appear in a statement.
    }

    // Does it start with SELECT, or with SHOW?
    $isSelect = preg_match('/^SELECT\b/i', $stripped) === 1;
    $isShow   = preg_match('/^SHOW\b/i', $stripped) === 1;

    if ($isSelect !== true && $isShow !== true)
    {
        // Only the two SET statements this library itself uses are allowed.
        // Squeeze every run of blank characters into one space. The search
        // gives null when it fails, which is treated as empty text.
        $squeezedRaw = preg_replace('/\s+/', ' ', $sql);
        if (isset($squeezedRaw)) // The search worked.
        {
            $squeezedText = $squeezedRaw; // Use what it returned.
        }
        else // The search failed.
        {
            $squeezedText = ''; // Treat it as empty text.
        }

        // Remove the blanks around every "=". A failed search gives null,
        // which is again treated as empty text.
        $tightenedRaw = preg_replace('/\s*=\s*/', '=', $squeezedText);
        if (isset($tightenedRaw)) // The search worked.
        {
            $tightenedText = $tightenedRaw; // Use what it returned.
        }
        else // The search failed.
        {
            $tightenedText = ''; // Treat it as empty text.
        }

        // Compare in lower case.
        $words = strtolower($tightenedText);

        // These two SET statements are the only ones allowed, and only when the whole text matches.
        if ($words === "set session time_zone='+00:00'" || $words === 'set session transaction read only')
        {
            return true;
        }
    }

    // Anything that is not SELECT, SHOW or one of those two SET statements is refused.
    if ($isSelect !== true && $isShow !== true)
    {
        return false;
    }

    // INTO could write to a file or a variable, so refuse it.
    if (preg_match('/\bINTO\b/i', $stripped) === 1)
    {
        return false;
    }

    // FOR UPDATE, FOR SHARE and LOCK IN SHARE MODE take locks on rows, so refuse them.
    if (preg_match('/\bFOR\s+(UPDATE|SHARE)\b|\bLOCK\s+IN\s+SHARE\s+MODE\b/i', $stripped) === 1)
    {
        return false;
    }

    // Functions that wait, take locks or read files, which a plain read has no need for.
    $badFunctions = '/\b(SLEEP|BENCHMARK|GET_LOCK|RELEASE_LOCK|RELEASE_ALL_LOCKS|IS_FREE_LOCK|IS_USED_LOCK|LOAD_FILE|MASTER_POS_WAIT|SOURCE_POS_WAIT|WAIT_FOR_EXECUTED_GTID_SET)\s*\(/i';

    // Refuse a statement that calls one of them.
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

    // The rows that are read, filled in below.
    $rows = [];

    // Prepare, run and read the statement. A database exception becomes a plain failure result.
    try
    {
        $statement = $link->prepare($sql);

        // The statement could not be prepared, so report the database's error number.
        if ($statement === false)
        {
            return g2ml_oldSourceQueryFailure($link->errno);
        }

        // Send every value as text, with a "?" in the statement for each.
        if (count($values) > 0)
        {
            $types  = str_repeat('s', count($values));
            $params = [];

            // Turn each value into text.
            foreach ($values as $value)
            {
                $params[] = (string) $value;
            }

            // Attach the values to the statement.
            $statement->bind_param($types, ...$params);
        }

        // The statement did not run, so close it and report its error number.
        if ($statement->execute() !== true)
        {
            $number = $statement->errno;
            $statement->close();

            // Report the error number, never the text the database sent.
            return g2ml_oldSourceQueryFailure($number);
        }

        // Fetch the result, if the statement gave one.
        $result = $statement->get_result();

        // Read every row into the list.
        if ($result instanceof mysqli_result)
        {
            $row = $result->fetch_assoc();

            // Keep reading until there are no more rows.
            while ($row !== null && $row !== false)
            {
                $rows[] = $row;
                $row = $result->fetch_assoc();
            }

            // Free the result.
            $result->free();
        }

        // Close the statement.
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

    // Each link is told apart by its object number.
    $id = spl_object_id($link);

    // Note that the link is inside a read-only transaction, or no longer inside one. A null only asks.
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

    // Start a read-only transaction. If it cannot be started, or raises an error, give up with false.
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

    // Note that the link is inside a read-only transaction.
    g2ml_oldSourceReadOnlyOpen($link, true);

    // Run the work. Whatever happens, note that the transaction is over and roll it back, because nothing is ever to be kept.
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

    // Use the real time unless a time was given.
    $time = time();

    // A time was given (the tests do this), so use it.
    if ($now !== null)
    {
        $time = $now;
    }

    if (!g2ml_oldSourceSecretHeld($session, $time))
    {
        // Not held: say whether it ran out (and wipe it) or was never there.
        $why  = '';
        $read = g2ml_oldSourceSecretRead($session, $cookieKey, $time, $why);

        // Keep the reason the read gave (for example, that it ran out). With no reason, or if the read worked after all, call it missing.
        if ($read !== false || $why === '')
        {
            $why = 'secret_missing';
        }

        // Fill in the reason and its plain sentence.
        $failure['code']    = $why;
        $failure['message'] = g2ml_oldSourceRuleSentence($why);

        // Give the failure back.
        return $failure;
    }

    // The fingerprint of the settings that were used when the password was typed.
    $expected = '';

    // Use the saved fingerprint when it is text.
    if (isset($session[G2ML_OLD_SOURCE_FINGERPRINT_KEY]) && is_string($session[G2ML_OLD_SOURCE_FINGERPRINT_KEY]))
    {
        $expected = $session[G2ML_OLD_SOURCE_FINGERPRINT_KEY];
    }

    // The fingerprint of the settings now.
    $actual = g2ml_oldSourceFingerprint($settings);

    // With either fingerprint missing, or when they differ, the settings are not the ones the password was typed for.
    if ($expected === '' || $actual === '' || !hash_equals($expected, $actual))
    {
        $failure['code']    = 'settings_changed';
        $failure['message'] = g2ml_oldSourceRuleSentence('settings_changed');

        // Give the failure back.
        return $failure;
    }

    // Read the password back from the session, using the key from the cookie.
    $reason   = '';
    $password = g2ml_oldSourceSecretRead($session, $cookieKey, $time, $reason);

    // The password could not be read, so give the reason that came back.
    if ($password === false)
    {
        $failure['code']    = $reason;
        $failure['message'] = g2ml_oldSourceRuleSentence($reason);

        // Give the failure back.
        return $failure;
    }

    // Connect again without counting a try. The open function needs a file name, but an uncounted open never uses it.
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

    // Collect each setting that goes into the fingerprint, in a fixed order.
    $parts = [];

    // Take each of these settings in turn.
    foreach (['host', 'port', 'user', 'database', 'encryption', 'private_network', 'ca_file'] as $name)
    {
        $value = '';

        // Only text, a whole number or a true/false value is used. Anything else stays empty.
        if (isset($settings[$name]) && (is_string($settings[$name]) || is_int($settings[$name]) || is_bool($settings[$name])))
        {
            $value = (string) $settings[$name];
        }

        // Add this setting, as text, to the list.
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

    // Check the settings against the rules for what the owner types.
    $checked = g2ml_oldSourceCheckSettings($settings);

    // A rule is broken, so report the first one.
    if ($checked['ok'] !== true)
    {
        $fields = array_keys($checked['errors']);
        $first  = $checked['errors'][$fields[0]];

        // Fill in the first problem and its plain sentence.
        $failure['code']    = $first;
        $failure['message'] = g2ml_oldSourceRuleSentence($first);

        // Give the failure back.
        return $failure;
    }

    // The password breaks its rules, so refuse it.
    if (!g2ml_oldSourceCheckPassword($password))
    {
        $failure['code']    = 'password_invalid';
        $failure['message'] = g2ml_oldSourceRuleSentence('password_invalid');

        // Give the failure back.
        return $failure;
    }

    // Use the real time unless a time was given.
    $time = time();

    // A time was given, so use it.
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

        // Over a limit, so report why.
        if ($counted['ok'] !== true)
        {
            $failure['code']    = $counted['code'];
            $failure['message'] = $counted['message'];

            // Give the failure back.
            return $failure;
        }
    }

    // The private network box, off unless it is ticked.
    $private = false;

    // Only an exact true counts as ticked.
    if (isset($settings['private_network']) && $settings['private_network'] === true)
    {
        $private = true;
    }

    // Check that every address the host stands for may be used.
    $address = g2ml_oldSourceCheckAddress((string) $settings['host'], $private, $resolver);

    // The host is not allowed, so report why.
    if ($address['ok'] !== true)
    {
        $failure['code']    = $address['code'];
        $failure['message'] = $address['message'];

        // Give the failure back.
        return $failure;
    }

    // Make the database library throw instead of printing warnings while we
    // connect, and put the setting back to what it was afterwards (the
    // installer relies on quiet "false" answers elsewhere).
    $driver  = new mysqli_driver();
    $oldMode = $driver->report_mode;

    // Make the library throw errors while connecting.
    $driver->report_mode = MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT;

    // Connect, and put the old reporting mode back whatever happens.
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

    // The text says that the server does not offer encryption.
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

    // When encryption was asked for, look at what kind of problem it was.
    if ($encryption !== G2ML_OLD_SOURCE_ENCRYPTION_NONE)
    {
        $kind = g2ml_oldSourceConnectProblemKind($driverText);

        // A certificate problem while the certificate was being checked.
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

    // Add the certificate file that OpenSSL knows about by default.
    if (isset($found['default_cert_file'])) // Known to OpenSSL (it is always text when present).
    {
        $files[] = $found['default_cert_file'];
    }

    // Add the certificate folder that OpenSSL knows about by default.
    if (isset($found['default_cert_dir'])) // Known to OpenSSL (it is always text when present).
    {
        $dirs[] = $found['default_cert_dir'];
    }

    // Add the usual places for certificates on common systems.
    $files[] = '/etc/ssl/certs/ca-certificates.crt';
    $files[] = '/etc/pki/tls/certs/ca-bundle.crt';
    $files[] = '/etc/ssl/cert.pem';
    $files[] = '/etc/ssl/ca-bundle.pem';
    $dirs[]  = '/etc/ssl/certs';

    // Use the first file that exists, can be read and is not empty.
    foreach ($files as $file)
    {
        if ($file !== '' && is_file($file) && is_readable($file) && filesize($file) > 0)
        {
            return ['file' => $file, 'dir' => ''];
        }
    }

    // Otherwise use the first folder that can be read and has files in it.
    foreach ($dirs as $dir)
    {
        if ($dir !== '' && is_dir($dir) && is_readable($dir))
        {
            $entries = scandir($dir);

            // A folder holding more than "." and ".." has certificates in it.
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

        // Tell the connection which certificate file to trust.
        $link->ssl_set(null, null, $caFile, null, null);

        // Nothing to report: the given file is in use.
        return '';
    }

    // No file was given, so look for the system's own certificates.
    $locations = g2ml_oldSourceSystemCaLocations();

    // None were found, so report that.
    if ($locations['file'] === '' && $locations['dir'] === '')
    {
        return 'ca_not_found';
    }

    // The file and the folder to trust, left empty unless found.
    $systemFile = null;
    $systemDir  = null;

    // Use the file if one was found.
    if ($locations['file'] !== '')
    {
        $systemFile = $locations['file'];
    }

    // Use the folder if one was found.
    if ($locations['dir'] !== '')
    {
        $systemDir = $locations['dir'];
    }

    // Tell the connection to trust them.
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

    // Remember the library's reporting mode, to put it back later.
    $driver  = new mysqli_driver();
    $oldMode = $driver->report_mode;

    // Make the library throw errors while connecting.
    $driver->report_mode = MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT;

    // Text of warnings caught while connecting, whether the catcher is on, and a new connection object.
    $caught    = '';
    $handlerOn = false;
    $link      = mysqli_init();

    // The connection object could not be made, so put the mode back and fail.
    if ($link === false)
    {
        $driver->report_mode = $oldMode;

        // Give the failure back.
        return $failure;
    }

    // Set up the connection, connect and check that it is encrypted.
    try
    {
        $link->options(MYSQLI_OPT_CONNECT_TIMEOUT, G2ML_OLD_SOURCE_CONNECT_SECONDS);
        $link->options(MYSQLI_OPT_READ_TIMEOUT, G2ML_OLD_SOURCE_READ_SECONDS);
        $link->options(MYSQLI_OPT_SSL_VERIFY_SERVER_CERT, 1); // Check the certificate: the driver takes a number, 1 for yes (what true meant here).

        // Tell the connection how to check the certificate.
        $problem = g2ml_oldSourceApplyVerify($link, $caFile);

        // That could not be set up, so report why.
        if ($problem !== '')
        {
            $failure['code']    = $problem;
            $failure['message'] = g2ml_oldSourceRuleSentence($problem);

            // Give the failure back.
            return $failure;
        }

        // Note that the warning catcher is going on, so the end of this function takes it off.
        $handlerOn = true;

        // Catch warnings and keep their text, only to work out what kind of problem it was. The text is never shown.
        set_error_handler(
            static function (int $level, string $text) use (&$caught): bool
            {
                $caught = $caught . ' ' . $text;

                return true;
            }
        );

        // Connect, asking for encryption, and use a full character set (utf8mb4).
        $link->real_connect($host, $user, $password, $database, $port, null, MYSQLI_CLIENT_SSL);
        $link->set_charset('utf8mb4');

        // Ask the server which cipher the connection uses.
        $cipher = $link->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'");
        $row    = [];

        // Read the answer, if there is one.
        if ($cipher instanceof mysqli_result)
        {
            $fetched = $cipher->fetch_row();

            // Keep it when it is a list.
            if (is_array($fetched))
            {
                $row = $fetched;
            }

            // Free the result.
            $cipher->free();
        }

        // No cipher name means the connection is not encrypted, so close it and refuse.
        if (!isset($row[1]) || !is_string($row[1]) || $row[1] === '')
        {
            $link->close();
            $failure['code']    = 'not_encrypted';
            $failure['number']  = 2026;
            $failure['message'] = g2ml_oldSourceRuleSentence('not_encrypted');

            // Give the failure back.
            return $failure;
        }

        // The connection works and is encrypted, so give it back.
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

        // Give the failure back.
        return $result;
    }
    finally
    {
        if ($handlerOn === true)
        {
            restore_error_handler();
        }

        // Put the old reporting mode back whatever happened.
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

    // Work out the connection flags: encrypted with the certificate checked, or encrypted without checking it. "Not encrypted" leaves them empty.
    if ($encryption === G2ML_OLD_SOURCE_ENCRYPTION_VERIFY)
    {
        $flags = MYSQLI_CLIENT_SSL;
    }
    elseif ($encryption === G2ML_OLD_SOURCE_ENCRYPTION_NOVERIFY)
    {
        $flags = MYSQLI_CLIENT_SSL | MYSQLI_CLIENT_SSL_DONT_VERIFY_SERVER_CERT;
    }

    // Make the connection object.
    $link = mysqli_init();

    // It could not be made, so fail.
    if ($link === false)
    {
        $failure['code']    = 'cannot_connect';
        $failure['message'] = g2ml_oldSourceRuleSentence('cannot_connect');

        // Give the failure back.
        return $failure;
    }

    // Text of warnings caught while connecting, and whether the catcher is on.
    $caught    = '';
    $handlerOn = false;

    // Set up the connection and connect. A database exception becomes a plain failure result.
    try
    {
        $link->options(MYSQLI_OPT_CONNECT_TIMEOUT, G2ML_OLD_SOURCE_CONNECT_SECONDS);
        $link->options(MYSQLI_OPT_READ_TIMEOUT, G2ML_OLD_SOURCE_READ_SECONDS);

        // When the certificate is to be checked, say so and tell the connection which authorities to trust.
        if ($encryption === G2ML_OLD_SOURCE_ENCRYPTION_VERIFY)
        {
            $link->options(MYSQLI_OPT_SSL_VERIFY_SERVER_CERT, 1); // Check the certificate: the driver takes a number, 1 for yes (what true meant here).

            // The driver checks nothing unless a certificate authority file or
            // folder is set (see g2ml_oldSourceApplyVerify()). If none can be
            // found (a host with no list of authorities), "verify" is refused
            // rather than quietly accepting any certificate.
            $caFileGiven = '';

            // Use the certificate file the owner gave, if there is one.
            if (isset($settings['ca_file']) && is_string($settings['ca_file']))
            {
                $caFileGiven = $settings['ca_file'];
            }

            // Tell the connection how to check the certificate.
            $caProblem = g2ml_oldSourceApplyVerify($link, $caFileGiven);

            // That could not be set up, so report why.
            if ($caProblem !== '')
            {
                $failure['code']    = $caProblem;
                $failure['message'] = g2ml_oldSourceRuleSentence($caProblem);

                // Give the failure back.
                return $failure;
            }
        }

        // The driver prints warnings of its own on a failed encrypted
        // connection (for example about the certificate name). Catch them so
        // they never reach the page; they are only used to pick a sentence.
        $handlerOn = true;

        // Catch warnings, keeping their text only to pick a sentence.
        set_error_handler(
            static function (int $level, string $text) use (&$caught): bool
            {
                $caught = $caught . ' ' . $text;

                return true;
            }
        );

        // Connect with the settings given.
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

        // No address is named unless the error is 1130 below.
        $failure['seen_address'] = '';

        // Error 1130 means the old server refuses this server's address, so pick out the address it names.
        if ($number === 1130)
        {
            $failure['seen_address'] = g2ml_oldSourceSeenAddress($exception->getMessage());
        }

        // Give the failure back.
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

    // Run each set-up statement: the time zone to UTC, then read-only for the session.
    foreach ($setup as $statement)
    {
        $done = g2ml_oldSourceRunStatement($link, $statement);

        // A set-up statement failed, so close the link and report why.
        if ($done['ok'] !== true)
        {
            $link->close();
            $failure['code']    = $done['code'];
            $failure['number']  = $done['number'];
            $failure['message'] = $done['message'];

            // Give the failure back.
            return $failure;
        }
    }

    // Use the full character set (utf8mb4). If that fails, close the link and report it.
    try
    {
        if ($link->set_charset('utf8mb4') !== true)
        {
            $link->close();
            $failure['code']    = 'cannot_connect';
            $failure['message'] = g2ml_oldSourceRuleSentence('cannot_connect');

            // Give the failure back.
            return $failure;
        }
    }
    catch (mysqli_sql_exception $exception)
    {
        $link->close();
        $failure['code']    = 'cannot_connect';
        $failure['number']  = (int) $exception->getCode();
        $failure['message'] = g2ml_oldSourceErrorSentence($failure['number']);

        // Give the failure back.
        return $failure;
    }

    // Work out whether the connection is encrypted, from the cipher name the server gives.
    $encrypted = false;
    $cipher    = g2ml_oldSourceRunStatement($link, "SHOW SESSION STATUS LIKE 'Ssl_cipher'");

    // The server answered with a row.
    if ($cipher['ok'] === true && count($cipher['rows']) > 0)
    {
        $values = array_values($cipher['rows'][0]);

        // A cipher name that is not empty means the connection is encrypted.
        if (isset($values[1]) && is_string($values[1]) && $values[1] !== '')
        {
            $encrypted = true;
        }
    }

    // Encryption was asked for but is not there, so close the link and refuse.
    if ($encryption !== G2ML_OLD_SOURCE_ENCRYPTION_NONE && $encrypted !== true)
    {
        $link->close();
        $failure['code']    = 'not_encrypted';
        $failure['number']  = 2026;
        $failure['message'] = g2ml_oldSourceRuleSentence('not_encrypted');

        // Give the failure back.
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

    // Make a new random key and encrypt the password with it.
    $key        = bin2hex(random_bytes(32));
    $ciphertext = g2ml_encrypt($password, $key);

    // The encryption failed, so there is nothing to store.
    if ($ciphertext === false)
    {
        return false;
    }

    // Keep the encrypted password and the time in the session. The key goes only to the caller, for the cookie.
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

    // No secret is held in the session at all.
    if (!isset($session[G2ML_OLD_SOURCE_SESSION_KEY]) || !is_array($session[G2ML_OLD_SOURCE_SESSION_KEY]))
    {
        $reason = 'secret_missing';

        // Give back false, with the reason set.
        return false;
    }

    // The secret held in the session.
    $held = $session[G2ML_OLD_SOURCE_SESSION_KEY];

    // The held entry is not in the right form, so wipe it and refuse.
    if (!isset($held['cipher'], $held['stored']) || !is_string($held['cipher']) || !is_int($held['stored']))
    {
        g2ml_oldSourceSecretWipe($session);
        $reason = 'secret_missing';

        // Give back false, with the reason set.
        return false;
    }

    // How long ago the secret was stored.
    $age = $now - $held['stored'];

    // Too old, or stored in the future, so wipe it and say it ran out.
    if ($age >= G2ML_OLD_SOURCE_SECRET_SECONDS || $age < 0)
    {
        g2ml_oldSourceSecretWipe($session);
        $reason = 'secret_expired';

        // Give back false, with the reason set.
        return false;
    }

    // The cookie key is missing or is not 64 hex digits.
    if ($cookieKey === null || preg_match('/^[0-9a-f]{64}$/D', $cookieKey) !== 1)
    {
        $reason = 'secret_missing';

        // Give back false, with the reason set.
        return false;
    }

    // Decrypt the password with the cookie key.
    $password = g2ml_decrypt($held['cipher'], $cookieKey);

    // It would not decrypt, so the key is wrong or gone.
    if ($password === false)
    {
        $reason = 'secret_missing';

        // Give back false, with the reason set.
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

    // Forget the settings fingerprint too.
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

    // The held entry.
    $held = $session[G2ML_OLD_SOURCE_SESSION_KEY];

    // It has no valid stored time, so it is not held.
    if (!isset($held['stored']) || !is_int($held['stored']))
    {
        return false;
    }

    // It is held only while it is less than 60 minutes old, and not from the future.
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
