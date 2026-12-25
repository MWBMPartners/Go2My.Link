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
 * 🔑 Go2My.Link — Authentication Functions
 * ============================================================================
 *
 * User registration, login/logout, password management, email verification,
 * and role-based access control. All token storage uses SHA-256 hashing so
 * a database leak does not compromise tokens.
 *
 * Dependencies: security.php (password hashing, token generation, sanitisation),
 *               db_query.php (prepared statement wrappers),
 *               settings.php (getSetting),
 *               session.php (createUserSession, destroyUserSession),
 *               email.php (g2ml_sendEmail),
 *               activity_logger.php (logActivity),
 *               leaked_password.php
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.5.0
 * @since      Phase 4
 *
 * 📖 References:
 *     - tblUsers schema: web/_sql/schema/020_users.sql
 *     - OWASP Auth: https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html
 *     - OWASP Password: https://cheatsheetseries.owasp.org/cheatsheets/Password_Storage_Cheat_Sheet.html
 * ============================================================================
 */

// The current Terms version, saved on each new account (#355).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'terms.php';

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

// The role that counts now, not just the stored one (#382)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'effective_role.php';

// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php';

// The addresses of our own sites on the copy that is running (#294).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'main_site_url.php';

// New passwords are checked against known leaked passwords (#351, D-120).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'leaked_password.php';

// The counts of wrong passwords per account (#455).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'form_rate_limit.php'; // Count, reserve and forget.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'admin_account_events.php'; // The mark of a link made by the setup wizard (#456).

// ============================================================================
// 🏗️ Role Hierarchy
// ============================================================================
// Used by hasMinimumRole() for role-based access checks.
// Higher number = higher privilege.
// ============================================================================

// Role name → numeric level mapping
define('G2ML_ROLE_LEVELS', [
    'Anonymous'   => 0,
    'User'        => 1,
    'Admin'       => 2,
    'GlobalAdmin' => 3,
]);

// ============================================================================
// 🆔 Username Auto-Derivation (registration)
// ============================================================================
// The public registration form collects only email / password / firstName /
// lastName — there is no username field — but tblUsers.username is
// VARCHAR(50) NOT NULL with UNIQUE KEY UQ_username and no default
// (web/_sql/schema/013_core_users.sql:32,129). registerUser() must therefore
// auto-derive a unique, schema-valid username from the email address before
// inserting. See issue #136.
// ============================================================================

/**
 * Derive a schema-valid username base from an email address's local-part.
 *
 * Lowercases the local-part (the substring before '@'), strips every
 * character outside the setup wizard's allowed charset [a-z0-9._-]
 * (web/_functions/setup/install_steps.php), collapses runs of 2
 * or more separators (., _, -) down to a single hyphen, and trims leading
 * and trailing separators. The result is truncated to leave room for a
 * uniqueness suffix, and padded with random alphanumeric characters if it
 * would otherwise be shorter than the schema's 3-character minimum.
 *
 * @param  string $email A validated email address (lowercased/trimmed by the caller)
 * @return string        A base username, always matching ^[a-z0-9._-]{3,43}$
 */
function g2ml_deriveUsernameBase(string $email): string
{
    $suffixReserveLength = 7;
    $maximumBaseLength   = 50 - $suffixReserveLength;
    $minimumBaseLength   = 3;

    // Find the @ that separates the local part from the domain.
    $atPosition = strpos($email, '@');

    // Keep only the part before the @, or the whole text when there is no @.
    if ($atPosition === false)
    {
        $localPart = $email;
    }
    else
    {
        $localPart = substr($email, 0, $atPosition);
    }

    // Use lower case, as usernames are lower case.
    $base = strtolower($localPart);

    // Strip every character outside the setup wizard's allowed charset.
    $base = preg_replace('/[^a-z0-9._-]/', '', $base);

    // If the cleaning failed, start from an empty text.
    if ($base === null)
    {
        $base = '';
    }

    // Collapse runs of 2+ separators down to a single hyphen so an email
    // local-part such as "a..b---c" does not smuggle in ugly long runs.
    $base = preg_replace('/[._-]{2,}/', '-', $base);

    // If the cleaning failed, start from an empty text.
    if ($base === null)
    {
        $base = '';
    }

    // A username may not start or end with a separator.
    $base = trim($base, '._-');

    // Truncate an overlong base to leave room for a uniqueness suffix, then
    // re-trim in case truncation exposed a trailing separator.
    if (strlen($base) > $maximumBaseLength)
    {
        $base = substr($base, 0, $maximumBaseLength);
        $base = rtrim($base, '._-');
    }

    // Pad a too-short (or stripped-to-nothing) base with random
    // alphanumeric characters until the schema minimum is met.
    $paddingNeeded = $minimumBaseLength - strlen($base);

    // Top up a base that is too short with random characters.
    if ($paddingNeeded > 0)
    {
        $base = $base . substr(bin2hex(random_bytes($paddingNeeded)), 0, $paddingNeeded);
    }

    return $base;
}

/**
 * Generate a username that is (at generation time) not already present in
 * tblUsers, for use by registerUser() when auto-deriving a username from an
 * email address (issue #136).
 *
 * This performs a best-effort availability check via a prepared SELECT; it
 * does NOT by itself guarantee uniqueness against a concurrent registration.
 * That residual time-of-check to time-of-use race is closed by the bounded
 * INSERT retry loop in registerUser(), which regenerates the username on
 * MySQL errno 1062 — mirroring the short-code collision retry in
 * web/Go2My.Link/_functions/shorturl_create.php.
 *
 * @param  string $email A validated, lowercased email address
 * @return string        A username matching ^[A-Za-z0-9._-]{3,50}$ that was
 *                       free at the moment of the availability check
 *
 * 📖 Reference: web/_functions/db_query.php — dbSelectOne()
 */
function g2ml_generateUniqueUsername(string $email): string
{
    $base                     = g2ml_deriveUsernameBase($email);
    $maximumAvailabilityTries = 5;
    $candidate                = $base;

    // Try a few names; from the second try on, add a random suffix.
    for ($attempt = 1; $attempt <= $maximumAvailabilityTries; $attempt++)
    {
        if ($attempt > 1)
        {
            $suffix    = substr(bin2hex(random_bytes(4)), 0, 6);
            $candidate = $base . '-' . $suffix;
        }

        // Look for a user who already has this name.
        $existing = dbSelectOne(
            "SELECT userUID FROM tblUsers WHERE username = ? LIMIT 1",
            's',
            [$candidate]
        );

        if ($existing === false)
        {
            // Availability check itself failed (e.g. transient DB error).
            // Return the candidate as a best effort — the INSERT's own
            // UQ_username constraint, and registerUser()'s retry loop, are
            // the authoritative guard against a real collision.
            g2ml_serverLog('[Go2My.Link] WARNING: g2ml_generateUniqueUsername — availability check failed for candidate: ' . $candidate);

            // Use the candidate as a best effort.
            return $candidate;
        }

        if ($existing === null)
        {
            // Not found — free at the moment of the check.
            return $candidate;
        }
    }

    // Exceptionally unlucky run: every bounded attempt collided. Fall back
    // to a long random suffix without a further check; the INSERT retry
    // loop in registerUser() still guards against a genuine collision via
    // MySQL errno 1062.
    $fallbackSuffix = substr(bin2hex(random_bytes(6)), 0, 10);

    return $base . '-' . $fallbackSuffix;
}

// ============================================================================
// 📝 Register User
// ============================================================================

/**
 * Register a new user account.
 *
 * Creates the user in tblUsers with Argon2id-hashed password, generates an
 * email verification token, and returns the token for sending the verification
 * email. Uses generic error messages to prevent email enumeration.
 *
 * @param  string $email     User's email address
 * @param  string $password  Plaintext password
 * @param  string $firstName User's first name
 * @param  string $lastName  User's last name
 * @param  bool   $termsAccepted  The person ticked "I accept the Terms and have
 *                                read the Privacy Policy" (D-084).
 * @param  bool   $ageConfirmed   The person confirmed being 16 or over (D-085).
 * @return array             ['success' => bool, 'error' => string, 'userUID' => int, 'verifyToken' => string]
 *
 * 📖 Reference: https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html
 */
function registerUser(string $email, string $password, string $firstName, string $lastName, bool $termsAccepted = false, bool $ageConfirmed = false): array
{
    // No account without accepting the Terms (#355). Every route that signs a
    // person up comes through here, so none can skip this.
    if ($termsAccepted !== true)
    {
        // Refuse, saying what to do.
        return [
            // Nothing was made.
            'success' => false,
            // The sentence shown to the person.
            'error'   => g2ml_words('register.error_terms', 'Tick the box to accept the Terms and confirm that you have read the Privacy Policy.'),
        ];
    }

    // No account without confirming the minimum age. No date of birth is asked.
    if ($ageConfirmed !== true)
    {
        // Refuse, saying what to do.
        return [
            // Nothing was made.
            'success' => false,
            // The sentence shown to the person.
            'error'   => g2ml_words('register.error_age', 'Tick the box to confirm that you are 16 or over. You must be 16 or over to create an account.'),
        ];
    }

    // Sanitise inputs
    $email     = strtolower(trim($email));
    $firstName = trim(g2ml_sanitiseInput($firstName));
    $lastName  = trim(g2ml_sanitiseInput($lastName));

    // Validate email format
    // 📖 Reference: https://www.php.net/manual/en/filter.filters.validate.php
    if (filter_var($email, FILTER_VALIDATE_EMAIL) === false)
    {
        return [
            'success' => false,
            'error'   => 'Please enter a valid email address.',
        ];
    }

    // Validate password strength
    $passwordCheck = validatePasswordStrength($password);

    // Refuse a password that is too weak and say why.
    if (!$passwordCheck['valid'])
    {
        return [
            'success' => false,
            'error'   => implode(' ', $passwordCheck['errors']),
        ];
    }

    // A password leaked from another website is refused (#351, D-120). It is
    // asked before the address is looked up, so that this answer is the same
    // whether or not the address already has an account.
    $leakError = g2ml_newPasswordLeakError($password); // leaked_password.php.

    if ($leakError !== '') // The password is on the list.
    {
        return [ // Nothing was made.
            'success' => false, // Refused.
            'error'   => $leakError, // Why.
        ];
    }

    // Validate name fields
    if ($firstName === '' || $lastName === '')
    {
        return [
            'success' => false,
            'error'   => 'First name and last name are required.',
        ];
    }

    // Check if email already exists
    // 📖 Use generic error to prevent email enumeration
    $existing = dbSelectOne(
        "SELECT userUID FROM tblUsers WHERE email = ? LIMIT 1",
        's',
        [$email]
    );

    if ($existing !== null && $existing !== false)
    {
        // Email already registered — return generic error
        // 📖 Reference: https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html#account-creation
        return [
            'success' => false,
            'error'   => 'Unable to create account. Please try a different email address or log in if you already have an account.',
        ];
    }

    // Hash the password
    // 📖 Reference: security.php → g2ml_hashPassword()
    $passwordHash = g2ml_hashPassword($password);

    // Generate email verification token
    $verifyToken     = g2ml_generateToken(32);
    $verifyTokenHash = hash('sha256', $verifyToken);
    $verifyExpiry    = date('Y-m-d H:i:s', time() + (int) getSetting('auth.email_verification_expiry', 86400));

    // Build display name from first + last
    $displayName = $firstName . ' ' . $lastName;

    // The version of the Terms the person has just accepted (#355).
    $termsVersion = g2ml_currentTermsVersion();

    // ------------------------------------------------------------------------
    // 🆔 + 💾 Derive a unique username and insert the user
    // ------------------------------------------------------------------------
    // tblUsers.username is NOT NULL with UNIQUE KEY UQ_username and no
    // default, but the registration form collects no username (issue #136),
    // so g2ml_generateUniqueUsername() derives one from the email address.
    // Its availability check is best-effort: a concurrent registration can
    // still win the race between that check and this INSERT (the same
    // time-of-check to time-of-use window handled for short codes in
    // web/Go2My.Link/_functions/shorturl_create.php). We therefore wrap
    // generate -> insert in a bounded retry: on a duplicate-key error
    // (MySQL errno 1062) we regenerate the username and try again, rather
    // than failing the registration outright. A 1062 could in principle
    // also stem from a concurrent duplicate-email race (UQ_email, guarded
    // above by the pre-check) rather than the username; in that case every
    // retry collides identically and the loop still terminates safely with
    // the same generic error message this function returned before the fix.
    // 📖 Reference: web/_functions/db_query.php — dbInsert(), dbLastErrno()
    // 📖 Reference: https://dev.mysql.com/doc/mysql-errors/8.0/en/server-error-reference.html (1062 = ER_DUP_ENTRY)
    // ------------------------------------------------------------------------
    $duplicateKeyErrno   = 1062;
    $maxUsernameAttempts = 5;
    $userUID             = false;
    $username            = '';

    // Try to save the account, picking a new username if the name was just taken.
    for ($attempt = 1; $attempt <= $maxUsernameAttempts; $attempt++)
    {
        $username = g2ml_generateUniqueUsername($email);

        // Save the account, with when and which Terms were accepted.
        $userUID = dbInsert(
            "INSERT INTO `tblUsers` (
                `orgHandle`, `username`, `email`, `passwordHash`, `firstName`, `lastName`, `displayName`,
                `role`, `emailVerified`, `emailVerifyToken`, `emailVerifyExpiry`,
                `isActive`, `isSuspended`, `createdAt`, `termsAcceptedAt`, `termsVersion`
            ) VALUES (
                '[default]', ?, ?, ?, ?, ?, ?,
                'User', 0, ?, ?,
                1, 0, NOW(), NOW(), ?
            )",
            // Nine text values.
            'sssssssss',
            // In the order of the question marks.
            [$username, $email, $passwordHash, $firstName, $lastName, $displayName, $verifyTokenHash, $verifyExpiry, $termsVersion]
        );

        // Saved, so stop trying.
        if ($userUID !== false)
        {
            break;
        }

        // A duplicate username: log it and try again with a new name.
        if (dbLastErrno() === $duplicateKeyErrno)
        {
            g2ml_serverLog('[Go2My.Link] WARNING: registerUser — username collision (1062) — username: ' . $username . ', attempt ' . $attempt . ' of ' . $maxUsernameAttempts);
            continue;
        }

        // Any other failure is logged and ends the attempts.
        g2ml_serverLog('[Go2My.Link] ERROR: registerUser — failed to insert user (non-duplicate) for email: ' . $email);
        break;
    }

    // Every attempt failed, so tell the person registration did not work.
    if ($userUID === false)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: registerUser — failed to insert user for email: ' . $email);

        // Return the same message the person sees.
        return [
            'success' => false,
            'error'   => 'An error occurred during registration. Please try again.',
        ];
    }

    // Assign default 'user' account type in the junction table
    if (function_exists('assignAccountType'))
    {
        assignAccountType((int) $userUID, 'user', '[default]');
    }

    // Log the registration activity
    logActivity('register', 'success', 201, [
        'userUID' => $userUID,
        'logData' => ['email' => $email],
    ]);

    return [
        'success'     => true,
        'error'       => '',
        'userUID'     => $userUID,
        'verifyToken' => $verifyToken,
    ];
}

// ============================================================================
// 🔐 Login User
// ============================================================================

/**
 * Authenticate a user with email and password.
 *
 * Checks credentials, handles account lockout (#455, D-171: see
 * g2ml_signInReservePlace()), creates a database-backed
 * session, and populates $_SESSION with user data. Uses timing-safe
 * comparisons and generic error messages to prevent enumeration.
 *
 * @param  string $email          User's email address
 * @param  string $password       Plaintext password
 * @param  bool   $staysSignedIn  True when "Keep me signed in" was ticked
 *                                (D-100): the sign-in then lasts
 *                                security.signin_lifetime_days, renewed by
 *                                use, through the sign-in cookie (#368)
 * @return array             ['success' => bool, 'error' => string, 'locked' => bool, 'lockSeconds' => int]
 *                           A refusal after a correct password also carries
 *                           'emailUnconfirmed' (#350) or 'forcePasswordReset'.
 *
 * 📖 Reference: https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html
 */
function loginUser(string $email, string $password, bool $staysSignedIn = false): array
{
    $email = strtolower(trim($email));

    // Look up the user by email
    $user = dbSelectOne(
        // The last three columns say which earlier addresses are still trusted (#455).
        // The role is the one that counts now: an expired grant gives nothing (#382).
        'SELECT `u`.`userUID`, `u`.`orgHandle`, `u`.`email`, `u`.`passwordHash`, `u`.`firstName`, `u`.`lastName`,
                `u`.`displayName`, ' . g2ml_effectiveRoleSQL('u') . ' AS `role`, `u`.`emailVerified`, `u`.`isActive`, `u`.`isSuspended`,
                `u`.`failedLoginAttempts`, `u`.`lockedUntil`, `u`.`avatarPath`, `u`.`timezone`,
                `u`.`forcePasswordReset`, `u`.`lastLoginIP`, `u`.`lastLoginAt`, `u`.`passwordChangedAt`
         FROM `tblUsers` AS `u`
         WHERE `u`.`email` = ?
         LIMIT 1',
        's',
        [$email]
    );

    // If user not found, still run password_verify against a dummy hash
    // to prevent timing-based email enumeration
    // 📖 Reference: https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html#authentication-responses
    if ($user === null || $user === false)
    {
        // Use Argon2id dummy hash to match the real algorithm's timing profile
        // and prevent timing-based user enumeration
        //
        // The answer is ignored on purpose: this check is run only so that
        // an unknown email takes as long as a real one. It is kept in a
        // named variable because the (void) cast cannot be used while
        // PHP 8.4 is supported.
        $timingOnlyResult = g2ml_verifyPassword($password, '$argon2id$v=19$m=65536,t=4,p=1$ZHVtbXlzYWx0Zm9ydGhpcw$dummyhashvaluetopreventtimingleaksinthisproject0000');

        // Record the failed sign-in (#348), a limited number per address. Only
        // when the look-up worked and found nobody, not when the database failed.
        if ($user === null)
        {
            $logDetails = g2ml_securityLogPlace('log_unknown_email'); // Under the hourly cap?

            if ($logDetails !== null) // Yes.
            {
                $logDetails['email'] = $email; // Masked by the logger (#347).

                logActivity('login', 'unknown_email', 401, [
                    'logData' => $logDetails, // No account number: there is no account.
                ]);
            }
        }

        // Give the same answer as for a wrong password, so nobody can tell whether the address exists.
        return [
            'success'     => false,
            'error'       => 'Invalid email or password.',
            'locked'      => false,
            'lockSeconds' => 0,
        ];
    }

    // Has this account signed in from this connection before? If so, a lock
    // that strangers caused does not apply to it (#455).
    $knownConnection = g2ml_signInConnectionKnown($user); // Yes or no.

    // Check if account is locked
    if (!$knownConnection) // Only strangers are held by the account-wide lock.
    {
        $lockCheck = isAccountLocked($user); // Is it running?

        if ($lockCheck['locked']) // Yes: refuse before the password is looked at.
        {
            return g2ml_signInRefuseLocked($user, $email, $lockCheck['remainingSeconds']); // The lock is running.
        }
    }

    // Check if account is suspended
    if ((int) $user['isSuspended'] === 1)
    {
        // A stranger can repeat this for ever, so it is capped per address (#348).
        $logDetails = g2ml_securityLogPlace('log_refused_login'); // Under the hourly cap?

        if ($logDetails !== null) // Yes.
        {
            $logDetails['email'] = $email; // Masked by the logger (#347).

            logActivity('login', 'suspended', 403, [
                'userUID' => $user['userUID'], // Which account.
                'logData' => $logDetails, // The details.
            ]);
        }

        // Refuse, because the account is suspended.
        return [
            'success'     => false,
            'error'       => 'This account has been suspended. Please contact support.',
            'locked'      => false,
            'lockSeconds' => 0,
        ];
    }

    // Check if account is active
    if ((int) $user['isActive'] !== 1)
    {
        // Check the password and ignore the answer, so that this refusal takes
        // as long as a wrong password and the timing gives nothing away (#348).
        $timingOnlyResult = g2ml_verifyPassword($password, (string) $user['passwordHash']); // Time spent only.

        // Record the failed sign-in (#348), capped like the other refusals.
        $logDetails = g2ml_securityLogPlace('log_refused_login'); // Under the hourly cap?

        if ($logDetails !== null) // Yes.
        {
            $logDetails['email'] = $email; // Masked by the logger (#347).

            logActivity('login', 'inactive', 403, [
                'userUID' => $user['userUID'], // Which account.
                'logData' => $logDetails, // The details.
            ]);
        }

        // Refuse with the generic answer, so an inactive account is not revealed.
        return [
            'success'     => false,
            'error'       => 'Invalid email or password.',
            'locked'      => false,
            'lockSeconds' => 0,
        ];
    }

    // Take a place in the count of wrong passwords BEFORE the password is
    // tried, so many guesses sent at once cannot all get through (#455).
    $place = g2ml_signInReservePlace($user, $knownConnection); // The place, or the refusal.

    // A limit is reached: the password is not looked at.
    if ($place['limited']) // Too many wrong passwords.
    {
        return g2ml_signInRefuseLocked($user, $email, 0); // No end time to give.
    }

    // A stranger's guess (or a known connection that has used its tries) is put on
    // the account's count and lock BEFORE the password is tried. So guesses sent at
    // the same moment cannot all pass the lock: the database lets them in one at a time.
    $strangerAttempts = 0; // Not used for a known connection.

    if (!$place['known']) // Held by the account-wide lock.
    {
        // An old lock is only forgotten when the daily limit is being kept;
        // without it, one wrong password locks again, as it did before #455.
        $strangerAttempts = g2ml_signInClaimGuess($user, $place['dayUID'] !== null); // The count, or null when locked.

        if ($strangerAttempts === null) // The lock is running.
        {
            g2ml_formRateLimitRelease($place['dayUID']); // Nothing was tried, so it does not count.
            $fresh = dbSelectOne('SELECT `lockedUntil` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$user['userUID']]); // As stored now.

            return g2ml_signInRefuseLocked($user, $email, isAccountLocked((array) $fresh)['remainingSeconds']); // Refused.
        }
    }

    // Verify the password
    if (!g2ml_verifyPassword($password, $user['passwordHash'])) // Wrong password.
    {
        if ($place['known']) // A known connection: only its own count goes up, never the account-wide lock.
        {
            logActivity('login', 'wrong_password', 401, [
                'userUID' => $user['userUID'], // Which account.
                'logData' => ['email' => $email, 'attempts' => $place['attempts'], 'knownConnection' => true], // Tries from this connection lately.
            ]);
        }
        else // A stranger: already counted against the account, so only the record is left.
        {
            g2ml_signInLogWrongPassword($user, $email, $strangerAttempts); // Wrong password, or locked by it.
        }

        // Refuse with the generic answer.
        return [
            'success'     => false,
            'error'       => 'Invalid email or password.',
            'locked'      => false,
            'lockSeconds' => 0,
        ];
    }

    // === The password is correct ===

    // A right password is not a wrong guess, so its places are given back.
    g2ml_formRateLimitRelease($place['windowUID']); // The short count, if one was taken.
    g2ml_formRateLimitRelease($place['dayUID']); // The daily count, if one was taken.

    if (!$place['known']) // It was put on the account's count before it was tried.
    {
        dbUpdate('UPDATE `tblUsers` SET `failedLoginAttempts` = 0, `lockedUntil` = NULL WHERE `userUID` = ?', 'i', [$user['userUID']]); // A right password starts the count again.
    }

    // As a success always has, it starts this connection's short count again. The daily counts are kept.
    if ($knownConnection) // Only a known connection has a short count.
    {
        g2ml_formRateLimitForget('login_known', g2ml_signInCountHash((int) $user['userUID'], (string) $user['passwordHash'], g2ml_formRateLimitNormaliseIp(g2ml_getClientIP()))); // Forget its tries.
    }

    // No sign-in until the e-mail address is confirmed (#350, D-063). This is
    // checked only after the password, so a stranger learns nothing from it.
    // It also comes before the forced reset below, which hands the new
    // password form to whoever knows the old password.
    if ((int) $user['emailVerified'] !== 1)
    {
        // The password was right, so earlier wrong guesses stop counting.
        dbUpdate(
            'UPDATE `tblUsers` SET `failedLoginAttempts` = 0, `lockedUntil` = NULL WHERE `userUID` = ?',
            'i',
            [$user['userUID']]
        );

        // Write the refusal to the activity log (kept as a security record).
        logActivity('login', 'email_unconfirmed', 403, [
            'userUID' => $user['userUID'],
            'logData' => ['email' => $email],
        ]);

        // Refuse, and tell the page to offer a new confirmation link.
        return [
            'success'          => false,
            'error'            => g2ml_words('login.error_email_unconfirmed', 'You cannot sign in yet because your email address is not confirmed. Click the link in the email we sent you, or ask for a new one.'),
            'locked'           => false,
            'lockSeconds'      => 0,
            'emailUnconfirmed' => true,
        ];
    }

    // Work out whether a password reset is forced; a missing flag counts as not forced.
    if (isset($user['forcePasswordReset'])) // The user row carries the flag.
    {
        $forcePasswordResetFlag = $user['forcePasswordReset']; // Use the stored value.
    }
    else // The row has no flag.
    {
        $forcePasswordResetFlag = 0; // Treat it as not forced.
    }

    // Check if forced password reset is required (e.g., after a breach response)
    if ((int) $forcePasswordResetFlag === 1)
    {
        // Generate a fresh reset token so the user can set a new password
        $token     = g2ml_generateToken(32);
        $tokenHash = hash('sha256', $token);
        $expiry    = date('Y-m-d H:i:s', time() + (int) getSetting('auth.password_reset_expiry', 3600));

        // Save the hash of the new reset token and its expiry time.
        dbUpdate(
            "UPDATE tblUsers SET passwordResetToken = ?, passwordResetExpiry = ? WHERE userUID = ?",
            'ssi',
            [$tokenHash, $expiry, $user['userUID']]
        );

        // Log that a password reset was forced.
        logActivity('login', 'force_password_reset', 403, [
            'userUID' => $user['userUID'],
            'logData' => ['email' => $email],
        ]);

        // 🛡️ Store token in session to avoid leaking it via URL/Referer/logs.
        // The reset page leaves it there until it is used or no longer works.
        if (session_status() === PHP_SESSION_ACTIVE)
        {
            // A new session ID first, so an ID someone else planted in this browser cannot reach the token (#351).
            session_regenerate_id(true);
            // Keep the token for the reset page.
            $_SESSION['forced_reset_token'] = $token;
            // This link was not e-mailed, so using it confirms no address (D-066).
            $_SESSION['unmailed_reset_hash'] = $tokenHash;
        }

        // Refuse, and tell the page to offer the password reset.
        return [
            'success'            => false,
            'error'              => 'A password reset is required for your account. Please check your email or use the link below.',
            'locked'             => false,
            'lockSeconds'        => 0,
            'forcePasswordReset' => true,
        ];
    }

    // Reset failed login attempts and update login metadata
    if (isset($_SERVER['REMOTE_ADDR'])) // The web server reported the visitor's address.
    {
        $remoteAddress = $_SERVER['REMOTE_ADDR']; // Use it.
    }
    else // Not reported.
    {
        $remoteAddress = '0.0.0.0'; // Fall back to the placeholder address.
    }
    $ipAddress = g2ml_clientIpOrDefault($remoteAddress); // Use the proxy-aware client address; the value given is only a fallback.

    // Clear the failed attempts and the lock, and record the time and address of this sign-in.
    dbUpdate(
        "UPDATE tblUsers SET failedLoginAttempts = 0, lockedUntil = NULL, lastLoginAt = NOW(), lastLoginIP = ? WHERE userUID = ?",
        'si',
        [$ipAddress, $user['userUID']]
    );

    // Check if password hash needs rehashing (algorithm upgrade)
    // 📖 Reference: security.php → g2ml_passwordNeedsRehash()
    if (g2ml_passwordNeedsRehash($user['passwordHash']))
    {
        $newHash = g2ml_hashPassword($password);

        // Save the password under the newer algorithm.
        dbUpdate(
            "UPDATE tblUsers SET passwordHash = ? WHERE userUID = ?",
            'si',
            [$newHash, $user['userUID']]
        );
    }

    // A new PHP session number (against session fixation), and nothing kept
    // from whoever used this browser before: remembered form results (#291),
    // other accounts' typed values (D-094) and the "sign-in just ran out" mark.
    // One function for every way of signing in (session.php, #368).
    g2ml_signInFreshStart((int) $user['userUID']);

    // Create a database-backed session; ticked, it also sends the sign-in
    // cookie (D-100), and its length follows the role (D-099, D-101).
    $sessionToken = createUserSession((int) $user['userUID'], $staysSignedIn, (string) $user['role']);

    // No session could be made, so log it and refuse.
    if ($sessionToken === false)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: loginUser — createUserSession failed for userUID: ' . $user['userUID']);

        // Refuse with a message the person can understand.
        return [
            'success'     => false,
            'error'       => 'An error occurred during login. Please try again.',
            'locked'      => false,
            'lockSeconds' => 0,
        ];
    }

    // A forced-reset link left by an earlier attempt in this browser is of no further use (#351).
    unset($_SESSION['forced_reset_token'], $_SESSION['unmailed_reset_hash']);

    // Populate $_SESSION with user data: the account's details, its display
    // choice and its account types. The same function fills the session after
    // a test-site hand-over and from the sign-in cookie (session.php, #368).
    g2ml_signInFillSession($user);

    // Log successful login
    logActivity('login', 'success', 200, [
        'userUID' => $user['userUID'],
        'logData' => ['email' => $email],
    ]);

    // Send new login alert if this IP hasn't been seen before
    _g2ml_sendNewLoginAlert($user);

    return [
        'success'     => true,
        'error'       => '',
        'locked'      => false,
        'lockSeconds' => 0,
    ];
}

// ============================================================================
// 🧮 Counting wrong passwords for loginUser() (#455, D-171)
// ============================================================================
// A stranger's wrong guesses must not keep the owner out. So there are two
// separate counts. A connection the account has signed in from has its own
// limit and ignores the account-wide lock. Everyone else shares the
// account-wide lock and a limit per day. A known connection that has used its
// limit joins everyone else.
// ============================================================================

/**
 * Has this account signed in from the visitor's connection before? That is the
 * address of its last sign-in, or of one of its kept sessions. Only sign-ins
 * made since the password was last changed or reset count, and sessions that
 * are still open (a change ends every session but the one that made it). The
 * connection that made that change or reset counts too: it had the e-mailed
 * link, or the old password. Its address is read from the security record of
 * the change in the activity log. IPv6 addresses are compared by their /64
 * block. Reads only; any doubt answers no.
 *
 * @param  array<string, mixed> $user  Needs 'userUID', 'lastLoginIP',
 *                                     'lastLoginAt' and 'passwordChangedAt'.
 * @return bool
 */
function g2ml_signInConnectionKnown(array $user): bool
{
    $here = g2ml_formRateLimitNormaliseIp(g2ml_getClientIP()); // The visitor's connection.

    // No real address, or the stand-in used when none was reported: never known.
    if (filter_var($here, FILTER_VALIDATE_IP) === false || $here === '0.0.0.0') // Not a usable address.
    {
        return false; // A stranger.
    }

    // Was the last sign-in made with the password as it is now?
    $lastSignInCounts = ($user['passwordChangedAt'] === null); // Never changed, so it was.

    if (!$lastSignInCounts && $user['lastLoginAt'] !== null) // Changed, and there has been a sign-in.
    {
        $lastSignInCounts = (strtotime((string) $user['lastLoginAt']) > strtotime((string) $user['passwordChangedAt'])); // After the change.
    }

    // The address of the last sign-in.
    if ($lastSignInCounts && g2ml_formRateLimitNormaliseIp((string) $user['lastLoginIP']) === $here) // The same connection.
    {
        return true; // Known.
    }

    // The addresses of the sign-ins still kept, leaving out those a password change or reset ended,
    // and the address that made the latest change or reset.
    $rows = dbSelect( // One row per address.
        'SELECT `s`.`ipAddress` FROM `tblUserSessions` AS `s` INNER JOIN `tblUsers` AS `u` ON `u`.`userUID` = `s`.`userUID` WHERE `s`.`userUID` = ? AND (`u`.`passwordChangedAt` IS NULL OR `s`.`createdAt` > `u`.`passwordChangedAt` OR `s`.`isActive` = 1)' // Newer than the change, or still open.
        . ' UNION SELECT `a`.`ipAddress` FROM `tblActivityLog` AS `a` INNER JOIN `tblUsers` AS `c` ON `c`.`userUID` = `a`.`userUID` WHERE `a`.`userUID` = ? AND `a`.`logAction` IN (\'password_reset\', \'change_password\') AND `a`.`logStatus` = \'success\' AND `a`.`createdAt` >= `c`.`passwordChangedAt`', // The change itself. An older one is before that time.
        'ii', // Two numbers.
        [$user['userUID'], $user['userUID']] // The account, for each half.
    );

    if (!is_array($rows)) // The list could not be read.
    {
        return false; // Treated as a stranger.
    }

    foreach ($rows as $row) // Each address.
    {
        if (g2ml_formRateLimitNormaliseIp((string) $row['ipAddress']) === $here) // The same connection.
        {
            return true; // Known.
        }
    }

    return false; // No match.
}

/**
 * Take a place in the counts of wrong passwords, before the password is tried.
 *
 * A known connection has two counts: its own tries within one lock-out period,
 * and the tries from all known connections within a day. When either is used
 * up, or cannot be kept, it is treated as a stranger. A stranger has one count,
 * per day. If that cannot be kept, the attempt goes ahead with only the
 * account-wide lock, so a fault here does not stop people signing in. But when
 * a count is busy (its database lock was not free in time), the attempt is
 * refused, so that sending many guesses at once gains nothing.
 *
 * @param  array<string, mixed> $user   Needs 'userUID' and 'passwordHash'.
 * @param  bool                 $known  From g2ml_signInConnectionKnown().
 * @return array{known: bool, limited: bool, windowUID: int|null, dayUID: int|null, attempts: int}
 *         'attempts' counts this one, for a known connection's log record.
 */
function g2ml_signInReservePlace(array $user, bool $known): array
{
    $place   = ['known' => false, 'limited' => false, 'windowUID' => null, 'dayUID' => null, 'attempts' => 0]; // Nothing taken yet.
    $seconds = max(1, (int) getSetting('security.lockout_duration', 900)); // The short period.
    $maxAttempts = max(1, (int) getSetting('security.max_login_attempts', 5)); // At least one try.
    $limits  = g2ml_signInDailyLimits($seconds, $maxAttempts); // The day's limits.

    if ($limits === null) // The settings are too strict for counts.
    {
        return $place; // Only the account lock applies, to everyone.
    }

    if ($known) // The connection has its own counts.
    {
        $connection  = g2ml_signInCountHash((int) $user['userUID'], (string) $user['passwordHash'], g2ml_formRateLimitNormaliseIp(g2ml_getClientIP())); // This connection's count.
        $window      = g2ml_formRateLimitReserve('login_known', [$seconds => $maxAttempts], $connection); // Its tries lately.

        if (isset($window['busy'])) // Too many at once.
        {
            $place['limited'] = true; // Refused.

            return $place; // Nothing was taken.
        }

        if ($window['outcome'] === 'allowed') // A place taken in the short count.
        {
            $account = g2ml_signInCountHash((int) $user['userUID'], (string) $user['passwordHash']); // The account's count.
            $day     = g2ml_formRateLimitReserve('login_known_day', [86400 => $limits['known']], $account); // Known connections' tries today.

            if ($day['outcome'] === 'allowed') // Both taken.
            {
                $place['known']     = true; // Counted as known.
                $place['windowUID'] = $window['attemptUID']; // To give back on success.
                $place['dayUID']    = $day['attemptUID']; // To give back on success.
                $place['attempts']  = $window['counts'][$seconds] + 1; // Those before, and this one.

                return $place; // Go ahead.
            }

            g2ml_formRateLimitRelease($window['attemptUID']); // The password will not be tried on this count.

            if (isset($day['busy'])) // Too many at once.
            {
                $place['limited'] = true; // Refused.

                return $place; // Nothing is held.
            }
        }
    }

    // A stranger, or a known connection that has used its tries or could not be counted.
    $account = g2ml_signInCountHash((int) $user['userUID'], (string) $user['passwordHash']); // The account's count.
    $day     = g2ml_formRateLimitReserve('login_account', [86400 => $limits['stranger']], $account); // One count for every stranger.

    $place['limited'] = ($day['outcome'] === 'limited' || isset($day['busy'])); // The day is used up, or too many at once.
    $place['dayUID']  = $day['attemptUID']; // Null unless a place was taken.

    return $place; // The answer for a stranger.
}

/**
 * Refuse a sign-in because of too many wrong passwords, and record it.
 *
 * @param  array<string, mixed> $user
 * @param  string               $email
 * @param  int                  $remainingSeconds  How long the lock still has; 0
 *                                                 when a count refused it. It is
 *                                                 recorded, and not put in the words.
 * @return array{success: bool, error: string, locked: bool, lockSeconds: int}
 */
function g2ml_signInRefuseLocked(array $user, string $email, int $remainingSeconds): array
{
    // A stranger can repeat this for ever, so it is capped per address (#348).
    $logDetails = g2ml_securityLogPlace('log_refused_login'); // Under the hourly cap?

    if ($logDetails !== null) // Yes.
    {
        $logDetails['email'] = $email; // Masked by the logger (#347).
        $logDetails['remainingSeconds'] = $remainingSeconds; // How long is left.

        logActivity('login', 'locked_out', 403, [ // The record itself.
            'userUID' => $user['userUID'], // Which account.
            'logData' => $logDetails, // The details.
        ]);
    }

    // The same words whether a lock or a count refused it, so the answer does not say which.
    $message = g2ml_words('login.locked_message', 'Account temporarily locked. Please try again later or reset your password.'); // Translatable.

    return [ // The same shape as loginUser() answers.
        'success'     => false, // Refused.
        'error'       => $message, // The words shown.
        'locked'      => true, // The page shows its lock warning.
        'lockSeconds' => $remainingSeconds, // Seconds left, or 0.
    ];
}

/**
 * Put a stranger's guess on the account's count before the password is tried,
 * and lock the account when that is the last one allowed in a row. The check
 * for a running lock and the adding of one are a single statement, so of many
 * guesses sent at the same moment no more get through than the lock allows.
 * A right password clears the count again.
 *
 * @param  array<string, mixed> $user
 * @param  bool                 $forgetOldLock  Start the count again if the
 *                                              last lock has run out.
 * @return int|null  How many are now counted, or null when the account is locked
 *                   (or the count could not be written): do not try the password.
 */
function g2ml_signInClaimGuess(array $user, bool $forgetOldLock): ?int
{
    $maxAttempts    = max(1, (int) getSetting('security.max_login_attempts', 5)); // How many in a row lock it, at least one.
    $lockoutSeconds = (int) getSetting('security.lockout_duration', 900); // For how long.
    $now            = date('Y-m-d H:i:s'); // The same clock the lock is written with.

    if ($forgetOldLock) // A lock that has run out is cleared, count and all.
    {
        dbUpdate( // Only a lock whose time has passed.
            'UPDATE `tblUsers` SET `failedLoginAttempts` = 0, `lockedUntil` = NULL WHERE `userUID` = ? AND `lockedUntil` IS NOT NULL AND `lockedUntil` <= ?', // Count and lock cleared together.
            'is', // A number and a time.
            [$user['userUID'], $now] // The account, and now.
        );
    }

    // `lockedUntil` is set first, because it must see the count as it was before this guess.
    $changed = dbUpdate( // Only when no lock is running.
        'UPDATE `tblUsers` SET `lockedUntil` = CASE WHEN `failedLoginAttempts` + 1 >= ? THEN ? ELSE `lockedUntil` END, `failedLoginAttempts` = `failedLoginAttempts` + 1 WHERE `userUID` = ? AND (`lockedUntil` IS NULL OR `lockedUntil` <= ?)', // Set the lock, then add one.
        'isis', // Number, time, number, time.
        [$maxAttempts, date('Y-m-d H:i:s', time() + $lockoutSeconds), $user['userUID'], $now] // The limit, when the lock would end, the account, now.
    );

    if ($changed !== 1) // Locked by now, or the database failed.
    {
        return null; // Refuse.
    }

    // Read the count back, to choose which record to write if the password is wrong.
    $row = dbSelectOne('SELECT `failedLoginAttempts` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$user['userUID']]); // As stored now.

    if (is_array($row)) // Read.
    {
        return (int) $row['failedLoginAttempts']; // As stored now.
    }

    return (int) $user['failedLoginAttempts'] + 1; // What it should be.
}

/**
 * Record a stranger's wrong password, saying so when it locked the account.
 *
 * @param  array<string, mixed> $user
 * @param  string               $email
 * @param  int                  $attempts  From g2ml_signInClaimGuess().
 * @return void
 */
function g2ml_signInLogWrongPassword(array $user, string $email, int $attempts): void
{
    if ($attempts >= max(1, (int) getSetting('security.max_login_attempts', 5))) // This guess locked it.
    {
        logActivity('login', 'account_locked', 403, [ // Kept as a security record.
            'userUID' => $user['userUID'], // Which account.
            'logData' => ['email' => $email, 'attempts' => $attempts], // How many.
        ]);
    }
    else // Not locked yet.
    {
        logActivity('login', 'wrong_password', 401, [ // Kept as a security record.
            'userUID' => $user['userUID'], // Which account.
            'logData' => ['email' => $email, 'attempts' => $attempts], // How many so far.
        ]);
    }
}

// ============================================================================
// 🚪 Logout User
// ============================================================================

/**
 * Log out the current user.
 *
 * Destroys the database session and PHP session, then logs the activity.
 *
 * @return void
 */
function logoutUser(): void
{
    if (isset($_SESSION['user_uid'])) // A user is signed in.
    {
        $userUID = $_SESSION['user_uid']; // Remember who, for the activity log.
    }
    else // Nobody is signed in.
    {
        $userUID = null; // No user to log.
    }

    // The display choice in use, to keep for the rest of the visit (#354).
    $keptDisplay = null;

    // The account's choice comes first.
    if (isset($_SESSION['user_display_prefs']))
    {
        $keptDisplay = $_SESSION['user_display_prefs']; // From the account.

        // An allowed cookie is brought up to it, because it is read before the session.
        if (function_exists('g2ml_displayKeepAfterSignOut'))
        {
            g2ml_displayKeepAfterSignOut($keptDisplay); // Only with permission.
        }
    }
    elseif (isset($_SESSION['g2ml_display']))
    {
        $keptDisplay = $_SESSION['g2ml_display']; // Chosen during this visit.
    }

    // On the live site only: signing out here also ends this person's
    // sign-ins on any test site set to share the go2my.link sign-in (#158,
    // D-111). Done first, while the account number is still known.
    if ($userUID !== null && function_exists('g2ml_testSignInEndShared'))
    {
        g2ml_testSignInEndShared((int) $userUID); // Does nothing on a test copy.
    }

    // Destroy the session (DB + PHP)
    destroyUserSession();

    // Log the activity
    if ($userUID !== null)
    {
        logActivity('logout', 'success', 200, [
            'userUID' => $userUID,
        ]);
    }

    // Start an empty session holding only the display choice (#354).
    if ($keptDisplay !== null && session_status() === PHP_SESSION_NONE && !headers_sent())
    {
        session_start(); // A session with nothing in it.
        session_regenerate_id(true); // A new ID, sent to the browser.
        $_SESSION = ['g2ml_display' => $keptDisplay, '_g2ml_session_created' => time()]; // Nothing else is carried over.
    }
}

// ============================================================================
// 🚪 Signing out needs a button on our own page (#372)
// ============================================================================
// Signing out used to happen on any visit to /logout. Any other website could
// then sign a person out by putting that address in a link or an image. Now
// only a form sent from our own page, carrying its form token, signs anybody
// out. A plain visit to /logout (an old bookmark, a link, a browser without
// JavaScript) shows a page with a "Sign out" button instead. The main site and
// the dashboard each have their own /logout page, because the dashboard's
// security policy only lets its forms post to the dashboard itself.
// ============================================================================

/**
 * PURE — what the sign-out page does with one request (#372).
 *
 * @param  string $method    The request method, for example 'GET' or 'POST'.
 * @param  bool   $signedIn  Whether somebody is signed in on this request.
 * @param  bool   $tokenOK   Whether a POST carried a good form token. Ignored
 *                           for any other method.
 * @return string  'sign_out' (sign the person out now), 'confirm' (show the
 *                 button), 'refused' (a form whose token failed: show the
 *                 button with a note) or 'signed_out' (nobody is signed in).
 */
function g2ml_signOutAction(string $method, bool $signedIn, bool $tokenOK): string
{
    // Nobody to sign out, whatever was sent.
    if (!$signedIn)
    {
        return 'signed_out'; // Said so, or sent home.
    }

    // Anything but a form only ever shows the button.
    if (strtoupper($method) !== 'POST')
    {
        return 'confirm'; // A link, a bookmark or an image never signs anyone out.
    }

    // A form from our own page.
    if ($tokenOK)
    {
        return 'sign_out'; // Signed out now.
    }

    // A form whose token was old, used or missing.
    return 'refused'; // The button is shown again.
}

/**
 * PURE — where the browser goes after signing out, or when nobody was signed
 * in, on each site (#372). Always an address on the same site: the dashboard's
 * security policy refuses to follow a form to another site, so the dashboard
 * shows its own "You are signed out" page.
 *
 * @param  string $site      'main' (go2my.link) or 'admin' (the dashboard).
 * @param  bool   $signedOut True straight after signing out; false when nobody
 *                           was signed in to begin with.
 * @return string            A path on the same site.
 */
function g2ml_signOutNextAddress(string $site, bool $signedOut): string
{
    // The dashboard: its own sign-out page, which says the person is signed out.
    if ($site === 'admin')
    {
        return '/logout'; // Shown to someone who is not signed in.
    }

    // The main site, straight after signing out: the home page says so.
    if ($signedOut)
    {
        return '/?logged_out=1'; // As before #372.
    }

    // The main site, nobody signed in: the home page.
    return '/';
}

// ============================================================================
// 🔍 Authentication State Checks
// ============================================================================

/**
 * Check if the current request is from an authenticated user.
 *
 * Verifies both the PHP session and the database-backed session token.
 *
 * @return bool  True if the user is authenticated
 */
function isAuthenticated(): bool
{
    // Check PHP session has a user UID
    if (!isset($_SESSION['user_uid']) || (int) $_SESSION['user_uid'] <= 0)
    {
        return false;
    }

    // Validate the database-backed session
    return validateUserSession();
}

/**
 * Get the current authenticated user's data from the session.
 *
 * Returns null if not authenticated.
 *
 * @return array|null  User data array, or null if not logged in
 */
function getCurrentUser(): ?array
{
    if (!isAuthenticated())
    {
        return null;
    }

    // Read each session value, falling back to a safe default when it is missing.
    if (isset($_SESSION['user_email'])) // The session holds the email value.
    {
        $currentEmail = $_SESSION['user_email']; // Use it.
    }
    else // The session has none.
    {
        $currentEmail = ''; // Fall back to the default.
    }

    if (isset($_SESSION['user_display_name'])) // The session holds the displayName value.
    {
        $currentDisplayName = $_SESSION['user_display_name']; // Use it.
    }
    else // The session has none.
    {
        $currentDisplayName = ''; // Fall back to the default.
    }

    if (isset($_SESSION['user_first_name'])) // The session holds the firstName value.
    {
        $currentFirstName = $_SESSION['user_first_name']; // Use it.
    }
    else // The session has none.
    {
        $currentFirstName = ''; // Fall back to the default.
    }

    if (isset($_SESSION['user_last_name'])) // The session holds the lastName value.
    {
        $currentLastName = $_SESSION['user_last_name']; // Use it.
    }
    else // The session has none.
    {
        $currentLastName = ''; // Fall back to the default.
    }

    if (isset($_SESSION['user_role'])) // The session holds the role value.
    {
        $currentRole = $_SESSION['user_role']; // Use it.
    }
    else // The session has none.
    {
        $currentRole = 'User'; // Fall back to the default.
    }

    if (isset($_SESSION['user_org_handle'])) // The session holds the orgHandle value.
    {
        $currentOrgHandle = $_SESSION['user_org_handle']; // Use it.
    }
    else // The session has none.
    {
        $currentOrgHandle = '[default]'; // Fall back to the default.
    }

    if (isset($_SESSION['user_avatar'])) // The session holds the avatar value.
    {
        $currentAvatar = $_SESSION['user_avatar']; // Use it.
    }
    else // The session has none.
    {
        $currentAvatar = ''; // Fall back to the default.
    }

    if (isset($_SESSION['user_timezone'])) // The session holds the timezone value.
    {
        $currentTimezone = $_SESSION['user_timezone']; // Use it.
    }
    else // The session has none.
    {
        $currentTimezone = 'UTC'; // Fall back to the default.
    }

    if (isset($_SESSION['email_verified'])) // The session holds the emailVerified value.
    {
        $currentEmailVerified = $_SESSION['email_verified']; // Use it.
    }
    else // The session has none.
    {
        $currentEmailVerified = 0; // Fall back to the default.
    }

    if (isset($_SESSION['user_account_types'])) // The session holds the accountTypes value.
    {
        $currentAccountTypes = $_SESSION['user_account_types']; // Use it.
    }
    else // The session has none.
    {
        $currentAccountTypes = []; // Fall back to the default.
    }

    // Build the user data array from the values read above.
    return [
        'userUID'       => (int) $_SESSION['user_uid'],
        'email'         => $currentEmail,
        'displayName'   => $currentDisplayName,
        'firstName'     => $currentFirstName,
        'lastName'      => $currentLastName,
        'role'          => $currentRole,
        'orgHandle'     => $currentOrgHandle,
        'avatar'        => $currentAvatar,
        'timezone'      => $currentTimezone,
        'emailVerified' => (int) $currentEmailVerified,
        'accountTypes'  => $currentAccountTypes,
    ];
}

/**
 * Require authentication to access a page.
 *
 * If the user is not authenticated, redirects to the login page with a
 * redirect-back parameter. If the user's role is below the minimum required,
 * shows a 403 error page.
 *
 * @param  string $minRole  Minimum role required (default: 'User')
 * @return void             Returns normally if authenticated, exits otherwise
 */
function requireAuth(string $minRole = 'User'): void
{
    if (!isAuthenticated())
    {
        // A dashboard form sent just as the sign-in ran out: keep what was
        // typed, for the same account only, until it signs in again
        // (form_refill.php, D-094). Nothing is saved or done with it.
        if (function_exists('g2ml_formStashAfterSignInEnded') && isset($_SESSION['_g2ml_signin_ended_uid']) && is_int($_SESSION['_g2ml_signin_ended_uid']))
        {
            // Its answer only says whether anything was kept.
            g2ml_formStashAfterSignInEnded($_SESSION['_g2ml_signin_ended_uid']);
        }

        $redirectURL = '/'; // The home page, unless the address asked for is known.

        // The address asked for, to come back to after signing in.
        if (isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI']))
        {
            $redirectURL = $_SERVER['REQUEST_URI']; // Path and query.
        }

        // This copy's own addresses (#158, D-057): the live site's, or a test
        // copy's such as alpha.go2my.link, so a sign-in on a test copy never
        // goes through the live site. The live addresses only when the helper
        // is not loaded.
        $loginAddress     = 'https://go2my.link/login'; // The live sign-in page.
        $dashboardAddress = 'https://admin.go2my.link';  // The live dashboard.

        // The copy-aware helper is loaded (main_site_url.php).
        if (function_exists('g2ml_currentSiteURL'))
        {
            $loginAddress     = g2ml_currentSiteURL('main', '/login'); // This copy's sign-in page.
            $dashboardAddress = g2ml_currentSiteURL('admin', '');      // This copy's dashboard.
        }

        // The login page lives on the main site, so a dashboard path on its
        // own (for example /links) would send the person to a main-site page
        // that does not exist after they sign in. Send the full dashboard
        // address instead; the login page accepts full addresses only on this
        // copy's dashboard (#281, #158).
        if (function_exists('g2ml_getComponent') && g2ml_getComponent() === 'Admin')
        {
            $redirectURL = $dashboardAddress . $redirectURL; // The full address.
        }

        header('Location: ' . $loginAddress . '?redirect=' . urlencode($redirectURL)); // To the sign-in page, and back.
        exit; // Nothing else runs.
    }

    // Check role level
    if (isset($_SESSION['user_role'])) // The session holds a role.
    {
        $userRole = $_SESSION['user_role']; // Use it.
    }
    else // No role stored.
    {
        $userRole = 'User'; // Treat the visitor as an ordinary user.
    }

    // Refuse a signed-in user whose role is too low.
    if (!hasMinimumRole($userRole, $minRole))
    {
        http_response_code(403);

        if (isset($_SESSION['user_uid'])) // A user number is in the session.
        {
            $deniedUserUID = $_SESSION['user_uid']; // Log it.
        }
        else // None stored.
        {
            $deniedUserUID = null; // Log no user.
        }

        // Log the refusal with the role needed and the role held.
        logActivity('auth', 'insufficient_role', 403, [
            'userUID' => $deniedUserUID,
            'logData' => ['required' => $minRole, 'actual' => $userRole],
        ]);

        // "color-scheme" lets the browser draw this unstyled page dark on a dark device (#354).
        echo '<!DOCTYPE html><html lang="en-GB"><head><meta charset="UTF-8"><meta name="color-scheme" content="light dark"><title>403 — Access Denied</title></head><body>';
        echo '<div style="text-align:center;padding:60px;font-family:sans-serif;">';
        echo '<h1>403 — Access Denied</h1>';
        echo '<p>You do not have permission to access this page.</p>';
        $homeAddress = 'https://go2my.link'; // The live home page, when the helper is missing.

        // This copy's own home page (#158): a test copy's, not the live one.
        if (function_exists('g2ml_currentSiteURL'))
        {
            $homeAddress = g2ml_currentSiteURL('main', ''); // This copy's main address.
        }

        echo '<a href="' . htmlspecialchars($homeAddress, ENT_QUOTES, 'UTF-8') . '">Return to Homepage</a>'; // A way back.
        echo '</div></body></html>';
        exit;
    }
}

// ============================================================================
// 🔒 Password Validation
// ============================================================================

/**
 * Validate password strength against configurable rules.
 *
 * Rules are loaded from tblSettings:
 *   - security.password_min_length (default: 8)
 *   - security.password_require_uppercase (default: true)
 *   - security.password_require_lowercase (default: true)
 *   - security.password_require_number (default: true)
 *   - security.password_require_special (default: false)
 *
 * @param  string $password  The plaintext password to validate
 * @return array             ['valid' => bool, 'errors' => string[]]
 */
function validatePasswordStrength(string $password): array
{
    $errors = [];

    // Minimum length
    $minLength = (int) getSetting('security.password_min_length', 8);

    // Refuse a password that is too short.
    if (strlen($password) < $minLength)
    {
        $errors[] = 'Password must be at least ' . $minLength . ' characters long.';
    }

    // Maximum length (prevent DoS via very long passwords for Argon2id)
    if (strlen($password) > 128)
    {
        $errors[] = 'Password must be 128 characters or fewer.';
    }

    // Require uppercase letter
    if (getSetting('security.password_require_uppercase', true))
    {
        if (!preg_match('/[A-Z]/', $password))
        {
            $errors[] = 'Password must contain at least one uppercase letter.';
        }
    }

    // Require lowercase letter
    if (getSetting('security.password_require_lowercase', true))
    {
        if (!preg_match('/[a-z]/', $password))
        {
            $errors[] = 'Password must contain at least one lowercase letter.';
        }
    }

    // Require number
    if (getSetting('security.password_require_number', true))
    {
        if (!preg_match('/[0-9]/', $password))
        {
            $errors[] = 'Password must contain at least one number.';
        }
    }

    // Require special character
    if (getSetting('security.password_require_special', false))
    {
        if (!preg_match('/[^A-Za-z0-9]/', $password))
        {
            $errors[] = 'Password must contain at least one special character.';
        }
    }

    return [
        'valid'  => (count($errors) === 0),
        'errors' => $errors,
    ];
}

// ============================================================================
// 📧 Email Verification
// ============================================================================

/**
 * Generate a new email verification token for a user.
 *
 * Stores the SHA-256 hash of the token in tblUsers with a 24-hour expiry.
 *
 * With a waiting time, nothing is changed if the account's present link was
 * made less than that long ago (#350). The time a link was made is its expiry
 * less its lifetime. The check and the change are one statement, so requests
 * arriving together cannot each make a link.
 *
 * @param  int               $userUID          The user's UID
 * @param  int               $cooldownSeconds  Shortest time between links; 0 for none
 * @return string|false|null                   The plaintext token, null if the present
 *                                             link is too new, or false on failure
 */
function generateEmailVerificationToken(int $userUID, int $cooldownSeconds = 0): string|false|null
{
    // The new link's secret part.
    $token = g2ml_generateToken(32);
    // Only its hash is stored.
    $tokenHash = hash('sha256', $token);
    // How long a link works, in seconds.
    $lifetime = (int) getSetting('auth.email_verification_expiry', 86400);
    // When the new link stops working.
    $expiry = date('Y-m-d H:i:s', time() + $lifetime);

    // Without a waiting time, always replace the link.
    if ($cooldownSeconds <= 0)
    {
        // Save the new link.
        $result = dbUpdate(
            'UPDATE `tblUsers` SET `emailVerifyToken` = ?, `emailVerifyExpiry` = ? WHERE `userUID` = ?',
            'ssi',
            [$tokenHash, $expiry, $userUID]
        );
    }
    else
    {
        // A present link expiring no later than this is old enough to replace.
        // The waiting time never outlasts the link itself.
        $oldEnough = date('Y-m-d H:i:s', time() + $lifetime - min($cooldownSeconds, $lifetime));

        // Save the new link only if the present one is old enough.
        $result = dbUpdate(
            'UPDATE `tblUsers` SET `emailVerifyToken` = ?, `emailVerifyExpiry` = ? WHERE `userUID` = ? AND (`emailVerifyExpiry` IS NULL OR `emailVerifyExpiry` <= ?)',
            'ssis',
            [$tokenHash, $expiry, $userUID, $oldEnough]
        );
    }

    // The database refused.
    if ($result === false)
    {
        // Report the failure.
        return false;
    }

    // Nothing changed because the present link is too new.
    if ($cooldownSeconds > 0 && $result === 0)
    {
        // Say so.
        return null;
    }

    // Hand back the secret part for the e-mail.
    return $token;
}

/**
 * The shortest time between two confirmation links for one account (#350).
 *
 * @return int  Seconds; 0 means no waiting
 */
function g2ml_verificationCooldownSeconds(): int
{
    // Fifteen minutes unless a global admin has chosen otherwise.
    return (int) getSetting('security.verify_resend_cooldown_seconds', 900);
}

/**
 * Let a new link be asked for at once, because the last one could not be sent.
 * The link stays valid, with the waiting time taken off its life.
 *
 * @param  string $email  The address the message was for
 * @return void
 */
function g2ml_releaseVerificationCooldown(string $email): void
{
    // How long a link works, in seconds.
    $lifetime = (int) getSetting('auth.email_verification_expiry', 86400);
    // The expiry a link made exactly one waiting time ago would have.
    $released = date('Y-m-d H:i:s', time() + $lifetime - min(max(g2ml_verificationCooldownSeconds(), 0), $lifetime));

    // Move the expiry back for the account still waiting.
    dbUpdate(
        'UPDATE `tblUsers` SET `emailVerifyExpiry` = ? WHERE `email` = ? AND `emailVerified` = 0 AND `emailVerifyExpiry` > ?',
        'sss',
        [$released, $email, $released]
    );
}

/**
 * E-mail the link that confirms an address.
 *
 * @param  string $email      Where to send it
 * @param  string $firstName  Used in the greeting
 * @param  string $token      The plaintext token the database holds a hash of
 * @return bool               True if the mail system accepted the message
 */
function g2ml_sendVerificationEmail(string $email, string $firstName, string $token): bool
{
    // A test copy sends the live address: its gate would stop an unconfirmed
    // person, and the database (and so the token) is shared (main_site_url.php).
    $verifyURL = g2ml_accountLinkURL('/verify-email?token=' . urlencode($token));

    // Hand the message to the mail system.
    $sent = g2ml_sendEmail(
        $email,
        'Verify Your Email — ' . getSetting('site.name', 'Go2My.Link'),
        'verify_email',
        [
            'firstName'       => $firstName,
            'verificationURL' => $verifyURL,
        ]
    );

    // A link that never left must not make the person wait for another (#350).
    if (!$sent)
    {
        // Allow a new request at once.
        g2ml_releaseVerificationCooldown(strtolower(trim($email)));
    }

    // Say whether the mail system accepted it.
    return $sent;
}

/**
 * The PHP function on this server that sends the answer to the browser while
 * the script carries on. PHP-FPM and LiteSpeed have one; other setups do not.
 *
 * @return string  The function's name, or '' when there is none
 */
function g2ml_responseFinisher(): string
{
    // Try each known function.
    foreach (['fastcgi_finish_request', 'litespeed_finish_request'] as $name)
    {
        // Use the first this server has.
        if (function_exists($name))
        {
            // Its name.
            return $name;
        }
    }

    // None here.
    return '';
}

/**
 * Do some work after the visitor has had the answer, so that how long it takes
 * cannot be seen (#350). Where the server cannot do that, the work is done at
 * once, as before.
 *
 * @param  Closure $work      What to do
 * @param  string  $finisher  g2ml_responseFinisher()'s answer
 * @return void
 */
function g2ml_afterResponse(Closure $work, string $finisher): void
{
    // No way to answer first.
    if ($finisher === '')
    {
        // Do it now.
        $work();

        // Nothing to keep.
        return;
    }

    // Keep it until the page has been printed.
    $GLOBALS['_g2ml_after_response'][] = ['work' => $work, 'finisher' => $finisher];
}

/**
 * Send the answer, then do the work kept by g2ml_afterResponse(). The main
 * site's router calls this last, while the database connection is still open.
 *
 * @return void
 */
function g2ml_runAfterResponse(): void
{
    // Nothing was kept.
    if (empty($GLOBALS['_g2ml_after_response']))
    {
        // Nothing to do.
        return;
    }

    // Take the list.
    $kept = $GLOBALS['_g2ml_after_response'];
    // So it cannot run twice.
    unset($GLOBALS['_g2ml_after_response']);

    // Let the visitor's next page load while this carries on.
    if (session_status() === PHP_SESSION_ACTIVE)
    {
        // Save and release the session.
        session_write_close();
    }

    // Carry on even if the browser goes away.
    ignore_user_abort(true);
    // Send the answer now.
    $kept[0]['finisher']();

    // Do each piece of work.
    foreach ($kept as $item)
    {
        // Run it.
        $item['work']();
    }
}

/**
 * Send a new confirmation link, if the address belongs to an account that
 * still needs one (#293). The old link stops working. Each account can be sent
 * one link per waiting time, whoever asks and from wherever (#350).
 *
 * The public page must say the same thing whatever this returns, so that it
 * does not tell a stranger whether an address has an account.
 *
 * The caller must have applied the 'verify_resend' rate limit.
 *
 * @param  string $email  The address
 * @return string         'sent', 'recently_sent' (the present link is too new),
 *                        'not_needed' (no account, already confirmed,
 *                        switched off or suspended) or 'failed'
 */
function g2ml_resendVerification(string $email): string
{
    $user = dbSelectOne(
        "SELECT `userUID`, `firstName`, `email` FROM `tblUsers`
         WHERE `email` = ? AND `emailVerified` = 0 AND `isActive` = 1 AND `isSuspended` = 0
         LIMIT 1",
        's',
        [strtolower(trim($email))]
    );

    // A database failure: report it as failed.
    if ($user === false)
    {
        return 'failed';
    }

    // No such unconfirmed account: nothing to send.
    if ($user === null)
    {
        return 'not_needed';
    }

    // Make a new link unless the present one is too new.
    $token = generateEmailVerificationToken((int) $user['userUID'], g2ml_verificationCooldownSeconds());

    // Too soon: the present link is kept and nothing is sent.
    if ($token === null)
    {
        // Say so (the public page does not show it).
        return 'recently_sent';
    }

    // Send the new link, and report a failure when no link could be made or sent.
    if ($token === false || !g2ml_sendVerificationEmail((string) $user['email'], (string) $user['firstName'], $token))
    {
        g2ml_serverLog('[Go2My.Link] ERROR: could not send a new verification e-mail for userUID ' . (int) $user['userUID']);

        // Report the failure.
        return 'failed';
    }

    // Log that a new link was sent.
    logActivity('verify_email_resend', 'success', 200, ['userUID' => (int) $user['userUID']]);

    return 'sent';
}

/**
 * Mark every session of one account inactive.
 *
 * Done before an address becomes confirmed, so a browser signed in before then
 * (perhaps by someone who registered with another person's address) does not
 * come back to life (#350).
 *
 * @param  int  $userUID  The account
 * @return bool           False if the database refused
 */
function g2ml_endAllUserSessions(int $userUID): bool
{
    // Switch off every session still on.
    $ended = dbUpdate(
        'UPDATE `tblUserSessions` SET `isActive` = 0 WHERE `userUID` = ? AND `isActive` = 1',
        'i',
        [$userUID]
    );

    // Zero sessions is success; only a refusal is not.
    return ($ended !== false);
}

/**
 * Verify a user's email address using the submitted token.
 *
 * Hashes the submitted token, looks up the matching user, verifies expiry,
 * ends the account's older sessions and sets emailVerified = 1.
 *
 * @param  string $token  The plaintext verification token (from URL)
 * @return array          ['success' => bool, 'error' => string]
 */
function verifyEmail(string $token): array
{
    if ($token === '')
    {
        return ['success' => false, 'error' => 'Verification token is required.'];
    }

    // Only the hash of the token is stored, so look it up by hash.
    $tokenHash = hash('sha256', $token);

    // Find the user with this token
    $user = dbSelectOne(
        "SELECT userUID, emailVerifyExpiry, emailVerified
         FROM tblUsers
         WHERE emailVerifyToken = ?
         LIMIT 1",
        's',
        [$tokenHash]
    );

    // No such token: refuse as an invalid link.
    if ($user === null || $user === false)
    {
        return ['success' => false, 'error' => g2ml_words('verify_email.error_invalid', 'Invalid or expired verification link.')];
    }

    // Check if already verified
    if ((int) $user['emailVerified'] === 1)
    {
        return ['success' => true, 'error' => ''];
    }

    // Check expiry
    if ($user['emailVerifyExpiry'] !== null && strtotime($user['emailVerifyExpiry']) < time())
    {
        return ['success' => false, 'error' => g2ml_words('verify_email.error_expired', 'This verification link has expired. Please request a new one.')];
    }

    // Why the address could not be confirmed, if it could not.
    $notConfirmed = g2ml_words('verify_email.error_not_saved', 'Your email address could not be confirmed just now. Please click the link again in a few minutes.');

    // Older sessions end first. If that fails, the address stays unconfirmed.
    if (!g2ml_endAllUserSessions((int) $user['userUID']))
    {
        // Tell the person to try again.
        return ['success' => false, 'error' => $notConfirmed];
    }

    // Mark the address confirmed and use up the link.
    $saved = dbUpdate(
        'UPDATE `tblUsers` SET `emailVerified` = 1, `emailVerifiedAt` = NOW(), `emailVerifyToken` = NULL, `emailVerifyExpiry` = NULL WHERE `userUID` = ?',
        'i',
        [$user['userUID']]
    );

    // The database refused.
    if ($saved === false)
    {
        // Tell the person to try again.
        return ['success' => false, 'error' => $notConfirmed];
    }

    // Log that the address was confirmed.
    logActivity('verify_email', 'success', 200, [
        'userUID' => $user['userUID'],
    ]);

    return ['success' => true, 'error' => ''];
}

// ============================================================================
// 💾 Save a new password and sign out, together or not at all (#351)
// ============================================================================

/**
 * Run the statement that saves a new password and end the account's sessions in
 * one database transaction. If either part fails, both are undone, so there is
 * never a new password with other sessions still signed in.
 * Reference: https://www.php.net/manual/en/mysqli.begin-transaction.php
 *
 * @param  int               $userUID    The account.
 * @param  string            $sql        An UPDATE that must change exactly one account.
 * @param  string            $types      Its parameter types.
 * @param  array<int, mixed> $params     Its parameters.
 * @param  string            $keepToken  The session to leave signed in; empty ends them all.
 * @return string                        'saved', 'save_failed' or 'sessions_not_ended'. Only
 *                                       'saved' means anything changed.
 */
function g2ml_savePasswordAndEndSessions(int $userUID, string $sql, string $types, array $params, string $keepToken = ''): string
{
    // Until proved otherwise, the password was not saved.
    $outcome = 'save_failed';

    // The database may report a fault by throwing.
    try
    {
        // Nothing can be kept together without a transaction.
        if (!dbBeginTransaction())
        {
            // Stop before changing anything.
            return $outcome;
        }

        // Exactly one account must be saved.
        if (dbUpdate($sql, $types, $params) === 1)
        {
            // From here a failure is about the sessions.
            $outcome = 'sessions_not_ended';

            // Is there a session to leave signed in?
            if ($keepToken !== '')
            {
                // End all the others.
                $ended = (revokeAllOtherSessions($userUID, $keepToken) !== false);
            }
            // Otherwise.
            else
            {
                // End every one.
                $ended = g2ml_endAllUserSessions($userUID);
            }

            // Keep both changes only when both worked.
            if ($ended && dbCommit())
            {
                // Done.
                return 'saved';
            }
        }

        // Undo whatever was changed.
        dbRollback();
    }
    catch (\Throwable $error)
    {
        // Undo whatever was changed.
        dbRollback();
        // Write down why.
        g2ml_serverLog('[Go2My.Link] ERROR: saving a new password failed for userUID=' . $userUID . ': ' . $error->getMessage());
    }

    // Which part failed.
    return $outcome;
}

/**
 * Record that a new password was not saved, and say so to the person.
 *
 * @param  string $outcome  'save_failed' or 'sessions_not_ended'.
 * @param  string $action   'password_reset' or 'change_password', for the activity log.
 * @param  int    $userUID  The account.
 * @return array            ['success' => false, 'error' => string]
 */
function g2ml_passwordNotSaved(string $outcome, string $action, int $userUID): array
{
    // Write it to the server's error log.
    g2ml_serverLog('[Go2My.Link] ERROR: ' . $action . ' did not save the new password (' . $outcome . ') for userUID=' . $userUID);

    // Write it to the activity log.
    logActivity($action, $outcome, 500, [
        // Whose account.
        'userUID' => $userUID,
    ]);

    // The sessions could not be ended, so the password was left as it was.
    if ($outcome === 'sessions_not_ended')
    {
        // Say exactly that.
        return ['success' => false, 'error' => g2ml_words('auth.error_sessions_not_ended', 'Your password has not changed, because we could not sign out your other sessions. Please try again. If it keeps happening, contact us.')];
    }

    // The password itself was not saved.
    return ['success' => false, 'error' => g2ml_words('auth.error_password_not_saved', 'Your new password could not be saved, so it has not changed. Please try again.')];
}

// ============================================================================
// 🔑 Password Reset
// ============================================================================

/**
 * Generate a password reset token and send the reset email.
 *
 * Always returns success to prevent email enumeration — even if the
 * email doesn't exist in the database.
 *
 * @param  string $email  The user's email address
 * @return array          ['success' => true] (always, for enumeration prevention)
 */
function generatePasswordResetToken(string $email): array
{
    $email = strtolower(trim($email));

    // Look up the user
    $user = dbSelectOne(
        "SELECT userUID, firstName, email
         FROM tblUsers
         WHERE email = ? AND isActive = 1
         LIMIT 1",
        's',
        [$email]
    );

    // If user exists, generate token and send email
    if ($user !== null && $user !== false)
    {
        $token     = g2ml_generateToken(32);
        $tokenHash = hash('sha256', $token);
        $expiry    = date('Y-m-d H:i:s', time() + (int) getSetting('auth.password_reset_expiry', 3600));

        // Save the hash of the reset token and its expiry time. A link the setup
        // wizard made to restore this account (#456) is left alone while it
        // works, or anybody who knows the address could cancel it.
        $saved = dbUpdate(
            'UPDATE `tblUsers` SET `passwordResetToken` = ?, `passwordResetExpiry` = ? WHERE `userUID` = ? '
            . 'AND (`passwordResetToken` IS NULL OR `passwordResetToken` NOT LIKE ? OR `passwordResetExpiry` IS NULL OR `passwordResetExpiry` <= ?)',
            'ssiss',
            [$tokenHash, $expiry, $user['userUID'], G2ML_SERVER_RESET_PREFIX . '%', date('Y-m-d H:i:s')]
        );

        // Nothing was changed because such a link is waiting: send nothing, and
        // give the visitor the usual answer.
        if ($saved === 0)
        {
            // Kept in the activity log.
            logActivity('password_reset_request', 'success', 200, [
                'userUID' => $user['userUID'],
                'logData' => ['email' => $email, 'kept' => 'server_restore'],
            ]);

            // The same answer as always.
            return ['success' => true];
        }

        // Send the reset email. A test copy sends the live address: its gate
        // would stop someone who cannot sign in, and the database (and so the
        // token) is shared (main_site_url.php).
        $resetURL = g2ml_accountLinkURL('/reset-password?token=' . urlencode($token));

        // Send the reset link by email.
        g2ml_sendEmail(
            $user['email'],
            'Reset Your Password — ' . getSetting('site.name', 'Go2My.Link'),
            'password_reset',
            [
                'firstName' => $user['firstName'],
                'resetURL'  => $resetURL,
            ]
        );

        // Log that a reset was requested.
        logActivity('password_reset_request', 'success', 200, [
            'userUID' => $user['userUID'],
            'logData' => ['email' => $email],
        ]);
    }

    // Always return success (timing-safe enumeration prevention)
    // 📖 Reference: https://cheatsheetseries.owasp.org/cheatsheets/Forgot_Password_Cheat_Sheet.html
    return ['success' => true];
}

/**
 * Validate a password reset token (check if it's valid and not expired).
 *
 * @param  string $token  The plaintext reset token
 * @return array          ['valid' => bool, 'userUID' => int|null, 'error' => string]
 */
function validatePasswordResetToken(string $token): array
{
    if ($token === '')
    {
        return ['valid' => false, 'userUID' => null, 'error' => 'Reset token is required.'];
    }

    // Only the hash of the token is stored, so look it up by hash (marked for a
    // link the setup wizard made, #456).
    $tokenHash = g2ml_resetTokenFingerprint($token);

    // Find the account that holds this reset token.
    $user = dbSelectOne(
        "SELECT userUID, passwordResetExpiry
         FROM tblUsers
         WHERE passwordResetToken = ?
         LIMIT 1",
        's',
        [$tokenHash]
    );

    // No account holds it: refuse as an invalid link.
    if ($user === null || $user === false)
    {
        return ['valid' => false, 'userUID' => null, 'error' => 'Invalid or expired reset link.'];
    }

    // The link has passed its expiry time.
    if ($user['passwordResetExpiry'] !== null && strtotime($user['passwordResetExpiry']) < time())
    {
        return ['valid' => false, 'userUID' => null, 'error' => 'This reset link has expired. Please request a new one.'];
    }

    return ['valid' => true, 'userUID' => (int) $user['userUID'], 'error' => ''];
}

/**
 * Reset a user's password using a valid reset token.
 *
 * Validates the token, checks password strength, updates the hash,
 * clears the reset token, and revokes all active sessions. A link that came by
 * e-mail also confirms the address (#350, D-066): only its owner can read it.
 * The link made on screen for a forced reset at sign-in does not.
 * A link the setup wizard made to restore an administrator (#456) does, even
 * when it was shown on screen: otherwise an account that was never confirmed
 * could not sign in afterwards (D-063, D-172).
 *
 * @param  string $token        The plaintext reset token
 * @param  string $newPassword  The new plaintext password
 * @return array                ['success' => bool, 'error' => string]
 */
function resetPassword(string $token, string $newPassword): array
{
    // Validate the token
    $tokenCheck = validatePasswordResetToken($token);

    // A bad token ends the reset with its reason.
    if (!$tokenCheck['valid'])
    {
        return ['success' => false, 'error' => $tokenCheck['error']];
    }

    // Validate password strength
    $passwordCheck = validatePasswordStrength($newPassword);

    // A weak password ends the reset with the reasons.
    if (!$passwordCheck['valid'])
    {
        return ['success' => false, 'error' => implode(' ', $passwordCheck['errors'])];
    }

    // A password leaked from another website is refused (#351, D-120). Nothing
    // is saved, so the reset link still works for another try.
    $leakError = g2ml_newPasswordLeakError($newPassword); // leaked_password.php.

    if ($leakError !== '') // The password is on the list.
    {
        return ['success' => false, 'error' => $leakError]; // Say why.
    }

    // The account the token belongs to.
    $userUID = $tokenCheck['userUID'];

    // Hash the new password
    $passwordHash = g2ml_hashPassword($newPassword);

    // Whether the link came by e-mail. Only the sign-in page makes one that
    // does not, and it notes that link's hash in this browser's session.
    $emailed = true;

    // Is this the link made on screen?
    if (isset($_SESSION['unmailed_reset_hash']) && hash_equals((string) $_SESSION['unmailed_reset_hash'], hash('sha256', $token)))
    {
        // It was never e-mailed.
        $emailed = false;
    }

    // Whether this reset is what confirms the address.
    $confirms = false;
    // Set when something needed before saving could not be read.
    $blocked = false;

    // Only an e-mailed link can confirm.
    if ($emailed)
    {
        // Is the address still unconfirmed?
        $state = dbSelectOne('SELECT `emailVerified` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$userUID]);

        // The answer could not be read.
        if (!is_array($state))
        {
            // Do not save.
            $blocked = true;
        }
        elseif ((int) $state['emailVerified'] !== 1)
        {
            // This reset confirms it.
            $confirms = true;
        }
    }

    // The password, the reset link, the forced-reset flag, and when this happened (#455).
    $sql = 'UPDATE `tblUsers` SET `passwordHash` = ?, `passwordResetToken` = NULL, `passwordResetExpiry` = NULL, `failedLoginAttempts` = 0, `lockedUntil` = NULL, `forcePasswordReset` = 0, `passwordChangedAt` = NOW() WHERE `userUID` = ?';

    // The same change, and the address is confirmed with it.
    if ($confirms)
    {
        // One statement, so neither happens alone.
        $sql = 'UPDATE `tblUsers` SET `passwordHash` = ?, `passwordResetToken` = NULL, `passwordResetExpiry` = NULL, `failedLoginAttempts` = 0, `lockedUntil` = NULL, `forcePasswordReset` = 0, `passwordChangedAt` = NOW(), `emailVerified` = 1, `emailVerifiedAt` = NOW(), `emailVerifyToken` = NULL, `emailVerifyExpiry` = NULL WHERE `userUID` = ?';
    }

    // Nothing saved yet.
    $outcome = 'save_failed';

    // Save the password and end every session, together or not at all (#351).
    if (!$blocked)
    {
        // Run both.
        $outcome = g2ml_savePasswordAndEndSessions($userUID, $sql, 'si', [$passwordHash, $userUID]);
    }

    // Stop here: report the failure and send no "password changed" e-mail.
    if ($outcome !== 'saved')
    {
        // Record it and tell the person nothing changed.
        return g2ml_passwordNotSaved($outcome, 'password_reset', $userUID);
    }

    // What the record holds: the account, and for a link the setup wizard made, that it was one.
    $record = ['userUID' => $userUID];

    // A link made on the server to restore an administrator (#456). Only the whole
    // link matches the stored fingerprint, so the word cannot be added to another.
    if (str_starts_with($token, G2ML_SERVER_RESET_PREFIX))
    {
        // Say how the password came to be reset.
        $record['logData'] = ['via' => 'server_restore'];
    }

    // Log that the password was reset. This comes straight after the save
    // and before the e-mail, which can be slow: the sign-in lock reads this
    // record to decide which connection to trust (#455).
    logActivity('password_reset', 'success', 200, $record);

    // Record that the reset also confirmed the address.
    if ($confirms)
    {
        // Kept in the activity log.
        logActivity('verify_email', 'success', 200, [
            'userUID' => $userUID,
            'logData' => ['via' => 'password_reset'],
        ]);
    }

    // Send password changed notification
    $user = dbSelectOne(
        "SELECT firstName, email FROM tblUsers WHERE userUID = ? LIMIT 1",
        'i',
        [$userUID]
    );

    // Tell the account owner by email that the password changed.
    if ($user !== null && $user !== false)
    {
        $ipAddress = g2ml_clientIpOrDefault('Unknown');

        // Send the email with the time and the address of the change.
        g2ml_sendEmail(
            $user['email'],
            'Your Password Has Been Changed — ' . getSetting('site.name', 'Go2My.Link'),
            'password_changed',
            [
                'firstName' => $user['firstName'],
                'changedAt' => date('j M Y, H:i T'),
                'ipAddress' => $ipAddress,
            ]
        );
    }

    return ['success' => true, 'error' => ''];
}

// ============================================================================
// 🔑 Change Password (Authenticated)
// ============================================================================

/**
 * Change password for an authenticated user.
 *
 * Verifies the current password, validates the new one, updates the hash,
 * and revokes all other sessions.
 *
 * @param  int    $userUID         The user's UID
 * @param  string $currentPassword Current plaintext password
 * @param  string      $newPassword     New plaintext password
 * @param  string|null $copyRoot        This copy's folder, for the count of wrong passwords (tests give their own).
 * @param  int|null    $now             The time, Unix seconds (tests give their own).
 * @return array                        ['success' => bool, 'error' => string]
 */
function changePassword(int $userUID, string $currentPassword, string $newPassword, ?string $copyRoot = null, ?int $now = null): array
{
    // This copy's own folder and the time now, unless a test gives its own.
    if ($copyRoot === null)
    {
        $copyRoot = dirname(__DIR__); // The web folder, as G2ML_ROOT is.
    }

    if ($now === null)
    {
        $now = time(); // Now.
    }

    // Get the current password hash
    $user = dbSelectOne(
        "SELECT passwordHash, firstName, email FROM tblUsers WHERE userUID = ? LIMIT 1",
        'i',
        [$userUID]
    );

    // No such account: refuse.
    if ($user === null || $user === false)
    {
        return ['success' => false, 'error' => 'User not found.'];
    }

    // Verify current password, counting wrong ones per account with the other
    // pages that ask for it again (#462): after too many, even the right one is
    // refused for a while.
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'update_admin.php'; // g2ml_updateAdminReauth().
    $proof = g2ml_updateAdminReauth($copyRoot, $userUID, $currentPassword, (string) $user['passwordHash'], $now);

    if ($proof['reason'] === 'unavailable') // Wrong ones cannot be counted, so nothing is checked.
    {
        return ['success' => false, 'error' => g2ml_words('errors.password_unavailable', 'Your password could not be checked just now. Please try again later.')];
    }

    if ($proof['ok'] !== true) // Wrong, nothing typed, or too many wrong ones.
    {
        // Recorded also while locked, so a run of guesses stays visible (the record is capped, #348).
        logActivity('change_password', 'wrong_current', 401, [
            'userUID' => $userUID,
        ]);

        if ($proof['reason'] === 'locked') // Say why even the right one is refused.
        {
            return ['success' => false, 'error' => g2ml_words('errors.password_locked', 'There have been too many wrong passwords. Wait a while, then try again.')];
        }

        // Refuse, because the current password was wrong.
        return ['success' => false, 'error' => 'Current password is incorrect.'];
    }

    // Validate new password strength
    $passwordCheck = validatePasswordStrength($newPassword);

    // A weak new password ends the change with the reasons.
    if (!$passwordCheck['valid'])
    {
        // Recorded: the current password was right, and a guess must leave a trace (#463).
        logActivity('change_password', 'refused_after_password', 400, [
            'userUID' => $userUID,
        ]);

        // Say what is wrong with the new one.
        return ['success' => false, 'error' => implode(' ', $passwordCheck['errors'])];
    }

    // A password leaked from another website is refused (#351, D-120). This
    // comes after the current password was proved, so only the account's owner
    // can make the check run.
    $leakError = g2ml_newPasswordLeakError($newPassword); // leaked_password.php.

    if ($leakError !== '') // The password is on the list.
    {
        // Recorded for the same reason as a weak one (#463).
        logActivity('change_password', 'refused_after_password', 400, [
            'userUID' => $userUID,
        ]);

        return ['success' => false, 'error' => $leakError]; // Say why.
    }

    // Hash and update the new password
    $passwordHash = g2ml_hashPassword($newPassword);

    // The session this request is signed in with, which stays signed in.
    $keepToken = '';

    // Only a signed-in browser has one.
    if (isset($_SESSION['session_token']))
    {
        // Keep it.
        $keepToken = (string) $_SESSION['session_token'];
    }

    // Save the new password and end the other sessions, together or not at all
    // (#351). A pending forced reset is now done, so the person's paused API
    // keys work again (#344, D-060). Any older reset link is cancelled too.
    $outcome = g2ml_savePasswordAndEndSessions(
        // Whose account.
        $userUID,
        // The password, the pause, any old reset link, and when this happened (#455).
        'UPDATE `tblUsers` SET `passwordHash` = ?, `passwordResetToken` = NULL, `passwordResetExpiry` = NULL, `forcePasswordReset` = 0, `passwordChangedAt` = NOW() WHERE `userUID` = ?',
        // A text and a number.
        'si',
        // Their values.
        [$passwordHash, $userUID],
        // This session stays signed in.
        $keepToken
    );

    // Stop here: report the failure and send no "password changed" e-mail.
    if ($outcome !== 'saved')
    {
        // Record it and tell the person nothing changed.
        return g2ml_passwordNotSaved($outcome, 'change_password', $userUID);
    }

    // Log that the password was changed. This comes straight after the save
    // and before the e-mail, which can be slow: the sign-in lock reads this
    // record to decide which connection to trust (#455).
    logActivity('change_password', 'success', 200, [
        'userUID' => $userUID,
    ]);

    // This device stays signed in, with a new token (#368): a copy of its
    // sign-in cookie, if somebody had made one, stops working with the
    // other sessions. A failure is logged and does not undo the new password.
    if ($keepToken !== '')
    {
        g2ml_signInRotateToken(); // session.php.
    }

    // Send password changed notification
    $ipAddress = g2ml_clientIpOrDefault('Unknown');

    // Tell the account owner by email that the password changed.
    g2ml_sendEmail(
        $user['email'],
        'Your Password Has Been Changed — ' . getSetting('site.name', 'Go2My.Link'),
        'password_changed',
        [
            'firstName' => $user['firstName'],
            'changedAt' => date('j M Y, H:i T'),
            'ipAddress' => $ipAddress,
        ]
    );

    return ['success' => true, 'error' => ''];
}

// ============================================================================
// 🔒 Account Lockout
// ============================================================================

/**
 * Check if a user account is currently locked out.
 *
 * @param  array $user  User row from tblUsers (must include 'lockedUntil')
 * @return array        ['locked' => bool, 'remainingSeconds' => int]
 */
function isAccountLocked(array $user): array
{
    if (empty($user['lockedUntil']))
    {
        return ['locked' => false, 'remainingSeconds' => 0];
    }

    // Read when the lock ends, and the time now.
    $lockedUntil = strtotime($user['lockedUntil']);
    $now         = time();

    // Still locked: say how many seconds are left.
    if ($lockedUntil > $now)
    {
        return [
            'locked'           => true,
            'remainingSeconds' => $lockedUntil - $now,
        ];
    }

    return ['locked' => false, 'remainingSeconds' => 0];
}

// ============================================================================
// 🛡️ Role-Based Access Control
// ============================================================================

/**
 * Check if a user's role meets the minimum required role.
 *
 * Role hierarchy: Anonymous (0) < User (1) < Admin (2) < GlobalAdmin (3)
 *
 * @param  string $userRole      The user's current role
 * @param  string $requiredRole  The minimum required role
 * @return bool                  True if the user's role is sufficient
 */
function hasMinimumRole(string $userRole, string $requiredRole): bool
{
    $roleLevels = G2ML_ROLE_LEVELS; // Copy the constant table so it can be looked up by key.
    if (isset($roleLevels[$userRole])) // The user's role is a known role.
    {
        $userLevel = $roleLevels[$userRole]; // Use its level.
    }
    else // Unknown role.
    {
        $userLevel = 0; // Lowest level.
    }
    if (isset($roleLevels[$requiredRole])) // The required role is a known role.
    {
        $requiredLevel = $roleLevels[$requiredRole]; // Use its level.
    }
    else // Unknown role.
    {
        $requiredLevel = 0; // Lowest level.
    }

    return $userLevel >= $requiredLevel;
}

// ============================================================================
// 🔧 Internal Helpers
// ============================================================================

/**
 * Send a new login alert email if the IP address hasn't been seen before.
 *
 * Checks tblUserSessions for previous logins from this IP. If none found,
 * sends the new_login_alert email template.
 *
 * @param  array $user  User row from tblUsers
 * @return void
 */
function _g2ml_sendNewLoginAlert(array $user): void
{
    if (isset($_SERVER['REMOTE_ADDR'])) // The web server reported the visitor's address.
    {
        $remoteAddress = $_SERVER['REMOTE_ADDR']; // Use it.
    }
    else // Not reported.
    {
        $remoteAddress = '0.0.0.0'; // Fall back to the placeholder address.
    }
    $ipAddress = g2ml_clientIpOrDefault($remoteAddress); // Use the proxy-aware client address; the value given is only a fallback.
    if (isset($_SERVER['HTTP_USER_AGENT'])) // The browser identified itself.
    {
        $userAgent = $_SERVER['HTTP_USER_AGENT']; // Use its description.
    }
    else // No user agent sent.
    {
        $userAgent = ''; // Leave it empty.
    }

    // Check if this IP has been used before for this user (excluding the current session)
    $previousFromIP = dbSelectOne(
        "SELECT sessionUID FROM tblUserSessions
         WHERE userUID = ? AND ipAddress = ? AND sessionUID != (
             SELECT MAX(sessionUID) FROM tblUserSessions WHERE userUID = ?
         )
         LIMIT 1",
        'isi',
        [$user['userUID'], $ipAddress, $user['userUID']]
    );

    // If this IP has been seen before, no alert needed
    if ($previousFromIP !== null && $previousFromIP !== false)
    {
        return;
    }

    // Also skip if this is the user's very first session (just registered)
    $sessionCount = dbSelectOne(
        "SELECT COUNT(*) AS cnt FROM tblUserSessions WHERE userUID = ?",
        'i',
        [$user['userUID']]
    );

    if ($sessionCount !== null && $sessionCount !== false && (int) $sessionCount['cnt'] <= 1)
    {
        return; // First ever session — don't alert
    }

    // Send the alert
    g2ml_sendEmail(
        $user['email'],
        'New Login to Your Account — ' . getSetting('site.name', 'Go2My.Link'),
        'new_login_alert',
        [
            'firstName'  => $user['firstName'],
            'deviceInfo' => parseDeviceInfo($userAgent),
            'ipAddress'  => $ipAddress,
            'loginAt'    => date('j M Y, H:i T'),
        ]
    );
}
