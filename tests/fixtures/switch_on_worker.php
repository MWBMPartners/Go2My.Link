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
 * 🧪 One API call that switches a link on, in its own process (#441)
 * ============================================================================
 *
 * Used only by tests/integration/zz_api_sync_441_test.php, so that a staff
 * block can be saved after the call has read the link and before it saves. It
 * calls the real update handler and prints the HTTP status the call would get.
 *
 * Usage:
 *   php switch_on_worker.php <code> <userUID> <apiKeyUID> [<orgHandle> [<body as JSON>]]
 *
 * The database comes from the G2ML_TEST_DB_* environment variables.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #441
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

$g2mlDefaults = ['DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306', 'DB_USER' => 'root', 'DB_PASS' => '', 'DB_NAME' => 'mwtools_Go2MyLink']; // Used when no variable is set.

foreach ($g2mlDefaults as $constant => $default) // One database constant each.
{
    $value = getenv('G2ML_TEST_' . $constant); // What the runner says.

    if ($value === false || $value === '') // Unset or empty.
    {
        $value = $default; // Use the default.
    }

    if ($constant === 'DB_PORT') // The port is a number.
    {
        $value = (int) $value; // As a whole number.
    }

    define($constant, $value); // As the real site does.
}

define('DB_CHARSET', 'utf8mb4'); // Always utf8mb4.

$_SESSION = []; // Nobody is signed in.
$web      = dirname(__DIR__, 2) . '/web/'; // The site's code.

foreach (['db_connect', 'db_query', 'security', 'settings', 'activity_logger', 'entitlements', 'api_response', 'api_auth', 'api_ratelimit', 'link_erasure', 'data_rights', 'analytics', 'org'] as $file) // The shared libraries.
{
    require_once $web . '_functions/' . $file . '.php'; // Load it.
}

require_once $web . 'Go2My.Link/_functions/shorturl_create.php'; // The link limit and tags.
require_once $web . 'Go2My.Link/public_html/api/v1/handlers/urls.php'; // The update.

getDB(); // Connect.
loadSettingsCache(); // As the site does on every request.

$org = '[default]'; // The shared organisation, unless one is named.

if (isset($argv[4])) // Named.
{
    $org = $argv[4]; // That one.
}

$keyRow = ['userUID' => (int) $argv[2], 'orgHandle' => $org, 'apiKeyUID' => (int) $argv[3], 'permissions' => ['urls:write']]; // The key.

$body = ['is_active' => true, 'title' => 'Switched on']; // What is asked, unless named.

if (isset($argv[5])) // Named.
{
    $body = (array) json_decode($argv[5], true); // That body.
}

try // Make the call.
{
    g2ml_apiHandleUrlsUpdate($keyRow, ['body' => $body, 'routeParams' => ['code' => $argv[1]]]); // Switch it on.
    echo 200; // Saved.
}
catch (G2mlApiHandlerException $refusal) // Refused.
{
    echo $refusal->getHttpStatusCode() . ' ' . $refusal->getErrorCode(); // With this status and name.
}
