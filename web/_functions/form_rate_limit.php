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
 * 🚦 Go2My.Link — Public Form and Visitor Rate Limiting
 * ============================================================================
 *
 * Counts, per IP address, the things on the public site that an automated
 * script can abuse, in tblFormAttempts:
 *
 *   - registration, the contact form and forgot-password (#212), refused once
 *     a per-IP-per-hour setting is reached
 *   - links made on the home page (#332), refused once the hourly or daily
 *     setting is reached
 *   - the one-off organisation-choice page (#247, D-040), refused the same way
 *     as the three forms
 *   - failed sign-ins (#332), which are never refused here: after enough of
 *     them the sign-in page asks for a CAPTCHA
 *   - wrong passwords against one ACCOUNT (#455, D-171), which are refused
 *     after a limit. These are counted per account, not per address: see
 *     g2ml_signInCountHash() and loginUser() in auth.php
 *
 * WHAT HAPPENS WHEN THE COUNT CANNOT BE TAKEN (database fault, no lock, table
 * missing). The forms and the link form refuse ("fail closed"): each writes to
 * the database or sends email for a stranger, and this is their only limit
 * when no CAPTCHA keys are set. Sign-in asks for the CAPTCHA instead of
 * refusing, so a fault here cannot by itself stop people signing in.
 *
 * WHY THIS FILE EXISTS, AND WHY NOT tblActivityLog. Registration had no rate
 * limit at all; the contact form and forgot-password each counted their own
 * limit by counting rows in tblActivityLog. That table is written by
 * logActivity(), which SKIPS most actions for a visitor who has sent Do Not
 * Track or Global Privacy Control (activity_logger.php's "always log" list
 * is a short set of security actions; neither 'contact_form' nor
 * 'password_reset_request' was on it). A visitor who simply turns on "Do Not
 * Track" was therefore never counted by either form's old check. This file
 * writes to a dedicated table instead, with no DNT check at all, so every
 * attempt counts regardless of the visitor's tracking preference — see
 * web/_sql/schema/044_form_attempts.sql for the table itself and why it
 * stores a hash of the IP address rather than the address.
 *
 * Dependencies: security.php (g2ml_getClientIP()), db_query.php (dbSelectOne(),
 *               dbInsert(), dbDelete()), the ENCRYPTION_KEY_SECONDARY constant
 *               (defined in each component's auth_creds.php, loaded before
 *               this file).
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @version    1.0.0
 * @since      v1.2.0 — Phase 8 (#212)
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// Compares the real resolved paths, not just the file names. Comparing names
// wrongly fired when a different file with the same name (for example the
// admin cron.php endpoint loading the shared cron.php library) was the script
// being run, which redirected before the endpoint's jobs could run (#198).
// realpath('') returns the current folder, hence the empty check.
if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server told us which script is running.
{
    $g2mlGuardRawScript = $_SERVER['SCRIPT_FILENAME']; // Use the reported path.
}
else // Not reported.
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

// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php';

require_once __DIR__ . DIRECTORY_SEPARATOR . 'environment.php';

// ============================================================================
// 📋 Whitelist
// ============================================================================

/**
 * Check whether $formKey is one of the forms this file is allowed to count
 * attempts for.
 *
 * A PURE function (no I/O) so it can be unit-tested directly. Kept as an
 * explicit whitelist, rather than trusting whatever a caller passes in,
 * because a typo'd or attacker-influenced form key must never silently start
 * a brand-new, unrelated attempt counter — see g2ml_formRateLimitTake(),
 * which refuses outright on an unrecognised key rather than counting it.
 *
 * @param  string $formKey
 * @return bool
 */
function g2ml_formRateLimitKeyIsValid(string $formKey): bool
{
    // 'org_choice' (#247, D-040): the one-off page where an erased person
    // answers what happens to their organisation.
    // 'verify_resend' (#293): asking for the address-confirmation e-mail again.
    // 'login_known', 'login_known_day', 'login_account' (#455, D-171): wrong
    // passwords against one account.
    $validFormKeys = ['register', 'contact', 'password_reset', 'login_failure', 'anonymous_link', 'org_choice', 'verify_resend', 'login_known', 'login_known_day', 'login_account']; // Every public key.

    // The counts that cap how many security records one address can cause
    // (#348, activity_logger.php). They refuse nobody.
    $logKeys = ['log_unknown_email', 'log_refused_login', 'log_csrf', 'log_cron_denied', 'log_role_refused', 'log_wrong_current', 'log_refused_after_password'];

    if (in_array($formKey, $logKeys, true)) // One of the fixed record caps.
    {
        return true; // Known.
    }

    if (str_starts_with($formKey, 'log_limit_')) // The cap on one form's "limit reached" records.
    {
        return in_array(substr($formKey, strlen('log_limit_')), $validFormKeys, true); // Only for a known form.
    }

    return in_array($formKey, $validFormKeys, true);
}

// ============================================================================
// 🌐 Group addresses that belong to one visitor
// ============================================================================

/**
 * Reduce an IP address to the part that identifies one connection.
 *
 * An IPv6 connection is normally given a whole block of addresses (the first
 * 64 bits stay the same), so counting full addresses would let one visitor
 * start a fresh count on every request. The last 64 bits are therefore zeroed.
 * An IPv4 address written in IPv6 form (::ffff:192.0.2.1) is turned back into
 * plain IPv4. Anything that is not an IP address is returned unchanged.
 *
 * A PURE function (no I/O) so it can be unit-tested directly.
 *
 * @param  string $ip
 * @return string
 */
function g2ml_formRateLimitNormaliseIp(string $ip): string
{
    if (filter_var($ip, FILTER_VALIDATE_IP) === false)
    {
        return $ip;
    }

    // Turn the text into its packed binary form.
    $packed = inet_pton($ip);

    // If it cannot be packed, or is not 16 bytes (so not IPv6), give it back unchanged.
    if ($packed === false || strlen($packed) !== 16)
    {
        return $ip;
    }

    // An IPv4 address written in IPv6 form: turn it back into plain IPv4.
    if (substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff")
    {
        return (string) inet_ntop(substr($packed, 12));
    }

    return (string) inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8));
}

// ============================================================================
// 🔑 Hash the visitor's IP address
// ============================================================================

/**
 * Return a keyed (HMAC) hash of the current visitor's IP address, after
 * g2ml_formRateLimitNormaliseIp().
 *
 * The key is ENCRYPTION_KEY_SECONDARY with a fixed suffix, so this hash
 * differs from a hash of the same address made for another purpose.
 *
 * If ENCRYPTION_KEY_SECONDARY is missing or empty, counting still works but
 * the hash is no longer secret: anyone holding a stored ipHash could recover
 * an IPv4 address by trying every one. That is logged once per request.
 *
 * @return string  64 lower-case hex characters (a SHA-256 HMAC digest)
 */
function g2ml_formRateLimitIpHash(): string
{
    static $loggedMissingSecret = false;

    // Start with no secret, so a missing constant gives an empty key.
    $secret = '';

    // Use the secret when the constant is defined.
    if (defined('ENCRYPTION_KEY_SECONDARY'))
    {
        $secret = (string) ENCRYPTION_KEY_SECONDARY;
    }

    // Log the missing secret only once per request.
    if ($secret === '' && !$loggedMissingSecret)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: ENCRYPTION_KEY_SECONDARY is missing or empty, so the stored form-attempt hashes are not secret until it is set.');
        $loggedMissingSecret = true;
    }

    return hash_hmac('sha256', g2ml_formRateLimitNormaliseIp(g2ml_getClientIP()), $secret . '|form-attempt');
}

// ============================================================================
// 🔐 Counts that belong to an account (#455, D-171)
// ============================================================================

// The most wrong passwords tried per account in any 24 hours, known and unknown connections together. The old
// lock let through one per lock-out period after the first few, so 96 a day at the default 15 minutes.
const G2ML_SIGNIN_MOST_DAILY_WRONG = 96; // Never more than this, however short the lock-out is set.

/**
 * The day's limits of wrong passwords per account, worked out from the lock-out
 * setting so that they are never more than the old lock let through in a day:
 * one per lock-out period, and at most 96. A fifth of them is kept for
 * connections the account has signed in from, and the rest is for strangers.
 * If the strangers' part would be smaller than the number of wrong passwords
 * the lock itself allows in a row, no counts are used: they would refuse a new
 * connection sooner, and for longer, than the old lock did.
 *
 * A PURE function.
 *
 * @param  int $lockoutSeconds  security.lockout_duration.
 * @param  int $maxAttempts     security.max_login_attempts (read as at least 1).
 * @return array{stranger: int, known: int}|null  Null when the strangers' part
 *         would be under $maxAttempts: the counts are then not used, and only
 *         the account lock applies, as it did before #455.
 */
function g2ml_signInDailyLimits(int $lockoutSeconds, int $maxAttempts): ?array
{
    $total = min(G2ML_SIGNIN_MOST_DAILY_WRONG, intdiv(86400, max(1, $lockoutSeconds))); // One per lock-out period in a day.

    $known = max(1, intdiv($total, 5)); // The known connections' share.

    if ($total - $known < max(1, $maxAttempts)) // Strangers would get fewer than the lock allows in a row.
    {
        return null; // The old lock alone, which allows no more in a day.
    }

    return ['stranger' => $total - $known, 'known' => $known]; // Together they are the total.
}

/**
 * The value stored in place of the address hash when the count belongs to an
 * account. It is keyed, so a stored value does not reveal the account number.
 * The stored password hash is part of it, so a new password starts fresh
 * counts with nothing to delete.
 *
 * A PURE function apart from reading the secret key.
 *
 * @param  int    $userUID       The account.
 * @param  string $passwordHash  Its stored password hash.
 * @param  string $address       For a count that belongs to one connection,
 *                               its address; empty for a count for the account.
 * @return string                64 lower-case hex characters.
 */
function g2ml_signInCountHash(int $userUID, #[\SensitiveParameter] string $passwordHash, string $address = ''): string
{
    $secret = ''; // Start with no secret, as g2ml_formRateLimitIpHash() does.

    if (defined('ENCRYPTION_KEY_SECONDARY')) // The key is set.
    {
        $secret = (string) ENCRYPTION_KEY_SECONDARY; // Use it.
    }

    return hash_hmac('sha256', $userUID . '|' . $passwordHash . '|' . $address, $secret . '|sign-in-count'); // A different suffix from the address hash.
}

/**
 * Forget every attempt counted under one name for one subject.
 *
 * @param  string $formKey      One of g2ml_formRateLimitKeyIsValid()'s keys.
 * @param  string $subjectHash  From g2ml_signInCountHash().
 * @return void
 */
function g2ml_formRateLimitForget(string $formKey, string $subjectHash): void
{
    $deleted = dbDelete('DELETE FROM `tblFormAttempts` WHERE `formKey` = ? AND `ipHash` = ?', 'ss', [$formKey, $subjectHash]); // Remove them.

    if ($deleted === false) // The delete failed, so they stay and count.
    {
        g2ml_serverLog('[Go2My.Link] WARNING: g2ml_formRateLimitForget() could not remove the attempt records for "' . $formKey . '".'); // Say so.
    }
}

// ============================================================================
// 🔢 Count recent attempts
// ============================================================================

/**
 * Count how many attempts at $formKey the current visitor has made within the
 * last $windowSeconds.
 *
 * @param  string $formKey       One of g2ml_formRateLimitKeyIsValid()'s keys
 * @param  int    $windowSeconds How far back to count, in seconds
 * @param  string $subjectHash   Count for this subject instead of the visitor's
 *                                address (g2ml_signInCountHash())
 * @return int|null              The count, or null on a database fault
 */
function g2ml_formRateLimitCount(string $formKey, int $windowSeconds, string $subjectHash = ''): ?int
{
    if ($subjectHash === '') // No subject given, so the count is for the visitor's address.
    {
        $subjectHash = g2ml_formRateLimitIpHash(); // The address's keyed hash.
    }

    $countRow = dbSelectOne(
        "SELECT COUNT(*) AS `attemptCount`
         FROM `tblFormAttempts`
         WHERE `formKey` = ?
           AND `ipHash` = ?
           AND `createdAt` >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? SECOND)",
        'ssi',
        [$formKey, $subjectHash, $windowSeconds] // The form, the subject and the window.
    );

    // The count could not be read: a database fault, or no row came back.
    if ($countRow === false || $countRow === null)
    {
        return null;
    }

    return (int) $countRow['attemptCount'];
}

// ============================================================================
// 🎟️ Reserve a place
// ============================================================================

/**
 * Count the visitor's recent attempts at $formKey and, unless a maximum is
 * already reached, record one more.
 *
 * The count and the insert happen while holding a database lock named after
 * this visitor and form, so requests sent at the same moment are handled one
 * at a time and cannot all see the same free place.
 *
 * The row is recorded BEFORE the caller does its work. A caller that only
 * counts some results (a link actually made, a sign-in that actually failed)
 * removes the row afterwards with g2ml_formRateLimitRelease(). If the request
 * dies in between, the row stays and counts.
 *
 * Rows older than a day are never counted. Up to 100 of them are deleted each
 * time an attempt is recorded. The retention clean-up in cron.php deletes them
 * too, so on a quiet site they do not depend on another submission.
 *
 * @param  string                $formKey  One of g2ml_formRateLimitKeyIsValid()'s keys
 * @param  array<int, int|null>  $windows  Window in seconds => most attempts
 *                                          allowed in it; null counts the
 *                                          window but never refuses
 * @param  string                $subjectHash  Count for this subject instead of
 *                                          the visitor's address (#455)
 * @return array                 ['outcome' => 'allowed'|'limited'|'unavailable',
 *                                'attemptUID' => int|null (set when allowed),
 *                                'counts' => window => attempts found BEFORE
 *                                this one (empty when unavailable)]. When the
 *                                database lock was not free in time, the
 *                                'unavailable' answer also has 'busy' => true.
 */
#[\NoDiscard('the result says whether this attempt may go ahead')]
function g2ml_formRateLimitReserve(string $formKey, array $windows, string $subjectHash = ''): array
{
    $unavailable = ['outcome' => 'unavailable', 'attemptUID' => null, 'counts' => []];

    // Refuse a form name this file does not know.
    if (!g2ml_formRateLimitKeyIsValid($formKey))
    {
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_formRateLimitReserve() called with an unrecognised formKey "' . $formKey . '".');

        // Say it cannot be done.
        return $unavailable;
    }

    // The subject given, or else the hash of the visitor's address; and the lock name made from it and the form name.
    if ($subjectHash === '') // No subject given.
    {
        $ipHash = g2ml_formRateLimitIpHash(); // Count for the address.
    }
    else // A subject was given.
    {
        $ipHash = $subjectHash; // Count for the subject.
    }

    $lockName = 'g2ml_form_' . substr(hash('sha256', $formKey . '|' . $ipHash), 0, 40); // One lock per form and subject.

    // Take a database lock for this visitor and form, waiting up to 5 seconds.
    $lockRow = dbSelectOne('SELECT GET_LOCK(?, 5) AS `gotLock`', 's', [$lockName]);

    // No answer, or the lock was not given: log it and refuse.
    if (!is_array($lockRow) || (int) $lockRow['gotLock'] !== 1)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_formRateLimitReserve() could not get its database lock for "' . $formKey . '".');

        // The lock was asked for and not given: somebody else held it the whole time (#455).
        if (is_array($lockRow) && $lockRow['gotLock'] !== null) // An answer of 0, not an error.
        {
            $unavailable['busy'] = true; // Sign-in refuses on this, rather than try the password uncounted.
        }

        // Say it cannot be done.
        return $unavailable;
    }

    $limited = false; // Whether a maximum has been reached.
    $refused = false; // Whether the answer given is 'limited'; read after the lock is given back.

    // Count and record while the lock is held; the lock is always given back afterwards.
    try
    {
        $counts  = [];

        // Count the attempts in each time window, and note whether any window is already full.
        foreach ($windows as $windowSeconds => $maximum)
        {
            $currentCount = g2ml_formRateLimitCount($formKey, $windowSeconds, $ipHash); // For the same subject.

            // If a count cannot be read, say it cannot be done.
            if ($currentCount === null)
            {
                return $unavailable;
            }

            // Keep the count for this window.
            $counts[$windowSeconds] = $currentCount;

            // A window with a maximum that is already reached means this attempt is refused.
            if ($maximum !== null && $currentCount >= $maximum)
            {
                $limited = true;
            }
        }

        if ($limited)
        {
            $refused = true; // This, and only this, is a refusal by the limit.

            // Give back the refusal with the counts found.
            return ['outcome' => 'limited', 'attemptUID' => null, 'counts' => $counts];
        }

        // Record this attempt.
        $attemptUID = dbInsert(
            "INSERT INTO `tblFormAttempts` (`formKey`, `ipHash`) VALUES (?, ?)",
            'ss',
            [$formKey, $ipHash]
        );

        // If the record was not saved, say it cannot be done.
        if (!is_int($attemptUID))
        {
            return $unavailable;
        }

        // Only the live copy clears old rows: test copies share its database
        // (#158). The limit itself only counts recent rows either way.
        if (g2ml_cleanupAllowed())
        {
            dbDelete(
                "DELETE FROM `tblFormAttempts` WHERE `createdAt` < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY) LIMIT 100"
            );
        }

        // Allowed: give back the new record's number and the counts found before it.
        return ['outcome' => 'allowed', 'attemptUID' => $attemptUID, 'counts' => $counts];
    }
    finally
    {
        dbSelectOne('SELECT RELEASE_LOCK(?) AS `released`', 's', [$lockName]);

        // Record a refusal (#348), after the lock is given back. The record
        // caps themselves are left out, so recording cannot call itself.
        if ($refused && !str_starts_with($formKey, 'log_') && function_exists('g2ml_logRateLimitRefusal'))
        {
            g2ml_logRateLimitRefusal($formKey); // It never throws.
        }
    }
}

/**
 * Remove a row made by g2ml_formRateLimitReserve(), because what it stood for
 * did not happen. A null is ignored. If the delete fails the row simply stays
 * and counts, which errs on the strict side.
 *
 * @param  int|null $attemptUID
 * @return void
 */
function g2ml_formRateLimitRelease(?int $attemptUID): void
{
    if ($attemptUID === null)
    {
        return;
    }

    // Delete the record.
    $deleted = dbDelete('DELETE FROM `tblFormAttempts` WHERE `attemptUID` = ?', 'i', [$attemptUID]);

    // The delete failed: log it, and leave the record to count.
    if ($deleted === false)
    {
        g2ml_serverLog('[Go2My.Link] WARNING: g2ml_formRateLimitRelease() could not remove an attempt record.');
    }
}

// ============================================================================
// 🚦 Take one attempt
// ============================================================================

/**
 * Ask for permission to make one attempt at $formKey, and record it if allowed.
 * Used by the forms that count every attempt, whatever happens next.
 *
 * Anything that goes wrong (unknown form, no lock, failed read or write) gives
 * 'unavailable', and the caller must refuse. Refused attempts are not recorded.
 *
 * @param  string $formKey    One of g2ml_formRateLimitKeyIsValid()'s keys
 * @param  int    $maxPerHour The limit from the matching System setting; 0 or
 *                            less means no limit, and nothing is recorded
 * @return string             'allowed', 'limited' or 'unavailable'
 */
#[\NoDiscard('the form must be refused unless this says allowed')]
function g2ml_formRateLimitTake(string $formKey, int $maxPerHour): string
{
    if (!g2ml_formRateLimitKeyIsValid($formKey))
    {
        g2ml_serverLog('[Go2My.Link] ERROR: g2ml_formRateLimitTake() called with an unrecognised formKey "' . $formKey . '".');

        // Say it cannot be done.
        return 'unavailable';
    }

    // A limit of 0 or less means no limit, so nothing is recorded.
    if ($maxPerHour <= 0)
    {
        return 'allowed';
    }

    // Reserve one place in the one-hour window.
    $reservation = g2ml_formRateLimitReserve($formKey, [3600 => $maxPerHour]);

    return $reservation['outcome'];
}

// ============================================================================
// 🔐 Failed sign-ins (#332)
// ============================================================================

/**
 * Should the sign-in page show a CAPTCHA to this visitor? Reads only.
 *
 * @param  int  $threshold  auth.login_captcha_threshold: failures in the last
 *                           hour from this address before one is asked for;
 *                           0 or less means always
 * @return bool             Also true when the count cannot be read
 */
function g2ml_loginCaptchaRequired(int $threshold): bool
{
    if ($threshold <= 0)
    {
        return true;
    }

    // Count the failed sign-ins from this address in the last hour.
    $failures = g2ml_formRateLimitCount('login_failure', 3600);

    // The count could not be read, so ask for the CAPTCHA to be safe.
    if ($failures === null)
    {
        return true;
    }

    return $failures >= $threshold;
}

/**
 * Record that a sign-in attempt is starting, and say whether it needs a
 * CAPTCHA. It is counted as a failure from this moment, so many attempts sent
 * at once cannot all slip under the threshold. Hand the row back with
 * g2ml_formRateLimitRelease() if the password was never tried or was right.
 *
 * @param  int   $threshold  As for g2ml_loginCaptchaRequired()
 * @return array             ['captchaRequired' => bool, 'attemptUID' => int|null]
 */
#[\NoDiscard('the sign-in must ask for a CAPTCHA when this says so')]
function g2ml_loginAttemptReserve(int $threshold): array
{
    if ($threshold <= 0)
    {
        // Always asked for, so there is nothing to count.
        return ['captchaRequired' => true, 'attemptUID' => null];
    }

    // Count this attempt now, with no maximum on the window.
    $reservation = g2ml_formRateLimitReserve('login_failure', [3600 => null]);

    // The place could not be reserved, so ask for the CAPTCHA to be safe.
    if ($reservation['outcome'] !== 'allowed')
    {
        return ['captchaRequired' => true, 'attemptUID' => null];
    }

    return [
        'captchaRequired' => $reservation['counts'][3600] >= $threshold,
        'attemptUID'      => $reservation['attemptUID'],
    ];
}
