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
 * 🔐 Go2My.Link — Session Management Functions
 * ============================================================================
 *
 * Database-backed session management. PHP sessions carry the user identity,
 * but a parallel token in tblUserSessions provides server-side validation,
 * multi-device tracking, and remote revocation.
 *
 * Every authenticated request validates the PHP session token against the DB.
 * Tokens are stored as SHA-256 hashes in the database; the plaintext token
 * lives only in $_SESSION.
 *
 * Dependencies: db_query.php (dbSelect, dbInsert, dbUpdate, dbDelete),
 *               security.php (g2ml_generateToken, g2ml_getClientIP),
 *               settings.php (getSetting),
 *               activity_logger.php (logActivity)
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.5.0
 * @since      Phase 4
 *
 * 📖 References:
 *     - tblUserSessions schema: web/_sql/schema/020_users.sql
 *     - Session security: https://cheatsheetseries.owasp.org/cheatsheets/Session_Management_Cheat_Sheet.html
 *     - PHP sessions: https://www.php.net/manual/en/book.session.php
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
$g2mlGuardScriptPath = (string) ($_SERVER['SCRIPT_FILENAME'] ?? '');
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__))
{
    header('Location: https://go2my.link');
    exit;
}
unset($g2mlGuardScriptPath);

// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php';

// Makes values fit their database columns, so a row is never refused (#331)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'text_fit.php';

// ============================================================================
// 🍪 Session Cookie Domain
// ============================================================================

/**
 * Work out which Domain attribute (if any) the session cookie should carry.
 *
 * WHAT WAS WRONG BEFORE (#217): page_init.php Step 7 used to set the
 * session cookie's Domain to '.go2my.link' for every component whenever the
 * environment was production — including g2my.link (Component B) and
 * lnks.page (Component C). A browser will only accept a cookie whose Domain
 * attribute is the page's own host or a parent of it (the cookie has to be
 * scoped to a "registrable domain" the current page is actually under —
 * see the MDN reference below). go2my.link is NOT a parent of g2my.link or
 * lnks.page — they are separate registrable domains, not subdomains of
 * go2my.link — so browsers visiting those two sites silently rejected the
 * cookie. With no cookie, no session was ever kept there, so anything that
 * reads $_SESSION (the age-gate's CSRF token check among them) always found
 * nothing and sent the visitor straight back to the interstitial: an
 * infinite confirmation loop that only ever showed up in production,
 * because alpha/beta/rc/local never set a Domain attribute at all.
 *
 * THE FIX: only widen the cookie to '.go2my.link' when the component being
 * served actually lives under go2my.link (the main site or admin.go2my.link
 * — the one case that still needs the login cookie shared across those two
 * subdomains). Every other component gets a host-only cookie (empty Domain),
 * which every browser accepts for the page's own host. This is a pure
 * function precisely so it can be unit-tested without a running session or a
 * database — see tests/unit/session_cookie_domain_test.php.
 *
 * WHAT THIS FUNCTION DOES NOT DO: it does not decide whether the cookie
 * itself is issued, nor its Secure/HttpOnly/SameSite/lifetime attributes —
 * page_init.php Step 7 still sets those. It also does not validate that
 * $componentDomain is one of the four real component domains; an unrecognised
 * value simply falls through to the safe (host-only) empty string.
 *
 * @param  string $environment      G2ML_ENVIRONMENT ('alpha'/'beta'/'rc'/'local'/'production').
 * @param  string $componentDomain  G2ML_COMPONENT_DOMAIN for the running component
 *                                  (e.g. 'go2my.link', 'admin.go2my.link', 'g2my.link',
 *                                  'lnks.page').
 * @return string                   '.go2my.link' when it is safe to share the cookie
 *                                  across go2my.link and its subdomains; '' (host-only)
 *                                  otherwise.
 *
 * 📖 Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Set-Cookie#domaindomain-value
 */
function g2ml_sessionCookieDomain(string $environment, string $componentDomain): string
{
    // Only production widens the cookie at all. Alpha/beta/rc/local have always
    // been host-only, and stay that way.
    if ($environment !== 'production')
    {
        return '';
    }

    // Normalise before comparing — the constant is only ever set to a
    // lowercase literal today, but a stray mixed-case value or surrounding
    // whitespace must not accidentally take the wider-cookie branch.
    $normalisedDomain = strtolower(trim($componentDomain));

    if ($normalisedDomain === 'go2my.link' || str_ends_with($normalisedDomain, '.go2my.link'))
    {
        // Covers go2my.link itself and every subdomain of it, including
        // admin.go2my.link — the one pair that still needs the login
        // cookie shared between them.
        return '.go2my.link';
    }

    // g2my.link and lnks.page (and anything else) are NOT under go2my.link,
    // so a '.go2my.link' cookie would be refused by the browser. Host-only.
    return '';
}

// ============================================================================
// 🗄️ Where session data is kept, and how long it lasts when idle (D-093)
// ============================================================================
// PHP keeps each visitor's session data (the sign-in, the form tokens) in a
// file, and deletes files that have not been used for session.gc_maxlifetime
// seconds. PHP's own default is 1,440 seconds: 24 minutes. Nothing in this
// code set it before #337, so on a host using that default a person could be
// signed out, and lose every form token, after 24 idle minutes, although
// today's sign-in lasts 24 hours.
//
// On shared hosting the default folder (often /tmp) is also used by other
// sites, and any one of them can delete files there with its own, shorter
// time. Some systems also delete old session files with a timed job that
// reads only the server's php.ini and ignores what the code sets.
//
// So the main site and the dashboard keep their sessions in the copy's own
// folder, <copy>/_sessions/ (outside every web folder), and set the idle time
// and PHP's own clean-up themselves. Nothing else cleans that folder, so PHP's
// own clean-up is switched on there (about one request in a hundred).
//
// g2my.link and lnks.page do NOT (g2ml_sessionStorageWanted()). Only the
// test-site hand-over signs anybody in there (#357), and they are where almost all visits land, so keeping a file for
// 25 hours for every visitor would fill the disk. Their sessions keep the
// host's own short lifetime and clean-up. What they hold is short-lived:
// the LinksPage age step's one-button form (if its token is lost the visitor
// simply presses the button again, nothing typed), a display choice made
// without the optional cookie, and the redirect checker's 5-minute cache.
// Not starting a session there at all was looked at and left: those three
// uses would each need changing, and the age step would then fail closed.
//
// If the folder cannot be made or written, or the host does not allow the
// code to change these settings, the host's own settings are used, every
// setting already changed is put back, the reason is written to the server's
// log at most once an hour (g2ml_sessionStorageLogOnce()), and the owner must
// set them by hand (docs/DEPLOYMENT.md, "Session storage").
// ============================================================================

if (!defined('G2ML_SESSION_IDLE_MARGIN_SECONDS'))
{
    // Session data outlives the form tokens by one hour, so a token always
    // runs out (with a clear message) before the data holding it is deleted.
    define('G2ML_SESSION_IDLE_MARGIN_SECONDS', 3600);
}

if (!defined('G2ML_SESSION_SETUP_LOG_SECONDS'))
{
    // A set-up problem is written to the log at most once in this time: an hour.
    define('G2ML_SESSION_SETUP_LOG_SECONDS', 3600);
}

/**
 * How long idle session data is kept, in seconds: the form token lifetime
 * (24 hours by default, see g2ml_formTokenLifetime()) plus one hour.
 *
 * @return int  Seconds
 */
function g2ml_sessionIdleSeconds(): int
{
    // The token lifetime, when security.php is loaded.
    $tokenSeconds = 86400;

    // security.php is loaded before this on every real request.
    if (function_exists('g2ml_formTokenLifetime'))
    {
        $tokenSeconds = g2ml_formTokenLifetime();
    }

    // Plus the margin.
    return $tokenSeconds + G2ML_SESSION_IDLE_MARGIN_SECONDS;
}

/**
 * Whether a component keeps its sessions in the copy's own folder for the
 * long idle time. Only the main site ("A") and the dashboard ("Admin"), which
 * share the sign-in cookie and hold the forms people type into. g2my.link
 * ("B"), lnks.page ("C") and anything unknown keep the host's settings (see
 * the section comment above for why).
 *
 * @param  string $component  G2ML_COMPONENT
 * @return bool
 */
function g2ml_sessionStorageWanted(string $component): bool
{
    // The two components with sign-ins and typed forms.
    return in_array($component, ['A', 'Admin'], true);
}

/**
 * Write a session set-up problem to the server's log, at most once an hour
 * for each folder, so a lasting fault does not write a line on every
 * request.
 *
 * The time of the last line is kept as the modification time of a small
 * marker file in the system's temporary folder. If that file cannot be
 * written either, a line is written on about one request in a thousand.
 *
 * @param  string   $folder   The session folder the problem is about
 * @param  string   $message  The line to write (no personal data)
 * @param  int|null $now      The time (Unix seconds); null means now. Tests pass one.
 * @return bool               True if the line was written
 */
function g2ml_sessionStorageLogOnce(string $folder, string $message, ?int $now = null): bool
{
    // The current time, unless a test gave one.
    if ($now === null)
    {
        $now = time();
    }

    // One marker for each folder, named by a hash so no path is shown.
    $marker = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml_session_setup_' . substr(hash('sha256', $folder), 0, 16) . '.flag';

    // Written within the last hour: stay quiet.
    // 📖 Reference: https://www.php.net/manual/en/function.filemtime.php
    $written = 0;

    // Another account on a shared server could plant a link here: ignore it.
    // 📖 Reference: https://www.php.net/manual/en/function.is-link.php
    if (is_file($marker) && !is_link($marker))
    {
        $written = (int) @filemtime($marker);
    }

    // A time in the future is not ours, so it does not silence the log.
    if ($written > $now - G2ML_SESSION_SETUP_LOG_SECONDS && $written <= $now)
    {
        return false;
    }

    // Record this time; if that fails, log only now and then.
    // 📖 Reference: https://www.php.net/manual/en/function.touch.php
    if ((is_link($marker) || !@touch($marker, $now)) && mt_rand(1, 1000) !== 1)
    {
        return false;
    }

    // The line itself.
    g2ml_serverLog($message);

    // Written.
    return true;
}

/**
 * Point PHP's session storage at this copy's own folder and set its idle
 * time. Call it before session_start().
 *
 * @param  string $folder       The folder for session files (made if missing)
 * @param  int    $idleSeconds  How long idle data is kept
 * @return bool                 True if every setting took effect
 *
 * 📖 Reference: https://www.php.net/manual/en/session.configuration.php
 */
function g2ml_sessionStorageSetUp(string $folder, int $idleSeconds): bool
{
    // The host may not allow the code to change settings at all.
    if (!function_exists('ini_set') || !function_exists('ini_restore'))
    {
        // Recorded so the owner knows to set them by hand.
        g2ml_sessionStorageLogOnce($folder, '[Go2My.Link] WARNING: session storage left at the host default: ini_set() or ini_restore() is not available (D-093).');

        // Not set.
        return false;
    }

    // Make the folder, readable only by this account, if it is missing.
    if (!is_dir($folder))
    {
        // A second request making it at the same moment is not an error.
        // 📖 Reference: https://www.php.net/manual/en/function.mkdir.php
        if (!@mkdir($folder, 0700, true) && !is_dir($folder))
        {
            // Recorded without any personal data.
            g2ml_sessionStorageLogOnce($folder, '[Go2My.Link] WARNING: session storage left at the host default: the folder _sessions could not be made (D-093).');

            // Not set.
            return false;
        }
    }

    // A folder PHP cannot write to would lose every session.
    if (!is_writable($folder))
    {
        // Recorded without any personal data.
        g2ml_sessionStorageLogOnce($folder, '[Go2My.Link] WARNING: session storage left at the host default: the folder _sessions cannot be written (D-093).');

        // Not set.
        return false;
    }

    // The clean-up settings come first. The folder is changed last, and only
    // when all of them worked, so session files are never moved to a folder
    // that nothing cleans, or cleaned there with the wrong time.
    $settings = [
        'session.gc_maxlifetime' => (string) $idleSeconds,
        'session.gc_probability' => '1',
        'session.gc_divisor'     => '100',
        'session.save_path'      => $folder,
    ];

    // The settings changed so far, to put back if a later one is refused.
    $changed = [];

    // Each one in turn.
    foreach ($settings as $name => $value)
    {
        // ini_set() gives false when the host refuses the change.
        if (ini_set($name, $value) === false)
        {
            // Every setting already changed goes back to the host's value,
            // so nothing is left half changed.
            // 📖 Reference: https://www.php.net/manual/en/function.ini-restore.php
            foreach ($changed as $changedName)
            {
                ini_restore($changedName);
            }

            // Recorded so the owner knows which one to set by hand.
            g2ml_sessionStorageLogOnce($folder, '[Go2My.Link] WARNING: the host refused the setting ' . $name . '; session storage left at the host default (D-093).');

            // The rest are not tried.
            return false;
        }

        // Remembered in case a later one is refused.
        $changed[] = $name;
    }

    // Every setting took effect.
    return true;
}

// ============================================================================
// 🆕 Create User Session
// ============================================================================

/**
 * Create a new database-backed session for an authenticated user.
 *
 * Generates a cryptographic token, stores its SHA-256 hash in tblUserSessions
 * alongside device metadata, and stores the plaintext token in $_SESSION.
 *
 * @param  int          $userUID  The authenticated user's UID
 * @return string|false           The plaintext session token, or false on failure
 *
 * 📖 Reference: https://www.php.net/manual/en/function.hash.php
 */
function createUserSession(int $userUID): string|false
{
    // Generate a cryptographically secure token (64 hex chars)
    // 📖 Reference: security.php → g2ml_generateToken()
    $plainToken = g2ml_generateToken(32);

    // Store the hash in the database (leak-safe)
    // 📖 Reference: https://www.php.net/manual/en/function.hash.php
    $tokenHash = hash('sha256', $plainToken);

    // Gather request metadata
    $ipAddress = g2ml_clientIpOrDefault($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $deviceInfo = parseDeviceInfo($userAgent);

    // Get session lifetime from settings (default 24 hours)
    if (function_exists('getSetting')) {
        $lifetime = (int) getSetting('security.session_lifetime', 86400);
    } else {
        $lifetime = 86400;
    }

    // Calculate expiry timestamp
    // 📖 Reference: https://www.php.net/manual/en/function.date.php
    $expiresAt = date('Y-m-d H:i:s', time() + $lifetime);

    // Make the request values valid UTF-8 and cut them to their column sizes,
    // on a character boundary (#331). Otherwise the database refuses the row
    // and the sign-in fails.
    $ipAddress  = g2ml_fitCharacters($ipAddress, 45);
    $userAgent  = g2ml_fitCharacters($userAgent, 500);
    $deviceInfo = g2ml_fitCharacters($deviceInfo, 255);

    // Insert the session into tblUserSessions
    $sessionUID = dbInsert(
        "INSERT INTO tblUserSessions (userUID, sessionToken, ipAddress, userAgent, deviceInfo, expiresAt, isActive)
         VALUES (?, ?, ?, ?, ?, ?, 1)",
        'isssss',
        [$userUID, $tokenHash, $ipAddress, $userAgent, $deviceInfo, $expiresAt]
    );

    if ($sessionUID === false)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: createUserSession — failed to insert session for userUID: ' . $userUID);
        return false;
    }

    // Store the plaintext token in the PHP session
    $_SESSION['session_token'] = $plainToken;

    return $plainToken;
}

// ============================================================================
// ✅ Validate User Session
// ============================================================================

/**
 * Validate the current PHP session token against the database.
 *
 * Hashes the plaintext token from $_SESSION, looks it up in tblUserSessions,
 * and checks that it's active and not expired, and that the account's e-mail
 * address is confirmed (#350, D-063).
 *
 * @return bool  True if the session is valid, false otherwise
 */
function validateUserSession(): bool
{
    // Check that a session token exists in the PHP session
    if (!isset($_SESSION['session_token']) || $_SESSION['session_token'] === '')
    {
        return false;
    }

    // Hash the token for DB lookup
    $tokenHash = hash('sha256', $_SESSION['session_token']);

    // Look up the session in the database. The join ends any session of an
    // account whose address is not confirmed, including one that was signed in
    // before confirming became required (#350, D-063).
    $session = dbSelectOne(
        'SELECT `s`.`sessionUID`, `s`.`userUID`, `s`.`expiresAt`, `s`.`isActive`
         FROM `tblUserSessions` AS `s`
         INNER JOIN `tblUsers` AS `u` ON `u`.`userUID` = `s`.`userUID`
         WHERE `s`.`sessionToken` = ?
           AND `s`.`isActive` = 1
           AND `s`.`expiresAt` > NOW()
           AND `u`.`emailVerified` = 1
         LIMIT 1',
        's',
        [$tokenHash]
    );

    if ($session === null || $session === false)
    {
        // Session not found, expired, deactivated or unconfirmed — clear PHP session
        unset($_SESSION['session_token']);
        unset($_SESSION['user_uid']);
        return false;
    }

    // 🔐 Defence-in-depth: re-bind the in-memory user identity from the
    // authoritative session row. This ensures $_SESSION['user_uid'] always
    // derives from the validated DB record rather than from whatever value
    // happened to be in the PHP session, mitigating session confusion or
    // fixation where the token and the stored identity could diverge.
    // 📖 Reference: createUserSession() / loginUser() use 'user_uid' (int).
    $_SESSION['user_uid'] = (int) $session['userUID'];

    return true;
}

// ============================================================================
// 🔄 Refresh User Session
// ============================================================================

/**
 * Update the last activity timestamp for the current session.
 *
 * Called on each authenticated request to keep the session alive and
 * track when the user was last active.
 *
 * @return bool  True if the session was refreshed successfully
 */
function refreshUserSession(): bool
{
    if (!isset($_SESSION['session_token']) || $_SESSION['session_token'] === '')
    {
        return false;
    }

    $tokenHash = hash('sha256', $_SESSION['session_token']);

    $result = dbUpdate(
        "UPDATE tblUserSessions
         SET lastActivityAt = NOW()
         WHERE sessionToken = ?
           AND isActive = 1",
        's',
        [$tokenHash]
    );

    return ($result !== false && $result > 0);
}

// ============================================================================
// 🗑️ Destroy User Session
// ============================================================================

/**
 * Destroy the current session (both PHP and database).
 *
 * Marks the DB session as inactive, clears all PHP session data,
 * deletes the session cookie, and destroys the PHP session.
 *
 * @return void
 *
 * 📖 Reference: https://www.php.net/manual/en/function.session-destroy.php
 */
function destroyUserSession(): void
{
    // Deactivate the DB session
    if (isset($_SESSION['session_token']) && $_SESSION['session_token'] !== '')
    {
        $tokenHash = hash('sha256', $_SESSION['session_token']);

        dbUpdate(
            "UPDATE tblUserSessions
             SET isActive = 0
             WHERE sessionToken = ?",
            's',
            [$tokenHash]
        );
    }

    // Clear all session data
    // 📖 Reference: https://www.php.net/manual/en/function.session-unset.php
    $_SESSION = [];

    // Delete the session cookie
    // 📖 Reference: https://www.php.net/manual/en/function.setcookie.php
    if (ini_get('session.use_cookies'))
    {
        $params = session_get_cookie_params();

        // session_get_cookie_params()'s return shape always includes
        // 'samesite' (never absent/null), so no fallback is needed.
        setcookie(
            session_name(),
            '',
            [
                'expires'  => time() - 42000,
                'path'     => $params['path'],
                'domain'   => $params['domain'],
                'secure'   => $params['secure'],
                'httponly'  => $params['httponly'],
                'samesite' => $params['samesite'],
            ]
        );
    }

    // Destroy the PHP session
    // 📖 Reference: https://www.php.net/manual/en/function.session-destroy.php
    if (session_status() === PHP_SESSION_ACTIVE)
    {
        session_destroy();
    }
}

// ============================================================================
// 📋 List User Sessions
// ============================================================================

/**
 * List all active sessions for a user.
 *
 * Returns session metadata (device, IP, last activity) with a 'isCurrent' flag
 * indicating which session belongs to the current request.
 *
 * @param  int   $userUID  The user's UID
 * @return array           Array of session records, each with 'isCurrent' flag
 */
function listUserSessions(int $userUID): array
{
    $sessions = dbSelect(
        "SELECT sessionUID, sessionToken, ipAddress, userAgent, deviceInfo,
                lastActivityAt, expiresAt, createdAt
         FROM tblUserSessions
         WHERE userUID = ?
           AND isActive = 1
           AND expiresAt > NOW()
         ORDER BY lastActivityAt DESC",
        'i',
        [$userUID]
    );

    if ($sessions === false)
    {
        return [];
    }

    // Determine which session is the current one
    $currentTokenHash = '';

    if (isset($_SESSION['session_token']) && $_SESSION['session_token'] !== '')
    {
        $currentTokenHash = hash('sha256', $_SESSION['session_token']);
    }

    // Mask IPs and add 'isCurrent' flag
    foreach ($sessions as &$session)
    {
        // 📖 Check if this is the current session by comparing token hashes
        $session['isCurrent'] = ($session['sessionToken'] === $currentTokenHash);

        // Mask IP for privacy (show first 2 octets only for IPv4)
        // The column may be empty (NULL); that must not stop the page (#292).
        $session['ipMasked'] = _g2ml_maskIP((string) ($session['ipAddress'] ?? ''));

        // Remove the raw token hash from the response (security)
        unset($session['sessionToken']);
    }
    unset($session); // Break reference

    return $sessions;
}

// ============================================================================
// ❌ Revoke a Single Session
// ============================================================================

/**
 * Revoke (deactivate) a specific session by its UID.
 *
 * Includes an ownership check — the session must belong to the specified user.
 *
 * @param  int  $sessionUID  The session UID to revoke
 * @param  int  $userUID     The user's UID (ownership check)
 * @return bool              True if the session was revoked
 */
function revokeSession(int $sessionUID, int $userUID): bool
{
    $result = dbUpdate(
        "UPDATE tblUserSessions
         SET isActive = 0
         WHERE sessionUID = ?
           AND userUID = ?
           AND isActive = 1",
        'ii',
        [$sessionUID, $userUID]
    );

    return ($result !== false && $result > 0);
}

// ============================================================================
// ❌ Revoke All Other Sessions
// ============================================================================

/**
 * Revoke all active sessions for a user except the current one.
 *
 * Used after password change to force re-authentication on all other devices.
 *
 * @param  int    $userUID       The user's UID
 * @param  string $currentToken  The current session's plaintext token (to keep active)
 * @return int|false             Number of sessions revoked, or false when the database
 *                               refused, which is not the same as "none to revoke" (#351)
 */
function revokeAllOtherSessions(int $userUID, string $currentToken): int|false
{
    $currentHash = hash('sha256', $currentToken);

    $result = dbUpdate(
        "UPDATE tblUserSessions
         SET isActive = 0
         WHERE userUID = ?
           AND sessionToken != ?
           AND isActive = 1",
        'is',
        [$userUID, $currentHash]
    );

    // The count, or false: the caller must be able to tell them apart.
    return $result;
}

// ============================================================================
// 🧹 Clean Expired Sessions
// ============================================================================

/**
 * Delete expired and old inactive sessions from the database.
 *
 * Removes:
 *   - Expired sessions (expiresAt < NOW())
 *   - Inactive sessions older than 30 days
 *
 * Called probabilistically (1% of requests) from page_init.php to avoid
 * running on every single request.
 *
 * @return int  Number of sessions cleaned
 */
function cleanExpiredSessions(): int
{
    $result = dbDelete(
        "DELETE FROM tblUserSessions
         WHERE expiresAt < NOW()
            OR (isActive = 0 AND lastActivityAt < DATE_SUB(NOW(), INTERVAL 30 DAY))",
        '',
        []
    );

    if (($result !== false)) {
        return $result;
    } else {
        return 0;
    }
}

// ============================================================================
// 🔍 Parse Device Info
// ============================================================================

/**
 * Extract a human-readable device description from a User-Agent string.
 *
 * Returns a short summary like "Chrome on Windows" or "Safari on macOS".
 * Used for session listing and new login alerts.
 *
 * @param  string $userAgent  The raw User-Agent header
 * @return string             Parsed device description
 */
function parseDeviceInfo(string $userAgent): string
{
    if ($userAgent === '')
    {
        return 'Unknown device';
    }

    // Detect browser
    // 📖 Reference: https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/User-Agent
    $browser = 'Unknown browser';

    if (preg_match('/Edg(?:e|A|iOS)?\//', $userAgent))
    {
        $browser = 'Edge';
    }
    elseif (preg_match('/OPR\//', $userAgent))
    {
        $browser = 'Opera';
    }
    elseif (preg_match('/SamsungBrowser\//', $userAgent))
    {
        $browser = 'Samsung Internet';
    }
    elseif (preg_match('/Vivaldi\//', $userAgent))
    {
        $browser = 'Vivaldi';
    }
    elseif (preg_match('/Firefox\//', $userAgent))
    {
        $browser = 'Firefox';
    }
    elseif (preg_match('/Chrome\//', $userAgent))
    {
        $browser = 'Chrome';
    }
    elseif (preg_match('/Safari\//', $userAgent) && preg_match('/Version\//', $userAgent))
    {
        $browser = 'Safari';
    }
    elseif (preg_match('/MSIE|Trident/', $userAgent))
    {
        $browser = 'Internet Explorer';
    }

    // Detect OS
    $os = 'Unknown OS';

    if (preg_match('/Windows/', $userAgent))
    {
        $os = 'Windows';
    }
    elseif (preg_match('/iPhone|iPad|iPod/', $userAgent))
    {
        $os = 'iOS';
    }
    elseif (preg_match('/Mac OS X/', $userAgent))
    {
        $os = 'macOS';
    }
    elseif (preg_match('/Android/', $userAgent))
    {
        $os = 'Android';
    }
    elseif (preg_match('/CrOS/', $userAgent))
    {
        $os = 'Chrome OS';
    }
    elseif (preg_match('/Linux/', $userAgent))
    {
        $os = 'Linux';
    }

    return $browser . ' on ' . $os;
}

// ============================================================================
// 🔧 Internal Helpers
// ============================================================================

/**
 * Mask an IP address for privacy display.
 *
 * IPv4: shows first two octets (e.g., "192.168.*.*")
 * IPv6: shows first two groups (e.g., "2001:db8:*")
 *
 * @param  string $ip  The full IP address
 * @return string      The masked IP address
 */
function _g2ml_maskIP(string $ip): string
{
    // Check for IPv6
    if (strpos($ip, ':') !== false)
    {
        $parts = explode(':', $ip);

        if (count($parts) >= 2)
        {
            return $parts[0] . ':' . $parts[1] . ':*';
        }

        return $ip;
    }

    // IPv4 masking
    $parts = explode('.', $ip);

    if (count($parts) === 4)
    {
        return $parts[0] . '.' . $parts[1] . '.*.*';
    }

    return $ip;
}

// ============================================================================
// 📨 One-time messages for the next page (#281)
// ============================================================================
// A message carried in the address (for example /?error=...) can be written
// by anyone, so a link to our own homepage could show any text and any link
// someone chose. Messages that a redirect hands to the next page are kept in
// the visitor's session instead, and read once.
// ============================================================================

/**
 * Where to send the browser after a dashboard change that worked, or '' for no
 * redirect (#293). Without this, reloading the page sent the form again.
 *
 * A page says its change worked by putting what it needs to show into
 * $GLOBALS['_g2ml_after_save']. The router then calls this, which keeps that
 * for the next request and gives back the page's own address to redirect to.
 *
 * @param  string $method   The request method
 * @param  string $address  The request's own path and query (REQUEST_URI)
 * @return string           $address, or '' when there is nothing to redirect for
 */
function g2ml_afterSaveRedirectAddress(string $method, string $address): string
{
    $state = $GLOBALS['_g2ml_after_save'] ?? null;

    // Only a path on this site: one slash, no second slash or backslash.
    if ($method !== 'POST' || !is_array($state) || $state === array()
        || preg_match('~^/(?![/\\\\])[^\x00-\x20\x7F\\\\]*$~D', $address) !== 1)
    {
        return '';
    }

    $encoded = json_encode($state, JSON_INVALID_UTF8_SUBSTITUTE);

    if ($encoded === false)
    {
        return '';
    }

    g2ml_flashSet('after_save:' . $address, $encoded);

    return $address;
}

/**
 * What the page at $address is to show after such a redirect. Read once; empty
 * for any other request.
 *
 * @param  string $method   The request method
 * @param  string $address  The request's own path and query (REQUEST_URI)
 * @return array
 */
function g2ml_afterSaveTake(string $method, string $address): array
{
    if ($method !== 'GET')
    {
        return array();
    }

    $state = json_decode(g2ml_flashTake('after_save:' . $address), true);

    if (!is_array($state))
    {
        return array();
    }

    return $state;
}

/**
 * Keep a message for the next page this visitor opens.
 *
 * @param  string $key    Which message (for example 'shorten_error')
 * @param  string $value  The message text or address
 * @return void
 */
function g2ml_flashSet(string $key, string $value): void
{
    if (!isset($_SESSION['_g2ml_flash']) || !is_array($_SESSION['_g2ml_flash']))
    {
        $_SESSION['_g2ml_flash'] = array();
    }

    $_SESSION['_g2ml_flash'][$key] = $value;
}

/**
 * Read a kept message once and forget it. Returns '' when there is none.
 *
 * @param  string $key  Which message
 * @return string       The message, or ''
 */
function g2ml_flashTake(string $key): string
{
    if (!isset($_SESSION['_g2ml_flash'][$key]) || !is_string($_SESSION['_g2ml_flash'][$key]))
    {
        return '';
    }

    $value = $_SESSION['_g2ml_flash'][$key];
    unset($_SESSION['_g2ml_flash'][$key]);

    return $value;
}
