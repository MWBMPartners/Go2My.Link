<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * ============================================================================
 * 🔓 Go2My.Link — New passwords against known leaked passwords (#351, D-120)
 * ============================================================================
 *
 * Owner decision D-120: every NEW password is looked up in the list of
 * passwords leaked from other websites, kept by Have I Been Pwned. A listed
 * password is refused. Sign-in is never checked.
 *
 * WHAT IS SENT
 * The password is turned into a SHA-1 hash (a fixed-length scrambled form, 40
 * characters). Only its FIRST FIVE characters are sent, to
 * https://api.pwnedpasswords.com/range/<five characters>. The service answers
 * with every listed hash that starts that way, and the other 35 characters are
 * compared here. The password, the whole hash, and anything about the person
 * (name, e-mail address, internet address) are not sent. The request carries
 * this server's internet address, as every web request does. "Add-Padding:
 * true" asks the service to add made-up lines with a count of 0, so that the
 * length of its answer says less about what was asked; those are ignored.
 *
 * WHEN THE CHECK CANNOT BE MADE
 * If the service cannot be reached, answers with anything but a 200 and a list
 * in the expected form, or takes longer than the time allowed, the password is
 * ACCEPTED and one line goes to the server's log. That line holds no password,
 * hash, five characters or account.
 *
 * THE TIME LIMIT (about 3 seconds)
 * The request is made over a socket opened here, with one deadline for
 * connecting, setting up the secure connection, sending and reading the headers
 * and the answer. ONE STEP CANNOT BE INTERRUPTED: looking up the service's
 * address (PHP offers no time limit for it, so the server's own resolver
 * settings decide how long it may hang). Time it takes is counted: if the
 * deadline has passed when it returns, nothing more is done. Only IPv4 addresses
 * are used. The cURL extension is not used, because nothing else here needs it,
 * and neither is allow_url_fopen.
 *
 * THE SWITCH
 * The setting security.password_leak_check (on unless switched off).
 *
 * WHERE IT IS ASKED
 * auth.php: registerUser(), resetPassword() (which also does forced resets) and
 * changePassword(). The installer: the first administrator's password.
 *
 * 📖 Reference: https://haveibeenpwned.com/API/v3#PwnedPasswords
 *
 * Dependencies: log_redaction.php (g2ml_serverLog). settings.php (getSetting)
 * and i18n.php (g2ml_words) only for g2ml_newPasswordLeakError(); the
 * installer does not load those two and does not call that function.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @since      v1.0.0 — Launch (#351)
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// Compares the real resolved paths, not just the file names (#198).
// realpath('') returns the current folder, hence the empty check.
$g2mlGuardScriptPath = ''; // No script path known yet.
if (isset($_SERVER['SCRIPT_FILENAME'])) // The server says which file was asked for.
{
    $g2mlGuardScriptPath = (string) $_SERVER['SCRIPT_FILENAME']; // Keep it as text.
}
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__)) // This file itself was asked for.
{
    header('Location: https://go2my.link'); // Send the visitor to the site.
    exit; // Run nothing here.
}
unset($g2mlGuardScriptPath); // The working value is no longer needed.

// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php';

// The setting that switches the check off.
const G2ML_LEAKED_PASSWORD_SETTING = 'security.password_leak_check';

// Where the five characters are sent.
const G2ML_LEAKED_PASSWORD_ADDRESS = 'https://api.pwnedpasswords.com/range/';

// The longest the whole request may take, in seconds.
const G2ML_LEAKED_PASSWORD_TIMEOUT_SECONDS = 3.0;

// The largest answer that is read. A padded answer is far smaller (tens of
// kilobytes); anything bigger than this is not the list.
const G2ML_LEAKED_PASSWORD_MAX_BYTES = 1048576;

// The largest set of header lines that is read before the answer itself.
const G2ML_LEAKED_PASSWORD_MAX_HEADER_BYTES = 16384;

/**
 * Wait a moment for a connection to be ready, never past the deadline.
 *
 * The wait is short on purpose: a secure connection can already hold unread data
 * that this wait does not see, so the caller tries again soon either way.
 *
 * @param  resource $stream    The connection.
 * @param  bool     $toWrite   True to wait for room to write, false for data.
 * @param  float    $deadline  When the time runs out (microtime).
 * @return bool                False when the time has run out.
 */
function g2ml_leakedPasswordWait($stream, bool $toWrite, float $deadline): bool
{
    $remaining = $deadline - microtime(true); // The time still left.

    if ($remaining <= 0) // None.
    {
        return false; // Stop.
    }

    $read  = []; // Connections waited on for data.
    $write = []; // Connections waited on for room.
    $other = null; // Nothing else is watched.

    if ($toWrite) // Waiting to send.
    {
        $write = [$stream]; // Watch for room.
    }
    else // Waiting to receive.
    {
        $read = [$stream]; // Watch for data.
    }

    $microseconds = (int) (min($remaining, 0.05) * 1000000); // At most a twentieth of a second.
    @stream_select($read, $write, $other, 0, $microseconds); // Wait.

    return true; // There may still be time.
}

/**
 * Send the request on an open connection and read the answer, by the deadline.
 *
 * @param  resource $stream    The open, non-blocking connection.
 * @param  string   $request   The whole request.
 * @param  float    $deadline  When the time runs out (microtime).
 * @return string|false        The answer's body, or false.
 */
function g2ml_leakedPasswordExchange($stream, #[\SensitiveParameter] string $request, float $deadline): string|false
{
    $unsent = $request; // Still to send.

    while ($unsent !== '') // Until all of it has gone.
    {
        if (microtime(true) >= $deadline) // Too slow.
        {
            return false; // Give up.
        }

        $written = @fwrite($stream, $unsent); // Send what there is room for.

        if ($written === false) // The connection broke.
        {
            return false; // Give up.
        }

        $unsent = (string) substr($unsent, $written); // What is left.

        if ($unsent !== '' && !g2ml_leakedPasswordWait($stream, true, $deadline)) // Wait for room.
        {
            return false; // Out of time.
        }
    }

    $received  = ''; // Everything not yet sorted: headers first.
    $body      = ''; // The answer after the headers.
    $inBody    = false; // Whether the headers are finished.
    $expected  = null; // The answer's length, when the server says it.

    while (true) // Until the whole answer is here, or the server closes the connection.
    {
        if ($expected !== null && strlen($body) >= $expected) // Every byte it said it would send.
        {
            break; // Do not wait for the connection to close.
        }

        if (microtime(true) >= $deadline) // A slow trickle ends here.
        {
            return false; // Too slow.
        }

        $piece = @fread($stream, 8192); // Whatever has arrived.

        if ($piece === false) // The connection broke.
        {
            return false; // No complete answer.
        }

        if ($piece === '') // Nothing just now.
        {
            if (feof($stream)) // The server has finished.
            {
                break; // Stop reading.
            }

            if (!g2ml_leakedPasswordWait($stream, false, $deadline)) // Wait for more.
            {
                return false; // Out of time.
            }

            continue; // Read again.
        }

        if ($inBody) // Part of the answer.
        {
            $body .= $piece; // Keep it.
        }
        else // Still the headers.
        {
            $received .= $piece; // Keep it.
            $end = strpos($received, "\r\n\r\n"); // The blank line that ends them.

            if ($end === false) // Not there yet.
            {
                if (strlen($received) > G2ML_LEAKED_PASSWORD_MAX_HEADER_BYTES) // Far too many.
                {
                    return false; // Not a usable answer.
                }

                continue; // Read more.
            }

            if ($end > G2ML_LEAKED_PASSWORD_MAX_HEADER_BYTES) // Too many, though finished.
            {
                return false; // Not a usable answer.
            }

            $headers = substr($received, 0, $end); // The header lines.

            if (preg_match('~^HTTP/1\.[01] 200\b~', $headers) !== 1) // Only a 200 holds the list.
            {
                return false; // An error or a redirect.
            }

            // HTTP/1.0 was asked for, so the answer must not come in pieces.
            if (preg_match('~^Transfer-Encoding:~mi', $headers) === 1) // It does anyway.
            {
                return false; // Not read.
            }

            if (preg_match('~^Content-Length:[ \t]*([0-9]+)[ \t]*\r?$~mi', $headers, $length) === 1) // A stated length.
            {
                $expected = (int) $length[1]; // Remember it.
            }

            $body   = (string) substr($received, $end + 4); // What followed the headers.
            $inBody = true; // The rest is the answer.
        }

        if (strlen($body) > G2ML_LEAKED_PASSWORD_MAX_BYTES) // Far more than a real list.
        {
            return false; // Not the list.
        }
    }

    if (!$inBody) // The connection closed before the headers ended.
    {
        return false; // No answer.
    }

    if ($expected !== null && strlen($body) !== $expected) // Cut short, or too long.
    {
        return false; // Not the whole list.
    }

    return $body; // The whole answer.
}

/**
 * Fetch one web address within one total time limit.
 *
 * Used for the leaked password list only. A redirect is not followed. See "THE
 * TIME LIMIT" at the top of this file for the one step it cannot cut short.
 * Every call that could print a warning has @, so that the address, which holds
 * the five characters, never reaches a log.
 *
 * @param  string      $url             An http or https address.
 * @param  float       $timeoutSeconds  The time allowed altogether.
 * @param  string|null $trustedCaFile   For tests only: a certificate authority
 *                                      file to trust instead of the server's.
 * @return string|false                 The answer's body, or false: not reached,
 *                                      not a 200, too slow, or too large.
 */
function g2ml_leakedPasswordHttpGet(#[\SensitiveParameter] string $url, float $timeoutSeconds, ?string $trustedCaFile = null): string|false
{
    $deadline = microtime(true) + $timeoutSeconds; // One limit for everything.

    // A host can switch functions off one by one; calling one would stop the page.
    $needed = ['gethostbynamel', 'stream_context_create', 'stream_socket_client', 'stream_set_blocking', 'stream_socket_enable_crypto', 'stream_select'];

    foreach ($needed as $name) // Each one used below.
    {
        if (!function_exists($name)) // Switched off.
        {
            return false; // No answer.
        }
    }

    $parts = parse_url($url); // Split the address.

    if (!is_array($parts) || !isset($parts['scheme'], $parts['host'], $parts['path'])) // Not a full address.
    {
        return false; // No answer.
    }

    $secure = ($parts['scheme'] === 'https'); // Whether to encrypt.
    $host   = $parts['host']; // The server's name.
    $port   = 80; // The usual port.

    if ($secure) // Encrypted.
    {
        $port = 443; // Its usual port.
    }

    $hostLine = $host; // The Host header.

    if (isset($parts['port'])) // A port was given.
    {
        $port     = (int) $parts['port']; // Use it.
        $hostLine = $host . ':' . $port; // And say so.
    }

    // The one step without a time limit of its own.
    $addresses = @gethostbynamel($host);

    if ($addresses === false || count($addresses) === 0) // The name was not found.
    {
        return false; // No answer.
    }

    $remaining = $deadline - microtime(true); // What the look-up left.

    if ($remaining <= 0) // It used all of it.
    {
        return false; // Go no further.
    }

    $ssl = [ // Used when the connection is encrypted.
        'verify_peer'      => true, // The certificate must be good.
        'verify_peer_name' => true, // And for this host.
        'peer_name'        => $host, // Checked against the name, not the number.
        'SNI_enabled'      => true, // Tell the server which name is wanted.
    ];

    if ($trustedCaFile !== null) // A test's own certificate.
    {
        $ssl['cafile'] = $trustedCaFile; // Trust it.
    }

    $context = stream_context_create(['ssl' => $ssl]); // The settings for the connection.
    $errno   = 0; // Filled in on failure.
    $errstr  = ''; // Filled in on failure.

    // One address only, so that the time cannot add up over several.
    $stream = @stream_socket_client('tcp://' . $addresses[0] . ':' . $port, $errno, $errstr, $remaining, STREAM_CLIENT_CONNECT, $context);

    if ($stream === false) // Not reached in time.
    {
        return false; // No answer.
    }

    stream_set_blocking($stream, false); // Nothing below may wait on its own.

    if ($secure) // Set up the encryption, a step at a time.
    {
        $method = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT; // Current versions only.
        $ready  = @stream_socket_enable_crypto($stream, true, $method); // Start.

        while ($ready === 0 && g2ml_leakedPasswordWait($stream, false, $deadline)) // Not finished, and time left.
        {
            $ready = @stream_socket_enable_crypto($stream, true, $method); // Carry on.
        }

        if ($ready !== true) // Refused, or too slow.
        {
            fclose($stream); // Done with the connection.
            return false; // No answer.
        }
    }

    $target = $parts['path']; // What is asked for.

    if (isset($parts['query'])) // With its query, if any.
    {
        $target .= '?' . $parts['query']; // Added.
    }

    $request = 'GET ' . $target . ' HTTP/1.0' . "\r\n" // 1.0: the answer ends when the connection closes.
             . 'Host: ' . $hostLine . "\r\n" // Which site.
             . 'Add-Padding: true' . "\r\n" // Ask for made-up lines (see the file comment).
             . 'User-Agent: Go2My.Link' . "\r\n" // Name the product, nothing about anyone.
             . 'Connection: close' . "\r\n" // One request only.
             . "\r\n"; // End of the request.

    $body = g2ml_leakedPasswordExchange($stream, $request, $deadline); // Send and read.

    fclose($stream); // Done with the connection.

    return $body; // The answer, or false.
}

/**
 * Ask the service for the list belonging to five characters.
 *
 * A test puts a function in $GLOBALS['g2ml_leaked_password_transport'] to stand
 * in for the service, so that no test contacts it. Nothing a visitor sends can
 * set it.
 *
 * @param  string $prefix  The first five characters of the password's hash.
 * @return string|false    The service's answer, or false when there was none.
 */
function g2ml_leakedPasswordFetch(#[\SensitiveParameter] string $prefix): string|false
{
    $url = G2ML_LEAKED_PASSWORD_ADDRESS . $prefix; // The full address.

    if (isset($GLOBALS['g2ml_leaked_password_transport']) && is_callable($GLOBALS['g2ml_leaked_password_transport'])) // A test's stand-in.
    {
        $answer = call_user_func($GLOBALS['g2ml_leaked_password_transport'], $url); // Ask the stand-in.

        if (!is_string($answer)) // Anything but text means no answer.
        {
            return false; // No answer.
        }

        return $answer; // The stand-in's answer.
    }

    return g2ml_leakedPasswordHttpGet($url, G2ML_LEAKED_PASSWORD_TIMEOUT_SECONDS); // The real service.
}

/**
 * PURE — read the service's answer.
 *
 * Every line must be 35 hexadecimal characters, a colon and a number. A count
 * of 0 is one of the made-up padding lines and never counts as listed.
 *
 * @param  string $answer  The service's answer.
 * @param  string $suffix  The other 35 characters of the password's hash.
 * @return string          'listed', 'clear', or 'unreadable'.
 */
function g2ml_leakedPasswordReadAnswer(#[\SensitiveParameter] string $answer, #[\SensitiveParameter] string $suffix): string
{
    $lines = preg_split('/\r\n|\n|\r/', trim($answer)); // One entry per line.

    if ($lines === false || trim($answer) === '') // Nothing to read.
    {
        return 'unreadable'; // An empty answer is not a list.
    }

    $wanted = strtoupper($suffix); // Compare in capitals.
    $result = 'clear'; // Not found so far.

    foreach ($lines as $line) // Each entry.
    {
        if (preg_match('/^([0-9A-Fa-f]{35}):([0-9]+)$/D', $line, $parts) !== 1) // Not an entry.
        {
            return 'unreadable'; // An odd answer is not trusted at all.
        }

        if (strtoupper($parts[1]) === $wanted && ltrim($parts[2], '0') !== '') // Ours, with a count above 0.
        {
            $result = 'listed'; // It has been leaked.
        }
    }

    return $result; // 'listed' or 'clear'.
}

/**
 * Look one password up. This does not look at the setting.
 *
 * @param  string $password  The new password, as it would be saved.
 * @return string            'listed', 'clear', or 'unavailable' (the check
 *                           could not be made; already noted in the log).
 */
#[\NoDiscard('a listed password must be refused')]
function g2ml_leakedPasswordLookup(#[\SensitiveParameter] string $password): string
{
    $hash   = strtoupper(sha1($password)); // The form the service lists.
    $prefix = substr($hash, 0, 5); // The only part that is sent.
    $suffix = substr($hash, 5); // The part compared here.

    $answer = g2ml_leakedPasswordFetch($prefix); // Ask for the list.

    if ($answer === false) // Not reached, an error status, or too slow.
    {
        g2ml_serverLog('[Go2My.Link] WARNING: leaked password check: no usable answer from api.pwnedpasswords.com (not reached, an error, or too slow). The new password was accepted without it.'); // No password, hash or account.

        return 'unavailable'; // Accept.
    }

    $result = g2ml_leakedPasswordReadAnswer($answer, $suffix); // Compare here.

    if ($result === 'unreadable') // Not a list.
    {
        g2ml_serverLog('[Go2My.Link] WARNING: leaked password check: the answer from api.pwnedpasswords.com was not in the expected form. The new password was accepted without it.'); // The answer itself is not logged.

        return 'unavailable'; // Accept.
    }

    return $result; // 'listed' or 'clear'.
}

/**
 * PURE — whether a stored value of the setting means "check".
 *
 * Read the same way getSetting() reads any yes/no setting. No value at all
 * means the check is on.
 *
 * @param  mixed $value  The stored or already converted value, or null.
 * @return bool
 */
function g2ml_leakedPasswordSettingIsOn(mixed $value): bool
{
    if ($value === null) // Nothing stored.
    {
        return true; // On by default.
    }

    if (is_bool($value)) // Already converted.
    {
        return $value; // As it says.
    }

    return in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true); // The usual "yes" words.
}

/**
 * Whether the check is switched on for this installation.
 *
 * @return bool
 */
function g2ml_leakedPasswordCheckIsOn(): bool
{
    return g2ml_leakedPasswordSettingIsOn(getSetting(G2ML_LEAKED_PASSWORD_SETTING, true)); // The setting, on if missing.
}

/**
 * The sentence refusing a new password, or '' when it may be used.
 *
 * Call it for a NEW password only, never at sign-in.
 *
 * @param  string $password  The new password, as it would be saved.
 * @return string            '' to carry on, otherwise the message to show.
 */
#[\NoDiscard('a refused password must not be saved')]
function g2ml_newPasswordLeakError(#[\SensitiveParameter] string $password): string
{
    if (!g2ml_leakedPasswordCheckIsOn()) // Switched off.
    {
        return ''; // Nothing is sent.
    }

    if (g2ml_leakedPasswordLookup($password) !== 'listed') // Not listed, or the check could not be made.
    {
        return ''; // Allowed.
    }

    return g2ml_words('password.error_leaked', 'This password is on a list of passwords leaked from other websites, so it cannot be used. Please choose a different password.'); // Refused.
}
