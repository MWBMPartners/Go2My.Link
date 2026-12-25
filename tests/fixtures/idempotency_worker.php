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
 * 🧪 One of several calls claiming one Idempotency-Key at the same moment (#440)
 * ============================================================================
 *
 * Used only by tests/integration/zz_api_idempotency_440_test.php. It waits
 * until the given moment, claims the name, holds it for a short time if it
 * won, stores a reply, and prints what it was told (claimed, in_progress,
 * replay, ...).
 *
 * Usage:
 *   php idempotency_worker.php <startAt> <apiKeyUID> <name>
 *
 * The database comes from the G2ML_TEST_DB_* environment variables.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #440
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
$web      = dirname(__DIR__, 2) . '/web/_functions/'; // The shared libraries' folder.

foreach (['db_connect', 'db_query', 'security', 'settings', 'api_idempotency'] as $file) // What claiming needs.
{
    require_once $web . $file . '.php'; // Load it.
}

getDB(); // Connect before waiting, so every process starts together.

$startAt = (float) $argv[1]; // The agreed moment.

while (microtime(true) < $startAt) // Not yet.
{
    usleep(1000); // A thousandth of a second.
}

$gate = g2ml_apiIdempotencyOpen((int) $argv[2], $argv[3], hash('sha256', 'race')); // Claim the name.

if ($gate['state'] === 'claimed') // This process won.
{
    usleep(500000); // Half a second of "work".
    g2ml_apiIdempotencyStore($gate, '[default]', ['short_code' => 'race440'], 201); // Keep the reply.
}

echo $gate['state']; // What this process was told.
