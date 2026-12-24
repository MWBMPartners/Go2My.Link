<?php
/**
 * Copyright (c) 2026 MWBM Partners Ltd (MWservices).
 * All rights reserved.
 *
 * This source code is proprietary and confidential.
 * Unauthorised copying, modification, or distribution is strictly prohibited.
 */

/**
 * ============================================================================
 * 🧪 Use a restore link, then sign in with the new password (#456)
 * ============================================================================
 *
 * Used only by tests/integration/zz_admin_restore_456_test.php, in a process of
 * its own so that it can use that test's throwaway database. It calls
 * resetPassword() as the reset page does, then loginUser(), and prints what
 * happened as one line of JSON. No e-mail is sent.
 *
 * Usage:  php server_restore_worker.php <database> <token> <email> <newPassword> [forgot|breach]
 *
 * With "forgot", somebody asks for a "Forgot password" link first; with
 * "breach", the breach response cancels every password first.
 *
 * The server comes from the G2ML_TEST_DB_* environment variables.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #456
 * ============================================================================
 */

declare(strict_types=1);

// Default test server settings, used when no G2ML_TEST_ variable is set.
$g2mlDefaults = [ // Name => default.
    'DB_HOST' => '127.0.0.1', // Server.
    'DB_PORT' => '3306', // Port.
    'DB_USER' => 'root', // User.
    'DB_PASS' => '', // Password.
];

foreach ($g2mlDefaults as $constant => $default) // Define each database constant.
{
    $value = getenv('G2ML_TEST_' . $constant); // From the environment.

    if ($value === false || $value === '') // Not set.
    {
        $value = $default; // The default.
    }

    if ($constant === 'DB_PORT') // The port must be a whole number.
    {
        $value = (int) $value; // As one.
    }

    define($constant, $value); // As the real site does.
}

define('DB_NAME', $argv[1]); // The test's throwaway database.
define('DB_CHARSET', 'utf8mb4'); // Always this character set.
define('ENCRYPTION_SALT', str_repeat('a1b2c3d4', 8)); // A throwaway key, as the test runners use.

$_SESSION = []; // An empty session.
$_SERVER['REMOTE_ADDR'] = '203.0.113.40'; // A documentation address.
$web = dirname(__DIR__, 2) . '/web/_functions/'; // The site's functions.

foreach (['db_connect', 'db_query', 'security', 'settings', 'main_site_url', 'dnt', 'activity_logger', 'form_rate_limit', 'leaked_password', 'email', 'session', 'account_types', 'auth', 'breach_response'] as $file) // What the two calls need.
{
    require_once $web . $file . '.php'; // Load it.
}

$g2mlSent = 0; // E-mails asked for so far.

$GLOBALS['g2ml_email_send_override'] = static function () use (&$g2mlSent): bool // No e-mail leaves the test.
{
    $g2mlSent = $g2mlSent + 1; // One more.

    return true; // As if sent.
};

loadSettingsCache(); // As page start-up does.

$forgot       = null; // Not asked for.
$forgotEmails = 0;    // E-mails that request caused.

if (isset($argv[5]) && $argv[5] === 'forgot') // Somebody asks for a link first.
{
    $forgot       = generatePasswordResetToken($argv[3])['success']; // What the visitor is told.
    $forgotEmails = $g2mlSent; // Counted before anything else sends.
}

if (isset($argv[5]) && $argv[5] === 'breach') // Every password is cancelled first.
{
    g2ml_invalidateAllPasswords(); // As the breach response does.
}

$reset  = resetPassword($argv[2], $argv[4]); // Set the new password with the link.
$signIn = loginUser($argv[3], $argv[4]); // Then sign in with it.

echo "\n" . json_encode(['forgot' => $forgot, 'forgotEmails' => $forgotEmails, 'reset' => $reset['success'], 'resetError' => $reset['error'], 'signIn' => $signIn['success'], 'signInError' => $signIn['error']]); // What happened.
