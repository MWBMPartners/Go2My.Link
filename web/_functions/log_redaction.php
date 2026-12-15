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
 * 🙈 Go2My.Link — Keep Secrets in Web Addresses Out of the Logs (#323)
 * ============================================================================
 *
 * Password-reset, email-verification and invitation links carry a secret token
 * in the address. Anyone who can read a log that holds the whole address can
 * use that token. Everything the application writes to a log (the error log
 * table, PHP's error log, the activity log and the API request log) goes
 * through the functions here first.
 *
 * The rule is "keep only what is known to be harmless":
 *   - a query-string value is kept only when its name is on the list in
 *     g2ml_logSafeParameterRules() AND the value has the expected shape;
 *   - every other value is replaced with "[redacted]", so a new secret
 *     parameter added later is covered without anyone remembering this file;
 *   - the path is kept, except where it can hold a secret (see
 *     _g2ml_redactLogPath());
 *   - anything after "#" and any "name:password@" before the host is replaced.
 *
 * E-mail addresses are masked here too (#347): see g2ml_maskLogEmails() and
 * g2ml_serverLog().
 *
 * These functions need nothing else loaded (the mbstring extension aside).
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @since      v1.0.0 — #323
 *
 * 📖 References:
 *     - Address parts: https://developer.mozilla.org/en-US/docs/Learn_web_development/Howto/Web_mechanics/What_is_a_URL
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// Compares the real resolved paths, not just the file names (#198).
// realpath('') returns the current folder, hence the empty check.
if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server told us which script is running.
{
    $g2mlGuardRawScript = $_SERVER['SCRIPT_FILENAME']; // Use the reported path.
}
else // Not reported, for example when run from the command line in some set-ups.
{
    $g2mlGuardRawScript = ''; // Treat it as empty so the guard does nothing.
}
$g2mlGuardScriptPath = (string) $g2mlGuardRawScript; // Always a string for the path comparison below.
unset($g2mlGuardRawScript); // Keep the global scope clean.
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__))
{
    header('Location: https://go2my.link');
    exit;
}
unset($g2mlGuardScriptPath);

/**
 * How every masked e-mail address starts in a log (#347).
 */
const G2ML_LOG_EMAIL_MARK = '[email:'; // Account erasure recognises its search words by this.

/**
 * What a stand-in holds in place of the code when there is no secret key to
 * make one with (#347).
 */
const G2ML_LOG_EMAIL_NO_CODE = 'nocode'; // Matches nobody: erasure never searches for it.

/**
 * What a log holds when a value that should be an e-mail address is not one
 * (#348). A password typed into the wrong box must never be kept.
 */
const G2ML_LOG_NOT_AN_EMAIL = '[not an email address]'; // Holds nothing of what was typed.

/**
 * The value of a secret key constant, if it is fit to use (#347).
 *
 * @param  string $name  The constant's name
 * @return string        The key, or '' when unset, blank or still the example text
 */
function _g2ml_logEmailKeyValue(string $name): string
{
    if (!defined($name)) // Not set at all.
    {
        return ''; // No key.
    }

    $value = (string) constant($name); // The setting.

    if (str_starts_with($value, 'CHANGE_ME')) // The example file's text, which anybody can read.
    {
        return ''; // No key.
    }

    return $value; // Usable, or blank.
}

/**
 * The secret keys a stored code may have been made with (#347), for account
 * erasure to search with.
 *
 * Only ENCRYPTION_KEY_SECONDARY is used for new entries: the breach response
 * replaces ENCRYPTION_SALT, so the salt would lose earlier entries, and an
 * empty key could be guessed. If the secondary key is ever changed, the old
 * value goes in G2ML_LOG_KEY_PREVIOUS so that erasure can still find earlier
 * entries.
 *
 * With no usable secondary key, new entries carry no code. Account erasure then
 * cannot tell whose they are from the stand-in: it still cleans the records it
 * finds by account number, but a signed-out record that names the person only
 * by address keeps its first letter or digit, domain and connection details
 * until the usual clean-up deletes it.
 *
 * @return array<int, string>  The usable keys; empty when there is none
 */
function g2ml_logEmailKeys(): array
{
    $keys = []; // The keys found so far.

    foreach (['ENCRYPTION_KEY_SECONDARY', 'G2ML_LOG_KEY_PREVIOUS'] as $name) // Current, then previous.
    {
        $value = _g2ml_logEmailKeyValue($name); // Its usable value.

        if ($value !== '') // There is one.
        {
            $keys[] = $value; // Keep it.
        }
    }

    return array_values(array_unique($keys)); // Each key once.
}

/**
 * The text a log holds instead of an e-mail address (#347), for example
 * "[email:s***(at)example.com:0123456789abcdef01234567]".
 *
 * It keeps the first unaccented letter or digit of the part before the "@" (if
 * there is one) and the domain, for investigating faults, and a
 * keyed hash (a fingerprint that cannot be made or reversed without the key),
 * so that account erasure can find one person's entries and nobody else's.
 * Without a secret key it holds "nocode" instead (see g2ml_logEmailKeys()). It
 * holds no "@", so masking it a second time changes nothing.
 *
 * @param  string      $address  The whole address
 * @param  string|null $key      The key to use; null means the current one, '' means none
 * @return string
 */
function g2ml_maskedEmailToken(string $address, ?string $key = null): string
{
    if ($key === null) // The caller did not choose.
    {
        $key = _g2ml_logEmailKeyValue('ENCRYPTION_KEY_SECONDARY'); // The current key, or ''.
    }

    $address = mb_strtolower(trim($address), 'UTF-8'); // Capitals never matter.
    $atAt    = strrpos($address, '@'); // The last "@" starts the domain.
    $local   = $address; // The part before it.
    $domain  = ''; // The part after it.

    if ($atAt !== false) // There is an "@".
    {
        $local  = substr($address, 0, $atAt); // Before.
        $domain = substr($address, $atAt + 1); // After.
    }

    $first = ''; // The first unaccented letter or digit of the name.

    if (preg_match('/[a-z0-9]/', $local, $found) === 1) // A plain letter or digit.
    {
        $first = $found[0]; // Keep that one only.
    }

    // Plain characters only, so the stand-in is stored the same way by every
    // database and can always be searched for. Anything else becomes "_".
    $domain = (string) preg_replace('/[^a-z0-9.-]+/', '_', $domain); // Nothing that could break the text.
    $domain = substr($domain, 0, 100); // Not too long.

    // 24 characters: long enough never to match two people, short enough not to look like a token.
    $hash = G2ML_LOG_EMAIL_NO_CODE; // Used when there is no key.

    if ($key !== '') // There is a key.
    {
        $hash = substr(hash_hmac('sha256', 'g2ml-log-email|' . $address, $key), 0, 24); // The code.
    }

    return G2ML_LOG_EMAIL_MARK . $first . '***(at)' . $domain . ':' . $hash . ']'; // The stand-in.
}

/**
 * Every stand-in a log may hold for one address that is that person's alone:
 * one for each key, and none when there is no key (#347).
 *
 * @param  string $address  The whole address
 * @return array<int, string>
 */
function g2ml_logEmailTokens(string $address): array
{
    $tokens = []; // The stand-ins.

    foreach (g2ml_logEmailKeys() as $key) // Each key.
    {
        $tokens[] = g2ml_maskedEmailToken($address, $key); // Its stand-in.
    }

    return $tokens; // All of them.
}

/**
 * Write control characters (new lines, null bytes and the like, including the
 * Unicode line breaks) in their "%" form again (#347). Decoded text goes
 * through here before it is logged, so that nobody can start a false log line.
 *
 * @param  string $text  Decoded text
 * @return string
 */
function _g2ml_logEncodeControls(string $text): string
{
    $result = preg_replace_callback(
        '/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]|\xE2\x80[\xA8\xA9]/', // Control characters, byte by byte.
        function (array $match): string
        {
            return rawurlencode($match[0]); // Written as "%0A" and so on.
        },
        $text
    );

    if ($result === null) // The check failed.
    {
        return '[text removed: it could not be checked for control characters]'; // Keep nothing.
    }

    return $result; // The safe text.
}

/**
 * Replace every e-mail address in a piece of text with its stand-in (#347),
 * whether written with "@" or, as in a web address, with "%40". Other text,
 * including tokens already removed, is left as it is.
 *
 * If the text cannot be checked, none of it is kept.
 *
 * @param  string $text
 * @return string
 */
function g2ml_maskLogEmails(string $text): string
{
    $unchecked = '[text removed: it could not be checked for e-mail addresses]'; // Said when a check fails.

    // 1. The "%40" form: take each unbroken piece, decode it, then mask it.
    if (preg_match('/%(?:25)*40/', $text) === 1) // There is an encoded "@".
    {
        $text = preg_replace_callback(
            '~[^\s"<>`|=&?#;,/\\\\(){}\[\]:]++~', // A piece with no separator in it.
            function (array $match): string
            {
                if (preg_match('/%(?:25)*40/', $match[0]) !== 1) // No "@" in this piece.
                {
                    return $match[0]; // Unchanged.
                }

                $decoded = $match[0]; // Decoded step by step.

                for ($round = 0; $round < 3; $round++) // It may be encoded more than once.
                {
                    $decoded = rawurldecode($decoded); // "+" stays "+".
                }

                $decoded = _g2ml_logEncodeControls($decoded); // No new lines or null bytes in a log.
                $masked  = g2ml_maskLogEmails($decoded); // Mask what it holds.

                if ($masked === $decoded) // No address after all.
                {
                    return $match[0]; // Unchanged.
                }

                return $masked; // The masked piece.
            },
            $text
        );

        if ($text === null) // The check failed.
        {
            return $unchecked; // Keep nothing.
        }
    }

    if (strpos($text, '@') === false) // Nothing left to find.
    {
        return $text; // Done.
    }

    // 2. The ordinary form. The name characters are those an address may hold.
    $name = 'A-Za-z0-9!#$%&\'*+/=?^_`{|}\~.\x80-\xFF-'; // Used twice below.

    $result = preg_replace_callback(
        '~(?<![' . $name . '])("[^"\r\n]{1,64}"|[' . $name . ']++)@((?:[A-Za-z0-9\x80-\xFF-]++\.)+(?:[A-Za-z\x80-\xFF])[A-Za-z0-9\x80-\xFF-]*+)~',
        function (array $match): string
        {
            $local = ltrim($match[1], "'"); // A quote mark before an address is not part of it.

            if ($local === '') // Only quote marks.
            {
                return $match[0]; // Not an address.
            }

            $before = substr($match[1], 0, strlen($match[1]) - strlen($local)); // The quote marks, kept.

            return $before . g2ml_maskedEmailToken($local . '@' . $match[2]); // Masked.
        },
        $text
    );

    if ($result === null) // The check failed.
    {
        return $unchecked; // Keep nothing.
    }

    return $result; // The safe text.
}

/**
 * Mask a log value that is meant to be one e-mail address (#347).
 *
 * Only a valid address is turned into a stand-in. Anything else may be
 * something typed into the wrong box, such as a password, so none of it is
 * kept (#348). An empty value, and a stand-in made earlier, stay as they are.
 *
 * @param  string $value
 * @return string
 */
function g2ml_maskLogEmailField(string $value): string
{
    $trimmed = trim($value); // Spaces around it do not matter.

    if ($trimmed === '') // Nothing was given.
    {
        return ''; // Nothing to keep.
    }

    if (filter_var($trimmed, FILTER_VALIDATE_EMAIL) !== false) // One valid address.
    {
        return g2ml_maskedEmailToken($trimmed); // Masked whole.
    }

    // The exact shape g2ml_maskedEmailToken() writes, so masking twice changes nothing.
    $standIn = '/^\[email:[a-z0-9]?\*\*\*\(at\)[a-z0-9._-]{0,100}:(?:[0-9a-f]{24}|' . G2ML_LOG_EMAIL_NO_CODE . ')\]$/D';

    if (preg_match($standIn, $value) === 1) // Already masked.
    {
        return $value; // Keep it.
    }

    return G2ML_LOG_NOT_AN_EMAIL; // Keep none of it.
}

/**
 * Write one line to the server's error log, with e-mail addresses masked
 * (#347). Every part of the application uses this instead of error_log().
 *
 * @param  string $message
 * @return void
 */
function g2ml_serverLog(string $message): void
{
    error_log(g2ml_maskLogEmails($message)); // The only direct call.
}

/**
 * The query-string parameters whose values may be logged, each with the shape
 * its value must have.
 *
 * Never add a parameter that can carry a secret, a free-text search, an email
 * address or another web address.
 *
 * @return array<string, string>  Lower-case parameter name => pattern the
 *                                decoded value must match in full
 */
function g2ml_logSafeParameterRules(): array
{
    $number   = '/^[0-9]{0,20}$/D';
    $flag     = '/^(?:true|false|0|1)?$/D';
    $date     = '/^(?:[0-9]{4}-[0-9]{2}-[0-9]{2})?$/D';
    $word     = '/^[A-Za-z0-9_.-]{0,30}$/D';
    // Campaign tracking values. The same keys are recorded on purpose for
    // click statistics (g2ml_extractTrackingParams()).
    $tracking = '/^[^?&=#;\/\\\\\x00-\x1F\x7F]{0,255}$/D';

    return [
        'page'         => $number,
        'limit'        => $number,
        'step'         => $number,
        'id'           => $number,
        'after'        => $number,
        'http_error'   => $number,
        'active'       => $flag,
        'debug'        => $flag,
        'forced'       => $flag,
        'registered'   => $flag,
        'reset'        => $flag,
        'verified'     => $flag,
        'from'         => $date,
        'to'           => $date,
        'lang'         => $word,
        'filter'       => $word,
        'range'        => $word,
        'bucket'       => $word,
        'dimension'    => $word,
        'type'         => $word,
        'job'          => $word,
        'src'          => $word,
        'export_error' => $word,
        'utm_source'   => $tracking,
        'utm_medium'   => $tracking,
        'utm_campaign' => $tracking,
        'utm_term'     => $tracking,
        'utm_content'  => $tracking,
        'gclid'        => $tracking,
        'fbclid'       => $tracking,
        'msclkid'      => $tracking,
    ];
}

/**
 * Say whether a piece of an address looks like a secret on its own: a long run
 * of hexadecimal characters (our reset, verification, invitation, session and
 * installer tokens are 64 of them) or one of our API keys.
 *
 * @param  string $text  Decoded text
 * @return bool
 */
function _g2ml_logLooksSecret(string $text): bool
{
    // preg_match() returns false when it cannot check. That counts as secret.
    return preg_match('/[A-Fa-f0-9]{32}|g2ml_[A-Za-z0-9_-]{16}/', $text) !== 0;
}

/**
 * Undo percent-encoding, including text that was encoded more than once.
 *
 * @param  string $text
 * @return string
 */
function _g2ml_logDecode(string $text): string
{
    for ($round = 0; $round < 3; $round++)
    {
        $decoded = urldecode($text);

        // Nothing more to undo once decoding changes nothing, so stop early.
        if ($decoded === $text)
        {
            break;
        }

        // Decode once more on the next round.
        $text = $decoded;
    }

    return $text;
}

/**
 * Make one "name=value" part of a query string safe to log.
 *
 * @param  string $pair  One part, still percent-encoded
 * @return string
 */
function _g2ml_redactLogParameter(string $pair): string
{
    if ($pair === '')
    {
        return '';
    }

    // Load the rules for names that may keep their value, and find the first "=".
    $rules      = g2ml_logSafeParameterRules();
    $equalsAt   = strpos($pair, '=');

    if ($equalsAt === false)
    {
        // A part with no "=" could itself be the secret.
        if (isset($rules[strtolower($pair)]))
        {
            return $pair;
        }

        // Not a name on the list, so hide the whole part.
        return '[redacted]';
    }

    // Split the part at the first "=" into a name and a value.
    $name        = substr($pair, 0, $equalsAt);
    $value       = substr($pair, $equalsAt + 1);
    $decodedName = _g2ml_logDecode($name);
    $lowerName   = strtolower($decodedName);

    // A name on the list may keep its value, if the value fits its rule.
    if (isset($rules[$lowerName]))
    {
        $decodedValue = _g2ml_logDecode($value);

        // The value fits the rule and does not look like a secret, so keep it as written.
        if (preg_match($rules[$lowerName], $decodedValue) === 1 && !_g2ml_logLooksSecret($decodedValue))
        {
            return $name . '=' . $value;
        }

        // The value does not fit the rule or looks like a secret, so hide it.
        return $name . '=[redacted]';
    }

    // Keep an unknown name (it helps with fault finding) only when it looks
    // like an ordinary parameter name.
    if (preg_match('/^[A-Za-z0-9_.\[\]-]{1,40}$/D', $decodedName) !== 1 || _g2ml_logLooksSecret($decodedName))
    {
        $name = '[redacted]';
    }

    // With nothing after the "=", there is no value to hide, so keep just the name and the "=".
    if ($value === '')
    {
        return $name . '=';
    }

    return $name . '=[redacted]';
}

/**
 * Make the path part of an address safe to log.
 *
 * The path is kept, with three exceptions: everything after a "reset-password",
 * "verify-email", "invite" or "unsubscribe" part is replaced, because only a
 * token would follow it; a part that looks like a token or an API key is
 * replaced; and so is a part that hides a query string by percent-encoding it.
 *
 * @param  string $path
 * @return string
 */
function _g2ml_redactLogPath(string $path): string
{
    $secretFollows = ['reset-password', 'verify-email', 'invite', 'unsubscribe'];
    $redactRest    = false;
    $parts         = explode('/', $path);

    // Check each part of the path in turn.
    foreach ($parts as $index => $part)
    {
        if ($part === '')
        {
            continue;
        }

        // Undo any percent-encoding so a hidden secret can be seen.
        $decoded = _g2ml_logDecode($part);

        // Hide this part when a marker word came before it, when it looks like a secret, or when it holds one of ? & = # (a query string hidden by encoding).
        if ($redactRest || _g2ml_logLooksSecret($decoded) || strpbrk($decoded, '?&=#') !== false)
        {
            $parts[$index] = '[redacted]';
        }

        $plainPart  = _g2ml_logEncodeControls($decoded); // No new lines or null bytes in a log (#347).
        $maskedPart = g2ml_maskLogEmails($plainPart); // An address in this part of the path (#347).

        if ($parts[$index] !== '[redacted]' && $maskedPart !== $plainPart) // There was one.
        {
            $parts[$index] = $maskedPart; // Keep the masked form, one part at a time.
        }

        // A part such as "invite" means everything after it is a token, so hide the rest.
        if (in_array(strtolower($decoded), $secretFollows, true))
        {
            $redactRest = true;
        }
    }

    return implode('/', $parts);
}

/**
 * Make a web address safe to write to a log.
 *
 * Accepts a full address ("https://host/path?query") or a request path
 * ("/path?query"). Anything else is treated as a path.
 *
 * @param  string|null $url  The address
 * @return string|null       The address with secret values replaced, or null
 */
function g2ml_redactLogURL(?string $url): ?string
{
    if ($url === null || $url === '')
    {
        return $url;
    }

    // Start with no fragment (the part after "#").
    $fragment = '';
    $hashAt   = strpos($url, '#');

    // There is a fragment, so cut it off and keep only whether it had content.
    if ($hashAt !== false)
    {
        $fragment = '#';

        // Something follows the "#", so show that it was hidden. A bare "#" is kept as it is.
        if ($hashAt < strlen($url) - 1)
        {
            $fragment = '#[redacted]';
        }

        // Keep only what comes before the "#".
        $url = substr($url, 0, $hashAt);
    }

    // Start with no query string (the part after "?").
    $query      = null;
    $questionAt = strpos($url, '?');

    // There is a query string, so cut it off and keep it for later.
    if ($questionAt !== false)
    {
        $query = substr($url, $questionAt + 1);
        $url   = substr($url, 0, $questionAt);
    }

    // The part before the path (scheme and host) starts empty.
    $start = '';
    $found = [];

    // The address begins with a scheme and host such as "https://host".
    if (preg_match('~^((?:[A-Za-z][A-Za-z0-9+.-]*:)?//)([^/]*)~', $url, $found) === 1)
    {
        $host = $found[2];
        $atAt = strrpos($host, '@');

        // The host carries a user name or password before an "@", so hide that part.
        if ($atAt !== false)
        {
            $host = '[redacted]@' . substr($host, $atAt + 1);
        }

        // Keep the scheme and host, and take them off the front of the address.
        $start = $found[1] . $host;
        $url   = substr($url, strlen($found[0]));
    }

    // Hide secrets in the path and put the scheme and host back in front.
    $safe = $start . _g2ml_redactLogPath($url);

    // Add the cleaned query string back, if there was one.
    if ($query !== null)
    {
        $safeParts = [];

        // Clean each "name=value" part on its own.
        foreach (explode('&', $query) as $pair)
        {
            $safeParts[] = _g2ml_redactLogParameter($pair);
        }

        // Join the cleaned parts back into a query string.
        $safe .= '?' . implode('&', $safeParts);
    }

    return g2ml_maskLogEmails($safe . $fragment); // Addresses anywhere else, such as a campaign value (#347).
}

/**
 * Make free text (an error message or a backtrace) safe to write to a log, by
 * cleaning every web address and query-string value found inside it. Other
 * text, including file paths, is left as it is.
 *
 * If the text cannot be checked, none of it is kept.
 *
 * @param  string $text
 * @return string
 */
function g2ml_redactLogText(string $text): string
{
    return g2ml_maskLogEmails(g2ml_redactLogSecrets($text)); // Secrets first, then e-mail addresses (#347).
}

/**
 * The secrets half of g2ml_redactLogText(). It is called on its own only for
 * the API request log's stored request body, which keeps e-mail addresses
 * written outside web addresses.
 *
 * @param  string $text
 * @return string
 */
function g2ml_redactLogSecrets(string $text): string
{
    $unchecked = '[text removed: it could not be checked for secrets]';

    // 1. Full web addresses.
    $result = preg_replace_callback(
        '~\bhttps?://[^\s"\'<>`|]+~i',
        function (array $match): string
        {
            return (string) g2ml_redactLogURL($match[0]);
        },
        $text
    );

    // The search failed (it gave null), so none of the text is kept.
    if ($result === null)
    {
        return $unchecked;
    }

    // 2. Query-string values in an address written without "https://".
    $result = preg_replace_callback(
        '~([?&#])([A-Za-z0-9_.%\[\]-]{1,80}=[^&#\s"\'<>`|]*)~',
        function (array $match): string
        {
            return $match[1] . _g2ml_redactLogParameter($match[2]);
        },
        $result
    );

    // The search failed (it gave null), so none of the text is kept.
    if ($result === null)
    {
        return $unchecked;
    }

    // 3. A secret named without any "?" before it, a token written as part of
    //    a path, and an API key wherever it appears. A path ending in a file
    //    name such as "invite/index.php" is a file, not a token.
    $result = preg_replace(
        [
            '~\b((?:access_token|refresh_token|install_token|token|api_?key|password|secret)=)(?!\[redacted\])[^&#\s"\'<>`|?][^&#\s"\'<>`|]*~i',
            '~(/(?:reset-password|verify-email|invite|unsubscribe)/)(?![A-Za-z0-9_-]+\.(?:php|js|css|html)\b)[^/?&#\s"\'<>`|]+~i',
            '~g2ml_[A-Za-z0-9_-]{8}_[A-Za-z0-9_-]{20,}~',
        ],
        [
            '$1[redacted]',
            '$1[redacted]',
            '[redacted]',
        ],
        $result
    );

    // The search failed (it gave null), so none of the text is kept.
    if ($result === null)
    {
        return $unchecked;
    }

    return $result;
}

/**
 * Clean every piece of text inside a list of log details, however deeply it
 * is nested. Names and numbers are left as they are.
 *
 * The 'trackingParams' entry keeps its campaign values, which are recorded on
 * purpose for click statistics, taken only from a fixed list of names
 * (g2ml_extractTrackingParams()); only e-mail addresses in them are masked.
 * Values named 'email', 'recipient' or 'senderEmail' are single addresses, and
 * one that is not a valid address is not kept at all (#348).
 *
 * @param  array<mixed> $data
 * @param  bool         $emailsOnly  true to mask e-mail addresses and change nothing else
 * @return array<mixed>
 */
function g2ml_redactLogData(array $data, bool $emailsOnly = false): array
{
    $safe = []; // The cleaned list, in the same order.

    foreach ($data as $key => $value) // Each entry.
    {
        $safeKey = $key; // The name, normally unchanged.

        if (is_string($key)) // A name that is text.
        {
            $safeKey = g2ml_maskLogEmails($key); // A name can hold an address too (#347).
        }

        if (is_array($value)) // A list inside the list.
        {
            $childEmailsOnly = $emailsOnly; // Carried down.

            if ($key === 'trackingParams') // Campaign values.
            {
                $childEmailsOnly = true; // Only addresses are masked.
            }

            $value = g2ml_redactLogData($value, $childEmailsOnly); // Clean it too.
        }
        elseif (is_string($value)) // Text.
        {
            if (in_array($key, ['email', 'recipient', 'senderEmail'], true)) // An address.
            {
                $value = g2ml_maskLogEmailField($value); // Masked, whole if need be.
            }
            elseif ($emailsOnly || $key === 'trackingParams') // Campaign values.
            {
                $value = g2ml_maskLogEmails($value); // Addresses only.
            }
            else
            {
                $value = g2ml_redactLogText($value); // Secrets and addresses.
            }
        }

        $safe[$safeKey] = $value; // Numbers and the like are unchanged.
    }

    return $safe; // The cleaned list.
}
