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
 * 🚧 Go2My.Link — Only named people may use the test copies (#357, D-087)
 * ============================================================================
 *
 * The test copies (alpha, beta and release-candidate) share the live database
 * (D-029), so anyone who can use one can change real data. The owner decided
 * that only named people may use them. This file holds the whole rule:
 *
 *   1. WHICH COPY IS GATED. A copy whose folder or .g2ml-channel file names a
 *      test copy is gated, whatever address reaches it. A copy that nothing
 *      identifies is gated only when it is reached by a test address on one of
 *      our own domains (alpha.go2my.link and so on). The live copy is NEVER
 *      gated, and neither is an organisation's own domain or a local address.
 *      One exception for local development: a test-named copy run with PHP's
 *      built-in server (php -S) on a local address, which hosting never uses.
 *
 *   2. WHO MAY USE IT. A signed-in global administrator always may. Anyone
 *      else only when named for that copy in tblTestCopyAccess. The check
 *      fails closed: with the database unreachable nobody is let in, and with
 *      the table missing only global administrators are.
 *
 *   3. WHAT EVERY REQUEST GETS. page_init.php calls g2ml_testGateEnforce() at
 *      its end. A web page that is refused gets a 401 page with a sign-in form
 *      (or 403 for a signed-in person who is not named), never stored by the
 *      browser and never indexed. An API call gets JSON; a timed-job call gets
 *      a line of text. API keys are checked in g2ml_apiVerifyKey(): a key works
 *      on a test copy only when its owner may use that copy. The API reference
 *      pages and the holding pages start the application on a test copy only,
 *      so the same check covers them (_includes/test_gate_standalone.php).
 *
 *   4. ONE SIGN-IN, HANDED OVER. Each test address has its own sign-in cookie,
 *      so the main test site offers a one-time hand-over to the copy's other
 *      addresses (dashboard, short links, LinksPage). The hand-over is signed,
 *      single-use, lasts one minute, is bound to the copy and the address, is
 *      accepted only when the browser says it was posted from the copy's main
 *      address (the Origin header), is checked against the database and never
 *      carries a password.
 *
 *   4a. SIGNING IN THROUGH GO2MY.LINK (#158, D-057, D-072, D-111). Each test
 *      site has a sign-in choice, set on the live /staff/test-access page:
 *      "stay" (the default: its own form), "live" or "shared" (sign in on
 *      go2my.link and be handed straight back). Only then is a hand-over
 *      posted from https://go2my.link accepted, and only to the copy's main
 *      address. Only the live copy makes those hand-overs; no test copy ever
 *      starts a live sign-in. See the section "How people sign in on each
 *      test site" below.
 *
 *   5. STATIC FILES. The web server serves pictures, styles and scripts
 *      without PHP. On a test copy the upload script writes a rule into each
 *      .htaccess that asks for a cookie holding a long random code (the
 *      "hidden pass"), and writes the same code to .g2ml-static-pass at the top
 *      of the copy. A person who is let in gets that cookie. The live copy never
 *      gets the rule (scripts/test-copy-pass.sh, scripts/sftp-deploy.sh).
 *
 * Dependencies: environment.php, log_redaction.php. The database functions,
 * the session functions and loginUser() are used when they are loaded.
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @author     MWBM Partners Ltd (MWservices)
 * @since      v1.0.0 — Launch Hardening (#357)
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// Compares the real resolved paths, not just the file names (#198).
// realpath('') returns the current folder, hence the empty check.
$g2mlGuardScriptPath = ''; // Empty until read.

if (isset($_SERVER['SCRIPT_FILENAME']) && is_string($_SERVER['SCRIPT_FILENAME'])) // The script being run is known.
{
    $g2mlGuardScriptPath = $_SERVER['SCRIPT_FILENAME']; // Its path.
}

if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__)) // This file was asked for directly.
{
    header('Location: https://go2my.link'); // Send the visitor away.
    exit; // Nothing else runs.
}

unset($g2mlGuardScriptPath); // Tidy up.

// The role that counts now, not just the stored one (#382)
require_once __DIR__ . DIRECTORY_SEPARATOR . 'effective_role.php';

// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347).
require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php'; // Logging.

// Which copy is running, and the test addresses.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'environment.php'; // The copy rules.

// How long a hand-over lasts, in seconds.
if (!defined('G2ML_TEST_GATE_HANDOVER_SECONDS')) // Not set elsewhere.
{
    define('G2ML_TEST_GATE_HANDOVER_SECONDS', 60); // About one minute.
}

// The file, at the top of a test copy, that holds the hidden pass.
if (!defined('G2ML_TEST_GATE_PASS_FILE')) // Not set elsewhere.
{
    define('G2ML_TEST_GATE_PASS_FILE', '.g2ml-static-pass'); // Written by the upload.
}

// The database's error number for "table does not exist".
if (!defined('G2ML_TEST_GATE_NO_TABLE_ERROR')) // Not set elsewhere.
{
    define('G2ML_TEST_GATE_NO_TABLE_ERROR', 1146); // ER_NO_SUCH_TABLE.
}

// ============================================================================
// 🧭 Which copy is gated (pure)
// ============================================================================

/**
 * PURE — the test copy a web address names, but only on one of our own
 * domains. Local names (localhost, *.local) and every other domain name none.
 *
 * @param  string $hostname  The Host header, which may carry a port number.
 * @return string|null       'alpha', 'beta', 'rc', or null.
 */
function g2ml_testGateHostCopy(string $hostname): ?string
{
    $name = strtolower(trim($hostname)); // Lower case, no spaces.
    $name = (string) preg_replace('/:[0-9]+$/', '', $name); // No port number.
    $name = rtrim($name, '.'); // No trailing dot.

    foreach (['go2my.link', 'g2my.link', 'lnks.page'] as $ownDomain) // Our own domains only.
    {
        $suffix = '.' . $ownDomain; // The ending to look for.

        if (str_ends_with($name, $suffix)) // The address is under this domain.
        {
            $labels = explode('.', substr($name, 0, -strlen($suffix))); // The parts in front of it.

            foreach (['alpha', 'beta', 'rc'] as $copyName) // Each test copy.
            {
                if (in_array($copyName, $labels, true)) // One part is exactly its name.
                {
                    return $copyName; // A test address.
                }
            }

            return null; // Our domain, but a live address.
        }
    }

    return null; // Not one of our domains.
}

/**
 * PURE — whether an address is a local one (localhost, a loopback address or
 * a name ending in .localhost or .local).
 *
 * @param  string $hostname  The Host header, which may carry a port number.
 * @return bool
 */
function g2ml_testGateIsLocalHost(string $hostname): bool
{
    $name = strtolower(trim($hostname)); // Lower case, no spaces.

    if ($name === '::1') // The IPv6 loopback address, written without brackets.
    {
        return true; // Local.
    }

    if (str_starts_with($name, '[')) // An IPv6 address in brackets.
    {
        $name = (string) preg_replace('/^\[(.*)\](:[0-9]+)?$/', '$1', $name); // Without the brackets and port.
    }
    else
    {
        $name = (string) preg_replace('/:[0-9]+$/', '', $name); // No port number.
    }

    $name = rtrim($name, '.'); // No trailing dot.

    if (in_array($name, ['localhost', '127.0.0.1', '::1'], true)) // The usual local names.
    {
        return true; // Local.
    }

    return (str_ends_with($name, '.localhost') || str_ends_with($name, '.local')); // Local names.
}

/**
 * PURE — which test copy a request must be gated as, or null when it is not
 * gated at all.
 *
 * @param  string $channel          From g2ml_copyChannel(): 'live', 'alpha',
 *                                  'beta', 'rc' or 'unknown'.
 * @param  string $hostname         The Host header.
 * @param  string $serverInterface  The value of PHP_SAPI.
 * @return string|null              'alpha', 'beta', 'rc', or null.
 */
function g2ml_testGateCopyFor(string $channel, string $hostname, string $serverInterface): ?string
{
    if ($channel === 'live') // The live copy.
    {
        return null; // Never gated, whatever address reaches it.
    }

    if (g2ml_isTestEnvironment($channel)) // The folder or marker names a test copy.
    {
        // Local development only: PHP's own server on a local address.
        if ($serverInterface === 'cli-server' && g2ml_testGateIsLocalHost($hostname)) // php -S on this machine.
        {
            return null; // Not gated.
        }

        return $channel; // Gated as that copy, whatever the address.
    }

    return g2ml_testGateHostCopy($hostname); // Unmarked: only a test address is gated.
}

/**
 * The test copy the current request is gated as, or null.
 *
 * @return string|null
 */
function g2ml_testGateCurrentCopy(): ?string
{
    $hostname = ''; // No address until read.

    if (isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST'])) // An address was sent.
    {
        $hostname = $_SERVER['HTTP_HOST']; // The address asked for.
    }

    return g2ml_testGateCopyFor(g2ml_currentCopyChannel(), $hostname, PHP_SAPI); // Decide.
}

// ============================================================================
// ⚖️ The verdict (pure)
// ============================================================================

/**
 * PURE — the answer for one request.
 *
 * @param  string|null $copy     From g2ml_testGateCopyFor().
 * @param  int         $userUID  The signed-in account, or 0.
 * @param  string      $lookup   From g2ml_testGateAccountLookup(): 'admin',
 *                               'named', 'not_named', 'no_table', 'no_user'
 *                               or 'db_down'.
 * @return string                'open' (not gated), 'allowed', 'sign_in',
 *                               'refused' or 'unavailable'.
 */
function g2ml_testGateVerdict(?string $copy, int $userUID, string $lookup): string
{
    if ($copy === null) // Not a gated copy.
    {
        return 'open'; // Nothing to check.
    }

    if ($lookup === 'db_down') // The database could not answer.
    {
        return 'unavailable'; // Fail closed.
    }

    if ($userUID <= 0 || $lookup === 'no_user') // Nobody is signed in.
    {
        return 'sign_in'; // Ask them to sign in.
    }

    if ($lookup === 'admin' || $lookup === 'named') // A global administrator, or named for this copy.
    {
        return 'allowed'; // Let them in.
    }

    if ($lookup === 'not_named' || $lookup === 'no_table') // Not named, or no list to be named on.
    {
        return 'refused'; // Signed in, but not allowed.
    }

    return 'unavailable'; // Anything unexpected fails closed.
}

// ============================================================================
// 🎫 The hidden pass for static files
// ============================================================================

/**
 * PURE — the name of the hidden-pass cookie for a test copy.
 *
 * @param  string $copy  'alpha', 'beta' or 'rc'.
 * @return string
 */
function g2ml_testGatePassCookieName(string $copy): string
{
    return 'G2ML_TEST_PASS_' . strtoupper($copy); // One per copy.
}

/**
 * PURE — whether a code has the shape the upload writes: 64 lower-case
 * hexadecimal characters.
 *
 * @param  mixed $code  The value to check.
 * @return bool
 */
function g2ml_testGatePassShapeOK(mixed $code): bool
{
    if (!is_string($code)) // Not text.
    {
        return false; // Wrong shape.
    }

    return (preg_match('/\A[0-9a-f]{64}\z/', $code) === 1); // Exactly 64 hexadecimal characters.
}

/**
 * The copy's hidden-pass code, read from .g2ml-static-pass at the top of the
 * copy. '' when there is no such file or it is malformed.
 *
 * @param  string $root  The copy's top folder (web/ in the repository).
 * @return string
 */
function g2ml_testGatePassCode(string $root): string
{
    $file = $root . DIRECTORY_SEPARATOR . G2ML_TEST_GATE_PASS_FILE; // Where the upload writes it.

    if (!is_file($file) || !is_readable($file)) // Not there.
    {
        return ''; // No code.
    }

    $code = trim((string) file_get_contents($file)); // The code, without the line end.

    if (!g2ml_testGatePassShapeOK($code)) // Malformed.
    {
        return ''; // Treated as no code.
    }

    return $code; // The code.
}

/**
 * The copy's top folder: G2ML_ROOT when the page start-up set it, otherwise
 * the folder above this file.
 *
 * @return string
 */
function g2ml_testGateRoot(): string
{
    if (defined('G2ML_ROOT')) // Set by the entry point.
    {
        return (string) constant('G2ML_ROOT'); // Use it.
    }

    return dirname(__DIR__); // web/ in the repository.
}

/**
 * Send or remove the hidden-pass cookie.
 *
 * @param  string $copy   'alpha', 'beta' or 'rc'.
 * @param  bool   $grant  True to give the pass, false to take it away.
 * @return void
 */
function g2ml_testGateSetPass(string $copy, bool $grant): void
{
    if (headers_sent()) // Too late to send a cookie.
    {
        return; // Nothing can be done.
    }

    $name    = g2ml_testGatePassCookieName($copy); // The cookie's name.
    $current = null; // The value the browser sent, if any.

    if (isset($_COOKIE[$name])) // The browser sent one.
    {
        $current = $_COOKIE[$name]; // Its value.
    }

    $environment = $copy; // The copy decides the cookie's Secure flag.

    $options = [ // The same care as the sign-in cookie.
        'path'     => '/',                                              // The whole address.
        'domain'   => '',                                               // This address only.
        'secure'   => g2ml_sessionCookieSecure($environment, $_SERVER), // HTTPS only when the request used it.
        'httponly' => true,                                             // Not readable by scripts.
        'samesite' => 'Lax',                                            // Not sent by other sites' forms.
    ];

    if (!$grant) // Take it away.
    {
        if ($current !== null) // Only when the browser holds one.
        {
            $options['expires'] = 1; // Long past.
            setcookie($name, '', $options); // Delete it.
        }

        return; // Done.
    }

    $code = g2ml_testGatePassCode(g2ml_testGateRoot()); // The copy's code.

    if ($code === '') // The upload wrote none (local copies, tests).
    {
        return; // Nothing to give.
    }

    if (is_string($current) && hash_equals($code, $current)) // The browser already holds it.
    {
        return; // Nothing to change.
    }

    $options['expires'] = 0; // Until the browser closes, like the sign-in cookie.
    setcookie($name, $code, $options); // Give the pass.
}

/**
 * Whether a test copy's plain files are left open: there is no pass code, or a
 * web root's .htaccess does not hold the rule with that code. This happens when
 * the copy was put on the server by anything other than the upload script. It
 * reads five small files and needs no database. It cannot tell whether the web
 * server obeys the rule.
 *
 * @param  string $root  The copy's top folder.
 * @param  string $copy  'alpha', 'beta' or 'rc'.
 * @return bool
 */
function g2ml_testGateStaticRuleMissing(string $root, string $copy): bool
{
    $code = g2ml_testGatePassCode($root); // The code the upload wrote.

    if ($code === '') // None, or malformed.
    {
        return true; // No rule can be working.
    }

    $wanted = g2ml_testGatePassCookieName($copy) . '=' . $code; // As the rule names it.

    foreach (['Go2My.Link/public_html', 'Go2My.Link/_admin/public_html', 'G2My.Link/public_html', 'Lnks.page/public_html'] as $webRoot) // Each web root with a rule.
    {
        $file = $root . DIRECTORY_SEPARATOR . $webRoot . DIRECTORY_SEPARATOR . '.htaccess'; // Its rules file.

        if (!is_file($file) || !is_readable($file)) // Not there.
        {
            return true; // No rule.
        }

        if (!str_contains((string) file_get_contents($file), $wanted)) // No rule, or an old code.
        {
            return true; // Left open, or refusing everyone's files.
        }
    }

    return false; // The rule is written everywhere.
}

// ============================================================================
// 🔎 Who may use the copy (database)
// ============================================================================

/**
 * Whether a database fault means the table is missing.
 *
 * @param  \Throwable $fault  The fault.
 * @return bool
 */
function g2ml_testGateTableMissing(\Throwable $fault): bool
{
    return ($fault instanceof \mysqli_sql_exception && $fault->getCode() === G2ML_TEST_GATE_NO_TABLE_ERROR); // Only that exact number.
}

/**
 * Run one SELECT and return its rows. Faults are thrown, not hidden, so the
 * caller can tell a missing table from a database that is down.
 *
 * @param  string             $sql     The statement, with ? places.
 * @param  string             $types   The bind types.
 * @param  array<int, mixed>  $params  The values.
 * @return array<int, array<string, mixed>>
 */
function g2ml_testGateSelect(string $sql, string $types = '', array $params = []): array
{
    $db = null; // No connection yet.

    if (function_exists('getDB')) // The database functions are loaded.
    {
        $db = getDB(); // The shared connection.
    }

    if (!($db instanceof \mysqli)) // No connection.
    {
        throw new \RuntimeException('No database connection.'); // Treated as "down".
    }

    $statement = $db->prepare($sql); // Prepare it.

    if ($statement === false) // Could not be prepared (reporting is off).
    {
        throw new \mysqli_sql_exception($db->error, $db->errno); // Report the same way.
    }

    if ($types !== '') // There are values.
    {
        $statement->bind_param($types, ...$params); // Bind them.
    }

    $statement->execute(); // Run it.
    $result = $statement->get_result(); // Its rows.

    if ($result === false) // No result set.
    {
        $statement->close(); // Release it.
        throw new \mysqli_sql_exception($db->error, $db->errno); // Report it.
    }

    $rows = $result->fetch_all(MYSQLI_ASSOC); // Every row.
    $statement->close(); // Release it.

    return $rows; // Hand them back.
}

/**
 * Who an account is, for one test copy.
 *
 * When a session token is given, the account must also have that sign-in
 * session open and in date, as for the debug panel (#319).
 *
 * @param  int         $userUID       The account.
 * @param  string      $copy          'alpha', 'beta' or 'rc'.
 * @param  string|null $sessionToken  The plaintext session token, or null to
 *                                    check the account only (API keys).
 * @return string  'admin', 'named', 'not_named', 'no_table', 'no_user' or 'db_down'.
 */
function g2ml_testGateAccountLookup(int $userUID, string $copy, ?string $sessionToken): string
{
    if ($userUID <= 0) // Nobody.
    {
        return 'no_user'; // Nothing to look up.
    }

    try
    {
        if ($sessionToken !== null) // A browser sign-in: the session must be live too.
        {
            $rows = g2ml_testGateSelect( // The account, through its open session.
                'SELECT ' . g2ml_effectiveRoleSQL('u') . ' AS `role` FROM `tblUserSessions` AS `s` INNER JOIN `tblUsers` AS `u` ON `u`.`userUID` = `s`.`userUID` '
                . 'WHERE `s`.`sessionToken` = ? AND `s`.`userUID` = ? AND `s`.`isActive` = 1 AND `s`.`expiresAt` > NOW() '
                . 'AND `u`.`isActive` = 1 AND `u`.`isSuspended` = 0 LIMIT 1',
                'si', // Text, then a number.
                [hash('sha256', $sessionToken), $userUID] // The stored form of the token, and the account.
            );
        }
        else
        {
            $rows = g2ml_testGateSelect( // The account alone.
                'SELECT ' . g2ml_effectiveRoleSQL('u') . ' AS `role` FROM `tblUsers` AS `u` WHERE `u`.`userUID` = ? AND `u`.`isActive` = 1 AND `u`.`isSuspended` = 0 LIMIT 1',
                'i', // A number.
                [$userUID] // The account.
            );
        }
    }
    catch (\Throwable $fault) // The database could not answer.
    {
        g2ml_serverLog('[Go2My.Link] WARNING: the test-site check could not read the account, so the request was refused: ' . $fault->getMessage()); // Say why.
        return 'db_down'; // Fail closed.
    }

    if (count($rows) === 0) // No such live sign-in, or the account is closed.
    {
        return 'no_user'; // Treated as not signed in.
    }

    if ((string) $rows[0]['role'] === 'GlobalAdmin') // A global administrator.
    {
        return 'admin'; // Always allowed.
    }

    try
    {
        $named = g2ml_testGateSelect( // Is the account on this copy's list?
            'SELECT 1 AS `found` FROM `tblTestCopyAccess` WHERE `userUID` = ? AND `copyName` = ? LIMIT 1',
            'is', // A number, then text.
            [$userUID, $copy] // The account and the copy.
        );
    }
    catch (\Throwable $fault) // The database could not answer.
    {
        if (g2ml_testGateTableMissing($fault)) // The table is not there yet.
        {
            g2ml_serverLog('[Go2My.Link] WARNING: tblTestCopyAccess is missing, so only global administrators may use this test site. Apply migration 057 (#357).'); // Say what to do.
            return 'no_table'; // Only global administrators.
        }

        g2ml_serverLog('[Go2My.Link] WARNING: the test-site check could not read the list of named people, so the request was refused: ' . $fault->getMessage()); // Say why.
        return 'db_down'; // Fail closed.
    }

    if (count($named) > 0) // Named for this copy.
    {
        return 'named'; // Allowed.
    }

    return 'not_named'; // Not on the list.
}

/**
 * Whether an API key's owner may use the copy that is running. Always true
 * where no gate applies (the live copy).
 *
 * @param  int $ownerUserUID  The key's owner.
 * @return bool
 */
function g2ml_testGateApiKeyAllowed(int $ownerUserUID): bool
{
    $copy = g2ml_testGateCurrentCopy(); // Which copy, if gated.

    $GLOBALS['_g2ml_test_gate_key_unchecked'] = false; // Nothing has failed for this key yet.

    if ($copy === null) // Not gated.
    {
        return true; // Every key works as before.
    }

    $lookup  = g2ml_testGateAccountLookup($ownerUserUID, $copy, null); // Who owns the key.
    $verdict = g2ml_testGateVerdict($copy, $ownerUserUID, $lookup); // The answer.

    if ($verdict === 'unavailable') // The database could not say (#434).
    {
        $GLOBALS['_g2ml_test_gate_key_unchecked'] = true; // Not the same as "no".
    }

    return ($verdict === 'allowed'); // Only an allowed owner.
}

/**
 * Did the last g2ml_testGateApiKeyAllowed() answer no only because the database
 * could not be read (#434)?
 *
 * @return bool
 */
function g2ml_testGateApiKeyUnchecked(): bool
{
    return (isset($GLOBALS['_g2ml_test_gate_key_unchecked']) && $GLOBALS['_g2ml_test_gate_key_unchecked'] === true); // Set just above.
}

// ============================================================================
// 🤝 The hand-over between a copy's addresses
// ============================================================================

/**
 * PURE — a test copy's four addresses.
 *
 * @param  string $copy  'alpha', 'beta' or 'rc'.
 * @return array<string, string>  'main', 'admin', 'shortlinks', 'linkspage' => host name.
 */
function g2ml_testGateCopyHosts(string $copy): array
{
    return [ // As listed in docs/DEPLOYMENT.md.
        'main'       => $copy . '.go2my.link',       // The main site.
        'admin'      => $copy . '.admin.go2my.link', // The dashboard.
        'shortlinks' => $copy . '.g2my.link',        // The short links.
        'linkspage'  => $copy . '.lnks.page',        // LinksPage.
    ];
}

/**
 * PURE — the host name of a request, lower case, with no port number.
 *
 * @param  string $hostname  The Host header.
 * @return string
 */
function g2ml_testGateNormaliseHost(string $hostname): string
{
    $name = strtolower(trim($hostname)); // Lower case, no spaces.
    $name = (string) preg_replace('/:[0-9]+$/', '', $name); // No port number.

    return rtrim($name, '.'); // No trailing dot.
}

/**
 * The key the hand-over signature is made with, or '' when the site has no
 * secret to make one from (then no hand-over is offered or accepted).
 *
 * @return string
 */
function g2ml_testGateHandOverKey(): string
{
    if (!defined('ENCRYPTION_SALT')) // No secret in the credentials file.
    {
        return ''; // No key.
    }

    $secret = (string) constant('ENCRYPTION_SALT'); // The site's own secret.

    if (strlen($secret) < 32) // Too short to trust.
    {
        return ''; // No key.
    }

    return hash_hmac('sha256', 'g2ml-test-hand-over-357', $secret); // A key used for nothing else.
}

/**
 * PURE — the signature of a hand-over: the nonce, bound to the copy and the
 * address it is for.
 *
 * @param  string $key    From g2ml_testGateHandOverKey().
 * @param  string $nonce  64 hexadecimal characters.
 * @param  string $copy   'alpha', 'beta' or 'rc'.
 * @param  string $host   The address it may be used on.
 * @return string         64 hexadecimal characters.
 */
function g2ml_testGateHandOverSignature(string $key, string $nonce, string $copy, string $host): string
{
    return hash_hmac('sha256', $nonce . '|' . $copy . '|' . $host, $key); // Signed together.
}

/**
 * PURE — split a presented hand-over into its nonce and signature, or null
 * when it does not have the right shape.
 *
 * @param  mixed $token  The value posted.
 * @return array{nonce: string, signature: string}|null
 */
function g2ml_testGateHandOverParts(mixed $token): ?array
{
    if (!is_string($token) || preg_match('/\A([0-9a-f]{64})\.([0-9a-f]{64})\z/', $token, $parts) !== 1) // Wrong shape.
    {
        return null; // Not a hand-over.
    }

    return ['nonce' => $parts[1], 'signature' => $parts[2]]; // The two halves.
}

/**
 * Make a hand-over for the signed-in person to one of the copy's other
 * addresses. Old hand-overs are tidied away at the same time.
 *
 * @param  int    $userUID     The signed-in account.
 * @param  string $copy        'alpha', 'beta' or 'rc'.
 * @param  string $targetHost  One of g2ml_testGateCopyHosts($copy).
 * @return string              The hand-over to post, or '' when none could be made.
 */
function g2ml_testGateHandOverCreate(int $userUID, string $copy, string $targetHost): string
{
    $key = g2ml_testGateHandOverKey(); // The signing key.

    if ($key === '' || $userUID <= 0 || !in_array($targetHost, g2ml_testGateCopyHosts($copy), true)) // Nothing safe to make.
    {
        return ''; // No hand-over.
    }

    $nonce     = bin2hex(random_bytes(32)); // 256 random bits.
    $signature = g2ml_testGateHandOverSignature($key, $nonce, $copy, $targetHost); // Bound to copy and address.

    if (!function_exists('dbInsert') || !function_exists('dbDelete')) // No database functions.
    {
        return ''; // Cannot be recorded, so not made.
    }

    // Used or expired hand-overs are no longer needed.
    dbDelete('DELETE FROM `tblTestCopyHandOvers` WHERE `expiresAt` < DATE_SUB(NOW(), INTERVAL 1 DAY)', '', []); // Tidy up.

    $saved = dbInsert( // Record it, so it can be used once.
        'INSERT INTO `tblTestCopyHandOvers` (`tokenHash`, `userUID`, `copyName`, `targetHost`, `expiresAt`) '
        . 'VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))',
        'sissi', // Text, number, text, text, number.
        [hash('sha256', $nonce), $userUID, $copy, $targetHost, G2ML_TEST_GATE_HANDOVER_SECONDS] // Only the nonce's fingerprint is stored.
    );

    if ($saved === false) // The database refused.
    {
        g2ml_serverLog('[Go2My.Link] ERROR: a test-site hand-over could not be recorded (#357).'); // Say so, without the token.
        return ''; // No hand-over.
    }

    return $nonce . '.' . $signature; // What the browser posts.
}

/**
 * PURE — whether a hand-over was posted from an address allowed to send one.
 * Browsers send the Origin header with a form posted to another address, and
 * the site's Referrer-Policy (strict-origin-when-cross-origin) leaves it in
 * place between two HTTPS addresses. So a missing one is refused too. This
 * stops another site making a visitor's browser post a hand-over made for
 * someone else.
 *
 * Two addresses are allowed:
 *   - the copy's own main address (https://alpha.go2my.link), always;
 *   - the live main site, https://go2my.link, only when this test site's
 *     sign-in choice is "live" or "shared" (#158, D-111), and only for a
 *     hand-over posted to the copy's main address. The caller reads the
 *     choice; an unreadable one is "stay", so it is refused.
 *
 * @param  mixed  $origin  The request's Origin header, or null.
 * @param  string $copy    The copy that is running.
 * @param  string $mode    The copy's sign-in choice (g2ml_testSignInMode()).
 * @param  string $host    This request's address (the Host header).
 * @return bool
 */
function g2ml_testGateHandOverOriginOK(mixed $origin, string $copy, string $mode = 'stay', string $host = ''): bool
{
    if (!is_string($origin)) // Not sent.
    {
        return false; // Refused.
    }

    $hosts = g2ml_testGateCopyHosts($copy); // The copy's addresses.

    if ($origin === 'https://' . $hosts['main']) // Exactly the copy's main address.
    {
        return true; // Allowed, as always.
    }

    if ($origin !== G2ML_TEST_SIGNIN_LIVE_ORIGIN) // Neither that nor go2my.link.
    {
        return false; // Refused.
    }

    if (!g2ml_testSignInModeAllowsLive($mode)) // This test site keeps its own sign-in.
    {
        return false; // Refused.
    }

    return (g2ml_testGateNormaliseHost($host) === $hosts['main']); // Only to the copy's main address.
}

/**
 * Record a refused hand-over in the server's log. The hand-over itself is never
 * passed in. Values the sender chose are cut short and stripped of anything
 * that could start a new log line.
 *
 * @param  string $reason  Why, in fixed words.
 * @param  string $copy    The copy that is running.
 * @param  string $host    This request's address.
 * @param  mixed  $origin  The Origin header, or null.
 * @return void
 */
function g2ml_testGateLogHandOverRefused(string $reason, string $copy, string $host, mixed $origin): void
{
    $from = '(none)'; // No Origin until read.

    if (is_string($origin)) // One was sent.
    {
        $from = substr((string) preg_replace('#[^A-Za-z0-9.:/\[\]_-]#', '?', $origin), 0, 100); // Safe to log.
    }

    $address = substr((string) preg_replace('#[^A-Za-z0-9.:\[\]_-]#', '?', $host), 0, 100); // Safe to log.

    g2ml_serverLog('[Go2My.Link] WARNING: a test-site hand-over was refused (' . $reason . '). Copy: ' . $copy . '; address: ' . $address . '; posted from: ' . $from . ' (#357).'); // Without the hand-over.
}

/**
 * Use a hand-over on this address: check the signature, then the database,
 * mark it used, and check the account may still use the copy.
 *
 * @param  mixed  $token  The value posted.
 * @param  string $copy   The copy that is running.
 * @param  string $host   This request's address.
 * @return int            The account to sign in, or 0.
 */
function g2ml_testGateHandOverRedeem(mixed $token, string $copy, string $host): int
{
    $parts = g2ml_testGateHandOverParts($token); // Its two halves.
    $key   = g2ml_testGateHandOverKey(); // The signing key.

    if ($parts === null || $key === '') // Wrong shape, or nothing to check with.
    {
        return 0; // Refused.
    }

    $host     = g2ml_testGateNormaliseHost($host); // As it was signed.
    $expected = g2ml_testGateHandOverSignature($key, $parts['nonce'], $copy, $host); // What it should be.

    if (!hash_equals($expected, $parts['signature'])) // Forged, or for another copy or address.
    {
        return 0; // Refused, without asking the database.
    }

    try
    {
        $rows = g2ml_testGateSelect( // The recorded hand-over, unused and in date.
            'SELECT `handOverUID`, `userUID` FROM `tblTestCopyHandOvers` WHERE `tokenHash` = ? AND `copyName` = ? '
            . 'AND `targetHost` = ? AND `usedAt` IS NULL AND `expiresAt` > NOW() LIMIT 1',
            'sss', // Three texts.
            [hash('sha256', $parts['nonce']), $copy, $host] // Its fingerprint, copy and address.
        );
    }
    catch (\Throwable $fault) // The database could not answer.
    {
        g2ml_serverLog('[Go2My.Link] WARNING: a test-site hand-over could not be checked: ' . $fault->getMessage()); // Say why.
        return 0; // Refused.
    }

    if (count($rows) === 0) // Unknown, used or expired.
    {
        return 0; // Refused.
    }

    $used = dbUpdate( // Mark it used; only one request can win.
        'UPDATE `tblTestCopyHandOvers` SET `usedAt` = NOW() WHERE `handOverUID` = ? AND `usedAt` IS NULL',
        'i', // A number.
        [(int) $rows[0]['handOverUID']] // Which one.
    );

    if ($used !== 1) // Another request used it first, or the database refused.
    {
        return 0; // Refused.
    }

    $userUID = (int) $rows[0]['userUID']; // Whose it is.
    $lookup  = g2ml_testGateAccountLookup($userUID, $copy, null); // May they still use the copy?

    if (g2ml_testGateVerdict($copy, $userUID, $lookup) !== 'allowed') // Removed, demoted or closed since.
    {
        return 0; // Refused.
    }

    return $userUID; // Sign this account in.
}

/**
 * Start a signed-in session for an account without a password, after a
 * hand-over. Fills the session as loginUser() does.
 *
 * @param  int $userUID  The account.
 * @return bool          False when the account or the session could not be set up.
 */
function g2ml_testGateSignInUser(int $userUID): bool
{
    // A sign-in needs a session: start it if it was put off (#369).
    if (function_exists('g2ml_sessionStartNow'))
    {
        g2ml_sessionStartNow(); // Started now, if it was put off.
    }

    if (!function_exists('dbSelectOne') || !function_exists('createUserSession') || session_status() !== PHP_SESSION_ACTIVE) // Nothing to sign in with.
    {
        return false; // Not signed in.
    }

    $user = dbSelectOne( // The account's details.
        'SELECT `u`.`userUID`, `u`.`orgHandle`, `u`.`email`, `u`.`firstName`, `u`.`lastName`, `u`.`displayName`, ' . g2ml_effectiveRoleSQL('u') . ' AS `role`, `u`.`emailVerified`, `u`.`avatarPath`, `u`.`timezone` ' // The role that counts now (#382).
        . 'FROM `tblUsers` AS `u` WHERE `u`.`userUID` = ? AND `isActive` = 1 AND `isSuspended` = 0 AND `emailVerified` = 1 AND `forcePasswordReset` = 0 LIMIT 1',
        'i', // A number.
        [$userUID] // Which account.
    );

    if (!is_array($user)) // Gone, closed, unconfirmed or told to reset its password.
    {
        return false; // Not signed in.
    }

    // A new session number against fixation, and nothing kept for the previous
    // person: the same first steps as every sign-in (session.php, #368).
    g2ml_signInFreshStart($userUID);

    // The database-backed session. A hand-over has no "Keep me signed in"
    // box, so it is an unticked sign-in, as before #368.
    $sessionToken = createUserSession($userUID, false, (string) $user['role']);

    if ($sessionToken === false) // The database refused.
    {
        g2ml_serverLog('[Go2My.Link] ERROR: a test-site hand-over could not start a session (#357).'); // Say so.
        return false; // Not signed in.
    }

    // The account's details, display choice and account types, filled as at
    // every other sign-in (session.php, #368).
    g2ml_signInFillSession($user);

    if (function_exists('logActivity')) // The activity log is loaded.
    {
        logActivity('login', 'success', 200, ['userUID' => $userUID, 'logData' => ['method' => 'test_site_hand_over']]); // Recorded as a sign-in, without the hand-over itself.
    }

    return true; // Signed in.
}

// ============================================================================
// 🔀 How people sign in on each test site (#158, D-057, D-072, D-111)
// ============================================================================
//
// A global administrator chooses, for each test site, on the LIVE page
// /staff/test-access (System settings auth.test_signin.alpha, .beta, .rc):
//
//   stay    The default. The test site's own sign-in form, as before.
//   live    The test site shows only a button. The person signs in on
//           go2my.link (typing the password there each time) and is brought
//           straight back by a hand-over that the LIVE site makes. Signing
//           out of the test site leaves them signed in on go2my.link.
//   shared  The same, plus someone already signed in on go2my.link gets in by
//           pressing one button there, and signing out on go2my.link also
//           ends their sign-ins on that test site.
//
// Never the reverse: nothing here, and nothing on a test copy, ever starts a
// sign-in on the live site. The settings start with "auth.", so every copy
// reads the live value and no test copy can change it (test_copy.php).
// Anything unknown counts as "stay". A choice that cannot be read refuses
// every way in that depends on it: go2my.link offers nothing and accepts no
// hand-over, and the test site's gate shows no password box (#380).
//
// Switching a test site back to "stay" ends every sign-in on it, so nobody
// stays in through a go2my.link sign-in the site no longer accepts (#380).

// The only address a hand-over may come from besides the test site's own.
if (!defined('G2ML_TEST_SIGNIN_LIVE_ORIGIN')) // Not set elsewhere.
{
    define('G2ML_TEST_SIGNIN_LIVE_ORIGIN', 'https://go2my.link'); // The live main site, exactly.
}

// How long after a password sign-in on go2my.link the way back still works,
// in seconds: time enough to accept the Terms first if asked (D-095).
if (!defined('G2ML_TEST_SIGNIN_FRESH_SECONDS')) // Not set elsewhere.
{
    define('G2ML_TEST_SIGNIN_FRESH_SECONDS', 600); // Ten minutes.
}

/**
 * PURE — the three choices, the default first.
 *
 * @return array<int, string>
 */
function g2ml_testSignInModes(): array
{
    return ['stay', 'live', 'shared']; // "stay" is the default (D-057).
}

/**
 * PURE — the setting that holds one test site's choice.
 *
 * @param  string $copy  'alpha', 'beta' or 'rc'.
 * @return string        For example auth.test_signin.alpha.
 */
function g2ml_testSignInSettingName(string $copy): string
{
    return 'auth.test_signin.' . $copy; // Starts with "auth.", so shared by every copy.
}

/**
 * PURE — a stored value as one of the three choices. Only an exact "live" or
 * "shared" counts; anything else, a missing value included, is "stay".
 *
 * @param  mixed $value  The stored value.
 * @return string        'stay', 'live' or 'shared'.
 */
function g2ml_testSignInModeFrom(mixed $value): string
{
    if ($value === 'live' || $value === 'shared') // One of the other two, exactly.
    {
        return $value; // As stored.
    }

    return 'stay'; // The default, for anything else.
}

/**
 * One test site's choice, read straight from the live settings table (not the
 * page's cache), so a fault is seen as a fault.
 *
 * @param  string $copy  'alpha', 'beta' or 'rc'.
 * @return string|null   'stay', 'live' or 'shared'; null when it cannot be read.
 */
function g2ml_testSignInModeRead(string $copy): ?string
{
    if (!in_array($copy, g2ml_testAccessCopies(), true)) // Not a test site.
    {
        return 'stay'; // Nothing else is possible.
    }

    try
    {
        $rows = g2ml_testGateSelect( // The site-wide rows of the setting.
            "SELECT `settingScope`, `settingValue`, `settingDefault` FROM `tblSettings` "
            . "WHERE `settingID` = ? AND `settingScope` IN ('System', 'Default') AND `settingScopeRef` IS NULL",
            's', // Text.
            [g2ml_testSignInSettingName($copy)] // Its name.
        );
    }
    catch (\Throwable $fault) // The database could not answer.
    {
        g2ml_serverLog('[Go2My.Link] WARNING: the test-site sign-in choice could not be read, so the test site keeps its own sign-in: ' . $fault->getMessage()); // Say why.
        return null; // Unreadable.
    }

    $chosen = null; // No value until found.

    foreach (['System', 'Default'] as $scope) // The usual order: System first.
    {
        foreach ($rows as $row) // Each row read.
        {
            if ($chosen === null && (string) $row['settingScope'] === $scope) // The first row of this scope.
            {
                $chosen = $row['settingValue']; // Its value.

                if ($chosen === null) // No value of its own.
                {
                    $chosen = $row['settingDefault']; // Its default.
                }

                if ($chosen === null) // Neither.
                {
                    $chosen = ''; // Counted as found, and as "stay".
                }
            }
        }
    }

    return g2ml_testSignInModeFrom($chosen); // "stay" when there is no row at all.
}

/**
 * One test site's choice; "stay" when it cannot be read.
 *
 * @param  string $copy  'alpha', 'beta' or 'rc'.
 * @return string        'stay', 'live' or 'shared'.
 */
function g2ml_testSignInMode(string $copy): string
{
    $mode = g2ml_testSignInModeRead($copy); // From the database.

    if ($mode === null) // Unreadable.
    {
        return 'stay'; // Fail safe: the test site keeps its own sign-in.
    }

    return $mode; // The choice.
}

/**
 * PURE — whether a choice lets go2my.link sign people in to the test site.
 *
 * @param  string $mode  From g2ml_testSignInMode().
 * @return bool
 */
function g2ml_testSignInModeAllowsLive(string $mode): bool
{
    return ($mode === 'live' || $mode === 'shared'); // Only these two.
}

/**
 * PURE — a test site named in a web address (?copy=), or null. Only the three
 * exact names are accepted, so the address can never lead anywhere else.
 *
 * @param  mixed $value  The value sent.
 * @return string|null   'alpha', 'beta', 'rc', or null.
 */
function g2ml_testSignInCopyFromQuery(mixed $value): ?string
{
    if (is_string($value) && in_array($value, g2ml_testAccessCopies(), true)) // Exactly one of the names.
    {
        return $value; // That test site.
    }

    return null; // Anything else.
}

/**
 * PURE — the page on go2my.link that brings a person back to a test site.
 *
 * @param  string $copy  'alpha', 'beta' or 'rc'.
 * @return string        A path on the live main site.
 */
function g2ml_testSignInReturnPath(string $copy): string
{
    return '/test-sites?copy=' . $copy; // On go2my.link.
}

/**
 * PURE — the test site a sign-in page's "redirect" value asks to go back to,
 * or null. Only the exact path g2ml_testSignInReturnPath() makes counts.
 *
 * @param  mixed $value  The redirect value.
 * @return string|null   'alpha', 'beta', 'rc', or null.
 */
function g2ml_testSignInCopyFromReturn(mixed $value): ?string
{
    if (!is_string($value)) // Not text.
    {
        return null; // Not a way back.
    }

    foreach (g2ml_testAccessCopies() as $copy) // Each test site.
    {
        if ($value === g2ml_testSignInReturnPath($copy)) // Exactly its way back.
        {
            return $copy; // That test site.
        }
    }

    return null; // Anything else.
}

/**
 * PURE — the address of go2my.link's sign-in page that comes back to a test
 * site afterwards.
 *
 * @param  string $copy  'alpha', 'beta' or 'rc'.
 * @return string
 */
function g2ml_testSignInLiveLoginURL(string $copy): string
{
    return G2ML_TEST_SIGNIN_LIVE_ORIGIN . '/login?redirect=' . rawurlencode(g2ml_testSignInReturnPath($copy)); // The live sign-in page.
}

/**
 * PURE — the address of go2my.link's page that opens a test site with the
 * sign-in already held there.
 *
 * @param  string $copy  'alpha', 'beta' or 'rc'.
 * @return string
 */
function g2ml_testSignInLiveContinueURL(string $copy): string
{
    return G2ML_TEST_SIGNIN_LIVE_ORIGIN . g2ml_testSignInReturnPath($copy); // The live page of test sites.
}

/**
 * PURE — whether a copy may act as "go2my.link" for the test sites: make their
 * hand-overs and end their shared sign-ins. Only the copy known to be live,
 * not reached by a test address (the same rule as the timed jobs, D-058).
 *
 * @param  string $channel      From g2ml_copyChannel().
 * @param  string $environment  From g2ml_resolveEnvironment().
 * @return bool
 */
function g2ml_testSignInLiveSideFor(string $channel, string $environment): bool
{
    return g2ml_jobsAllowed($channel, $environment); // Live only.
}

/**
 * g2ml_testSignInLiveSideFor() for the copy and request that are running now.
 *
 * @return bool
 */
function g2ml_testSignInLiveSideHere(): bool
{
    return g2ml_cleanupAllowed(); // The live copy, at a live address.
}

/**
 * The name people know a test site by.
 *
 * @param  string $copy  'alpha', 'beta' or 'rc'.
 * @return string        Plain text: escape it where it is printed.
 */
function g2ml_testSignInCopyLabel(string $copy): string
{
    if ($copy === 'alpha') // Alpha.
    {
        return g2ml_testGateText('test_access.copy_alpha', 'Alpha'); // Its name.
    }

    if ($copy === 'beta') // Beta.
    {
        return g2ml_testGateText('test_access.copy_beta', 'Beta'); // Its name.
    }

    return g2ml_testGateText('test_access.copy_rc', 'Release candidate'); // The release candidate.
}

/**
 * What a sign-in choice is called on the staff page, and what it does.
 *
 * @param  string $mode  'stay', 'live' or 'shared'.
 * @return array{label: string, help: string}  Plain text: escape it where printed.
 */
function g2ml_testSignInModeWords(string $mode): array
{
    if ($mode === 'live') // Sign in on go2my.link.
    {
        return [
            'label' => g2ml_testGateText('test_signin.choice_live', 'Sign in on go2my.link'), // Its name.
            'help'  => g2ml_testGateText('test_signin.choice_live_help', 'The test site shows only a button. People type their password on go2my.link each time and are brought straight back. Signing out of the test site leaves them signed in on go2my.link.'), // What it does.
        ];
    }

    if ($mode === 'shared') // One sign-in shared with go2my.link.
    {
        return [
            'label' => g2ml_testGateText('test_signin.choice_shared', 'One sign-in shared with go2my.link'), // Its name.
            'help'  => g2ml_testGateText('test_signin.choice_shared_help', 'As above, and someone already signed in on go2my.link gets in with one press of a button. Signing out on go2my.link signs them out of the test site too.'), // What it does.
        ];
    }

    return [ // The default.
        'label' => g2ml_testGateText('test_signin.choice_stay', 'Its own sign-in (the default)'), // Its name.
        'help'  => g2ml_testGateText('test_signin.choice_stay_help', 'People sign in on the test site itself, with their e-mail address and password. go2my.link plays no part.'), // What it does.
    ];
}

/**
 * Remember, on go2my.link, that the person has just signed in with their
 * password to go back to a test site (the "live" choice). Returns a random code
 * for the address of the way back; only its fingerprint is kept, and only in
 * this browser's own session, so another site cannot make use of it.
 *
 * @param  string $copy  'alpha', 'beta' or 'rc'.
 * @return string        32 hexadecimal characters.
 */
function g2ml_testSignInMarkFresh(string $copy): string
{
    $code = bin2hex(random_bytes(16)); // 128 random bits.

    if (function_exists('g2ml_sessionStartNow')) // The session functions are loaded.
    {
        g2ml_sessionStartNow(); // Kept in the session: start it if it was put off (#369).
    }

    $_SESSION['_g2ml_test_signin_fresh'] = [ // Kept in this browser's session only.
        'copy' => $copy,                 // Which test site.
        'code' => hash('sha256', $code), // Its fingerprint, not the code itself.
        'at'   => time(),                // When.
    ];

    return $code; // For the address of the way back.
}

/**
 * Use the mark g2ml_testSignInMarkFresh() left: true only for the same test
 * site, the same code, within G2ML_TEST_SIGNIN_FRESH_SECONDS. The mark is
 * removed whatever the answer, so it works once.
 *
 * @param  string   $copy  The test site asked for.
 * @param  mixed    $code  The code in the address.
 * @param  int|null $now   The time (for tests); null for now.
 * @return bool
 */
function g2ml_testSignInTakeFresh(string $copy, mixed $code, ?int $now = null): bool
{
    if (!isset($_SESSION['_g2ml_test_signin_fresh']) || !is_array($_SESSION['_g2ml_test_signin_fresh'])) // No mark.
    {
        return false; // Not just signed in.
    }

    $mark = $_SESSION['_g2ml_test_signin_fresh']; // The mark.
    unset($_SESSION['_g2ml_test_signin_fresh']); // Used once, whatever the answer.

    if ($now === null) // No time given.
    {
        $now = time(); // Now.
    }

    if (!is_string($code) || preg_match('/\A[0-9a-f]{32}\z/', $code) !== 1) // Not the shape made.
    {
        return false; // Refused.
    }

    if (!isset($mark['copy'], $mark['code'], $mark['at']) || $mark['copy'] !== $copy || !is_string($mark['code']) || !is_int($mark['at'])) // Another test site, or a broken mark.
    {
        return false; // Refused.
    }

    if ($mark['at'] > $now || ($now - $mark['at']) > G2ML_TEST_SIGNIN_FRESH_SECONDS) // From the future, or too old.
    {
        return false; // Refused.
    }

    return hash_equals($mark['code'], hash('sha256', $code)); // The same code.
}

/**
 * PURE — what go2my.link's /test-sites page does for one test site.
 *
 * @param  string $mode     From g2ml_testSignInMode().
 * @param  string $verdict  g2ml_testGateVerdict() for the person and that site.
 * @param  bool   $fresh    The person has just signed in with their password
 *                          to come back to this site (g2ml_testSignInTakeFresh()).
 * @param  bool   $pressed  The person pressed this site's button, with a good
 *                          form token.
 * @return string  'hand_over' (send them now), 'offer_button' (one press,
 *                 "shared"), 'offer_sign_in' (type the password again,
 *                 "live") or 'refused' (not offered at all).
 */
function g2ml_testSignInLiveDecision(string $mode, string $verdict, bool $fresh, bool $pressed): string
{
    if (!g2ml_testSignInModeAllowsLive($mode) || $verdict !== 'allowed') // The site keeps its own sign-in, or the person may not use it.
    {
        return 'refused'; // Not offered.
    }

    if ($fresh) // Signed in with the password just now, to come back here.
    {
        return 'hand_over'; // Straight back.
    }

    if ($mode === 'shared' && $pressed) // One press of the button.
    {
        return 'hand_over'; // In.
    }

    if ($mode === 'shared') // The button is offered.
    {
        return 'offer_button'; // One press.
    }

    return 'offer_sign_in'; // "live": the password, typed again on go2my.link.
}

/**
 * Make, on go2my.link, a hand-over to a test site's main address. Only the
 * live copy makes one; the caller has already checked the choice and the
 * person.
 *
 * @param  int    $userUID  The person signed in on go2my.link.
 * @param  string $copy     'alpha', 'beta' or 'rc'.
 * @return string           The hand-over to post, or '' when none was made.
 */
function g2ml_testSignInLiveHandOver(int $userUID, string $copy): string
{
    if (!g2ml_testSignInLiveSideHere() || !in_array($copy, g2ml_testAccessCopies(), true)) // Not go2my.link, or not a test site.
    {
        return ''; // None.
    }

    return g2ml_testGateHandOverCreate($userUID, $copy, g2ml_testGateCopyHosts($copy)['main']); // For the test site's main address only.
}

/**
 * On go2my.link, when someone signs out: end their sign-ins on every test site
 * set to "shared" (D-111), and any hand-over not yet used. When a choice
 * cannot be read, its sign-ins are ended too, because ending a sign-in never
 * lets anyone in. Does nothing anywhere but the live copy.
 *
 * @param  int $userUID  The person signing out.
 * @return int           How many sign-ins were ended.
 */
function g2ml_testSignInEndShared(int $userUID): int
{
    if ($userUID <= 0 || !g2ml_testSignInLiveSideHere() || !function_exists('dbUpdate') || !function_exists('dbDelete')) // Nobody, not go2my.link, or no database functions.
    {
        return 0; // Nothing done.
    }

    $ended = 0; // None yet.

    foreach (g2ml_testAccessCopies() as $copy) // Each test site.
    {
        $mode = g2ml_testSignInModeRead($copy); // Its choice, or null.

        if ($mode !== null && $mode !== 'shared') // Known, and not shared.
        {
            continue; // Its sign-ins are its own.
        }

        // Hand-overs not yet used stop working at once.
        dbDelete('DELETE FROM `tblTestCopyHandOvers` WHERE `userUID` = ? AND `copyName` = ? AND `usedAt` IS NULL', 'is', [$userUID, $copy]); // Tidy up.

        if (!function_exists('g2ml_signInColumnsExist') || !g2ml_signInColumnsExist()) // No copyName column (migration 058).
        {
            g2ml_serverLog('[Go2My.Link] WARNING: signing out on go2my.link could not end the shared sign-ins on the test site ' . $copy . ', because tblUserSessions has no copyName column. Apply migration 058 (#368, #158).'); // Say what to do.
            continue; // Nothing to match them by.
        }

        $count = dbUpdate( // Every sign-in of this person on that test site.
            'UPDATE `tblUserSessions` SET `isActive` = 0 WHERE `userUID` = ? AND `copyName` = ? AND `isActive` = 1',
            'is', // A number, then text.
            [$userUID, $copy] // Who, and where.
        );

        if (is_int($count)) // The database answered.
        {
            $ended = $ended + $count; // Counted.
        }
    }

    return $ended; // How many.
}

/**
 * PURE — whether a change to a test site's choice may be saved.
 *
 * @param  string $copy        The test site the form names.
 * @param  mixed  $mode        The choice sent.
 * @param  mixed  $understood  The "I understand" box: '1' when ticked.
 * @param  string $current     The choice now in force.
 * @return string  'ok', 'unchanged', 'not_confirmed' (anything but "stay"
 *                 needs the box ticked) or 'invalid'.
 */
function g2ml_testSignInChangeCheck(string $copy, mixed $mode, mixed $understood, string $current): string
{
    if (!in_array($copy, g2ml_testAccessCopies(), true) || !is_string($mode) || !in_array($mode, g2ml_testSignInModes(), true)) // Not a known site or choice.
    {
        return 'invalid'; // Refused.
    }

    if ($mode === $current) // Already so.
    {
        return 'unchanged'; // Nothing to save.
    }

    if ($mode !== 'stay' && $understood !== '1') // Away from the default, without the box ticked.
    {
        return 'not_confirmed'; // Refused until ticked (D-057).
    }

    return 'ok'; // May be saved.
}

/**
 * Save a test site's choice, on the live copy only, and record who changed it.
 *
 * @param  string $copy          'alpha', 'beta' or 'rc'.
 * @param  string $mode          'stay', 'live' or 'shared'.
 * @param  string $from          The choice before, or 'unknown' when it could not be read.
 * @param  int    $staffUserUID  Who changed it.
 * @return bool                  False when nothing was saved.
 */
function g2ml_testSignInSave(string $copy, string $mode, string $from, int $staffUserUID): bool
{
    if (!function_exists('g2ml_liveSettingSavesAllowed') || !g2ml_liveSettingSavesAllowed() || !function_exists('setSetting')) // Not the live copy, or no settings functions.
    {
        return false; // Nothing saved.
    }

    if (!in_array($copy, g2ml_testAccessCopies(), true) || !in_array($mode, g2ml_testSignInModes(), true)) // Not a known site or choice.
    {
        return false; // Nothing saved.
    }

    $saved = setSetting(g2ml_testSignInSettingName($copy), $mode, 'System'); // Into the live settings.

    $status = 'failed'; // Until saved.
    $code   = 500;      // Until saved.
    $ended  = null;     // Sign-ins ended: only counted when switching back to "stay".

    if ($saved) // It worked.
    {
        $status = 'success'; // Saved.
        $code   = 200;       // Saved.

        // Back to the test site's own sign-in: end every sign-in on it (#380).
        if (g2ml_testSignInEndsSignIns($from, $mode))
        {
            $ended = g2ml_testSignInEndCopy($copy); // How many, or false.
        }
    }

    $logData = ['copy' => $copy, 'from' => $from, 'to' => $mode]; // Which site, and what to what.

    if ($ended !== null) // Sign-ins were to be ended.
    {
        $logData['signInsEnded'] = $ended; // How many, or false when it failed.
    }

    if (function_exists('logActivity')) // The activity log is loaded.
    {
        logActivity('test_signin_changed', $status, $code, [ // Staff changes are always recorded.
            'userUID' => $staffUserUID, // Who made the change.
            'logData' => $logData,      // What changed, and what was ended.
        ]);
    }

    $GLOBALS['_g2ml_test_signin_ended'] = $ended; // For the staff page's message.

    return $saved; // Whether it was saved.
}

/**
 * PURE — whether a change of a test site's choice ends the sign-ins on it
 * (#380): a change to "stay" from anything else ("live", "shared", or
 * 'unknown' when the choice before could not be read). Sign-ins made while the
 * test site took go2my.link sign-ins were made through go2my.link, and the
 * site no longer accepts those.
 *
 * @param  string $from  The choice before, or 'unknown'.
 * @param  string $to    The choice now.
 * @return bool
 */
function g2ml_testSignInEndsSignIns(string $from, string $to): bool
{
    return ($to === 'stay' && $from !== 'stay'); // Away from go2my.link sign-ins, or perhaps so.
}

/**
 * End every sign-in on one test site, and every hand-over to it not yet used
 * (#380). Used when the site goes back to its own sign-in. A sign-in made
 * through go2my.link is not marked as such, so all of them are ended: people
 * who signed in with the test site's own form simply sign in again. Ending a
 * sign-in never lets anyone in.
 *
 * @param  string $copy  'alpha', 'beta' or 'rc'.
 * @return int|false     How many sign-ins were ended, or false when the
 *                       database refused or the sign-ins cannot be told apart.
 */
function g2ml_testSignInEndCopy(string $copy): int|false
{
    if (!in_array($copy, g2ml_testAccessCopies(), true) || !function_exists('dbUpdate') || !function_exists('dbDelete')) // Not a test site, or no database functions.
    {
        return false; // Nothing done.
    }

    // Hand-overs not yet used stop working at once.
    dbDelete('DELETE FROM `tblTestCopyHandOvers` WHERE `copyName` = ? AND `usedAt` IS NULL', 's', [$copy]); // Tidy up.

    if (!function_exists('g2ml_signInColumnsExist') || !g2ml_signInColumnsExist()) // No copyName column (migration 058).
    {
        g2ml_serverLog('[Go2My.Link] WARNING: the sign-ins on the test site ' . $copy . ' could not be ended after it went back to its own sign-in, because tblUserSessions has no copyName column. Apply migration 058 (#368, #380).'); // Say what to do.

        return false; // Nothing to match them by.
    }

    // Every sign-in on that test site, of every account.
    return dbUpdate(
        'UPDATE `tblUserSessions` SET `isActive` = 0 WHERE `copyName` = ? AND `isActive` = 1',
        's', // Text.
        [$copy] // Which test site.
    );
}

// ============================================================================
// 🚪 The gate itself, run at the end of page_init.php
// ============================================================================

/**
 * The path and query of this request, if it is safe to send the browser back
 * to; otherwise '/'. Never another site's address.
 *
 * @return string
 */
function g2ml_testGateReturnPath(): string
{
    $uri = '/'; // The home page until read.

    if (isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI'])) // The address asked for.
    {
        $uri = $_SERVER['REQUEST_URI']; // Path and query.
    }

    // One leading slash, then ordinary printable characters only.
    if (preg_match('#\A/(?![/\\\\])[\x21-\x7E]*\z#', $uri) !== 1) // Anything else could leave the site.
    {
        return '/'; // The home page.
    }

    return $uri; // Back to the same page.
}

/**
 * Words for the gate, from the translation table.
 *
 * @param  string                $key           The translation key.
 * @param  string                $english       The seeded English.
 * @param  array<string, string> $replacements  Values for {name} places.
 * @return string                Plain text: escape it where it is printed.
 */
function g2ml_testGateText(string $key, string $english, array $replacements = []): string
{
    if (function_exists('__')) // Translations are loaded.
    {
        $text = __($key, $replacements); // Ask for it.

        if ($text !== $key) // A real translation came back.
        {
            return $text; // Use it.
        }
    }

    foreach ($replacements as $name => $value) // Fill each {name} place.
    {
        $english = str_replace('{' . $name . '}', $value, $english); // One place.
    }

    return $english; // The English.
}

/**
 * The kind of answer this request expects: 'page', 'api-v1', 'api-flat' or
 * 'text' (the same decision as the 500 and 503 answers).
 *
 * @return string
 */
function g2ml_testGateResponseKind(): string
{
    if (function_exists('g2ml_failureResponseKind')) // The usual decision is loaded.
    {
        return g2ml_failureResponseKind(); // Use it.
    }

    return 'page'; // A web page.
}

/**
 * Whether this request carries an API key header.
 *
 * @return bool
 */
function g2ml_testGateHasApiKeyHeader(): bool
{
    foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'HTTP_X_API_KEY'] as $header) // Where a key may come.
    {
        if (isset($_SERVER[$header]) && is_string($_SERVER[$header]) && trim($_SERVER[$header]) !== '') // One was sent.
        {
            return true; // The key check decides.
        }
    }

    return false; // No key.
}

/**
 * Handle the gate's own sign-in form, with the same form token, attempt limit
 * and CAPTCHA rules as the sign-in page. Returns '' when the person signed in,
 * otherwise the message to show.
 *
 * @return string
 */
function g2ml_testGateHandleSignIn(): string
{
    $token = ''; // The form's token.

    if (isset($_POST['_csrf_token']) && is_string($_POST['_csrf_token'])) // Sent.
    {
        $token = $_POST['_csrf_token']; // Read it.
    }

    if (!function_exists('g2ml_validateCSRFToken') || !g2ml_validateCSRFToken($token, 'test_gate_sign_in')) // Old or forged form.
    {
        return g2ml_testGateText('test_gate.error_csrf', 'This page had been open too long. Please try again.'); // Say so.
    }

    $threshold  = 3; // Failed attempts before the CAPTCHA, as on the sign-in page.
    $configured = true; // Whether a CAPTCHA is set up.

    if (function_exists('getSetting')) // Settings are loaded.
    {
        $threshold = (int) getSetting('auth.login_captcha_threshold', 3); // The site's own number.
    }

    if (function_exists('g2ml_captchaConfig')) // The CAPTCHA functions are loaded.
    {
        $configured = (g2ml_captchaConfig()['state'] !== 'off'); // Switched on.
    }

    $attemptUID   = null; // The recorded attempt.
    $needsCaptcha = false; // Until the count says so.

    if ($configured && function_exists('g2ml_loginAttemptReserve')) // Count this attempt.
    {
        $attempt      = g2ml_loginAttemptReserve($threshold); // Recorded before checking.
        $needsCaptcha = $attempt['captchaRequired']; // Whether the box was due.
        $attemptUID   = $attempt['attemptUID']; // To release on success.
    }

    if ($needsCaptcha) // The CAPTCHA must be passed.
    {
        $outcome = 'unavailable'; // Until checked.

        if (function_exists('g2ml_captchaCheck')) // The check is loaded.
        {
            $outcome = g2ml_captchaCheck($_POST); // Ask the provider.
        }

        if ($outcome !== 'passed' && $outcome !== 'not_configured') // Failed.
        {
            if (function_exists('g2ml_formRateLimitRelease')) // Not counted as a wrong password.
            {
                g2ml_formRateLimitRelease($attemptUID); // Release it.
            }

            if ($outcome === 'unavailable') // The provider did not answer.
            {
                return g2ml_testGateText('captcha.error_unavailable', 'We could not check the CAPTCHA just now. Please try again in a few minutes.'); // Say so.
            }

            return g2ml_testGateText('login.error_captcha', 'CAPTCHA verification failed. Please try again.'); // Say so.
        }
    }

    $email    = ''; // The address typed.
    $password = ''; // The password typed.

    if (isset($_POST['email']) && is_string($_POST['email'])) // Sent.
    {
        $email = trim($_POST['email']); // Read it.
    }

    if (isset($_POST['password']) && is_string($_POST['password'])) // Sent.
    {
        $password = $_POST['password']; // Read it.
    }

    $result = loginUser($email, $password); // The usual sign-in.

    if (($result['success'] || !empty($result['forcePasswordReset']) || !empty($result['emailUnconfirmed'])) && function_exists('g2ml_formRateLimitRelease')) // The password was right.
    {
        g2ml_formRateLimitRelease($attemptUID); // Not counted as a failure.
    }

    if ($result['success']) // Signed in.
    {
        return ''; // The caller sends the browser on.
    }

    return (string) $result['error']; // Why not.
}

/**
 * Whether the gate's sign-in form should show the CAPTCHA box now.
 *
 * @return bool
 */
function g2ml_testGateCaptchaDue(): bool
{
    if (!function_exists('getSetting') || !function_exists('g2ml_captchaConfig') || g2ml_captchaConfig()['state'] === 'off') // No CAPTCHA set up, or no settings to read it from.
    {
        return false; // No box.
    }

    // Settings are loaded: the check above already returned when getSetting is missing.
    $threshold = (int) getSetting('auth.login_captcha_threshold', 3); // The site's own number; 3 when unset, as on the sign-in page.

    if (function_exists('g2ml_loginCaptchaRequired')) // The count is loaded.
    {
        return g2ml_loginCaptchaRequired($threshold); // Due after too many failures.
    }

    return true; // Unknown: show it.
}

/**
 * PURE — the gate page's verdict and sign-in choice, once the choice has been
 * read (#380).
 *
 * Before #380 a choice that could not be read counted as "stay", so the gate
 * showed its password box, and took passwords, even on a test site set to
 * sign people in on go2my.link only. Now an unreadable choice makes the page
 * say the check cannot be made just now (status 503), with no form at all.
 *
 * @param  string      $verdict  From g2ml_testGateVerdict().
 * @param  string|null $mode     From g2ml_testSignInModeRead(); null when unreadable.
 * @return array{verdict: string, mode: string}
 */
function g2ml_testGatePageChoice(string $verdict, ?string $mode): array
{
    // The check itself could not be made, or the choice cannot be read.
    if ($verdict === 'unavailable' || $mode === null)
    {
        return ['verdict' => 'unavailable', 'mode' => 'stay']; // No form.
    }

    // Known: as read.
    return ['verdict' => $verdict, 'mode' => $mode];
}

/**
 * The gate's web page.
 *
 * With the sign-in choice "live" or "shared" (#158, D-111) the password form
 * is replaced by a link to go2my.link's sign-in page, which brings the person
 * straight back; "shared" adds a link to continue with a sign-in already held
 * on go2my.link.
 *
 * @param  string $verdict  'sign_in', 'refused' or 'unavailable'.
 * @param  string $copy     'alpha', 'beta' or 'rc'.
 * @param  string $error    A message to show, or ''.
 * @param  string $mode     The copy's sign-in choice: 'stay', 'live' or 'shared'.
 * @return string           The whole page.
 */
function g2ml_testGatePage(string $verdict, string $copy, string $error, string $mode = 'stay'): string
{
    $copyNames = ['alpha' => 'Alpha', 'beta' => 'Beta', 'rc' => 'Release candidate']; // How each copy is named.
    $copyLabel = $copy; // Until named.

    if (isset($copyNames[$copy])) // A known copy.
    {
        $copyLabel = $copyNames[$copy]; // Its name.
    }

    $locale    = 'en-GB'; // Until known.
    $direction = 'ltr';   // Until known.

    if (function_exists('getLocale')) // Translations are loaded.
    {
        $locale = getLocale(); // The visitor's language.
    }

    if (function_exists('getTextDirection')) // Translations are loaded.
    {
        $direction = getTextDirection(); // Left to right, or right to left.
    }

    $title = g2ml_testGateText('test_gate.title', 'Private test site'); // The heading.
    $intro = g2ml_testGateText('test_gate.intro', 'This is the {copy} test copy of Go2My.Link. It works on real data, so only people named for it can use it.', ['copy' => $copyLabel]); // What this is.

    if ($verdict === 'refused') // Signed in, not named.
    {
        $ask = g2ml_testGateText('test_gate.refused', 'You are signed in, but your account is not on the list for this test site. Ask an administrator to add you, or sign in with another account.'); // What to do.
    }
    elseif ($verdict === 'unavailable') // The check could not be made.
    {
        $ask = g2ml_testGateText('test_gate.unavailable', 'We cannot check who may use this test site just now. Please try again in a few minutes.'); // What to do.
    }
    else
    {
        $ask = g2ml_testGateText('test_gate.sign_in', 'Sign in with an account that is named for this test site.'); // What to do.
    }

    $html  = '<!DOCTYPE html><html lang="' . htmlspecialchars($locale, ENT_QUOTES, 'UTF-8') . '" dir="' . htmlspecialchars($direction, ENT_QUOTES, 'UTF-8') . '"><head>'; // Start of the page.
    $html .= '<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">'; // Text and small screens.
    $html .= '<meta name="robots" content="noindex, nofollow"><meta name="color-scheme" content="light dark">'; // Not indexed; both colour schemes.
    $html .= '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . ' — Go2My.Link</title>'; // The tab title.
    $html .= '<style>'; // The page's own styles, inside the page, so no file has to stay open.
    $html .= ':root{--text:#1a1a1a;--muted:#4a4a4a;--back:#ffffff;--panel:#f3f4f6;--line:#6b7280;--accent:#0b5ed7;--accent-text:#ffffff;--error:#b02a37}'; // Light colours (AA contrast).
    $html .= '@media (prefers-color-scheme:dark){:root{--text:#f0f0f0;--muted:#c8c8c8;--back:#121212;--panel:#1f2329;--line:#9aa0a6;--accent:#8ab4f8;--accent-text:#121212;--error:#ff8a95}}'; // Dark colours.
    $html .= '*{box-sizing:border-box}body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;line-height:1.5;color:var(--text);background:var(--back)}'; // Base.
    $html .= 'main{max-width:30rem;margin:2.5rem auto;padding:0 1rem}h1{font-size:1.6rem;margin:0 0 .75rem}p{margin:0 0 1rem}'; // Layout.
    $html .= '.panel{background:var(--panel);border:1px solid var(--line);border-radius:.5rem;padding:1.25rem}'; // The form box.
    $html .= 'label{display:block;font-weight:600;margin:0 0 .25rem}input{width:100%;font:inherit;padding:.6rem;margin:0 0 1rem;border:1px solid var(--line);border-radius:.375rem;color:var(--text);background:var(--back)}'; // Fields.
    $html .= 'button{font:inherit;font-weight:600;padding:.65rem 1.25rem;border:0;border-radius:.375rem;background:var(--accent);color:var(--accent-text);cursor:pointer;width:100%}'; // The button.
    $html .= 'a{color:var(--accent)}:focus-visible{outline:3px solid var(--accent);outline-offset:2px}.error{color:var(--error);font-weight:600}.muted{color:var(--muted)}'; // Links, focus and messages.
    $html .= 'a.button{display:block;text-align:center;text-decoration:none;font-weight:600;padding:.65rem 1.25rem;border-radius:.375rem;border:2px solid var(--accent);background:var(--accent);color:var(--accent-text);margin:0 0 1rem}'; // A link that looks like the button (#158).
    $html .= 'a.button.second{background:transparent;color:var(--accent)}a.button:last-child{margin-bottom:0}'; // The second, outlined; no gap after the last.
    $html .= '@media (prefers-reduced-motion:reduce){*{transition:none!important;animation:none!important}}'; // No movement.
    $html .= '@media (prefers-contrast:more){:root{--text:#000000;--muted:#000000;--back:#ffffff;--panel:#ffffff;--line:#000000;--accent:#0a3d7a;--accent-text:#ffffff;--error:#8a0010}'; // The device asks for more contrast (#354).
    $html .= '.panel,input{border-width:2px}:focus-visible{outline-width:5px}}'; // Thicker edges and ring.
    $html .= '@media (prefers-contrast:more) and (prefers-color-scheme:dark){:root{--text:#ffffff;--muted:#ffffff;--back:#000000;--panel:#000000;--line:#ffffff;--accent:#9ecbff;--accent-text:#000000;--error:#ffb3ba}}'; // Dark with more contrast.
    $html .= '@media (forced-colors:active){button{border:2px solid ButtonText}:focus-visible{outline-color:Highlight}}'; // Windows high-contrast: the button keeps an edge.
    $html .= '</style></head><body><main>'; // End of the head.
    $html .= '<h1>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h1>'; // The heading.
    $html .= '<p>' . htmlspecialchars($intro, ENT_QUOTES, 'UTF-8') . '</p>'; // What this is.
    $html .= '<p>' . htmlspecialchars($ask, ENT_QUOTES, 'UTF-8') . '</p>'; // What to do.

    if ($error !== '') // Something went wrong.
    {
        $html .= '<p class="error" role="alert">' . htmlspecialchars($error, ENT_QUOTES, 'UTF-8') . '</p>'; // Say what.
    }

    if ($verdict !== 'unavailable' && g2ml_testSignInModeAllowsLive($mode)) // Signing in happens on go2my.link (#158, D-111).
    {
        $html .= '<div class="panel">'; // The box the form used to be in.
        $html .= '<p>' . htmlspecialchars(g2ml_testGateText('test_signin.gate_live', 'This test site uses your go2my.link account. Sign in on go2my.link and you will be brought straight back here.'), ENT_QUOTES, 'UTF-8') . '</p>'; // What happens.
        $html .= '<a class="button" href="' . htmlspecialchars(g2ml_testSignInLiveLoginURL($copy), ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars(g2ml_testGateText('test_signin.gate_sign_in', 'Sign in on go2my.link'), ENT_QUOTES, 'UTF-8') . '</a>'; // The way there.

        if ($mode === 'shared') // A sign-in already held on go2my.link may be used.
        {
            $html .= '<p>' . htmlspecialchars(g2ml_testGateText('test_signin.gate_shared', 'Already signed in on go2my.link? Continue with that sign-in. Signing out on go2my.link also signs you out here.'), ENT_QUOTES, 'UTF-8') . '</p>'; // What it does.
            $html .= '<a class="button second" href="' . htmlspecialchars(g2ml_testSignInLiveContinueURL($copy), ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars(g2ml_testGateText('test_signin.gate_continue', 'Continue with your go2my.link sign-in'), ENT_QUOTES, 'UTF-8') . '</a>'; // The one-press way.
        }

        $html .= '</div>'; // End of the box.
    }
    elseif ($verdict !== 'unavailable') // A form is only useful when the check can be made.
    {
        $captchaType = 'none'; // No box until due.
        $siteKey     = '';     // No key until due.

        if (g2ml_testGateCaptchaDue() && function_exists('g2ml_captchaPrepareWidget')) // The box is due.
        {
            // The shared preparation (#334). The security policy it sends is
            // replaced by the gate page's own, which adds the same provider.
            $widget      = g2ml_captchaPrepareWidget(); // Which box, if fully set up.
            $captchaType = $widget['type'];    // 'turnstile', 'recaptcha' or 'none'.
            $siteKey     = $widget['siteKey']; // Its public key.
        }

        $html .= '<form class="panel" method="POST" action="' . htmlspecialchars(g2ml_testGateReturnPath(), ENT_QUOTES, 'UTF-8') . '">'; // Back to this page.
        $html .= '<input type="hidden" name="g2ml_test_gate" value="sign_in">'; // Marks the gate's own form.

        if (function_exists('g2ml_csrfField')) // Form tokens are loaded.
        {
            $html .= g2ml_csrfField('test_gate_sign_in'); // This form's token.
        }

        $html .= '<label for="g2ml-gate-email">' . htmlspecialchars(g2ml_testGateText('test_gate.label_email', 'Email address'), ENT_QUOTES, 'UTF-8') . '</label>'; // The address label.
        $html .= '<input id="g2ml-gate-email" name="email" type="email" autocomplete="email" required>'; // The address.
        $html .= '<label for="g2ml-gate-password">' . htmlspecialchars(g2ml_testGateText('test_gate.label_password', 'Password'), ENT_QUOTES, 'UTF-8') . '</label>'; // The password label.
        $html .= '<input id="g2ml-gate-password" name="password" type="password" autocomplete="current-password" required>'; // The password.

        if ($captchaType === 'turnstile') // Cloudflare's box.
        {
            $html .= '<div class="cf-turnstile" data-sitekey="' . htmlspecialchars($siteKey, ENT_QUOTES, 'UTF-8') . '" data-theme="auto"></div>'; // Its place.
        }
        elseif ($captchaType === 'recaptcha') // Google's box.
        {
            $html .= '<div class="g-recaptcha" data-sitekey="' . htmlspecialchars($siteKey, ENT_QUOTES, 'UTF-8') . '"></div>'; // Its place.
        }

        $html .= '<button type="submit">' . htmlspecialchars(g2ml_testGateText('test_gate.submit', 'Sign in'), ENT_QUOTES, 'UTF-8') . '</button>'; // The button.
        $html .= '</form>'; // End of the form.

        // A lost password or an unconfirmed address is dealt with on the live
        // site, which uses the same accounts: plain links away from the test
        // site, so no page of it is opened past the gate.
        $html .= '<p class="muted">' . htmlspecialchars(g2ml_testGateText('test_gate.account_help', 'Forgotten your password, or not confirmed your email address yet? Do that on the live site, which uses the same accounts:'), ENT_QUOTES, 'UTF-8'); // Why the links go there.
        $html .= ' <a href="https://go2my.link/forgot-password">' . htmlspecialchars(g2ml_testGateText('test_gate.forgot_password', 'Set a new password'), ENT_QUOTES, 'UTF-8') . '</a>'; // A new password.
        $html .= ' · <a href="https://go2my.link/resend-verification">' . htmlspecialchars(g2ml_testGateText('test_gate.resend_confirmation', 'Send a new confirmation link'), ENT_QUOTES, 'UTF-8') . '</a></p>'; // A new confirmation link.

        if ($captchaType === 'turnstile') // Its script.
        {
            $html .= '<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>'; // Loaded from the provider.
        }
        elseif ($captchaType === 'recaptcha') // Its script.
        {
            $html .= '<script src="https://www.google.com/recaptcha/api.js" async defer></script>'; // Loaded from the provider.
        }

        $GLOBALS['_g2ml_test_gate_captcha'] = $captchaType; // For the security policy sent with the page.
    }

    $html .= '<p class="muted">' . htmlspecialchars(g2ml_testGateText('test_gate.live_hint', 'Looking for Go2My.Link itself?'), ENT_QUOTES, 'UTF-8'); // A way out.
    $html .= ' <a href="https://go2my.link/">' . htmlspecialchars(g2ml_testGateText('test_gate.live_link', 'Go to the live site'), ENT_QUOTES, 'UTF-8') . '</a></p>'; // The live site.
    $html .= '</main></body></html>'; // End of the page.

    return $html; // The whole page.
}

/**
 * The security policy sent with the gate page: nothing but its own styles and
 * form, plus the CAPTCHA provider's addresses when the box is shown.
 *
 * @param  string $captchaType  'none', 'turnstile' or 'recaptcha'.
 * @return string
 */
function g2ml_testGatePolicy(string $captchaType): string
{
    $policy = [ // Directive => sources.
        'default-src'     => "'none'",          // Nothing unless listed.
        'style-src'       => "'unsafe-inline'", // The page's own styles.
        'img-src'         => "'self' data:",    // A favicon, at most.
        'form-action'     => "'self'",          // The form posts here.
        'frame-ancestors' => "'none'",          // Never inside another page.
        'base-uri'        => "'none'",          // No base address.
    ];

    if ($captchaType !== 'none' && function_exists('g2ml_captchaProviderSources')) // A box is shown.
    {
        foreach (g2ml_captchaProviderSources($captchaType) as $directive => $sources) // Its addresses.
        {
            $policy[$directive] = implode(' ', $sources); // Allowed for that directive.
        }
    }

    $parts = []; // Directive texts.

    foreach ($policy as $directive => $sources) // Each directive.
    {
        $parts[] = $directive . ' ' . $sources; // Name, then sources.
    }

    return implode('; ', $parts); // The header value.
}

/**
 * Answer a request the gate does not let through, then stop.
 *
 * @param  string $verdict  'sign_in', 'refused' or 'unavailable'.
 * @param  string $copy     'alpha', 'beta' or 'rc'.
 * @param  string $error    A message for the page, or ''.
 * @param  string $mode     The copy's sign-in choice, for the page (#158).
 * @return never
 */
function g2ml_testGateRespond(string $verdict, string $copy, string $error, string $mode = 'stay'): never
{
    if (function_exists('g2ml_discardOutput')) // Anything printed so far.
    {
        g2ml_discardOutput(); // Thrown away.
    }

    $status = 401; // Not signed in.

    if ($verdict === 'refused') // Signed in, not allowed.
    {
        $status = 403; // Forbidden.
    }
    elseif ($verdict === 'unavailable') // The check could not be made.
    {
        $status = 503; // Try again later.
    }

    $kind = g2ml_testGateResponseKind(); // What the request expects.

    if (!headers_sent()) // Headers can still be sent.
    {
        header_remove('Location'); // No redirect.
        header_remove('Content-Disposition'); // No download.
        header('Cache-Control: no-store, private'); // Never stored.
        header('X-Robots-Tag: noindex, nofollow'); // Never indexed.

        if ($status === 503) // Try again later.
        {
            header('Retry-After: 120'); // In two minutes.
        }
    }

    if ($kind === 'text') // A timed-job call.
    {
        if ($status === 503) // The check could not be made.
        {
            http_response_code(503); // Try again later.
            header('Content-Type: text/plain; charset=UTF-8'); // Plain text.
            echo 'Service Unavailable'; // The line.
            exit; // Done.
        }

        http_response_code(403); // Refused.
        header('Content-Type: text/plain; charset=UTF-8'); // Plain text.
        echo 'Forbidden'; // The line.
        exit; // Done.
    }

    http_response_code($status); // The status.

    if ($kind === 'api-v1' || $kind === 'api-flat') // A JSON answer.
    {
        if ($status === 503) // The check could not be made.
        {
            $message = g2ml_testGateText('test_gate.unavailable', 'We cannot check who may use this test site just now. Please try again in a few minutes.'); // Why.
        }
        elseif ($status === 403) // Signed in, not named.
        {
            $message = g2ml_testGateText('test_gate.api_refused', 'This account may not use this test site.'); // Why.
        }
        else
        {
            $message = g2ml_testGateText('test_gate.api_sign_in', 'This is a private test site. Sign in, or send an API key whose owner may use it.'); // Why.
        }

        if ($kind === 'api-v1') // The public API's shape.
        {
            $body = ['status' => 'error', 'error' => ['code' => $status, 'message' => $message, 'field' => null, 'error_code' => 'test_site_private']]; // As every API error.

            if (defined('G2ML_API_REQUEST_ID')) // The front controller gave this call an id (#437).
            {
                $body['meta'] = ['timestamp' => gmdate('Y-m-d\TH:i:s\Z'), 'requestId' => G2ML_API_REQUEST_ID]; // As every API error.
            }
        }
        else
        {
            $body = ['success' => false, 'error' => $message]; // The site's own scripts' shape.
        }

        header('Content-Type: application/json; charset=UTF-8'); // JSON.
        echo json_encode($body); // The answer.
        exit; // Done.
    }

    $page = g2ml_testGatePage($verdict, $copy, $error, $mode); // The web page.
    $captchaType = 'none'; // Until the page says otherwise.

    if (isset($GLOBALS['_g2ml_test_gate_captcha']) && is_string($GLOBALS['_g2ml_test_gate_captcha'])) // The page showed a box.
    {
        $captchaType = $GLOBALS['_g2ml_test_gate_captcha']; // Which one.
    }

    header('Content-Type: text/html; charset=UTF-8'); // A web page.
    header('Content-Security-Policy: ' . g2ml_testGatePolicy($captchaType)); // Its own security policy.
    echo $page; // The page.
    exit; // Done.
}

/**
 * The gate. Called once, at the end of page_init.php. Returns when the request
 * may carry on; otherwise answers and stops.
 *
 * @return void
 */
function g2ml_testGateEnforce(): void
{
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') // A command run on the server itself, not a web request.
    {
        return; // Whoever can run it already has the server.
    }

    $copy = g2ml_testGateCurrentCopy(); // Which copy, if gated.

    if ($copy === null) // The live copy, a custom domain, or local development.
    {
        return; // Never gated.
    }

    if (!headers_sent()) // Headers can still be sent.
    {
        header('X-Robots-Tag: noindex, nofollow'); // A test copy is never indexed.
    }

    $method = ''; // The request method.

    if (isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD'])) // Sent.
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD']); // Read it.
    }

    $error = ''; // A message for the gate page.
    $kind  = g2ml_testGateResponseKind(); // What the request expects.

    // A hand-over from the copy's main test site.
    if ($method === 'POST' && isset($_POST['g2ml_test_handover'])) // One was posted.
    {
        $host = ''; // This address.

        if (isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST'])) // Sent.
        {
            $host = $_SERVER['HTTP_HOST']; // Read it.
        }

        $origin = null; // No Origin until read.

        if (isset($_SERVER['HTTP_ORIGIN'])) // The browser said where the form was.
        {
            $origin = $_SERVER['HTTP_ORIGIN']; // Read it.
        }

        $handedUID = 0; // Nobody until accepted.
        $fromLive  = ($origin === G2ML_TEST_SIGNIN_LIVE_ORIGIN); // Posted from go2my.link (#158, D-111).
        $mode      = 'stay'; // The sign-in choice matters only for a post from go2my.link.

        if ($fromLive) // Only then is the database asked.
        {
            $mode = g2ml_testSignInMode($copy); // "stay" when it cannot be read, so refused.
        }

        // Checked first, so a refused post does not use the hand-over up.
        if (!g2ml_testGateHandOverOriginOK($origin, $copy, $mode, $host)) // Not from an address allowed to send one.
        {
            g2ml_testGateLogHandOverRefused('not posted from the main address of this test site, or from go2my.link while this test site keeps its own sign-in', $copy, $host, $origin); // Recorded.
        }
        else
        {
            $handedUID = g2ml_testGateHandOverRedeem($_POST['g2ml_test_handover'], $copy, $host); // Check and use it.

            if ($handedUID <= 0) // Forged, used, expired, or no longer allowed.
            {
                g2ml_testGateLogHandOverRefused('forged, used, expired, for another address, or not allowed', $copy, $host, $origin); // Recorded.
            }
        }

        unset($_POST['g2ml_test_handover']); // Never passed on to the page.

        if ($handedUID > 0) // A good hand-over.
        {
            if (g2ml_testGateSignInUser($handedUID)) // Now signed in.
            {
                $landing = '/'; // This address's home page.

                if ($fromLive) // Brought back from go2my.link to the main address.
                {
                    $landing = '/test-sites'; // Where the dashboard and the other addresses are opened from.
                }

                if (!headers_sent()) // Headers can still be sent.
                {
                    g2ml_testGateSetPass($copy, true); // The hidden pass for this address.
                    header('Cache-Control: no-store, private'); // Never stored.
                    header('Location: ' . $landing, true, 303); // On this address only, as a fresh request.
                }

                exit; // Done.
            }

            g2ml_testGateLogHandOverRefused('the sign-in could not be started', $copy, $host, $origin); // Recorded.
        }

        $error = g2ml_testGateText('test_gate.error_hand_over', 'That link to this test site could not be used. Sign in here instead.'); // Say so.
    }

    // The gate's own sign-in form.
    if ($method === 'POST' && $kind === 'page' && isset($_POST['g2ml_test_gate']) && $_POST['g2ml_test_gate'] === 'sign_in') // It was sent.
    {
        $formMode = g2ml_testSignInModeRead($copy); // The choice, or null when it cannot be read (#380).

        if ($formMode === null) // Not known: the password form may be switched off, so it is not tried (#380).
        {
            $error = ''; // No message of its own: the page below says the check cannot be made.
        }
        elseif (g2ml_testSignInModeAllowsLive($formMode)) // This test site signs people in on go2my.link (#158, D-111).
        {
            $error = g2ml_testGateText('test_signin.gate_no_password', 'This test site does not take passwords. Sign in on go2my.link instead.'); // Refused, without trying the password.
        }
        else
        {
            $error = g2ml_testGateHandleSignIn(); // Try to sign in.
        }

        if ($formMode !== null && $error === '') // Signed in.
        {
            if (!headers_sent()) // Headers can still be sent.
            {
                header('Cache-Control: no-store, private'); // Never stored.
                header('Location: ' . g2ml_testGateReturnPath(), true, 303); // The same page, as a fresh request.
            }

            exit; // Done.
        }
    }

    $userUID = 0; // Nobody until read.
    $token   = null; // No session token until read.

    if (isset($_SESSION['user_uid']) && (int) $_SESSION['user_uid'] > 0) // A sign-in is held.
    {
        $userUID = (int) $_SESSION['user_uid']; // Its account.
    }

    if (isset($_SESSION['session_token']) && is_string($_SESSION['session_token']) && $_SESSION['session_token'] !== '') // Its session token.
    {
        $token = $_SESSION['session_token']; // Read it.
    }

    $lookup = 'no_user'; // Nobody until checked.

    if ($userUID > 0 && $token !== null) // Someone to check.
    {
        $lookup = g2ml_testGateAccountLookup($userUID, $copy, $token); // Ask the database.
    }
    elseif (!function_exists('getDB') || getDB() === null) // Nobody, and no database either.
    {
        $lookup = 'db_down'; // Nothing could be checked anyway.
    }

    $verdict = g2ml_testGateVerdict($copy, $userUID, $lookup); // The answer.

    if ($verdict === 'allowed') // Let through.
    {
        g2ml_testGateSetPass($copy, true); // The hidden pass for static files.
        return; // Carry on.
    }

    // The public API: a key is checked by g2ml_apiVerifyKey(), which applies the same rule to its owner.
    if ($kind === 'api-v1' && $verdict !== 'unavailable' && g2ml_testGateHasApiKeyHeader()) // A key was sent.
    {
        return; // The key check decides.
    }

    $pageMode = 'stay'; // The page's sign-in choice; only a web page that can offer a sign-in needs it.

    if ($kind === 'page' && $verdict !== 'unavailable') // A page with a way to sign in.
    {
        // Unreadable means "cannot check": no password box that may be switched off (#380).
        $pageChoice = g2ml_testGatePageChoice($verdict, g2ml_testSignInModeRead($copy));
        $verdict    = $pageChoice['verdict']; // 'unavailable' when the choice cannot be read.
        $pageMode   = $pageChoice['mode']; // The choice, when known.
    }

    g2ml_testGateSetPass($copy, false); // No hidden pass.
    g2ml_testGateRespond($verdict, $copy, $error, $pageMode); // Refuse, and stop.
}

// ============================================================================
// 👥 The list of named people (the staff page, export and erasure)
// ============================================================================

/**
 * PURE — the test copies a person can be named for.
 *
 * @return array<int, string>
 */
function g2ml_testAccessCopies(): array
{
    return ['alpha', 'beta', 'rc']; // The same as the table's ENUM.
}

/**
 * Everyone named for a test copy, by copy.
 *
 * @return array<string, array<int, array<string, mixed>>>|false  copy => rows, or false when it cannot be read.
 */
function g2ml_testAccessList(): array|false
{
    try
    {
        $rows = g2ml_testGateSelect( // Every name, with the account's details.
            'SELECT `a`.`copyName`, `a`.`userUID`, `a`.`grantedAt`, `u`.`email`, `u`.`displayName`, ' . g2ml_effectiveRoleSQL('u') . ' AS `role`, '
            . '`u`.`isActive`, `u`.`isSuspended`, `g`.`email` AS `grantedByEmail` '
            . 'FROM `tblTestCopyAccess` AS `a` INNER JOIN `tblUsers` AS `u` ON `u`.`userUID` = `a`.`userUID` '
            . 'LEFT JOIN `tblUsers` AS `g` ON `g`.`userUID` = `a`.`grantedByUserUID` '
            . 'ORDER BY `a`.`copyName`, `u`.`email`'
        );
    }
    catch (\Throwable $fault) // The database could not answer.
    {
        g2ml_serverLog('[Go2My.Link] WARNING: the list of people named for the test sites could not be read: ' . $fault->getMessage()); // Say why.
        return false; // Cannot be read.
    }

    $byCopy = []; // copy => rows.

    foreach (g2ml_testAccessCopies() as $copy) // Every copy, even an empty one.
    {
        $byCopy[$copy] = []; // Empty until filled.
    }

    foreach ($rows as $row) // Each name.
    {
        $byCopy[(string) $row['copyName']][] = $row; // Under its copy.
    }

    return $byCopy; // The list.
}

/**
 * Name a person, by e-mail address, for a test copy.
 *
 * @param  string $copy          'alpha', 'beta' or 'rc'.
 * @param  string $email         Their account's address.
 * @param  int    $staffUserUID  Who is adding them.
 * @return string  'added', 'already', 'no_account', 'invalid' or 'failed'.
 */
function g2ml_testAccessGrant(string $copy, string $email, int $staffUserUID): string
{
    if (!in_array($copy, g2ml_testAccessCopies(), true)) // Not a test copy.
    {
        return 'invalid'; // Refused.
    }

    $email = strtolower(trim($email)); // As stored.

    if ($email === '' || strlen($email) > 320) // Empty or too long.
    {
        return 'invalid'; // Refused.
    }

    try
    {
        $accounts = g2ml_testGateSelect('SELECT `userUID` FROM `tblUsers` WHERE `email` = ? LIMIT 1', 's', [$email]); // The account.

        if (count($accounts) === 0) // No such account.
        {
            return 'no_account'; // Say so.
        }

        $userUID = (int) $accounts[0]['userUID']; // Its number.
        $already = g2ml_testGateSelect('SELECT 1 AS `found` FROM `tblTestCopyAccess` WHERE `userUID` = ? AND `copyName` = ? LIMIT 1', 'is', [$userUID, $copy]); // Already named?

        if (count($already) > 0) // Yes.
        {
            return 'already'; // Nothing to do.
        }
    }
    catch (\Throwable $fault) // The database could not answer.
    {
        g2ml_serverLog('[Go2My.Link] ERROR: a person could not be named for a test site: ' . $fault->getMessage()); // Say why.
        return 'failed'; // Not added.
    }

    $saved = dbInsert( // Add the name.
        'INSERT INTO `tblTestCopyAccess` (`userUID`, `copyName`, `grantedByUserUID`) VALUES (?, ?, ?)',
        'isi', // Number, text, number.
        [$userUID, $copy, $staffUserUID] // Who, which copy, by whom.
    );

    if ($saved === false) // The database refused (or someone else added it first).
    {
        return 'failed'; // Not added.
    }

    logActivity('test_access_granted', 'success', 200, [ // Staff changes are always recorded.
        'userUID' => $staffUserUID,                                // Who made the change.
        'logData' => ['copy' => $copy, 'namedUserUID' => $userUID], // Which copy, and whom.
    ]);

    return 'added'; // Done.
}

/**
 * Remove a person's name from a test copy.
 *
 * @param  string $copy          'alpha', 'beta' or 'rc'.
 * @param  int    $userUID       The account to remove.
 * @param  int    $staffUserUID  Who is removing them.
 * @return string  'removed', 'not_named', 'invalid' or 'failed'.
 */
function g2ml_testAccessRevoke(string $copy, int $userUID, int $staffUserUID): string
{
    if (!in_array($copy, g2ml_testAccessCopies(), true) || $userUID <= 0) // Nothing sensible asked.
    {
        return 'invalid'; // Refused.
    }

    $removed = dbDelete( // Remove the name.
        'DELETE FROM `tblTestCopyAccess` WHERE `userUID` = ? AND `copyName` = ?',
        'is', // Number, text.
        [$userUID, $copy] // Who, which copy.
    );

    if ($removed === false) // The database refused.
    {
        return 'failed'; // Not removed.
    }

    if ($removed === 0) // Nobody was named.
    {
        return 'not_named'; // Nothing to do.
    }

    // Hand-overs not yet used stop working at once.
    dbDelete('DELETE FROM `tblTestCopyHandOvers` WHERE `userUID` = ? AND `copyName` = ? AND `usedAt` IS NULL', 'is', [$userUID, $copy]); // Tidy up.

    // Their sign-ins on that copy end too, so a "Keep me signed in" cookie
    // for it is of no further use (#368). Needs migration 058; without it
    // the gate still refuses them on every request.
    if (function_exists('g2ml_signInColumnsExist') && g2ml_signInColumnsExist())
    {
        dbUpdate('UPDATE `tblUserSessions` SET `isActive` = 0 WHERE `userUID` = ? AND `copyName` = ? AND `isActive` = 1', 'is', [$userUID, $copy]); // Ended.
    }

    logActivity('test_access_removed', 'success', 200, [ // Staff changes are always recorded.
        'userUID' => $staffUserUID,                                // Who made the change.
        'logData' => ['copy' => $copy, 'namedUserUID' => $userUID], // Which copy, and whom.
    ]);

    return 'removed'; // Done.
}

/**
 * The test copies a person is named for, for their data export.
 *
 * @param  mysqli $db       The export's connection.
 * @param  int    $userUID  The account.
 * @return array<int, array<string, mixed>>  copyName and grantedAt, oldest first.
 */
function g2ml_testAccessExport(mysqli $db, int $userUID): array
{
    try
    {
        $statement = $db->prepare('SELECT `copyName`, `grantedAt` FROM `tblTestCopyAccess` WHERE `userUID` = ? ORDER BY `grantedAt`, `copyName`'); // Their names.
        $statement->bind_param('i', $userUID); // The account.
        $statement->execute(); // Run it.
        $rows = $statement->get_result()->fetch_all(MYSQLI_ASSOC); // Every row.
        $statement->close(); // Release it.
    }
    catch (\mysqli_sql_exception $fault) // The database refused.
    {
        if (!g2ml_testGateTableMissing($fault)) // Anything but a missing table.
        {
            throw $fault; // Fails the export, as other faults do.
        }

        g2ml_serverLog('[Go2My.Link] WARNING: data export found no test-site access table; apply migration 057 (#357).'); // Say so.
        return []; // No table, so nothing to export.
    }

    return $rows; // Their names.
}

/**
 * Remove everything about a person from the test-site tables, inside the
 * erasure's transaction: their names, their hand-overs, and their account
 * number as the one who added someone else.
 *
 * @param  mysqli $db       The erasure's connection.
 * @param  int    $userUID  The account being erased.
 * @return void
 */
function g2ml_testAccessErase(mysqli $db, int $userUID): void
{
    $statements = [ // In this order.
        'DELETE FROM `tblTestCopyAccess` WHERE `userUID` = ?',                                // Their names.
        'UPDATE `tblTestCopyAccess` SET `grantedByUserUID` = NULL WHERE `grantedByUserUID` = ?', // Names they added stay, without them.
        'DELETE FROM `tblTestCopyHandOvers` WHERE `userUID` = ?',                             // Their hand-overs.
    ];

    foreach ($statements as $sql) // One at a time.
    {
        try
        {
            $statement = $db->prepare($sql); // Prepare it.
            $statement->bind_param('i', $userUID); // The account.
            $statement->execute(); // Run it.
            $statement->close(); // Release it.
        }
        catch (\mysqli_sql_exception $fault) // The database refused.
        {
            if (!g2ml_testGateTableMissing($fault)) // Anything but a missing table.
            {
                throw $fault; // The erasure rolls back, as for other faults.
            }

            g2ml_serverLog('[Go2My.Link] WARNING: account erasure found no test-site access table; apply migration 057 (#357).'); // Say so.
            return; // No tables, so nothing to erase.
        }
    }
}
