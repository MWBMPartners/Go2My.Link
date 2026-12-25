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
 * 🧪 One of several create calls made with one API key at the same moment (#439)
 * ============================================================================
 *
 * Used only by tests/integration/zz_api_create_lock_439_test.php. It waits
 * until the given moment, then calls the real create handler, and prints the
 * HTTP status the call would get (201, 429, 503, ...).
 *
 * Usage:
 *   php create_limit_worker.php <startAt> <howMany> <userUID> <apiKeyUID>
 *   A <howMany> of 1 makes a single create; anything more makes a bulk create.
 *
 * The database comes from the G2ML_TEST_DB_* environment variables.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #439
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

foreach (['db_connect', 'db_query', 'security', 'settings', 'activity_logger', 'entitlements', 'api_response', 'api_auth', 'api_ratelimit', 'org'] as $file) // The shared libraries.
{
    require_once $web . '_functions/' . $file . '.php'; // Load it.
}

require_once $web . 'Go2My.Link/_functions/shorturl_create.php'; // Makes the links.
require_once $web . 'Go2My.Link/public_html/api/v1/handlers/urls.php'; // The single create.
require_once $web . 'Go2My.Link/public_html/api/v1/handlers/urls_bulk.php'; // The bulk create.

getDB(); // Connect before waiting, so every process starts its work together.
loadSettingsCache(); // As the site does on every request; without it the limit would be the default.

$startAt = (float) $argv[1]; // The agreed moment.
$howMany = (int) $argv[2]; // Links this call asks for.
$keyRow  = ['userUID' => (int) $argv[3], 'orgHandle' => '[default]', 'apiKeyUID' => (int) $argv[4], 'permissions' => ['urls:write']]; // The key.

while (microtime(true) < $startAt) // Not yet.
{
    usleep(1000); // A thousandth of a second.
}

try // Make the call.
{
    if ($howMany === 1) // One link.
    {
        g2ml_apiHandleUrlsCreate($keyRow, ['body' => ['destination_url' => 'https://example.com/race']]); // Single.
    }
    else // Many links.
    {
        g2ml_apiHandleUrlsBulkCreate($keyRow, ['body' => ['items' => array_fill(0, $howMany, ['destination_url' => 'https://example.com/race'])]]); // Bulk.
    }

    echo 201; // Made.
}
catch (G2mlApiHandlerException $refusal) // Refused.
{
    echo $refusal->getHttpStatusCode(); // With this status.
}
