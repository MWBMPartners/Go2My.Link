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
 * 🧪 Integration tests — the sign-in CAPTCHA and the home page link limit
 *    count every visitor (#332)
 * ============================================================================
 *
 * Both controls used to count rows in the activity log, which is not written
 * for a visitor sending Do Not Track or Global Privacy Control, or when the
 * setting analytics.log_activity is off. These tests send REAL requests to the
 * real sign-in page and the real link-creation address, over HTTP.
 *
 * Uses the copy of the site and the web servers made by debug_access_test.php
 * (the g2mlDebugTest_* helpers). The runner loads every test file before
 * running any test, so they are available here. Every request therefore comes
 * from 127.0.0.1.
 *
 * Not covered: the CAPTCHA widget in a browser, and the checking of its answer.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #332
 * ============================================================================
 */

declare(strict_types=1);

if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

$g2mlLimitsTestDefaults = [
    'DB_HOST' => '127.0.0.1',
    'DB_PORT' => '3306',
    'DB_USER' => 'root',
    'DB_PASS' => '',
    'DB_NAME' => 'mwtools_Go2MyLink',
];

foreach ($g2mlLimitsTestDefaults as $g2mlLimitsTestConstant => $g2mlLimitsTestDefault)
{
    if (!defined($g2mlLimitsTestConstant))
    {
        $g2mlLimitsTestValue = getenv('G2ML_TEST_' . $g2mlLimitsTestConstant);

        if ($g2mlLimitsTestValue === false || $g2mlLimitsTestValue === '')
        {
            $g2mlLimitsTestValue = $g2mlLimitsTestDefault;
        }

        if ($g2mlLimitsTestConstant === 'DB_PORT')
        {
            $g2mlLimitsTestValue = (int) $g2mlLimitsTestValue;
        }

        define($g2mlLimitsTestConstant, $g2mlLimitsTestValue);
    }
}

if (!defined('DB_CHARSET'))
{
    define('DB_CHARSET', 'utf8mb4');
}

if (!defined('ENCRYPTION_KEY_SECONDARY'))
{
    define('ENCRYPTION_KEY_SECONDARY', str_repeat('9f8e7d6c', 8));
}

foreach (['db_connect', 'db_query', 'security', 'form_rate_limit'] as $g2mlLimitsTestFile)
{
    require_once dirname(__DIR__, 2) . '/web/_functions/' . $g2mlLimitsTestFile . '.php';
}

/**
 * Run one statement and return all its rows (an empty list for a write).
 *
 * @return array<int, array<string, mixed>>
 */
function g2mlLimitsTest_query(mysqli $db, string $sql, array $params = []): array
{
    $statement = $db->prepare($sql);

    if ($statement === false || $statement->execute($params) === false)
    {
        throw new RuntimeException('Query failed: ' . $sql . ' | ' . $db->error);
    }

    $result = $statement->get_result();
    $rows   = [];

    if ($result !== false)
    {
        $rows = $result->fetch_all(MYSQLI_ASSOC);
    }

    $statement->close();

    return $rows;
}

/**
 * Give one setting a value for the length of a test. Returns a function that
 * puts things back as they were.
 */
function g2mlLimitsTest_setting(mysqli $db, string $settingID, string $value, string $dataType): callable
{
    $rows = g2mlLimitsTest_query($db, 'SELECT `settingScope`, `settingValue` FROM `tblSettings` WHERE `settingID` = ?', [$settingID]);

    if (count($rows) === 0)
    {
        g2mlLimitsTest_query(
            $db,
            "INSERT INTO `tblSettings` (`settingID`, `settingScope`, `settingScopeRef`, `settingValue`, `settingDefault`, `settingDescription`, `settingDataType`, `isSensitive`, `isEditable`)
             VALUES (?, 'System', NULL, ?, '', 'test', ?, 0, 1)",
            [$settingID, $value, $dataType]
        );

        return function () use ($db, $settingID): void
        {
            g2mlLimitsTest_query($db, 'DELETE FROM `tblSettings` WHERE `settingID` = ?', [$settingID]);
        };
    }

    g2mlLimitsTest_query($db, 'UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingID` = ?', [$value, $settingID]);

    return function () use ($db, $settingID, $rows): void
    {
        foreach ($rows as $row)
        {
            g2mlLimitsTest_query(
                $db,
                'UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingID` = ? AND `settingScope` = ?',
                [$row['settingValue'], $settingID, $row['settingScope']]
            );
        }
    };
}

function g2mlLimitsTest_keys(mysqli $db): callable
{
    $site   = g2mlLimitsTest_setting($db, 'captcha.turnstile_site_key', 'test-site-key-332', 'string');
    $secret = g2mlLimitsTest_setting($db, 'captcha.turnstile_secret_key', 'test-secret-332', 'string');

    return function () use ($site, $secret): void
    {
        $secret();
        $site();
    };
}

/**
 * Forget everything counted against the test servers' visitor (127.0.0.1).
 */
function g2mlLimitsTest_clear(mysqli $db): void
{
    g2mlLimitsTest_query($db, "DELETE FROM `tblActivityLog` WHERE `ipAddress` = '127.0.0.1' AND `logAction` IN ('login', 'create_link')");

    // The same keyed hash the web server makes for 127.0.0.1.
    $ipHash = hash_hmac('sha256', '127.0.0.1', str_repeat('9f8e7d6c', 8) . '|form-attempt');

    g2mlLimitsTest_query($db, 'DELETE FROM `tblFormAttempts` WHERE `ipHash` = ?', [$ipHash]);
}

/**
 * Send one request to the main site.
 *
 * @param  array<int, string>         $headers Extra header lines.
 * @param  array<string, string>|null $post    Form fields; null for a GET.
 * @return array{status: int, headers: array<int, string>, body: string}
 */
function g2mlLimitsTest_request(string $path, string $sessionID, array $headers = [], ?array $post = null): array
{
    $site = g2mlDebugTest_site();

    $lines = array_merge(['Host: go2my.link'], $headers);

    if ($sessionID !== '')
    {
        $lines[] = 'Cookie: G2ML_SESSION=' . $sessionID;
    }

    $options = [
        'method'          => 'GET',
        'ignore_errors'   => true,
        'follow_location' => 0,
        'timeout'         => 30,
    ];

    if ($post !== null)
    {
        $options['method']  = 'POST';
        $options['content'] = http_build_query($post);
        $lines[]            = 'Content-Type: application/x-www-form-urlencoded';
    }

    $options['header'] = implode("\r\n", $lines) . "\r\n";

    $stream = fopen('http://127.0.0.1:' . $site['ports']['main'] . $path, 'r', false, stream_context_create(['http' => $options]));

    if ($stream === false)
    {
        throw new RuntimeException('No answer for ' . $path);
    }

    $meta = stream_get_meta_data($stream);
    $body = (string) stream_get_contents($stream);
    fclose($stream);

    preg_match('/ (\d{3})/', (string) $meta['wrapper_data'][0], $matches);

    return ['status' => (int) $matches[1], 'headers' => $meta['wrapper_data'], 'body' => $body];
}

/**
 * Open a page as a new visitor and return the session ID and the form token.
 *
 * @return array{session: string, token: string, body: string}
 */
function g2mlLimitsTest_open(string $path, array $headers = [], string $sessionID = ''): array
{
    $response = g2mlLimitsTest_request($path, $sessionID, $headers);

    foreach ($response['headers'] as $line)
    {
        if (preg_match('/^Set-Cookie:\s*G2ML_SESSION=([^;]+)/i', $line, $matches))
        {
            $sessionID = $matches[1];
        }
    }

    if (!preg_match('/name="_csrf_token"\s+value="([^"]+)"/', $response['body'], $matches))
    {
        throw new RuntimeException('No form token on ' . $path . ' (status ' . $response['status'] . ')');
    }

    return ['session' => $sessionID, 'token' => $matches[1], 'body' => $response['body']];
}

/**
 * Ask the home page's link form to shorten an address.
 */
function g2mlLimitsTest_shorten(array $headers, string $longURL = 'https://example.com/limit332'): int
{
    $page = g2mlLimitsTest_open('/index.php', $headers);

    $response = g2mlLimitsTest_request(
        '/api/create/index.php',
        $page['session'],
        array_merge($headers, ['X-Requested-With: XMLHttpRequest']),
        ['_csrf_token' => $page['token'], 'longURL' => $longURL]
    );

    return $response['status'];
}

/**
 * Submit the sign-in form once and return the response.
 */
function g2mlLimitsTest_signIn(array $headers, string $email, string $password): array
{
    $page = g2mlLimitsTest_open('/index.php?route=login', $headers);

    return g2mlLimitsTest_request(
        '/index.php?route=login',
        $page['session'],
        $headers,
        ['_csrf_token' => $page['token'], 'email' => $email, 'password' => $password]
    );
}

function g2mlLimitsTest_hasCaptcha(string $body): bool
{
    return str_contains($body, 'class="cf-turnstile');
}

/**
 * The ways a visitor's actions are kept out of the activity log.
 *
 * @return array<string, array{headers: array<int, string>, logging: string}>
 */
function g2mlLimitsTest_unloggedVisitors(): array
{
    return [
        'Do Not Track'                => ['headers' => ['DNT: 1'], 'logging' => '1'],
        'Global Privacy Control'      => ['headers' => ['Sec-GPC: 1'], 'logging' => '1'],
        'activity logging switched off' => ['headers' => [], 'logging' => '0'],
        'a visitor who is logged'     => ['headers' => [], 'logging' => '1'],
    ];
}

foreach (g2mlLimitsTest_unloggedVisitors() as $g2mlLimitsTestName => $g2mlLimitsTestVisitor)
{
    test('home page link limit (#332): applies with ' . $g2mlLimitsTestName, function () use ($db, $g2mlLimitsTestVisitor): void
    {
        g2mlLimitsTest_clear($db);
        $restore = [
            g2mlLimitsTest_setting($db, 'ratelimit.anonymous_per_hour', '2', 'integer'),
            g2mlLimitsTest_setting($db, 'analytics.log_activity', $g2mlLimitsTestVisitor['logging'], 'boolean'),
        ];

        try
        {
            assert_same(201, g2mlLimitsTest_shorten($g2mlLimitsTestVisitor['headers']), 'First link');
            assert_same(201, g2mlLimitsTest_shorten($g2mlLimitsTestVisitor['headers']), 'Second link');
            assert_same(429, g2mlLimitsTest_shorten($g2mlLimitsTestVisitor['headers']), 'The third link is over the limit of 2');
        }
        finally
        {
            foreach ($restore as $undo)
            {
                $undo();
            }

            g2mlLimitsTest_clear($db);
        }
    });

    test('sign-in CAPTCHA (#332): is asked for after 3 failures with ' . $g2mlLimitsTestName, function () use ($db, $g2mlLimitsTestVisitor): void
    {
        g2mlLimitsTest_clear($db);
        $restore = [
            g2mlLimitsTest_keys($db),
            g2mlLimitsTest_setting($db, 'auth.login_captcha_threshold', '3', 'integer'),
            g2mlLimitsTest_setting($db, 'analytics.log_activity', $g2mlLimitsTestVisitor['logging'], 'boolean'),
        ];
        $headers = $g2mlLimitsTestVisitor['headers'];

        try
        {
            // An address with no account: these must count too.
            $first = g2mlLimitsTest_signIn($headers, 'nobody332@example.test', 'wrong-password');
            assert_false(g2mlLimitsTest_hasCaptcha($first['body']), 'Not after 1 failure');

            $second = g2mlLimitsTest_signIn($headers, 'nobody332@example.test', 'wrong-password');
            assert_false(g2mlLimitsTest_hasCaptcha($second['body']), 'Not after 2 failures');

            $third = g2mlLimitsTest_signIn($headers, 'nobody332@example.test', 'wrong-password');
            assert_true(g2mlLimitsTest_hasCaptcha($third['body']), 'The page answering the 3rd failure shows the CAPTCHA');

            $next = g2mlLimitsTest_open('/index.php?route=login', $headers);
            assert_true(g2mlLimitsTest_hasCaptcha($next['body']), 'A newly opened sign-in page shows the CAPTCHA');
        }
        finally
        {
            foreach ($restore as $undo)
            {
                $undo();
            }

            g2mlLimitsTest_clear($db);
        }
    });
}

test('home page link limit (#332): the daily limit applies to a Do Not Track visitor', function () use ($db): void
{
    g2mlLimitsTest_clear($db);
    $restore = g2mlLimitsTest_setting($db, 'ratelimit.anonymous_per_day', '1', 'integer');

    try
    {
        assert_same(201, g2mlLimitsTest_shorten(['DNT: 1']), 'First link');

        // Move it out of the last hour, still inside the last day.
        g2mlLimitsTest_query($db, "UPDATE `tblFormAttempts` SET `createdAt` = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 HOUR) WHERE `formKey` = 'anonymous_link'");

        assert_same(429, g2mlLimitsTest_shorten(['DNT: 1']), 'The day\'s one link is used');
    }
    finally
    {
        $restore();
        g2mlLimitsTest_clear($db);
    }
});

test('home page link limit (#332): a refused address does not use up the allowance, and only a hash is stored', function () use ($db): void
{
    g2mlLimitsTest_clear($db);
    $restore = g2mlLimitsTest_setting($db, 'ratelimit.anonymous_per_hour', '1', 'integer');

    try
    {
        assert_same(422, g2mlLimitsTest_shorten(['DNT: 1'], 'not an address'), 'Refused address');
        assert_same(422, g2mlLimitsTest_shorten(['DNT: 1'], ''), 'Empty address');
        assert_same(201, g2mlLimitsTest_shorten(['DNT: 1']), 'The one place is still free');
        assert_same(429, g2mlLimitsTest_shorten(['DNT: 1']), 'Now it is used');

        $rows = g2mlLimitsTest_query($db, "SELECT * FROM `tblFormAttempts` WHERE `formKey` = 'anonymous_link'");

        assert_same(1, count($rows), 'One row, for the one link made');
        assert_same(['attemptUID', 'formKey', 'ipHash', 'createdAt'], array_keys($rows[0]), 'Nothing else is stored');
        assert_same(64, strlen($rows[0]['ipHash']), 'A hash, not an address');

        $logged = g2mlLimitsTest_query($db, "SELECT `logUID` FROM `tblActivityLog` WHERE `ipAddress` = '127.0.0.1' AND `logAction` = 'create_link'");

        assert_same(0, count($logged), 'Do Not Track is still respected by the activity log');
    }
    finally
    {
        $restore();
        g2mlLimitsTest_clear($db);
    }
});

test('sign-in CAPTCHA (#332): a successful sign-in is not counted, and nothing is stored without a CAPTCHA key', function () use ($db): void
{
    g2mlLimitsTest_clear($db);

    $marker = 'lim332' . bin2hex(random_bytes(6));
    $email  = $marker . '@example.test';
    $count  = "SELECT `attemptUID` FROM `tblFormAttempts` WHERE `formKey` = 'login_failure'";

    g2mlLimitsTest_query(
        $db,
        "INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `firstName`, `lastName`, `role`, `isActive`, `isSuspended`, `emailVerified`, `termsAcceptedAt`)
         VALUES ('[default]', ?, ?, ?, 'Limit', 'Tester', 'User', 1, 0, 1, NOW())",
        [$marker, $email, g2ml_hashPassword('Right-password-332!')]
    );

    $restore = null;

    try
    {
        $withoutKey = g2mlLimitsTest_setting($db, 'captcha.turnstile_site_key', '', 'string');

        try
        {
            g2mlLimitsTest_signIn(['DNT: 1'], $email, 'wrong-password');
            assert_same(0, count(g2mlLimitsTest_query($db, $count)), 'No CAPTCHA set up, so no record is kept');
        }
        finally
        {
            $withoutKey();
        }

        $restore = g2mlLimitsTest_keys($db);

        $success = g2mlLimitsTest_signIn(['DNT: 1'], $email, 'Right-password-332!');
        assert_same(302, $success['status'], 'Signed in');
        assert_same(0, count(g2mlLimitsTest_query($db, $count)), 'A successful sign-in leaves no record');

        g2mlLimitsTest_signIn(['DNT: 1'], $email, 'wrong-password');
        assert_same(1, count(g2mlLimitsTest_query($db, $count)), 'A wrong password is recorded');
    }
    finally
    {
        if ($restore !== null)
        {
            $restore();
        }

        g2mlLimitsTest_query($db, 'DELETE FROM `tblUsers` WHERE `email` = ?', [$email]);
        g2mlLimitsTest_clear($db);
    }
});

test('attempt records unavailable (#332): the link form refuses, and sign-in asks for the CAPTCHA', function () use ($db): void
{

    g2mlLimitsTest_query($db, 'RENAME TABLE `tblFormAttempts` TO `tblFormAttempts_332`');

    try
    {
        assert_same(503, g2mlLimitsTest_shorten([]), 'The link form fails closed');
        $restore = g2mlLimitsTest_keys($db);

        $page = g2mlLimitsTest_open('/index.php?route=login');
        assert_true(g2mlLimitsTest_hasCaptcha($page['body']), 'The sign-in page asks for the CAPTCHA');
    }
    finally
    {
        g2mlLimitsTest_query($db, 'RENAME TABLE `tblFormAttempts_332` TO `tblFormAttempts`');
        $restore();
        g2mlLimitsTest_clear($db);
    }
});

test('sign-in count (#332): attempts still being checked count, so a burst cannot all skip the CAPTCHA', function () use ($db): void
{
    $_SERVER['REMOTE_ADDR'] = '203.0.113.232';
    $attempts               = [];

    try
    {
        for ($number = 1; $number <= 3; $number++)
        {
            $attempt = g2ml_loginAttemptReserve(3);
            assert_false($attempt['captchaRequired'], 'Attempt ' . $number . ' needs no CAPTCHA');
            $attempts[] = $attempt['attemptUID'];
        }

        $fourth     = g2ml_loginAttemptReserve(3);
        $attempts[] = $fourth['attemptUID'];

        assert_true($fourth['captchaRequired'], 'The 4th, started before any has finished, needs it');

        // Two that turn out not to be failures are handed back.
        g2ml_formRateLimitRelease($attempts[2]);
        g2ml_formRateLimitRelease($attempts[3]);

        assert_false(g2ml_loginCaptchaRequired(3), 'Two failures are left');
        assert_true(g2ml_loginCaptchaRequired(2), 'And they are counted');
        assert_true(g2ml_loginCaptchaRequired(0), 'A threshold of 0 always asks');
    }
    finally
    {
        foreach ($attempts as $attemptUID)
        {
            g2ml_formRateLimitRelease($attemptUID);
        }
    }
});

test('sign-in count (#332): without the database lock the CAPTCHA is asked for', function () use ($db): void
{
    $_SERVER['REMOTE_ADDR'] = '203.0.113.233';
    $ipHash                 = g2ml_formRateLimitIpHash();
    $lockName               = 'g2ml_form_' . substr(hash('sha256', 'login_failure|' . $ipHash), 0, 40);

    g2mlLimitsTest_query($db, 'SELECT GET_LOCK(?, 1)', [$lockName]);

    try
    {
        $attempt = g2ml_loginAttemptReserve(3);

        assert_true($attempt['captchaRequired'], 'Asked for when the count cannot be taken safely');
        assert_same(null, $attempt['attemptUID'], 'Nothing recorded');
    }
    finally
    {
        g2mlLimitsTest_query($db, 'SELECT RELEASE_LOCK(?)', [$lockName]);
    }
});
