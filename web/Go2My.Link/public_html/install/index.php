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
 * 🧰 Go2My.Link — Web Installer (Full Bootstrap)
 * ============================================================================
 *
 * A self-locking, browser-based setup wizard that stands up a fresh
 * Go2My.Link installation for ALL THREE components (Go2My.Link, G2My.Link,
 * Lnks.page), which share a single database and one server-wide credentials
 * file (web/_auth_keys/auth_creds.php).
 *
 * Steps:
 *   0. Requirements check (PHP version, extensions, writable paths).
 *   1. Database credentials (host/port/name/user/password/charset) + live test.
 *   2. Import schema + stored procedures + seed data into the chosen database.
 *   3. Create the system-wide GlobalAdmin user.
 *   4. Finalise: generate encryption keys, write the shared auth_creds.php
 *      (+ ensure each component's include file exists), write the lock file.
 *
 * 🛡️  SECURITY:
 *   - Once a lock file exists (web/_auth_keys/.installed) it answers a plain
 *     404 Not Found to every request and shows nothing else (#285).
 *   - Never echoes entered secrets back to the page.
 *   - Generates ENCRYPTION_SALT / ENCRYPTION_KEY_SECONDARY server-side
 *     (32 random bytes each) and writes the creds file with 0600 perms.
 *   - Uses its own random CSRF token (the app's CSRF needs keys that do not
 *     exist yet during install).
 *   - The whole install/ directory MUST be deleted after a successful install.
 *
 * @package    Go2My.Link
 * @subpackage Installer
 * @author     MWBM Partners Ltd (MWservices)
 * @version    1.0.0
 * @since      v1.0.0 — Launch Hardening
 * ============================================================================
 */

declare(strict_types=1);

// ============================================================================
// 🕐 Force UTC Timezone
// ============================================================================
// The installer writes its own lock-file and finished-key timestamps using
// PHP's explicitly-UTC clock call, so nothing here was actually wrong
// before. This line is added anyway so the installer matches page_init.php
// (web/_includes/page_init.php), which the application's entry points load
// and which the installer does not — the two are kept in step so a later
// change to either one cannot quietly stop matching the other (#214). A
// few static pages skip page_init.php too, but none of them reads the
// clock, so they need no such line of their own.
// 📖 Reference: https://www.php.net/manual/en/function.date-default-timezone-set.php
// ============================================================================

date_default_timezone_set('UTC');

// ============================================================================
// 🙈 Keep Function Argument Values Out of Stack Traces (#312)
// ============================================================================
// The installer handles the database password and the first administrator's
// password, and it has no error handler of its own. Stop PHP writing the values
// passed to functions into stack traces or warnings, as page_init.php does for
// the rest of the application.
// ============================================================================

if (function_exists('ini_set'))
{
    ini_set('zend.exception_ignore_args', '1');

    if (ini_get('error_include_args') !== false)
    {
        ini_set('error_include_args', '0');
    }
}

// ============================================================================
// 🧪 Functions only (used by the database test, #316)
// ============================================================================
// tests/integration/installer_test.php loads this file to call the installer's
// own import, first-administrator and finish functions. It defines the constant
// below first, so nothing on this page runs: no session, no output. PHP still
// declares every top-level function in the file, including those written after
// this point. A web request cannot define a constant.
// ============================================================================

if (defined('G2ML_INSTALLER_FUNCTIONS_ONLY'))
{
    return;
}

// ============================================================================
// 🙈 No PHP errors on screen (#319)
// ============================================================================
// The installer runs before any administrator exists, so PHP's own error output
// is never shown to the browser. It still goes to the server's error log.
// ============================================================================

if (function_exists('ini_set'))
{
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
}

if (function_exists('header_remove') && !headers_sent())
{
    header_remove('X-Powered-By');
}

// ============================================================================
// 📁 Paths
// ============================================================================
// install/ is at: web/<Component>/public_html/install/
//   dirname(__DIR__, 1) = public_html
//   dirname(__DIR__, 2) = <Component>
//   dirname(__DIR__, 3) = web/   (the shared root holding _auth_keys, _sql, etc.)
// ============================================================================

$g2mlWebRoot   = dirname(__DIR__, 3);

// A list sent where text is expected must not stop the installer (#292). The
// installer does not load page_init.php, which does this for every other page.
$g2mlInputFile = $g2mlWebRoot . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'request_input.php';

if (file_exists($g2mlInputFile))
{
    require_once $g2mlInputFile;
    g2ml_normaliseRequestInput();
}

// ============================================================================
// 🚧 Never on a test copy (#357, D-087)
// ============================================================================
// A test copy works on the live database and must never be installed (see
// docs/DEPLOYMENT.md). The installer cannot check who is asking, because no
// account exists yet, so on a test copy, or at a test address, it refuses
// everyone with a plain 403 before anything else happens. The same rule as
// the gate for every other page: web/_functions/test_gate.php.
// ============================================================================
require_once $g2mlWebRoot . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'test_gate.php'; // The rule.

$g2mlInstallHost = ''; // The address asked for, once read.

if (isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST'])) // An address was sent.
{
    $g2mlInstallHost = $_SERVER['HTTP_HOST']; // Read it.
}

if (g2ml_testGateCopyFor(g2ml_copyChannel($g2mlWebRoot), $g2mlInstallHost, PHP_SAPI) !== null) // A gated test copy.
{
    http_response_code(403); // Refused.
    header('Content-Type: text/plain; charset=UTF-8'); // A line of text.
    header('Cache-Control: no-store, private'); // Never stored.
    header('X-Robots-Tag: noindex, nofollow'); // Never indexed.
    echo 'The installer does not run on a test copy.'; // Why.
    exit; // Nothing else runs.
}

$g2mlAuthDir   = $g2mlWebRoot . DIRECTORY_SEPARATOR . '_auth_keys';
$g2mlCredsFile = $g2mlAuthDir . DIRECTORY_SEPARATOR . 'auth_creds.php';
$g2mlLockFile  = $g2mlAuthDir . DIRECTORY_SEPARATOR . '.installed';
$g2mlTokenFile = $g2mlAuthDir . DIRECTORY_SEPARATOR . '.install_token';
$g2mlSqlDir    = $g2mlWebRoot . DIRECTORY_SEPARATOR . '_sql';
$g2mlSecurity  = $g2mlWebRoot . DIRECTORY_SEPARATOR . '_functions'
    . DIRECTORY_SEPARATOR . 'security.php';

// The three component directories that each need a .auth/auth_creds.php
// include pointing at the shared file above.
$g2mlComponents = [
    'Go2My.Link' => $g2mlWebRoot . DIRECTORY_SEPARATOR . 'Go2My.Link',
    'G2My.Link'  => $g2mlWebRoot . DIRECTORY_SEPARATOR . 'G2My.Link',
    'Lnks.page'  => $g2mlWebRoot . DIRECTORY_SEPARATOR . 'Lnks.page',
];

// ============================================================================
// 🔒 Already installed? Then this page does not exist
// ============================================================================
// Finishing the installer writes a lock file (web/_auth_keys/.installed). From
// then on, every request gets a plain "404 Not Found" and nothing else: no page,
// no server path, no hint that an installer is here. This check runs before the
// session starts, so a visitor is not even given a session cookie.
//
// The request that finishes the installation is not affected: the lock file
// does not exist yet when that request begins, and its "Installation complete"
// screen is built later in this file.
//
// This file still has to be deleted after installation (see the screen at the
// end). The lock file is what makes the installer refuse to run; to run it
// again, remove the lock file first, and only on a machine you control.
// ============================================================================

if (file_exists($g2mlLockFile))
{
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    header('X-Robots-Tag: noindex, nofollow');
    echo 'Not Found';
    exit;
}

// The deploy never uploads web/_auth_keys (it holds live credentials), so on a
// new server the folder does not exist yet and must be made here (#316). If
// that is not possible, the requirements step below says the folder is not
// writable.
if (!is_dir($g2mlAuthDir) && is_writable($g2mlWebRoot))
{
    @mkdir($g2mlAuthDir, 0700);
}

// Harden the session cookie before the session starts.
$g2mlSecureCookie = false;
if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
{
    $g2mlSecureCookie = true;
}
elseif (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
{
    $g2mlSecureCookie = true;
}

// Always refuse session ids the server did not create. PHP 8.6 turns this on
// by default; setting it here makes every PHP version behave the same.
ini_set('session.use_strict_mode', '1');

session_set_cookie_params([
    'httponly' => true,
    'secure'   => $g2mlSecureCookie,
    'samesite' => 'Strict',
]);
session_start();

// Regenerate the session id once per installer session (anti-fixation).
if (empty($_SESSION['g2ml_install_started']))
{
    session_regenerate_id(true);
    $_SESSION['g2ml_install_started'] = true;
}

// ============================================================================
// 🔐 CSRF (installer-local — independent of the app's keyed CSRF)
// ============================================================================

function g2ml_install_csrf_token(): string
{
    if (empty($_SESSION['g2ml_install_csrf']))
    {
        $_SESSION['g2ml_install_csrf'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['g2ml_install_csrf'];
}

function g2ml_install_csrf_ok(): bool
{
    $supplied = $_POST['_csrf'] ?? '';
    $expected = $_SESSION['g2ml_install_csrf'] ?? '';

    if ($expected === '' || $supplied === '')
    {
        return false;
    }

    return hash_equals($expected, $supplied);
}

// ============================================================================
// 🔒 HTTPS + proof-of-control token
// ============================================================================

function g2ml_install_is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
    {
        return true;
    }

    if (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
    {
        return true;
    }

    // Allow a plaintext exception for local development only.
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($host === 'localhost' || strncmp($host, 'localhost:', 10) === 0 || strncmp($host, '127.0.0.1', 9) === 0)
    {
        return true;
    }

    return false;
}

/**
 * Read (creating on first use) the installer proof-of-control token. The token
 * is written to a file ON THE SERVER which the operator must read off disk and
 * paste into the wizard — a remote attacker who cannot read the filesystem
 * cannot drive the installer.
 */
function g2ml_install_token_value(string $tokenFile): string
{
    if (!file_exists($tokenFile))
    {
        @file_put_contents($tokenFile, bin2hex(random_bytes(32)), LOCK_EX);
        @chmod($tokenFile, 0600);
    }

    $value = @file_get_contents($tokenFile);

    if ($value === false)
    {
        return '';
    }

    return trim($value);
}

function g2ml_install_token_ok(string $tokenFile, string $supplied): bool
{
    $expected = g2ml_install_token_value($tokenFile);

    if ($expected === '' || $supplied === '')
    {
        return false;
    }

    return hash_equals($expected, trim($supplied));
}

// ============================================================================
// 🔧 Helpers
// ============================================================================

function g2ml_install_e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function g2ml_install_generate_key(): string
{
    // 32 bytes -> 64 hexadecimal characters (matches ENCRYPTION_SALT format).
    return bin2hex(random_bytes(32));
}

/**
 * Escape a value for safe embedding inside a single-quoted PHP string literal.
 */
function g2ml_install_php_literal(string $value): string
{
    $escaped = str_replace(['\\', "'"], ['\\\\', "\\'"], $value);

    return "'" . $escaped . "'";
}

/**
 * Split a SQL script into individual statements, honouring DELIMITER changes
 * (used by stored-procedure files) and skipping full-line comments.
 */
function g2ml_install_split_sql(string $sql): array
{
    $lines      = preg_split("/\r\n|\n|\r/", $sql);
    $delimiter  = ';';
    $buffer     = '';
    $statements = [];

    foreach ($lines as $line)
    {
        $trimmed = trim($line);

        if ($trimmed === '')
        {
            continue;
        }

        // Skip full-line comments (-- ... or # ...).
        if (strpos($trimmed, '--') === 0 || strpos($trimmed, '#') === 0)
        {
            continue;
        }

        // Handle a DELIMITER directive (client-side only; not sent to MySQL).
        if (preg_match('/^DELIMITER\s+(\S+)\s*$/i', $trimmed, $matches) === 1)
        {
            $delimiter = $matches[1];
            continue;
        }

        $buffer .= $line . "\n";

        $delimiterLength = strlen($delimiter);

        if (substr(rtrim($trimmed), -$delimiterLength) === $delimiter)
        {
            $statement = rtrim($buffer);
            $statement = substr($statement, 0, strlen($statement) - $delimiterLength);
            $statement = trim($statement);

            if ($statement !== '')
            {
                $statements[] = $statement;
            }

            $buffer = '';
        }
    }

    if (trim($buffer) !== '')
    {
        $statements[] = trim($buffer);
    }

    return $statements;
}

/**
 * Execute every statement in a SQL file against the connected database.
 * Skips CREATE DATABASE / USE statements (we connect directly to the target).
 *
 * @return array{ok: bool, count: int, error?: string, statement?: string}
 */
function g2ml_install_run_sql_file(mysqli $db, string $path): array
{
    $sql = file_get_contents($path);

    if ($sql === false)
    {
        return ['ok' => false, 'count' => 0, 'error' => 'Unable to read file.'];
    }

    $statements = g2ml_install_split_sql($sql);
    $executed   = 0;

    foreach ($statements as $statement)
    {
        if (preg_match('/^(CREATE\s+DATABASE|USE)\b/i', $statement) === 1)
        {
            continue;
        }

        if ($db->query($statement) === false)
        {
            return [
                'ok'        => false,
                'count'     => $executed,
                'error'     => $db->error,
                'statement' => substr($statement, 0, 200),
            ];
        }

        $executed = $executed + 1;
    }

    return ['ok' => true, 'count' => $executed];
}

/**
 * Connect to MySQL with the given credentials. Returns the mysqli object on
 * success or a string error message on failure.
 *
 * @return mysqli|string
 */
function g2ml_install_connect(array $creds)
{
    mysqli_report(MYSQLI_REPORT_OFF);

    $db = @new mysqli(
        $creds['host'],
        $creds['user'],
        $creds['pass'],
        $creds['name'],
        (int) $creds['port']
    );

    if ($db->connect_errno !== 0)
    {
        return 'Connection failed (' . $db->connect_errno . '): ' . $db->connect_error;
    }

    if ($db->set_charset($creds['charset']) === false)
    {
        return 'Connected, but failed to set charset "' . $creds['charset'] . '": ' . $db->error;
    }

    $db->query("SET time_zone = '+00:00'");

    return $db;
}

/**
 * Confirm the target database's own default collation is utf8mb4_unicode_ci,
 * correcting it if the connected user is allowed to and refusing to move on
 * if it is not.
 *
 * WHY THIS MATTERS (#196). A hosting panel usually creates a database using
 * the SERVER's own default collation, not ours. The tables are fine either
 * way — every CREATE TABLE states its own collation — but a stored
 * procedure's local variables take their collation from the DATABASE
 * instead, so a procedure created from files older than #196 can fail its
 * variable-to-column comparisons with "illegal mix of collations" when the
 * database's default is a different utf8mb4 collation. The visible symptom
 * is creating a link with a generated short code failing with "Failed to
 * generate a unique short code" (a custom alias is inserted directly and
 * never calls the procedure, so it is unaffected) — and, on a database that
 * already holds links, every redirect lookup failing the same way. A
 * procedure imported from files older than #197 still swallows that error,
 * with nothing in any log explaining why; the procedure files this
 * installer imports next (below) removed that handler, so the same error
 * now reaches dbCallProcedure(), which logs it. Those files also state the
 * collation explicitly on every such comparison (see their own headers),
 * which is why this check is a second, independent safeguard against a
 * database whose collation was never fixed.
 *
 * @param  mysqli $db      An already-connected handle to the target database.
 * @param  string $dbName  The database name, as entered on the previous step.
 * @return array{ok: bool, error?: string}
 */
function g2ml_install_check_collation(mysqli $db, string $dbName): array
{
    // Read the collation first, over a bound parameter — safe for any
    // $dbName, because here it is a query VALUE, not something placed
    // literally inside a statement.
    $readCollation = static function () use ($db, $dbName): ?string
    {
        $statement = $db->prepare(
            'SELECT DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?'
        );

        if ($statement === false)
        {
            return null;
        }

        $statement->bind_param('s', $dbName);
        $statement->execute();
        $statement->bind_result($collationName);
        $found = $statement->fetch();
        $statement->close();

        if ($found !== true)
        {
            return null;
        }

        return $collationName;
    };

    $collation = $readCollation();

    if ($collation === 'utf8mb4_unicode_ci')
    {
        return ['ok' => true];
    }

    // Not yet correct, so try to fix it. The statement below is a fixed
    // constant — no database name or any other value is joined into it —
    // because $db was connected with the target database already selected
    // (g2ml_install_connect() passes $creds['name'] to the mysqli
    // constructor), so a nameless ALTER DATABASE applies to it directly.
    // It is run as a plain query rather than a prepared one because MySQL
    // 8.4.11 refuses to prepare ALTER DATABASE at all — error 1295, "This
    // command is not supported in the prepared statement protocol yet"
    // (checked 2026-09-25); MariaDB 11.8.9 accepts the prepared form, so
    // preparing it would silently stop the automatic correction working on
    // MySQL. Either way there is no user input in this statement to
    // validate or escape. This can still fail quietly (mysqli_report is OFF
    // for the whole installer, see g2ml_install_connect() above) when the
    // connected user has no ALTER privilege on the database itself —
    // common on shared hosting, where a panel-created user is often scoped
    // to DML only. That is not a bug in this installer; it is outside what
    // it can do, and the re-check below is what tells the two cases apart.
    $db->query('ALTER DATABASE CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

    $collation = $readCollation();

    if ($collation === 'utf8mb4_unicode_ci')
    {
        return ['ok' => true];
    }

    return [
        'ok'    => false,
        'error' => 'The database "' . $dbName . '" has collation "' . ($collation ?? 'unknown')
            . '", not utf8mb4_unicode_ci, and this installer could not correct it (the database user '
            . 'may not have the ALTER privilege on it). Run this in your hosting panel or a MySQL '
            . 'client with a user that can alter the database, then try again: '
            . 'ALTER DATABASE `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; '
            . 'Go2My.Link requires this collation (#196).',
    ];
}

/**
 * Build the full server-wide auth_creds.php file contents.
 */
function g2ml_install_render_creds(array $creds, string $salt, string $secondaryKey): string
{
    $host      = g2ml_install_php_literal($creds['host']);
    $user      = g2ml_install_php_literal($creds['user']);
    $pass      = g2ml_install_php_literal($creds['pass']);
    $name      = g2ml_install_php_literal($creds['name']);
    $charset   = g2ml_install_php_literal($creds['charset']);
    $port      = (int) $creds['port'];
    $saltLit   = g2ml_install_php_literal($salt);
    $keyLit    = g2ml_install_php_literal($secondaryKey);

    $generated = gmdate('Y-m-d H:i:s') . ' UTC';

    $template = <<<PHP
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
 * 🔐 Go2My.Link — Server-Wide Authentication Credentials
 * ============================================================================
 *
 * GENERATED BY THE INSTALLER on {$generated}.
 *
 * Shared by ALL components (Go2My.Link, G2My.Link, Lnks.page). Each component's
 * own .auth/auth_creds.php includes this file.
 *
 * ⚠️  Keep this file OUTSIDE any web root and OUT of version control.
 *     Do NOT change ENCRYPTION_SALT after first use or encrypted data becomes
 *     unrecoverable.
 *
 * @package    Go2My.Link
 * @subpackage Configuration
 * ============================================================================
 */

// 🛡️ Direct access guard
// Compares the real resolved paths, not just the file names. Comparing names
// wrongly fired when a different file with the same name (for example the
// admin cron.php endpoint loading the shared cron.php library) was the script
// being run, which redirected before the endpoint's jobs could run (#198).
// realpath('') returns the current folder, hence the empty check.
\$g2mlGuardScriptPath = (string) (\$_SERVER['SCRIPT_FILENAME'] ?? '');
if (\$g2mlGuardScriptPath !== '' && realpath(\$g2mlGuardScriptPath) === realpath(__FILE__))
{
    header('Location: https://go2my.link');
    exit;
}
unset(\$g2mlGuardScriptPath);

// 🗄️ Database connection credentials
if (!defined('DB_HOST'))
{
    define('DB_HOST', {$host});
}

if (!defined('DB_USER'))
{
    define('DB_USER', {$user});
}

if (!defined('DB_PASS'))
{
    define('DB_PASS', {$pass});
}

if (!defined('DB_NAME'))
{
    define('DB_NAME', {$name});
}

if (!defined('DB_CHARSET'))
{
    define('DB_CHARSET', {$charset});
}

if (!defined('DB_PORT'))
{
    define('DB_PORT', {$port});
}

// 🔑 Encryption salt & keys (generated; AES-256-GCM via _functions/security.php)
if (!defined('ENCRYPTION_SALT'))
{
    define('ENCRYPTION_SALT', {$saltLit});
}

if (!defined('ENCRYPTION_KEY_SECONDARY'))
{
    define('ENCRYPTION_KEY_SECONDARY', {$keyLit});
}

// 🛡️ Trusted reverse proxies (OPTIONAL — leave undefined on Dreamhost)
// g2ml_getClientIP() returns REMOTE_ADDR and IGNORES X-Forwarded-For /
// X-Real-Ip unless the immediate peer (REMOTE_ADDR) is listed here. Define
// this ONLY if the app sits behind a reverse proxy / load balancer you
// control; supply a comma-separated list of that proxy's IPs and/or CIDR
// ranges (e.g. '10.0.0.0/8, 192.168.1.5'). Undefined or empty => trust none
// => forged headers cannot poison the activity log or evade per-IP limits.
// if (!defined('TRUSTED_PROXIES'))
// {
//     define('TRUSTED_PROXIES', '');
// }

// 🔐 Third-party service credentials (fallback; primary storage is tblSettings)
// Nothing reads these yet, and there is no settings screen. CAPTCHA keys are
// the captcha.* rows of tblSettings (docs/INSTALL.md).
if (!defined('MS365_CLIENT_ID'))
{
    define('MS365_CLIENT_ID', '');
}

if (!defined('MS365_CLIENT_SECRET'))
{
    define('MS365_CLIENT_SECRET', '');
}

if (!defined('GOOGLE_CLIENT_ID'))
{
    define('GOOGLE_CLIENT_ID', '');
}

if (!defined('GOOGLE_CLIENT_SECRET'))
{
    define('GOOGLE_CLIENT_SECRET', '');
}

if (!defined('RECAPTCHA_SITE_KEY'))
{
    define('RECAPTCHA_SITE_KEY', '');
}

if (!defined('RECAPTCHA_SECRET_KEY'))
{
    define('RECAPTCHA_SECRET_KEY', '');
}

if (!defined('TURNSTILE_SITE_KEY'))
{
    define('TURNSTILE_SITE_KEY', '');
}

if (!defined('TURNSTILE_SECRET_KEY'))
{
    define('TURNSTILE_SECRET_KEY', '');
}
PHP;

    return $template . "\n";
}

/**
 * Build a per-component thin include that pulls in the shared creds file.
 */
function g2ml_install_render_component_include(string $componentName): string
{
    return <<<PHP
<?php
/**
 * Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 */

/**
 * 🔐 {$componentName} — component credentials include.
 * Generated by the installer. Includes the shared server-wide auth_creds.php.
 * Define DB_* constants ABOVE the include to override per-component.
 */

// Compares the real resolved paths, not just the file names. Comparing names
// wrongly fired when a different file with the same name (for example the
// admin cron.php endpoint loading the shared cron.php library) was the script
// being run, which redirected before the endpoint's jobs could run (#198).
// realpath('') returns the current folder, hence the empty check.
\$g2mlGuardScriptPath = (string) (\$_SERVER['SCRIPT_FILENAME'] ?? '');
if (\$g2mlGuardScriptPath !== '' && realpath(\$g2mlGuardScriptPath) === realpath(__FILE__))
{
    header('Location: https://go2my.link');
    exit;
}
unset(\$g2mlGuardScriptPath);

\$serverWideAuthPath = dirname(__DIR__, 2)
    . DIRECTORY_SEPARATOR . '_auth_keys'
    . DIRECTORY_SEPARATOR . 'auth_creds.php';

if (file_exists(\$serverWideAuthPath))
{
    require_once \$serverWideAuthPath;
}
else
{
    error_log('[Go2My.Link] CRITICAL: Server-wide auth_creds.php not found at: ' . \$serverWideAuthPath);
}

PHP;
}

/**
 * Atomically write a file with restrictive (0600) permissions.
 */
function g2ml_install_write_file(string $path, string $contents): bool
{
    $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));

    if (file_put_contents($tmp, $contents, LOCK_EX) === false)
    {
        return false;
    }

    @chmod($tmp, 0600);

    if (rename($tmp, $path) === false)
    {
        @unlink($tmp);
        return false;
    }

    @chmod($path, 0600);

    return true;
}

/**
 * Create the system-wide GlobalAdmin user with a hashed password and the
 * 'global-admin' account type (web/_sql/seeds/011_account_types.sql).
 *
 * If a GlobalAdmin already exists, no second one is made. The one exception
 * to refusing is an installation that was interrupted after this step (for
 * example the browser session ran out before "Finish"): entering the SAME
 * username, email and password as the existing administrator carries on, with
 * 'resumed' set to true. Nothing in the database is changed in that case.
 *
 * @return array{ok: bool, error: string, resumed?: bool}
 */
function g2ml_install_create_admin(mysqli $db, array $admin, string $securityPath): array
{
    // Refuse if a GlobalAdmin already exists — prevents minting extra super-admins.
    $existing = $db->query("SELECT 1 FROM `tblUsers` WHERE `role` = 'GlobalAdmin' LIMIT 1");
    if ($existing !== false && $existing->num_rows > 0)
    {
        if (g2ml_install_admin_matches($db, $admin))
        {
            return ['ok' => true, 'error' => '', 'resumed' => true];
        }

        return [
            'ok'    => false,
            'error' => 'A GlobalAdmin account already exists. Refusing to create another. To finish an '
                . 'interrupted installation, enter that account\'s own username, email and password.',
        ];
    }

    // Hash the password with the project's canonical hasher when available.
    if (!function_exists('g2ml_hashPassword') && file_exists($securityPath))
    {
        require_once $securityPath;
    }

    if (function_exists('g2ml_hashPassword'))
    {
        $hash = g2ml_hashPassword($admin['password']);
    }
    elseif (defined('PASSWORD_ARGON2ID'))
    {
        $hash = password_hash($admin['password'], PASSWORD_ARGON2ID, [
            'memory_cost' => 65536,
            'time_cost'   => 4,
            'threads'     => 1,
        ]);
    }
    else
    {
        $hash = password_hash($admin['password'], PASSWORD_BCRYPT, ['cost' => 12]);
    }

    $displayName = trim($admin['firstName'] . ' ' . $admin['lastName']);

    if ($displayName === '')
    {
        $displayName = $admin['username'];
    }

    $db->begin_transaction();

    $insertUser = $db->prepare(
        "INSERT INTO tblUsers
            (orgHandle, username, email, emailVerified, emailVerifiedAt,
             passwordHash, passwordChangedAt, firstName, lastName, displayName,
             role, isActive, locale, timezone)
         VALUES
            ('[default]', ?, ?, 1, NOW(), ?, NOW(), ?, ?, ?, 'GlobalAdmin', 1, 'en-GB', 'UTC')"
    );

    if ($insertUser === false)
    {
        $db->rollback();
        return ['ok' => false, 'error' => 'Prepare failed: ' . $db->error];
    }

    $insertUser->bind_param(
        'ssssss',
        $admin['username'],
        $admin['email'],
        $hash,
        $admin['firstName'],
        $admin['lastName'],
        $displayName
    );

    if ($insertUser->execute() === false)
    {
        $error = $insertUser->error;
        $insertUser->close();
        $db->rollback();
        return ['ok' => false, 'error' => 'Could not create the user (is the username/email already taken?): ' . $error];
    }

    $newUserUID = $db->insert_id;
    $insertUser->close();

    // Assign the 'global-admin' account type within the [default] org. The
    // spelling must match the seed file: the column has a foreign key to
    // tblAccountTypes, and a wrong value rolls the whole account back (#316).
    $insertType = $db->prepare(
        "INSERT INTO `tblUserAccountTypes`
            (`userUID`, `orgHandle`, `accountTypeID`, `grantedByUserUID`, `grantedAt`, `expiresAt`, `isActive`)
         VALUES (?, '[default]', 'global-admin', NULL, NOW(), NULL, 1)"
    );

    if ($insertType === false)
    {
        $db->rollback();
        return ['ok' => false, 'error' => 'Prepare failed (account type): ' . $db->error];
    }

    $insertType->bind_param('i', $newUserUID);

    if ($insertType->execute() === false)
    {
        $error = $insertType->error;
        $insertType->close();
        $db->rollback();
        return ['ok' => false, 'error' => 'Could not assign the GlobalAdmin account type: ' . $error];
    }

    $insertType->close();
    $db->commit();

    return ['ok' => true, 'error' => ''];
}

/**
 * Say whether the details entered belong to an active GlobalAdmin that is
 * already in the database: same username, same email and the right password.
 */
function g2ml_install_admin_matches(mysqli $db, array $admin): bool
{
    $statement = $db->prepare(
        "SELECT `passwordHash` FROM `tblUsers`
         WHERE `role` = 'GlobalAdmin' AND `isActive` = 1 AND `username` = ? AND `email` = ?
         LIMIT 1"
    );

    if ($statement === false)
    {
        return false;
    }

    $statement->bind_param('ss', $admin['username'], $admin['email']);
    $statement->execute();
    $statement->bind_result($passwordHash);
    $found = $statement->fetch();
    $statement->close();

    if ($found !== true)
    {
        return false;
    }

    return password_verify($admin['password'], (string) $passwordHash);
}

/**
 * Import every .sql file in web/_sql/schema, then procedures, then seeds, each
 * folder in file name order. New numbered files are picked up with no change
 * here. Migrations are not run: a new database gets the same result from the
 * schema and seed files. Stops at the first file that fails.
 *
 * @return array{ok: bool, log: array<int, array<string, mixed>>}
 */
function g2ml_install_import(mysqli $db, string $sqlDir): array
{
    $importLog = [];

    $groups = [
        'Schema'             => $sqlDir . DIRECTORY_SEPARATOR . 'schema',
        'Stored procedures'  => $sqlDir . DIRECTORY_SEPARATOR . 'procedures',
        'Seed data'          => $sqlDir . DIRECTORY_SEPARATOR . 'seeds',
    ];

    foreach ($groups as $groupLabel => $dir)
    {
        $files = glob($dir . DIRECTORY_SEPARATOR . '*.sql');

        // A folder that is missing or empty means part of the code was not
        // uploaded. Carrying on would report success for a database with
        // pieces missing.
        if ($files === false || count($files) === 0)
        {
            $importLog[] = [
                'group'     => $groupLabel,
                'file'      => basename($dir) . '/*.sql',
                'ok'        => false,
                'count'     => 0,
                'error'     => 'No SQL files were found in this folder. Upload web/_sql in full.',
                'statement' => '',
            ];

            return ['ok' => false, 'log' => $importLog];
        }

        sort($files);

        foreach ($files as $file)
        {
            $result = g2ml_install_run_sql_file($db, $file);
            $entry  = [
                'group' => $groupLabel,
                'file'  => basename($file),
                'ok'    => $result['ok'],
                'count' => $result['count'],
            ];

            if (!$result['ok'])
            {
                $entry['error']     = $result['error'] ?? 'Unknown error';
                $entry['statement'] = $result['statement'] ?? '';
                $importLog[]        = $entry;

                return ['ok' => false, 'log' => $importLog];
            }

            $importLog[] = $entry;
        }
    }

    return ['ok' => true, 'log' => $importLog];
}

/**
 * Read an encryption key out of a credentials file that is already there, so
 * that finishing a second time never replaces a key that may have been used.
 * Returns null when there is no file, no such key, or only the template's
 * "CHANGE_ME" placeholder.
 */
function g2ml_install_existing_key(string $credsFile, string $constantName): ?string
{
    if (!is_file($credsFile))
    {
        return null;
    }

    $contents = file_get_contents($credsFile);

    if ($contents === false)
    {
        return null;
    }

    $pattern = "/^\s*define\(\s*'" . preg_quote($constantName, '/') . "'\s*,\s*'([^'\\\\]{32,})'\s*\)/m";

    if (preg_match($pattern, $contents, $matches) !== 1)
    {
        return null;
    }

    if (strpos($matches[1], 'CHANGE_ME') === 0)
    {
        return null;
    }

    return $matches[1];
}

/**
 * The last step: write the shared credentials file, make sure each component
 * has its include file, and only then write the lock file.
 *
 * If anything fails, no lock file is written, so the problem can be put right
 * and the step run again. Locking a half-finished installation would leave a
 * site that cannot start and an installer that refuses to run.
 *
 * @param  array<string, string> $components  Component name => component folder.
 * @return array{ok: bool, errors: array<int, string>, notices: array<int, string>, components: array<string, string>}
 */
function g2ml_install_finalise(array $dbCreds, string $authDir, array $components): array
{
    $result = ['ok' => false, 'errors' => [], 'notices' => [], 'components' => []];

    if (!is_dir($authDir) || !is_writable($authDir))
    {
        $result['errors'][] = 'The credentials directory (web/_auth_keys) is not writable. Fix permissions and retry.';

        return $result;
    }

    $credsFile = $authDir . DIRECTORY_SEPARATOR . 'auth_creds.php';
    $lockFile  = $authDir . DIRECTORY_SEPARATOR . '.installed';

    $salt = g2ml_install_existing_key($credsFile, 'ENCRYPTION_SALT');
    if ($salt === null)
    {
        $salt = g2ml_install_generate_key();
    }

    $secondary = g2ml_install_existing_key($credsFile, 'ENCRYPTION_KEY_SECONDARY');
    if ($secondary === null)
    {
        $secondary = g2ml_install_generate_key();
    }

    $credsBody = g2ml_install_render_creds($dbCreds, $salt, $secondary);

    if (!g2ml_install_write_file($credsFile, $credsBody))
    {
        $result['errors'][] = 'Failed to write the credentials file.';

        return $result;
    }

    // Defence-in-depth: drop a deny-all guard into _auth_keys/ in case the
    // directory is ever mis-mapped into a web root.
    $authHtaccess = $authDir . DIRECTORY_SEPARATOR . '.htaccess';
    if (!file_exists($authHtaccess))
    {
        @file_put_contents($authHtaccess, "Require all denied\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n");
    }

    $authIndex = $authDir . DIRECTORY_SEPARATOR . 'index.php';
    if (!file_exists($authIndex))
    {
        @file_put_contents($authIndex, "<?php\nheader('Location: https://go2my.link');\nexit;\n");
    }

    // Verify the credentials file is not group/other-readable.
    clearstatcache();
    $credsMode = @fileperms($credsFile);
    if ($credsMode !== false && ($credsMode & 0077) !== 0)
    {
        $result['notices'][] = 'Credentials written, but the file is group/other-readable — tighten it now (chmod 600 web/_auth_keys/auth_creds.php).';
    }

    // Ensure each component has its thin include (create only if missing).
    $allIncludesReady = true;

    foreach ($components as $componentName => $componentDir)
    {
        $includeDir  = $componentDir . DIRECTORY_SEPARATOR . '.auth';
        $includeFile = $includeDir . DIRECTORY_SEPARATOR . 'auth_creds.php';

        // The .auth/ directory is deliberately NOT tracked in git (it holds
        // credentials), and the SFTP mirror excludes it, so on a fresh deploy
        // it will not exist yet. Create it rather than reporting
        // 'missing-dir' — otherwise the component has no thin include and the
        // site cannot boot.
        if (!file_exists($includeFile) && !is_dir($includeDir))
        {
            @mkdir($includeDir, 0700, true);
        }

        if (file_exists($includeFile))
        {
            $result['components'][$componentName] = 'present';
        }
        elseif (is_dir($includeDir) && is_writable($includeDir))
        {
            $body = g2ml_install_render_component_include($componentName);

            if (g2ml_install_write_file($includeFile, $body))
            {
                $result['components'][$componentName] = 'created';
            }
            else
            {
                $result['components'][$componentName] = 'write-failed';
                $allIncludesReady                     = false;
            }
        }
        else
        {
            $result['components'][$componentName] = 'missing-dir';
            $allIncludesReady                     = false;
        }

        if ($result['components'][$componentName] === 'write-failed' || $result['components'][$componentName] === 'missing-dir')
        {
            $result['errors'][] = 'Could not create ' . $componentName . '/.auth/auth_creds.php ('
                . $result['components'][$componentName] . '). Make the ' . $componentName
                . ' folder writable, then press the button again.';
        }
    }

    if (!$allIncludesReady)
    {
        return $result;
    }

    // Write the lock file to disable the installer.
    if (@file_put_contents($lockFile, 'Installed ' . gmdate('Y-m-d H:i:s') . " UTC\n") === false)
    {
        $result['errors'][] = 'Could not write the lock file in web/_auth_keys, so the installer is still open. Fix permissions and press the button again.';

        return $result;
    }

    @chmod($lockFile, 0600);

    // Say that this is the live copy, when it clearly is and nothing says so
    // yet. Without it, timed jobs and clean-ups never run (#158).
    $copyRoot        = dirname($authDir);
    $environmentFile = $copyRoot . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'environment.php';

    if (file_exists($environmentFile))
    {
        require_once $environmentFile;

        $markNotice = g2ml_installerMarkCopy($copyRoot, (string) ($_SERVER['HTTP_HOST'] ?? ''));

        if ($markNotice !== '')
        {
            $result['notices'][] = $markNotice;
        }
    }

    $result['ok'] = true;

    return $result;
}

// ============================================================================
// 🚦 Installation state
// ============================================================================
// The guard near the top of this file has already answered 404 for a request
// that arrives after installation, so this flag is normally false here. The lock
// file is read again so that a lock written by another request since that guard
// ran is still honoured: nothing is processed then. The flag also becomes true
// inside the request that finishes the installation, so the "Installation
// complete" screen can be shown once.

$alreadyInstalled = false;

if (file_exists($g2mlLockFile))
{
    $alreadyInstalled = true;
}

// ============================================================================
// 🧭 Determine current step & process actions
// ============================================================================

$step    = 0;
$errors  = [];
$notices = [];

if (!$alreadyInstalled)
{
    $requestedStep = $_POST['step'] ?? ($_GET['step'] ?? '0');
    $action        = $_POST['action'] ?? '';

    if ($action !== '')
    {
        if (!g2ml_install_csrf_ok())
        {
            $errors[] = 'Security token mismatch. Please restart the installer.';
            $step     = 0;
        }
        elseif (!g2ml_install_is_https())
        {
            $errors[] = 'Refusing to handle secrets over plain HTTP. Reload this page over HTTPS.';
            $step     = 0;
        }
        elseif ($action === 'verify_token')
        {
            // Proof-of-control: the operator must paste the token from the
            // server-side file web/_auth_keys/.install_token.
            if (g2ml_install_token_ok($g2mlTokenFile, (string) ($_POST['install_token'] ?? '')))
            {
                $_SESSION['g2ml_install_token_ok'] = true;
                $step = 1;
            }
            else
            {
                $errors[] = 'Installer token incorrect. Open web/_auth_keys/.install_token on the server and paste its exact contents.';
                $step     = 0;
            }
        }
        elseif (empty($_SESSION['g2ml_install_token_ok']))
        {
            $errors[] = 'Please enter the installer token first.';
            $step     = 0;
        }
        else
        {
            // ----------------------------------------------------------------
            // Action: test database connection (from step 1)
            // ----------------------------------------------------------------
            if ($action === 'test_db')
            {
                $creds = [
                    'host'    => trim((string) ($_POST['db_host'] ?? '')),
                    'port'    => (int) ($_POST['db_port'] ?? 3306),
                    'name'    => trim((string) ($_POST['db_name'] ?? '')),
                    'user'    => trim((string) ($_POST['db_user'] ?? '')),
                    'pass'    => (string) ($_POST['db_pass'] ?? ''),
                    'charset' => trim((string) ($_POST['db_charset'] ?? 'utf8mb4')),
                ];

                if ($creds['host'] === '' || $creds['name'] === '' || $creds['user'] === '')
                {
                    $errors[] = 'Host, database name and username are required.';
                    $step     = 1;
                }
                else
                {
                    $connection = g2ml_install_connect($creds);

                    if (is_string($connection))
                    {
                        $errors[] = $connection;
                        $step     = 1;
                    }
                    else
                    {
                        // #196: a database created through a hosting panel
                        // usually gets the SERVER's own default collation,
                        // not ours — checked (and corrected where allowed)
                        // here, before the wizard is let through to import
                        // anything against it.
                        $collationCheck = g2ml_install_check_collation($connection, $creds['name']);
                        $connection->close();

                        if (!$collationCheck['ok'])
                        {
                            $errors[] = $collationCheck['error'];
                            $step     = 1;
                        }
                        else
                        {
                            $_SESSION['g2ml_install_db'] = $creds;
                            $notices[] = 'Database connection successful.';
                            $step      = 2;
                        }
                    }
                }
            }
            // ----------------------------------------------------------------
            // Action: import schema + procedures + seeds (from step 2)
            // ----------------------------------------------------------------
            elseif ($action === 'import')
            {
                if (empty($_SESSION['g2ml_install_db']))
                {
                    $errors[] = 'Database details were lost. Please re-enter them.';
                    $step     = 1;
                }
                else
                {
                    $connection = g2ml_install_connect($_SESSION['g2ml_install_db']);

                    if (is_string($connection))
                    {
                        $errors[] = $connection;
                        $step     = 1;
                    }
                    else
                    {
                        $imported  = g2ml_install_import($connection, $g2mlSqlDir);
                        $importLog = $imported['log'];
                        $importOk  = $imported['ok'];

                        $connection->close();
                        $_SESSION['g2ml_install_import_log'] = $importLog;

                        if ($importOk)
                        {
                            $_SESSION['g2ml_install_imported'] = true;
                            $notices[] = 'Database import completed successfully.';
                            $step      = 3;
                        }
                        else
                        {
                            $errors[] = 'Import halted on an error (see the log below). Fix it and retry.';
                            $step     = 2;
                        }
                    }
                }
            }
            // ----------------------------------------------------------------
            // Action: create the GlobalAdmin (from step 3)
            // ----------------------------------------------------------------
            elseif ($action === 'create_admin')
            {
                $admin = [
                    'username'  => trim((string) ($_POST['admin_username'] ?? '')),
                    'email'     => trim((string) ($_POST['admin_email'] ?? '')),
                    'password'  => (string) ($_POST['admin_password'] ?? ''),
                    'confirm'   => (string) ($_POST['admin_password_confirm'] ?? ''),
                    'firstName' => trim((string) ($_POST['admin_first_name'] ?? '')),
                    'lastName'  => trim((string) ($_POST['admin_last_name'] ?? '')),
                ];

                if ($admin['username'] === '' || $admin['email'] === '' || $admin['password'] === '')
                {
                    $errors[] = 'Username, email and password are required.';
                }

                if (preg_match('/^[A-Za-z0-9._-]{3,50}$/', $admin['username']) !== 1)
                {
                    $errors[] = 'Username must be 3–50 characters (letters, numbers, dot, underscore, hyphen).';
                }

                if (filter_var($admin['email'], FILTER_VALIDATE_EMAIL) === false)
                {
                    $errors[] = 'Please enter a valid email address.';
                }

                if (strlen($admin['password']) < 12)
                {
                    $errors[] = 'Password must be at least 12 characters.';
                }

                if ($admin['password'] !== $admin['confirm'])
                {
                    $errors[] = 'The two passwords do not match.';
                }

                if (empty($_SESSION['g2ml_install_db']))
                {
                    $errors[] = 'Database details were lost. Please re-enter them.';
                }

                if (count($errors) === 0)
                {
                    $connection = g2ml_install_connect($_SESSION['g2ml_install_db']);

                    if (is_string($connection))
                    {
                        $errors[] = $connection;
                        $step     = 3;
                    }
                    else
                    {
                        $created = g2ml_install_create_admin($connection, $admin, $g2mlSecurity);
                        $connection->close();

                        if ($created['ok'])
                        {
                            $_SESSION['g2ml_install_admin_done'] = true;
                            if (!empty($created['resumed']))
                            {
                                $notices[] = 'The existing GlobalAdmin account was confirmed. Nothing was changed.';
                            }
                            else
                            {
                                $notices[] = 'GlobalAdmin account created.';
                            }

                            $step = 4;
                        }
                        else
                        {
                            $errors[] = $created['error'];
                            $step     = 3;
                        }
                    }
                }
                else
                {
                    $step = 3;
                }
            }
            // ----------------------------------------------------------------
            // Action: finalise — write creds, ensure includes, write lock
            // ----------------------------------------------------------------
            elseif ($action === 'finalise')
            {
                if (empty($_SESSION['g2ml_install_db']) || empty($_SESSION['g2ml_install_admin_done']))
                {
                    $errors[] = 'Earlier steps are incomplete. Please start again.';
                    $step     = 0;
                }
                else
                {
                    $finished = g2ml_install_finalise($_SESSION['g2ml_install_db'], $g2mlAuthDir, $g2mlComponents);

                    foreach ($finished['notices'] as $notice)
                    {
                        $notices[] = $notice;
                    }

                    if ($finished['ok'])
                    {
                        // Clear secrets from the session.
                        unset($_SESSION['g2ml_install_db']);

                        $_SESSION['g2ml_install_components'] = $finished['components'];
                        $alreadyInstalled                    = true;
                        $step                                = 5;
                    }
                    else
                    {
                        foreach ($finished['errors'] as $finishError)
                        {
                            $errors[] = $finishError;
                        }

                        $step = 4;
                    }
                }
            }
        }
    }
    else
    {
        $step = (int) $requestedStep;

        if ($step < 0 || $step > 4)
        {
            $step = 0;
        }

        // Do not show later-step forms until the installer token is verified.
        if (empty($_SESSION['g2ml_install_token_ok']) && $step > 0)
        {
            $step = 0;
        }
    }
}

// ============================================================================
// 🌍 Environment checks (step 0)
// ============================================================================

function g2ml_install_requirements(string $authDir, string $sqlDir, array $components, bool $showVersion = false): array
{
    $checks = [];

    $phpOk    = version_compare(PHP_VERSION, '8.4.0', '>=');

    // The exact PHP version is only shown to somebody who has entered the
    // installer token. Anybody can open this page before that (#319).
    $versionLabel = 'PHP 8.4 or newer';
    if ($showVersion)
    {
        $versionLabel .= ' (found ' . PHP_VERSION . ')';
    }
    $checks[] = ['label' => $versionLabel, 'ok' => $phpOk];

    // Advice about the PHP version. This never blocks the install: it only adds
    // a warning line. The installer's own text is plain English (it runs before
    // any database or translations exist). The helper is loaded only if it is
    // there, because the installer can also run on its own.
    $supportFile = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'php_support.php';
    if (file_exists($supportFile))
    {
        require_once $supportFile;
    }

    if ($showVersion && $phpOk && function_exists('g2ml_phpSupportStatus') && function_exists('g2ml_phpSupportMessage'))
    {
        $supportStatus = g2ml_phpSupportStatus(PHP_VERSION_ID, PHP_EXTRA_VERSION);
        if ($supportStatus === 'pre-release' || $supportStatus === 'untested')
        {
            $checks[] = [
                'label' => g2ml_phpSupportMessage($supportStatus, PHP_VERSION),
                'ok'    => true,
                'warn'  => true,
            ];
        }
    }

    $checks[] = ['label' => 'mysqli extension', 'ok' => extension_loaded('mysqli')];
    $checks[] = ['label' => 'openssl extension', 'ok' => extension_loaded('openssl')];
    $checks[] = ['label' => 'mbstring extension', 'ok' => extension_loaded('mbstring')];
    $checks[] = ['label' => 'Argon2id password hashing', 'ok' => defined('PASSWORD_ARGON2ID')];
    $checks[] = ['label' => 'Credentials dir writable (web/_auth_keys)', 'ok' => is_dir($authDir) && is_writable($authDir)];
    $checks[] = ['label' => 'SQL directory readable (web/_sql)', 'ok' => is_dir($sqlDir) && is_readable($sqlDir)];

    // The last step writes <component>/.auth/auth_creds.php, so find out now,
    // not after everything else is done, whether that will be possible.
    foreach ($components as $componentName => $componentDir)
    {
        $includeDir = $componentDir . DIRECTORY_SEPARATOR . '.auth';

        if (file_exists($includeDir . DIRECTORY_SEPARATOR . 'auth_creds.php'))
        {
            $ready = true;
        }
        elseif (is_dir($includeDir))
        {
            $ready = is_writable($includeDir);
        }
        else
        {
            $ready = is_dir($componentDir) && is_writable($componentDir);
        }

        $checks[] = ['label' => 'Credentials include can be written (' . $componentName . '/.auth)', 'ok' => $ready];
    }

    return $checks;
}

// ============================================================================
// 🎨 Output
// ============================================================================

$csrf      = g2ml_install_csrf_token();

// Ensure the proof-of-control token file exists so the operator can read it off
// disk before entering it (created only while the installer is unlocked).
if (!$alreadyInstalled)
{
    g2ml_install_token_value($g2mlTokenFile);
}

$dbDefaults = $_SESSION['g2ml_install_db'] ?? [
    'host'    => 'localhost',
    'port'    => 3306,
    'name'    => 'mwtools_Go2MyLink',
    'user'    => '',
    'pass'    => '',
    'charset' => 'utf8mb4',
];

header('X-Robots-Tag: noindex, nofollow');
header('Content-Type: text/html; charset=UTF-8');
?>
<!DOCTYPE html>
<html lang="en-GB" dir="ltr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Go2My.Link — Installer</title>
    <style>
        :root {
            color-scheme: light dark;
            --bg: #f4f6fb; --card: #ffffff; --text: #1c2333; --muted: #56607a;
            --border: #d8dee9; --brand: #2f6fed; --brand-text: #ffffff; --ok: #1a6a3a; --err: #b3261e; --warn: #8a5a00; /* Edges, buttons and message colours. */
        }
        @media (prefers-color-scheme: dark) {
            :root {
                --bg: #11151f; --card: #1b2130; --text: #e8ecf5; --muted: #9aa4ba;
                --border: #313a52; --brand: #6ea0ff; --brand-text: #11151f; --ok: #4cc587; --err: #ff6b61; --warn: #f0b44c; /* Edges, buttons and message colours. */
            }
        }
        * { box-sizing: border-box; }
        body {
            margin: 0; padding: 2rem 1rem; background: var(--bg); color: var(--text);
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            line-height: 1.5;
        }
        .wrap { max-width: 760px; margin: 0 auto; }
        .card {
            background: var(--card); border: 1px solid var(--border); border-radius: 12px;
            padding: 1.75rem; box-shadow: 0 6px 24px rgba(0,0,0,0.06);
        }
        h1 { font-size: 1.5rem; margin: 0 0 0.25rem; }
        h2 { font-size: 1.15rem; margin: 0 0 1rem; }
        p.lead { color: var(--muted); margin-top: 0; }
        .steps { display: flex; gap: 0.5rem; margin: 0 0 1.5rem; padding: 0; list-style: none; flex-wrap: wrap; }
        .steps li {
            font-size: 0.78rem; padding: 0.3rem 0.6rem; border-radius: 999px;
            border: 1px solid var(--border); color: var(--muted);
        }
        .steps li.active { background: var(--brand); color: var(--brand-text); border-color: var(--brand); } /* The current step, readable in light and dark. */
        .steps li.done { border-color: var(--ok); color: var(--ok); }
        label { display: block; font-weight: 600; margin: 0.9rem 0 0.3rem; font-size: 0.92rem; }
        input[type=text], input[type=number], input[type=email], input[type=password] {
            width: 100%; padding: 0.6rem 0.7rem; border: 1px solid var(--border);
            border-radius: 8px; background: var(--bg); color: var(--text); font-size: 0.95rem;
        }
        .hint { color: var(--muted); font-size: 0.82rem; margin: 0.25rem 0 0; }
        .row { display: flex; gap: 1rem; flex-wrap: wrap; }
        .row > div { flex: 1; min-width: 200px; }
        button {
            margin-top: 1.5rem; background: var(--brand); color: var(--brand-text); border: 0; /* The button, readable in light and dark. */
            padding: 0.7rem 1.3rem; border-radius: 8px; font-size: 1rem; cursor: pointer;
        }
        button:hover { filter: brightness(1.07); }
        .alert { border-radius: 8px; padding: 0.75rem 1rem; margin: 0 0 1rem; font-size: 0.92rem; }
        .alert-err { background: rgba(179,38,30,0.12); border: 1px solid var(--err); color: var(--err); }
        .alert-ok { background: rgba(31,122,68,0.12); border: 1px solid var(--ok); color: var(--ok); }
        ul.checks { list-style: none; padding: 0; margin: 0 0 1rem; }
        ul.checks li { padding: 0.4rem 0; border-bottom: 1px solid var(--border); }
        .badge-ok { color: var(--ok); font-weight: 700; }
        .badge-no { color: var(--err); font-weight: 700; }
        .badge-warn { color: var(--warn); font-weight: 700; }
        /* Text for screen readers only: present in the page, but not drawn. */
        .sr-only {
            position: absolute; width: 1px; height: 1px; margin: -1px; padding: 0;
            overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0;
        }
        table.log { width: 100%; border-collapse: collapse; font-size: 0.85rem; margin-top: 0.5rem; }
        table.log th, table.log td { text-align: left; padding: 0.35rem 0.5rem; border-bottom: 1px solid var(--border); }
        code { background: var(--bg); padding: 0.1rem 0.35rem; border-radius: 5px; font-size: 0.85em; }
        .warn-box { border: 1px solid var(--err); border-radius: 8px; padding: 1rem; margin-top: 1rem; }
        /* The device asks for more contrast (#354). Nothing on this page moves. */
        @media (prefers-contrast: more) {
            :root {
                --bg: #ffffff; --card: #ffffff; --text: #000000; --muted: #000000; /* Page, card and words. */
                --border: #000000; --brand: #0a3d7a; --brand-text: #ffffff; --ok: #0f4d29; --err: #8a0010; --warn: #5c3b00; /* Edges, buttons and message colours. */
            }
            a:focus-visible, button:focus-visible, input:focus-visible { outline: 4px solid var(--brand); outline-offset: 2px; } /* A thick focus ring. */
        }
        @media (prefers-contrast: more) and (prefers-color-scheme: dark) {
            :root {
                --bg: #000000; --card: #000000; --text: #ffffff; --muted: #ffffff; /* Page, card and words. */
                --border: #ffffff; --brand: #9ecbff; --brand-text: #000000; --ok: #8ee6b4; --err: #ffb3ba; --warn: #ffd54f; /* Edges, buttons and message colours. */
            }
        }
        /* A Windows high-contrast theme: buttons keep an edge, and the current step a thick one. */
        @media (forced-colors: active) {
            button { border: 2px solid ButtonText; } /* Buttons keep an edge. */
            .steps li.active { border: 3px solid Highlight; } /* The current step keeps a thick edge. */
        }
    </style>
</head>
<body>
<div class="wrap">
    <div class="card">
        <h1>🧰 Go2My.Link Installer</h1>
        <p class="lead">Sets up the database and credentials shared by all three components — Go2My.Link, G2My.Link and Lnks.page.</p>

        <?php if (!$alreadyInstalled || $step === 5) { ?>
        <ul class="steps">
            <?php
            $stepLabels = ['Requirements', 'Database', 'Import', 'Admin', 'Finish'];
            foreach ($stepLabels as $index => $stepLabel)
            {
                $class = '';
                if ($index === $step)
                {
                    $class = 'active';
                }
                elseif ($index < $step)
                {
                    $class = 'done';
                }
                echo '<li class="' . $class . '">' . ($index + 1) . '. ' . g2ml_install_e($stepLabel) . '</li>';
            }
            ?>
        </ul>
        <?php } ?>

        <?php foreach ($errors as $error) { ?>
        <div class="alert alert-err" role="alert">⚠️ <?php echo g2ml_install_e($error); ?></div>
        <?php } ?>

        <?php foreach ($notices as $notice) { ?>
        <div class="alert alert-ok" role="status">✅ <?php echo g2ml_install_e($notice); ?></div>
        <?php } ?>

        <?php
        // ====================================================================
        // Finished by another request while this one waited (for example a
        // double click on the last button). Normal requests never get here:
        // once the lock file exists they are turned away with a 404 above.
        // ====================================================================
        if ($alreadyInstalled && $step !== 5)
        {
        ?>
        <h2>✅ Installation is already complete</h2>
        <div class="warn-box">
            <strong>🔒 Security:</strong> delete the entire <code>install/</code> folder from the server now.
        </div>
        <?php
        }
        // ====================================================================
        // Step 0 — requirements
        // ====================================================================
        elseif ($step === 0)
        {
            $checks   = g2ml_install_requirements(
                $g2mlAuthDir,
                $g2mlSqlDir,
                $g2mlComponents,
                !empty($_SESSION['g2ml_install_token_ok'])
            );
            $allReady = true;

            foreach ($checks as $check)
            {
                if (!$check['ok'])
                {
                    $allReady = false;
                }
            }
        ?>
        <h2>1. Requirements</h2>
        <ul class="checks">
            <?php foreach ($checks as $check) { ?>
            <li>
                <?php if (!empty($check['warn'])) { ?>
                    <span class="badge-warn" aria-hidden="true">⚠</span><span class="sr-only">Warning:</span>
                <?php } elseif ($check['ok']) { ?>
                    <span class="badge-ok">✔</span>
                <?php } else { ?>
                    <span class="badge-no">✘</span>
                <?php } ?>
                <?php echo g2ml_install_e($check['label']); ?>
            </li>
            <?php } ?>
        </ul>
        <?php if ($allReady) { ?>
        <p class="hint">🔑 To prove you control this server, open the file
            <code>web/_auth_keys/.install_token</code> on the server and paste its contents below.</p>
        <form method="POST" action="?">
            <input type="hidden" name="_csrf" value="<?php echo g2ml_install_e($csrf); ?>">
            <input type="hidden" name="action" value="verify_token">
            <label for="install_token">Installer token</label>
            <input type="text" id="install_token" name="install_token" value="" autocomplete="off" spellcheck="false">
            <button type="submit">Verify &amp; continue →</button>
        </form>
        <?php } else { ?>
        <div class="warn-box">Some requirements are not met. Resolve the items marked ✘, then reload this page.</div>
        <?php } ?>
        <?php
        }
        // ====================================================================
        // Step 1 — database credentials
        // ====================================================================
        elseif ($step === 1)
        {
        ?>
        <h2>2. Database connection</h2>
        <p class="lead">Enter the details of an existing, empty MySQL database (create it first in your hosting panel).</p>
        <form method="POST" action="?">
            <input type="hidden" name="_csrf" value="<?php echo g2ml_install_e($csrf); ?>">
            <input type="hidden" name="step" value="1">
            <input type="hidden" name="action" value="test_db">
            <div class="row">
                <div>
                    <label for="db_host">Host</label>
                    <input type="text" id="db_host" name="db_host" value="<?php echo g2ml_install_e((string) $dbDefaults['host']); ?>" autocomplete="off">
                    <p class="hint">On Dreamhost, typically <code>mysql.yourdomain.com</code>.</p>
                </div>
                <div>
                    <label for="db_port">Port</label>
                    <input type="number" id="db_port" name="db_port" value="<?php echo g2ml_install_e((string) $dbDefaults['port']); ?>">
                </div>
            </div>
            <div class="row">
                <div>
                    <label for="db_name">Database name</label>
                    <input type="text" id="db_name" name="db_name" value="<?php echo g2ml_install_e((string) $dbDefaults['name']); ?>" autocomplete="off">
                </div>
                <div>
                    <label for="db_charset">Charset</label>
                    <input type="text" id="db_charset" name="db_charset" value="<?php echo g2ml_install_e((string) $dbDefaults['charset']); ?>">
                </div>
            </div>
            <label for="db_user">Username</label>
            <input type="text" id="db_user" name="db_user" value="<?php echo g2ml_install_e((string) $dbDefaults['user']); ?>" autocomplete="off">
            <label for="db_pass">Password</label>
            <input type="password" id="db_pass" name="db_pass" value="" autocomplete="new-password">
            <p class="hint">The password is never shown back to you and is only stored in your server-side session until setup finishes.</p>
            <button type="submit">Test connection &amp; continue →</button>
        </form>
        <?php
        }
        // ====================================================================
        // Step 2 — import
        // ====================================================================
        elseif ($step === 2)
        {
            $importLog = $_SESSION['g2ml_install_import_log'] ?? [];
        ?>
        <h2>3. Import database</h2>
        <p class="lead">This imports all schema tables, stored procedures and seed data into
            <code><?php echo g2ml_install_e((string) ($_SESSION['g2ml_install_db']['name'] ?? '')); ?></code>.
            Existing tables are preserved (<code>CREATE TABLE IF NOT EXISTS</code>).</p>

        <?php if (count($importLog) > 0) { ?>
        <table class="log">
            <thead><tr><th>Group</th><th>File</th><th>Statements</th><th>Result</th></tr></thead>
            <tbody>
            <?php foreach ($importLog as $entry) { ?>
                <tr>
                    <td><?php echo g2ml_install_e((string) $entry['group']); ?></td>
                    <td><code><?php echo g2ml_install_e((string) $entry['file']); ?></code></td>
                    <td><?php echo (int) $entry['count']; ?></td>
                    <td>
                        <?php if ($entry['ok']) { ?>
                            <span class="badge-ok">✔ OK</span>
                        <?php } else { ?>
                            <span class="badge-no">✘ <?php echo g2ml_install_e((string) ($entry['error'] ?? '')); ?></span>
                        <?php } ?>
                    </td>
                </tr>
            <?php } ?>
            </tbody>
        </table>
        <?php } ?>

        <form method="POST" action="?">
            <input type="hidden" name="_csrf" value="<?php echo g2ml_install_e($csrf); ?>">
            <input type="hidden" name="step" value="2">
            <input type="hidden" name="action" value="import">
            <button type="submit">Run import →</button>
        </form>
        <?php
        }
        // ====================================================================
        // Step 3 — GlobalAdmin
        // ====================================================================
        elseif ($step === 3)
        {
        ?>
        <h2>4. Create the GlobalAdmin</h2>
        <p class="lead">This is the system-wide super-administrator account.</p>
        <p class="hint">If you already created it in an earlier, unfinished attempt, enter the same details to carry on.</p>
        <form method="POST" action="?">
            <input type="hidden" name="_csrf" value="<?php echo g2ml_install_e($csrf); ?>">
            <input type="hidden" name="step" value="3">
            <input type="hidden" name="action" value="create_admin">
            <div class="row">
                <div>
                    <label for="admin_first_name">First name</label>
                    <input type="text" id="admin_first_name" name="admin_first_name" value="">
                </div>
                <div>
                    <label for="admin_last_name">Last name</label>
                    <input type="text" id="admin_last_name" name="admin_last_name" value="">
                </div>
            </div>
            <label for="admin_username">Username</label>
            <input type="text" id="admin_username" name="admin_username" value="" autocomplete="off">
            <p class="hint">3–50 characters: letters, numbers, dot, underscore or hyphen.</p>
            <label for="admin_email">Email</label>
            <input type="email" id="admin_email" name="admin_email" value="" autocomplete="off">
            <label for="admin_password">Password</label>
            <input type="password" id="admin_password" name="admin_password" value="" autocomplete="new-password">
            <p class="hint">At least 12 characters.</p>
            <label for="admin_password_confirm">Confirm password</label>
            <input type="password" id="admin_password_confirm" name="admin_password_confirm" value="" autocomplete="new-password">
            <button type="submit">Create administrator →</button>
        </form>
        <?php
        }
        // ====================================================================
        // Step 4 — finalise
        // ====================================================================
        elseif ($step === 4)
        {
        ?>
        <h2>5. Finish</h2>
        <p class="lead">The final step generates fresh encryption keys, writes the shared credentials file
            (<code>web/_auth_keys/auth_creds.php</code>), ensures each component includes it, and locks the installer.</p>
        <form method="POST" action="?">
            <input type="hidden" name="_csrf" value="<?php echo g2ml_install_e($csrf); ?>">
            <input type="hidden" name="step" value="4">
            <input type="hidden" name="action" value="finalise">
            <button type="submit">Write configuration &amp; finish →</button>
        </form>
        <?php
        }
        // ====================================================================
        // Step 5 — done
        // ====================================================================
        elseif ($step === 5)
        {
            // $step can only become 5 through the "finalise" action above, which
            // sets this session key just before, in the same request. A GET
            // request clamps $step to 0-4, so there is no other way here.
            $componentResults = $_SESSION['g2ml_install_components'];
        ?>
        <h2>🎉 Installation complete</h2>
        <p>The database is set up, the GlobalAdmin account is created, and the shared credentials file has been written.</p>
        <ul class="checks">
            <?php foreach ($componentResults as $componentName => $state) { ?>
            <li>
                <?php if ($state === 'present' || $state === 'created') { ?>
                    <span class="badge-ok">✔</span> <?php echo g2ml_install_e($componentName); ?> credentials include
                    (<?php echo g2ml_install_e($state); ?>)
                <?php } else { ?>
                    <span class="badge-no">✘</span> <?php echo g2ml_install_e($componentName); ?> include
                    (<?php echo g2ml_install_e($state); ?>) — create it manually
                <?php } ?>
            </li>
            <?php } ?>
        </ul>
        <div class="warn-box">
            <strong>🔒 Do this now:</strong>
            <ol>
                <li><strong>Delete the entire <code>install/</code> directory</strong> from the web root.</li>
                <li>Confirm <code>web/_auth_keys/auth_creds.php</code> is outside the web root and not world-readable.</li>
                <li>Sign in to the admin dashboard with your new GlobalAdmin account.</li>
            </ol>
        </div>
        <?php
        }
        ?>
    </div>
</div>
</body>
</html>
