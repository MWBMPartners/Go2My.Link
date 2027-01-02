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
 * Go2My.Link — Who may open the setup wizard (piece W7a of the install and
 * upgrade plan, issue #383; decisions D-121, D-127, D-133 to D-135)
 * ============================================================================
 *
 * The setup wizard lives at admin.go2my.link/setup/ and runs on its own: it
 * does not load page_init.php, because it must still work when the database
 * is empty or broken. This file decides who gets in. It has three ways in,
 * and the state of the site decides which one is offered (the person never
 * chooses):
 *
 *   INSTALL   A new site: no install lock file (web/_auth_keys/.installed)
 *             and no account in the database except accounts the old-data
 *             import brought in, and no global administrator at all. The
 *             person proves they control the server's files by typing the
 *             code in web/_auth_keys/.install_token.
 *   SIGN-IN   A working site with at least one global administrator who can
 *             sign in. The wizard has its own sign-in: the user name (or
 *             e-mail address) and password of a global administrator. The
 *             account must be switched on, not suspended, not
 *             erased, not waiting for a forced password change, and must not
 *             use two-step sign-in (the wizard cannot check the second step
 *             yet, so such an account is refused rather than let in on the
 *             password alone).
 *   RECOVERY  When signing in is impossible: the credentials file or the
 *             database cannot be read, the accounts table is broken, or no
 *             global administrator can sign in. The person presses a button
 *             that writes a one-time code to web/_auth_keys/.setup_recovery_token;
 *             it lasts 60 minutes and works once. Reading that file already
 *             needs control of the server's files.
 *
 * RESTORE (#456, D-172). On a working site the sign-in page also links to
 * "restore an administrator" (?way=restore). The same kind of code from the
 * same file gives a session that can only send or show a password reset link for
 * a global administrator (restore_screens.php), and reopen a site closed for
 * maintenance, as every way into the wizard can. Never on a test copy.
 *
 * EVERYTHING FAILS CLOSED. A file that cannot be read, a database answer that
 * cannot be trusted, a time in the future, a missing key: each one refuses.
 *
 * Also refused: a request that is not HTTPS (a plain local address on this
 * computer is the only exception), and every way in on a TEST COPY except a
 * global administrator's sign-in (a test copy shares the live database, so it
 * is never installed and never recovered from; D-029, D-087).
 *
 * WRONG GUESSES ARE COUNTED IN A FILE (web/_auth_keys/.setup_attempts), not
 * in the database, so the count still works when the database does not:
 *   - 5 wrong passwords from one address in 15 minutes stop that address
 *     for the rest of those 15 minutes;
 *   - 10 wrong codes from one address in 15 minutes do the same for codes;
 *   - 20 wrong passwords in an hour, or 60 in a day, from anywhere LOCK the
 *     wizard's sign-in until somebody types a recovery code (which only a
 *     person with the server's files can read). The lock does not end by
 *     itself. The day's limit stops slow guessing from many addresses (#458).
 * So that a stranger can never keep the owner out (D-137): the recovery code
 * typed while locked also lets the person in (not on a test copy), a new lock
 * does not end sessions already signed in, and IPv6 addresses are counted by
 * their /64 block. The file holds no address: each address (or block) is kept
 * as a keyed hash. A wrong password is forgotten after a day and a wrong code
 * after an hour. The file is replaced whole on each change, so a full disk
 * cannot leave it half written.
 *
 * THE WIZARD'S OWN SESSION. A cookie of its own ("g2ml_setup", only for
 * /setup/, HTTPS only, not readable by scripts, never sent from another
 * site), stored in the copy's own web/_sessions/setup folder where it can be.
 * A session lasts 30 minutes from the last action and 8 hours at most, and
 * session files that have run out are deleted on the next visit. Every
 * form carries the session's own CSRF code (a secret that proves the form
 * came from this page), and the session's number is replaced whenever access
 * is granted, so a number planted before sign-in is worthless afterwards.
 * Each request checks again that the session still fits the site: a signed-in
 * account that stopped being a usable global administrator is put out at
 * once.
 *
 * FOR THE OLD-DATA IMPORT (D-134, D-135). Signing in counts as typing the
 * password again. The session keeps the time of that typing, which the
 * import's own gate (old_import_gate.php) needs; this file adds what that
 * gate does not check: the install code, HTTPS, the test-copy refusal,
 * counting wrong passwords, two-step sign-in and the forced password change.
 *
 * THE PLAN ENGINE CHANGES THE CONNECTION'S SESSION SETTINGS (#399). Access is
 * decided at the start of each request on a connection this file opens and
 * sets up itself (UTF-8 text, the UTC time zone), before anything else uses
 * it. Code that runs the engine afterwards must not ask this file again on
 * the same connection.
 *
 * Words for people are in plain English here. The wizard cannot use the
 * translation table (__()), because it must work while the database is empty
 * or broken; g2ml_wizardText() uses a translation only when one is loaded.
 *
 * Dependencies: old_import_gate.php (and through it security.php and
 *               effective_role.php), test_gate.php (and environment.php),
 *               log_redaction.php.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #383 (W7a)
 * ============================================================================
 */

// Direct access guard: compare the real resolved paths (#198).
$g2mlGuardScriptPath = ''; // No script path yet.

if (isset($_SERVER['SCRIPT_FILENAME']) && is_string($_SERVER['SCRIPT_FILENAME'])) // The server names the script being run.
{
    $g2mlGuardScriptPath = $_SERVER['SCRIPT_FILENAME']; // Its path.
}

// https://www.php.net/manual/en/function.realpath.php
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__)) // This file was asked for itself.
{
    header('Location: https://go2my.link'); // Send the visitor to the site.
    exit; // Run nothing.
}

unset($g2mlGuardScriptPath); // Not needed again.

require_once __DIR__ . DIRECTORY_SEPARATOR . 'old_import_gate.php'; // The lock-file check, password check and effective role.
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'test_gate.php'; // Which addresses are test copies.
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'environment.php'; // Which copy a folder is.
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'log_redaction.php'; // g2ml_serverLog().

// How long a wizard session lasts after its last action (seconds).
if (!defined('G2ML_WIZARD_IDLE_SECONDS')) // Unless a test set it first.
{
    define('G2ML_WIZARD_IDLE_SECONDS', 1800); // 30 minutes.
}

// The longest a wizard session can last, however busy (seconds).
if (!defined('G2ML_WIZARD_MAX_SECONDS')) // Unless a test set it first.
{
    define('G2ML_WIZARD_MAX_SECONDS', 8 * 3600); // 8 hours, the same as the import's longest window (D-135).
}

// How long a recovery code lasts after it is made (seconds).
if (!defined('G2ML_WIZARD_RECOVERY_SECONDS')) // Unless a test set it first.
{
    define('G2ML_WIZARD_RECOVERY_SECONDS', 3600); // 60 minutes.
}

// The window in which wrong guesses from one address are counted (seconds).
if (!defined('G2ML_WIZARD_ADDRESS_WINDOW')) // Unless a test set it first.
{
    define('G2ML_WIZARD_ADDRESS_WINDOW', 900); // 15 minutes.
}

// Wrong passwords allowed from one address in that window.
if (!defined('G2ML_WIZARD_ADDRESS_PASSWORDS')) // Unless a test set it first.
{
    define('G2ML_WIZARD_ADDRESS_PASSWORDS', 5); // Five.
}

// Wrong codes (install or recovery) allowed from one address in that window.
if (!defined('G2ML_WIZARD_ADDRESS_CODES')) // Unless a test set it first.
{
    define('G2ML_WIZARD_ADDRESS_CODES', 10); // Ten.
}

// The most wrong codes kept in the file at once, from everywhere (#456).
if (!defined('G2ML_WIZARD_STORED_CODES')) // Unless a test set it first.
{
    define('G2ML_WIZARD_STORED_CODES', 500); // Five hundred.
}

// The shorter window in which wrong passwords from everywhere are counted (seconds).
if (!defined('G2ML_WIZARD_OVERALL_WINDOW')) // Unless a test set it first.
{
    define('G2ML_WIZARD_OVERALL_WINDOW', 3600); // One hour.
}

if (!defined('G2ML_WIZARD_CLOCK_SLACK')) // Unless a test set it first.
{
    define('G2ML_WIZARD_CLOCK_SLACK', 120); // Seconds a guess may be dated ahead before it means the clock was put back (#408).
}

// Wrong passwords from everywhere in that window that lock the sign-in.
if (!defined('G2ML_WIZARD_OVERALL_PASSWORDS')) // Unless a test set it first.
{
    define('G2ML_WIZARD_OVERALL_PASSWORDS', 20); // Twenty.
}

// The longer window in which wrong passwords from everywhere are counted (seconds, #458).
if (!defined('G2ML_WIZARD_DAY_WINDOW')) // Unless a test set it first.
{
    define('G2ML_WIZARD_DAY_WINDOW', 86400); // One day.
}

// Wrong passwords from everywhere in that longer window that lock the sign-in (#458).
if (!defined('G2ML_WIZARD_DAY_PASSWORDS')) // Unless a test set it first.
{
    define('G2ML_WIZARD_DAY_PASSWORDS', 60); // Sixty.
}

// The session's place in $_SESSION.
if (!defined('G2ML_WIZARD_SESSION_KEY')) // Unless a test set it first.
{
    define('G2ML_WIZARD_SESSION_KEY', 'g2ml_wizard'); // One array holds everything.
}

// The name of the wizard's own cookie.
if (!defined('G2ML_WIZARD_COOKIE')) // Unless a test set it first.
{
    define('G2ML_WIZARD_COOKIE', 'g2ml_setup'); // Not the site's sign-in cookie.
}

/**
 * Words for a person: a translation when the translation functions are loaded
 * and know the key, otherwise the English given here.
 *
 * @param  string                $key           The translation key (setup.*).
 * @param  string                $english       The English sentence, with {name} places.
 * @param  array<string, string> $replacements  Values for the {name} places.
 * @return string  Plain text: escape it where it is printed.
 */
function g2ml_wizardText(string $key, string $english, array $replacements = array()): string
{
    if (function_exists('__')) // Translations are loaded (never on the wizard's own page today).
    {
        $text = __($key, $replacements); // Ask for it.

        if ($text !== $key) // A real translation came back.
        {
            return $text; // Use it.
        }
    }

    foreach ($replacements as $name => $value) // Fill each {name} place.
    {
        $english = str_replace('{' . $name . '}', (string) $value, $english); // One place.
    }

    return $english; // The English.
}

// ============================================================================
// PURE DECISIONS (no files, no database, no clock)
// ============================================================================

/**
 * PURE. Whether the request came over HTTPS. A forwarded "https" is believed
 * only from a proxy listed in TRUSTED_PROXIES. Plain HTTP is accepted only for
 * a local address asked from this same computer (development), never for a
 * Host header alone, which anybody can send.
 *
 * @param  array<string, mixed> $server        $_SERVER, or a test's copy.
 * @param  bool                 $proxyTrusted  The sender is a trusted proxy.
 * @return bool
 */
function g2ml_wizardIsHttps(array $server, bool $proxyTrusted): bool
{
    if (isset($server['HTTPS']) && is_string($server['HTTPS']) && $server['HTTPS'] !== '' && strtolower($server['HTTPS']) !== 'off') // The web server says HTTPS.
    {
        return true; // Secure.
    }

    if ($proxyTrusted === true && isset($server['HTTP_X_FORWARDED_PROTO']) && is_string($server['HTTP_X_FORWARDED_PROTO']) && strtolower(trim($server['HTTP_X_FORWARDED_PROTO'])) === 'https') // A trusted proxy says HTTPS.
    {
        return true; // Secure.
    }

    $host   = ''; // The address asked for.
    $remote = ''; // The computer asking.

    if (isset($server['HTTP_HOST']) && is_string($server['HTTP_HOST'])) // An address was sent.
    {
        $host = $server['HTTP_HOST']; // Read it.
    }

    if (isset($server['REMOTE_ADDR']) && is_string($server['REMOTE_ADDR'])) // The peer is known.
    {
        $remote = $server['REMOTE_ADDR']; // Read it.
    }

    $loopback = in_array($remote, array('127.0.0.1', '::1'), true); // Asked from this same computer.

    if ($loopback === true && g2ml_testGateIsLocalHost($host) === true) // Local development on this computer.
    {
        return true; // Allowed in plain HTTP.
    }

    return false; // Anything else is refused.
}

/**
 * PURE. Whether this copy must be treated as a test copy. Stricter than the
 * site's test gate: a test folder or marker, OR a test address, is enough,
 * and PHP's own development server gets no exception.
 *
 * @param  string $channel   From g2ml_copyChannel().
 * @param  string $hostname  The Host header.
 * @return bool
 */
function g2ml_wizardIsTestCopy(string $channel, string $hostname): bool
{
    if (g2ml_isTestEnvironment($channel) === true) // The folder or marker says alpha, beta or rc.
    {
        return true; // A test copy.
    }

    if (g2ml_testGateHostCopy($hostname) !== null) // The address names a test copy.
    {
        return true; // Treated as one.
    }

    return false; // Not a test copy.
}

/**
 * PURE. Which way into the wizard this site offers, from the facts.
 *
 * Facts (a missing or odd one refuses):
 *   https         bool
 *   test_copy     bool
 *   lock_state    'absent' | 'present' (anything else refuses)
 *   lockdown      bool  The sign-in is locked by too many wrong passwords
 *                 (null: the count could not be read, which refuses).
 *   database      'none' (no credentials file) | 'unreadable' | 'ready'
 *   accounts      int|null  Rows in the accounts table (0 when it is missing).
 *   admins_any    int|null  Global administrators of any state.
 *   admins_usable int|null  Global administrators who could sign in.
 *   other_rows    int|null  Accounts that are neither global administrators
 *                 nor brought in by the old-data import (as D-135 counts).
 *
 * @param  array<string, mixed> $facts
 * @return array{mode: string, reason: string}
 *         mode: 'install', 'signin', 'unlock' (the sign-in is locked: only a
 *         recovery code lifts it, and on a live copy lets the person in),
 *         'recovery' or 'refused'.
 */
function g2ml_wizardAccessMode(array $facts): array
{
    if (!isset($facts['https']) || $facts['https'] !== true) // Not HTTPS.
    {
        return array('mode' => 'refused', 'reason' => 'not_https'); // Refused.
    }

    if (!isset($facts['test_copy']) || !is_bool($facts['test_copy'])) // Not known whether this is a test copy.
    {
        return array('mode' => 'refused', 'reason' => 'copy_unknown'); // Refused.
    }

    if (!isset($facts['lockdown']) || !is_bool($facts['lockdown'])) // The count of wrong guesses could not be read.
    {
        return array('mode' => 'refused', 'reason' => 'attempts_unreadable'); // Refused.
    }

    $lockState = ''; // The install lock file.

    if (isset($facts['lock_state']) && is_string($facts['lock_state'])) // Given.
    {
        $lockState = $facts['lock_state']; // Read it.
    }

    if ($lockState !== 'absent' && $lockState !== 'present') // Not known for certain.
    {
        return array('mode' => 'refused', 'reason' => 'lock_unknown'); // Refused.
    }

    $database = ''; // The database's state.

    if (isset($facts['database']) && is_string($facts['database'])) // Given.
    {
        $database = $facts['database']; // Read it.
    }

    if ($database !== 'none' && $database !== 'unreadable' && $database !== 'ready') // Not a state this knows.
    {
        $database = 'unreadable'; // Counted as unreadable.
    }

    $counts = array('accounts' => null, 'admins_any' => null, 'admins_usable' => null, 'other_rows' => null); // The numbers, once checked.

    foreach ($counts as $key => $unused) // Each number.
    {
        if (isset($facts[$key]) && is_int($facts[$key]) && $facts[$key] >= 0) // A real count.
        {
            $counts[$key] = $facts[$key]; // Kept.
        }
    }

    $countsKnown = true; // Whether every number is known.

    foreach ($counts as $value) // Each number.
    {
        if ($value === null) // Not known.
        {
            $countsKnown = false; // So the accounts cannot be trusted.
        }
    }

    // Can a global administrator sign in? Only when the database answered every question.
    $canSignIn = ($database === 'ready' && $countsKnown === true && $counts['admins_usable'] > 0); // Only when the database answered every question.

    if ($facts['test_copy'] === true) // A test copy shares the live database: never installed, never recovered from here.
    {
        if ($canSignIn === true && $facts['lockdown'] === true) // Its sign-in is locked.
        {
            return array('mode' => 'unlock', 'reason' => 'test_copy_lockdown'); // A recovery code lifts the lock and grants nothing else.
        }

        if ($canSignIn === true) // A global administrator can sign in.
        {
            return array('mode' => 'signin', 'reason' => 'test_copy_signin'); // Only that.
        }

        return array('mode' => 'refused', 'reason' => 'test_copy'); // Everything else is refused.
    }

    if ($canSignIn === true) // A working site.
    {
        if ($facts['lockdown'] === true) // Too many wrong passwords.
        {
            return array('mode' => 'unlock', 'reason' => 'lockdown'); // Only a recovery code lifts it.
        }

        return array('mode' => 'signin', 'reason' => 'signin'); // The wizard's own sign-in.
    }

    if ($lockState === 'absent') // No lock file: perhaps a new site.
    {
        if ($database === 'none') // No credentials file yet.
        {
            return array('mode' => 'install', 'reason' => 'install_new'); // A new install.
        }

        // A database with nobody in it but imported accounts, and no global administrator at all (D-135 and the plan's second guard).
        if ($database === 'ready' && $countsKnown === true && $counts['admins_any'] === 0 && $counts['other_rows'] === 0) // Nothing of a working site.
        {
            return array('mode' => 'install', 'reason' => 'install_resume'); // Carry on installing.
        }
    }

    return array('mode' => 'recovery', 'reason' => 'recovery'); // Signing in is impossible and this is not a new site.
}

/**
 * PURE. Whether an account may sign in to the wizard.
 *
 * @param  array<string, mixed> $account  Keys: found, password_ok,
 *         is_global_admin, is_active, is_suspended, is_erased,
 *         two_factor_on, must_change_password (all bool). A missing key refuses.
 * @param  bool                 $passwordNeeded  False when only re-checking a
 *         signed-in account on a later request.
 * @return string  '' when allowed, otherwise a short reason code:
 *         'wrong_password' (also for an unknown account), 'not_allowed',
 *         'two_factor' or 'must_change_password'.
 */
function g2ml_wizardSignInDecide(array $account, bool $passwordNeeded = true): string
{
    if (!isset($account['found']) || $account['found'] !== true) // No such account.
    {
        return 'wrong_password'; // Said the same way as a wrong password.
    }

    if ($passwordNeeded === true && (!isset($account['password_ok']) || $account['password_ok'] !== true)) // The password did not match.
    {
        return 'wrong_password'; // Refused.
    }

    $mustBeTrue  = array('is_global_admin', 'is_active'); // These must be exactly true.
    // The site's sign-in lock is not looked at: the wizard counts its own wrong guesses, and a stranger must not
    // be able to throw the owner out by locking the account on the ordinary sign-in page (#455, D-137).
    $mustBeFalse = array('is_suspended', 'is_erased'); // These must be exactly false.

    foreach ($mustBeTrue as $key) // Each one.
    {
        if (!isset($account[$key]) || $account[$key] !== true) // Not exactly true.
        {
            return 'not_allowed'; // Refused.
        }
    }

    foreach ($mustBeFalse as $key) // Each one.
    {
        if (!isset($account[$key]) || $account[$key] !== false) // Not exactly false.
        {
            return 'not_allowed'; // Refused.
        }
    }

    if (!isset($account['two_factor_on']) || $account['two_factor_on'] !== false) // Two-step sign-in is on (or not known).
    {
        return 'two_factor'; // The wizard cannot check the second step yet.
    }

    if (!isset($account['must_change_password']) || $account['must_change_password'] !== false) // A password change is due (or not known).
    {
        return 'must_change_password'; // Changed on the main site first.
    }

    return ''; // Allowed.
}

/**
 * The modes a wizard session can be granted.
 *
 * @return list<string>
 */
function g2ml_wizardSessionModes(): array
{
    return array('install', 'signin', 'recovery', 'unlocked', 'restore'); // 'unlocked': a code typed while the sign-in was locked (D-137). 'restore': a code typed to restore an administrator (#456).
}

/**
 * PURE. Whether a stored wizard session is still good at a given time and
 * still fits the way in the site offers now.
 *
 * @param  mixed  $session     What $_SESSION holds for the wizard.
 * @param  int    $now         The time (Unix seconds).
 * @param  string $accessMode  The mode g2ml_wizardAccessMode() gives now.
 * @return string  '' when good, otherwise a reason: 'none', 'damaged',
 *         'expired', 'too_long', 'clock', 'mode_changed'.
 */
function g2ml_wizardSessionCheck(mixed $session, int $now, string $accessMode): string
{
    if (!is_array($session) || count($session) === 0) // Nothing granted.
    {
        return 'none'; // No session.
    }

    foreach (array('mode', 'granted_at', 'last_at', 'user_uid') as $key) // Each part a session must have.
    {
        if (!array_key_exists($key, $session)) // Missing.
        {
            return 'damaged'; // Not trusted.
        }
    }

    if (!is_string($session['mode']) || !in_array($session['mode'], g2ml_wizardSessionModes(), true)) // Not a mode this grants.
    {
        return 'damaged'; // Not trusted.
    }

    if (!is_int($session['granted_at']) || !is_int($session['last_at']) || !is_int($session['user_uid'])) // Odd values.
    {
        return 'damaged'; // Not trusted.
    }

    if ($session['mode'] === 'signin' && $session['user_uid'] <= 0) // A sign-in with no account.
    {
        return 'damaged'; // Not trusted.
    }

    if ($now <= 0 || $session['granted_at'] <= 0 || $session['granted_at'] > $now || $session['last_at'] > $now || $session['last_at'] < $session['granted_at']) // Times that cannot be right.
    {
        return 'clock'; // Not trusted.
    }

    if (($now - $session['last_at']) > G2ML_WIZARD_IDLE_SECONDS) // Unused for too long.
    {
        return 'expired'; // Ended.
    }

    if (($now - $session['granted_at']) > G2ML_WIZARD_MAX_SECONDS) // Open for too long altogether.
    {
        return 'too_long'; // Ended.
    }

    $fits = ($session['mode'] === $accessMode); // Came in the way the site offers now.

    // A new lock stops new sign-ins only: it must not put out somebody already in (D-137).
    if ($session['mode'] === 'signin' && $accessMode === 'unlock') // Signed in before the lock.
    {
        $fits = true; // Stays in.
    }

    // Came in with a recovery code while locked: the site works, locked again or not.
    if ($session['mode'] === 'unlocked' && ($accessMode === 'signin' || $accessMode === 'unlock')) // A working site.
    {
        $fits = true; // Stays in.
    }

    // Came in with a code to restore an administrator (#456): good while the site is installed, locked or not.
    if ($session['mode'] === 'restore' && ($accessMode === 'signin' || $accessMode === 'unlock' || $accessMode === 'recovery')) // An installed site.
    {
        $fits = true; // Stays in.
    }

    if ($fits !== true) // The site changed: for example the install finished, or the database came back.
    {
        return 'mode_changed'; // Ended; the person comes in the new way.
    }

    return ''; // Good.
}

/**
 * The empty record of wrong guesses.
 *
 * @param  string $key  The secret used to hash addresses.
 * @return array{key: string, failures: list<array{t: int, a: string, k: string}>, lockdown: int}
 */
function g2ml_wizardAttemptsEmpty(string $key): array
{
    return array('key' => $key, 'failures' => array(), 'lockdown' => 0); // Nothing counted, not locked.
}

/**
 * PURE. A record read from the file, checked; anything odd is null.
 *
 * @param  mixed $decoded  What json_decode() gave.
 * @return array<string, mixed>|null
 */
function g2ml_wizardAttemptsShape(mixed $decoded): ?array
{
    if (!is_array($decoded) || !isset($decoded['key'], $decoded['failures'], $decoded['lockdown'])) // Parts missing.
    {
        return null; // Not trusted.
    }

    if (!is_string($decoded['key']) || preg_match('/^[0-9a-f]{64}$/', $decoded['key']) !== 1 || !is_array($decoded['failures']) || !is_int($decoded['lockdown'])) // Odd parts.
    {
        return null; // Not trusted.
    }

    $failures = array(); // The entries that are well formed.

    foreach ($decoded['failures'] as $entry) // Each entry.
    {
        if (!is_array($entry) || !isset($entry['t'], $entry['a'], $entry['k']) || !is_int($entry['t']) || !is_string($entry['a']) || !is_string($entry['k'])) // A bad entry.
        {
            return null; // The whole record is not trusted.
        }

        $failures[] = array('t' => $entry['t'], 'a' => $entry['a'], 'k' => $entry['k']); // Kept.
    }

    return array('key' => $decoded['key'], 'failures' => $failures, 'lockdown' => $decoded['lockdown']); // Checked.
}

/**
 * PURE. What wrong guesses are counted against (D-137). An IPv4 address counts
 * as itself. An IPv6 address counts as its /64 block (its first 64 bits),
 * because one connection is normally given that whole block and could use a new
 * address for every guess. An IPv4 address written the IPv6 way
 * (::ffff:1.2.3.4) counts as the IPv4 address. Anything else is kept as given.
 *
 * @param  string $address  The address.
 * @return string
 */
function g2ml_wizardAddressNetwork(string $address): string
{
    $given = strtolower(trim($address)); // As sent.
    $text  = $given;                     // The part that is the address.
    $zone  = strpos($text, '%');         // A network card's name may follow a % sign.

    if ($zone !== false) // There is one.
    {
        $text = substr($text, 0, $zone); // Left off.
    }

    if (filter_var($text, FILTER_VALIDATE_IP) === false) // Not an address.
    {
        return $given; // Kept as given.
    }

    // https://www.php.net/manual/en/function.inet-pton.php
    $packed = inet_pton($text); // Its bytes: 4 for IPv4, 16 for IPv6.

    if (!is_string($packed)) // Could not be read.
    {
        return $given; // Kept as given.
    }

    if (strlen($packed) !== 16) // IPv4.
    {
        return (string) inet_ntop($packed); // Itself.
    }

    if (substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") // IPv4 written the IPv6 way.
    {
        return (string) inet_ntop(substr($packed, 12)); // The IPv4 address.
    }

    return (string) inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64'; // The block.
}

/**
 * PURE. The address as it is kept: a keyed hash, so the file holds no address.
 *
 * @param  string $key      The record's secret.
 * @param  string $address  The address.
 * @return string  32 hexadecimal characters.
 */
function g2ml_wizardAddressKey(string $key, string $address): string
{
    // https://www.php.net/manual/en/function.hash-hmac.php
    // The file does not show the address, but somebody holding this file, which also holds the key, could work it out.
    return substr(hash_hmac('sha256', g2ml_wizardAddressNetwork($address), $key), 0, 32); // Short enough.
}

/**
 * PURE. Forget old entries: wrong passwords after a day, because they count
 * towards the day's limit (#458), and wrong codes after an hour.
 *
 * An entry with a time later than $now is NOT forgotten (#408). Each request
 * reads the clock when it starts and then waits its turn for the file lock, so
 * a request that started a moment earlier can come second and find entries
 * written "in its future" by a request that read the clock a second later.
 * Forgetting those entries let them be lost when the record was saved again,
 * and so let more guesses through than the limit. Such an entry is counted as
 * made just now instead: it is never lost, and it still goes after the usual
 * time, so a clock that is put back never keeps anybody out for longer (D-137).
 *
 * @param  array<string, mixed> $record
 * @param  int                  $now
 * @return array<string, mixed>
 */
function g2ml_wizardAttemptsPrune(array $record, int $now): array
{
    $kept = array(); // Entries still counted.

    foreach ($record['failures'] as $entry) // Each entry.
    {
        // A time slightly ahead is an ordinary request that read the clock later
        // than this one, and is left as it is. Far ahead means the server's clock
        // was put back.
        if ($entry['t'] > ($now + G2ML_WIZARD_CLOCK_SLACK)) // The clock was put back.
        {
            $entry['t'] = $now; // Counted as made just now, never forgotten.
        }

        $window = G2ML_WIZARD_OVERALL_WINDOW; // Codes are kept for an hour.

        if ($entry['k'] === 'password') // Passwords count towards the day's limit too.
        {
            $window = G2ML_WIZARD_DAY_WINDOW; // Kept for a day.
        }

        if (($now - $entry['t']) <= $window) // Still recent enough.
        {
            $kept[] = $entry; // Kept.
        }
    }

    $record['failures'] = $kept; // The shorter list.

    return $record; // Pruned.
}

/**
 * PURE. Whether one more guess of a kind may be checked from an address. An
 * entry with a time later than $now counts as recent, for the reason given in
 * g2ml_wizardAttemptsPrune() (#408).
 *
 * @param  array<string, mixed> $record   The checked record.
 * @param  string               $address  The address's keyed hash.
 * @param  string               $kind     'password' or 'code'.
 * @param  int                  $now
 * @return string  'ok', 'address' (this address has had its share) or
 *                 'lockdown' (passwords only: the sign-in is locked).
 */
function g2ml_wizardAttemptsAllow(array $record, string $address, string $kind, int $now): string
{
    if ($kind === 'password' && $record['lockdown'] !== 0) // The sign-in is locked.
    {
        return 'lockdown'; // No password is checked.
    }

    $limit = G2ML_WIZARD_ADDRESS_CODES; // Codes by default.

    if ($kind === 'password') // Passwords have a lower limit.
    {
        $limit = G2ML_WIZARD_ADDRESS_PASSWORDS; // Five.
    }

    $count = 0; // Wrong guesses of this kind from this address, recently.

    foreach ($record['failures'] as $entry) // Each entry.
    {
        if ($entry['a'] !== $address || $entry['k'] !== $kind) // Another address, or the other kind.
        {
            continue; // Not counted here.
        }

        if ($entry['t'] > $now || ($now - $entry['t']) <= G2ML_WIZARD_ADDRESS_WINDOW) // Later than this request's clock, or within the 15 minutes.
        {
            $count = $count + 1; // One more.
        }
    }

    if ($count >= $limit) // This address has had its share.
    {
        return 'address'; // Wait.
    }

    return 'ok'; // May be checked.
}

/**
 * PURE. Record one wrong guess. Lock the sign-in when passwords from
 * everywhere reach the hourly limit or the daily one (#458). Each limit is
 * judged by the entries' times, and an entry dated later than $now counts as
 * made now. Wrong passwords stop being recorded once the sign-in is locked.
 * Wrong codes have no lock, so only the newest G2ML_WIZARD_STORED_CODES are
 * kept, and the file cannot grow without end. Dropping old ones refuses
 * nobody, so a stranger cannot use it to keep the owner out (D-137); a code
 * is far too long to guess either way.
 *
 * @param  array<string, mixed> $record
 * @param  string               $address  The address's keyed hash.
 * @param  string               $kind     'password' or 'code'.
 * @param  int                  $now
 * @return array<string, mixed>
 */
function g2ml_wizardAttemptsFail(array $record, string $address, string $kind, int $now): array
{
    $record = g2ml_wizardAttemptsPrune($record, $now); // Old entries first.

    $record['failures'][] = array('t' => $now, 'a' => $address, 'k' => $kind); // This one.

    if ($kind === 'code') // Codes have an overall limit on what is stored.
    {
        $spare = count(array_keys(array_column($record['failures'], 'k'), 'code', true)) - G2ML_WIZARD_STORED_CODES; // How many too many.

        foreach ($record['failures'] as $position => $entry) // Oldest first.
        {
            if ($spare <= 0) // Enough dropped.
            {
                break;
            }

            if ($entry['k'] === 'code') // Never a password: those count towards the lock.
            {
                unset($record['failures'][$position]); // Dropped.
                $spare = $spare - 1; // One fewer to go.
            }
        }

        $record['failures'] = array_values($record['failures']); // A plain list again.
    }

    if ($kind === 'password') // Passwords count towards the lock.
    {
        $hour = 0; // Wrong passwords from everywhere in the hour.
        $day  = 0; // And in the day.

        foreach ($record['failures'] as $entry) // Each entry.
        {
            if ($entry['k'] !== 'password') // Codes never lock.
            {
                continue; // Not counted here.
            }

            if ($entry['t'] > $now || ($now - $entry['t']) <= G2ML_WIZARD_OVERALL_WINDOW) // Later than this request's clock, or within the hour.
            {
                $hour = $hour + 1; // One more.
            }

            if ($entry['t'] > $now || ($now - $entry['t']) <= G2ML_WIZARD_DAY_WINDOW) // Later than this request's clock, or within the day.
            {
                $day = $day + 1; // One more.
            }
        }

        $reached = $hour >= G2ML_WIZARD_OVERALL_PASSWORDS || $day >= G2ML_WIZARD_DAY_PASSWORDS; // Either limit.

        if ($reached === true && $record['lockdown'] === 0) // A limit is reached.
        {
            $record['lockdown'] = $now; // Locked until a recovery code is typed.
        }
    }

    return $record; // Updated.
}

/**
 * PURE. Forget an address's wrong guesses of a kind (after a success).
 *
 * @param  array<string, mixed> $record
 * @param  string               $address
 * @param  string               $kind
 * @return array<string, mixed>
 */
function g2ml_wizardAttemptsClear(array $record, string $address, string $kind): array
{
    $kept = array(); // Entries still counted.

    foreach ($record['failures'] as $entry) // Each entry.
    {
        if ($entry['a'] !== $address || $entry['k'] !== $kind) // Not this address and kind.
        {
            $kept[] = $entry; // Kept.
        }
    }

    $record['failures'] = $kept; // The shorter list.

    return $record; // Updated.
}

/**
 * PURE. Lift the lock on the sign-in and forget every wrong password (after a
 * recovery code was typed correctly).
 *
 * @param  array<string, mixed> $record
 * @return array<string, mixed>
 */
function g2ml_wizardAttemptsLift(array $record): array
{
    $kept = array(); // Entries still counted.

    foreach ($record['failures'] as $entry) // Each entry.
    {
        if ($entry['k'] !== 'password') // Codes stay counted.
        {
            $kept[] = $entry; // Kept.
        }
    }

    $record['failures'] = $kept; // Without the passwords.
    $record['lockdown'] = 0;     // Not locked.

    return $record; // Updated.
}

// ============================================================================
// FILES (the codes and the count of wrong guesses)
// ============================================================================

/**
 * Write a new private file that must not exist yet. It is made only by this
 * account (never through a link another account planted), readable by this
 * account only.
 *
 * @param  string $path
 * @param  string $contents
 * @return bool  True when the file was made and fully written.
 */
function g2ml_wizardWriteNewFile(string $path, string $contents): bool
{
    $folder = dirname($path); // The folder it goes in.

    if (!is_dir($folder) || is_link($folder) || !is_writable($folder)) // Not a usable folder.
    {
        return false; // Not written.
    }

    $oldMask = umask(0077); // New files readable by this account only.

    // 'x' makes the file and fails if anything (even a link) is already there.
    // https://www.php.net/manual/en/function.fopen.php
    $handle = @fopen($path, 'x'); // Make it.

    umask($oldMask); // Back to how it was.

    if ($handle === false) // Something is already there, or it could not be made.
    {
        return false; // Not written.
    }

    $written = @fwrite($handle, $contents); // Write it (a full disk is handled below, not shown).
    $flushed = fflush($handle);             // Hand it to the system.

    // https://www.php.net/manual/en/function.fsync.php
    if ($flushed === true && function_exists('fsync')) // The host allows it.
    {
        $flushed = @fsync($handle); // Some disks only say they are full here.
    }

    $closed = fclose($handle); // Done with it.
    @chmod($path, 0600);       // Private, even where umask is ignored.

    if ($written !== strlen($contents) || $flushed !== true || $closed !== true) // Not all of it.
    {
        @unlink($path); // A half-written code is worthless.
        return false;   // Not written.
    }

    return true; // Written.
}

/**
 * Read a small private file. A link, a folder or anything unreadable gives null.
 *
 * @param  string $path
 * @return string|null
 */
function g2ml_wizardReadFile(string $path): ?string
{
    if (is_link($path) || !is_file($path) || !is_readable($path)) // Not a plain readable file.
    {
        return null; // Not read.
    }

    $contents = @file_get_contents($path, false, null, 0, 65536); // Small files only.

    if (!is_string($contents)) // Could not be read.
    {
        return null; // Not read.
    }

    return $contents; // Read.
}

/**
 * PURE. Whether a typed code has the shape of a code: 64 hexadecimal
 * characters (spaces around it are forgiven).
 *
 * @param  mixed $code
 * @return bool
 */
function g2ml_wizardCodeShapeOk(mixed $code): bool
{
    if (!is_string($code)) // Not text.
    {
        return false; // Not a code.
    }

    return (preg_match('/^[0-9a-f]{64}$/', strtolower(trim($code))) === 1); // 32 random bytes written in hexadecimal.
}

/**
 * Make sure the install code file exists, making it when it does not. Only
 * called while the site offers the install way in.
 *
 * @param  string $tokenFile  web/_auth_keys/.install_token
 * @return bool  True when a usable code is there.
 */
function g2ml_wizardInstallTokenEnsure(string $tokenFile): bool
{
    if (!file_exists($tokenFile) && !is_link($tokenFile)) // No code yet.
    {
        // https://www.php.net/manual/en/function.random-bytes.php
        g2ml_wizardWriteNewFile($tokenFile, bin2hex(random_bytes(32))); // Make one (a second request making it at the same moment is fine).
    }

    $contents = g2ml_wizardReadFile($tokenFile); // Read it back.

    return ($contents !== null && g2ml_wizardCodeShapeOk($contents) === true); // Usable.
}

/**
 * Whether a typed code matches the install code. Never makes the file.
 *
 * @param  string $tokenFile
 * @param  mixed  $typed
 * @return bool
 */
function g2ml_wizardInstallTokenMatches(string $tokenFile, mixed $typed): bool
{
    if (g2ml_wizardCodeShapeOk($typed) === false) // Not even the shape of a code.
    {
        return false; // No.
    }

    $contents = g2ml_wizardReadFile($tokenFile); // The code on the server.

    if ($contents === null || g2ml_wizardCodeShapeOk($contents) === false) // No usable code.
    {
        return false; // No.
    }

    // https://www.php.net/manual/en/function.hash-equals.php
    return hash_equals(strtolower(trim($contents)), strtolower(trim((string) $typed))); // Compared in constant time.
}

/**
 * PURE. A recovery code file's contents, checked: the code and when it was
 * made, or null.
 *
 * @param  string|null $contents
 * @return array{code: string, made: int}|null
 */
function g2ml_wizardRecoveryParse(?string $contents): ?array
{
    if ($contents === null) // No file.
    {
        return null; // Nothing.
    }

    $decoded = json_decode($contents, true); // The file is a small JSON object.

    if (!is_array($decoded) || !isset($decoded['code'], $decoded['made']) || !is_string($decoded['code']) || !is_int($decoded['made'])) // Odd.
    {
        return null; // Not trusted.
    }

    if (g2ml_wizardCodeShapeOk($decoded['code']) === false) // Not a code.
    {
        return null; // Not trusted.
    }

    return array('code' => strtolower($decoded['code']), 'made' => $decoded['made']); // Checked.
}

/**
 * PURE. Whether a recovery code made at a time still works at another.
 *
 * @param  int $made
 * @param  int $now
 * @return bool
 */
function g2ml_wizardRecoveryFresh(int $made, int $now): bool
{
    return ($made > 0 && $made <= $now && ($now - $made) <= G2ML_WIZARD_RECOVERY_SECONDS); // Not from the future, not too old.
}

/**
 * Make a recovery code, unless a working one already exists (so nobody can
 * keep replacing it while the owner is reading it).
 *
 * @param  string $tokenFile  web/_auth_keys/.setup_recovery_token
 * @param  int    $now
 * @return string  'made', 'exists' or 'failed'.
 */
function g2ml_wizardRecoveryMake(string $tokenFile, int $now): string
{
    if (is_link($tokenFile)) // Somebody planted a link.
    {
        return 'failed'; // Never followed.
    }

    $current = g2ml_wizardRecoveryParse(g2ml_wizardReadFile($tokenFile)); // The code there now.

    if ($current !== null && g2ml_wizardRecoveryFresh($current['made'], $now) === true) // Still working.
    {
        return 'exists'; // Left alone.
    }

    if (file_exists($tokenFile)) // An old, used or damaged code.
    {
        if (@unlink($tokenFile) !== true) // Could not be removed.
        {
            return 'failed'; // Nothing new made.
        }
    }

    $contents = json_encode(array('code' => bin2hex(random_bytes(32)), 'made' => $now)); // A new code.

    if (!is_string($contents) || g2ml_wizardWriteNewFile($tokenFile, $contents . "\n") !== true) // Not written.
    {
        return 'failed'; // Nothing usable.
    }

    return 'made'; // Ready to be read off the server.
}

/**
 * Use a recovery code: it must match and be fresh, and it works once. The
 * file is first renamed to a name only this request knows, so two requests
 * with the same code cannot both succeed. A wrong guess leaves the code in
 * place, so guessing cannot destroy it.
 *
 * @param  string $tokenFile
 * @param  mixed  $typed
 * @param  int    $now
 * @return bool
 */
function g2ml_wizardRecoveryUse(string $tokenFile, mixed $typed, int $now): bool
{
    if (g2ml_wizardCodeShapeOk($typed) === false) // Not the shape of a code.
    {
        return false; // No.
    }

    $current = g2ml_wizardRecoveryParse(g2ml_wizardReadFile($tokenFile)); // The code on the server.

    if ($current === null || g2ml_wizardRecoveryFresh($current['made'], $now) === false) // No working code.
    {
        return false; // No.
    }

    if (hash_equals($current['code'], strtolower(trim((string) $typed))) === false) // Wrong code.
    {
        return false; // No, and the code stays.
    }

    $claimed = $tokenFile . '.used-' . bin2hex(random_bytes(8)); // A name only this request knows.

    // https://www.php.net/manual/en/function.rename.php
    if (@rename($tokenFile, $claimed) !== true) // Another request took it first, or it cannot be moved.
    {
        return false; // No.
    }

    $taken = g2ml_wizardRecoveryParse(g2ml_wizardReadFile($claimed)); // What was taken.
    @unlink($claimed); // Used once: gone.

    if ($taken === null || hash_equals($taken['code'], $current['code']) === false) // A different code was swapped in meanwhile.
    {
        return false; // No.
    }

    return true; // Used.
}

/**
 * Put new contents in a file's place in one step: write a temporary file beside
 * it, then rename that over it. Anybody reading sees the whole old file or the
 * whole new one. If the writing fails (a full disk), the old file is untouched.
 * https://www.php.net/manual/en/function.rename.php
 *
 * @param  string $file
 * @param  string $contents
 * @return bool  True when the file now holds the new contents.
 */
function g2ml_wizardReplaceFile(string $file, string $contents): bool
{
    $temporary = $file . '.tmp-' . bin2hex(random_bytes(8)); // A name only this request knows.

    if (g2ml_wizardWriteNewFile($temporary, $contents) !== true) // Not written whole (nothing is left behind).
    {
        return false; // The old file stays.
    }

    if (@rename($temporary, $file) !== true) // Could not be put in place.
    {
        @unlink($temporary); // Not left lying about.
        return false;        // The old file stays.
    }

    return true; // Replaced.
}

/**
 * Read and change the record of wrong guesses. A missing file starts empty. A
 * damaged file LOCKS the sign-in (fail closed: nobody can tell how many guesses
 * it held).
 *
 * Changes are made one request at a time, under an exclusive lock on a second,
 * empty file (<file>.lock). The lock cannot be on the record itself, because
 * each change replaces the record with a new file. Only reading needs no lock
 * and writes nothing, unless the record is missing or damaged.
 *
 * @param  string        $file    web/_auth_keys/.setup_attempts
 * @param  callable|null $change  Given the record, gives the record to save;
 *                                null only reads.
 * @param  int           $now
 * @return array<string, mixed>|null  The record after the change, or null when
 *                                    the file cannot be used (which refuses).
 */
function g2ml_wizardAttemptsUpdate(string $file, ?callable $change, int $now): ?array
{
    $folder   = dirname($file);   // Its folder.
    $lockFile = $file . '.lock';  // What one request at a time holds.

    if (is_link($file) || is_link($lockFile) || !is_dir($folder) || is_link($folder)) // A planted link, or no folder.
    {
        return null; // Not used.
    }

    clearstatcache(true, $file); // Another request may just have replaced it.

    if ($change === null && is_file($file)) // Only reading: no lock is needed, because the file is always whole.
    {
        $contents = @file_get_contents($file); // All of it.

        if (is_string($contents)) // Read.
        {
            $record = g2ml_wizardAttemptsShape(json_decode($contents, true)); // Checked.

            if ($record !== null) // Good.
            {
                return g2ml_wizardAttemptsPrune($record, $now); // Old entries left out; nothing written.
            }
        }
    }

    if (!file_exists($lockFile)) // First use.
    {
        g2ml_wizardWriteNewFile($lockFile, ''); // Made (a second request making it at the same moment is fine).
    }

    $handle = @fopen($lockFile, 'r+'); // Open it.

    if ($handle === false) // Not usable.
    {
        return null; // Refuses.
    }

    // https://www.php.net/manual/en/function.flock.php
    if (flock($handle, LOCK_EX) !== true) // One request at a time.
    {
        fclose($handle); // Done.
        return null;     // Refuses.
    }

    $record = g2ml_wizardAttemptsUpdateLocked($file, $change, $now); // The work.

    flock($handle, LOCK_UN); // Let the next request in.
    fclose($handle);         // Done.

    return $record; // The record now, or null.
}

/**
 * The work of g2ml_wizardAttemptsUpdate(), for the one request holding the lock.
 *
 * @param  string        $file
 * @param  callable|null $change
 * @param  int           $now
 * @return array<string, mixed>|null
 */
function g2ml_wizardAttemptsUpdateLocked(string $file, ?callable $change, int $now): ?array
{
    clearstatcache(true, $file); // It may have changed while this request waited.

    if (is_link($file)) // A planted link.
    {
        return null; // Never followed.
    }

    $save = false; // Whether the file must be written.

    if (!file_exists($file)) // First use.
    {
        $record = g2ml_wizardAttemptsEmpty(bin2hex(random_bytes(32))); // A new record with its own secret.
        $save   = true; // Kept, so the next request uses the same secret.
    }
    else
    {
        if (!is_file($file)) // A folder or something else in its place.
        {
            return null; // Refuses.
        }

        $contents = @file_get_contents($file); // All of it.

        if (!is_string($contents)) // Could not be read.
        {
            return null; // Refuses.
        }

        $record = g2ml_wizardAttemptsShape(json_decode($contents, true)); // Checked.

        if ($record === null) // Damaged: nobody can tell what it held.
        {
            $record = g2ml_wizardAttemptsEmpty(bin2hex(random_bytes(32))); // Start again...
            $record['lockdown'] = $now; // ...locked until a recovery code is typed.
            $save = true; // Kept.
            g2ml_serverLog('[Go2My.Link] WARNING: the setup wizard\'s record of wrong guesses was damaged; its sign-in is locked until a recovery code is used.'); // Said in the server's log.
        }
    }

    $pruned = g2ml_wizardAttemptsPrune($record, $now); // Old entries forgotten.

    // Kept even when this request changes nothing else: otherwise an address at
    // its limit would have its entries reset to "now" on every try, and never age.
    if ($pruned !== $record) // Something was forgotten or reset.
    {
        $save = true; // Written back.
    }

    $record = $pruned; // Use the pruned record.

    if ($change !== null) // A change was asked for.
    {
        $changed = $change($record); // Make it.

        if (is_array($changed) && $changed !== $record) // Something is different.
        {
            $record = $changed; // Use it.
            $save   = true;     // And keep it.
        }
    }

    if ($save === true) // Something to write.
    {
        $encoded = json_encode($record); // Written out.

        if (!is_string($encoded) || g2ml_wizardReplaceFile($file, $encoded) !== true) // Not saved.
        {
            return null; // A change that was not saved cannot be trusted: refuses.
        }
    }

    return $record; // The record now.
}

/**
 * Count a guess BEFORE it is checked, under the file lock, so that many
 * requests sent at the same moment cannot get more guesses than the limit.
 * A guess that turns out right is forgotten afterwards with
 * g2ml_wizardAttemptsClear().
 *
 * @param  string $file     web/_auth_keys/.setup_attempts
 * @param  string $address  The address's keyed hash.
 * @param  string $kind     'password' or 'code'.
 * @param  int    $now
 * @return string  'ok' (counted; check it), 'address', 'lockdown' or 'error'
 *                 (the record could not be used: refuse).
 */
function g2ml_wizardAttemptsReserve(string $file, string $address, string $kind, int $now): string
{
    $verdict = 'error'; // Until the record says otherwise.

    $record = g2ml_wizardAttemptsUpdate($file, function (array $record) use ($address, $kind, $now, &$verdict): array // Under the file lock.
    {
        $verdict = g2ml_wizardAttemptsAllow($record, $address, $kind, $now); // May it be checked?

        if ($verdict === 'ok') // Yes.
        {
            return g2ml_wizardAttemptsFail($record, $address, $kind, $now); // Counted now, as if wrong.
        }

        return $record; // Unchanged.
    }, $now);

    if ($record === null) // Not saved.
    {
        return 'error'; // Refuse.
    }

    return $verdict; // The answer.
}

// ============================================================================
// THE DATABASE
// ============================================================================

/**
 * Read the database details from the credentials file, without connecting.
 *
 * @param  string $credsFile  web/_auth_keys/auth_creds.php
 * @return array{state: string, host: string, user: string, password: string, name: string, port: int}
 *         state: 'none' (no file), 'unreadable' or 'ready'.
 */
function g2ml_wizardCredentials(string $credsFile): array
{
    $answer = array('state' => 'none', 'host' => '', 'user' => '', 'password' => '', 'name' => '', 'port' => 3306); // Nothing yet.

    if (!file_exists($credsFile) && !is_link($credsFile)) // No credentials file: nothing installed.
    {
        return $answer; // 'none'.
    }

    $answer['state'] = 'unreadable'; // Until it is read.

    if (is_link($credsFile) || !is_file($credsFile) || !is_readable($credsFile)) // Not a plain readable file.
    {
        return $answer; // Unreadable.
    }

    try
    {
        require_once $credsFile; // Defines the DB_ constants.
    }
    catch (\Throwable $problem)
    {
        return $answer; // A file that does not load is unreadable (the reason is not shown).
    }

    foreach (array('DB_HOST', 'DB_USER', 'DB_PASS', 'DB_NAME') as $name) // Each one needed.
    {
        if (!defined($name) || !is_string(constant($name))) // Missing.
        {
            return $answer; // Unreadable.
        }
    }

    $answer['host']     = (string) constant('DB_HOST'); // The server.
    $answer['user']     = (string) constant('DB_USER'); // The user.
    $answer['password'] = (string) constant('DB_PASS'); // The password.
    $answer['name']     = (string) constant('DB_NAME'); // The database.

    if (defined('DB_PORT') && is_int(constant('DB_PORT'))) // A port is given.
    {
        $answer['port'] = (int) constant('DB_PORT'); // Use it.
    }

    if ($answer['host'] === '' || $answer['name'] === '') // Not enough to connect.
    {
        return $answer; // Unreadable.
    }

    $answer['state'] = 'ready'; // Read.

    return $answer; // The details.
}

/**
 * Open a connection to the site's database for the access check, and set it
 * up the way the check expects: UTF-8 text and the UTC time zone. Errors are
 * never shown.
 *
 * @param  array<string, mixed> $creds  From g2ml_wizardCredentials() (or a test).
 * @return mysqli|null
 */
function g2ml_wizardConnect(#[\SensitiveParameter] array $creds): ?mysqli
{
    if (!isset($creds['state']) || $creds['state'] !== 'ready') // Nothing to connect with.
    {
        return null; // No connection.
    }

    // The reporting mode is shared by the whole request: saved here and put back before returning, so
    // nothing else that runs later in the same request is changed by this connection.
    // https://www.php.net/manual/en/class.mysqli-driver.php
    $driver    = new mysqli_driver();   // The request-wide settings.
    $savedMode = $driver->report_mode;  // As they were.

    mysqli_report(MYSQLI_REPORT_OFF); // Answers, not exceptions or warnings on screen, while connecting.

    $link = g2ml_wizardConnectQuietly($creds); // Connect and set up.

    mysqli_report($savedMode); // Put back.

    return $link; // Ready, or null.
}

/**
 * The work of g2ml_wizardConnect(), with errors reported quietly.
 *
 * @param  array<string, mixed> $creds
 * @return mysqli|null
 */
function g2ml_wizardConnectQuietly(#[\SensitiveParameter] array $creds): ?mysqli
{
    $link = mysqli_init(); // A connection object.

    if (!($link instanceof mysqli)) // Could not be made.
    {
        return null; // No connection.
    }

    $link->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5); // Do not hang the page for long.

    $socket = null; // A socket path, for tests only.

    if (isset($creds['socket']) && is_string($creds['socket']) && $creds['socket'] !== '') // Given.
    {
        $socket = $creds['socket']; // Use it.
    }

    // https://www.php.net/manual/en/mysqli.real-connect.php
    $connected = @$link->real_connect((string) $creds['host'], (string) $creds['user'], (string) $creds['password'], (string) $creds['name'], (int) $creds['port'], $socket); // Connect.

    if ($connected !== true) // Refused or unreachable.
    {
        return null; // No connection (the reason is not shown).
    }

    if ($link->set_charset('utf8mb4') !== true || $link->query("SET time_zone = '+00:00'") !== true) // Not set up.
    {
        $link->close(); // Not used.
        return null;    // No connection.
    }

    return $link; // Ready.
}

/**
 * Read one whole number with a fixed statement. null when it fails.
 *
 * @param  mysqli $db
 * @param  string $sql
 * @return int|null
 */
function g2ml_wizardCount(mysqli $db, string $sql): ?int
{
    try
    {
        $result = $db->query($sql); // Ask.
    }
    catch (\Throwable $problem)
    {
        return null; // Failed.
    }

    if (!($result instanceof mysqli_result)) // Failed.
    {
        return null; // Not known.
    }

    $row = $result->fetch_row(); // The one row.
    $result->free();             // Done.

    if (!is_array($row) || !isset($row[0])) // No answer.
    {
        return null; // Not known.
    }

    return (int) $row[0]; // The number.
}

/**
 * The SQL for "an erased account", from the outside of the row: an erased
 * account has no password and a name starting "[erased-" (as the gate and
 * the erasure code say).
 *
 * @param  string $alias  The table's alias.
 * @return string
 */
function g2ml_wizardErasedSQL(string $alias): string
{
    return "(`" . $alias . "`.`passwordHash` = '' OR `" . $alias . "`.`username` LIKE '[erased-%')"; // Erased.
}

/**
 * Read the accounts facts g2ml_wizardAccessMode() needs. Reads only. A number
 * that could not be read is null, which never lets anybody in.
 *
 * @param  mysqli $db
 * @return array{accounts: int|null, admins_any: int|null, admins_usable: int|null, other_rows: int|null}
 */
function g2ml_wizardDatabaseFacts(mysqli $db): array
{
    $facts = array('accounts' => null, 'admins_any' => null, 'admins_usable' => null, 'other_rows' => null); // Nothing known.

    $usersTable = g2ml_wizardCount($db, "SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblUsers'"); // Is the accounts table there?

    if ($usersTable === null) // Could not be asked.
    {
        return $facts; // Nothing known.
    }

    if ($usersTable === 0) // No accounts table: nothing installed in it yet.
    {
        return array('accounts' => 0, 'admins_any' => 0, 'admins_usable' => 0, 'other_rows' => 0); // Empty.
    }

    $facts['accounts'] = g2ml_wizardCount($db, 'SELECT COUNT(*) FROM `tblUsers`'); // How many rows.

    if ($facts['accounts'] === 0) // An empty accounts table: half installed.
    {
        return array('accounts' => 0, 'admins_any' => 0, 'admins_usable' => 0, 'other_rows' => 0); // Nobody.
    }

    if ($facts['accounts'] === null) // Could not be read.
    {
        return $facts; // Nothing known.
    }

    $role = g2ml_effectiveRoleSQL('u'); // The role in effect now, not the stored one (#382).

    $facts['admins_any'] = g2ml_wizardCount($db, 'SELECT COUNT(*) FROM `tblUsers` AS `u` WHERE ' . $role . " = 'GlobalAdmin'"); // Every global administrator.

    // Global administrators who could sign in to the wizard: switched on, not suspended, not erased, without two-step sign-in and without a forced password change (the wizard refuses those two, so
    // counting them would hide the recovery route from a site whose only administrator is one of them).
    $facts['admins_usable'] = g2ml_wizardCount($db, 'SELECT COUNT(*) FROM `tblUsers` AS `u` WHERE ' . $role . " = 'GlobalAdmin' AND `u`.`isActive` = 1 AND `u`.`isSuspended` = 0 AND NOT " . g2ml_wizardErasedSQL('u') . ' AND `u`.`twoFactorEnabled` = 0 AND `u`.`forcePasswordReset` = 0'); // Usable ones.

    $mapTable = g2ml_wizardCount($db, "SELECT COUNT(*) FROM `information_schema`.`TABLES` WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'tblLegacyImportMap'"); // The import's record table?

    if ($mapTable === null) // Could not be asked.
    {
        return $facts; // other_rows stays unknown.
    }

    $otherSql = 'SELECT COUNT(*) FROM `tblUsers` AS `u` WHERE ' . $role . " <> 'GlobalAdmin'"; // Accounts that are not global administrators...

    if ($mapTable > 0) // ...and, where the import ran, not brought in by it (exact matches, as the gate counts them).
    {
        $otherSql .= " AND NOT EXISTS (SELECT 1 FROM `tblLegacyImportMap` AS `m` WHERE `m`.`legacyTable` = 'tblCustomers' COLLATE utf8mb4_bin AND `m`.`newKey` = CAST(`u`.`userUID` AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_bin)"; // Imported rows are left out.
    }

    $facts['other_rows'] = g2ml_wizardCount($db, $otherSql); // How many.

    return $facts; // What is known.
}

/**
 * Read an account's facts for the wizard's sign-in, and check a typed
 * password. An unknown account takes about as long as a real one. Reads only.
 *
 * @param  mysqli $db
 * @param  string $login     A user name or e-mail address ('' when $userUID is given).
 * @param  string $password  The typed password ('' when only re-checking).
 * @param  int    $userUID   The signed-in account, when re-checking (0 otherwise).
 * @return array<string, mixed>  Keys for g2ml_wizardSignInDecide(), plus
 *         'user_uid' and 'username'. 'error' is true when the database failed.
 */
function g2ml_wizardAccountFacts(mysqli $db, string $login, #[\SensitiveParameter] string $password, int $userUID = 0): array
{
    $facts = array('found' => false, 'password_ok' => false, 'user_uid' => 0, 'username' => '', 'error' => false); // Nobody yet.

    $sql = 'SELECT `u`.`userUID`, `u`.`username`, `u`.`passwordHash`, `u`.`isActive`, `u`.`isSuspended`, `u`.`twoFactorEnabled`, `u`.`forcePasswordReset`, ' // The account's facts...
        . g2ml_effectiveRoleSQL('u') . ' AS `effectiveRole`, ' // ...its role now...
        . g2ml_wizardErasedSQL('u') . ' AS `erased` FROM `tblUsers` AS `u` WHERE '; // The facts the decision needs.

    $types  = ''; // The kinds of the values.
    $values = array(); // The values.

    if ($userUID > 0) // Re-checking a signed-in account.
    {
        $sql   .= '`u`.`userUID` = ? LIMIT 2'; // By number.
        $types  = 'i';                       // A number.
        $values = array($userUID);           // The account.
    }
    else // Signing in: by user name or e-mail address.
    {
        $sql   .= '(`u`.`username` = ? OR `u`.`email` = ?) LIMIT 2'; // Two rows would be ambiguous.
        $types  = 'ss';                                              // Two pieces of text.
        $values = array(trim($login), strtolower(trim($login)));     // E-mail addresses are kept in lower case.
    }

    $rows = array(); // What was found.

    try
    {
        $statement = $db->prepare($sql); // Prepared, never pasted together with typed text.

        if (!($statement instanceof mysqli_stmt)) // Could not be prepared (for example a missing column).
        {
            $facts['error'] = true; // The database failed.
        }
        else
        {
            $statement->bind_param($types, ...$values); // The values.

            if ($statement->execute() === true) // Asked.
            {
                $result = $statement->get_result(); // The rows.

                if ($result instanceof mysqli_result) // Read.
                {
                    while (true) // Each row.
                    {
                        $row = $result->fetch_assoc(); // The next one.

                        if (!is_array($row)) // No more.
                        {
                            break; // Stop.
                        }

                        $rows[] = $row; // Kept.
                    }

                    $result->free(); // Done.
                }
                else
                {
                    $facts['error'] = true; // The database failed.
                }
            }
            else
            {
                $facts['error'] = true; // The database failed.
            }

            $statement->close(); // Done.
        }
    }
    catch (\Throwable $problem)
    {
        $facts['error'] = true; // The database failed (the reason is not shown).
        $rows = array();        // Nothing trusted.
    }

    $hash = G2ML_OLD_IMPORT_DUMMY_HASH; // A hash that matches nothing, so a missing account takes as long.

    if ($facts['error'] === false && count($rows) === 1) // Exactly one account.
    {
        $account = $rows[0]; // It.

        $facts['found']                = true;                                              // Found.
        $facts['user_uid']             = (int) $account['userUID'];                         // Its number.
        $facts['username']             = (string) $account['username'];                     // Its name, for the page.
        $facts['is_global_admin']      = ((string) $account['effectiveRole'] === 'GlobalAdmin'); // A global administrator now.
        $facts['is_active']            = ((int) $account['isActive'] === 1);                // Switched on.
        $facts['is_suspended']         = ((int) $account['isSuspended'] === 1);             // Suspended.
        $facts['is_erased']            = ((int) $account['erased'] === 1);                  // Erased.
        $facts['two_factor_on']        = ((int) $account['twoFactorEnabled'] === 1);        // Uses two-step sign-in.
        $facts['must_change_password'] = ((int) $account['forcePasswordReset'] === 1);      // Must change the password first.

        if ($facts['is_erased'] === false) // An erased account has no password to check.
        {
            $hash = (string) $account['passwordHash']; // The real hash.
        }
    }

    if ($password !== '') // A password was typed: always checked, found or not.
    {
        $matches = g2ml_verifyPassword($password, $hash); // Argon2id (or bcrypt for older hashes).

        if ($matches === true && $facts['found'] === true && $hash !== G2ML_OLD_IMPORT_DUMMY_HASH) // A real match.
        {
            $facts['password_ok'] = true; // Matched.
        }
    }

    return $facts; // The facts.
}

// ============================================================================
// THE WIZARD'S OWN SESSION
// ============================================================================

/**
 * Delete the wizard's session files that have not been used for longer than a
 * session lasts. Every visitor gets one, and many hosts never clear a folder of
 * the site's own, so they would pile up for ever. The asking browser's own file
 * is left, so that its request can say the session has ended.
 *
 * @param  string $folder  web/_sessions/setup
 * @param  int    $now
 * @param  string $keepId  The asking browser's session number ('' for none).
 * @return void
 */
function g2ml_wizardSessionSweep(string $folder, int $now, string $keepId = ''): void
{
    if (!is_dir($folder) || is_link($folder)) // No folder of our own.
    {
        return; // Nothing to do.
    }

    $entries = @scandir($folder); // What is in it.

    if (!is_array($entries)) // Could not be listed.
    {
        return; // Left for another time.
    }

    foreach ($entries as $entry) // Each one.
    {
        if (preg_match('/^(sess_[A-Za-z0-9,-]+|run_[0-9a-f]{64})$/', $entry) !== 1 || $entry === 'sess_' . $keepId) // Not a session or kept-run file, or the asker's own session.
        {
            continue; // Left.
        }

        $path = $folder . DIRECTORY_SEPARATOR . $entry; // Where it is.

        if (is_link($path) || !is_file($path)) // Not a plain file.
        {
            continue; // Left.
        }

        $used = @filemtime($path); // When it was last written.

        if (is_int($used) && ($now - $used) > G2ML_WIZARD_IDLE_SECONDS) // Run out.
        {
            @unlink($path); // Gone (another request may have removed it first).
        }
    }
}

/**
 * Start the wizard's own session: its own cookie, only for /setup/, HTTPS
 * only, hidden from scripts, never sent from another site, and stored in the
 * copy's own folder where the host allows it.
 *
 * @param  string $sessionFolder  web/_sessions/setup
 * @param  bool   $secure         Send the cookie over HTTPS only.
 * @return bool  True when the session started.
 */
function g2ml_wizardSessionStart(string $sessionFolder, bool $secure): bool
{
    if (session_status() === PHP_SESSION_ACTIVE) // Already started.
    {
        return true; // Nothing to do.
    }

    if (function_exists('ini_set')) // The host lets the code change settings.
    {
        ini_set('session.use_strict_mode', '1');       // Refuse session numbers the server did not make.
        ini_set('session.use_only_cookies', '1');      // Never a number in the address.
        ini_set('session.use_trans_sid', '0');         // Never add it to links.
        ini_set('session.gc_maxlifetime', (string) G2ML_WIZARD_IDLE_SECONDS); // Forgotten after 30 idle minutes.

        if (!is_dir($sessionFolder) && !is_link($sessionFolder)) // No folder yet.
        {
            @mkdir($sessionFolder, 0700, true); // Made, private.
        }

        if (is_dir($sessionFolder) && !is_link($sessionFolder) && is_writable($sessionFolder)) // A private folder that works.
        {
            ini_set('session.save_path', $sessionFolder); // Kept there, away from other accounts on the server.

            $ownId = ''; // This browser's session number.

            if (isset($_COOKIE[G2ML_WIZARD_COOKIE]) && is_string($_COOKIE[G2ML_WIZARD_COOKIE])) // Sent.
            {
                $ownId = $_COOKIE[G2ML_WIZARD_COOKIE]; // Read it.
            }

            g2ml_wizardSessionSweep($sessionFolder, time(), $ownId); // PHP may never clear this folder itself.
        }
    }

    session_name(G2ML_WIZARD_COOKIE); // Its own cookie.

    // https://www.php.net/manual/en/function.session-set-cookie-params.php
    session_set_cookie_params(array( // The cookie's rules.
        'lifetime' => 0,          // Ends when the browser closes.
        'path'     => '/setup/',  // Sent to the wizard only.
        'secure'   => $secure,    // HTTPS only.
        'httponly' => true,       // Not readable by scripts.
        'samesite' => 'Strict',   // Never sent from another site.
    ));

    return (@session_start() === true); // Started.
}

/**
 * The session's CSRF code, made when missing.
 *
 * @return string
 */
function g2ml_wizardCsrfToken(): string
{
    if (!isset($_SESSION['g2ml_wizard_csrf']) || !is_string($_SESSION['g2ml_wizard_csrf']) || strlen($_SESSION['g2ml_wizard_csrf']) !== 64) // None yet.
    {
        $_SESSION['g2ml_wizard_csrf'] = bin2hex(random_bytes(32)); // A new one.
    }

    return $_SESSION['g2ml_wizard_csrf']; // The code.
}

/**
 * Whether a posted CSRF code matches the session's.
 *
 * @param  mixed $posted
 * @return bool
 */
function g2ml_wizardCsrfOk(mixed $posted): bool
{
    if (!is_string($posted) || $posted === '') // Nothing posted.
    {
        return false; // No.
    }

    if (!isset($_SESSION['g2ml_wizard_csrf']) || !is_string($_SESSION['g2ml_wizard_csrf']) || strlen($_SESSION['g2ml_wizard_csrf']) !== 64) // No code in the session.
    {
        return false; // No.
    }

    return hash_equals($_SESSION['g2ml_wizard_csrf'], $posted); // Compared in constant time.
}

/**
 * PURE. Whether a posted form came from this site: a browser that sends an
 * Origin header must name the same host.
 *
 * @param  array<string, mixed> $server
 * @return bool
 */
function g2ml_wizardOriginOk(array $server): bool
{
    if (!isset($server['HTTP_ORIGIN'])) // Older browsers do not always send it; the CSRF code still protects.
    {
        return true; // Not refused for that alone.
    }

    if (!is_string($server['HTTP_ORIGIN']) || !isset($server['HTTP_HOST']) || !is_string($server['HTTP_HOST'])) // Odd.
    {
        return false; // Refused.
    }

    $origin = parse_url($server['HTTP_ORIGIN']); // Its parts.

    if (!is_array($origin) || !isset($origin['host'])) // Not an address ("null" from a sandbox, for example).
    {
        return false; // Refused.
    }

    $originHost = strtolower($origin['host']); // The host it names.

    if (isset($origin['port'])) // With a port.
    {
        $originHost .= ':' . (string) $origin['port']; // Kept with it.
    }

    return ($originHost === strtolower($server['HTTP_HOST'])); // The same host as this page.
}

/**
 * Give the person a wizard session. The session number is replaced first, so
 * a number planted before (session fixation) is worthless, and the CSRF code
 * is replaced too.
 *
 * @param  string $mode      'install', 'signin', 'recovery', 'unlocked' or 'restore'.
 * @param  int    $userUID   The account (signin only; 0 otherwise).
 * @param  string $username  The account's name, for the page.
 * @param  int    $now
 * $keepOld keeps the session from before, as it was. Only the first
 * administrator's form uses it: a second press of that button still carries
 * the old cookie, and must find its form code. The old session holds only the
 * install grant, which stops working as soon as an administrator exists.
 *
 * @return bool
 */
function g2ml_wizardGrant(string $mode, int $userUID, string $username, int $now, bool $keepOld = false): bool
{
    if (!in_array($mode, g2ml_wizardSessionModes(), true)) // Not a mode a session can have.
    {
        return false; // Nothing granted.
    }

    if (session_regenerate_id($keepOld === false) !== true) // A new session number; the old one is thrown away unless the caller needs it.
    {
        return false; // Nothing granted.
    }

    $_SESSION = array(); // Nothing carried over.

    $typedAt = 0; // When a password was typed.

    if ($mode === 'signin') // A sign-in is a password typed just now (D-135).
    {
        $typedAt = $now; // Now.
    }

    $_SESSION[G2ML_WIZARD_SESSION_KEY] = array( // The grant.
        'mode'              => $mode,     // The way in.
        'user_uid'          => $userUID,  // The account (signin only).
        'username'          => $username, // Its name, for the page.
        'granted_at'        => $now,      // When.
        'last_at'           => $now,      // The last action.
        'password_typed_at' => $typedAt,  // For the old-data import's gate.
    ); // The grant.

    g2ml_wizardCsrfToken(); // A new CSRF code.

    return true; // Granted.
}

/**
 * End the wizard session: forget everything and replace the number.
 *
 * @return void
 */
function g2ml_wizardSignOut(): void
{
    $_SESSION = array(); // Forget everything.

    if (session_status() === PHP_SESSION_ACTIVE) // A session is running.
    {
        @session_regenerate_id(true); // A new, empty session; the old file is removed.
    }
}

/**
 * Log one line about the wizard's access in the server's log (no names, no
 * addresses, no codes).
 *
 * @param  string $event  A short fixed description.
 * @return void
 */
function g2ml_wizardLog(string $event): void
{
    g2ml_serverLog('[Go2My.Link] setup wizard: ' . $event); // E-mail addresses are masked by the logger too.
}
