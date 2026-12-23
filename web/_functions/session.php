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
 * lives in $_SESSION and, for a sign-in made with "Keep me signed in" ticked,
 * in the HttpOnly sign-in cookie too (#368; section "Keep me signed in").
 *
 * Dependencies: environment.php (cookie names and rules),
 *               db_query.php (dbSelect, dbInsert, dbUpdate, dbDelete),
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

// Makes values fit their database columns, so a row is never refused (#331)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'text_fit.php';

// The cookie names and the rules for which copy is running (#368)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'environment.php';

// The role that counts now, not just the stored one (#382)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'effective_role.php';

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
// The main site (go2my.link) starts a session only when something needs one
// (#369, D-159, D-161), see "Start a session only when something needs one"
// further down. A page with no form, no sign-in and no held choice leaves no
// file and sends no cookie. The home page still starts one, because its link
// form keeps its form token (D-161). The dashboard, g2my.link and lnks.page
// still start one on every request, as before.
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
// 🕓 Start a session only when something needs one (#369, D-159)
// ============================================================================
// Until now the main site (go2my.link) started a session, and so made a file
// on the server and sent a cookie, on every single page, even for a robot that
// only read the About page. Nothing on those pages needed it. Now the start is
// put off, and happens at the first moment something has to be remembered: a
// form's security token, a one-time message, a sign-in, a chosen language or
// display setting. The settings of the cookie and the storage are decided at
// the usual place (page_init.php, step 7) exactly as before; only the start
// moves.
//
// The dashboard, g2my.link and lnks.page are not changed: they start a session
// at once, as before. The programming interface starts none, as before.
// ============================================================================

/**
 * Whether PHP could have a stored session for this session number.
 *
 * False only when PHP keeps sessions as files, the folder can be seen, and the
 * file is not there. Whenever that cannot be told (another way of storing
 * sessions, or a folder this script may not look at), the answer is true and
 * the session is opened as before. Opening a number that has no file would
 * leave a new, empty file behind, so the answer matters.
 *
 * This is the function that api_docs_display.php first held (#354), moved here
 * so the main site's start-up can use it too.
 *
 * @param  string $handler   PHP's session.save_handler setting.
 * @param  string $savePath  PHP's session.save_path: "folder", "depth;folder",
 *                           "depth;mode;folder", or empty for the system's
 *                           temporary folder.
 * @param  string $id        A session ID of letters, digits, commas and dashes.
 * @return bool
 *
 * 📖 Reference: https://www.php.net/manual/en/session.configuration.php#ini.session.save-path
 */
function g2ml_sessionFileMayExist(string $handler, string $savePath, string $id): bool
{
    // Not stored as files: it cannot be told, so assume it may exist.
    if ($handler !== 'files')
    {
        return true; // Cannot be told.
    }

    // Depth and mode come before the folder; the folder is last.
    $parts  = explode(';', $savePath);
    $folder = $parts[count($parts) - 1];

    // Files directly in the folder, unless a depth was given.
    $depth = 0;

    // A depth was given.
    if (count($parts) > 1)
    {
        $depth = (int) $parts[0]; // How many sub-folders deep.
    }

    // Not set: PHP then uses the temporary folder.
    if ($folder === '')
    {
        $folder = sys_get_temp_dir(); // The temporary folder.
    }

    // "@": a folder outside the allowed paths gives a warning as well as false.
    if (!@is_dir($folder))
    {
        return true; // The folder cannot be seen, so it cannot be told.
    }

    // Too short to name its sub-folders: PHP could not have stored it.
    if (strlen($id) < $depth)
    {
        return false; // Not stored.
    }

    // One sub-folder for each of the first characters.
    for ($level = 0; $level < $depth; $level++)
    {
        $folder .= DIRECTORY_SEPARATOR . $id[$level]; // Go down one.
    }

    // PHP's name for the file.
    return @is_file($folder . DIRECTORY_SEPARATOR . 'sess_' . $id);
}

/**
 * Decide, for one request, when its session is started: at once, later (only
 * if something needs it), or never. Pure, so it is tested without a server.
 *
 * "now" when ANY of these is true:
 *   - the site is not the main site (the dashboard, g2my.link and lnks.page
 *     are unchanged);
 *   - the page is a dashboard page run from a main-site file;
 *   - the browser sent a session cookie that is well formed and whose file may
 *     exist (the visitor already has a session);
 *   - the browser sent the "keep me signed in" cookie (the sign-in is rebuilt
 *     at once, and that needs a session).
 * "never" for the programming interface. Otherwise "later".
 *
 * @param  array<string, mixed> $facts  Keys: apiOnly (bool), component (string),
 *                                      adminArea (bool), sessionCookieUsable
 *                                      (bool), signInCookie (bool). A missing
 *                                      key counts as false, or an empty string.
 * @return string                       'now', 'later' or 'never'.
 */
function g2ml_sessionStartDecision(array $facts): string
{
    // The programming interface starts no session.
    if (isset($facts['apiOnly']) && $facts['apiOnly'] === true)
    {
        return 'never';
    }

    // Which site this is; empty when not given.
    $component = '';

    // It was given as text.
    if (isset($facts['component']) && is_string($facts['component']))
    {
        $component = $facts['component']; // Used as given.
    }

    // Every site except the main site keeps its old behaviour.
    if ($component !== 'A')
    {
        return 'now';
    }

    // A dashboard page run from a main-site file.
    if (isset($facts['adminArea']) && $facts['adminArea'] === true)
    {
        return 'now';
    }

    // The visitor already has a session.
    if (isset($facts['sessionCookieUsable']) && $facts['sessionCookieUsable'] === true)
    {
        return 'now';
    }

    // The sign-in cookie must be able to sign the person in again at once.
    if (isset($facts['signInCookie']) && $facts['signInCookie'] === true)
    {
        return 'now';
    }

    // Nothing needs one yet.
    return 'later';
}

/**
 * Whether this request's session start has been put off. Set once, by
 * page_init.php, when the decision was "later". Kept in one place so nothing
 * else needs a global variable.
 *
 * @param  bool|null $set  True or false to set it; null only reads it.
 * @return bool            The state after the call.
 */
function g2ml_sessionDeferred(?bool $set = null): bool
{
    // Lives for the whole request.
    static $deferred = false;

    // A new value was given.
    if ($set !== null)
    {
        $deferred = $set; // Kept.
    }

    return $deferred;
}

/**
 * The cache headers PHP's session_start() would send for a given "cache
 * limiter" setting, so a request whose session start is put off (#369) is
 * answered with the same headers as before, whatever the host has set. Pure, so
 * it is tested without a server. The default setting is "nocache".
 *
 * @param  string   $limiter        The limiter: nocache, private, private_no_expire, public, or '' for none.
 * @param  int      $expireMinutes  PHP's session.cache_expire (minutes).
 * @param  int      $now            The time now (Unix seconds).
 * @param  int|null $modified       When the running script was last changed (Unix seconds), or null.
 * @return array<string, string>    Header name => value.
 *
 * 📖 Reference: https://www.php.net/manual/en/function.session-cache-limiter.php
 */
function g2ml_sessionCacheHeaders(string $limiter, int $expireMinutes, int $now, ?int $modified): array
{
    // The headers to send, filled in below.
    $headers = [];

    // The age in seconds, from the expiry in minutes.
    $seconds = $expireMinutes * 60;

    // The date that means "already out of date".
    $past = 'Thu, 19 Nov 1981 08:52:00 GMT';

    // When the page last changed, if known.
    $lastModified = '';

    if ($modified !== null)
    {
        $lastModified = gmdate('D, d M Y H:i:s', $modified) . ' GMT'; // In the form HTTP uses.
    }

    switch ($limiter)
    {
        case 'public':
            $headers['Expires']       = gmdate('D, d M Y H:i:s', $now + $seconds) . ' GMT'; // When it runs out.
            $headers['Cache-Control'] = 'public, max-age=' . $seconds; // Anyone may keep it.
            break;

        case 'private':
            $headers['Expires']       = $past; // Out of date at once.
            $headers['Cache-Control'] = 'private, max-age=' . $seconds; // Only the visitor's own browser.
            break;

        case 'private_no_expire':
            $headers['Cache-Control'] = 'private, max-age=' . $seconds; // Only the visitor's own browser.
            break;

        case 'nocache':
            $headers['Expires']       = $past; // Out of date at once.
            $headers['Cache-Control'] = 'no-store, no-cache, must-revalidate'; // Not kept.
            $headers['Pragma']        = 'no-cache'; // The same, for old caches.
            break;

        default:
            // No limiter: no headers.
            return $headers;
    }

    // The three limiters that allow keeping also say when the page changed.
    if ($limiter !== 'nocache' && $lastModified !== '')
    {
        $headers['Last-Modified'] = $lastModified; // As PHP does.
    }

    return $headers;
}

/**
 * Whether this request has no session and is waiting for something to need
 * one. Code that would only REMOVE something from the session uses this to
 * do nothing, so a visitor with no session never gets one just to have an
 * empty list tidied.
 *
 * @return bool
 */
function g2ml_sessionWaiting(): bool
{
    // Put off, and not started since.
    return g2ml_sessionDeferred() && session_status() !== PHP_SESSION_ACTIVE;
}

/**
 * Keep the session's number fresh: a number older than 30 minutes is replaced
 * (against fixation), and a new session is stamped with its start time. Shared
 * by the normal start and the late start, so the two cannot drift apart.
 *
 * @return void
 *
 * 📖 Reference: https://www.php.net/manual/en/function.session-regenerate-id.php
 */
function g2ml_sessionRegenerateIfOld(): void
{
    // A new session: stamp it.
    if (!isset($_SESSION['_g2ml_session_created']))
    {
        $_SESSION['_g2ml_session_created'] = time(); // Started now.
    }
    elseif (time() - (int) $_SESSION['_g2ml_session_created'] > 1800) // Older than 30 minutes.
    {
        session_regenerate_id(true); // The old number stops working.
        $_SESSION['_g2ml_session_created'] = time(); // A new start time.
    }
}

/**
 * Make sure this request has a working session, starting it now if it was put
 * off. Every place that writes to the session calls this first.
 *
 * Values already put in $_SESSION before the start are kept. If the page has
 * already sent output, the cookie can no longer be sent, so nothing is started;
 * that is logged (at most once an hour, with no values) and false is returned.
 *
 * @return bool  True when a session is active and can be written to.
 */
function g2ml_sessionStartNow(): bool
{
    // Already started (normally, or by an earlier call).
    if (session_status() === PHP_SESSION_ACTIVE)
    {
        return true;
    }

    // Only a request whose start was put off can start one here.
    if (!g2ml_sessionDeferred())
    {
        return false;
    }

    // The cookie can no longer be sent.
    if (headers_sent())
    {
        g2ml_sessionStorageLogOnce('late-start', '[Go2My.Link] WARNING: a session was needed after the page had started to send output, so none was started (#369).');

        // The page already sent output, so no session was started.
        return false;
    }

    // Values put in $_SESSION so far, held while the session starts and replaces the list.
    $kept = $_SESSION;

    // The cache headers were sent at once when the start was put off; none now.
    if (session_start(['cache_limiter' => '']) === false)
    {
        // The start failed, so no session is active and nothing is promised.
        return false;
    }

    // Put the held values back on top of the stored session.
    foreach ($kept as $name => $value)
    {
        $_SESSION[$name] = $value; // Restored.
    }

    // Stamp it, or renew an old number.
    g2ml_sessionRegenerateIfOld();

    return true;
}

/**
 * At the end of a request whose session start was put off, log if something was
 * put in $_SESSION but no session was ever started, because that value was
 * lost. Names only, never values; at most once an hour.
 *
 * @return void
 */
function g2ml_sessionLostWritesCheck(): void
{
    // Only a put-off request can lose a write.
    if (!g2ml_sessionDeferred())
    {
        return;
    }

    // A session was started, so what was written was saved.
    if (session_status() === PHP_SESSION_ACTIVE)
    {
        return;
    }

    // Nothing was written.
    if (count($_SESSION) === 0)
    {
        return;
    }

    // The names of the lost values, not the values.
    g2ml_sessionStorageLogOnce('lost-writes', '[Go2My.Link] WARNING: values written to the session were not saved because no session was started: ' . implode(', ', array_keys($_SESSION)) . ' (#369).');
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
 * A ticked "Keep me signed in" box (D-100) also sends the sign-in cookie, which
 * holds the same token, so the sign-in survives PHP throwing the session data
 * away. Without migration 058 the choice cannot be stored, so the sign-in is
 * treated as unticked and no cookie is sent.
 *
 * @param  int         $userUID        The authenticated user's UID
 * @param  bool        $staysSignedIn  True when "Keep me signed in" was ticked
 * @param  string|null $role           The account's role, when the caller has
 *                                     already read it; null reads it here
 * @return string|false                The plaintext session token, or false on failure
 *
 * 📖 Reference: https://www.php.net/manual/en/function.hash.php
 */
function createUserSession(int $userUID, bool $staysSignedIn = false, ?string $role = null): string|false
{
    // Generate a cryptographically secure token (64 hex chars)
    // 📖 Reference: security.php → g2ml_generateToken()
    $plainToken = g2ml_generateToken(32);

    // Store the hash in the database (leak-safe)
    // 📖 Reference: https://www.php.net/manual/en/function.hash.php
    $tokenHash = hash('sha256', $plainToken);

    // Gather request metadata: the address, and the browser's own description.
    $remoteAddress = '0.0.0.0'; // Used when the server gives none.

    // The server gave one.
    if (isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']))
    {
        $remoteAddress = $_SERVER['REMOTE_ADDR']; // As given.
    }

    // The visitor's address, through the shared helper.
    $ipAddress = g2ml_clientIpOrDefault($remoteAddress);

    // The browser's description, or nothing.
    $userAgent = '';

    // Sent by the browser.
    if (isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT']))
    {
        $userAgent = $_SERVER['HTTP_USER_AGENT']; // As sent.
    }

    // A short summary such as "Chrome on Windows".
    $deviceInfo = parseDeviceInfo($userAgent);

    // The role decides the length: global administrators have their own (D-101).
    if ($role === null)
    {
        // Read it, because the caller did not say.
        $role = g2ml_signInAccountRole($userUID);
    }

    // Whether the tick can be kept: the columns must exist (migration 058) and
    // this must be a site that keeps sign-ins (the main site or the dashboard).
    $columnsExist = g2ml_signInColumnsExist();

    // Without either, the sign-in is an unticked one.
    if ($staysSignedIn && (!$columnsExist || !g2ml_signInKeptHere()))
    {
        $staysSignedIn = false; // Treated as unticked; no cookie is sent.
    }

    // How long this sign-in lasts, from the settings (D-099, D-101).
    $lifetime = g2ml_signInLengthNow($staysSignedIn, $role);

    // Make the request values valid UTF-8 and cut them to their column sizes,
    // on a character boundary (#331). Otherwise the database refuses the row
    // and the sign-in fails.
    $ipAddress  = g2ml_fitCharacters($ipAddress, 45);
    $userAgent  = g2ml_fitCharacters($userAgent, 500);
    $deviceInfo = g2ml_fitCharacters($deviceInfo, 255);

    // The tick as the number the column holds.
    $tickValue = 0;

    // Ticked.
    if ($staysSignedIn)
    {
        $tickValue = 1; // Kept by the cookie.
    }

    // The expiry is worked out by the database clock, the same clock that
    // checks it, so the two can never disagree.
    if ($columnsExist)
    {
        // With the copy the sign-in belongs to and the tick (migration 058).
        $sessionUID = dbInsert(
            'INSERT INTO `tblUserSessions` (`userUID`, `sessionToken`, `ipAddress`, `userAgent`, `deviceInfo`, `expiresAt`, `isActive`, `copyName`, `staysSignedIn`)
             VALUES (?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND), 1, ?, ?)',
            'issssisi',
            [$userUID, $tokenHash, $ipAddress, $userAgent, $deviceInfo, $lifetime, g2ml_signInCopyName(), $tickValue]
        );
    }
    else
    {
        // The table as it was before migration 058.
        $sessionUID = dbInsert(
            'INSERT INTO `tblUserSessions` (`userUID`, `sessionToken`, `ipAddress`, `userAgent`, `deviceInfo`, `expiresAt`, `isActive`)
             VALUES (?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND), 1)',
            'issssi',
            [$userUID, $tokenHash, $ipAddress, $userAgent, $deviceInfo, $lifetime]
        );
    }

    // The insert failed: log it and tell the caller no session was made.
    if ($sessionUID === false)
    {
        g2ml_serverLog('[Go2My.Link] ERROR: createUserSession — failed to insert session for userUID: ' . $userUID);
        return false;
    }

    // A sign-in must be kept: start the session if it was put off (#369).
    g2ml_sessionStartNow();

    // The sign-in token is kept in the session.
    $_SESSION['session_token'] = $plainToken;

    // The once-a-request upkeep is not needed for a sign-in made just now.
    $GLOBALS['_g2ml_signin_kept_up'][$tokenHash] = true;

    // Ticked: the cookie holds the same token, until the sign-in's expiry.
    if ($staysSignedIn)
    {
        // Sent with the same lifetime as the row.
        g2ml_signInCookieSend($plainToken, time() + $lifetime);
    }
    else
    {
        // Unticked: a cookie left by an earlier sign-in on this browser goes.
        g2ml_signInCookieForget();
    }

    return $plainToken;
}

// ============================================================================
// ✅ Validate User Session
// ============================================================================

/**
 * Validate the current PHP session token against the database.
 *
 * Hashes the plaintext token from $_SESSION, looks it up in tblUserSessions,
 * and checks that it's active and not expired, and that the account is still
 * open: switched on, not suspended, its e-mail address confirmed (#350, D-063)
 * and not waiting for a forced new password (#368).
 *
 * The first successful check of a request also does the sign-in's upkeep
 * (g2ml_signInKeepUp()): the role and organisation are read again from the
 * account, a ticked sign-in is renewed at most once a day, and a sign-in
 * longer than its account may now have is cut back.
 *
 * @return bool  True if the session is valid, false otherwise
 */
function validateUserSession(): bool
{
    // Check that a session token exists in the PHP session
    if (!isset($_SESSION['session_token']) || !is_string($_SESSION['session_token']) || $_SESSION['session_token'] === '')
    {
        return false;
    }

    // The token itself, kept for the upkeep below.
    $plainToken = $_SESSION['session_token'];

    // Hash the token for DB lookup
    $tokenHash = hash('sha256', $plainToken);

    // Look up the session in the database. The join ends any session of an
    // account whose address is not confirmed, including one that was signed in
    // before confirming became required (#350, D-063), and, since #368, any
    // session of an account that was switched off, suspended or told to set a
    // new password. All columns of the session are read ("s".*) so that the
    // tick added by migration 058 is there when the column exists, and simply
    // missing when it does not.
    $session = dbSelectOne(
        'SELECT `s`.*, ' . g2ml_effectiveRoleSQL('u') . ' AS `accountRole`, `u`.`role` AS `storedRole`, `u`.`orgHandle` AS `accountOrgHandle`,
                TIMESTAMPDIFF(SECOND, NOW(), `s`.`expiresAt`) AS `secondsLeft`,
                TIMESTAMPDIFF(SECOND, `s`.`createdAt`, NOW()) AS `secondsUsed`,
                TIMESTAMPDIFF(SECOND, `s`.`lastActivityAt`, NOW()) AS `secondsIdle`
         FROM `tblUserSessions` AS `s`
         INNER JOIN `tblUsers` AS `u` ON `u`.`userUID` = `s`.`userUID`
         WHERE `s`.`sessionToken` = ?
           AND `s`.`isActive` = 1
           AND `s`.`expiresAt` > NOW()
           AND `u`.`emailVerified` = 1
           AND `u`.`isActive` = 1
           AND `u`.`isSuspended` = 0
           AND `u`.`forcePasswordReset` = 0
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

    // The upkeep runs once a request, on the first check that passes.
    if (!isset($GLOBALS['_g2ml_signin_kept_up'][$tokenHash]))
    {
        // Remembered first, so a second check in the same request skips it.
        $GLOBALS['_g2ml_signin_kept_up'][$tokenHash] = true;

        // The sign-in may end here: too long for the account it belongs to.
        if (!g2ml_signInKeepUp($session, $plainToken))
        {
            // Treated exactly like a session that has run out.
            unset($_SESSION['session_token']);
            unset($_SESSION['user_uid']);
            return false;
        }
    }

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

    // Only the hash of the token is stored in the database, so look it up by hash.
    $tokenHash = hash('sha256', $_SESSION['session_token']);

    // Stamp the time of this request, but only on a session that is still active.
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

        // Mark the database session as ended so the token can no longer be used.
        dbUpdate(
            "UPDATE tblUserSessions
             SET isActive = 0
             WHERE sessionToken = ?",
            's',
            [$tokenHash]
        );
    }

    // The "Keep me signed in" cookie may hold a different sign-in of this
    // browser (for example one whose PHP session was lost). Signing out ends
    // whatever this browser holds (#368).
    $cookieToken = g2ml_signInCookieValue();

    // Only a value of the right shape can be a token.
    if (g2ml_signInTokenShapeOK($cookieToken))
    {
        // Ended in the database, so the cookie can never bring it back.
        dbUpdate(
            'UPDATE `tblUserSessions` SET `isActive` = 0 WHERE `sessionToken` = ?',
            's',
            [hash('sha256', $cookieToken)]
        );
    }

    // On a test copy, signing out on one of its addresses ends the account's
    // sign-ins on all of that copy's addresses (each has its own host-only
    // cookie, joined by the hand-over, #357).
    if (isset($_SESSION['user_uid']) && (int) $_SESSION['user_uid'] > 0 && function_exists('g2ml_isTestEnvironment') && g2ml_isTestEnvironment(g2ml_signInCopyName()) && g2ml_signInColumnsExist())
    {
        // Every sign-in of this account that belongs to this test copy.
        dbUpdate(
            'UPDATE `tblUserSessions` SET `isActive` = 0 WHERE `userUID` = ? AND `copyName` = ? AND `isActive` = 1',
            'is',
            [(int) $_SESSION['user_uid'], g2ml_signInCopyName()]
        );
    }

    // The cookie itself is deleted from the browser.
    g2ml_signInCookieForget();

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
 * PURE — which sign-ins the signed-in devices page may list and end on this
 * copy of the site (#380).
 *
 * The test sites share the live database (D-029), so without a limit "Sign
 * out all other devices" on a test site's dashboard also ended the person's
 * live sign-ins. A test site now lists and ends only the sign-ins made on it.
 * The live site (and local development) keeps listing and ending every one,
 * test sites included, because the live account is the one they all use.
 *
 * @param  bool   $isTestCopy    Whether this is a test copy (alpha, beta, rc).
 * @param  string $copyName      This copy's name, as written in copyName.
 * @param  bool   $columnsExist  Whether tblUserSessions has the copyName column (migration 058).
 * @return array{scope: string, copy: string}  scope 'all' (every copy), 'copy'
 *         (only copyName = copy) or 'none' (a test copy that cannot tell its
 *         sign-ins apart: nothing may be ended there).
 */
function g2ml_signInDevicesScope(bool $isTestCopy, string $copyName, bool $columnsExist): array
{
    // The live site, or local development: every sign-in of the account.
    if (!$isTestCopy)
    {
        return ['scope' => 'all', 'copy' => '']; // No limit.
    }

    // A test copy that can tell its own sign-ins apart.
    if ($columnsExist)
    {
        return ['scope' => 'copy', 'copy' => $copyName]; // Its own only.
    }

    // A test copy without migration 058: it cannot tell, so it ends nothing.
    return ['scope' => 'none', 'copy' => $copyName];
}

/**
 * g2ml_signInDevicesScope() for the copy that is running now.
 *
 * @return array{scope: string, copy: string}
 */
function g2ml_signInDevicesScopeNow(): array
{
    // This copy's name.
    $copyName = g2ml_signInCopyName();

    // Whether it is a test copy; environment.php is loaded on every page.
    $isTestCopy = (function_exists('g2ml_isTestEnvironment') && g2ml_isTestEnvironment($copyName));

    // The column is asked about only on a test copy, where it matters.
    $columnsExist = false;

    // Only then.
    if ($isTestCopy)
    {
        $columnsExist = g2ml_signInColumnsExist(); // Migration 058 applied?
    }

    // The answer.
    return g2ml_signInDevicesScope($isTestCopy, $copyName, $columnsExist);
}

/**
 * List all active sessions for a user.
 *
 * Returns session metadata (device, IP, last activity) with a 'isCurrent' flag
 * indicating which session belongs to the current request.
 *
 * @param  int   $userUID          The user's UID
 * @param  bool  $onlyThisCopy     True on the signed-in devices page: a test
 *                                 site lists only its own sign-ins (#380)
 * @return array                   Array of session records, each with 'isCurrent' flag
 */
function listUserSessions(int $userUID, bool $onlyThisCopy = false): array
{
    // Every sign-in of the account, unless the copy limits it.
    $sql    = "SELECT `sessionUID`, `sessionToken`, `ipAddress`, `userAgent`, `deviceInfo`,
                `lastActivityAt`, `expiresAt`, `createdAt`
         FROM `tblUserSessions`
         WHERE `userUID` = ?
           AND `isActive` = 1
           AND `expiresAt` > NOW()";
    $types  = 'i'; // The account number.
    $params = [$userUID]; // Which account.

    // A test site lists only the sign-ins made on it (#380).
    if ($onlyThisCopy)
    {
        // Which sign-ins this copy may see.
        $scope = g2ml_signInDevicesScopeNow();

        // Its own only.
        if ($scope['scope'] === 'copy')
        {
            $sql     .= ' AND `copyName` = ?'; // This copy.
            $types   .= 's'; // Text.
            $params[] = $scope['copy']; // Its name.
        }
        elseif ($scope['scope'] === 'none')
        {
            return []; // It cannot tell which are its own, so it shows none.
        }
    }

    // Newest use first.
    $sessions = dbSelect($sql . ' ORDER BY `lastActivityAt` DESC', $types, $params);

    // A failed query means there is nothing to show.
    if ($sessions === false)
    {
        return [];
    }

    // Determine which session is the current one
    $currentTokenHash = '';

    // Work out which listed session is this browser's own by comparing token hashes.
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
        if (isset($session['ipAddress'])) // This session has an address stored.
        {
            $sessionIpAddress = $session['ipAddress']; // Use it.
        }
        else // Empty (NULL) column.
        {
            $sessionIpAddress = ''; // Use an empty text instead.
        }
        $session['ipMasked'] = _g2ml_maskIP((string) $sessionIpAddress); // Hide the end of the address.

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
 * @param  int  $sessionUID    The session UID to revoke
 * @param  int  $userUID       The user's UID (ownership check)
 * @param  bool $onlyThisCopy  True on the signed-in devices page: a test site
 *                             ends only a sign-in made on it (#380)
 * @return bool                True if the session was revoked
 */
function revokeSession(int $sessionUID, int $userUID, bool $onlyThisCopy = false): bool
{
    // The sign-in, if it is this account's and still on.
    $sql    = 'UPDATE `tblUserSessions` SET `isActive` = 0 WHERE `sessionUID` = ? AND `userUID` = ? AND `isActive` = 1';
    $types  = 'ii'; // Two numbers.
    $params = [$sessionUID, $userUID]; // Which sign-in, whose.

    // A test site ends only its own sign-ins (#380).
    if ($onlyThisCopy)
    {
        // Which sign-ins this copy may end.
        $scope = g2ml_signInDevicesScopeNow();

        // Its own only.
        if ($scope['scope'] === 'copy')
        {
            $sql     .= ' AND `copyName` = ?'; // This copy.
            $types   .= 's'; // Text.
            $params[] = $scope['copy']; // Its name.
        }
        elseif ($scope['scope'] === 'none')
        {
            return false; // It cannot tell, so it ends nothing.
        }
    }

    // Ended, if it matched.
    $result = dbUpdate($sql, $types, $params);

    // True only when a row changed.
    return ($result !== false && $result > 0);
}

// ============================================================================
// ❌ Revoke All Other Sessions
// ============================================================================

/**
 * Revoke all active sessions for a user except the current one.
 *
 * Used after password change to force re-authentication on all other devices
 * (every copy: the password is shared), and by "Sign Out All Others" on the
 * signed-in devices page, where a test site ends only its own (#380).
 *
 * @param  int    $userUID       The user's UID
 * @param  string $currentToken  The current session's plaintext token (to keep active)
 * @param  bool   $onlyThisCopy  True on the signed-in devices page: a test site
 *                               ends only the sign-ins made on it (#380)
 * @return int|false             Number of sessions revoked, or false when the database
 *                               refused, which is not the same as "none to revoke" (#351),
 *                               or when a test site cannot tell its own sign-ins apart
 */
function revokeAllOtherSessions(int $userUID, string $currentToken, bool $onlyThisCopy = false): int|false
{
    $currentHash = hash('sha256', $currentToken);

    // Every other sign-in of the account that is still on.
    $sql    = 'UPDATE `tblUserSessions` SET `isActive` = 0 WHERE `userUID` = ? AND `sessionToken` != ? AND `isActive` = 1';
    $types  = 'is'; // A number, then text.
    $params = [$userUID, $currentHash]; // Whose, and which to keep.

    // A test site ends only its own sign-ins (#380).
    if ($onlyThisCopy)
    {
        // Which sign-ins this copy may end.
        $scope = g2ml_signInDevicesScopeNow();

        // Its own only.
        if ($scope['scope'] === 'copy')
        {
            $sql     .= ' AND `copyName` = ?'; // This copy.
            $types   .= 's'; // Text.
            $params[] = $scope['copy']; // Its name.
        }
        elseif ($scope['scope'] === 'none')
        {
            // Recorded so the owner knows what to do.
            g2ml_serverLog('[Go2My.Link] WARNING: "Sign Out All Others" was refused on a test site, because tblUserSessions has no copyName column to tell its own sign-ins from the live ones. Apply migration 058 (#380).');

            return false; // It cannot tell, so it ends nothing.
        }
    }

    // Ended.
    $result = dbUpdate($sql, $types, $params);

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

    // Report how many sessions were removed, or 0 when the query failed.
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
    elseif (preg_match('/OPiOS\//', $userAgent))
    {
        // Opera on an iPhone or iPad names itself OPiOS, not OPR (#376).
        $browser = 'Opera';
    }
    elseif (preg_match('/CriOS\//', $userAgent))
    {
        // Chrome on an iPhone or iPad names itself CriOS, not Chrome, and has
        // no "Version/", so it used to read as an unknown browser (#376).
        $browser = 'Chrome';
    }
    elseif (preg_match('/FxiOS\//', $userAgent))
    {
        // Firefox on an iPhone or iPad names itself FxiOS, not Firefox (#376).
        $browser = 'Firefox';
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

    // Pick the operating system from the first matching pattern.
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

        // Show only the first two groups; a shorter address is returned whole just below.
        if (count($parts) >= 2)
        {
            return $parts[0] . ':' . $parts[1] . ':*';
        }

        // Too short to mask in pieces, so return it as it is.
        return $ip;
    }

    // IPv4 masking
    $parts = explode('.', $ip);

    // An IPv4 address has four parts; show the first two.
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
    if (isset($GLOBALS['_g2ml_after_save'])) // A page recorded something to repeat after saving.
    {
        $state = $GLOBALS['_g2ml_after_save']; // Take it.
    }
    else // Nothing was recorded.
    {
        $state = null; // No state.
    }

    // Only a path on this site: one slash, no second slash or backslash.
    if ($method !== 'POST' || !is_array($state) || $state === array()
        || preg_match('~^/(?![/\\\\])[^\x00-\x20\x7F\\\\]*$~D', $address) !== 1)
    {
        return '';
    }

    // Turn the state into text so it can be kept in the session.
    $encoded = json_encode($state, JSON_INVALID_UTF8_SUBSTITUTE);

    // Text could not be made (for example a NAN or INF number, or nesting that is too deep), so there is nothing to keep.
    if ($encoded === false)
    {
        return '';
    }

    // Keep the text under a key tied to this address, for the next page to take.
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

    // Take the kept text once and turn it back into the state.
    $state = json_decode(g2ml_flashTake('after_save:' . $address), true);

    // Nothing usable was kept, so return an empty state.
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
    // A message kept for the next page needs a session: start it if put off (#369).
    g2ml_sessionStartNow();

    // No messages kept yet: start the list.
    if (!isset($_SESSION['_g2ml_flash']) || !is_array($_SESSION['_g2ml_flash']))
    {
        $_SESSION['_g2ml_flash'] = array();
    }

    // Store the message under its key.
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

    // Read the message and remove it, so it is shown only once.
    $value = $_SESSION['_g2ml_flash'][$key];
    unset($_SESSION['_g2ml_flash'][$key]);

    return $value;
}

// ============================================================================
// 🍪 "Keep me signed in" (#368, D-099, D-100, D-101)
// ============================================================================
// The sign-in page has a "Keep me signed in" box, unticked (D-100).
//
// UNTICKED: nothing changes from before. The sign-in lives in the PHP session,
// whose cookie ends when the browser closes, and it ends anyway after
// security.session_lifetime seconds (24 hours by default), counted from the
// moment of signing in.
//
// TICKED: a second cookie (g2ml_signInCookieName()) holds the same random
// token whose SHA-256 fingerprint is in tblUserSessions. When PHP has thrown
// the session data away (the browser was closed, or the data sat unused for
// longer than PHP keeps it), g2ml_signInRebuild() uses that cookie to sign the
// person in again, after checking the sign-in and the account. The sign-in
// lasts security.signin_lifetime_days (30 by default) and using it renews it,
// at most once a day, like the iHymns sign-in the owner pointed to (D-099).
// Global administrators have their own, shorter length,
// security.signin_lifetime_admin_hours (24 by default, D-101), which also caps
// their unticked sign-ins.
//
// The code works before migration 058: the tick then cannot be stored, so
// every sign-in is an unticked one and no cookie is sent.
// ============================================================================

if (!defined('G2ML_SIGNIN_DEFAULT_DAYS'))
{
    // A ticked sign-in lasts 30 days from its last use (D-099).
    define('G2ML_SIGNIN_DEFAULT_DAYS', 30);
}

if (!defined('G2ML_SIGNIN_MAX_DAYS'))
{
    // The longest a global administrator may set: one year.
    define('G2ML_SIGNIN_MAX_DAYS', 365);
}

if (!defined('G2ML_SIGNIN_DEFAULT_ADMIN_HOURS'))
{
    // A global administrator's sign-in lasts 24 hours (D-101).
    define('G2ML_SIGNIN_DEFAULT_ADMIN_HOURS', 24);
}

if (!defined('G2ML_SIGNIN_MAX_ADMIN_HOURS'))
{
    // The longest a global administrator's own length may be set: 30 days.
    define('G2ML_SIGNIN_MAX_ADMIN_HOURS', 720);
}

if (!defined('G2ML_SIGNIN_DEFAULT_UNTICKED_SECONDS'))
{
    // An unticked sign-in lasts 24 hours from signing in, as before #368.
    define('G2ML_SIGNIN_DEFAULT_UNTICKED_SECONDS', 86400);
}

if (!defined('G2ML_SIGNIN_RENEW_GAP_SECONDS'))
{
    // A ticked sign-in is renewed at most once a day.
    define('G2ML_SIGNIN_RENEW_GAP_SECONDS', 86400);
}

if (!defined('G2ML_SIGNIN_SLACK_SECONDS'))
{
    // A minute's leeway before a sign-in counts as longer than it may be,
    // so a second or two between two clocks never cuts one short.
    define('G2ML_SIGNIN_SLACK_SECONDS', 60);
}

/**
 * PURE — read a whole number from a setting or a form, inside limits. Anything
 * else (text, a fraction, a negative number, a number outside the limits)
 * gives the fallback, so a bad value never shortens or lengthens a sign-in by
 * accident.
 *
 * @param  mixed $value     The value as stored or sent.
 * @param  int   $lowest    The smallest allowed.
 * @param  int   $highest   The largest allowed.
 * @param  int   $fallback  What to use instead.
 * @return int
 */
function g2ml_signInWholeNumber(mixed $value, int $lowest, int $highest, int $fallback): int
{
    // Nothing usable until proved otherwise.
    $number = null;

    // A number stored as a number.
    if (is_int($value))
    {
        $number = $value; // Used as it is.
    }
    elseif (is_string($value) && preg_match('/\A\s*[0-9]{1,9}\s*\z/', $value) === 1)
    {
        $number = (int) trim($value); // Digits only, so the conversion is exact.
    }

    // Not a whole number at all.
    if ($number === null)
    {
        return $fallback; // The safe value.
    }

    // Outside the limits.
    if ($number < $lowest || $number > $highest)
    {
        return $fallback; // The safe value.
    }

    // A good value.
    return $number;
}

/**
 * PURE — how many days a ticked sign-in lasts, from the setting's value.
 *
 * @param  mixed $value  security.signin_lifetime_days as read.
 * @return int           1 to 365; 30 when the value is missing or bad.
 */
function g2ml_signInDaysFrom(mixed $value): int
{
    // Whole days, one to a year.
    return g2ml_signInWholeNumber($value, 1, G2ML_SIGNIN_MAX_DAYS, G2ML_SIGNIN_DEFAULT_DAYS);
}

/**
 * PURE — how many hours a global administrator's sign-in lasts, from the
 * setting's value.
 *
 * @param  mixed $value  security.signin_lifetime_admin_hours as read.
 * @return int           1 to 720; 24 when the value is missing or bad.
 */
function g2ml_signInAdminHoursFrom(mixed $value): int
{
    // Whole hours, one to thirty days.
    return g2ml_signInWholeNumber($value, 1, G2ML_SIGNIN_MAX_ADMIN_HOURS, G2ML_SIGNIN_DEFAULT_ADMIN_HOURS);
}

/**
 * PURE — how many seconds an unticked sign-in lasts, from the setting's value.
 *
 * @param  mixed $value  security.session_lifetime as read.
 * @return int           60 seconds to a year; 24 hours when missing or bad.
 */
function g2ml_signInUntickedSecondsFrom(mixed $value): int
{
    // At least a minute, at most a year.
    return g2ml_signInWholeNumber($value, 60, 31536000, G2ML_SIGNIN_DEFAULT_UNTICKED_SECONDS);
}

/**
 * PURE — how long one sign-in may last, in seconds.
 *
 * Ticked: the days setting, or a global administrator's own hours. Unticked:
 * the older session length, but never longer than a global administrator's
 * own length (D-101 gives them a shorter sign-in whatever the box says).
 *
 * @param  bool $staysSignedIn     Whether "Keep me signed in" was ticked.
 * @param  bool $isGlobalAdmin     Whether the account is a global administrator now.
 * @param  int  $untickedSeconds   From g2ml_signInUntickedSecondsFrom().
 * @param  int  $days              From g2ml_signInDaysFrom().
 * @param  int  $adminHours        From g2ml_signInAdminHoursFrom().
 * @return int
 */
function g2ml_signInLengthFor(bool $staysSignedIn, bool $isGlobalAdmin, int $untickedSeconds, int $days, int $adminHours): int
{
    // A global administrator's own length, in seconds.
    $adminSeconds = $adminHours * 3600;

    // Ticked.
    if ($staysSignedIn)
    {
        // A global administrator.
        if ($isGlobalAdmin)
        {
            return $adminSeconds; // Their own length (D-101).
        }

        return $days * 86400; // Everybody else (D-099).
    }

    // Unticked, for a global administrator: the shorter of the two.
    if ($isGlobalAdmin)
    {
        return min($untickedSeconds, $adminSeconds); // Never longer than their own length.
    }

    // Unticked, for everybody else: as before #368.
    return $untickedSeconds;
}

/**
 * How long one sign-in may last now, in seconds, from this site's settings.
 *
 * @param  bool   $staysSignedIn  Whether "Keep me signed in" was ticked.
 * @param  string $role           The account's role now.
 * @return int
 */
function g2ml_signInLengthNow(bool $staysSignedIn, string $role): int
{
    // The settings' values; nothing until read.
    $unticked   = null; // security.session_lifetime.
    $days       = null; // security.signin_lifetime_days.
    $adminHours = null; // security.signin_lifetime_admin_hours.

    // The settings are loaded on every real request.
    if (function_exists('getSetting'))
    {
        $unticked   = getSetting('security.session_lifetime', G2ML_SIGNIN_DEFAULT_UNTICKED_SECONDS); // Unticked length.
        $days       = getSetting('security.signin_lifetime_days', G2ML_SIGNIN_DEFAULT_DAYS); // Ticked length.
        $adminHours = getSetting('security.signin_lifetime_admin_hours', G2ML_SIGNIN_DEFAULT_ADMIN_HOURS); // Staff length.
    }

    // Each value is checked; a bad one falls back to its default.
    return g2ml_signInLengthFor(
        $staysSignedIn,                              // Ticked or not.
        ($role === 'GlobalAdmin'),                   // A global administrator.
        g2ml_signInUntickedSecondsFrom($unticked),   // Checked.
        g2ml_signInDaysFrom($days),                  // Checked.
        g2ml_signInAdminHoursFrom($adminHours)       // Checked.
    );
}

/**
 * Whether this site's sign-in lengths were read from the settings on this
 * request (#376). When the settings could not be read, g2ml_signInLengthNow()
 * gives the built-in lengths, which may be shorter than the ones a global
 * administrator set, so nothing may be cut back by them. Outside a page (no
 * settings.php loaded) the built-in lengths are all there is, so they count as
 * known.
 *
 * @return bool
 */
function g2ml_signInLengthsKnown(): bool
{
    // No settings file: a command or a test, where the built-in lengths are the lengths.
    if (!function_exists('g2ml_settingsReadNow'))
    {
        return true; // Known.
    }

    // Read on this request, or read now on a second try.
    return g2ml_settingsReadNow();
}

/**
 * PURE — whether a ticked sign-in is due to be renewed. It is renewed when
 * less is left than its full length minus a day (or minus half its length,
 * when that is shorter than a day), so a sign-in in steady use is written to
 * at most about once a day.
 *
 * @param  int $secondsLeft  Seconds until it ends.
 * @param  int $length       Its full length in seconds.
 * @return bool
 */
function g2ml_signInRenewalDue(int $secondsLeft, int $length): bool
{
    // A day, or half the length when that is shorter.
    $gap = min(G2ML_SIGNIN_RENEW_GAP_SECONDS, intdiv($length, 2));

    // Due once that much has been used up.
    return ($secondsLeft < $length - $gap);
}

/**
 * PURE — whether a value has the shape of a sign-in token: exactly 64
 * lower-case hexadecimal characters, as g2ml_generateToken(32) makes them.
 * Anything else in the cookie is thrown away without asking the database.
 *
 * @param  mixed $value  The cookie's value.
 * @return bool
 */
function g2ml_signInTokenShapeOK(mixed $value): bool
{
    // Text of exactly that shape.
    return (is_string($value) && preg_match('/\A[0-9a-f]{64}\z/', $value) === 1);
}

/**
 * PURE — whether a device summary such as "Chrome on Windows" names both the
 * browser and the system. parseDeviceInfo() says "Unknown" for anything it
 * cannot tell.
 *
 * @param  string $deviceInfo  A summary from parseDeviceInfo().
 * @return bool
 */
function g2ml_signInDeviceKnown(string $deviceInfo): bool
{
    // Empty, or partly unknown.
    if (trim($deviceInfo) === '' || str_contains($deviceInfo, 'Unknown'))
    {
        return false; // Not known well enough to compare.
    }

    // Both parts known.
    return true;
}

/**
 * PURE — the family a system belongs to, for the device comparison. A phone
 * or tablet asked to "show the desktop site" describes itself as the desktop
 * system of the same maker: an iPhone or iPad as macOS, an Android device as
 * Linux. Those pairs are one family, so switching that mode is not a new
 * device (#368 review).
 *
 * @param  string $system  The system part of a summary, such as "iOS".
 * @return string
 */
function g2ml_signInSystemFamily(string $system): string
{
    // Apple: iPhone and iPad in desktop mode say macOS.
    if ($system === 'iOS' || $system === 'macOS')
    {
        return 'Apple'; // One family.
    }

    // Android in desktop mode says Linux.
    if ($system === 'Android' || $system === 'Linux')
    {
        return 'Android or Linux'; // One family.
    }

    // Every other system is its own family.
    return $system;
}

/**
 * PURE — whether the browser now using a sign-in cookie is plainly not the one
 * that signed in: both summaries are known, and the browser differs or the
 * system is of another family. A cookie copied to another kind of browser or
 * system is then refused (#368). A browser update keeps the same summary,
 * because the summary has no version numbers, and a phone switching to its
 * desktop mode stays in the same family (g2ml_signInSystemFamily()).
 *
 * @param  string $stored   The summary saved at sign-in.
 * @param  string $current  The summary of this request.
 * @return bool
 */
function g2ml_signInDeviceChanged(string $stored, string $current): bool
{
    // Either one unknown: nothing to compare.
    if (!g2ml_signInDeviceKnown($stored) || !g2ml_signInDeviceKnown($current))
    {
        return false; // Not treated as a change.
    }

    // Each summary is "browser on system".
    $storedParts  = explode(' on ', $stored, 2);
    $currentParts = explode(' on ', $current, 2);

    // Not in that shape: compared as a whole.
    if (count($storedParts) !== 2 || count($currentParts) !== 2)
    {
        return ($stored !== $current); // Different text, different device.
    }

    // Another browser.
    if ($storedParts[0] !== $currentParts[0])
    {
        return true; // Changed.
    }

    // The same browser: changed only when the system is of another family.
    return (g2ml_signInSystemFamily($storedParts[1]) !== g2ml_signInSystemFamily($currentParts[1]));
}

/**
 * Which copy of the site this is, as written in tblUserSessions.copyName:
 * 'production', 'alpha', 'beta', 'rc' or 'local'. The test copies share the
 * live database (D-029), so a sign-in made on one copy is never picked up by
 * another.
 *
 * @return string
 */
function g2ml_signInCopyName(): string
{
    // page_init.php has worked the environment out.
    if (function_exists('g2ml_getEnvironment'))
    {
        return g2ml_getEnvironment(); // Its answer.
    }

    // Outside a page (a command or a test): the live site.
    return 'production';
}

/**
 * Whether this request is on a site that keeps sign-ins: the main site or the
 * dashboard, not the programming interface (which uses no session), g2my.link
 * or lnks.page. Only these send, renew or read the sign-in cookie.
 *
 * @return bool
 */
function g2ml_signInKeptHere(): bool
{
    // No component named: a command or a test, never a page.
    if (!defined('G2ML_COMPONENT'))
    {
        return false; // Nothing to keep.
    }

    // The programming interface asks for no long session.
    if (defined('G2ML_NO_LONG_SESSION'))
    {
        return false; // Nothing to keep.
    }

    // The main site and the dashboard only (session.php, D-093).
    return g2ml_sessionStorageWanted((string) constant('G2ML_COMPONENT'));
}

/**
 * Whether tblUserSessions has the columns from migration 058 (copyName and
 * staysSignedIn). Asked once a request, and only when something is to be
 * written to them.
 *
 * @return bool
 */
function g2ml_signInColumnsExist(): bool
{
    // The answer, once known for this request.
    static $known = null;

    // Already asked.
    if ($known !== null)
    {
        return $known; // The same answer.
    }

    // Without the query helper nothing can be asked.
    if (!function_exists('dbSelectOne'))
    {
        return false; // Treated as missing; not remembered.
    }

    // Ask the database about its own table.
    $row = dbSelectOne(
        "SELECT COUNT(*) AS `found` FROM `information_schema`.`COLUMNS`
         WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblUserSessions'
           AND `COLUMN_NAME` IN ('copyName', 'staysSignedIn')",
        '',
        []
    );

    // Both columns are there only when both are counted.
    $known = (is_array($row) && (int) $row['found'] === 2);

    // Missing: say once a request what to do about it.
    if (!$known)
    {
        g2ml_serverLog('[Go2My.Link] WARNING: tblUserSessions has no copyName or staysSignedIn column, so "Keep me signed in" works as unticked. Apply migration 058 (#368).');
    }

    // The answer.
    return $known;
}

/**
 * The role that counts for an account now (effective_role.php, #382), or
 * 'User' when it cannot be read.
 *
 * @param  int $userUID  The account.
 * @return string
 */
function g2ml_signInAccountRole(int $userUID): string
{
    // Without the query helper nothing can be read.
    if (!function_exists('dbSelectOne'))
    {
        return 'User'; // The lowest role.
    }

    // The role that counts now: an expired grant gives nothing (#382).
    $row = dbSelectOne('SELECT ' . g2ml_effectiveRoleSQL('u') . ' AS `role` FROM `tblUsers` AS `u` WHERE `u`.`userUID` = ? LIMIT 1', 'i', [$userUID]);

    // Not read.
    if (!is_array($row))
    {
        return 'User'; // The ordinary length; the per-request check corrects it once the role can be read.
    }

    // As it counts now.
    return (string) $row['role'];
}

/**
 * The value of this copy's sign-in cookie in the request, or ''.
 *
 * @return string
 */
function g2ml_signInCookieValue(): string
{
    // This copy's cookie name.
    $cookieName = g2ml_signInCookieName(g2ml_signInCopyName());

    // Sent, as text.
    if (isset($_COOKIE[$cookieName]) && is_string($_COOKIE[$cookieName]))
    {
        return $_COOKIE[$cookieName]; // Its value.
    }

    // Not sent.
    return '';
}

/**
 * Send the sign-in cookie, or delete it. This is the ONLY place the cookie is
 * sent (web/_functions/browser_storage.php and its test rely on that).
 *
 * HttpOnly (scripts cannot read it), Secure as for the session cookie,
 * SameSite=Lax, for the whole site, and with the same Domain rule as the
 * session cookie: shared by go2my.link and admin.go2my.link on the live site,
 * that address only everywhere else.
 *
 * @param  string $token    The token, or '' to delete the cookie.
 * @param  int    $expires  When the browser should drop it (Unix seconds).
 * @return bool             False when headers have already gone, or PHP refused.
 *
 * 📖 Reference: https://www.php.net/manual/en/function.setcookie.php
 */
function g2ml_signInCookieSend(string $token, int $expires): bool
{
    // A cookie can only travel in the headers.
    if (headers_sent())
    {
        return false; // Too late in this request.
    }

    // Which copy, for the name and the rules.
    $environment = g2ml_signInCopyName();

    // The component's address decides the Domain, as for the session cookie.
    $componentDomain = '';

    // Every real entry point defines it.
    if (defined('G2ML_COMPONENT_DOMAIN'))
    {
        $componentDomain = (string) constant('G2ML_COMPONENT_DOMAIN'); // For example go2my.link.
    }

    // This copy's cookie name.
    $cookieName = g2ml_signInCookieName($environment);

    // Send it.
    $sent = setcookie($cookieName, $token, [
        'expires'  => $expires,                                               // The sign-in's own expiry.
        'path'     => '/',                                                    // The whole site.
        'domain'   => g2ml_sessionCookieDomain($environment, $componentDomain), // As for the session cookie.
        'secure'   => g2ml_sessionCookieSecure($environment, $_SERVER),       // HTTPS only where the session cookie is.
        'httponly' => true,                                                   // Never readable by a script.
        'samesite' => 'Lax',                                                  // Not sent with forms posted from other sites.
    ]);

    // The rest of this request sees what the browser will hold.
    if ($sent)
    {
        // Deleted.
        if ($token === '')
        {
            unset($_COOKIE[$cookieName]); // Gone.
        }
        else
        {
            $_COOKIE[$cookieName] = $token; // The new value.
        }
    }

    // Whether PHP accepted it.
    return $sent;
}

/**
 * Delete this copy's sign-in cookie, if the request carried one.
 *
 * @return void
 */
function g2ml_signInCookieForget(): void
{
    // Nothing to delete.
    if (g2ml_signInCookieValue() === '')
    {
        return; // No header needed.
    }

    // An empty value with a time in the past deletes it.
    g2ml_signInCookieSend('', time() - 42000);
}

/**
 * The first steps of every sign-in, by password, by test-site hand-over or
 * from the sign-in cookie: a new PHP session number (against fixation), and
 * nothing kept for whoever used this browser before.
 *
 * @param  int $userUID  The account signing in.
 * @return void
 */
function g2ml_signInFreshStart(int $userUID): void
{
    // A sign-in needs a session: start it if it was put off (#369).
    g2ml_sessionStartNow();

    // A new session number; the old one stops working at once.
    // 📖 Reference: https://www.php.net/manual/en/function.session-regenerate-id.php
    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent())
    {
        session_regenerate_id(true); // The old data file is deleted.
    }

    // When this session number began.
    $_SESSION['_g2ml_session_created'] = time();

    // A form result remembered for the previous person (#291), for example a
    // new API key kept for a double click, is thrown away.
    // 📖 Reference: security.php → g2ml_csrfForgetResults()
    if (function_exists('g2ml_csrfForgetResults'))
    {
        g2ml_csrfForgetResults(); // Forgotten.
    }

    // Typed values kept when a sign-in ran out are for that account only: a
    // different account signing in removes them (form_refill.php, D-094).
    if (function_exists('g2ml_formStashKeepOnlyFor'))
    {
        g2ml_formStashKeepOnlyFor($userUID); // Only this account's stay.
    }

    // Someone is signed in again, so no sign-in has "just run out" any more.
    unset($_SESSION['_g2ml_signin_ended_uid']);
}

/**
 * Fill the PHP session with a signed-in account's details. One function for
 * every way of signing in (loginUser(), the test-site hand-over and the
 * sign-in cookie), so they can never drift apart.
 *
 * @param  array<string, mixed> $user  userUID, orgHandle, email, firstName,
 *                                     lastName, displayName, role,
 *                                     emailVerified, avatarPath, timezone.
 * @return void
 */
function g2ml_signInFillSession(array $user): void
{
    // A sign-in needs a session: start it if it was put off (#369).
    g2ml_sessionStartNow();

    // The account's number.
    $userUID = (int) $user['userUID'];

    // The chosen name, or the first and last name when none was chosen.
    $displayName = '';

    // A chosen name.
    if (isset($user['displayName']) && (string) $user['displayName'] !== '')
    {
        $displayName = (string) $user['displayName']; // As chosen.
    }
    else
    {
        $displayName = trim((string) $user['firstName'] . ' ' . (string) $user['lastName']); // First and last name.
    }

    // The picture, if any.
    $avatar = '';

    // One is stored.
    if (isset($user['avatarPath']))
    {
        $avatar = (string) $user['avatarPath']; // Its path.
    }

    // The time zone, if set.
    $timezone = 'UTC';

    // One is stored.
    if (isset($user['timezone']) && (string) $user['timezone'] !== '')
    {
        $timezone = (string) $user['timezone']; // As set.
    }

    $_SESSION['user_uid']          = $userUID;                       // The account.
    $_SESSION['user_email']        = (string) $user['email'];        // Its address.
    $_SESSION['user_display_name'] = $displayName;                   // Its name.
    $_SESSION['user_first_name']   = (string) $user['firstName'];    // First name.
    $_SESSION['user_last_name']    = (string) $user['lastName'];     // Last name.
    $_SESSION['user_role']         = (string) $user['role'];         // Its role.
    $_SESSION['user_org_handle']   = (string) $user['orgHandle'];    // Its organisation.
    $_SESSION['user_avatar']       = $avatar;                        // Its picture.
    $_SESSION['user_timezone']     = $timezone;                      // Its time zone.
    $_SESSION['email_verified']    = (int) $user['emailVerified'];   // Confirmed.

    // The account's display choice; nothing before migration 054 (#354).
    if (function_exists('g2ml_displayAccountStored') && function_exists('g2ml_displayAccountRemember'))
    {
        g2ml_displayAccountRemember(['displayPrefs' => g2ml_displayAccountStored($userUID)]); // Carried over.
    }

    // The account types (multi-type support).
    if (function_exists('getUserAccountTypes'))
    {
        $_SESSION['user_account_types'] = getUserAccountTypes($userUID, (string) $user['orgHandle']); // As at sign-in.
    }
}

/**
 * Bring the role and organisation in the PHP session up to date with the
 * account (#368). A sign-in can now last 30 days, so a change made by staff
 * must reach it at once, not at the next sign-in. When either changed, the
 * account types are read again and the PHP session gets a new number.
 *
 * @param  string $role       The account's role now.
 * @param  string $orgHandle  The account's organisation now.
 * @return void
 */
function g2ml_signInRefreshAccount(string $role, string $orgHandle): void
{
    // Whether anything held before has changed.
    $changed = false;

    // The role: changed only when a different one was held.
    if (isset($_SESSION['user_role']) && $_SESSION['user_role'] !== $role)
    {
        $changed = true; // A promotion or a demotion.
    }

    // The organisation, the same way.
    if (isset($_SESSION['user_org_handle']) && $_SESSION['user_org_handle'] !== $orgHandle)
    {
        $changed = true; // Moved to another organisation.
    }

    // Always as the account says.
    $_SESSION['user_role']       = $role;      // The role now.
    $_SESSION['user_org_handle'] = $orgHandle; // The organisation now.

    // Nothing changed: nothing more to do.
    if (!$changed)
    {
        return; // Done.
    }

    // The account types depend on both.
    if (function_exists('getUserAccountTypes') && isset($_SESSION['user_uid']))
    {
        $_SESSION['user_account_types'] = getUserAccountTypes((int) $_SESSION['user_uid'], $orgHandle); // Read again.
    }

    // A change of access gets a new session number, as a sign-in does.
    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent())
    {
        session_regenerate_id(true); // The old number stops working.
        $_SESSION['_g2ml_session_created'] = time(); // When this one began.
    }
}

/**
 * Renew a ticked sign-in: its expiry becomes now plus its length. Only a
 * sign-in that is still on and still in date is renewed, inside the same
 * statement, so one that was ended a moment ago (signed out, password changed)
 * can never be brought back by a renewal that was already on its way.
 *
 * @param  int $sessionUID  The sign-in's row.
 * @param  int $length      Its length in seconds.
 * @return bool             True when the row was renewed.
 */
function g2ml_signInRenew(int $sessionUID, int $length): bool
{
    // The new expiry, by the database's own clock.
    $renewed = dbUpdate(
        'UPDATE `tblUserSessions` SET `expiresAt` = DATE_ADD(NOW(), INTERVAL ? SECOND) WHERE `sessionUID` = ? AND `isActive` = 1 AND `expiresAt` > NOW()',
        'ii',
        [$length, $sessionUID]
    );

    // Renewed only when a row changed.
    return ($renewed !== false && $renewed > 0);
}

/**
 * Shorten an unticked sign-in to its length counted from when it began. Used
 * when the account became a global administrator, or the length was cut.
 *
 * @param  int $sessionUID  The sign-in's row.
 * @param  int $length      Its length in seconds.
 * @return void
 */
function g2ml_signInCapFromStart(int $sessionUID, int $length): void
{
    // Never lengthened: the earlier of the two.
    dbUpdate(
        'UPDATE `tblUserSessions` SET `expiresAt` = LEAST(`expiresAt`, DATE_ADD(`createdAt`, INTERVAL ? SECOND)) WHERE `sessionUID` = ? AND `isActive` = 1',
        'ii',
        [$length, $sessionUID]
    );
}

/**
 * PURE — how long a sign-in that is longer than it may now be has left once it
 * is cut back to its last use plus its length.
 *
 * @param  int $secondsLeft  Seconds until it ends now.
 * @param  int $secondsIdle  Seconds since it was last used.
 * @param  int $length       The longest it may now last, in seconds.
 * @return int               Seconds left; 0 or less means it has ended.
 */
function g2ml_signInCappedSecondsLeft(int $secondsLeft, int $secondsIdle, int $length): int
{
    // The earlier of its own end and its last use plus the length.
    return min($secondsLeft, $length - $secondsIdle);
}

/**
 * PURE — whether a ticked sign-in ends later than its last use plus the
 * length it may have now, with a minute of leeway between clocks.
 *
 * @param  int $secondsLeft  Seconds until it ends.
 * @param  int $secondsIdle  Seconds since it was last used.
 * @param  int $length       The longest it may now last, in seconds.
 * @return bool
 */
function g2ml_signInPastLastUseLimit(int $secondsLeft, int $secondsIdle, int $length): bool
{
    // Its end is more than a minute after last use plus the length.
    return ($secondsLeft > $length - $secondsIdle + G2ML_SIGNIN_SLACK_SECONDS);
}

/**
 * Shorten a ticked sign-in to its last use plus its length. Never lengthens.
 *
 * @param  int $sessionUID  The sign-in's row.
 * @param  int $length      Its length in seconds.
 * @return void
 */
function g2ml_signInCapFromLastUse(int $sessionUID, int $length): void
{
    // The earlier of the two.
    dbUpdate(
        'UPDATE `tblUserSessions` SET `expiresAt` = LEAST(`expiresAt`, DATE_ADD(`lastActivityAt`, INTERVAL ? SECOND)) WHERE `sessionUID` = ? AND `isActive` = 1',
        'ii',
        [$length, $sessionUID]
    );
}

/**
 * Cut back every running sign-in of one account to the lengths its role now
 * allows (#368 review). Called when an account becomes a global administrator,
 * so an old, unused sign-in does not keep the everyday length until it is
 * next used. Ticked sign-ins count from their last use, unticked ones from
 * when they began. Nothing is lengthened.
 *
 * @param  int    $userUID  The account.
 * @param  string $role     Its role now.
 * @return bool             False when the database refused.
 */
function g2ml_signInCapAccount(int $userUID, string $role): bool
{
    // The settings could not be read: the built-in lengths could cut a longer
    // set length for good, so nothing is cut now. The next request that uses
    // each sign-in cuts it back once the settings can be read (#376).
    if (!g2ml_signInLengthsKnown())
    {
        // Recorded, without personal data beyond the account number.
        g2ml_serverLog('[Go2My.Link] WARNING: the sign-ins of account ' . $userUID . ' were not cut back to its new role\'s length, because the settings could not be read. Each is cut back when next used (#376).');

        return true; // Nothing refused; nothing done.
    }

    // The two lengths this role may have now.
    $tickedLength   = g2ml_signInLengthNow(true, $role);
    $untickedLength = g2ml_signInLengthNow(false, $role);

    // Before migration 058 every sign-in is an unticked one.
    if (!g2ml_signInColumnsExist())
    {
        $all = dbUpdate(
            'UPDATE `tblUserSessions` SET `expiresAt` = LEAST(`expiresAt`, DATE_ADD(`createdAt`, INTERVAL ? SECOND)) WHERE `userUID` = ? AND `isActive` = 1',
            'ii',
            [$untickedLength, $userUID]
        );

        // Refused, or done.
        return ($all !== false);
    }

    // Ticked: from the last use.
    $ticked = dbUpdate(
        'UPDATE `tblUserSessions` SET `expiresAt` = LEAST(`expiresAt`, DATE_ADD(`lastActivityAt`, INTERVAL ? SECOND)) WHERE `userUID` = ? AND `isActive` = 1 AND `staysSignedIn` = 1',
        'ii',
        [$tickedLength, $userUID]
    );

    // Unticked: from when it began.
    $unticked = dbUpdate(
        'UPDATE `tblUserSessions` SET `expiresAt` = LEAST(`expiresAt`, DATE_ADD(`createdAt`, INTERVAL ? SECOND)) WHERE `userUID` = ? AND `isActive` = 1 AND `staysSignedIn` = 0',
        'ii',
        [$untickedLength, $userUID]
    );

    // Both must have worked.
    return ($ticked !== false && $unticked !== false);
}

/**
 * The once-a-request upkeep of a sign-in that has just passed its check.
 *
 * - The role and organisation are read again from the account.
 * - Ticked: cut back to its last use plus its length when it has more time
 *   left than the account may now have (and ended when that has passed);
 *   renewed when due (at most once a day); the cookie is sent again whenever
 *   it is missing, different, cut back or renewed.
 * - Unticked: cut back to its length from when it began, and ended at once
 *   when that has passed; a sign-in cookie left in the browser is deleted.
 *
 * @param  array<string, mixed> $session     The row read by validateUserSession().
 * @param  string               $plainToken  The sign-in token.
 * @return bool                              False when the sign-in has ended.
 */
function g2ml_signInKeepUp(array $session, string $plainToken): bool
{
    // The account as it is now.
    $role = (string) $session['accountRole'];

    // The session follows the account (#368). $role is the one that counts now (#382).
    g2ml_signInRefreshAccount($role, (string) $session['accountOrgHandle']);

    // The stored role is out of date (a grant ran out): written back when seen,
    // by the live copy only, because the test copies share its database (D-029).
    // Access does not depend on it: every check works the role out itself (#382).
    if (isset($session['storedRole']) && (string) $session['storedRole'] !== $role && g2ml_cleanupAllowed())
    {
        g2ml_roleSyncStored((int) $session['userUID']); // A refusal changes nothing and is logged by the database layer.
    }

    // Whether the box was ticked; missing before migration 058.
    $staysSignedIn = (isset($session['staysSignedIn']) && (int) $session['staysSignedIn'] === 1);

    // Whether the lengths can be read; asked first, so a second try at
    // reading the settings can still give the real lengths below (#376).
    $lengthsKnown = g2ml_signInLengthsKnown();

    // The longest this sign-in may last now.
    $length = g2ml_signInLengthNow($staysSignedIn, $role);

    // Seconds until it ends, and since it began, by the database clock.
    $secondsLeft = (int) $session['secondsLeft'];
    $secondsUsed = (int) $session['secondsUsed'];

    // The row.
    $sessionUID = (int) $session['sessionUID'];

    // The settings could not be read, so $length is only the built-in one. A
    // global administrator may have set a longer one, and a cut or an end is
    // for good, so nothing is cut, ended or renewed on this request (#376).
    // The row's own expiry still ends the sign-in on time.
    if (!$lengthsKnown)
    {
        // Unticked: a sign-in cookie still does not belong with it.
        if (!$staysSignedIn && g2ml_signInKeptHere())
        {
            g2ml_signInCookieForget(); // Deleted, if there is one.
        }

        // Ticked: the cookie is sent again only when missing or different, with the row's own expiry.
        if ($staysSignedIn && g2ml_signInCookieValue() !== $plainToken && g2ml_signInKeptHere())
        {
            g2ml_signInCookieSend($plainToken, time() + $secondsLeft); // Same token, unchanged expiry.
        }

        // Still signed in, as the row says.
        return true;
    }

    // Unticked.
    if (!$staysSignedIn)
    {
        // Its whole length has passed: it ends now.
        if ($secondsUsed >= $length)
        {
            g2ml_signInCapFromStart($sessionUID, $length); // Its expiry is now in the past.
            return false; // Signed out.
        }

        // It would last longer than it may now.
        if ($secondsUsed + $secondsLeft > $length + G2ML_SIGNIN_SLACK_SECONDS)
        {
            g2ml_signInCapFromStart($sessionUID, $length); // Cut back.
        }

        // A sign-in cookie does not belong with an unticked sign-in.
        if (g2ml_signInKeptHere())
        {
            g2ml_signInCookieForget(); // Deleted, if there is one.
        }

        // Still signed in.
        return true;
    }

    // Ticked: whether the cookie needs sending.
    $sendCookie = (g2ml_signInCookieValue() !== $plainToken);

    // Seconds since it was last used, by the database clock.
    $secondsIdle = 0;

    // Read with the row.
    if (isset($session['secondsIdle']))
    {
        $secondsIdle = (int) $session['secondsIdle']; // As read.
    }

    // Longer than its last use plus the length it may have now (the length
    // was cut and cutting running sign-ins failed, or the account became a
    // global administrator). It is cut back to that, never renewed from it: a
    // cookie nobody has used for longer than that must not come back to life
    // (#368 review). Ordinary use never trips this: each renewal sets the
    // expiry to "now plus the length" and the same request then records "now"
    // as the last use, so the expiry is never later than last use plus length.
    if (g2ml_signInPastLastUseLimit($secondsLeft, $secondsIdle, $length))
    {
        // Cut back in the database, so the row says the same.
        g2ml_signInCapFromLastUse($sessionUID, $length);

        // What is left after the cut.
        $secondsLeft = g2ml_signInCappedSecondsLeft($secondsLeft, $secondsIdle, $length);

        // Already past: the sign-in has ended.
        if ($secondsLeft <= 0)
        {
            return false; // Signed out; the rebuild deletes the cookie.
        }

        // The cookie gets the shorter expiry.
        $sendCookie = true;
    }

    // Due for renewal: a day (or half its length) has passed since it was
    // last renewed, and it is being used now.
    if (g2ml_signInRenewalDue($secondsLeft, $length))
    {
        // Renewed only while still on and in date.
        if (g2ml_signInRenew($sessionUID, $length))
        {
            $secondsLeft = $length; // The new time left.
            $sendCookie  = true; // With the new expiry.
        }
    }

    // The cookie, on the sites that keep sign-ins only.
    if ($sendCookie && g2ml_signInKeptHere())
    {
        g2ml_signInCookieSend($plainToken, time() + $secondsLeft); // Same token, the row's expiry.
    }

    // Still signed in.
    return true;
}

/**
 * Sign a person in again from the "Keep me signed in" cookie, after PHP has
 * thrown the session data away. Called by page_init.php after the session
 * check, only when nobody is signed in.
 *
 * Refused, and the cookie deleted, unless: the cookie is 64 hexadecimal
 * characters; its sign-in is on, in date, ticked and belongs to this copy; and
 * the account is switched on, not suspended, its address confirmed and not
 * waiting for a new password. A browser whose kind (browser and system) plainly
 * differs from the one that signed in ends the sign-in and writes a security
 * record. A database fault keeps the cookie, so a short outage signs nobody
 * out.
 *
 * Not checked here, because nothing uses it yet: two-step sign-in (the
 * twoFactor* columns of tblUsers are never set). WHEN IT IS BUILT, IT MUST BE
 * CHECKED HERE TOO, or this cookie becomes a way round it.
 *
 * D-095 (accounts that never accepted the Terms, #365) is not checked here on
 * purpose: such an account IS signed in again, and then terms.php →
 * g2ml_termsGateEnforce(), which page_init.php runs after this on every
 * request, lets it reach only the acceptance page and the few places that
 * stay open (signing out, its data download, deleting the account). Refusing
 * the cookie instead would only make the person type their password to be
 * asked the same question.
 *
 * @return bool  True when the person is now signed in.
 */
function g2ml_signInRebuild(): bool
{
    // Only the main site and the dashboard keep sign-ins.
    if (!g2ml_signInKeptHere())
    {
        return false; // Nothing to do here.
    }

    // Someone is already signed in.
    if (isset($_SESSION['user_uid']) && (int) $_SESSION['user_uid'] > 0)
    {
        return false; // Nothing to rebuild.
    }

    // The cookie, if any.
    $cookieToken = g2ml_signInCookieValue();

    // No cookie.
    if ($cookieToken === '')
    {
        return false; // Nothing to rebuild.
    }

    // Not the shape of a token: never looked up.
    if (!g2ml_signInTokenShapeOK($cookieToken))
    {
        g2ml_signInCookieForget(); // Deleted.
        return false; // Refused.
    }

    // There must be a session to fill.
    if (session_status() !== PHP_SESSION_ACTIVE)
    {
        return false; // Nothing to fill.
    }

    // The sign-in and its account, with every condition in the one statement.
    $row = dbSelectOne(
        'SELECT `s`.*, `u`.`orgHandle` AS `accountOrgHandle`, ' . g2ml_effectiveRoleSQL('u') . ' AS `accountRole`, `u`.`role` AS `storedRole`,
                `u`.`email`, `u`.`firstName`, `u`.`lastName`, `u`.`displayName`,
                `u`.`emailVerified`, `u`.`avatarPath`, `u`.`timezone`,
                TIMESTAMPDIFF(SECOND, NOW(), `s`.`expiresAt`) AS `secondsLeft`,
                TIMESTAMPDIFF(SECOND, `s`.`createdAt`, NOW()) AS `secondsUsed`,
                TIMESTAMPDIFF(SECOND, `s`.`lastActivityAt`, NOW()) AS `secondsIdle`
         FROM `tblUserSessions` AS `s`
         INNER JOIN `tblUsers` AS `u` ON `u`.`userUID` = `s`.`userUID`
         WHERE `s`.`sessionToken` = ?
           AND `s`.`isActive` = 1
           AND `s`.`expiresAt` > NOW()
           AND `u`.`isActive` = 1
           AND `u`.`isSuspended` = 0
           AND `u`.`emailVerified` = 1
           AND `u`.`forcePasswordReset` = 0
         LIMIT 1',
        's',
        [hash('sha256', $cookieToken)]
    );

    // The database could not answer: try again on the next request.
    if ($row === false)
    {
        return false; // The cookie is kept.
    }

    // No such sign-in, or it has ended, or the account is closed.
    if (!is_array($row))
    {
        g2ml_signInCookieForget(); // Deleted.
        return false; // Refused.
    }

    // Only a ticked sign-in may come back from the cookie.
    if (!isset($row['staysSignedIn']) || (int) $row['staysSignedIn'] !== 1)
    {
        g2ml_signInCookieForget(); // Deleted.
        return false; // Refused.
    }

    // Only a sign-in made on this copy (the test copies share the database).
    if (!isset($row['copyName']) || (string) $row['copyName'] !== g2ml_signInCopyName())
    {
        g2ml_signInCookieForget(); // Deleted.
        return false; // Refused.
    }

    // The kind of browser and system now, from the request.
    $userAgent = '';

    // Sent by the browser.
    if (isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT']))
    {
        $userAgent = $_SERVER['HTTP_USER_AGENT']; // As sent.
    }

    // Summarised as at sign-in, and cut to the column's size.
    $deviceNow = g2ml_fitCharacters(parseDeviceInfo($userAgent), 255);

    // The summary saved at sign-in.
    $deviceThen = '';

    // Saved.
    if (isset($row['deviceInfo']))
    {
        $deviceThen = (string) $row['deviceInfo']; // As saved.
    }

    // A cookie used by another kind of browser or system: ended.
    if (g2ml_signInDeviceChanged($deviceThen, $deviceNow))
    {
        // The sign-in ends, so the cookie is no use to whoever holds it.
        dbUpdate('UPDATE `tblUserSessions` SET `isActive` = 0 WHERE `sessionUID` = ?', 'i', [(int) $row['sessionUID']]);

        // Kept as a security record, whatever the tracking preference.
        if (function_exists('logActivity'))
        {
            logActivity('login', 'kept_signin_device_changed', 403, [
                'userUID' => (int) $row['userUID'],                                    // Whose sign-in.
                'logData' => ['deviceThen' => $deviceThen, 'deviceNow' => $deviceNow], // The two summaries.
            ]);
        }

        // Deleted from this browser.
        g2ml_signInCookieForget();

        // Refused.
        return false;
    }

    // Unused for longer than the length the account may have now (for example
    // an old cookie of someone since made a global administrator, or after a
    // shorter length whose cut of running sign-ins failed): refused, and cut
    // back so the row says so too, whatever its own expiry (#368 review).
    $lengthNow = g2ml_signInLengthNow(true, (string) $row['accountRole']);

    // Last use plus that length has passed.
    if (g2ml_signInCappedSecondsLeft((int) $row['secondsLeft'], (int) $row['secondsIdle'], $lengthNow) <= 0)
    {
        g2ml_signInCapFromLastUse((int) $row['sessionUID'], $lengthNow); // Its expiry is now in the past.
        g2ml_signInCookieForget(); // Deleted.
        return false; // Refused.
    }

    // ⚠️ NOT YET CHECKED, because nothing uses it yet: two-step sign-in (the
    // twoFactor* columns of tblUsers). When it is built it must be checked here
    // as well as in loginUser(). D-095 (Terms not yet accepted, #365) is
    // enforced after this, on every request, by g2ml_termsGateEnforce(): see
    // this function's description.

    // A new session number, and nothing kept from whoever used this browser.
    g2ml_signInFreshStart((int) $row['userUID']);

    // A forced-reset link left by an earlier attempt in this browser is of no further use (#351).
    unset($_SESSION['forced_reset_token'], $_SESSION['unmailed_reset_hash']);

    // The token goes back into the session, as at sign-in.
    $_SESSION['session_token'] = $cookieToken;

    // The account's details, read from the database just now.
    g2ml_signInFillSession([
        'userUID'       => $row['userUID'],          // The account.
        'orgHandle'     => $row['accountOrgHandle'], // Its organisation.
        'email'         => $row['email'],            // Its address.
        'firstName'     => $row['firstName'],        // First name.
        'lastName'      => $row['lastName'],         // Last name.
        'displayName'   => $row['displayName'],      // Chosen name.
        'role'          => $row['accountRole'],      // Its role.
        'emailVerified' => $row['emailVerified'],    // Confirmed.
        'avatarPath'    => $row['avatarPath'],       // Picture.
        'timezone'      => $row['timezone'],         // Time zone.
    ]);

    // Recorded as a sign-in, without the token. No new-device e-mail: the
    // device signed in before, with its password.
    if (function_exists('logActivity'))
    {
        logActivity('login', 'success', 200, [
            'userUID' => (int) $row['userUID'],     // Whose sign-in.
            'logData' => ['method' => 'kept_sign_in'], // How.
        ]);
    }

    // This request's upkeep is done here, not again by the session check.
    $GLOBALS['_g2ml_signin_kept_up'][hash('sha256', $cookieToken)] = true;

    // Renewed when due, and the cookie sent again with the row's expiry.
    if (!g2ml_signInKeepUp($row, $cookieToken))
    {
        // Ended by the length check after all (a safety net: the check above
        // should have caught it): signed out again, the cookie deleted.
        $_SESSION = ['_g2ml_session_created' => time()]; // Nothing of the account is kept.
        g2ml_signInCookieForget(); // Deleted.
        return false;
    }

    // Signed in.
    return true;
}

/**
 * Give this device a new sign-in token, keeping it signed in (#368). Used after
 * a password change and after "Sign Out All Others": if somebody had copied
 * this browser's sign-in cookie, their copy stops working too. The PHP session
 * also gets a new number, and a ticked sign-in's cookie is sent again.
 *
 * @return bool  True when the token was replaced.
 */
function g2ml_signInRotateToken(): bool
{
    // The token in use.
    if (!isset($_SESSION['session_token']) || !is_string($_SESSION['session_token']) || $_SESSION['session_token'] === '')
    {
        return false; // Nothing signed in.
    }

    // The old and the new token.
    $oldToken = $_SESSION['session_token'];
    $newToken = g2ml_generateToken(32);

    // Swapped only on a sign-in still on and in date.
    $swapped = dbUpdate(
        'UPDATE `tblUserSessions` SET `sessionToken` = ? WHERE `sessionToken` = ? AND `isActive` = 1 AND `expiresAt` > NOW()',
        'ss',
        [hash('sha256', $newToken), hash('sha256', $oldToken)]
    );

    // Exactly one row must change.
    if ($swapped !== 1)
    {
        g2ml_serverLog('[Go2My.Link] WARNING: the sign-in token could not be replaced after a security change (#368).');
        return false; // The old one stays.
    }

    // The session holds the new token.
    $_SESSION['session_token'] = $newToken;

    // Already checked this request.
    $GLOBALS['_g2ml_signin_kept_up'][hash('sha256', $newToken)] = true;

    // A new PHP session number too.
    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent())
    {
        session_regenerate_id(true); // The old number stops working.
        $_SESSION['_g2ml_session_created'] = time(); // When this one began.
    }

    // Whether the sign-in is ticked, and how long it has left.
    $row = dbSelectOne(
        'SELECT `s`.*, TIMESTAMPDIFF(SECOND, NOW(), `s`.`expiresAt`) AS `secondsLeft` FROM `tblUserSessions` AS `s` WHERE `s`.`sessionToken` = ? LIMIT 1',
        's',
        [hash('sha256', $newToken)]
    );

    // Ticked: the cookie holds the new token.
    if (is_array($row) && isset($row['staysSignedIn']) && (int) $row['staysSignedIn'] === 1 && g2ml_signInKeptHere())
    {
        g2ml_signInCookieSend($newToken, time() + (int) $row['secondsLeft']); // Same expiry.
    }

    // Replaced.
    return true;
}

/**
 * Apply a shorter length at once to sign-ins already running (#368). Each one
 * ends no later than its last use plus the new length; none is lengthened.
 *
 * @param  bool $forGlobalAdmins  True for global administrators' sign-ins
 *                                (ticked and unticked); false for everybody
 *                                else's ticked sign-ins.
 * @param  int  $seconds          The new length in seconds.
 * @return int|false              Rows changed, or false when the database refused.
 */
function g2ml_signInApplyShorterLength(bool $forGlobalAdmins, int $seconds): int|false
{
    // Without migration 058 there are no ticked sign-ins to shorten; an
    // administrator's unticked one is cut back at its next use.
    if (!g2ml_signInColumnsExist())
    {
        return 0; // Nothing to do.
    }

    // The role that counts now: an expired global administrator is "everybody else" (#382).
    $effectiveRole = g2ml_effectiveRoleSQL('u');

    // Everybody else: their ticked sign-ins.
    if (!$forGlobalAdmins)
    {
        return dbUpdate(
            "UPDATE `tblUserSessions` AS `s` INNER JOIN `tblUsers` AS `u` ON `u`.`userUID` = `s`.`userUID`
             SET `s`.`expiresAt` = LEAST(`s`.`expiresAt`, DATE_ADD(`s`.`lastActivityAt`, INTERVAL ? SECOND))
             WHERE `s`.`isActive` = 1 AND `s`.`staysSignedIn` = 1 AND " . $effectiveRole . " <> 'GlobalAdmin'",
            'i',
            [$seconds]
        );
    }

    // Global administrators: ticked ones from their last use.
    $ticked = dbUpdate(
        "UPDATE `tblUserSessions` AS `s` INNER JOIN `tblUsers` AS `u` ON `u`.`userUID` = `s`.`userUID`
         SET `s`.`expiresAt` = LEAST(`s`.`expiresAt`, DATE_ADD(`s`.`lastActivityAt`, INTERVAL ? SECOND))
         WHERE `s`.`isActive` = 1 AND `s`.`staysSignedIn` = 1 AND " . $effectiveRole . " = 'GlobalAdmin'",
        'i',
        [$seconds]
    );

    // Unticked ones from when they began, as they are counted.
    $unticked = dbUpdate(
        "UPDATE `tblUserSessions` AS `s` INNER JOIN `tblUsers` AS `u` ON `u`.`userUID` = `s`.`userUID`
         SET `s`.`expiresAt` = LEAST(`s`.`expiresAt`, DATE_ADD(`s`.`createdAt`, INTERVAL ? SECOND))
         WHERE `s`.`isActive` = 1 AND `s`.`staysSignedIn` = 0 AND " . $effectiveRole . " = 'GlobalAdmin'",
        'i',
        [$seconds]
    );

    // Either refused.
    if ($ticked === false || $unticked === false)
    {
        return false; // Say so.
    }

    // How many changed.
    return $ticked + $unticked;
}
