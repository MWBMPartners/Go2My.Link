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
 * ↩️ Go2My.Link — Putting back what a person typed after a refused form
 * ============================================================================
 *
 * Owner decision D-094 (#337, WCAG 2.2 criteria 2.2.1 and 3.3.7). A form is
 * refused when its security token (see the CSRF section of security.php) has
 * run out or is unknown, or, on the dashboard, when the sign-in has run out.
 * Before this file, everything the person typed was then lost. Now it is put
 * back in the form, with a fresh token, and the person is asked to check it
 * and send it again. NOTHING is ever saved or done with the values: they only
 * fill in the form.
 *
 * Two cases:
 *
 *   1. The token was refused, but the person is still on the page's own
 *      terms (still signed in as the same person, or still signed out). The
 *      page calls g2ml_formTypedBack() in its "token refused" branch and
 *      fills the form from what it returns. Nothing is kept on the server.
 *
 *   2. The dashboard sign-in ran out. requireAuth() (auth.php) calls
 *      g2ml_formStashAfterSignInEnded() before it sends the person to sign in.
 *      The typed values are kept in the person's own session for at most
 *      G2ML_FORM_STASH_SECONDS (one hour), tied to the account that was signed
 *      in and to the exact page address. When that SAME account signs in again
 *      and opens that SAME address, g2ml_formTypedBack() hands the values back
 *      once and removes them. A different account never gets them, and
 *      signing in as a different account removes them at once.
 *
 * Safety rules, all checked here so no page has to remember them:
 *
 *   - Only a request that really came from our own site is answered. The
 *     browser's Origin header must name this exact host, or, where it sends
 *     no Origin, Sec-Fetch-Site must say "same-origin". When neither is sent,
 *     nothing is put back (the form is still refused as before). A page on
 *     another website, or on one of our other addresses under the same
 *     domain, cannot therefore fill our forms with words of its choosing.
 *   - Every form carries a hidden "owner" mark (printed by g2ml_csrfField()):
 *     a keyed hash of the account the form was shown to, or of "signed out".
 *     Values are put back only when the mark matches the person the request
 *     is now for, so one person's typing is never shown inside another
 *     person's sign-in.
 *   - Passwords, tokens, card numbers, keys, secrets and the anti-robot
 *     answers are never put back or kept, whatever the page asks for
 *     (g2ml_formFieldIsSecret()).
 *   - Only text, or a list of text one level deep, in valid UTF-8, within the
 *     size limits below.
 *   - The values are returned unescaped, like g2ml_postedText(): the page
 *     escapes them where it prints them, as it already does for its own
 *     values.
 *
 * Tokens stay single-use and every rate limit stays as it was: nothing here
 * accepts a token or counts an attempt.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #337 (D-094)
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// Compares the real resolved paths, not just the file names. Comparing names
// wrongly fired when a different file with the same name was the script being
// run (#198). realpath('') returns the current folder, hence the empty check.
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
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__)) // Opened directly.
{
    header('Location: https://go2my.link'); // Send the visitor to the site.
    exit; // And stop.
}
unset($g2mlGuardScriptPath); // Keep the global scope clean.

// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php';

if (!defined('G2ML_FORM_OWNER_FIELD'))
{
    // The name of the hidden owner mark printed by g2ml_csrfField().
    define('G2ML_FORM_OWNER_FIELD', '_g2ml_form_owner');
}

if (!defined('G2ML_FORM_STASH_SECONDS'))
{
    // How long typed values wait for the person to sign in again: one hour.
    define('G2ML_FORM_STASH_SECONDS', 3600);
}

if (!defined('G2ML_FORM_REFILL_MAX_FIELDS'))
{
    // The most fields one form can have put back. The largest form has about 25.
    define('G2ML_FORM_REFILL_MAX_FIELDS', 100);
}

if (!defined('G2ML_FORM_REFILL_MAX_FIELD_BYTES'))
{
    // The longest single value put back: 200 KB, more than the custom page HTML allows.
    define('G2ML_FORM_REFILL_MAX_FIELD_BYTES', 204800);
}

if (!defined('G2ML_FORM_STASH_MAX_BYTES'))
{
    // The most typed text kept on the server for one person: 256 KB.
    define('G2ML_FORM_STASH_MAX_BYTES', 262144);
}

/**
 * The secret used to make owner marks.
 *
 * The site's ENCRYPTION_SALT when it is set, so a mark still matches after
 * the person's session data was lost. Otherwise a random value kept in the
 * session, which still keeps different accounts apart.
 *
 * @return string  A secret of at least 32 characters
 */
function g2ml_formOwnerSecret(): string
{
    // The site's own secret, when the server has one configured.
    if (defined('ENCRYPTION_SALT') && is_string(ENCRYPTION_SALT) && strlen(ENCRYPTION_SALT) >= 32 && strpos(ENCRYPTION_SALT, 'CHANGE_ME') === false)
    {
        // Mixed with a fixed label so this use cannot be confused with encryption.
        return hash('sha256', 'g2ml-form-owner-secret|' . ENCRYPTION_SALT);
    }

    // No site secret: make one for this session once. It lives in the session,
    // so the session is started now if it was put off (#369).
    if (function_exists('g2ml_sessionStartNow'))
    {
        g2ml_sessionStartNow();
    }

    if (!isset($_SESSION['_g2ml_form_owner_secret']) || !is_string($_SESSION['_g2ml_form_owner_secret']) || strlen($_SESSION['_g2ml_form_owner_secret']) < 32)
    {
        // 📖 Reference: https://www.php.net/manual/en/function.random-bytes.php
        $_SESSION['_g2ml_form_owner_secret'] = bin2hex(random_bytes(32));
    }

    // The session's own secret.
    return $_SESSION['_g2ml_form_owner_secret'];
}

/**
 * The owner mark for an account, or for "signed out" when $userUID is 0.
 *
 * @param  int    $userUID  The account number, or 0 for a signed-out visitor
 * @return string           64 hexadecimal characters
 *
 * 📖 Reference: https://www.php.net/manual/en/function.hash-hmac.php
 */
function g2ml_formOwnerMark(int $userUID): string
{
    // A keyed hash: nobody without the secret can make the mark for another account.
    return hash_hmac('sha256', 'g2ml-form-owner|' . $userUID, g2ml_formOwnerSecret());
}

/**
 * The account the current request is for, or 0 when nobody is signed in.
 *
 * @return int
 */
function g2ml_formCurrentOwner(): int
{
    // page_init.php has already checked the sign-in against the database.
    if (isset($_SESSION['user_uid']) && (int) $_SESSION['user_uid'] > 0)
    {
        // The signed-in account.
        return (int) $_SESSION['user_uid'];
    }

    // Signed out.
    return 0;
}

/**
 * The hidden owner mark for the form being printed. g2ml_csrfField() adds it.
 *
 * @return string  One hidden input element
 */
function g2ml_formOwnerField(): string
{
    // The mark for whoever the form is being shown to now.
    $mark = g2ml_formOwnerMark(g2ml_formCurrentOwner());

    // 📖 Reference: https://www.php.net/manual/en/function.htmlspecialchars.php
    return '<input type="hidden" name="' . G2ML_FORM_OWNER_FIELD . '" value="' . htmlspecialchars($mark, ENT_QUOTES, 'UTF-8') . '">';
}

/**
 * Whether a posted owner mark belongs to the given account.
 *
 * @param  array<string, mixed> $posted   The posted fields
 * @param  int                  $userUID  The account the values may be given to (0 = signed out)
 * @return bool
 */
function g2ml_formOwnerMatches(array $posted, int $userUID): bool
{
    // No mark, or a mark that is not text: the form did not come from g2ml_csrfField().
    if (!isset($posted[G2ML_FORM_OWNER_FIELD]) || !is_string($posted[G2ML_FORM_OWNER_FIELD]))
    {
        return false;
    }

    // Compared in constant time.
    // 📖 Reference: https://www.php.net/manual/en/function.hash-equals.php
    return hash_equals(g2ml_formOwnerMark($userUID), $posted[G2ML_FORM_OWNER_FIELD]);
}

/**
 * Whether the request was sent by a page of this exact site.
 *
 * Rules (D-094):
 *   - An Origin header, when sent, must be this request's own scheme and
 *     host (with port, if any). "null" is refused: a sandboxed frame on any
 *     website sends that.
 *   - A Sec-Fetch-Site header, when sent, must be "same-origin". "same-site"
 *     is refused, because it includes our other addresses under the same
 *     domain.
 *   - At least one of the two must be sent. Every current browser sends
 *     Origin with a form posted by POST, but an old one may not, and then
 *     nothing is put back.
 *
 * @param  array<string, mixed> $server  $_SERVER, or a test's copy of it
 * @return bool
 *
 * 📖 Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Origin
 * 📖 Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Sec-Fetch-Site
 */
function g2ml_formRequestIsOwnSite(array $server): bool
{
    // The host the browser sent this request to.
    $host = '';

    // Only a text value counts.
    if (isset($server['HTTP_HOST']) && is_string($server['HTTP_HOST']))
    {
        // Host names are not case-sensitive.
        $host = strtolower($server['HTTP_HOST']);
    }

    // No host: nothing to compare with.
    if ($host === '')
    {
        return false;
    }

    // Whether this request itself came over HTTPS, by the same rule as the
    // sign-in cookie's Secure flag (environment.php): HTTPS set by the web
    // server, or X-Forwarded-Proto "https" from a proxy in front of it, or the
    // live site, which is always served over HTTPS.
    $scheme = 'http';

    // The web server sets HTTPS to "on" (or "1") for a secure request.
    if (isset($server['HTTPS']) && is_string($server['HTTPS']) && $server['HTTPS'] !== '' && strtolower($server['HTTPS']) !== 'off')
    {
        // A secure request.
        $scheme = 'https';
    }

    // A proxy in front of the web server says the visitor used HTTPS.
    if (isset($server['HTTP_X_FORWARDED_PROTO']) && $server['HTTP_X_FORWARDED_PROTO'] === 'https')
    {
        // A secure request.
        $scheme = 'https';
    }

    // The cookie rule itself, where the running copy's environment is known.
    if (function_exists('g2ml_sessionCookieSecure') && function_exists('g2ml_getEnvironment') && g2ml_sessionCookieSecure(g2ml_getEnvironment(), $server))
    {
        // The live site, or a test copy reached over HTTPS.
        $scheme = 'https';
    }

    // Set to true once a header has vouched for the request.
    $vouched = false;

    // The Origin header, when the browser sent one.
    if (isset($server['HTTP_ORIGIN']))
    {
        // Anything but this exact text is refused.
        if (!is_string($server['HTTP_ORIGIN']) || strtolower($server['HTTP_ORIGIN']) !== $scheme . '://' . $host)
        {
            return false;
        }

        // Origin names this site.
        $vouched = true;
    }

    // The Sec-Fetch-Site header, when the browser sent one.
    if (isset($server['HTTP_SEC_FETCH_SITE']))
    {
        // Only "same-origin" is accepted.
        if (!is_string($server['HTTP_SEC_FETCH_SITE']) || $server['HTTP_SEC_FETCH_SITE'] !== 'same-origin')
        {
            return false;
        }

        // Sec-Fetch-Site vouches too.
        $vouched = true;
    }

    // Neither header: refuse, because the request cannot be shown to be ours.
    return $vouched;
}

/**
 * Whether a field must never be put back or kept, whatever the page asks.
 *
 * @param  string $name  The field's name
 * @return bool
 */
function g2ml_formFieldIsSecret(string $name): bool
{
    // Compared in lower case, so "Password" and "PASSWORD" are caught too.
    $lowerName = strtolower($name);

    // Parts of a name that mean the value is a secret, or a one-time answer.
    $secretParts = ['password', 'passwd', 'passphrase', 'token', 'csrf', 'card', 'cvc', 'cvv', 'iban', 'key', 'secret', 'salt', 'otp', 'captcha', 'turnstile', 'g-recaptcha', '_g2ml_'];

    // Any one of them is enough.
    foreach ($secretParts as $part)
    {
        // The part appears somewhere in the name.
        if (strpos($lowerName, $part) !== false)
        {
            return true;
        }
    }

    // Short words that are secrets only as a whole word of the name: "pass",
    // "pwd" and "pin" (as in "pass", "new_pwd", "card-pin", "userPass" or
    // "pinCode"), but not inside "passage", "compass", "bypass" or "pinned".
    // A word is bounded by the start or end of the name, "_", "-", "[", "]",
    // ".", a space or a digit, or by a capital letter starting a word.
    // 📖 Reference: https://www.php.net/manual/en/regexp.reference.assertions.php
    $shortWordRules = [
        '/(?:^|[_\-\[\]. 0-9])(?:pass|pwd|pin)(?=$|[_\-\[\]. 0-9])/i', // Separated by punctuation, any case.
        '/(?<=[a-z0-9])(?:Pass|Pwd|Pin)(?=$|[^a-z])/', // The last word of a camelCase name, such as userPass.
        '/(?:^|[_\-\[\]. 0-9])(?:pass|pwd|pin|Pass|Pwd|Pin)(?=[A-Z])/', // The first word of one, such as pinCode.
    ];

    // Any one of them is enough.
    foreach ($shortWordRules as $rule)
    {
        // The short word stands on its own in the name.
        if (preg_match($rule, $name) === 1)
        {
            return true;
        }
    }

    // Not a secret.
    return false;
}

/**
 * One posted value, if it is safe to put back: text, or a one-level list of
 * text, in valid UTF-8 and within the size limit.
 *
 * @param  mixed $value  The posted value
 * @return string|array<string|int, string>|null  The value, or null to leave it out
 */
function g2ml_formSafeValue(mixed $value): string|array|null
{
    // Plain text.
    if (is_string($value))
    {
        // Too long, or not valid UTF-8: left out.
        // 📖 Reference: https://www.php.net/manual/en/function.mb-check-encoding.php
        if (strlen($value) > G2ML_FORM_REFILL_MAX_FIELD_BYTES || !mb_check_encoding($value, 'UTF-8'))
        {
            return null;
        }

        // Safe to put back.
        return $value;
    }

    // Anything that is neither text nor a list: left out.
    if (!is_array($value))
    {
        return null;
    }

    // A list: every entry must be safe text.
    $list = [];

    // Each entry in turn.
    foreach ($value as $entryKey => $entryValue)
    {
        // A list inside a list, or a bad entry: the whole field is left out.
        if (!is_string($entryValue) || strlen($entryValue) > G2ML_FORM_REFILL_MAX_FIELD_BYTES || !mb_check_encoding($entryValue, 'UTF-8'))
        {
            return null;
        }

        // A key that is text must be valid UTF-8 too.
        if (is_string($entryKey) && !mb_check_encoding($entryKey, 'UTF-8'))
        {
            return null;
        }

        // Kept.
        $list[$entryKey] = $entryValue;
    }

    // The safe list.
    return $list;
}

/**
 * The posted values that may be put back, out of the names a page asks for.
 *
 * @param  array<string, mixed> $posted        The posted fields
 * @param  array<int, string>   $allowedNames  The page's own field names
 * @return array<string, string|array<string|int, string>>
 */
function g2ml_formSafeValues(array $posted, array $allowedNames): array
{
    // The values to give back.
    $safe = [];

    // Each field the page asked for, up to the limit.
    foreach (array_slice($allowedNames, 0, G2ML_FORM_REFILL_MAX_FIELDS) as $name)
    {
        // Secret fields and fields that were not sent are skipped (every name is text, by the parameter's type).
        if (g2ml_formFieldIsSecret($name) || !array_key_exists($name, $posted))
        {
            continue;
        }

        // The value, if it is safe.
        $value = g2ml_formSafeValue($posted[$name]);

        // Only safe values are kept.
        if ($value !== null)
        {
            $safe[$name] = $value;
        }
    }

    // What may be put back.
    return $safe;
}

/**
 * Whether every field in $mustMatch has exactly that value in $values.
 *
 * A page with several forms uses it to tell them apart, for example
 * ['form_type' => 'info'] on the profile page.
 *
 * @param  array<string, mixed>  $values     The values found
 * @param  array<string, string> $mustMatch  Field name => required value
 * @return bool
 */
function g2ml_formValuesMatch(array $values, array $mustMatch): bool
{
    // Each required field in turn.
    foreach ($mustMatch as $name => $required)
    {
        // Missing or different: not this form.
        if (!isset($values[$name]) || !is_string($values[$name]) || $values[$name] !== (string) $required)
        {
            return false;
        }
    }

    // All matched.
    return true;
}

/**
 * The typed values to put back into a form, or null when there are none.
 *
 * Call it in two places on a page:
 *   - in the branch where the page REFUSED a posted form because of its
 *     token: it returns what was just posted, if the safety rules allow;
 *   - where the page shows the form on an ordinary visit (GET): it returns
 *     values kept when the dashboard sign-in ran out, once, to the same
 *     account at the same address.
 *
 * The page fills its form from the answer and shows
 * g2ml_formRefillNotice(). It must never save or act on these values.
 *
 * @param  array<int, string>    $allowedNames  The form's own field names
 * @param  array<string, string> $mustMatch     Fields that tell this form apart from others on the page
 * @return array<string, string|array<string|int, string>>|null
 */
function g2ml_formTypedBack(array $allowedNames, array $mustMatch = []): ?array
{
    // The request method, in capitals.
    $method = '';

    // Only a text value counts.
    if (isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']))
    {
        // Normalised.
        $method = strtoupper($_SERVER['REQUEST_METHOD']);
    }

    // Case 1: a posted form that the page refused.
    if ($method === 'POST')
    {
        // Only from our own site.
        if (!g2ml_formRequestIsOwnSite($_SERVER))
        {
            // Recorded without any of the values.
            g2ml_serverLog('[Go2My.Link] NOTICE: typed values were not put back into a refused form: the request did not show it came from this site (D-094).');

            // Nothing is put back.
            return null;
        }

        // Only to the person the form was shown to.
        if (!g2ml_formOwnerMatches($_POST, g2ml_formCurrentOwner()))
        {
            // Nothing is put back.
            return null;
        }

        // Only the right form on a page with several.
        if (!g2ml_formValuesMatch($_POST, $mustMatch))
        {
            // Nothing is put back.
            return null;
        }

        // The safe values.
        $values = g2ml_formSafeValues($_POST, $allowedNames);

        // Nothing safe to put back: the page shows its usual refusal.
        if (count($values) === 0)
        {
            return null;
        }

        // Remembered for g2ml_formRefillNotice().
        $GLOBALS['_g2ml_form_refilled'] = 'refused';

        // Given back.
        return $values;
    }

    // Case 2: an ordinary visit after signing in again.
    if ($method === 'GET')
    {
        // Values kept for this account and address, if any.
        return g2ml_formStashTake($allowedNames, $mustMatch);
    }

    // Any other method: nothing.
    return null;
}

/**
 * The words to show above a form that has been filled in again, or '' when
 * nothing was put back in this request.
 *
 * @return string  Plain text; escape it where it is printed
 */
function g2ml_formRefillNotice(): string
{
    // Nothing was put back.
    if (!isset($GLOBALS['_g2ml_form_refilled']))
    {
        return '';
    }

    // Put back after signing in again.
    if ($GLOBALS['_g2ml_form_refilled'] === 'signin')
    {
        return g2ml_words('form.refill_after_signin', 'You were signed out when you sent this form, so it was not saved then. We have put back what you typed, apart from any passwords. If you may have sent it twice, check first whether the change is already there. Then send the form again if it is still needed.');
    }

    // Put back after the form's security check ran out.
    return g2ml_words('form.refill_after_refusal', 'This copy of the form had been open too long, or was already used, so this send was not saved. We have put back what you typed, apart from any passwords. If you may have sent it twice, check first whether the change is already there. Then send the form again if it is still needed.');
}

/**
 * Keep the typed values of a dashboard form whose sign-in has just run out,
 * so they can be put back once the same person signs in again.
 *
 * Called by requireAuth() (auth.php) before it sends the person to sign in.
 * Kept only when: the request is a POST from our own site; the account whose
 * sign-in ran out is known; and the form's owner mark is that account's.
 *
 * @param  int $endedUserUID  The account whose sign-in ran out in this request (0 = none)
 * @return bool               True if values were kept
 */
function g2ml_formStashAfterSignInEnded(int $endedUserUID): bool
{
    // Only a POST is kept.
    if (!isset($_SERVER['REQUEST_METHOD']) || !is_string($_SERVER['REQUEST_METHOD']) || strtoupper($_SERVER['REQUEST_METHOD']) !== 'POST')
    {
        return false;
    }

    // Nobody's sign-in ran out in this request (for example the session data was lost).
    if ($endedUserUID <= 0)
    {
        return false;
    }

    // Only from our own site.
    if (!g2ml_formRequestIsOwnSite($_SERVER))
    {
        // Recorded without any of the values.
        g2ml_serverLog('[Go2My.Link] NOTICE: typed values were not kept after a sign-in ran out: the request did not show it came from this site (D-094).');

        // Not kept.
        return false;
    }

    // Only when the form was shown to that same account.
    if (!g2ml_formOwnerMatches($_POST, $endedUserUID))
    {
        return false;
    }

    // Every posted field that is not secret.
    $names = [];

    // Each posted field name.
    foreach (array_keys($_POST) as $name)
    {
        // Only text names.
        if (is_string($name))
        {
            $names[] = $name;
        }
    }

    // The safe values, within the field limit.
    $values = g2ml_formSafeValues($_POST, $names);

    // Nothing worth keeping.
    if (count($values) === 0)
    {
        return false;
    }

    // Measured as the stored text would be.
    $encoded = json_encode($values);

    // Too much text to keep in the session.
    if (!is_string($encoded) || strlen($encoded) > G2ML_FORM_STASH_MAX_BYTES)
    {
        // Recorded without any of the values.
        g2ml_serverLog('[Go2My.Link] NOTICE: typed values were not kept after a sign-in ran out: too much text (D-094).');

        // Not kept.
        return false;
    }

    // The address the form was sent to.
    $address = '';

    // Only a text value counts.
    if (isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI']))
    {
        // The path and query, exactly as sent.
        $address = $_SERVER['REQUEST_URI'];
    }

    // The values are kept in the session: start it if it was put off (#369).
    if (function_exists('g2ml_sessionStartNow'))
    {
        g2ml_sessionStartNow();
    }

    // One set only: a newer refused form replaces an older one.
    $_SESSION['_g2ml_form_stash'] = [
        'userUID' => $endedUserUID,
        'address' => $address,
        'values'  => $values,
        'expires' => time() + G2ML_FORM_STASH_SECONDS,
    ];

    // Kept.
    return true;
}

/**
 * Hand back, once, values kept by g2ml_formStashAfterSignInEnded().
 *
 * @param  array<int, string>    $allowedNames  The form's own field names
 * @param  array<string, string> $mustMatch     Fields that tell this form apart
 * @return array<string, string|array<string|int, string>>|null
 */
function g2ml_formStashTake(array $allowedNames, array $mustMatch): ?array
{
    // Expired sets are removed first.
    g2ml_formStashTidy();

    // Nothing kept.
    if (!isset($_SESSION['_g2ml_form_stash']) || !is_array($_SESSION['_g2ml_form_stash']))
    {
        return null;
    }

    // The kept set.
    $stash = $_SESSION['_g2ml_form_stash'];

    // A damaged set is thrown away.
    if (!isset($stash['userUID'], $stash['address'], $stash['values']) || !is_int($stash['userUID']) || !is_string($stash['address']) || !is_array($stash['values']))
    {
        // Removed.
        unset($_SESSION['_g2ml_form_stash']);

        // Nothing to give.
        return null;
    }

    // Only to the same account, signed in now.
    if ($stash['userUID'] <= 0 || $stash['userUID'] !== g2ml_formCurrentOwner())
    {
        return null;
    }

    // The address of this visit.
    $address = '';

    // Only a text value counts.
    if (isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI']))
    {
        // The path and query, exactly as sent.
        $address = $_SERVER['REQUEST_URI'];
    }

    // Only at the same address the form was sent to.
    if ($stash['address'] === '' || !hash_equals($stash['address'], $address))
    {
        return null;
    }

    // Only the right form on a page with several.
    if (!g2ml_formValuesMatch($stash['values'], $mustMatch))
    {
        return null;
    }

    // Used once: removed before it is given.
    unset($_SESSION['_g2ml_form_stash']);

    // Filtered again by the page's own names, and the secret rule again.
    $values = g2ml_formSafeValues($stash['values'], $allowedNames);

    // Nothing this form can use.
    if (count($values) === 0)
    {
        return null;
    }

    // Remembered for g2ml_formRefillNotice().
    $GLOBALS['_g2ml_form_refilled'] = 'signin';

    // Given back.
    return $values;
}

/**
 * Remove kept values that have expired. page_init.php calls it on every
 * request, so nothing waits longer than G2ML_FORM_STASH_SECONDS once the
 * session is used again.
 *
 * @param  int|null $now  The time (Unix seconds); null means now. Tests pass a later time.
 * @return void
 */
function g2ml_formStashTidy(?int $now = null): void
{
    // Nothing kept.
    if (!isset($_SESSION['_g2ml_form_stash']))
    {
        return;
    }

    // The current time, unless a test gave one.
    if ($now === null)
    {
        $now = time();
    }

    // A damaged set, or one past its time, is removed.
    if (!is_array($_SESSION['_g2ml_form_stash']) || !isset($_SESSION['_g2ml_form_stash']['expires']) || !is_int($_SESSION['_g2ml_form_stash']['expires']) || $_SESSION['_g2ml_form_stash']['expires'] < $now)
    {
        unset($_SESSION['_g2ml_form_stash']);
    }
}

/**
 * Remove kept values unless they belong to this account. loginUser()
 * (auth.php) calls it, so signing in as someone else removes them at once.
 *
 * @param  int $userUID  The account that has just signed in
 * @return void
 */
function g2ml_formStashKeepOnlyFor(int $userUID): void
{
    // Nothing kept.
    if (!isset($_SESSION['_g2ml_form_stash']))
    {
        return;
    }

    // Kept for a different account, or damaged: removed.
    if (!is_array($_SESSION['_g2ml_form_stash']) || !isset($_SESSION['_g2ml_form_stash']['userUID']) || $_SESSION['_g2ml_form_stash']['userUID'] !== $userUID)
    {
        unset($_SESSION['_g2ml_form_stash']);
    }
}

/**
 * For a page that fills its form straight from $_POST. Call it:
 *   - where the page has REFUSED a posted form's token: each named field in
 *     $_POST is replaced by the value put back, or removed when nothing may
 *     be put back, so values sent from another website are never shown;
 *   - on an ordinary visit (GET), before the form is drawn: values kept when
 *     the dashboard sign-in ran out are written into $_POST so the form shows
 *     them. Every page does its work only for a POST, so on a GET these
 *     values are only ever shown, never acted on.
 *
 * @param  array<int, string>    $fieldNames  The form's own field names
 * @param  array<string, string> $mustMatch   Fields that tell this form apart
 * @return bool                               True if values were put back
 */
function g2ml_formRefillPosted(array $fieldNames, array $mustMatch = []): bool
{
    // The safe values, or null.
    $typedBack = g2ml_formTypedBack($fieldNames, $mustMatch);

    // Whether this is the refused POST (fields are removed) or a visit (left alone).
    $isPost = (isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) && strtoupper($_SERVER['REQUEST_METHOD']) === 'POST');

    // Each named field in turn.
    foreach ($fieldNames as $name)
    {
        // A value that may be put back replaces what was there.
        if ($typedBack !== null && array_key_exists($name, $typedBack))
        {
            $_POST[$name] = $typedBack[$name];
        }
        elseif ($isPost) // On the refused POST anything else is removed.
        {
            unset($_POST[$name]);
        }
    }

    // Whether anything was put back.
    return $typedBack !== null;
}

/**
 * One text value from a refill answer, or $default when it is missing or a list.
 *
 * @param  array<string, mixed>|null $values   The answer from g2ml_formTypedBack()
 * @param  string                    $name     The field name
 * @param  string                    $default  What to use instead
 * @return string
 */
function g2ml_formRefillText(?array $values, string $name, string $default = ''): string
{
    // A text value was put back.
    if ($values !== null && isset($values[$name]) && is_string($values[$name]))
    {
        return $values[$name];
    }

    // Otherwise the page's own value.
    return $default;
}
