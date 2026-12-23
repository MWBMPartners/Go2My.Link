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
 * 🧪 One of several processes that act at the same moment (#327)
 * ============================================================================
 *
 * Used only by tests/integration/link_limit_test.php. It waits until the given
 * moment, then creates one link, or switches one on, with the real functions,
 * and prints "ok", "limit", "busy" or "error".
 *
 * Usage:
 *   php link_limit_worker.php create    <startAt> <orgHandle> <userUID>
 *   php link_limit_worker.php switch_on <startAt> <urlUID>
 *
 * The database comes from the G2ML_TEST_DB_* environment variables.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #327
 * ============================================================================
 */

declare(strict_types=1);

// Default test database settings, used when no G2ML_TEST_ variable is set.
$g2mlDefaults = [
    'DB_HOST' => '127.0.0.1',
    'DB_PORT' => '3306',
    'DB_USER' => 'root',
    'DB_PASS' => '',
    'DB_NAME' => 'mwtools_Go2MyLink',
];

// Define each database constant from its environment variable, or from the default.
foreach ($g2mlDefaults as $constant => $default)
{
    $value = getenv('G2ML_TEST_' . $constant);

    // An unset or empty variable falls back to the default.
    if ($value === false || $value === '')
    {
        $value = $default;
    }

    // The port must be a whole number.
    if ($constant === 'DB_PORT')
    {
        $value = (int) $value;
    }

    // Make the value available as a constant, as the real site does.
    define($constant, $value);
}

// The connection character set is always utf8mb4.
define('DB_CHARSET', 'utf8mb4');

// Start with an empty session and find the web folder.
$_SESSION = [];
$web      = dirname(__DIR__, 2) . '/web/';

// Load the site libraries this worker needs.
foreach (['db_connect', 'db_query', 'security', 'settings', 'activity_logger', 'entitlements'] as $file)
{
    require_once $web . '_functions/' . $file . '.php';
}

require_once $web . 'Go2My.Link/_functions/shorturl_create.php';

// Connect before waiting, so every process starts its work together.
getDB();

// The time at which every worker should start, so they all begin together.
$startAt = (float) $argv[2];

// Wait (in thousandths of a second) until the agreed start time.
while (microtime(true) < $startAt)
{
    usleep(1000);
}

// Report 'error' unless one of the branches below says otherwise.
$outcome = 'error';

// Create a short link, trying to get it past the plan's link limit.
if ($argv[1] === 'create')
{
    $result = createShortURL('https://example.com/race', ['orgHandle' => $argv[3], 'userUID' => (int) $argv[4]]);

    // Success means ok, a reached limit means limit, and a busy lock means busy.
    if ($result['success'] === true)
    {
        $outcome = 'ok';
    }
    elseif (isset($result['limitReached']) && $result['limitReached'] === true)
    {
        $outcome = 'limit';
    }
    elseif (isset($result['limitBusy']) && $result['limitBusy'] === true)
    {
        $outcome = 'busy';
    }
}
else
{
    $gate = g2ml_linkLimitOpenForSwitchOn((int) $argv[3]);

    // Only switch the link on when the limit check allows it.
    if ($gate['switchOn'] === true)
    {
        if (dbUpdate('UPDATE `tblShortURLs` SET `isActive` = 1 WHERE `urlUID` = ?', 'i', [(int) $argv[3]]) !== false)
        {
            $outcome = 'ok';
        }
    }
    elseif ($gate['reason'] !== '')
    {
        $outcome = $gate['reason'];
    }

    // Release whatever the limit check took, whether or not the switch-on ran.
    g2ml_linkLimitClose($gate);
}

// Print the result so the test that started this worker can read it.
echo $outcome;
