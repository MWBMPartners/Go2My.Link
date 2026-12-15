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
 * Go2My.Link — What a first installation checks and writes (piece W7b of the
 * install and upgrade plan, issue #383; fixes #324 and #381)
 * ============================================================================
 *
 * The work behind the wizard's install screens (install_screens.php). Nothing
 * here prints, reads $_POST or uses a session; every answer is an array or a
 * plain value, so each part can be tested on its own. It:
 *
 *   - checks what the server has (PHP version and extensions, folders, files);
 *   - checks the database (version, the user's rights, the text rule, what is
 *     already in it);
 *   - writes the shared credentials file. A file that already names the same
 *     database is never rewritten; changing it keeps both encryption keys and
 *     every line added by hand (#324);
 *   - makes the first global administrator;
 *   - writes each component's small include file and the lock file.
 *
 * The database itself is built by the plan engine (plan_engine.php).
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #383 (W7b)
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

require_once __DIR__ . DIRECTORY_SEPARATOR . 'plan_engine.php'; // Reading the database's state.
require_once __DIR__ . DIRECTORY_SEPARATOR . 'wizard_access.php'; // The accounts in a database.
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'php_support.php'; // Advice about the PHP version.
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'log_redaction.php'; // g2ml_serverLog().
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'leaked_password.php'; // The leaked password check (#351, D-120).

// The three components that each need their own small credentials include.
if (!defined('G2ML_INSTALL_COMPONENTS')) // Once only.
{
    define('G2ML_INSTALL_COMPONENTS', array('Go2My.Link', 'G2My.Link', 'Lnks.page')); // Folder names.
}

// The shortest password the first administrator may have.
if (!defined('G2ML_INSTALL_PASSWORD_MIN')) // Once only.
{
    define('G2ML_INSTALL_PASSWORD_MIN', 12); // Characters.
}

// ============================================================================
// THE SERVER
// ============================================================================

/**
 * One line of the requirements list.
 *
 * @param  string $label    What is checked (plain text).
 * @param  bool   $ok       Whether it passed.
 * @param  bool   $required False for advice that never stops the installation.
 * @return array{label: string, ok: bool, required: bool}
 */
function g2ml_installCheck(string $label, bool $ok, bool $required = true): array
{
    return array('label' => $label, 'ok' => $ok, 'required' => $required); // One line.
}

/**
 * Whether a folder exists and can be written, or can be made inside one that can.
 *
 * @param  string $folder The folder.
 * @return bool
 */
function g2ml_installCanWrite(string $folder): bool
{
    if (is_dir($folder)) // It is there.
    {
        return is_writable($folder); // Writable or not.
    }

    if (file_exists($folder)) // Something else is in the way.
    {
        return false; // Cannot be made.
    }

    return (is_dir(dirname($folder)) && is_writable(dirname($folder))); // Can be made.
}

/**
 * What the server has and lacks. PHP features, then files and folders.
 *
 * @param  string $copyRoot The copy's top folder (web/ in the repository).
 * @return array<int, array{label: string, ok: bool, required: bool}>
 */
function g2ml_installRequirements(string $copyRoot): array
{
    $checks   = array(); // The list.
    $checks[] = g2ml_installCheck('PHP 8.4 or newer (found ' . PHP_VERSION . ')', version_compare(PHP_VERSION, '8.4.0', '>=')); // The minimum.

    foreach (array('mysqli', 'openssl', 'mbstring', 'dom', 'json', 'zlib') as $extension) // Each extension the code uses (#381).
    {
        $checks[] = g2ml_installCheck('The PHP extension "' . $extension . '"', extension_loaded($extension)); // Present or not.
    }

    $checks[] = g2ml_installCheck('Argon2id password hashing', defined('PASSWORD_ARGON2ID')); // Needed for passwords.
    $webCalls = (extension_loaded('curl') || filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN) === true); // Either way works.
    $checks[] = g2ml_installCheck('Web requests from PHP (the "curl" extension or "allow_url_fopen")', $webCalls); // For the anti-robot check.
    $checks[] = g2ml_installCheck('The PHP extension "sodium" (only needed later, for the update button)', extension_loaded('sodium'), false); // Advice.
    $checks[] = g2ml_installCheck('The PHP extension "zip" (only needed later, for the update button)', extension_loaded('zip'), false); // Advice.

    $support = g2ml_phpSupportStatus(PHP_VERSION_ID, PHP_EXTRA_VERSION); // Is this PHP version one we have tested?
    $warning = g2ml_phpSupportMessage($support, PHP_VERSION); // The sentence, when there is one.

    if ($warning !== '') // Something to say.
    {
        $checks[] = g2ml_installCheck($warning, $support === 'supported', false); // Advice; "OK" for a tested version.
    }

    $steps    = g2ml_stepsLoad($copyRoot . '/_sql/steps.json', $copyRoot . '/_sql'); // Is all of the database code uploaded?
    $checks[] = g2ml_installCheck('The database files (web/_sql) are all there', count($steps['errors']) === 0); // Every listed file.
    $checks[] = g2ml_installCheck('The private folder web/_auth_keys can be written', g2ml_installCanWrite($copyRoot . '/_auth_keys')); // For the credentials.

    foreach (G2ML_INSTALL_COMPONENTS as $component) // Each component.
    {
        $include = $copyRoot . '/' . $component . '/.auth/auth_creds.php'; // Its include file.
        $ready   = file_exists($include); // Already there.

        if ($ready === false && is_dir($copyRoot . '/' . $component)) // The component is uploaded.
        {
            $ready = g2ml_installCanWrite($copyRoot . '/' . $component . '/.auth'); // Can the folder be made or written?
        }

        $checks[] = g2ml_installCheck('The credentials include for ' . $component . ' can be written', $ready); // Said.
    }

    $limit    = (string) ini_get('max_execution_time'); // Seconds per request.
    $memory   = (string) ini_get('memory_limit'); // Memory per request.
    $checks[] = g2ml_installCheck('PHP limits: ' . $limit . ' seconds and ' . $memory . ' of memory per request', true, false); // Shown only.

    if (function_exists('disk_free_space')) // The host lets PHP ask.
    {
        $free = @disk_free_space($copyRoot); // Bytes.

        if (is_float($free)) // Answered.
        {
            $checks[] = g2ml_installCheck('At least 100 MB of free disk space', $free >= 100 * 1024 * 1024, false); // Advice.
        }
    }

    return $checks; // The list.
}

/**
 * Whether every required line passed.
 *
 * @param  array<int, array{label: string, ok: bool, required: bool}> $checks From g2ml_installRequirements().
 * @return bool
 */
function g2ml_installRequirementsMet(array $checks): bool
{
    foreach ($checks as $check) // Each line.
    {
        if ($check['required'] === true && $check['ok'] !== true) // A required one failed.
        {
            return false; // Not ready.
        }
    }

    return true; // Ready.
}

// ============================================================================
// THE DATABASE
// ============================================================================

/**
 * Connect with details a person typed, and say plainly why not when it fails.
 * The message never holds the password, the user name or the server's words.
 *
 * @param  array<string, mixed> $creds Keys host, user, password, name, port.
 * @return array{db: mysqli|null, error: string}
 */
function g2ml_installConnect(#[\SensitiveParameter] array $creds): array
{
    $driver    = new mysqli_driver(); // The request-wide settings.
    $savedMode = $driver->report_mode; // As they were.
    mysqli_report(MYSQLI_REPORT_OFF); // Answers, not exceptions.

    $link   = mysqli_init(); // A connection object.
    $number = 0; // The error number.
    $db     = null; // The answer.

    if ($link instanceof mysqli) // Made.
    {
        $link->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5); // Do not hang the page.

        // https://www.php.net/manual/en/mysqli.real-connect.php
        if (@$link->real_connect((string) $creds['host'], (string) $creds['user'], (string) $creds['password'], (string) $creds['name'], (int) $creds['port']) === true) // Connected.
        {
            if ($link->set_charset('utf8mb4') === true && $link->query("SET time_zone = '+00:00'") === true) // Set up.
            {
                $db = $link; // Ready.
            }
            else
            {
                $link->close(); // Not used.
            }
        }
        else
        {
            $number = (int) mysqli_connect_errno(); // Why not.
        }
    }

    mysqli_report($savedMode); // Put back.

    if ($db instanceof mysqli) // Ready.
    {
        return array('db' => $db, 'error' => ''); // No error.
    }

    $sentences = array( // Error number => plain words.
        1045 => 'The database server refused that user name and password.',
        1044 => 'That database user is not allowed to use that database.',
        1049 => 'There is no database of that name. Make it in your hosting panel first.',
        2002 => 'The database server could not be reached. Check the server name and the port.',
        2003 => 'The database server could not be reached. Check the server name and the port.',
        2005 => 'No server of that name was found. Check the server name.',
    ); // The usual ones.

    if (isset($sentences[$number])) // A known one.
    {
        return array('db' => null, 'error' => $sentences[$number]); // Said plainly.
    }

    return array('db' => null, 'error' => 'The connection failed (database error ' . $number . '). Check the details and try again.'); // The number only.
}

/**
 * One value from a fixed statement, or null.
 *
 * @param  mysqli $db  A connection.
 * @param  string $sql A fixed statement.
 * @return string|null
 */
function g2ml_installValue(mysqli $db, string $sql): ?string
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
    $result->free(); // Done.

    if (!is_array($row) || !isset($row[0])) // No answer.
    {
        return null; // Not known.
    }

    return (string) $row[0]; // The value.
}

/**
 * PURE. Whether a database server's version is one the site can use.
 *
 * @param  string $version From SELECT VERSION().
 * @return bool  True for MariaDB 10.4 or newer, or MySQL 8.0 or newer.
 */
function g2ml_installVersionOk(string $version): bool
{
    $found = array(); // The match.

    if (preg_match('/^(\d+\.\d+\.\d+)/', $version, $found) !== 1) // No number to read.
    {
        return false; // Refused.
    }

    if (stripos($version, 'mariadb') !== false) // MariaDB.
    {
        return version_compare($found[1], '10.4.0', '>='); // Its minimum.
    }

    return version_compare($found[1], '8.0.0', '>='); // MySQL's minimum.
}

/**
 * The rights the database user must have on the site's database.
 *
 * @return array<int, string>
 */
function g2ml_installNeededRights(): array
{
    return array('SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'DROP', 'INDEX', 'REFERENCES', 'CREATE VIEW', 'CREATE ROUTINE', 'ALTER ROUTINE', 'EXECUTE'); // What the SQL files and the site use.
}

/**
 * PURE. Which needed rights a user lacks on a database, from SHOW GRANTS.
 * Rights given to everything (*.*) and to a matching database count; rights on
 * single tables or columns do not (they are not enough to build the site).
 *
 * @param  array<int, string> $grants   The lines SHOW GRANTS gave.
 * @param  string             $database The database's name.
 * @return array<int, string>           The rights not found.
 */
function g2ml_installMissingRights(array $grants, string $database): array
{
    $have = array(); // Rights found.

    foreach ($grants as $line) // Each grant.
    {
        $found = array(); // The match.

        if (preg_match('/^GRANT (.+?) ON (?:\*|`((?:[^`]|``)*)`)\.\* TO /i', $line, $found) !== 1) // Not a whole-database or whole-server grant.
        {
            continue; // Skipped.
        }

        if (isset($found[2]) && $found[2] !== '') // Named databases (with % and _ as wildcards).
        {
            $pattern = str_replace('``', '`', $found[2]); // The written name.
            $regex   = ''; // The same as a regular expression.
            $length  = strlen($pattern); // Its length.

            for ($i = 0; $i < $length; $i = $i + 1) // Each character.
            {
                $character = $pattern[$i]; // It.

                if ($character === '\\' && $i + 1 < $length) // An escaped character is itself.
                {
                    $i     = $i + 1; // The next one.
                    $regex = $regex . preg_quote($pattern[$i], '/'); // As written.
                }
                elseif ($character === '%') // Any run of characters.
                {
                    $regex = $regex . '.*'; // So.
                }
                elseif ($character === '_') // Any one character.
                {
                    $regex = $regex . '.'; // So.
                }
                else
                {
                    $regex = $regex . preg_quote($character, '/'); // Itself.
                }
            }

            if (preg_match('/^' . $regex . '$/', $database) !== 1) // Another database.
            {
                continue; // Skipped.
            }
        }

        foreach (explode(',', strtoupper($found[1])) as $right) // Each right.
        {
            $have[trim($right)] = true; // Found.
        }
    }

    if (isset($have['ALL PRIVILEGES']) || isset($have['ALL'])) // Everything.
    {
        return array(); // Nothing missing.
    }

    $missing = array(); // The answer.

    foreach (g2ml_installNeededRights() as $right) // Each needed one.
    {
        if (!isset($have[$right])) // Not found.
        {
            $missing[] = $right; // Missing.
        }
    }

    return $missing; // The list.
}

/**
 * Make sure the database's own text rule is utf8mb4_unicode_ci, correcting it
 * where the user may (#196). Procedures take their rule from the database.
 *
 * @param  mysqli $db A connection with the database selected.
 * @return bool       True when the rule is right.
 */
function g2ml_installCollationFix(mysqli $db): bool
{
    $sql = 'SELECT `DEFAULT_COLLATION_NAME` FROM `information_schema`.`SCHEMATA` WHERE `SCHEMA_NAME` = DATABASE()'; // The rule now.

    if (g2ml_installValue($db, $sql) === 'utf8mb4_unicode_ci') // Already right.
    {
        return true; // Nothing to do.
    }

    // A fixed statement with no name in it: the connection is already on the database. MySQL cannot prepare ALTER DATABASE.
    try
    {
        $db->query('ALTER DATABASE CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'); // Correct it.
    }
    catch (\Throwable $problem)
    {
        g2ml_serverLog('[Go2My.Link] setup wizard: the database\'s text rule could not be changed'); // The re-read below says what happened.
    }

    return (g2ml_installValue($db, $sql) === 'utf8mb4_unicode_ci'); // Read again.
}

/**
 * Why a database cannot be installed into, or '' when it can.
 *
 * @param  mysqli $db       A connection (utf8mb4) with the database selected.
 * @param  string $copyRoot The copy's top folder.
 * @param  bool   $correct  True to also correct the database's text rule (a
 *                          write), false to look only.
 * @return string           A plain sentence, or ''.
 */
function g2ml_installDatabaseProblem(mysqli $db, string $copyRoot, bool $correct): string
{
    $state = g2ml_planDetectState($db, $copyRoot); // What is in it.

    if ($state['ok'] !== true) // Could not be read.
    {
        return 'The database could not be checked. ' . $state['message']; // Said.
    }

    if ($state['state'] === 'other-tables') // Somebody else's tables.
    {
        return 'This database holds tables that are not this site\'s. Nothing will be installed into it. Choose an empty database.'; // Said.
    }

    $facts = g2ml_wizardDatabaseFacts($db); // The accounts in it.

    if ($facts['accounts'] === null || $facts['admins_any'] === null || $facts['other_rows'] === null) // Could not be read.
    {
        return 'The accounts in this database could not be checked, so nothing will be installed into it.'; // Fail closed.
    }

    if ($facts['admins_any'] > 0 || $facts['other_rows'] > 0) // A working site.
    {
        return 'This database already holds a working site with accounts in it, so it will not be installed into. To reconnect an existing site, put its own auth_creds.php back in web/_auth_keys.'; // Said.
    }

    // A finished installation always leaves migration rows (its baseline). Empty record tables with the
    // site's tables mean a hand import or a half-done old installer: nothing says it is complete.
    $unrecorded = ($state['state'] === 'tracked' && $state['installing'] === false && $state['upgradeRows'] === 0);

    if ($state['state'] === 'adoptable' || $unrecorded) // The site's tables, but no record of how they got there.
    {
        return 'This database holds some of the site\'s tables but no record of an installation, so the wizard cannot tell what is finished. Empty the database (in phpMyAdmin, drop all its tables), or choose another empty one, then reload this page.'; // Said.
    }

    $version = g2ml_installValue($db, 'SELECT VERSION()'); // The server.

    if ($version === null || g2ml_installVersionOk($version) !== true) // Too old, or not known.
    {
        return 'The database server is too old. The site needs MariaDB 10.4 or newer, or MySQL 8.0 or newer.'; // Said.
    }

    $grants = array(); // The user's rights.

    try
    {
        $result = $db->query('SHOW GRANTS'); // Ask.

        while ($result instanceof mysqli_result) // Read every line.
        {
            $row = $result->fetch_row(); // The next one.

            if (!is_array($row)) // No more.
            {
                break; // Stop.
            }

            $grants[] = (string) $row[0]; // Kept.
        }
    }
    catch (\Throwable $problem)
    {
        $grants = array(); // Could not be read.
    }

    $missing = g2ml_installMissingRights($grants, $state['database']); // What is lacking.

    if (count($missing) > 0) // Not enough rights.
    {
        return 'The database user does not have all the rights it needs on this database. Missing: ' . implode(', ', $missing) . '. Give the user all rights on this database in your hosting panel, then try again.'; // Said.
    }

    if ($correct === true && g2ml_installCollationFix($db) !== true) // The text rule is wrong and cannot be changed.
    {
        return 'The database\'s text rule (collation) is not utf8mb4_unicode_ci and the wizard could not change it. Run this in phpMyAdmin, then try again: ALTER DATABASE `' . str_replace('`', '``', $state['database']) . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;'; // Said, with the fix.
    }

    return ''; // Fit to install into.
}

// ============================================================================
// THE CREDENTIALS FILE (#324)
// ============================================================================

/**
 * Whether the loaded credentials file holds usable encryption keys.
 *
 * @return bool
 */
function g2ml_installKeysUsable(): bool
{
    foreach (array('ENCRYPTION_SALT', 'ENCRYPTION_KEY_SECONDARY') as $name) // Both keys.
    {
        if (!defined($name)) // Missing.
        {
            return false; // Not usable.
        }

        $value = (string) constant($name); // The key.

        if (strlen($value) < 32 || str_starts_with($value, 'CHANGE_ME')) // Too short, or the example's placeholder.
        {
            return false; // Not usable.
        }
    }

    return true; // Usable.
}

/**
 * PURE. A value written as a single-quoted PHP text.
 *
 * @param  string $value The value.
 * @return string
 */
function g2ml_installPhpText(string $value): string
{
    return "'" . str_replace(array('\\', "'"), array('\\\\', "\\'"), $value) . "'"; // Escaped and quoted.
}

/**
 * PURE. The lines that define one constant, only when it is not defined yet.
 *
 * @param  string $name    The constant's name.
 * @param  string $literal Its value, already written as PHP.
 * @return string
 */
function g2ml_installDefineBlock(string $name, string $literal): string
{
    return "\nif (!defined('" . $name . "'))\n{\n    define('" . $name . "', " . $literal . ");\n}\n"; // One block.
}

/**
 * PURE. A new credentials file.
 *
 * @param  array<string, mixed> $creds     Keys host, user, password, name, port.
 * @param  string               $salt      The main encryption key.
 * @param  string               $secondary The second key.
 * @param  int                  $now       The time (Unix seconds).
 * @return string
 */
function g2ml_installCredsRender(#[\SensitiveParameter] array $creds, #[\SensitiveParameter] string $salt, #[\SensitiveParameter] string $secondary, int $now): string
{
    $top = <<<'PHP'
<?php
/**
 * Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 */

/**
 * Go2My.Link — server-wide database details and encryption keys, shared by all
 * components. Each component's own .auth/auth_creds.php includes this file.
 *
 * Keep it outside every web folder and out of version control. Never change
 * ENCRYPTION_SALT once the site is in use, or encrypted data is lost. The
 * setup wizard keeps both keys and any line you add here.
 *
 * Optional: define TRUSTED_PROXIES (a comma-separated list) only when the site
 * sits behind a proxy you control. The anti-robot (CAPTCHA) keys are not set
 * here: a global administrator types them on the dashboard page /staff/captcha.
 */

// Refuse to be opened directly: compare the real resolved paths (#198).
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__))
{
    header('Location: https://go2my.link');
    exit;
}

PHP;

    $body = $top . '// Written by the setup wizard on ' . gmdate('Y-m-d H:i:s', $now) . " UTC.\n"; // When.

    $values = array( // Name => PHP value.
        'DB_HOST'                  => g2ml_installPhpText((string) $creds['host']),
        'DB_USER'                  => g2ml_installPhpText((string) $creds['user']),
        'DB_PASS'                  => g2ml_installPhpText((string) $creds['password']),
        'DB_NAME'                  => g2ml_installPhpText((string) $creds['name']),
        'DB_CHARSET'               => g2ml_installPhpText('utf8mb4'),
        'DB_PORT'                  => (string) (int) $creds['port'],
        'ENCRYPTION_SALT'          => g2ml_installPhpText($salt),
        'ENCRYPTION_KEY_SECONDARY' => g2ml_installPhpText($secondary),
        'MS365_CLIENT_ID'          => "''",
        'MS365_CLIENT_SECRET'      => "''",
        'GOOGLE_CLIENT_ID'         => "''",
        'GOOGLE_CLIENT_SECRET'     => "''",
    ); // Every constant.

    foreach ($values as $name => $literal) // Each one.
    {
        $body = $body . g2ml_installDefineBlock($name, $literal); // Added.
    }

    return $body; // The whole file.
}

/**
 * PURE. Change the database details inside a credentials file somebody already
 * has, keeping every other line: the encryption keys, TRUSTED_PROXIES and
 * anything else added by hand. A key that is missing or still the example's
 * placeholder is filled in. Anything this cannot change safely refuses.
 *
 * @param  string               $text      The file as it is.
 * @param  array<string, mixed> $creds     The new details.
 * @param  string               $salt      A new main key, used only if there is none.
 * @param  string               $secondary A new second key, used only if there is none.
 * @return array{ok: bool, text: string}
 */
function g2ml_installCredsUpdate(string $text, #[\SensitiveParameter] array $creds, #[\SensitiveParameter] string $salt, #[\SensitiveParameter] string $secondary): array
{
    $refused = array('ok' => false, 'text' => ''); // Cannot be changed safely.
    $values  = array( // Name => the PHP value wanted.
        'DB_HOST'    => g2ml_installPhpText((string) $creds['host']),
        'DB_USER'    => g2ml_installPhpText((string) $creds['user']),
        'DB_PASS'    => g2ml_installPhpText((string) $creds['password']),
        'DB_NAME'    => g2ml_installPhpText((string) $creds['name']),
        'DB_CHARSET' => g2ml_installPhpText('utf8mb4'),
        'DB_PORT'    => (string) (int) $creds['port'],
    ); // The database details.
    $keys   = array('ENCRYPTION_SALT' => $salt, 'ENCRYPTION_KEY_SECONDARY' => $secondary); // Keys, used only when missing.
    $append = ''; // Blocks to add at the end.

    foreach (array_merge(array_keys($values), array_keys($keys)) as $name) // Each constant.
    {
        // A define() at the start of a line (so not inside a comment) with one plain quoted text or number.
        $plain = '/^([ \t]*define\(\s*[\'"]' . $name . '[\'"]\s*,\s*)(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\$]|\\\\.)*"|\d+)(\s*\)\s*;)/m'; // The pattern.
        $any   = '/^[ \t]*define\(\s*[\'"]' . $name . '[\'"]/m'; // Any define() of it.
        $found = array(); // The match.
        $count = preg_match_all($plain, $text, $found); // Plain ones.

        if ($count !== preg_match_all($any, $text) || $count > 1) // Worked out by code, or defined twice.
        {
            return $refused; // A person must edit it.
        }

        $literal = ''; // What to write.

        if (isset($values[$name])) // A database detail.
        {
            $literal = $values[$name]; // Always the new one.
        }
        else // A key.
        {
            if ($count === 1) // There is one.
            {
                $current = substr($found[2][0], 1, -1); // Without its quotes.

                if (strlen($current) >= 32 && !str_starts_with($current, 'CHANGE_ME')) // A real key.
                {
                    continue; // Kept exactly.
                }
            }

            $literal = g2ml_installPhpText($keys[$name]); // Filled in.
        }

        if ($count === 1) // Change it where it is.
        {
            $text = (string) preg_replace_callback($plain, function (array $match) use ($literal): string // Only the value.
            {
                return $match[1] . $literal . $match[3]; // The same line with the new value.
            }, $text);
        }
        else
        {
            $append = $append . g2ml_installDefineBlock($name, $literal); // Added at the end.
        }
    }

    if ($append !== '') // Something to add.
    {
        if (str_ends_with(rtrim($text), '?>')) // Text after this would be printed, not run.
        {
            return $refused; // A person must edit it.
        }

        $text = rtrim($text) . "\n" . $append; // Added.
    }

    return array('ok' => true, 'text' => $text); // The new file.
}

/**
 * Write a private file whole: a temporary file first, then a rename.
 *
 * @param  string $path     The file.
 * @param  string $contents Its contents.
 * @return bool
 */
function g2ml_installWritePrivate(string $path, #[\SensitiveParameter] string $contents): bool
{
    $temporary = $path . '.tmp.' . bin2hex(random_bytes(4)) . '.php'; // Ends .php, so it is never served as text.
    $old       = umask(0077); // Private from the start.
    $written   = @file_put_contents($temporary, $contents, LOCK_EX); // All of it.
    umask($old); // Put back.

    if ($written !== strlen($contents)) // Short or failed.
    {
        @unlink($temporary); // Removed.
        return false; // Not written.
    }

    if (@rename($temporary, $path) !== true) // Could not be moved into place.
    {
        @unlink($temporary); // Removed.
        return false; // Not written.
    }

    @chmod($path, 0600); // Owner only.

    if (function_exists('opcache_invalidate')) // PHP may keep the old compiled copy.
    {
        @opcache_invalidate($path, true); // Forget it.
    }

    return true; // Written.
}

/**
 * Put typed database details into the shared credentials file, as #324 asks.
 *
 *   - No file: one is written with two new keys.
 *   - A file that names the same database (server, port and name) and has
 *     usable keys: left exactly as it is.
 *   - Otherwise: refused unless $replace; then only the database details (and
 *     any missing key) are changed, and the old file is kept beside it.
 *
 * @param  string               $credsFile web/_auth_keys/auth_creds.php, not yet loaded or loaded.
 * @param  array<string, mixed> $current   From g2ml_wizardCredentials() for the file as it is.
 * @param  array<string, mixed> $creds     The typed details.
 * @param  bool                 $replace   The person ticked "replace".
 * @param  int                  $now       The time.
 * @return array{ok: bool, changed: bool, copy: string, error: string}  copy: the kept old file's name, or ''.
 */
function g2ml_installCredsSave(string $credsFile, #[\SensitiveParameter] array $current, #[\SensitiveParameter] array $creds, bool $replace, int $now): array
{
    $salt      = bin2hex(random_bytes(32)); // A new main key, in case one is needed.
    $secondary = bin2hex(random_bytes(32)); // A new second key, likewise.

    if (!file_exists($credsFile) && !is_link($credsFile)) // A new site.
    {
        if (g2ml_installWritePrivate($credsFile, g2ml_installCredsRender($creds, $salt, $secondary, $now)) !== true) // Written.
        {
            return array('ok' => false, 'changed' => false, 'copy' => '', 'error' => 'The credentials file could not be written in web/_auth_keys. Check that PHP may write there, then try again.'); // Said.
        }

        return array('ok' => true, 'changed' => true, 'copy' => '', 'error' => ''); // Done.
    }

    $same = ($current['state'] === 'ready' && strtolower((string) $current['host']) === strtolower((string) $creds['host']) && (int) $current['port'] === (int) $creds['port'] && (string) $current['name'] === (string) $creds['name']); // The same database.

    if ($same === true && g2ml_installKeysUsable() === true) // Nothing to change.
    {
        return array('ok' => true, 'changed' => false, 'copy' => '', 'error' => ''); // Left untouched.
    }

    if ($replace !== true) // Not agreed to.
    {
        return array('ok' => false, 'changed' => false, 'copy' => '', 'error' => 'There is already a credentials file on the server (web/_auth_keys/auth_creds.php), and it does not match what you typed or has no encryption keys. Nothing was changed. Tick "Replace the details in the existing file" to change it; its keys and the lines you added are kept.'); // Said.
    }

    $text = @file_get_contents($credsFile); // As it is.

    if (!is_string($text)) // Could not be read.
    {
        return array('ok' => false, 'changed' => false, 'copy' => '', 'error' => 'The existing credentials file could not be read, so it was not changed.'); // Said.
    }

    $updated = g2ml_installCredsUpdate($text, $creds, $salt, $secondary); // Only the details.

    if ($updated['ok'] !== true) // Too unusual to change safely.
    {
        return array('ok' => false, 'changed' => false, 'copy' => '', 'error' => 'The existing credentials file is written in a way the wizard cannot change safely. Edit web/_auth_keys/auth_creds.php yourself.'); // Said.
    }

    $copy = dirname($credsFile) . DIRECTORY_SEPARATOR . 'auth_creds.before-' . gmdate('Ymd-His', $now) . '-' . bin2hex(random_bytes(3)) . '.php'; // Where the old one is kept.

    if (g2ml_installWritePrivate($copy, $text) !== true || g2ml_installWritePrivate($credsFile, $updated['text']) !== true) // The old one first, then the new.
    {
        return array('ok' => false, 'changed' => false, 'copy' => '', 'error' => 'The credentials file could not be written in web/_auth_keys. Check that PHP may write there, then try again.'); // Said.
    }

    return array('ok' => true, 'changed' => true, 'copy' => basename($copy), 'error' => ''); // Done, and where the old file is.
}

// ============================================================================
// THE FIRST ADMINISTRATOR
// ============================================================================

/**
 * PURE. What is wrong with the first administrator's details.
 *
 * @param  array<string, string> $admin Keys username, email, password, confirm, firstName, lastName.
 * @return array<int, string>           Plain sentences (empty when all is well).
 */
function g2ml_installAdminProblems(#[\SensitiveParameter] array $admin): array
{
    $problems = array(); // The list.

    if (preg_match('/^[A-Za-z0-9._-]{3,50}$/', $admin['username']) !== 1) // The user name.
    {
        $problems[] = 'The user name must be 3 to 50 characters: letters, numbers, full stops, underscores or hyphens.'; // Said.
    }

    if (filter_var($admin['email'], FILTER_VALIDATE_EMAIL) === false || strlen($admin['email']) > 255) // The address.
    {
        $problems[] = 'Enter a real e-mail address.'; // Said.
    }

    if (mb_strlen($admin['firstName']) > 100 || mb_strlen($admin['lastName']) > 100) // The names.
    {
        $problems[] = 'A first or last name can be at most 100 characters.'; // Said.
    }

    if (strlen($admin['password']) < G2ML_INSTALL_PASSWORD_MIN || strlen($admin['password']) > 4096) // The password.
    {
        $problems[] = 'The password must be at least ' . G2ML_INSTALL_PASSWORD_MIN . ' characters.'; // Said.
    }

    if ($admin['password'] !== $admin['confirm']) // Typed twice.
    {
        $problems[] = 'The two passwords are not the same.'; // Said.
    }

    return $problems; // The list.
}

/**
 * The sentence refusing the first administrator's password because it has been
 * leaked from another website, or '' to carry on (#351, D-120).
 *
 * The wizard does not load the application's settings, so the switch
 * security.password_leak_check is read here from the new database. No row, or a
 * row that cannot be read, means the check is on. If the service cannot be
 * asked, the password is accepted and leaked_password.php notes it in the
 * server's log.
 *
 * @param  mysqli $db        The new database, already built.
 * @param  string $password  The password typed for the first administrator.
 * @return string            '' to carry on, otherwise the message to show.
 */
function g2ml_installLeakedPasswordError(mysqli $db, #[\SensitiveParameter] string $password): string
{
    $value = null; // No stored choice known.

    try // A database fault here must not stop the installation.
    {
        $statement = $db->prepare("SELECT `settingValue` FROM `tblSettings` WHERE `settingID` = ? AND `settingScope` = 'System' LIMIT 1"); // The switch.

        if ($statement !== false) // The question could be prepared.
        {
            $settingID = G2ML_LEAKED_PASSWORD_SETTING; // Its key.
            $stored    = null; // Where the answer goes.
            $statement->bind_param('s', $settingID); // Put it in.
            $statement->execute(); // Ask.
            $statement->bind_result($stored); // Receive the answer.

            if ($statement->fetch() === true) // There is a row.
            {
                $value = $stored; // The stored choice.
            }

            $statement->close(); // Release it.
        }
    }
    catch (mysqli_sql_exception $exception) // mysqli reports faults this way.
    {
        $value = null; // Treated as no choice: the check stays on.
    }

    if (!g2ml_leakedPasswordSettingIsOn($value)) // Switched off in the database.
    {
        return ''; // Nothing is sent.
    }

    if (g2ml_leakedPasswordLookup($password) !== 'listed') // Not listed, or the check could not be made.
    {
        return ''; // Allowed.
    }

    // The wizard has no translations, so the sentence is written here.
    return 'This password is on a list of passwords leaked from other websites, so it cannot be used. Please choose a different password.';
}

/**
 * Make the first global administrator, with the 'global-admin' account type
 * (web/_sql/seeds/011_account_types.sql). Refuses when one already exists.
 *
 * @param  mysqli                $db    A connection to the built database.
 * @param  array<string, string> $admin Keys username, email, password, firstName, lastName.
 * @return array{ok: bool, error: string, userUID: int}
 */
function g2ml_installCreateAdmin(mysqli $db, #[\SensitiveParameter] array $admin): array
{
    $failed    = array('ok' => false, 'error' => 'The account could not be made. The server\'s error log may say why.', 'userUID' => 0); // The general refusal.
    $driver    = new mysqli_driver(); // The request-wide settings.
    $savedMode = $driver->report_mode; // As they were.
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT); // Any failure is an exception.

    $hash    = g2ml_hashPassword($admin['password']); // Argon2id.
    $display = trim($admin['firstName'] . ' ' . $admin['lastName']); // The shown name.

    if ($display === '') // No names given.
    {
        $display = $admin['username']; // The user name.
    }

    $locked = false; // Whether this call holds the one-at-a-time lock.

    try
    {
        // One request at a time, so two cannot both find nobody and both make an administrator.
        $locked = (g2ml_installValue($db, "SELECT GET_LOCK(CONCAT('g2ml-admin-', MD5(DATABASE())), 5)") === '1'); // Wait up to 5 seconds.

        if ($locked === false) // Another request holds it.
        {
            return $failed; // Try again.
        }

        $existing = g2ml_installValue($db, 'SELECT COUNT(*) FROM `tblUsers` AS `u` WHERE ' . g2ml_effectiveRoleSQL('u') . " = 'GlobalAdmin'"); // Anybody already?

        if ($existing !== '0') // One exists, or it could not be told.
        {
            $failed['error'] = 'A global administrator already exists, so no other was made. Sign in with that account.'; // Said.
            return $failed; // Refused.
        }

        $db->begin_transaction(); // Both rows or neither.

        $insert = $db->prepare("INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `emailVerified`, `emailVerifiedAt`, `passwordHash`, `passwordChangedAt`, `firstName`, `lastName`, `displayName`, `role`, `isActive`, `locale`, `timezone`) VALUES ('[default]', ?, ?, 1, NOW(), ?, NOW(), ?, ?, ?, 'GlobalAdmin', 1, 'en-GB', 'UTC')"); // The account.
        $email  = strtolower($admin['email']); // Kept in lower case.
        $insert->bind_param('ssssss', $admin['username'], $email, $hash, $admin['firstName'], $admin['lastName'], $display); // The values.
        $insert->execute(); // Added.
        $userUID = (int) $db->insert_id; // Its number.
        $insert->close(); // Done.

        $grant = $db->prepare("INSERT INTO `tblUserAccountTypes` (`userUID`, `orgHandle`, `accountTypeID`, `grantedByUserUID`, `grantedAt`, `expiresAt`, `isActive`) VALUES (?, '[default]', 'global-admin', NULL, NOW(), NULL, 1)"); // Its account type (#316).
        $grant->bind_param('i', $userUID); // The account.
        $grant->execute(); // Added.
        $grant->close(); // Done.
        $db->commit(); // Kept.

        return array('ok' => true, 'error' => '', 'userUID' => $userUID); // Made.
    }
    catch (mysqli_sql_exception $problem)
    {
        try
        {
            $db->rollback(); // Nothing half made.
        }
        catch (mysqli_sql_exception $ignored)
        {
            g2ml_serverLog('[Go2My.Link] setup wizard: the rollback also failed'); // The server drops it when the request ends.
        }

        if ((int) $problem->getCode() === 1062) // Already taken.
        {
            $failed['error'] = 'That user name or e-mail address is already taken.'; // Said.
        }

        g2ml_serverLog('[Go2My.Link] setup wizard: the administrator could not be made (database error ' . (int) $problem->getCode() . ')'); // No values.

        return $failed; // Refused.
    }
    finally
    {
        if ($locked === true) // Ours to give back.
        {
            try
            {
                $db->query("SELECT RELEASE_LOCK(CONCAT('g2ml-admin-', MD5(DATABASE())))"); // Released.
            }
            catch (mysqli_sql_exception $ignored)
            {
                g2ml_serverLog('[Go2My.Link] setup wizard: the administrator lock was not released'); // It ends with the connection.
            }
        }

        mysqli_report($savedMode); // Put back.
    }
}

// ============================================================================
// FINISHING
// ============================================================================

/**
 * The small include file each component has.
 *
 * @return string
 */
function g2ml_installIncludeRender(): string
{
    return <<<'PHP'
<?php
/**
 * Copyright (c) 2024–2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 */

/**
 * This component's credentials include, written by the setup wizard. It loads
 * the shared web/_auth_keys/auth_creds.php. Define DB_* above the include to
 * override them for this component only.
 */

// Refuse to be opened directly: compare the real resolved paths (#198).
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__))
{
    header('Location: https://go2my.link');
    exit;
}

$serverWideAuthPath = dirname(__DIR__, 2)
    . DIRECTORY_SEPARATOR . '_auth_keys'
    . DIRECTORY_SEPARATOR . 'auth_creds.php';

if (file_exists($serverWideAuthPath))
{
    require_once $serverWideAuthPath;
}
else
{
    error_log('[Go2My.Link] CRITICAL: Server-wide auth_creds.php not found at: ' . $serverWideAuthPath);
}

PHP;
}

/**
 * Write everything a finished site needs apart from the lock file: the guards
 * in _auth_keys, each component's include and the live-copy marker. Safe to
 * run again; a file that is there is left as it is.
 *
 * @param  string $copyRoot The copy's top folder.
 * @param  string $hostname The address the wizard was opened at.
 * @return array{ok: bool, errors: array<int, string>, notices: array<int, string>}
 */
function g2ml_installWriteFiles(string $copyRoot, string $hostname): array
{
    $result  = array('ok' => false, 'errors' => array(), 'notices' => array()); // So far.
    $authDir = $copyRoot . DIRECTORY_SEPARATOR . '_auth_keys'; // Private files.
    $guards  = array( // Extra protection in case the folder is ever served.
        '.htaccess' => "Require all denied\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n",
        'index.php' => "<?php\nheader('Location: https://go2my.link');\nexit;\n",
    ); // Name => contents.

    foreach ($guards as $name => $contents) // Each guard.
    {
        if (!file_exists($authDir . DIRECTORY_SEPARATOR . $name)) // Not there.
        {
            if (@file_put_contents($authDir . DIRECTORY_SEPARATOR . $name, $contents) === false) // Could not be written.
            {
                $result['notices'][] = 'web/_auth_keys/' . $name . ' could not be written. It is an extra guard only.'; // Advice.
            }
        }
    }

    foreach (G2ML_INSTALL_COMPONENTS as $component) // Each component.
    {
        $folder  = $copyRoot . DIRECTORY_SEPARATOR . $component . DIRECTORY_SEPARATOR . '.auth'; // Its folder.
        $include = $folder . DIRECTORY_SEPARATOR . 'auth_creds.php'; // Its include.

        if (file_exists($include)) // Already there.
        {
            continue; // Left.
        }

        // The upload never sends .auth, so it is made here; the component's own folder must be there already.
        if (!is_dir($folder) && is_dir(dirname($folder)))
        {
            @mkdir($folder, 0700); // Made.
        }

        if (!is_dir($folder) || g2ml_installWritePrivate($include, g2ml_installIncludeRender()) !== true) // Could not be written.
        {
            $result['errors'][] = 'Could not write ' . $component . '/.auth/auth_creds.php. Make the ' . $component . ' folder writable, then try again.'; // Said.
        }
    }

    if (count($result['errors']) > 0) // Something is missing.
    {
        return $result; // Not ready to lock.
    }

    $notice = g2ml_installerMarkCopy($copyRoot, $hostname); // Say this is the live copy (#158).

    if ($notice !== '') // Could not, or not clear.
    {
        $result['notices'][] = $notice; // Said.
    }

    $result['ok'] = true; // All written.

    return $result;
}

/**
 * Write the lock file that says the site is installed, and remove the used
 * install code.
 *
 * @param  string $copyRoot The copy's top folder.
 * @param  int    $now      The time.
 * @return bool             True when the lock file is there.
 */
function g2ml_installWriteLock(string $copyRoot, int $now): bool
{
    $authDir = $copyRoot . DIRECTORY_SEPARATOR . '_auth_keys'; // Private files.
    $lock    = $authDir . DIRECTORY_SEPARATOR . '.installed'; // The lock file.

    if (!file_exists($lock)) // Not there yet.
    {
        if (@file_put_contents($lock, 'Installed ' . gmdate('Y-m-d H:i:s', $now) . " UTC\n") === false) // Could not be written.
        {
            return false; // Not locked.
        }

        @chmod($lock, 0600); // Owner only.
    }

    $token = $authDir . DIRECTORY_SEPARATOR . '.install_token'; // The install code's file.

    if (file_exists($token)) // Still there.
    {
        @unlink($token); // No longer needed.
    }

    return true; // Locked.
}
