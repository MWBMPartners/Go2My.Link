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
 * 🧪 Integration tests — API access depends on the plan (#328, D-025)
 * ============================================================================
 *
 * Covers making a key and calling the API, against the seeded plans. The calls
 * are real HTTP requests to a temporary copy of the site, served by PHP's
 * built-in web server. The copy and its credentials are made with the helpers
 * in debug_access_test.php, but this file has its own copy and server: that
 * file rewrites its copy during its tests.
 *
 * The test picks plans by their hasAPIAccess value, never by name.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #328
 * ============================================================================
 */

declare(strict_types=1);

// Do nothing when no test database connection was handed in.
if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

require_once dirname(__DIR__, 2) . '/web/_functions/security.php';
require_once dirname(__DIR__, 2) . '/web/_functions/db_connect.php';
require_once dirname(__DIR__, 2) . '/web/_functions/db_query.php';
require_once dirname(__DIR__, 2) . '/web/_functions/settings.php';
require_once dirname(__DIR__, 2) . '/web/_functions/api_auth.php';
require_once dirname(__DIR__, 2) . '/web/_functions/pricing.php';
require_once dirname(__DIR__, 2) . '/web/_functions/entitlements.php';
require_once dirname(__DIR__, 2) . '/web/_functions/activity_logger.php';
require_once dirname(__DIR__, 2) . '/web/_functions/session.php';
require_once dirname(__DIR__, 2) . '/web/_functions/auth.php';
require_once dirname(__DIR__, 2) . '/web/_functions/account_types.php';
require_once dirname(__DIR__, 2) . '/web/_functions/org.php';

/**
 * The tierID of the first seeded active plan with the given hasAPIAccess value.
 */
function g2mlApiPlanTest_plan(int $hasAPIAccess): string
{
    $row = dbSelectOne(
        'SELECT `tierID` FROM `tblSubscriptionTiers` WHERE `isActive` = 1 AND `hasAPIAccess` = ? ORDER BY `sortOrder` ASC LIMIT 1',
        'i',
        [$hasAPIAccess]
    );

    // Fail loudly when no such plan is seeded.
    if (!is_array($row))
    {
        throw new RuntimeException('No seeded plan with hasAPIAccess = ' . $hasAPIAccess);
    }

    return (string) $row['tierID'];
}

/**
 * Make an organisation on a plan (or move it to that plan) and forget cached plans.
 */
function g2mlApiPlanTest_org(string $orgHandle, string $tierID): void
{
    $done = dbUpdate(
        'INSERT INTO `tblOrganisations` (`orgHandle`, `orgName`, `tierID`, `isActive`) VALUES (?, ?, ?, 1) '
        . 'ON DUPLICATE KEY UPDATE `tierID` = VALUES(`tierID`)',
        'sss',
        [$orgHandle, 'API plan test ' . $orgHandle, $tierID]
    );

    // Fail loudly when the organisation could not be made.
    if ($done === false)
    {
        throw new RuntimeException('Could not make organisation ' . $orgHandle);
    }

    // Forget cached plans so the next lookup sees the change.
    g2ml_clearOrgTierCache();
}

/**
 * Make a user with a role in an organisation.
 */
function g2mlApiPlanTest_user(string $orgHandle, string $role): int
{
    $marker = 'plan328' . bin2hex(random_bytes(6));

    // Add the user with a made-up name and email address.
    $userUID = dbInsert(
        'INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `role`, `isActive`, `isSuspended`, `emailVerified`, `termsAcceptedAt`) '
        . "VALUES (?, ?, ?, 'x', ?, 1, 0, 1, NOW())",
        'ssss',
        [$orgHandle, $marker, $marker . '@plan328.test', $role]
    );

    // Fail loudly when the user could not be added.
    if ($userUID === false)
    {
        throw new RuntimeException('Could not make a user');
    }

    return (int) $userUID;
}

/**
 * How many keys a user owns.
 */
function g2mlApiPlanTest_keyCount(int $userUID): int
{
    $row = dbSelectOne('SELECT COUNT(*) AS `total` FROM `tblAPIKeys` WHERE `userUID` = ?', 'i', [$userUID]);

    return (int) $row['total'];
}

/**
 * Copy the site once per test run and start a web server on it. Both are
 * removed when the test run ends.
 *
 * @return int  The port the server listens on.
 */
function g2mlApiPlanTest_port(): int
{
    static $port = null;

    // Reuse the server already started in this test run.
    if ($port !== null)
    {
        return $port;
    }

    // Make a private folder for the copy of the site.
    $base = sys_get_temp_dir() . '/g2ml_plan328_' . bin2hex(random_bytes(6));
    $web  = $base . '/web';

    // Copy the real site into it.
    g2mlDebugTest_copy(dirname(__DIR__, 2) . '/web', $web);

    // Use the database host from the environment, or the local one.
    $databaseHost = getenv('G2ML_TEST_DB_HOST');

    // An unset or empty variable falls back to the local host.
    if ($databaseHost === false || $databaseHost === '')
    {
        $databaseHost = '127.0.0.1';
    }

    // Point the copy of the site at the test database.
    g2mlDebugTest_credentials($web, $databaseHost);

    // Find a free port by asking the system for one, then release it.
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port  = (int) substr(strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);

    // Start PHP's built-in web server on that port, serving the copy's main site folder.
    $process = proc_open(
        array(PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $web . '/Go2My.Link/public_html'),
        array(
            0 => array('pipe', 'r'),
            1 => array('file', $base . '/server.out', 'w'),
            2 => array('file', $base . '/server.err', 'w'),
        ),
        $pipes
    );

    // Wait for the server to start, trying up to 100 times.
    $tries = 0;

    // Keep trying to connect until the server answers.
    while ($tries < 100)
    {
        $connection = @fsockopen('127.0.0.1', $port);

        // Stop waiting as soon as a connection works.
        if ($connection !== false)
        {
            fclose($connection);
            break;
        }

        // Wait a short while before the next try.
        usleep(50000);
        $tries++;
    }

    // Stop the server and delete the copy when the test run ends.
    register_shutdown_function(function () use ($process, $base): void
    {
        proc_terminate($process);
        proc_close($process);
        g2mlDebugTest_remove($base);
    });

    return $port;
}

/**
 * Call the real API front controller over HTTP.
 *
 * @return array{status: int, headers: string, body: array<string, mixed>}
 */
function g2mlApiPlanTest_call(string $key, string $route, string $method = 'GET', string $body = ''): array
{
    $port = g2mlApiPlanTest_port();

    // Build the request: method, the key, and a JSON body.
    $context = stream_context_create(array('http' => array(
        'method'        => $method,
        'header'        => "Host: localhost\r\nX-API-Key: " . $key . "\r\nContent-Type: application/json\r\n",
        'content'       => $body,
        'ignore_errors' => true,
        'timeout'       => 20,
    )));

    // Send the request to the API front controller.
    $stream = fopen('http://127.0.0.1:' . $port . '/api/v1/index.php?_apiroute=' . $route, 'r', false, $context);

    // Fail loudly when there was no answer.
    if ($stream === false)
    {
        throw new RuntimeException('No answer from the API');
    }

    // Read the answer headers and body.
    $meta = stream_get_meta_data($stream);
    $text = (string) stream_get_contents($stream);
    fclose($stream);

    // Take the status code from the first header line.
    preg_match('/ (\d{3})/', (string) $meta['wrapper_data'][0], $match);

    // Read the body as JSON.
    $decoded = json_decode($text, true);

    // Fail loudly when the body is not JSON.
    if (!is_array($decoded))
    {
        throw new RuntimeException('Not a JSON answer: ' . $text);
    }

    return array(
        'status'  => (int) $match[1],
        'headers' => implode("\n", $meta['wrapper_data']),
        'body'    => $decoded,
    );
}

// Find one plan without API access and one with it.
$g2mlApiPlanFree = g2mlApiPlanTest_plan(0);
$g2mlApiPlanPaid = g2mlApiPlanTest_plan(1);

// A key cannot be made on a plan without API access, and the message offers no upgrade.
test('API plan (#328): a key cannot be made on a plan without API access, with a message that offers no upgrade', function () use ($g2mlApiPlanFree): void
{
    g2mlApiPlanTest_org('plan328free', $g2mlApiPlanFree);
    $userUID = g2mlApiPlanTest_user('plan328free', 'Admin');

    // Try to make a key.
    $result = g2ml_apiGenerateKey($userUID, 'plan328free', 'No', ['urls:read'], null);

    // It must fail with the plan message, never mention an upgrade, and write no row.
    assert_false($result['success']);
    assert_contains('does not include API access', $result['error']);
    assert_false(stripos($result['error'], 'upgrade') !== false);
    assert_same(0, g2mlApiPlanTest_keyCount($userUID), 'No row may be written');
});

// A key can be made on a plan with API access.
test('API plan (#328): a key can be made on a plan with API access', function () use ($g2mlApiPlanPaid): void
{
    g2mlApiPlanTest_org('plan328paid', $g2mlApiPlanPaid);
    $userUID = g2mlApiPlanTest_user('plan328paid', 'Admin');

    // The key is made.
    assert_true(g2ml_apiGenerateKey($userUID, 'plan328paid', 'Yes', ['urls:read'], null)['success']);
});

// People in the default organisation count as being on the Free plan.
test('API plan (#328): people in the default organisation count as Free', function (): void
{
    $userUID = g2mlApiPlanTest_user('[default]', 'User');

    // No API access is included, and no key can be made.
    assert_same('not_included', g2ml_apiPlanAccess($userUID, '[default]'));
    assert_false(g2ml_apiGenerateKey($userUID, '[default]', 'No', ['urls:read'], null)['success']);
});

// A global administrator who owns the key is never limited.
test('API plan (#328): a global administrator who owns the key is never limited', function () use ($g2mlApiPlanFree): void
{
    g2mlApiPlanTest_org('plan328free', $g2mlApiPlanFree);
    $userUID = g2mlApiPlanTest_user('plan328free', 'GlobalAdmin');

    // Access is allowed, in their own organisation and in the default one.
    assert_same('allowed', g2ml_apiPlanAccess($userUID, 'plan328free'));
    assert_same('allowed', g2ml_apiPlanAccess($userUID, '[default]'));
});

// A signed-in global administrator does not lend access to someone else's key.
test('API plan (#328): a signed-in global administrator does not lend access to another person\'s key', function () use ($g2mlApiPlanFree): void
{
    g2mlApiPlanTest_org('plan328free', $g2mlApiPlanFree);
    $userUID = g2mlApiPlanTest_user('plan328free', 'Admin');
    $saved   = $_SESSION;

    // Sign in as a global administrator, ask, then put the session back.
    $_SESSION['user_uid']  = 1;
    $_SESSION['user_role'] = 'GlobalAdmin';
    $answer                = g2ml_apiPlanAccess($userUID, 'plan328free');
    $_SESSION              = $saved;
    g2ml_clearOrgTierCache();

    // The key's owner is still judged on their own plan.
    assert_same('not_included', $answer);
});

// A plan that is switched off counts as the first active plan.
test('API plan (#328): a switched-off plan counts as the first active plan', function () use ($g2mlApiPlanPaid): void
{
    dbUpdate(
        'INSERT INTO `tblSubscriptionTiers` (`tierID`, `tierName`, `hasAPIAccess`, `sortOrder`, `isActive`) '
        . "VALUES ('plan328off', 'Off', 1, 998, 0) ON DUPLICATE KEY UPDATE `isActive` = 0",
        '',
        []
    );
    g2mlApiPlanTest_org('plan328offorg', 'plan328off');
    $userUID = g2mlApiPlanTest_user('plan328offorg', 'Admin');

    // Access is not included.
    assert_same('not_included', g2ml_apiPlanAccess($userUID, 'plan328offorg'));

    // Put the organisation back on a plan with API access.
    dbUpdate("UPDATE `tblOrganisations` SET `tierID` = ? WHERE `orgHandle` = 'plan328offorg'", 's', [$g2mlApiPlanPaid]);
});

// Every failed lookup must refuse.
test('API plan (#328): every failed lookup refuses', function () use ($g2mlApiPlanPaid): void
{
    g2mlApiPlanTest_org('plan328paid', $g2mlApiPlanPaid);
    $userUID = g2mlApiPlanTest_user('plan328paid', 'Admin');

    // An owner who cannot be found is refused.
    assert_same('check_failed', g2ml_apiPlanAccess(999999999, 'plan328paid'), 'Owner not found');

    // Make the plan lookup fail, then ask for access and try to make a key.
    $GLOBALS['g2ml_entitlements_tier_lookup_override'] = function (string $orgHandle): array|null|false
    {
        return false;
    };
    $first   = g2ml_apiPlanAccess($userUID, 'plan328paid');
    $created = g2ml_apiGenerateKey($userUID, 'plan328paid', 'No', ['urls:read'], null);

    // Make the plan lookup and then the fallback lookup fail.
    $GLOBALS['g2ml_entitlements_tier_lookup_override'] = function (string $orgHandle): array|null|false
    {
        return null;
    };
    $GLOBALS['g2ml_entitlements_fallback_lookup_override'] = function (): array|null|false
    {
        return false;
    };
    $second = g2ml_apiPlanAccess($userUID, 'plan328paid');

    // Make the fallback lookup find nothing.
    $GLOBALS['g2ml_entitlements_fallback_lookup_override'] = function (): array|null|false
    {
        return null;
    };
    $third = g2ml_apiPlanAccess($userUID, 'plan328paid');

    // Remove the stand-ins.
    unset($GLOBALS['g2ml_entitlements_tier_lookup_override'], $GLOBALS['g2ml_entitlements_fallback_lookup_override']);

    // Every failed lookup refuses, no key is made, and the message says the plan could not be checked.
    assert_same('check_failed', $first);
    assert_false($created['success']);
    assert_contains('could not check', $created['error']);
    assert_same('check_failed', $second);
    assert_same('check_failed', $third);
    assert_same(0, g2mlApiPlanTest_keyCount($userUID));
});

// With the pricing engine on, its answer counts, including a grant to one organisation, and a failure refuses.
test('API plan (#328): with the pricing engine on, its answer counts, including a grant to one organisation; a failure refuses', function () use ($g2mlApiPlanFree, $g2mlApiPlanPaid): void
{
    g2mlApiPlanTest_org('plan328free', $g2mlApiPlanFree);
    g2mlApiPlanTest_org('plan328paid', $g2mlApiPlanPaid);
    $freeUser = g2mlApiPlanTest_user('plan328free', 'Admin');
    $paidUser = g2mlApiPlanTest_user('plan328paid', 'Admin');

    // Grant the Free organisation API access as an override.
    dbUpdate(
        'INSERT INTO `tblOrgFeatureOverrides` (`orgHandle`, `featureUID`, `overrideMode`, `valueBoolean`) '
        . "SELECT 'plan328free', `featureUID`, 'grant', 1 FROM `tblFeatures` WHERE `featureSlug` = 'api.access'",
        '',
        []
    );

    // Ask with the engine off, when the grant must do nothing.
    $offGranted = g2ml_apiPlanAccess($freeUser, 'plan328free');

    // Switch the engine on and ask again for each organisation.
    $GLOBALS['g2ml_pricing_engine_enabled_cache'] = true;
    g2ml_clearOrgTierCache();
    $onGranted = g2ml_apiPlanAccess($freeUser, 'plan328free');
    $onPaid    = g2ml_apiPlanAccess($paidUser, 'plan328paid');
    $onDefault = g2ml_apiPlanAccess(g2mlApiPlanTest_user('[default]', 'User'), '[default]');

    // Make the engine fail and ask once more.
    $GLOBALS['g2ml_pricing_features_override'] = function (): array|false
    {
        return false;
    };
    $onBroken = g2ml_apiPlanAccess($paidUser, 'plan328paid');

    // Remove the stand-ins and the override, and forget cached plans.
    unset($GLOBALS['g2ml_pricing_features_override'], $GLOBALS['g2ml_pricing_engine_enabled_cache']);
    dbUpdate("DELETE FROM `tblOrgFeatureOverrides` WHERE `orgHandle` = 'plan328free'", '', []);
    g2ml_clearOrgTierCache();

    // The grant does nothing with the engine off, counts with it on, and a failure refuses.
    assert_same('not_included', $offGranted, 'The engine-only grant does nothing while the engine is off');
    assert_same('allowed', $onGranted);
    assert_same('allowed', $onPaid);
    assert_same('not_included', $onDefault);
    assert_same('check_failed', $onBroken);
});

// Over HTTP, an existing key stops working when the plan loses API access, and works again when it returns.
test('API plan (#328): over HTTP, an existing key stops working when the plan has no API access, and works again when it does', function () use ($g2mlApiPlanFree, $g2mlApiPlanPaid): void
{
    g2mlApiPlanTest_org('plan328http', $g2mlApiPlanPaid);
    $userUID = g2mlApiPlanTest_user('plan328http', 'Admin');
    $created = g2ml_apiGenerateKey($userUID, 'plan328http', 'Existing', ['urls:read', 'urls:write'], null);

    // The key works while the plan has API access.
    assert_true($created['success']);
    assert_same(200, g2mlApiPlanTest_call($created['plaintextKey'], 'ping')['status']);

    // Move the organisation to a plan without API access.
    g2mlApiPlanTest_org('plan328http', $g2mlApiPlanFree);

    // Call the API with the key, a write call and a wrong key.
    $ping   = g2mlApiPlanTest_call($created['plaintextKey'], 'ping');
    $create = g2mlApiPlanTest_call($created['plaintextKey'], 'urls', 'POST', '{"destination_url":"https://example.com/plan328"}');
    $wrong  = g2mlApiPlanTest_call($created['plaintextKey'] . 'x', 'ping');

    // The key is refused with 403 and a message that offers no upgrade; a wrong key still gets 401.
    assert_same(403, $ping['status']);
    assert_contains('does not include API access', $ping['body']['error']['message']);
    assert_false(stripos($ping['body']['error']['message'], 'upgrade') !== false);
    assert_same(403, $create['status']);
    assert_same(401, $wrong['status'], 'A wrong key still learns nothing about the plan');

    // The refused write must have made nothing.
    $links = dbSelectOne("SELECT COUNT(*) AS `total` FROM `tblShortURLs` WHERE `orgHandle` = 'plan328http'", '', []);
    assert_same(0, (int) $links['total'], 'A refused call creates nothing');

    // Count the refused calls recorded in the request log.
    $logged = dbSelectOne(
        'SELECT COUNT(*) AS `total` FROM `tblAPIRequestLog` WHERE `apiKeyUID` = ? AND `responseCode` = 403',
        'i',
        [$created['apiKeyUID']]
    );
    assert_same(2, (int) $logged['total'], 'Refused calls are in the request log');

    // Move the organisation back, and the key works again.
    g2mlApiPlanTest_org('plan328http', $g2mlApiPlanPaid);
    assert_same(200, g2mlApiPlanTest_call($created['plaintextKey'], 'ping')['status']);
});

// Over HTTP, a plan that cannot be read answers 503 with Retry-After.
test('API plan (#328): over HTTP, a plan that cannot be read answers 503 with Retry-After', function () use ($g2mlApiPlanPaid, $db): void
{
    g2mlApiPlanTest_org('plan328http', $g2mlApiPlanPaid);
    $userUID = g2mlApiPlanTest_user('plan328http', 'Admin');
    $created = g2ml_apiGenerateKey($userUID, 'plan328http', 'Broken lookup', ['urls:read'], null);
    // A daily limit of the key's own, so the rate limit does not need the plan and
    // the plan check is what answers (without one, the rate limit says 503 first, #434).
    dbUpdate('UPDATE `tblAPIKeys` SET `rateLimitOverride` = 100 WHERE `apiKeyUID` = ?', 'i', [$created['apiKeyUID']]);

    // Make the pricing engine fail for real: switch it on and hide one of the
    // tables it reads. Both are put back whatever happens.
    $setting = "UPDATE `tblSettings` SET `settingValue` = '%s' WHERE `settingID` = 'billing.pricing_engine_enabled'";

    // Switch the pricing engine on.
    assert_true($db->query(sprintf($setting, '1')) !== false);

    // Hide a table the engine reads, call the API, and always put everything back.
    try
    {
        assert_true($db->query('RENAME TABLE `tblOrgFeatureOverrides` TO `tblOrgFeatureOverrides_plan328`') !== false);
        $answer = g2mlApiPlanTest_call($created['plaintextKey'], 'ping');
    }
    finally
    {
        $db->query('RENAME TABLE `tblOrgFeatureOverrides_plan328` TO `tblOrgFeatureOverrides`');
        $db->query(sprintf($setting, '0'));
    }

    // The API must answer 503 and say the plan could not be checked.
    assert_same(503, $answer['status']);
    assert_contains('Retry-After: 60', $answer['headers']);
    assert_contains('could not check', $answer['body']['error']['message']);
});

/**
 * Run something as a signed-in global administrator, then put the session back.
 */
function g2mlApiPlanTest_asGlobalAdmin(int $userUID, string $orgHandle, callable $action): mixed
{
    dbUpdate("UPDATE `tblUsers` SET `role` = 'GlobalAdmin' WHERE `userUID` = ?", 'i', [$userUID]);

    // Make a session for the user.
    $token = bin2hex(random_bytes(32));
    dbInsert(
        'INSERT INTO `tblUserSessions` (`userUID`, `sessionToken`, `expiresAt`, `isActive`) '
        . 'VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY), 1)',
        'is',
        [$userUID, hash('sha256', $token)]
    );

    // Keep the old session and sign in as the global administrator.
    $saved                       = $_SESSION;
    $_SESSION['user_uid']        = $userUID;
    $_SESSION['session_token']   = $token;
    $_SESSION['user_role']       = 'GlobalAdmin';
    $_SESSION['user_org_handle'] = $orgHandle;

    // Run the action, and always put the session back.
    try
    {
        return $action();
    }
    finally
    {
        $_SESSION = $saved;
        g2ml_clearOrgTierCache();
    }
}

/**
 * The ownerBelongs value g2ml_apiListKeys() reports for one key.
 */
function g2mlApiPlanTest_ownerBelongs(string $orgHandle, int $apiKeyUID): int
{
    foreach (g2ml_apiListKeys($orgHandle) as $listed)
    {
        if ((int) $listed['apiKeyUID'] === $apiKeyUID)
        {
            return (int) $listed['ownerBelongs'];
        }
    }

    // The key must be in the list, so this is a test fault.
    throw new RuntimeException('Key not listed');
}

// A removed member's key is refused, and works again when they rejoin.
test('API keys (#328): a removed member\'s key is refused, and one who rejoins has it back', function () use ($g2mlApiPlanPaid): void
{
    g2mlApiPlanTest_org('plan328member', $g2mlApiPlanPaid);
    g2mlApiPlanTest_org('plan328other', $g2mlApiPlanPaid);
    $adminUID  = g2mlApiPlanTest_user('plan328member', 'Admin');
    $memberUID = g2mlApiPlanTest_user('plan328member', 'Admin');
    $created   = g2ml_apiGenerateKey($memberUID, 'plan328member', 'Member', ['urls:read'], null);
    $key       = $created['plaintextKey'];

    // The key is valid, works over HTTP, and its owner belongs to the organisation.
    assert_true(is_array(g2ml_apiVerifyKey($key)));
    assert_same(200, g2mlApiPlanTest_call($key, 'urls')['status']);
    assert_same(1, g2mlApiPlanTest_ownerBelongs('plan328member', $created['apiKeyUID']));

    // The real removal, made by a signed-in global administrator.
    $removed = g2mlApiPlanTest_asGlobalAdmin($adminUID, 'plan328member', function () use ($memberUID): array
    {
        return removeMember('plan328member', $memberUID);
    });

    // The removal must succeed, and the key then fails in every way.
    assert_true($removed['success'], 'removeMember must succeed');
    assert_same(null, g2ml_apiVerifyKey($key), 'Removed to the default organisation');
    assert_same(401, g2mlApiPlanTest_call($key, 'urls')['status']);
    assert_same(0, g2mlApiPlanTest_ownerBelongs('plan328member', $created['apiKeyUID']));

    // Joining a different organisation (what accepting an invitation does).
    dbUpdate('UPDATE `tblUsers` SET `orgHandle` = ?, `role` = ? WHERE `userUID` = ?', 'ssi', ['plan328other', 'Admin', $memberUID]);
    assert_same(401, g2mlApiPlanTest_call($key, 'urls')['status']);

    // Rejoining the original organisation brings the key back.
    dbUpdate('UPDATE `tblUsers` SET `orgHandle` = ? WHERE `userUID` = ?', 'si', ['plan328member', $memberUID]);
    assert_same(200, g2mlApiPlanTest_call($key, 'urls')['status']);
});

// A global administrator's key keeps working after they move organisation, and stops if they lose the role.
test('API keys (#328): a global administrator\'s key keeps working after they move organisation, and stops if they lose the role', function () use ($g2mlApiPlanPaid): void
{
    g2mlApiPlanTest_org('plan328member', $g2mlApiPlanPaid);
    g2mlApiPlanTest_org('plan328other', $g2mlApiPlanPaid);
    $userUID = g2mlApiPlanTest_user('plan328member', 'GlobalAdmin');
    $created = g2ml_apiGenerateKey($userUID, 'plan328member', 'Admin', ['urls:read'], null);

    // Move the administrator to another organisation.
    dbUpdate("UPDATE `tblUsers` SET `orgHandle` = 'plan328other' WHERE `userUID` = ?", 'i', [$userUID]);

    // The key still works and the owner still counts as belonging.
    assert_true(is_array(g2ml_apiVerifyKey($created['plaintextKey'])));
    assert_same(1, g2mlApiPlanTest_ownerBelongs('plan328member', $created['apiKeyUID']));

    // Take the global administrator role away.
    dbUpdate("UPDATE `tblUsers` SET `role` = 'Admin' WHERE `userUID` = ?", 'i', [$userUID]);

    // The key no longer works and the owner no longer belongs.
    assert_same(null, g2ml_apiVerifyKey($created['plaintextKey']));
    assert_same(0, g2mlApiPlanTest_ownerBelongs('plan328member', $created['apiKeyUID']));
});

// A demoted administrator's key is refused on every call, and works again when the role is restored.
test('API keys (#328, D-033): a demoted administrator\'s key is refused on every call and works again when the role is restored', function () use ($g2mlApiPlanPaid): void
{
    g2mlApiPlanTest_org('plan328role', $g2mlApiPlanPaid);
    $actingUID = g2mlApiPlanTest_user('plan328role', 'Admin');
    $memberUID = g2mlApiPlanTest_user('plan328role', 'Admin');

    // One account type only, as migration 008 left every existing user.
    dbInsert(
        "INSERT INTO `tblUserAccountTypes` (`userUID`, `orgHandle`, `accountTypeID`, `isActive`) VALUES (?, 'plan328role', 'admin', 1)",
        'i',
        [$memberUID]
    );

    // Make a key for the member.
    $created = g2ml_apiGenerateKey($memberUID, 'plan328role', 'Role', ['urls:read'], null);
    $key     = $created['plaintextKey'];

    // The key works at first.
    assert_same(200, g2mlApiPlanTest_call($key, 'urls')['status']);

    // A helper that changes the member's role through the real function.
    $change = function (string $role) use ($actingUID, $memberUID): array
    {
        return g2mlApiPlanTest_asGlobalAdmin($actingUID, 'plan328role', function () use ($memberUID, $role): array
        {
            return changeMemberRole('plan328role', $memberUID, $role);
        });
    };

    // Demote the member to User.
    assert_true($change('User')['success']);

    // The demotion must stick and the key must be refused for every call, with no new key allowed.
    $row = dbSelectOne('SELECT `role` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$memberUID]);
    assert_same('User', $row['role'], 'The demotion must stick');
    assert_same(401, g2mlApiPlanTest_call($key, 'urls')['status']);
    assert_same(401, g2mlApiPlanTest_call($key, 'ping')['status']);
    assert_false(g2ml_apiGenerateKey($memberUID, 'plan328role', 'No', ['urls:read'], null)['success'], 'No new key either');

    // Every key must show its owner as belonging but no longer an administrator.
    foreach (g2ml_apiListKeys('plan328role') as $listed)
    {
        assert_same(1, (int) $listed['ownerBelongs']);
        assert_same(0, (int) $listed['ownerIsAdmin']);
    }

    // Restore the Admin role.
    assert_true($change('Admin')['success']);

    // The role is back and the key works again.
    $row = dbSelectOne('SELECT `role` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$memberUID]);
    assert_same('Admin', $row['role']);
    assert_same(200, g2mlApiPlanTest_call($key, 'urls')['status']);
});

/**
 * Change a member's role through the real function, as a global administrator.
 */
function g2mlApiPlanTest_changeRole(string $orgHandle, int $memberUID, string $role): array
{
    $actingUID = g2mlApiPlanTest_user($orgHandle, 'Admin');

    return g2mlApiPlanTest_asGlobalAdmin($actingUID, $orgHandle, function () use ($orgHandle, $memberUID, $role): array
    {
        return changeMemberRole($orgHandle, $memberUID, $role);
    });
}

/**
 * A user's role and active account types, as "Role|type,type".
 */
function g2mlApiPlanTest_standing(int $userUID): string
{
    $row = dbSelectOne('SELECT `role` FROM `tblUsers` WHERE `userUID` = ?', 'i', [$userUID]);

    // Collect the types here.
    $types = [];

    // Add each active account type.
    foreach (dbSelect('SELECT `accountTypeID` FROM `tblUserAccountTypes` WHERE `userUID` = ? AND `isActive` = 1 ORDER BY `accountTypeID`', 'i', [$userUID]) as $type)
    {
        $types[] = $type['accountTypeID'];
    }

    return $row['role'] . '|' . implode(',', $types);
}

/**
 * Give a user an active account type.
 */
function g2mlApiPlanTest_type(int $userUID, string $orgHandle, string $accountTypeID): void
{
    dbInsert(
        'INSERT INTO `tblUserAccountTypes` (`userUID`, `orgHandle`, `accountTypeID`, `isActive`) VALUES (?, ?, ?, 1)',
        'iss',
        [$userUID, $orgHandle, $accountTypeID]
    );
}

// A global administrator who already holds a user type is refused and keeps the role.
test('changeMemberRole (#328): a global administrator who already holds a user type is refused and keeps the role', function () use ($g2mlApiPlanPaid): void
{
    g2mlApiPlanTest_org('plan328role', $g2mlApiPlanPaid);
    $memberUID = g2mlApiPlanTest_user('plan328role', 'GlobalAdmin');
    g2mlApiPlanTest_type($memberUID, '[default]', 'global-admin');
    g2mlApiPlanTest_type($memberUID, 'plan328role', 'user');

    // Try to change the role to User and then to Admin.
    foreach (['User', 'Admin'] as $role)
    {
        $result = g2mlApiPlanTest_changeRole('plan328role', $memberUID, $role);

        // Each attempt is refused with a message naming the global administrator, and nothing changes.
        assert_false($result['success']);
        assert_contains('global administrator', $result['error']);
        assert_same('GlobalAdmin|global-admin,user', g2mlApiPlanTest_standing($memberUID));
    }
});

// A demotion works when the member already holds a user type.
test('changeMemberRole (#328): a demotion works when the member already holds a user type', function () use ($g2mlApiPlanPaid): void
{
    g2mlApiPlanTest_org('plan328role', $g2mlApiPlanPaid);
    $memberUID = g2mlApiPlanTest_user('plan328role', 'Admin');
    g2mlApiPlanTest_type($memberUID, 'plan328role', 'admin');
    g2mlApiPlanTest_type($memberUID, 'plan328role', 'user');

    // The role changes and the member holds only the user type.
    assert_true(g2mlApiPlanTest_changeRole('plan328role', $memberUID, 'User')['success']);
    assert_same('User|user', g2mlApiPlanTest_standing($memberUID));
});

// When the new type cannot be given, nothing changes and the error is returned.
test('changeMemberRole (#328): if the new type cannot be given, nothing changes and the error is returned', function () use ($g2mlApiPlanPaid): void
{
    g2mlApiPlanTest_org('plan328role', $g2mlApiPlanPaid);

    foreach ([['User', 'user', 'Admin', 'admin'], ['Admin', 'admin', 'User', 'user']] as [$from, $fromType, $to, $toType])
    {
        $memberUID = g2mlApiPlanTest_user('plan328role', $from);
        g2mlApiPlanTest_type($memberUID, 'plan328role', $fromType);
        // A second type, so that the old one COULD be revoked.
        g2mlApiPlanTest_type($memberUID, '[default]', $fromType);

        // Switch the new account type off so it cannot be given.
        dbUpdate('UPDATE `tblAccountTypes` SET `isActive` = 0 WHERE `accountTypeID` = ?', 's', [$toType]);

        // Try the change, and always switch the type back on.
        try
        {
            $result = g2mlApiPlanTest_changeRole('plan328role', $memberUID, $to);
        }
        finally
        {
            dbUpdate('UPDATE `tblAccountTypes` SET `isActive` = 1 WHERE `accountTypeID` = ?', 's', [$toType]);
        }

        // The change fails with the not-found-or-inactive message and the standing is unchanged.
        assert_false($result['success'], $from . ' to ' . $to);
        assert_contains('not found or inactive', $result['error']);
        assert_same($from . '|' . $fromType . ',' . $fromType, g2mlApiPlanTest_standing($memberUID));
    }
});

// A demotion undone by another admin type is reported, not called a success.
test('changeMemberRole (#328): a demotion undone by another admin type is reported, not called a success', function () use ($g2mlApiPlanPaid): void
{
    g2mlApiPlanTest_org('plan328role', $g2mlApiPlanPaid);
    g2mlApiPlanTest_org('plan328other', $g2mlApiPlanPaid);
    $memberUID = g2mlApiPlanTest_user('plan328role', 'Admin');
    g2mlApiPlanTest_type($memberUID, 'plan328role', 'admin');
    g2mlApiPlanTest_type($memberUID, 'plan328other', 'admin');

    // The change must not report success.
    assert_false(g2mlApiPlanTest_changeRole('plan328role', $memberUID, 'User')['success']);
});

// The new words must be seeded.
test('API plan (#328): the new words are seeded', function (): void
{
    $row = dbSelectOne(
        'SELECT COUNT(*) AS `total` FROM `tblTranslations` WHERE `localeCode` = \'en-GB\' AND `translationKey` IN '
        . "('api.error_plan_check_failed', 'api.error_plan_not_included', 'apikeys.empty_next_step', 'apikeys.plan_check_heading', "
        . "'apikeys.plan_check_retry', 'apikeys.plan_contact_button', 'apikeys.plan_heading', 'apikeys.plan_links_button', "
        . "'apikeys.plan_message', 'apikeys.plan_next_step', 'apikeys.status_not_checked', 'apikeys.status_not_in_plan', 'apikeys.status_owner_left', 'help.api.s3_plan', 'apikeys.error_not_admin', 'apikeys.status_owner_not_admin', 'help.api.s3_admin')",
        '',
        []
    );

    // All 17 words must be there.
    assert_same(17, (int) $row['total']);
});
