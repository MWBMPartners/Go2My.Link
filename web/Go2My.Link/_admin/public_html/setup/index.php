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
 * Go2My.Link — The setup wizard's front door (admin.go2my.link/setup/)
 * (piece W7a of the install and upgrade plan, issue #383)
 * ============================================================================
 *
 * This page decides who may use the setup wizard, and nothing more. The rules
 * are in web/_functions/setup/wizard_access.php; this page applies them to the
 * request and shows the matching form:
 *
 *   - a new site: the install code (from web/_auth_keys/.install_token);
 *   - a working site: the wizard's own sign-in for a global administrator;
 *   - a site nobody can sign in to: a one-time recovery code;
 *   - a sign-in locked by too many wrong passwords: a recovery code unlocks it
 *     and lets the person in (on a test copy it only unlocks; D-137, D-029).
 *
 * Once in with the install code, the person goes through the first
 * installation (web/_functions/setup/install_screens.php, piece W7b). On an
 * installed site the upgrade and recovery screens are shown
 * (web/_functions/setup/upgrade_screens.php, piece W7c).
 *
 * It does not load page_init.php: it must work while the database is empty
 * or broken. Every answer is private, never stored, never framed by another
 * page and never indexed. Forms are sent only by POST and carry the wizard's
 * own CSRF code.
 *
 * @package    Go2My.Link
 * @subpackage Admin
 * @since      #383 (W7a, W7b, W7c)
 * ============================================================================
 */

declare(strict_types=1);

date_default_timezone_set('UTC'); // The same clock as the rest of the site.

if (function_exists('ini_set')) // The host lets the code change settings.
{
    ini_set('zend.exception_ignore_args', '1'); // No passwords in stack traces (#312).
    ini_set('display_errors', '0');             // No PHP errors on screen (#319).
    ini_set('display_startup_errors', '0');     // Not even start-up ones.
}

if (!headers_sent()) // Nothing sent yet.
{
    header_remove('X-Powered-By'); // Do not name the PHP version (#319).
    header('Cache-Control: no-store, private'); // Never kept by a browser or a proxy.
    header('Pragma: no-cache'); // Older caches too.
    header('X-Robots-Tag: noindex, nofollow'); // Never indexed.
    header('X-Content-Type-Options: nosniff'); // Never guessed as another kind of file.
    header('X-Frame-Options: DENY'); // Never inside another page (older browsers).
    header('Referrer-Policy: no-referrer'); // The address is never passed on.
    // Only this folder's own style sheet; forms only to this site; never framed. setup/.htaccess sends the same.
    header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'"); // The strict policy.
}

$g2mlSetupMethod = ''; // The request's method.

if (isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD'])) // Sent.
{
    $g2mlSetupMethod = strtoupper($_SERVER['REQUEST_METHOD']); // Read it.
}

if (!in_array($g2mlSetupMethod, array('GET', 'HEAD', 'POST'), true)) // Anything else does nothing here.
{
    http_response_code(405); // Not allowed.
    header('Allow: GET, HEAD, POST'); // What is.
    header('Content-Type: text/plain; charset=UTF-8'); // A line of text.
    echo 'Method not allowed.'; // Why.
    exit; // Nothing else runs.
}

// The shared web folder: setup/ -> public_html -> _admin -> Go2My.Link -> web.
$g2mlWebRoot = dirname(__DIR__, 4); // web/

// An update switch left part-way is put right first, as on every page (#384, U7).
// guard.php (kept outside the release folders) deals with it when the shared
// folders are not in place, and stops this request; otherwise the code in
// _functions does, below.
if (is_file($g2mlWebRoot . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'switch.json') && is_file($g2mlWebRoot . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php')) // Rare: a swap's journal is there.
{
    require_once $g2mlWebRoot . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'escape' . DIRECTORY_SEPARATOR . 'guard.php'; // Stops this request if the shared folders are not in place.
}

$g2mlSwitchCore = $g2mlWebRoot . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'update_switch_core.php'; // The swap's own code.

if (is_file($g2mlWebRoot . DIRECTORY_SEPARATOR . '_upgrade' . DIRECTORY_SEPARATOR . 'switch.json') && is_file($g2mlSwitchCore)) // A swap's journal is there (rare).
{
    require_once $g2mlSwitchCore; // Loaded only then.
    g2ml_switchRecoverForRequest($g2mlWebRoot); // Finished or reversed; this request stops if anything was done.
}

$g2mlInputFile = $g2mlWebRoot . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'request_input.php'; // Turns lists sent where text is expected into nothing (#292).

if (file_exists($g2mlInputFile)) // Present.
{
    require_once $g2mlInputFile; // Load it.
    g2ml_normaliseRequestInput(); // Apply it.
}

require_once $g2mlWebRoot . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'setup' . DIRECTORY_SEPARATOR . 'wizard_access.php'; // The rules.
require_once $g2mlWebRoot . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'setup' . DIRECTORY_SEPARATOR . 'install_screens.php'; // The first installation.
require_once $g2mlWebRoot . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'setup' . DIRECTORY_SEPARATOR . 'old_stage_screens.php'; // The old-data stage (W8).
require_once $g2mlWebRoot . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'maintenance.php'; // Closing and reopening the site (W5).
require_once $g2mlWebRoot . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'setup' . DIRECTORY_SEPARATOR . 'upgrade_screens.php'; // Upgrades and recovery (W7c).
require_once $g2mlWebRoot . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'setup' . DIRECTORY_SEPARATOR . 'restore_screens.php'; // Restore an administrator (#456).

$g2mlSetupNow      = time(); // The server's clock, once.
$g2mlSetupAuthDir  = $g2mlWebRoot . DIRECTORY_SEPARATOR . '_auth_keys'; // Private files.
$g2mlSetupFiles    = array( // The private files.
    'creds'    => $g2mlSetupAuthDir . DIRECTORY_SEPARATOR . 'auth_creds.php',         // The database details.
    'lock'     => $g2mlSetupAuthDir . DIRECTORY_SEPARATOR . '.installed',             // Written when an install finishes.
    'install'  => $g2mlSetupAuthDir . DIRECTORY_SEPARATOR . '.install_token',         // The install code.
    'recovery' => $g2mlSetupAuthDir . DIRECTORY_SEPARATOR . '.setup_recovery_token',  // The one-time recovery code.
    'attempts' => $g2mlSetupAuthDir . DIRECTORY_SEPARATOR . '.setup_attempts',        // The count of wrong guesses.
); // Every file the access check uses.

$g2mlSetupHost = ''; // The address asked for.

if (isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST'])) // Sent.
{
    $g2mlSetupHost = $_SERVER['HTTP_HOST']; // Read it.
}

$g2mlSetupRemote = ''; // The computer asking.

if (isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR'])) // Known.
{
    $g2mlSetupRemote = $_SERVER['REMOTE_ADDR']; // Read it.
}

$g2mlSetupTestCopy = g2ml_wizardIsTestCopy(g2ml_copyChannel($g2mlWebRoot), $g2mlSetupHost); // A test copy, by folder, marker or address.

// The database details first: they also say which proxies are trusted (TRUSTED_PROXIES).
$g2mlSetupCreds = g2ml_wizardCredentials($g2mlSetupFiles['creds']); // Read, not connected.
$g2mlSetupHttps = g2ml_wizardIsHttps($_SERVER, g2ml_isTrustedProxy($g2mlSetupRemote)); // Secure connection?

// A new server has no _auth_keys folder: the deploy never uploads it. Made here, private, as the installer did (#316).
if ($g2mlSetupTestCopy === false && $g2mlSetupHttps === true && !is_dir($g2mlSetupAuthDir) && !is_link($g2mlSetupAuthDir) && is_writable($g2mlWebRoot)) // Missing on a new, secure, live copy.
{
    @mkdir($g2mlSetupAuthDir, 0700); // Made; if it fails the check below refuses.
}

$g2mlSetupAttempts = null; // The count of wrong guesses, once read.

if ($g2mlSetupHttps === true) // Not even read over plain HTTP.
{
    $g2mlSetupAttempts = g2ml_wizardAttemptsUpdate($g2mlSetupFiles['attempts'], null, $g2mlSetupNow); // Read under a lock.
}

$g2mlSetupDb       = null;   // The connection, once open.
$g2mlSetupDatabase = 'none'; // The database's state.
$g2mlSetupFacts    = array('accounts' => null, 'admins_any' => null, 'admins_usable' => null, 'other_rows' => null); // The accounts.

if ($g2mlSetupCreds['state'] === 'unreadable') // A credentials file that cannot be used.
{
    $g2mlSetupDatabase = 'unreadable'; // So said.
}
elseif ($g2mlSetupCreds['state'] === 'ready' && $g2mlSetupHttps === true) // Details to connect with, over HTTPS.
{
    $g2mlSetupDb = g2ml_wizardConnect($g2mlSetupCreds); // Connect, set up for the check.

    if ($g2mlSetupDb instanceof mysqli) // Connected.
    {
        $g2mlSetupDatabase = 'ready'; // Ready.
        $g2mlSetupFacts    = g2ml_wizardDatabaseFacts($g2mlSetupDb); // The accounts.
    }
    else
    {
        $g2mlSetupDatabase = 'unreadable'; // Not reachable.
    }
}

$g2mlSetupLockdown = null; // Whether the sign-in is locked.

if (is_array($g2mlSetupAttempts)) // The count was read.
{
    $g2mlSetupLockdown = ($g2mlSetupAttempts['lockdown'] !== 0); // Locked or not.
}

// Which way in this site offers.
$g2mlSetupAccess = g2ml_wizardAccessMode(array( // The decision.
    'https'         => $g2mlSetupHttps,                                 // Secure connection.
    'test_copy'     => $g2mlSetupTestCopy,                              // A test copy.
    'lock_state'    => g2ml_oldImportLockState($g2mlSetupFiles['lock']), // The install lock file.
    'lockdown'      => $g2mlSetupLockdown,                              // The sign-in lock.
    'database'      => $g2mlSetupDatabase,                              // The database.
    'accounts'      => $g2mlSetupFacts['accounts'],                     // Rows in the accounts table.
    'admins_any'    => $g2mlSetupFacts['admins_any'],                   // Global administrators.
    'admins_usable' => $g2mlSetupFacts['admins_usable'],                // Ones who can sign in.
    'other_rows'    => $g2mlSetupFacts['other_rows'],                   // Other accounts.
));

$g2mlSetupMode = $g2mlSetupAccess['mode']; // 'install', 'signin', 'unlock', 'recovery' or 'refused'.

// The "restore an administrator" link on the sign-in page (#456). Never on a test copy.
$g2mlSetupRestoreAsked = (isset($_GET['way']) && $_GET['way'] === 'restore' && $g2mlSetupTestCopy === false);

/**
 * Send a short refusal and stop. No session is started for it.
 *
 * @param  int    $status   The HTTP status.
 * @param  string $message  The sentence to show.
 * @return never
 */
function g2ml_setupRefuse(int $status, string $message): never
{
    http_response_code($status); // The status.
    header('Content-Type: text/html; charset=UTF-8'); // A page.
    g2ml_setupPage(g2ml_wizardText('setup.refused_title', 'The setup wizard is not available'), '<p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>'); // The page.
    exit; // Nothing else runs.
}

/**
 * Print a whole page around some body HTML. The body must already be escaped.
 *
 * @param  string $title  The heading and title (plain text).
 * @param  string $body   Escaped HTML.
 * @return void
 */
function g2ml_setupPage(string $title, string $body): void
{
    $safeTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8'); // Escaped once.

    echo '<!DOCTYPE html>' . "\n"; // HTML5.
    echo '<html lang="en-GB">' . "\n"; // British English.
    echo '<head>' . "\n"; // The head.
    echo '<meta charset="utf-8">' . "\n"; // Text encoding.
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">' . "\n"; // Works on small screens.
    echo '<meta name="robots" content="noindex, nofollow">' . "\n"; // Never indexed.
    echo '<meta name="color-scheme" content="light dark">' . "\n"; // Both colour schemes.
    echo '<title>' . $safeTitle . ' · Go2My.Link</title>' . "\n"; // Its own title.
    echo '<link rel="stylesheet" href="setup.css">' . "\n"; // The look (this folder's own file).
    echo '</head>' . "\n"; // End of head.
    echo '<body>' . "\n"; // The body.
    echo '<main id="main">' . "\n"; // The one main area.
    echo '<p class="brand">Go2My.Link · ' . htmlspecialchars(g2ml_wizardText('setup.brand', 'Setup wizard'), ENT_QUOTES, 'UTF-8') . '</p>' . "\n"; // Where the person is.
    echo '<h1>' . $safeTitle . '</h1>' . "\n"; // The heading.
    echo $body . "\n"; // The content (already escaped).
    echo '</main>' . "\n"; // End of main.
    echo '</body>' . "\n"; // End of body.
    echo '</html>' . "\n"; // End of page.
}

/**
 * Escape text for HTML.
 *
 * @param  string $text
 * @return string
 */
function g2ml_setupE(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); // Escaped.
}

/**
 * A form with the CSRF code and the action name; $fields is escaped HTML.
 *
 * @param  string $action  The action name.
 * @param  string $fields  The fields (escaped HTML).
 * @param  string $button  The button's words (plain text).
 * @param  string $class   The button's class ('' for the main look).
 * @return string
 */
function g2ml_setupForm(string $action, string $fields, string $button, string $class = ''): string
{
    $buttonClass = ''; // No class by default.

    if ($class !== '') // A class was asked for.
    {
        $buttonClass = ' class="' . g2ml_setupE($class) . '"'; // Added.
    }

    return '<form method="post" action="">' // Posted to this page only.
        . '<input type="hidden" name="_csrf" value="' . g2ml_setupE(g2ml_wizardCsrfToken()) . '">' // The CSRF code.
        . '<input type="hidden" name="action" value="' . g2ml_setupE($action) . '">' // What it does.
        . $fields // The fields.
        . '<button type="submit"' . $buttonClass . '>' . g2ml_setupE($button) . '</button>' // The button.
        . '</form>'; // End of form.
}

/**
 * The code field used by the install and recovery forms.
 *
 * @param  string $id     The field's id.
 * @param  string $label  Its label (plain text).
 * @param  string $hint   Its hint (plain text).
 * @return string
 */
function g2ml_setupCodeField(string $id, string $label, string $hint): string
{
    return '<label for="' . g2ml_setupE($id) . '">' . g2ml_setupE($label) . '</label>' // The label.
        . '<p class="hint" id="' . g2ml_setupE($id) . '-hint">' . g2ml_setupE($hint) . '</p>' // The hint.
        . '<input type="text" id="' . g2ml_setupE($id) . '" name="code" value="" required="required" autocomplete="one-time-code" spellcheck="false" autocapitalize="off" inputmode="text" aria-describedby="' . g2ml_setupE($id) . '-hint">'; // The field (never filled in again).
}

// ============================================================================
// Refused before any session: nothing is set, nothing is counted.
// ============================================================================

if ($g2mlSetupMode === 'refused') // No way in.
{
    $g2mlSetupReason = $g2mlSetupAccess['reason']; // Why.

    if ($g2mlSetupReason === 'not_https') // Plain HTTP.
    {
        g2ml_setupRefuse(403, g2ml_wizardText('setup.refused_https', 'The setup wizard only opens over a secure connection. Open this page with an address that starts with https://.')); // Said plainly.
    }

    if ($g2mlSetupReason === 'test_copy') // A test copy with nobody who can sign in.
    {
        g2ml_wizardLog('refused on a test copy'); // Logged.
        g2ml_setupRefuse(403, g2ml_wizardText('setup.refused_test_copy', 'The setup wizard cannot install or repair a test copy. On a test copy it only lets a global administrator sign in, and nobody can sign in here now.')); // Said plainly.
    }

    g2ml_wizardLog('refused: ' . $g2mlSetupReason); // The reason, for the owner.
    g2ml_setupRefuse(503, g2ml_wizardText('setup.refused_files', 'The setup wizard cannot check this server\'s files safely, so it will not open. The server\'s error log says why.')); // The page names no file.
}

// ============================================================================
// The wizard's own session.
// ============================================================================

$g2mlSetupSecureCookie = (isset($_SERVER['HTTPS']) && is_string($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && strtolower($_SERVER['HTTPS']) !== 'off'); // HTTPS seen directly.

if ($g2mlSetupSecureCookie === false && g2ml_testGateIsLocalHost($g2mlSetupHost) === false) // HTTPS through a trusted proxy.
{
    $g2mlSetupSecureCookie = true; // Still a secure cookie.
}

if (g2ml_wizardSessionStart($g2mlWebRoot . DIRECTORY_SEPARATOR . '_sessions' . DIRECTORY_SEPARATOR . 'setup', $g2mlSetupSecureCookie) !== true) // No session.
{
    g2ml_wizardLog('the session could not be started'); // Logged.
    g2ml_setupRefuse(503, g2ml_wizardText('setup.refused_session', 'The setup wizard could not start a session on this server, so it will not open. The server\'s error log says why.')); // Said plainly.
}

$g2mlSetupNotice = ''; // A green message for the person.
$g2mlSetupError  = ''; // A red message for the person.

if (isset($_SESSION['g2ml_wizard_notice']) && is_string($_SESSION['g2ml_wizard_notice'])) // A message left by the last request.
{
    $g2mlSetupNotice = $_SESSION['g2ml_wizard_notice']; // Shown once.
    unset($_SESSION['g2ml_wizard_notice']); // Then forgotten.
}

// A second press of "Create the administrator" (a double click) arrives with the old cookie after the first press
// made the account. The person typed that account's password on this form, so it is a sign-in: answer it as one.
// Without this the second press was told the database was already in use, and could sign the person out.
if ($g2mlSetupMethod === 'POST' && $g2mlSetupTestCopy === false && $g2mlSetupDb instanceof mysqli // A form, on a live copy, with a database.
    && isset($_POST['action'], $_SESSION[G2ML_WIZARD_SESSION_KEY]) && $_POST['action'] === 'setup_admin' // The first-administrator form...
    && g2ml_wizardSessionCheck($_SESSION[G2ML_WIZARD_SESSION_KEY], $g2mlSetupNow, 'install') === '' // ...from a session that was installing...
    && g2ml_wizardOriginOk($_SERVER) === true && isset($_POST['_csrf']) && g2ml_wizardCsrfOk($_POST['_csrf']) === true // ...sent by this page...
    && g2ml_oldImportLockState($g2mlSetupFiles['lock']) === 'absent') // ...before the installation was finished.
{
    $g2mlSetupNowFacts = g2ml_wizardDatabaseFacts($g2mlSetupDb); // Read again: the first press may have just finished.

    if ($g2mlSetupNowFacts['admins_any'] !== null && $g2mlSetupNowFacts['admins_any'] > 0) // The account is made already.
    {
        $g2mlSetupAddress  = g2ml_wizardAddressKey((string) $g2mlSetupAttempts['key'], g2ml_getClientIP()); // The address, as kept.
        $g2mlSetupReserved = g2ml_wizardAttemptsReserve($g2mlSetupFiles['attempts'], $g2mlSetupAddress, 'password', $g2mlSetupNow); // A password check, so counted like any other.

        if ($g2mlSetupReserved === 'ok') // It may be checked.
        {
            $g2mlSetupAccount = g2ml_wizardAccountFacts($g2mlSetupDb, trim(g2ml_installField($_POST, 'admin_username')), g2ml_installField($_POST, 'admin_password')); // The same name and password?

            if ($g2mlSetupAccount['error'] === false && g2ml_wizardSignInDecide($g2mlSetupAccount, true) === '') // Yes.
            {
                g2ml_wizardAttemptsUpdate($g2mlSetupFiles['attempts'], function (array $record) use ($g2mlSetupAddress): array // Under the file lock.
                {
                    return g2ml_wizardAttemptsClear($record, $g2mlSetupAddress, 'password'); // That was not a wrong guess.
                }, $g2mlSetupNow);

                if (g2ml_wizardGrant('signin', (int) $g2mlSetupAccount['user_uid'], (string) $g2mlSetupAccount['username'], $g2mlSetupNow, true) === true) // In.
                {
                    g2ml_wizardLog('the first-administrator form was sent again; signed in'); // Logged.
                    g2ml_setupDone(g2ml_wizardText('setup.admin_made', 'The administrator account was made, and you are signed in with it. One step is left.')); // The usual success.
                }
            }
        }
    }
}

$g2mlSetupGrant = null; // The person's grant, if still good.

if (isset($_SESSION[G2ML_WIZARD_SESSION_KEY])) // Something was granted before.
{
    $g2mlSetupCheck = g2ml_wizardSessionCheck($_SESSION[G2ML_WIZARD_SESSION_KEY], $g2mlSetupNow, $g2mlSetupMode); // Still good?

    if ($g2mlSetupCheck === '' && $_SESSION[G2ML_WIZARD_SESSION_KEY]['mode'] === 'signin') // A sign-in: is the account still allowed?
    {
        $g2mlSetupStill = array('found' => false, 'error' => true); // Not known yet.

        if ($g2mlSetupDb instanceof mysqli) // The database is there.
        {
            $g2mlSetupStill = g2ml_wizardAccountFacts($g2mlSetupDb, '', '', (int) $_SESSION[G2ML_WIZARD_SESSION_KEY]['user_uid']); // Read again.
        }

        if ($g2mlSetupStill['error'] === true || g2ml_wizardSignInDecide($g2mlSetupStill, false) !== '') // Not allowed any more.
        {
            $g2mlSetupCheck = 'account_changed'; // Ended.
        }
    }

    if ($g2mlSetupCheck === '') // Still good.
    {
        $_SESSION[G2ML_WIZARD_SESSION_KEY]['last_at'] = $g2mlSetupNow; // This action counts.
        $g2mlSetupGrant = $_SESSION[G2ML_WIZARD_SESSION_KEY]; // In.
    }
    else
    {
        // A run paused between requests holds the run lock: give it back, so whoever comes in next need not wait.
        $g2mlSetupLeft = g2ml_installKeptRun(); // The run, if there is one.

        if ($g2mlSetupDb instanceof mysqli && $g2mlSetupLeft !== null) // Held by this browser.
        {
            g2ml_runLockRelease($g2mlSetupDb, (int) $g2mlSetupLeft['runID'], (string) $g2mlSetupLeft['runToken'], 'stopped', 'The setup session ended.'); // Released.
            g2ml_installRunForget(); // Nothing more to carry on.
        }

        g2ml_wizardSignOut(); // Ended.
        $g2mlSetupNotice = g2ml_wizardText('setup.session_ended', 'Your setup session has ended. Please come in again.'); // Said.
        g2ml_wizardLog('a session ended: ' . $g2mlSetupCheck); // Logged.
    }
}

/**
 * The words and status for a guess that was not checked: too many from this
 * connection, the sign-in locked, or the count of guesses not kept.
 *
 * @param  string $verdict  From g2ml_wizardAttemptsReserve().
 * @return string  The sentence; the status (and Retry-After) is set here.
 */
function g2ml_setupLimited(string $verdict): string
{
    if ($verdict === 'lockdown') // Too many wrong passwords from everywhere.
    {
        http_response_code(423); // Locked.
        return g2ml_wizardText('setup.locked_now', 'There have been too many wrong passwords, so the setup wizard\'s sign-in is now locked. Reload this page to unlock it with a recovery code.'); // Said.
    }

    if ($verdict === 'address') // Too many from this connection.
    {
        http_response_code(429); // Too many.
        header('Retry-After: ' . (string) G2ML_WIZARD_ADDRESS_WINDOW); // When to try again.
        return g2ml_wizardText('setup.too_many', 'There have been too many wrong tries from your connection. Wait 15 minutes, then try again.'); // Said.
    }

    g2ml_wizardLog('the record of wrong guesses could not be saved'); // Logged.
    http_response_code(503); // Not available.
    return g2ml_wizardText('setup.attempts_error', 'The setup wizard cannot keep count of wrong tries on this server just now, so nothing was checked. The server\'s error log says why.'); // Said.
}

/**
 * Remember a message and send the browser back to the page with GET, so a
 * reload does not send the form again.
 *
 * @param  string $notice
 * @param  string $to      Where to go: this page, or this page with something after the ?.
 * @return never
 */
function g2ml_setupDone(string $notice, string $to = './'): never
{
    $_SESSION['g2ml_wizard_notice'] = $notice; // Shown on the next page.
    session_write_close(); // Saved before leaving.
    http_response_code(303); // See the page again.
    header('Location: ' . $to); // This page.
    exit; // Nothing else runs.
}

// ============================================================================
// A form was sent.
// ============================================================================

$g2mlSetupStatus = 200; // The answer's status.
$g2mlSetupOldExtra = ''; // Results from the old-data stage, shown once.
$g2mlSetupRestored = null; // What a restore did, shown once (the link is never kept).

// What the install screens work from.
$g2mlSetupInstall = array( // The facts of this request.
    'copyRoot'  => $g2mlWebRoot,
    'credsFile' => $g2mlSetupFiles['creds'],
    'lockFile'  => $g2mlSetupFiles['lock'],
    'creds'     => $g2mlSetupCreds,
    'db'        => $g2mlSetupDb,
    'testCopy'  => $g2mlSetupTestCopy,
    'host'      => $g2mlSetupHost,
    'now'       => $g2mlSetupNow,
    'post'      => array(), // Filled in only for a form that was accepted as coming from this page.
);

// The old-data stage needs a little more. Its cookie goes to the wizard's own pages only.
$g2mlSetupCookiePath = '/setup/'; // Where the wizard is.
$g2mlSetupInstall['https']        = $g2mlSetupHttps;
$g2mlSetupInstall['cookiePath']   = $g2mlSetupCookiePath;
$g2mlSetupInstall['attemptsFile'] = $g2mlSetupFiles['attempts'];
$g2mlSetupInstall['address']      = ''; // Filled in for a form.

if ($g2mlSetupMethod === 'POST') // Something to do.
{
    $g2mlSetupAction = ''; // What was asked.

    if (isset($_POST['action']) && is_string($_POST['action'])) // Sent.
    {
        $g2mlSetupAction = $_POST['action']; // Read it.
    }

    $g2mlSetupPosted = ''; // The CSRF code sent.

    if (isset($_POST['_csrf']) && is_string($_POST['_csrf'])) // Sent.
    {
        $g2mlSetupPosted = $_POST['_csrf']; // Read it.
    }

    $g2mlSetupAddress = g2ml_wizardAddressKey((string) $g2mlSetupAttempts['key'], g2ml_getClientIP()); // The address, as kept.

    if (g2ml_wizardOriginOk($_SERVER) !== true || g2ml_wizardCsrfOk($g2mlSetupPosted) !== true) // Not from this page, or too old.
    {
        $g2mlSetupStatus = 400; // Refused.
        $g2mlSetupError  = g2ml_wizardText('setup.form_expired', 'That form had expired or did not come from this page. Nothing was done. Please try again.'); // Said.
    }
    elseif ($g2mlSetupAction === 'sign_out') // Leave the wizard.
    {
        // A build paused between requests holds the run lock: give it back, so the next visit need not wait for it.
        $g2mlSetupKept = g2ml_installKeptRun(); // The build, if there is one.

        if ($g2mlSetupGrant !== null && $g2mlSetupDb instanceof mysqli && $g2mlSetupKept !== null) // Held by this browser.
        {
            g2ml_runLockRelease($g2mlSetupDb, (int) $g2mlSetupKept['runID'], (string) $g2mlSetupKept['runToken'], 'stopped', 'The person left the setup wizard.'); // Released.
        }

        g2ml_installRunForget(); // Nothing more to carry on.
        g2ml_oldStageWipePassword($g2mlSetupInstall); // The old database password goes too.

        g2ml_wizardSignOut(); // Ended.
        g2ml_setupDone(g2ml_wizardText('setup.signed_out', 'You have left the setup wizard.')); // Said.
    }
    elseif ($g2mlSetupGrant !== null && $g2mlSetupGrant['mode'] === 'restore' && preg_match('/^(setup_|old_|upgrade_)/', $g2mlSetupAction) === 1) // A restore session may do nothing else (#456).
    {
        $g2mlSetupStatus = 409; // Refused.
        $g2mlSetupError  = g2ml_wizardText('setup.not_now', 'That cannot be done now. Nothing was done.'); // Said.
    }
    elseif ($g2mlSetupGrant !== null && ($g2mlSetupAction === 'restore_email' || $g2mlSetupAction === 'restore_show') && g2ml_restoreAllowedMode($g2mlSetupGrant['mode']) === true) // Restore an administrator (#456).
    {
        $g2mlSetupInstall['post'] = $_POST; // The form.
        $g2mlSetupMethodAsked     = 'email'; // Send it...

        if ($g2mlSetupAction === 'restore_show') // ...or, when e-mail is broken...
        {
            $g2mlSetupMethodAsked = 'screen'; // ...show it.
        }

        $g2mlSetupRestored = g2ml_restoreRun($g2mlSetupInstall, (int) g2ml_installField($_POST, 'account'), $g2mlSetupMethodAsked); // The account is checked again there.
        $g2mlSetupStatus   = $g2mlSetupRestored['status']; // Its status.
        $g2mlSetupError    = $g2mlSetupRestored['error'];  // And why.
    }
    elseif ($g2mlSetupGrant !== null && in_array($g2mlSetupAction, array('setup_database', 'setup_build', 'setup_admin', 'setup_finish'), true)) // An installation step.
    {
        $g2mlSetupInstall['post'] = $_POST; // To act on, and to fill a form again.
        $g2mlSetupInstalling      = ($g2mlSetupGrant['mode'] === 'install' && $g2mlSetupMode === 'install' && $g2mlSetupTestCopy === false); // Still a new site.

        if ($g2mlSetupAction === 'setup_database' && $g2mlSetupInstalling === true) // The database details.
        {
            $g2mlSetupResult = g2ml_installPostDatabase($g2mlSetupInstall, $_POST);
        }
        elseif ($g2mlSetupAction === 'setup_build' && $g2mlSetupInstalling === true) // The database build.
        {
            $g2mlSetupResult = g2ml_installPostBuild($g2mlSetupInstall, $_POST);
        }
        elseif ($g2mlSetupAction === 'setup_admin' && $g2mlSetupInstalling === true) // The first administrator.
        {
            $g2mlSetupResult = g2ml_installPostAdmin($g2mlSetupInstall, $_POST);

            if (isset($_SESSION[G2ML_WIZARD_SESSION_KEY]) && $_SESSION[G2ML_WIZARD_SESSION_KEY]['mode'] === 'signin') // Now signed in as them.
            {
                $g2mlSetupGrant = $_SESSION[G2ML_WIZARD_SESSION_KEY]; // The new grant.
            }
        }
        elseif ($g2mlSetupAction === 'setup_finish' && ($g2mlSetupGrant['mode'] === 'signin' || $g2mlSetupGrant['mode'] === 'unlocked')) // The lock file.
        {
            $g2mlSetupResult = g2ml_installPostFinish($g2mlSetupInstall);
        }
        else // Not for this kind of session.
        {
            $g2mlSetupResult = g2ml_installAnswer(409, g2ml_wizardText('setup.not_now', 'That cannot be done now. Nothing was done.'));
        }

        if ($g2mlSetupResult['done'] !== '') // Worked: show the next screen afresh.
        {
            g2ml_setupDone($g2mlSetupResult['done']);
        }

        $g2mlSetupStatus = $g2mlSetupResult['status']; // Its status.
        $g2mlSetupError  = $g2mlSetupResult['error'];  // And why.
    }
    elseif ($g2mlSetupGrant !== null && str_starts_with($g2mlSetupAction, 'old_')) // The old-data stage; it checks who may (D-134).
    {
        $g2mlSetupInstall['post']    = $_POST; // The form.
        $g2mlSetupInstall['address'] = $g2mlSetupAddress; // For counting wrong passwords.
        $g2mlSetupResult             = g2ml_oldStagePost($g2mlSetupInstall, $g2mlSetupAction);

        if ($g2mlSetupResult['done'] !== '') // Worked: show the next screen afresh.
        {
            g2ml_setupDone($g2mlSetupResult['done']);
        }

        $g2mlSetupStatus   = $g2mlSetupResult['status']; // Its status.
        $g2mlSetupError    = $g2mlSetupResult['error'];  // And why.
        $g2mlSetupOldExtra = $g2mlSetupResult['extra'];  // Its lists.
    }
    elseif ($g2mlSetupGrant !== null && str_starts_with($g2mlSetupAction, 'upgrade_')) // Upgrades and recovery (W7c).
    {
        $g2mlSetupInstall['post']    = $_POST; // The form.
        $g2mlSetupInstall['address'] = $g2mlSetupAddress; // For counting wrong passwords.
        $g2mlSetupResult             = g2ml_upgradePost($g2mlSetupInstall, $g2mlSetupGrant, $g2mlSetupAction);

        if ($g2mlSetupResult['file'] !== null) // A backup file to send.
        {
            session_write_close(); // Nothing more to keep, and other requests need not wait.

            if (function_exists('set_time_limit')) // The host allows it.
            {
                @set_time_limit(300); // A slow connection may take a while.
            }

            http_response_code(200); // The file is the answer.
            g2ml_backupSendFile($g2mlSetupResult['file']); // The file.
            exit; // Nothing else is printed.
        }

        if ($g2mlSetupResult['done'] !== '') // Worked: show the next screen afresh.
        {
            g2ml_setupDone($g2mlSetupResult['done']);
        }

        $g2mlSetupGrant  = $_SESSION[G2ML_WIZARD_SESSION_KEY]; // It may hold a newly typed password.
        $g2mlSetupStatus = $g2mlSetupResult['status']; // Its status.
        $g2mlSetupError  = $g2mlSetupResult['error'];  // And why.
    }
    elseif ($g2mlSetupGrant !== null && $g2mlSetupAction === 'maintenance_off' && $g2mlSetupTestCopy === false) // Reopen the site (W5).
    {
        $g2mlSetupOpenDb = null; // The database, if it can be reached.

        if ($g2mlSetupDb instanceof mysqli) // Connected.
        {
            $g2mlSetupOpenDb = $g2mlSetupDb; // Use it.
        }

        if (g2ml_maintenanceEnd($g2mlWebRoot, $g2mlSetupOpenDb, $g2mlSetupDatabase !== 'none') === true) // Both switches off.
        {
            g2ml_wizardLog('maintenance mode was ended from the wizard'); // Logged.
            g2ml_upgradeNoteForget($g2mlWebRoot); // The site is open, so no earlier backup counts.
            $_SESSION[G2ML_MAINTENANCE_DECLINED_KEY] = true; // The next screen must not tick the box again by itself.
            g2ml_setupDone(g2ml_wizardText('setup.maintenance_ended', 'The main site and dashboard are open again.')); // Said.
        }

        g2ml_wizardLog('maintenance mode could not be fully ended'); // Logged.
        $g2mlSetupStatus = 503; // Not available.
        $g2mlSetupError  = g2ml_wizardText('setup.maintenance_end_failed', 'The site may still be closed: the wizard could not switch maintenance mode off completely. Check that the database can be reached and that PHP may write in web/_auth_keys, then try again.'); // Said.
    }
    elseif ($g2mlSetupGrant !== null) // Already in: the other forms are for coming in.
    {
        $g2mlSetupStatus = 400; // Refused.
        $g2mlSetupError  = g2ml_wizardText('setup.already_in', 'You are already in the setup wizard. Nothing was done.'); // Said.
    }
    elseif ($g2mlSetupAction === 'install_code' && $g2mlSetupMode === 'install') // The install code.
    {
        $g2mlSetupReserved = g2ml_wizardAttemptsReserve($g2mlSetupFiles['attempts'], $g2mlSetupAddress, 'code', $g2mlSetupNow); // Counted before it is checked.

        if ($g2mlSetupReserved !== 'ok') // Too many, or the count cannot be kept.
        {
            $g2mlSetupError  = g2ml_setupLimited($g2mlSetupReserved); // Said.
            $g2mlSetupStatus = http_response_code(); // The status it set.
        }
        elseif (isset($_POST['code']) && g2ml_wizardInstallTokenMatches($g2mlSetupFiles['install'], $_POST['code']) === true) // The right code.
        {
            g2ml_wizardAttemptsUpdate($g2mlSetupFiles['attempts'], function (array $record) use ($g2mlSetupAddress): array // Under the file lock.
            {
                return g2ml_wizardAttemptsClear($record, $g2mlSetupAddress, 'code'); // Forget this address's wrong codes.
            }, $g2mlSetupNow);

            if (g2ml_wizardGrant('install', 0, '', $g2mlSetupNow) === true) // In.
            {
                g2ml_wizardLog('the install code was accepted'); // Logged.
                g2ml_setupDone(g2ml_wizardText('setup.install_in', 'The install code was right.')); // Said.
            }

            $g2mlSetupStatus = 503; // The session could not be renewed.
            $g2mlSetupError  = g2ml_wizardText('setup.grant_failed', 'The code was right, but the wizard could not start your session. Please try again.'); // Said.
        }
        else // A wrong code (already counted).
        {
            g2ml_wizardLog('a wrong install code'); // Logged.
            $g2mlSetupStatus = 401; // Not accepted.
            $g2mlSetupError  = g2ml_wizardText('setup.install_wrong', 'That is not the install code. Copy the whole code from the file on the server and try again.'); // Said.
        }
    }
    elseif ($g2mlSetupAction === 'sign_in' && $g2mlSetupMode === 'signin') // The wizard's sign-in.
    {
        $g2mlSetupLogin    = ''; // The user name or e-mail address.
        $g2mlSetupPassword = ''; // The password.

        if (isset($_POST['login']) && is_string($_POST['login'])) // Sent.
        {
            $g2mlSetupLogin = $_POST['login']; // Read it.
        }

        if (isset($_POST['password']) && is_string($_POST['password'])) // Sent.
        {
            $g2mlSetupPassword = $_POST['password']; // Read it (never shown, stored or logged).
        }

        $g2mlSetupReserved = 'not_asked'; // The guess is counted only when it will be checked.

        if (trim($g2mlSetupLogin) === '' || $g2mlSetupPassword === '' || strlen($g2mlSetupLogin) > 255 || strlen($g2mlSetupPassword) > 4096) // Not filled in properly.
        {
            $g2mlSetupStatus = 400; // Refused.
            $g2mlSetupError  = g2ml_wizardText('setup.signin_missing', 'Type both your user name (or e-mail address) and your password.'); // Said.
        }
        else
        {
            $g2mlSetupReserved = g2ml_wizardAttemptsReserve($g2mlSetupFiles['attempts'], $g2mlSetupAddress, 'password', $g2mlSetupNow); // Counted before it is checked.
        }

        if ($g2mlSetupReserved !== 'ok' && $g2mlSetupReserved !== 'not_asked') // Too many, locked, or the count cannot be kept.
        {
            $g2mlSetupError  = g2ml_setupLimited($g2mlSetupReserved); // Said.
            $g2mlSetupStatus = http_response_code(); // The status it set.
        }
        elseif ($g2mlSetupReserved === 'ok' && $g2mlSetupDb instanceof mysqli) // Check it.
        {
            $g2mlSetupAccount = g2ml_wizardAccountFacts($g2mlSetupDb, $g2mlSetupLogin, $g2mlSetupPassword); // Look up and check.
            $g2mlSetupVerdict = 'error'; // Not decided yet.

            if ($g2mlSetupAccount['error'] === false) // The database answered.
            {
                $g2mlSetupVerdict = g2ml_wizardSignInDecide($g2mlSetupAccount, true); // Decided.
            }

            if ($g2mlSetupVerdict === '') // Allowed.
            {
                g2ml_wizardAttemptsUpdate($g2mlSetupFiles['attempts'], function (array $record) use ($g2mlSetupAddress): array // Under the file lock.
                {
                    return g2ml_wizardAttemptsClear($record, $g2mlSetupAddress, 'password'); // Forget this address's wrong passwords.
                }, $g2mlSetupNow);

                if (g2ml_wizardGrant('signin', (int) $g2mlSetupAccount['user_uid'], (string) $g2mlSetupAccount['username'], $g2mlSetupNow) === true) // In.
                {
                    g2ml_wizardLog('a global administrator signed in (account ' . (string) $g2mlSetupAccount['user_uid'] . ')'); // Logged.
                    g2ml_setupDone(g2ml_wizardText('setup.signed_in', 'You are signed in to the setup wizard.')); // Said.
                }

                $g2mlSetupStatus = 503; // The session could not be renewed.
                $g2mlSetupError  = g2ml_wizardText('setup.grant_failed_signin', 'Your details were right, but the wizard could not start your session. Please try again.'); // Said.
            }
            elseif ($g2mlSetupVerdict === 'wrong_password') // Wrong, or no such account (already counted).
            {
                g2ml_wizardLog('a wrong password'); // Logged (no name).
                $g2mlSetupStatus = 401; // Not accepted.
                $g2mlSetupError  = g2ml_wizardText('setup.signin_wrong', 'The user name or password is not right.'); // Said the same for an unknown account.
            }
            elseif ($g2mlSetupVerdict === 'two_factor') // Two-step sign-in is on.
            {
                g2ml_wizardLog('refused an account with two-step sign-in'); // Logged.
                $g2mlSetupStatus = 403; // Refused.
                $g2mlSetupError  = g2ml_wizardText('setup.signin_two_factor', 'This account uses two-step sign-in, which the setup wizard cannot check yet, so it cannot sign in here. Use another global administrator\'s account.'); // Said.
            }
            elseif ($g2mlSetupVerdict === 'must_change_password') // A password change is due.
            {
                $g2mlSetupStatus = 403; // Refused.
                $g2mlSetupError  = g2ml_wizardText('setup.signin_change_password', 'This account must change its password first. Sign in on the main site, change the password, then come back.'); // Said.
            }
            elseif ($g2mlSetupVerdict === 'not_allowed') // Not a usable global administrator.
            {
                g2ml_wizardLog('refused an account that is not a usable global administrator'); // Logged.
                $g2mlSetupStatus = 403; // Refused.
                $g2mlSetupError  = g2ml_wizardText('setup.signin_not_allowed', 'This account cannot use the setup wizard. Only a global administrator whose account is switched on and not suspended can.'); // Said.
            }
            else // The database failed.
            {
                g2ml_wizardLog('the sign-in could not be checked'); // Logged.
                $g2mlSetupStatus = 503; // Not available.
                $g2mlSetupError  = g2ml_wizardText('setup.signin_error', 'The sign-in could not be checked just now. Please try again in a few minutes.'); // Said.
            }
        }
        elseif ($g2mlSetupReserved === 'ok') // Counted, but there is no connection to check it with (cannot happen in this mode; refused all the same).
        {
            $g2mlSetupStatus = 503; // Not available.
            $g2mlSetupError  = g2ml_wizardText('setup.signin_error', 'The sign-in could not be checked just now. Please try again in a few minutes.'); // Said.
        }
    }
    elseif ($g2mlSetupAction === 'recovery_make' && ($g2mlSetupMode === 'recovery' || $g2mlSetupMode === 'unlock' || ($g2mlSetupMode === 'signin' && $g2mlSetupRestoreAsked === true))) // Make a recovery code.
    {
        $g2mlSetupBack = './'; // Where to come back to.

        if ($g2mlSetupRestoreAsked === true) // From the restore link.
        {
            $g2mlSetupBack = './?way=restore'; // The same screen.
        }

        $g2mlSetupMade = g2ml_wizardRecoveryMake($g2mlSetupFiles['recovery'], $g2mlSetupNow); // Made, or left alone.

        if ($g2mlSetupMade === 'made') // New.
        {
            g2ml_wizardLog('a recovery code was made'); // Logged.
            g2ml_setupDone(g2ml_wizardText('setup.recovery_made', 'A recovery code has been written to the server. It works once, for 60 minutes.'), $g2mlSetupBack); // Said.
        }

        if ($g2mlSetupMade === 'exists') // One is still working.
        {
            g2ml_setupDone(g2ml_wizardText('setup.recovery_exists', 'A recovery code made less than 60 minutes ago is still waiting on the server. Use that one; a new one cannot be made until it has been used or has run out.'), $g2mlSetupBack); // Said.
        }

        g2ml_wizardLog('a recovery code could not be written'); // Logged.
        $g2mlSetupStatus = 503; // Not available.
        $g2mlSetupError  = g2ml_wizardText('setup.recovery_failed', 'The recovery code could not be written to the server. The server\'s error log may say why.'); // Said.
    }
    elseif ($g2mlSetupAction === 'recovery_use' && ($g2mlSetupMode === 'recovery' || $g2mlSetupMode === 'unlock' || ($g2mlSetupMode === 'signin' && $g2mlSetupRestoreAsked === true))) // Type a recovery code.
    {
        $g2mlSetupReserved = g2ml_wizardAttemptsReserve($g2mlSetupFiles['attempts'], $g2mlSetupAddress, 'code', $g2mlSetupNow); // Counted before it is checked.

        if ($g2mlSetupReserved !== 'ok') // Too many, or the count cannot be kept.
        {
            $g2mlSetupError  = g2ml_setupLimited($g2mlSetupReserved); // Said.
            $g2mlSetupStatus = http_response_code(); // The status it set.
        }
        elseif (isset($_POST['code']) && g2ml_wizardRecoveryUse($g2mlSetupFiles['recovery'], $_POST['code'], $g2mlSetupNow) === true) // The right code, used once.
        {
            $g2mlSetupLifted = g2ml_wizardAttemptsUpdate($g2mlSetupFiles['attempts'], function (array $record) use ($g2mlSetupAddress): array // Under the file lock.
            {
                return g2ml_wizardAttemptsClear(g2ml_wizardAttemptsLift($record), $g2mlSetupAddress, 'code'); // The sign-in lock lifted, this address's wrong codes forgotten.
            }, $g2mlSetupNow);

            if ($g2mlSetupLifted === null) // The lock could not be lifted.
            {
                g2ml_wizardLog('a recovery code was used but the record of wrong guesses could not be saved'); // Logged.
                $g2mlSetupStatus = 503; // Not available.
                $g2mlSetupError  = g2ml_wizardText('setup.recovery_failed', 'The recovery code could not be written to the server. The server\'s error log may say why.'); // Said.
            }
            elseif ($g2mlSetupMode === 'unlock' && $g2mlSetupTestCopy === true) // A test copy: only a sign-in lets anybody in (D-029).
            {
                g2ml_wizardLog('a recovery code unlocked the sign-in'); // Logged.
                g2ml_setupDone(g2ml_wizardText('setup.unlocked', 'The wizard\'s sign-in is unlocked. You can sign in now.')); // Said.
            }
            elseif ($g2mlSetupMode === 'unlock') // Unlocked, and in: otherwise a stranger could lock it again first (D-137).
            {
                if (g2ml_wizardGrant('unlocked', 0, '', $g2mlSetupNow) === true) // In.
                {
                    g2ml_wizardLog('a recovery code unlocked the sign-in and was let in'); // Logged.
                    g2ml_setupDone(g2ml_wizardText('setup.unlocked_in', 'The recovery code was right. The wizard\'s sign-in is unlocked.')); // Said.
                }

                $g2mlSetupStatus = 503; // The session could not be renewed.
                $g2mlSetupError  = g2ml_wizardText('setup.grant_failed', 'The code was right, but the wizard could not start your session. Please try again.'); // Said.
            }
            elseif ($g2mlSetupMode === 'signin') // A working site: the code came through the restore link, and allows only that (#456).
            {
                if (g2ml_wizardGrant('restore', 0, '', $g2mlSetupNow) === true) // In.
                {
                    g2ml_wizardLog('a recovery code was accepted to restore an administrator'); // Logged.
                    g2ml_setupDone(g2ml_wizardText('setup.recovery_in', 'The recovery code was right.')); // Said.
                }

                $g2mlSetupStatus = 503; // The session could not be renewed.
                $g2mlSetupError  = g2ml_wizardText('setup.grant_failed', 'The code was right, but the wizard could not start your session. Please try again.'); // Said.
            }
            elseif (g2ml_wizardGrant('recovery', 0, '', $g2mlSetupNow) === true) // In, to repair the site.
            {
                g2ml_wizardLog('a recovery code was accepted'); // Logged.
                g2ml_setupDone(g2ml_wizardText('setup.recovery_in', 'The recovery code was right.')); // Said.
            }
            else
            {
                $g2mlSetupStatus = 503; // The session could not be renewed.
                $g2mlSetupError  = g2ml_wizardText('setup.grant_failed', 'The code was right, but the wizard could not start your session. Please try again.'); // Said.
            }
        }
        else // A wrong, used or old code (already counted).
        {
            g2ml_wizardLog('a wrong recovery code'); // Logged.
            $g2mlSetupStatus = 401; // Not accepted.
            $g2mlSetupError  = g2ml_wizardText('setup.recovery_wrong', 'That recovery code is not right, has been used, or is more than 60 minutes old. Make a new one if you need to.'); // Said.
        }
    }
    else // An action this state of the site does not offer.
    {
        $g2mlSetupStatus = 400; // Refused.
        $g2mlSetupError  = g2ml_wizardText('setup.not_now', 'That cannot be done now. Nothing was done.'); // Said.
    }
}

// ============================================================================
// The page.
// ============================================================================

http_response_code($g2mlSetupStatus); // The status.
header('Content-Type: text/html; charset=UTF-8'); // A page.

$g2mlSetupBody = ''; // The page's content.

if ($g2mlSetupError !== '') // Something went wrong.
{
    $g2mlSetupBody .= '<div class="problem" role="alert"><p>' . g2ml_setupE($g2mlSetupError) . '</p></div>'; // Read out at once.
}

if ($g2mlSetupNotice !== '') // Something to say.
{
    $g2mlSetupBody .= '<div class="notice" role="status"><p>' . g2ml_setupE($g2mlSetupNotice) . '</p></div>'; // Read out politely.
}

$g2mlSetupTitle = g2ml_wizardText('setup.brand', 'Setup wizard'); // The heading.

if ($g2mlSetupGrant !== null) // In.
{
    if ($g2mlSetupGrant['mode'] === 'signin') // A global administrator.
    {
        $g2mlSetupTitle = g2ml_wizardText('setup.in_title', 'You are in the setup wizard'); // The heading.
        $g2mlSetupBody .= '<p>' . g2ml_setupE(g2ml_wizardText('setup.in_signin', 'Signed in as {name}, a global administrator. You will be signed out after 30 minutes without an action.', array('name' => (string) $g2mlSetupGrant['username']))) . '</p>'; // Who.
    }
    elseif ($g2mlSetupGrant['mode'] === 'install') // A new install.
    {
        $g2mlSetupTitle = g2ml_wizardText('setup.in_title', 'You are in the setup wizard'); // The heading.
        $g2mlSetupBody .= '<p>' . g2ml_setupE(g2ml_wizardText('setup.in_install', 'You proved you control this server with the install code, so you can install the site. You will be let out after 30 minutes without an action.')) . '</p>'; // How.
    }
    elseif ($g2mlSetupGrant['mode'] === 'unlocked') // A recovery code while the sign-in was locked.
    {
        $g2mlSetupTitle = g2ml_wizardText('setup.in_title', 'You are in the setup wizard'); // The heading.
        $g2mlSetupBody .= '<p>' . g2ml_setupE(g2ml_wizardText('setup.in_unlocked', 'You came in with a recovery code while the sign-in was locked. You will be let out after 30 minutes without an action.')) . '</p>'; // How.
    }
    elseif ($g2mlSetupGrant['mode'] === 'restore') // A code typed to restore an administrator (#456).
    {
        $g2mlSetupTitle = g2ml_wizardText('setup.in_title', 'You are in the setup wizard'); // The heading.
        $g2mlSetupBody .= '<p>' . g2ml_setupE(g2ml_wizardText('setup.in_restore', 'You came in with a recovery code to restore an administrator. Here you can do that, and reopen the site if it is closed for maintenance, but nothing else. You will be let out after 30 minutes without an action.')) . '</p>'; // How.
    }
    else // Recovery.
    {
        $g2mlSetupTitle = g2ml_wizardText('setup.in_title', 'You are in the setup wizard'); // The heading.
        $g2mlSetupBody .= '<p>' . g2ml_setupE(g2ml_wizardText('setup.in_recovery', 'You came in with a recovery code because nobody can sign in right now. You will be let out after 30 minutes without an action.')) . '</p>'; // How.
    }

    // Whether the site is closed to visitors, and the button that reopens it (W5).
    $g2mlSetupFlag   = g2ml_maintenanceFlagState(g2ml_maintenanceFlagPath($g2mlWebRoot), $g2mlSetupNow); // The file.
    $g2mlSetupClosed = ($g2mlSetupFlag['state'] === 'on'); // What it says.

    if ($g2mlSetupDb instanceof mysqli && g2ml_maintenanceStoredOn($g2mlSetupDb, $g2mlSetupNow) === true) // The settings say so too, or instead.
    {
        $g2mlSetupClosed = true; // Closed.
    }

    if ($g2mlSetupClosed === true) // Said first, above the screens.
    {
        $g2mlSetupBody .= '<div class="notice" role="status"><p>' . g2ml_setupE(g2ml_wizardText('setup.maintenance_on', 'The main site and dashboard are closed for maintenance. Short links and lnks.page pages keep working, and this wizard stays open.')) . '</p></div>'; // What is happening.

        if ($g2mlSetupTestCopy === false) // A test copy cannot change the live switch.
        {
            $g2mlSetupBody .= g2ml_setupForm('maintenance_off', '', g2ml_wizardText('setup.maintenance_open', 'Open the site to visitors now'), 'secondary'); // The way back.
        }
    }

    // The screens for what was let in to do. The plan engine changes the connection's session settings (#399), so it
    // is only ever used here, after the access checks above.
    if ($g2mlSetupGrant['mode'] === 'restore') // Only the restore screen (#456).
    {
        $g2mlSetupBody .= g2ml_restoreBody($g2mlSetupInstall, $g2mlSetupRestored, $g2mlSetupClosed, true);
    }
    elseif ($g2mlSetupGrant['mode'] === 'install') // A new installation.
    {
        $g2mlSetupBody .= g2ml_installBody($g2mlSetupInstall);
    }
    elseif ($g2mlSetupGrant['mode'] === 'signin' || $g2mlSetupGrant['mode'] === 'unlocked') // A working or newly built site.
    {
        $g2mlSetupCanFinish = g2ml_installCanFinish($g2mlSetupInstall); // Built, not yet locked.
        $g2mlSetupOld       = ''; // The old-data stage.

        if ($g2mlSetupTestCopy === false && g2ml_oldStageSiteBuilt($g2mlSetupInstall)) // Never on a test copy.
        {
            if ($g2mlSetupGrant['mode'] === 'signin') // Only an account can run it.
            {
                $g2mlSetupOld = $g2mlSetupOldExtra . g2ml_oldStageBody($g2mlSetupInstall, $g2mlSetupCanFinish);
            }
            else // A recovery code has no account.
            {
                $g2mlSetupOld = '<p>' . g2ml_setupE(g2ml_wizardText('setup.old_needs_signin', 'To bring old data across, leave the wizard and sign in with a global administrator account.')) . '</p>';
            }
        }

        if ($g2mlSetupCanFinish === true) // The lock file is still to be written.
        {
            $g2mlSetupBody .= $g2mlSetupOld . g2ml_installFinishBody($g2mlSetupInstall);
        }
        else // An installed site: what waits after new files, then the old data.
        {
            $g2mlSetupUpgrade = g2ml_upgradeBody($g2mlSetupInstall, $g2mlSetupGrant); // Worked out first, before the restore screen loads more of the site.

            if ($g2mlSetupGrant['mode'] === 'unlocked') // Came in with a code, so may also restore (#456).
            {
                $g2mlSetupBody .= g2ml_restoreBody($g2mlSetupInstall, $g2mlSetupRestored, $g2mlSetupClosed, false);
            }

            $g2mlSetupBody .= $g2mlSetupUpgrade . $g2mlSetupOld;
        }
    }
    else // A recovery code: repair by running what waits, or restore an administrator.
    {
        $g2mlSetupUpgrade = g2ml_upgradeBody($g2mlSetupInstall, $g2mlSetupGrant); // Worked out first.
        $g2mlSetupBody   .= g2ml_restoreBody($g2mlSetupInstall, $g2mlSetupRestored, $g2mlSetupClosed, false) . $g2mlSetupUpgrade; // Restoring comes first on the page (#456).
    }

    $g2mlSetupBody .= g2ml_setupForm('sign_out', '', g2ml_wizardText('setup.sign_out', 'Leave the setup wizard'), 'secondary'); // Leave.
}
elseif ($g2mlSetupMode === 'install') // A new site.
{
    $g2mlSetupTitle = g2ml_wizardText('setup.install_title', 'Install Go2My.Link'); // The heading.

    if (g2ml_wizardInstallTokenEnsure($g2mlSetupFiles['install']) !== true) // The code file could not be made.
    {
        g2ml_wizardLog('the install code file could not be made or read'); // Logged.
        $g2mlSetupBody .= '<div class="problem" role="alert"><p>' . g2ml_setupE(g2ml_wizardText('setup.install_no_file', 'The install code could not be written to the server. Make sure the folder web/_auth_keys exists and that PHP can write to it, then reload this page.')) . '</p></div>'; // Said.
    }

    $g2mlSetupBody .= '<p>' . g2ml_setupE(g2ml_wizardText('setup.install_intro', 'To prove that you control this server, open the file web/_auth_keys/.install_token on the server (with SFTP or your host\'s file manager), copy the code inside it and paste it below.')) . '</p>'; // What to do.
    $g2mlSetupBody .= g2ml_setupForm('install_code', g2ml_setupCodeField('install-code', g2ml_wizardText('setup.install_label', 'Install code'), g2ml_wizardText('setup.code_hint', '64 letters and numbers.')), g2ml_wizardText('setup.continue', 'Continue')); // The form.
}
elseif ($g2mlSetupMode === 'signin' && $g2mlSetupRestoreAsked === true) // Forgotten password: prove control of the server (#456).
{
    $g2mlSetupTitle = g2ml_wizardText('setup.restore_title', 'Restore an administrator'); // The heading.

    $g2mlSetupBody .= '<p>' . g2ml_setupE(g2ml_wizardText('setup.restore_how', 'Use this when a global administrator cannot get in. Press the button to write a recovery code to the file web/_auth_keys/.setup_recovery_token on the server. Open that file with SFTP or your host\'s file manager, copy the code and paste it below. The code works once, for 60 minutes.')) . '</p>'; // What to do.
    $g2mlSetupBody .= g2ml_setupForm('recovery_make', '', g2ml_wizardText('setup.recovery_make', 'Make a recovery code'), 'secondary'); // Make one.
    $g2mlSetupBody .= g2ml_setupForm('recovery_use', g2ml_setupCodeField('recovery-code', g2ml_wizardText('setup.recovery_label', 'Recovery code'), g2ml_wizardText('setup.code_hint', '64 letters and numbers.')), g2ml_wizardText('setup.continue', 'Continue')); // Use one.
    $g2mlSetupBody .= '<p><a href="./">' . g2ml_setupE(g2ml_wizardText('setup.restore_back', 'Back to the sign-in')) . '</a></p>'; // The way back.
}
elseif ($g2mlSetupMode === 'signin') // A working site.
{
    $g2mlSetupTitle = g2ml_wizardText('setup.signin_title', 'Sign in to the setup wizard'); // The heading.

    $g2mlSetupFields = '<label for="setup-login">' . g2ml_setupE(g2ml_wizardText('setup.login_label', 'User name or e-mail address')) . '</label>' // The label.
        . '<input type="text" id="setup-login" name="login" value="" required="required" autocomplete="username" spellcheck="false" autocapitalize="off">' // The field.
        . '<label for="setup-password">' . g2ml_setupE(g2ml_wizardText('setup.password_label', 'Password')) . '</label>' // The label.
        . '<input type="password" id="setup-password" name="password" value="" required="required" autocomplete="current-password">'; // The field.

    $g2mlSetupBody .= '<p>' . g2ml_setupE(g2ml_wizardText('setup.signin_intro', 'Only a global administrator can use the setup wizard. Type your sign-in details again, even if you are signed in to the dashboard.')) . '</p>'; // Why.
    $g2mlSetupBody .= g2ml_setupForm('sign_in', $g2mlSetupFields, g2ml_wizardText('setup.sign_in', 'Sign in')); // The form.

    if ($g2mlSetupTestCopy === false) // A test copy restores nobody (D-029).
    {
        $g2mlSetupBody .= '<p><a href="?way=restore">' . g2ml_setupE(g2ml_wizardText('setup.restore_offer', 'Forgotten the password? Restore an administrator')) . '</a></p>'; // The other way in (#456).
    }
}
else // 'recovery' or 'unlock'.
{
    if ($g2mlSetupMode === 'unlock') // Too many wrong passwords.
    {
        $g2mlSetupTitle = g2ml_wizardText('setup.unlock_title', 'The setup wizard\'s sign-in is locked'); // The heading.
        $g2mlSetupBody .= '<p>' . g2ml_setupE(g2ml_wizardText('setup.unlock_intro', 'There have been too many wrong passwords, so nobody can sign in to the setup wizard until somebody who controls the server types a recovery code.')) . '</p>'; // Why.

        if ($g2mlSetupTestCopy === false) // On a live copy the code also lets the person in (D-137).
        {
            $g2mlSetupBody .= '<p>' . g2ml_setupE(g2ml_wizardText('setup.unlock_lets_in', 'The code unlocks the sign-in and lets you into the wizard.')) . '</p>'; // What it does.
        }
    }
    else
    {
        $g2mlSetupTitle = g2ml_wizardText('setup.recovery_title', 'Recover the setup wizard'); // The heading.
        $g2mlSetupBody .= '<p>' . g2ml_setupE(g2ml_wizardText('setup.recovery_intro', 'Nobody can sign in to the setup wizard right now: the database cannot be reached, or no global administrator account can sign in.')) . '</p>'; // Why.
    }

    if (g2ml_oldImportLockState($g2mlSetupFiles['lock']) === 'absent') // Perhaps a new site with wrong database details.
    {
        $g2mlSetupBody .= '<p>' . g2ml_setupE(g2ml_wizardText('setup.recovery_new_site', 'If this is a new installation, correct the database details in web/_auth_keys/auth_creds.php, then reload this page. Before you change that file, keep a copy of it. Never delete it: it holds the only copy of the keys that unlock the site\'s encrypted data.')) . '</p>'; // The way out.
    }

    $g2mlSetupBody .= '<p>' . g2ml_setupE(g2ml_wizardText('setup.recovery_how', 'Press the button to write a recovery code to the file web/_auth_keys/.setup_recovery_token on the server. Open that file with SFTP or your host\'s file manager, copy the code and paste it below. The code works once, for 60 minutes.')) . '</p>'; // What to do.
    $g2mlSetupBody .= g2ml_setupForm('recovery_make', '', g2ml_wizardText('setup.recovery_make', 'Make a recovery code'), 'secondary'); // Make one.
    $g2mlSetupBody .= g2ml_setupForm('recovery_use', g2ml_setupCodeField('recovery-code', g2ml_wizardText('setup.recovery_label', 'Recovery code'), g2ml_wizardText('setup.code_hint', '64 letters and numbers.')), g2ml_wizardText('setup.continue', 'Continue')); // Use one.
}

if ($g2mlSetupMethod !== 'HEAD') // A HEAD request gets the headers only.
{
    g2ml_setupPage($g2mlSetupTitle, $g2mlSetupBody); // The page.
}

if ($g2mlSetupRestored !== null && $g2mlSetupRestored['tell'] !== null) // A reset link was made (#456).
{
    g2ml_restoreTellAfterPage($g2mlSetupRestored['tell']); // The notices go after the page.
}
