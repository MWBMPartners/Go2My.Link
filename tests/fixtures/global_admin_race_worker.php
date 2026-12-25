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
 * 🧪 One removal of a global administrator, in its own process (#457)
 * ============================================================================
 *
 * Started twice at once by tests/integration/zz_global_admin_457_test.php, so
 * the two removals use two database connections. Arguments: the person asking,
 * the person removed, and the asker's invented password. Prints "yes" when the
 * removal happened and "no" when it was refused.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #457
 * ============================================================================
 */

declare(strict_types=1); // Exact types only.

// Only from the command line.
if (PHP_SAPI !== 'cli') // Not from the web.
{
    exit(1); // Stop.
}

require_once dirname(__DIR__) . '/bootstrap.php'; // The throwaway keys the site's code needs.

// Each constant, the environment variable it comes from, and what to use when that is empty.
foreach (['DB_HOST' => ['G2ML_TEST_DB_HOST', '127.0.0.1'], 'DB_PORT' => ['G2ML_TEST_DB_PORT', '3306'], 'DB_NAME' => ['G2ML_TEST_DB_NAME', 'mwtools_Go2MyLink'], 'DB_USER' => ['G2ML_TEST_DB_USER', 'root'], 'DB_PASS' => ['G2ML_TEST_DB_PASS', '']] as $constant => [$variable, $default]) // Each setting.
{
    $value = getenv($variable); // As the runner was given it.

    if ($value === false || $value === '') // Not set.
    {
        $value = $default; // The usual one.
    }

    if ($constant === 'DB_PORT') // A number.
    {
        $value = (int) $value; // As a number.
    }

    define($constant, $value); // The site's own name for it.
}

define('DB_CHARSET', 'utf8mb4'); // The character set the site uses.

// The code under test.
foreach (['db_connect', 'db_query', 'security', 'settings', 'activity_logger', 'email', 'auth', 'org', 'account_types', 'session', 'environment', 'main_site_url', 'admin_account_events', 'global_admin'] as $name) // Each file.
{
    require_once dirname(__DIR__, 2) . '/web/_functions/' . $name . '.php'; // Loaded.
}

$actor = (int) $argv[1]; // Who asks.
$token = bin2hex(random_bytes(32)); // Their sign-in.
dbInsert('INSERT INTO `tblUserSessions` (`userUID`, `sessionToken`, `expiresAt`, `isActive`) VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY), 1)', 'is', [$actor, hash('sha256', $token)]); // Stored as the site stores it.
$_SESSION = ['user_uid' => $actor, 'session_token' => $token, 'user_role' => 'GlobalAdmin', 'user_org_handle' => '[default]']; // Signed in.

$root = sys_get_temp_dir() . '/g2ml_457w_' . bin2hex(random_bytes(5)); // For the count of wrong passwords.
mkdir($root . '/_auth_keys', 0700, true); // Private.

$result = g2ml_staffRemoveGlobalAdmin($root, (int) $argv[2], $argv[3], time(), true); // The removal.

foreach ((array) glob($root . '/_auth_keys/{,.}[!.]*', GLOB_BRACE) as $file) // Tidy.
{
    @unlink((string) $file); // Each file.
}

@rmdir($root . '/_auth_keys'); // The inner folder.
@rmdir($root); // The outer one.

if ($result['success'] === true) // It happened.
{
    echo 'yes'; // Done.
}
else // Refused.
{
    echo 'no'; // Not done.
}
