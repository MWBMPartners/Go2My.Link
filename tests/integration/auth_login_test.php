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
 * 🧪 Integration test — loginUser() against the real tblUsers schema (#135)
 * ============================================================================
 *
 * Regression coverage for issue #135 (P0 login blocker): loginUser() SELECTed
 * a non-existent `avatarURL` column from tblUsers. The schema column has
 * always been `avatarPath` (web/_sql/schema/013_core_users.sql:74 and
 * 032_linkspage.sql:83) — `avatarURL` never existed. On a freshly imported
 * schema the prepared SELECT failed at PREPARE, dbSelectOne() returned false,
 * and loginUser() treated every login attempt as "user not found", so nobody
 * could log in on a fresh install. The same stale column name had leaked into
 * data_rights.php, avatar.php, nav.php, and the admin profile page.
 *
 * This test drives the REAL loginUser() from web/_functions/auth.php against a
 * freshly imported test database (see tests/README.md), seeding a user directly
 * via a prepared statement (mirroring session_rebind_test.php) rather than via
 * registerUser(), because registerUser()'s INSERT does not populate the
 * NOT NULL `username` column — a separate, pre-existing gap unrelated to #135
 * that would otherwise mask the assertion this test exists to make.
 *
 * The test:
 *   1. seeds the [default] organisation and a throwaway user with a known
 *      Argon2id password hash (via the real g2ml_hashPassword());
 *   2. calls the real loginUser() with the matching plaintext password, in a
 *      new PHP process with an active session (#311), and checks the session
 *      gets a new ID and the old one is deleted;
 *   3. asserts login SUCCEEDS (proving the avatarPath SELECT prepares and
 *      executes cleanly — before the fix this would have failed here with
 *      'Invalid email or password.' even though the credentials are correct);
 *   4. asserts $_SESSION['user_avatar'] is populated (from avatarPath) without
 *      ever surfacing a SQL error, and that the rest of the session shape
 *      (user_uid, user_email) is bound to the authoritative DB row.
 *
 * Registration model: like session_rebind_test.php and activity_log_test.php
 * (and unlike shorturl_lookup_test.php, which owns the
 * g2ml_register_integration_tests() hook), this file registers its case at
 * INCLUDE time. run_integration.php require_once's every test file in the
 * script scope BEFORE g2ml_test_run_all() runs, so the connected $db handle is
 * in scope here and the closure executes after seeding. This avoids a fatal
 * redeclaration of g2ml_register_integration_tests().
 *
 * With no reachable test DB the runner skips before this file is ever included.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * ============================================================================
 */

declare(strict_types=1);

// ----------------------------------------------------------------------------
// $db is provided by run_integration.php's script scope (a connected mysqli).
// If it is somehow unavailable, register nothing rather than fataling.
// ----------------------------------------------------------------------------
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

/**
 * Execute a setup query, aborting loudly on failure (setup faults are not
 * characterised behaviour and must not masquerade as assertion failures).
 *
 * @param  mysqli $db
 * @param  string $sql
 * @return void
 */
function g2ml_authlogin_test_exec(mysqli $db, string $sql): void
{
    $result = mysqli_query($db, $sql);

    // Stop with an error, showing the SQL, when the query failed.
    if ($result === false)
    {
        throw new RuntimeException('Setup query failed: ' . mysqli_error($db) . ' — SQL: ' . $sql);
    }
}

/**
 * Insert a throwaway user (with a real Argon2id password hash) via a prepared
 * statement and return its userUID.
 *
 * @param  mysqli $db
 * @param  string $username
 * @param  string $email
 * @param  string $passwordHash
 * @return int
 */
function g2ml_authlogin_test_insert_user(mysqli $db, string $username, string $email, string $passwordHash): int
{
    $sql = 'INSERT INTO `tblUsers` '
        . '(`orgHandle`, `username`, `email`, `passwordHash`, `firstName`, `lastName`, `displayName`, `role`, `emailVerified`, `isActive`, `termsAcceptedAt`) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())';

    // Prepare the insert for a user row.
    $statement = mysqli_prepare($db, $sql);

    // Stop with an error when the statement could not be prepared.
    if ($statement === false)
    {
        throw new RuntimeException('Prepare (user) failed: ' . mysqli_error($db));
    }

    // Set the fixed values for the new user.
    $orgHandle     = '[default]';
    $firstName     = 'Ada';
    $lastName      = 'Lovelace';
    $displayName   = 'Ada Lovelace';
    $role          = 'User';
    $emailVerified = 1;
    $isActive      = 1;

    // Attach the values to the statement.
    mysqli_stmt_bind_param(
        $statement,
        'ssssssssii',
        $orgHandle,
        $username,
        $email,
        $passwordHash,
        $firstName,
        $lastName,
        $displayName,
        $role,
        $emailVerified,
        $isActive
    );

    // Run the insert.
    $executed = mysqli_stmt_execute($statement);

    // Stop with an error when the insert failed, after closing the statement.
    if ($executed === false)
    {
        $error = mysqli_stmt_error($statement);
        mysqli_stmt_close($statement);
        throw new RuntimeException('Insert (user) failed: ' . $error);
    }

    // Take the new user's number and close the statement.
    $userUID = (int) mysqli_stmt_insert_id($statement);
    mysqli_stmt_close($statement);

    return $userUID;
}

/**
 * Call the real loginUser() in a new PHP process that has an active session,
 * and report what happened to that session.
 *
 * @param  string $email
 * @param  string $password
 * @return array  result, session, warnings, idBefore, idAfter, oldFileBefore,
 *                oldFileAfter, newFileAfter
 */
function g2ml_authlogin_test_login_in_session(string $email, string $password): array
{
    $sessionDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'g2ml_authlogin_' . bin2hex(random_bytes(6));
    mkdir($sessionDir, 0700);

    // Start the child script with a warning collector, so any PHP warning is noted.
    $script = '<?php' . "\n" . 'declare(strict_types=1);' . "\n"
        . '$warnings = array();' . "\n"
        . 'set_error_handler(function (int $number, string $message) use (&$warnings): bool'
        . ' { if ((error_reporting() & $number) !== 0) { $warnings[] = $message; } return true; });' . "\n";

    // Pass each database setting to the child script as a fixed value.
    foreach (array('DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS', 'DB_CHARSET') as $name)
    {
        $script .= 'define(' . var_export($name, true) . ', ' . var_export(constant($name), true) . ');' . "\n";
    }

    // Set the copy channel and the time zone for the child script.
    $script .= 'define(\'G2ML_COPY_CHANNEL\', \'live\');' . "\n"
        . 'date_default_timezone_set(\'UTC\');' . "\n";

    // Load each application file the sign-in needs.
    foreach (array('db_connect', 'db_query', 'security', 'settings', 'activity_logger', 'session', 'auth') as $file)
    {
        $path    = dirname(__DIR__, 2) . '/web/_functions/' . $file . '.php';
        $script .= 'require_once ' . var_export($path, true) . ';' . "\n";
    }

    $script .= '$dir = ' . var_export($sessionDir, true) . ';' . "\n"
        . 'ini_set(\'session.use_strict_mode\', \'1\');' . "\n"
        . 'session_save_path($dir);' . "\n"
        . 'session_start();' . "\n"
        . '$idBefore = (string) session_id();' . "\n"
        // Save the pre-sign-in session to disk, then open it again.
        . '$_SESSION[\'planted\'] = 1;' . "\n"
        . 'session_write_close();' . "\n"
        . 'session_start();' . "\n"
        . '$oldFileBefore = is_file($dir . \'/sess_\' . $idBefore);' . "\n"
        . '$result = loginUser(' . var_export($email, true) . ', ' . var_export($password, true) . ');' . "\n"
        . '$idAfter = (string) session_id();' . "\n"
        . '$session = $_SESSION;' . "\n"
        . 'session_write_close();' . "\n"
        . 'clearstatcache();' . "\n"
        . 'echo "\nG2ML_LOGIN:" . json_encode(array(\'result\' => $result, \'session\' => $session,'
        . ' \'warnings\' => $warnings, \'idBefore\' => $idBefore, \'idAfter\' => $idAfter,'
        . ' \'oldFileBefore\' => $oldFileBefore,'
        . ' \'oldFileAfter\' => is_file($dir . \'/sess_\' . $idBefore),'
        . ' \'newFileAfter\' => is_file($dir . \'/sess_\' . $idAfter)));' . "\n";

    // Write the script to a file in the session folder.
    $scriptFile = $sessionDir . DIRECTORY_SEPARATOR . 'login.php';
    file_put_contents($scriptFile, $script);

    // Start with no output and an unknown exit code.
    $output   = array();
    $exitCode = -1;

    // Run the script, and always tidy up afterwards.
    try
    {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($scriptFile) . ' 2>&1', $output, $exitCode);
    }
    finally
    {
        foreach (glob($sessionDir . DIRECTORY_SEPARATOR . '*') as $file)
        {
            unlink($file);
        }

        // Remove the session folder.
        rmdir($sessionDir);
    }

    // Look for the sign-in answer line in the output.
    foreach ($output as $line)
    {
        if (str_starts_with($line, 'G2ML_LOGIN:'))
        {
            $decoded = json_decode(substr($line, strlen('G2ML_LOGIN:')), true);

            // Return the answer when it was valid JSON.
            if (is_array($decoded))
            {
                return $decoded;
            }
        }
    }

    // Stop with an error showing the output when the child gave no answer.
    throw new RuntimeException('The sign-in process (exit ' . $exitCode . ') gave no answer: ' . implode("\n", $output));
}

// ----------------------------------------------------------------------------
// Make the application's getDB() resolve to the SAME test database that the
// runner connected to, by defining the DB_* constants from the same
// environment variables run_integration.php uses. loginUser() runs its queries
// through getDB() (db_query.php → db_connect.php), so this binds the function
// under test to the seeded data. Each constant is guarded individually so this
// file is safe to load whether or not a sibling test file has already defined
// them.
// ----------------------------------------------------------------------------
if (!defined('DB_HOST'))
{
    $g2mlAuthLoginTestHost = getenv('G2ML_TEST_DB_HOST');

    // Use a local address when no database host is given.
    if ($g2mlAuthLoginTestHost === false || $g2mlAuthLoginTestHost === '')
    {
        $g2mlAuthLoginTestHost = '127.0.0.1';
    }

    // Set the database host.
    define('DB_HOST', $g2mlAuthLoginTestHost);
}

// Set the database port from the environment, or 3306.
if (!defined('DB_PORT'))
{
    $g2mlAuthLoginTestPortRaw = getenv('G2ML_TEST_DB_PORT');

    // Use 3306 when the port is not given.
    if ($g2mlAuthLoginTestPortRaw === false || $g2mlAuthLoginTestPortRaw === '')
    {
        $g2mlAuthLoginTestPortRaw = '3306';
    }

    // Set the database port.
    define('DB_PORT', (int) $g2mlAuthLoginTestPortRaw);
}

// Set the database name from the environment, or the default test name.
if (!defined('DB_NAME'))
{
    $g2mlAuthLoginTestName = getenv('G2ML_TEST_DB_NAME');

    // Use the default test name when none is given.
    if ($g2mlAuthLoginTestName === false || $g2mlAuthLoginTestName === '')
    {
        $g2mlAuthLoginTestName = 'mwtools_Go2MyLink';
    }

    // Set the database name.
    define('DB_NAME', $g2mlAuthLoginTestName);
}

// Set the database user from the environment, or root.
if (!defined('DB_USER'))
{
    $g2mlAuthLoginTestUser = getenv('G2ML_TEST_DB_USER');

    // Use root when no user is given.
    if ($g2mlAuthLoginTestUser === false || $g2mlAuthLoginTestUser === '')
    {
        $g2mlAuthLoginTestUser = 'root';
    }

    // Set the database user.
    define('DB_USER', $g2mlAuthLoginTestUser);
}

// Set the database password from the environment, or an empty one.
if (!defined('DB_PASS'))
{
    $g2mlAuthLoginTestPass = getenv('G2ML_TEST_DB_PASS');

    // Use an empty password when none is given.
    if ($g2mlAuthLoginTestPass === false)
    {
        $g2mlAuthLoginTestPass = '';
    }

    // Set the database password.
    define('DB_PASS', $g2mlAuthLoginTestPass);
}

// Set the character set when it is not set yet.
if (!defined('DB_CHARSET'))
{
    define('DB_CHARSET', 'utf8mb4');
}

// ----------------------------------------------------------------------------
// Load the real application code under test and its dependencies.
// require_once is idempotent, so this is safe even if a sibling test file
// already loaded some of these.
// ----------------------------------------------------------------------------
$g2mlAuthLoginFunctionsDir = dirname(__DIR__, 2) . '/web/_functions';

require_once $g2mlAuthLoginFunctionsDir . '/db_connect.php';
require_once $g2mlAuthLoginFunctionsDir . '/db_query.php';
require_once $g2mlAuthLoginFunctionsDir . '/security.php';
require_once $g2mlAuthLoginFunctionsDir . '/settings.php';
require_once $g2mlAuthLoginFunctionsDir . '/activity_logger.php';
require_once $g2mlAuthLoginFunctionsDir . '/session.php';
require_once $g2mlAuthLoginFunctionsDir . '/auth.php';

// ----------------------------------------------------------------------------
// Register the test. Seeding happens inside the closure so it only runs when a
// test DB is present (the runner has already proven $db is connected).
// ----------------------------------------------------------------------------
test('loginUser: succeeds against the real schema and populates the session avatar from avatarPath', function () use ($db): void
{
    // Ensure the [default] org exists (FK target for tblUsers).
    g2ml_authlogin_test_exec(
        $db,
        "INSERT INTO `tblSubscriptionTiers` (`tierID`, `tierName`) "
        . "VALUES ('free', 'Free') "
        . "ON DUPLICATE KEY UPDATE `tierName` = VALUES(`tierName`)"
    );

    // Make sure the default organisation exists, as the user table needs it.
    g2ml_authlogin_test_exec(
        $db,
        "INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `orgFallbackURL`, `tierID`, `isActive`) "
        . "VALUES ('[default]', 'Default Test Org', 'https://go2my.link/fallback', 'free', 1) "
        . "ON DUPLICATE KEY UPDATE `orgFallbackURL` = VALUES(`orgFallbackURL`)"
    );

    // Use a unique marker so reruns do not collide on UNIQUE constraints.
    $marker   = 'authlogin_' . substr(hash('sha256', (string) microtime(true)), 0, 12);
    $username = $marker;
    $email    = $marker . '@example.test';

    // Make a password and its hash for the test user.
    $plainPassword = 'Correct-Horse-9';
    $passwordHash  = g2ml_hashPassword($plainPassword);

    // Add the test user.
    $userUID = g2ml_authlogin_test_insert_user($db, $username, $email, $passwordHash);

    // The runner has already printed output, so it cannot start a session. A
    // fresh PHP process signs in with a real one, as a web request does (#311).
    $login = g2ml_authlogin_test_login_in_session($email, $plainPassword);

    // Check signing in raised no PHP warning.
    assert_same(array(), $login['warnings'], 'Signing in raises no PHP warning (without a session, session_regenerate_id() warns)');

    // ---- Session fixation protection. ----
    assert_true($login['idBefore'] !== '', 'Setup: there is a session before sign-in');
    assert_true($login['idAfter'] !== '', 'There is a session after sign-in');
    assert_true($login['idBefore'] !== $login['idAfter'], 'Sign-in gives the session a new ID');
    assert_true($login['oldFileBefore'], 'Setup: the old session was saved on the server');
    assert_false($login['oldFileAfter'], 'The old session is deleted, so its ID is no use to anyone');
    assert_true($login['newFileAfter'], 'The signed-in session is saved under the new ID');

    // Check the correct password logs in without an error message.
    assert_same(true, $login['result']['success'], 'A correct password against the real tblUsers row must log in successfully (this fails pre-fix because the avatarPath SELECT breaks at PREPARE)');
    assert_same('', $login['result']['error'], 'A successful login carries no error message');

    // Check the session holds the user's number, e-mail and a blank avatar.
    $sessionUserUIDValue = null; // Read the user number from the session, or null when it is not there.
    if (isset($login['session']['user_uid']))
    {
        $sessionUserUIDValue = $login['session']['user_uid']; // The number the session holds.
    }

    $sessionUserEmailValue = null; // Read the e-mail from the session, or null when it is not there.
    if (isset($login['session']['user_email']))
    {
        $sessionUserEmailValue = $login['session']['user_email']; // The e-mail the session holds.
    }

    // Check the session holds the user's number and e-mail, and an empty avatar rather than an error.
    assert_same($userUID, $sessionUserUIDValue, '$_SESSION[user_uid] is bound to the authoritative userUID');
    assert_same($email, $sessionUserEmailValue, '$_SESSION[user_email] matches the logged-in account');
    assert_true(array_key_exists('user_avatar', $login['session']), '$_SESSION[user_avatar] is populated from avatarPath without a SQL error');
    assert_same('', $login['session']['user_avatar'], 'A user with no stored avatarPath yields an empty string, not a fatal SELECT failure');

    // Cleanup so the suite is repeatable (session rows first — FK to user).
    g2ml_authlogin_test_exec($db, "DELETE FROM `tblUserSessions` WHERE `userUID` = " . (int) $userUID);
    g2ml_authlogin_test_exec($db, "DELETE FROM `tblUsers` WHERE `userUID` = " . (int) $userUID);
});
