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
 * 🧪 Integration tests — the CAPTCHA on every form that shows one (#334)
 * ============================================================================
 *
 * Sends real requests to the sign-up, sign-in, forgot-password, contact and
 * home page link forms, with CAPTCHA keys set, and checks that a form with no
 * answer, a wrong answer or an unreachable provider is refused, and that the
 * browser security policy names the provider only on pages that show the box.
 *
 * THE PROVIDER IS A STUB. No request leaves this machine: the credentials file
 * of the temporary copy of the site sets $GLOBALS['g2ml_captcha_transport'].
 * The stub accepts the answer "good-answer" and rejects every other one. While
 * the file captcha_down exists it behaves like a provider that cannot be
 * reached.
 *
 * Uses the copy of the site and the web server made by debug_access_test.php
 * (the g2mlDebugTest_* helpers).
 *
 * Not covered: the .htaccess files (the built-in server does not read them),
 * and the real Cloudflare and Google services.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.0.0 — Launch (#334)
 * ============================================================================
 */

declare(strict_types=1);

if (!isset($db) || !($db instanceof mysqli))
{
    return;
}

/**
 * Run one statement, failing loudly.
 *
 * @param array<int, string|int> $values
 */
function g2mlCaptchaTest_run(mysqli $db, string $sql, array $values = array()): void
{
    $statement = $db->prepare($sql);

    if ($statement === false)
    {
        throw new RuntimeException('Could not prepare: ' . $db->error);
    }

    if (count($values) > 0)
    {
        $statement->bind_param(str_repeat('s', count($values)), ...$values);
    }

    if ($statement->execute() === false)
    {
        throw new RuntimeException('Could not run: ' . $statement->error);
    }

    $statement->close();
}

function g2mlCaptchaTest_count(mysqli $db, string $sql, string $value): int
{
    $statement = $db->prepare($sql);
    $statement->bind_param('s', $value);
    $statement->execute();
    $row = $statement->get_result()->fetch_row();
    $statement->close();

    return (int) $row[0];
}

/**
 * Set the four CAPTCHA key settings.
 *
 * @param array<string, string> $keys  Setting name after "captcha." => value
 */
function g2mlCaptchaTest_keys(mysqli $db, array $keys): void
{
    foreach (array('turnstile_site_key', 'turnstile_secret_key', 'recaptcha_site_key', 'recaptcha_secret_key') as $name)
    {
        g2mlCaptchaTest_run(
            $db,
            "UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingID` = ? AND `settingScope` = 'System'",
            array($keys[$name] ?? '', 'captcha.' . $name)
        );
    }
}

/**
 * Forget earlier attempts from this machine, so no limit gets in the way.
 */
function g2mlCaptchaTest_forgetAttempts(mysqli $db): void
{
    g2mlCaptchaTest_run($db, 'DELETE FROM `tblFormAttempts`');
    g2mlCaptchaTest_run($db, "DELETE FROM `tblActivityLog` WHERE `ipAddress` = '127.0.0.1'");
}

/**
 * Where the stub provider writes what it was asked.
 */
function g2mlCaptchaTest_file(string $name): string
{
    return dirname(g2mlDebugTest_site()['web']) . '/' . $name;
}

/**
 * @return array<int, string>  One "address<tab>answer" line per question asked
 */
function g2mlCaptchaTest_asked(): array
{
    $log = g2mlCaptchaTest_file('captcha_asked');

    if (!is_file($log))
    {
        return array();
    }

    return array_values(array_filter(explode("\n", (string) file_get_contents($log))));
}

/**
 * Run a test body with the stub provider and the given keys, then put
 * everything back.
 *
 * @param array<string, string> $keys
 */
function g2mlCaptchaTest_with(mysqli $db, array $keys, callable $body): void
{
    $site     = g2mlDebugTest_site();
    $database = getenv('G2ML_TEST_DB_HOST');

    if ($database === false || $database === '')
    {
        $database = '127.0.0.1';
    }

    $stub = "\$GLOBALS['g2ml_captcha_transport'] = function (string \$url, string \$body) {\n"
        . "    parse_str(\$body, \$fields);\n"
        . "    file_put_contents(" . var_export(g2mlCaptchaTest_file('captcha_asked'), true) . ", \$url . \"\\t\" . \$fields['response'] . \"\\n\", FILE_APPEND);\n"
        . "    if (is_file(" . var_export(g2mlCaptchaTest_file('captcha_down'), true) . ")) { return false; }\n"
        . "    if (\$fields['secret'] === 'wrong-secret') { return json_encode(['success' => false, 'error-codes' => ['invalid-input-secret']]); }\n"
        . "    return json_encode(['success' => \$fields['response'] === 'good-answer']);\n"
        . "};\n";

    try
    {
        g2mlDebugTest_credentials($site['web'], $database, $stub);
        g2mlCaptchaTest_keys($db, $keys);
        g2mlCaptchaTest_forgetAttempts($db);

        $body();
    }
    finally
    {
        foreach (array('captcha_asked', 'captcha_down') as $name)
        {
            if (is_file(g2mlCaptchaTest_file($name)))
            {
                unlink(g2mlCaptchaTest_file($name));
            }
        }

        g2mlCaptchaTest_keys($db, array());
        g2mlCaptchaTest_forgetAttempts($db);
        g2mlDebugTest_credentials($site['web'], $database);
    }
}

/**
 * Open a page as one visitor, then post its form with that visitor's cookie
 * and form token.
 *
 * @param  array<string, string> $fields
 * @return array{status: string, headers: string, body: string}
 */
function g2mlCaptchaTest_submit(string $page, string $target, array $fields, bool $script = false): array
{
    $sessionID = 'captcha334' . bin2hex(random_bytes(8));
    $first     = g2mlDebugTest_get('main', 'go2my.link', $page, $sessionID);

    // The server may replace an unknown session number with its own.
    if (preg_match('/^Set-Cookie: [^=;]+=([A-Za-z0-9,-]+)/mi', $first['headers'], $cookie) === 1)
    {
        $sessionID = $cookie[1];
    }

    if (preg_match('/name="_csrf_token" value="([^"]+)"/', $first['body'], $token) !== 1)
    {
        throw new RuntimeException('No form token on ' . $page);
    }

    // The form used by the target (the cookie banner has tokens of its own).
    $formAction = array(
        '/index.php?route=login'           => 'id="login-form"',
        '/index.php?route=register'        => 'id="register-form"',
        '/index.php?route=forgot-password' => 'id="forgot-password-form"',
        '/index.php?route=contact'         => 'id="contact-form"',
        '/index.php?route=home'            => 'id="shorten-form"',
    );
    $start = strpos($first['body'], $formAction[$page]);

    if ($start === false || preg_match('/name="_csrf_token" value="([^"]+)"/', $first['body'], $token, 0, $start) !== 1)
    {
        throw new RuntimeException('Could not find the form on ' . $page);
    }

    $fields['_csrf_token'] = $token[1];

    $headers = "Host: go2my.link\r\n"
        . "Content-Type: application/x-www-form-urlencoded\r\n"
        . 'Cookie: ' . g2ml_sessionCookieName(g2ml_environmentForHost('go2my.link')) . '=' . $sessionID . "\r\n";

    if ($script)
    {
        $headers .= "X-Requested-With: XMLHttpRequest\r\n";
    }

    $context = stream_context_create(array('http' => array(
        'method'          => 'POST',
        'header'          => $headers,
        'content'         => http_build_query($fields),
        'ignore_errors'   => true,
        'follow_location' => 0,
        'timeout'         => 30,
    )));

    $stream = fopen('http://127.0.0.1:' . g2mlDebugTest_site()['ports']['main'] . $target, 'r', false, $context);
    $meta   = stream_get_meta_data($stream);
    $body   = (string) stream_get_contents($stream);
    fclose($stream);

    return array(
        'status'  => (string) $meta['wrapper_data'][0],
        'headers' => implode("\n", $meta['wrapper_data']),
        'body'    => $body,
    );
}

/**
 * A verified user with a known password. Removed when the run ends.
 */
function g2mlCaptchaTest_user(mysqli $db): string
{
    $marker = 'captcha334' . bin2hex(random_bytes(6));
    $email  = $marker . '@captcha334.test';
    $hash   = password_hash('Right-Password-334!', PASSWORD_ARGON2ID);

    g2mlCaptchaTest_run(
        $db,
        "INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `firstName`, `lastName`, `role`, `isActive`, `emailVerified`, `termsAcceptedAt`) "
        . "VALUES ('[default]', ?, ?, ?, 'Captcha', 'Tester', 'User', 1, 1, NOW())",
        array($marker, $email, $hash)
    );

    return $email;
}

function g2mlCaptchaTest_removeUsers(mysqli $db): void
{
    g2mlCaptchaTest_run($db, "DELETE FROM `tblUsers` WHERE `email` LIKE '%@captcha334.test'");
}

/**
 * Three wrong passwords, after which the sign-in page asks for the CAPTCHA.
 */
function g2mlCaptchaTest_failThreeTimes(string $email): void
{
    for ($i = 0; $i < 3; $i++)
    {
        $response = g2mlCaptchaTest_submit('/index.php?route=login', '/index.php?route=login', array(
            'email'    => $email,
            'password' => 'wrong',
        ));
        assert_contains('Invalid email or password', $response['body']);
    }
}

$g2mlCaptchaTurnstile = array('turnstile_site_key' => 'site-t', 'turnstile_secret_key' => 'secret-t');
$g2mlCaptchaRecaptcha = array('recaptcha_site_key' => 'site-r', 'recaptcha_secret_key' => 'secret-r');

foreach (array('cf-turnstile-response' => $g2mlCaptchaTurnstile, 'g-recaptcha-response' => $g2mlCaptchaRecaptcha) as $field => $keys)
{
    test('captcha (#334): sign-in after three failures needs a right answer (' . $field . ')', function () use ($db, $field, $keys): void
    {
        g2mlCaptchaTest_with($db, $keys, function () use ($db, $field): void
        {
            try
            {
                $email = g2mlCaptchaTest_user($db);
                g2mlCaptchaTest_failThreeTimes($email);

                $right = array('email' => $email, 'password' => 'Right-Password-334!');

                foreach (array('no answer' => array(), 'wrong answer' => array($field => 'bad-answer')) as $label => $extra)
                {
                    $response = g2mlCaptchaTest_submit('/index.php?route=login', '/index.php?route=login', $right + $extra);
                    assert_contains('200', $response['status'], $label . ' signed in');
                    assert_contains('CAPTCHA verification failed', $response['body'], $label);
                }

                touch(g2mlCaptchaTest_file('captcha_down'));
                $response = g2mlCaptchaTest_submit('/index.php?route=login', '/index.php?route=login', $right + array($field => 'good-answer'));
                assert_contains('200', $response['status'], 'signed in while the provider was unreachable');
                assert_contains('We could not check the CAPTCHA', $response['body']);
                unlink(g2mlCaptchaTest_file('captcha_down'));

                $response = g2mlCaptchaTest_submit('/index.php?route=login', '/index.php?route=login', $right + array($field => 'good-answer'));
                assert_contains('302', $response['status'], 'a right answer and password must sign in');
            }
            finally
            {
                g2mlCaptchaTest_removeUsers($db);
            }
        });
    });

    test('captcha (#334): forgot password needs a right answer (' . $field . ')', function () use ($db, $field, $keys): void
    {
        g2mlCaptchaTest_with($db, $keys, function () use ($field): void
        {
            $page = '/index.php?route=forgot-password';
            $base = array('email' => 'nobody@captcha334.test');

            foreach (array('no answer' => array(), 'wrong answer' => array($field => 'bad-answer')) as $label => $extra)
            {
                $response = g2mlCaptchaTest_submit($page, $page, $base + $extra);
                assert_contains('CAPTCHA verification failed', $response['body'], $label);
            }

            touch(g2mlCaptchaTest_file('captcha_down'));
            $response = g2mlCaptchaTest_submit($page, $page, $base + array($field => 'good-answer'));
            assert_contains('We could not check the CAPTCHA', $response['body']);
            unlink(g2mlCaptchaTest_file('captcha_down'));

            $response = g2mlCaptchaTest_submit($page, $page, $base + array($field => 'good-answer'));
            assert_contains('alert-success', $response['body']);
        });
    });

    test('captcha (#334): sign-up needs a right answer (' . $field . ')', function () use ($db, $field, $keys): void
    {
        g2mlCaptchaTest_with($db, $keys, function () use ($db, $field): void
        {
            try
            {
                $page  = '/index.php?route=register';
                $email = 'new' . bin2hex(random_bytes(4)) . '@captcha334.test';
                $base  = array(
                    'first_name'       => 'Captcha',
                    'last_name'        => 'Tester',
                    'email'            => $email,
                    'password'         => 'Right-Password-334!',
                    'confirm_password' => 'Right-Password-334!',
                    'accept_terms'     => '1',
                    'confirm_age'      => '1',
                );
                $sql = 'SELECT COUNT(*) FROM `tblUsers` WHERE `email` = ?';

                foreach (array('no answer' => array(), 'wrong answer' => array($field => 'bad-answer')) as $label => $extra)
                {
                    $response = g2mlCaptchaTest_submit($page, $page, $base + $extra);
                    assert_contains('CAPTCHA verification failed', $response['body'], $label);
                }

                touch(g2mlCaptchaTest_file('captcha_down'));
                $response = g2mlCaptchaTest_submit($page, $page, $base + array($field => 'good-answer'));
                assert_contains('We could not check the CAPTCHA', $response['body']);
                unlink(g2mlCaptchaTest_file('captcha_down'));
                assert_same(0, g2mlCaptchaTest_count($db, $sql, $email), 'an account was made');

                g2mlCaptchaTest_submit($page, $page, $base + array($field => 'good-answer'));
                assert_same(1, g2mlCaptchaTest_count($db, $sql, $email), 'a right answer must sign up');
            }
            finally
            {
                g2mlCaptchaTest_removeUsers($db);
            }
        });
    });

    test('captcha (#334): the contact form needs a right answer (' . $field . ')', function () use ($db, $field, $keys): void
    {
        g2mlCaptchaTest_with($db, $keys, function () use ($field): void
        {
            $page = '/index.php?route=contact';
            // The message is left empty, so no email is ever sent: a form that
            // passes the CAPTCHA stops at "fill in all required fields".
            $base = array('contact_name' => 'Captcha', 'contact_email' => 'a@captcha334.test', 'contact_message' => '');

            foreach (array('no answer' => array(), 'wrong answer' => array($field => 'bad-answer')) as $label => $extra)
            {
                $response = g2mlCaptchaTest_submit($page, $page, $base + $extra);
                assert_contains('CAPTCHA verification failed', $response['body'], $label);
            }

            touch(g2mlCaptchaTest_file('captcha_down'));
            $response = g2mlCaptchaTest_submit($page, $page, $base + array($field => 'good-answer'));
            assert_contains('We could not check the CAPTCHA', $response['body']);
            unlink(g2mlCaptchaTest_file('captcha_down'));

            $response = g2mlCaptchaTest_submit($page, $page, $base + array($field => 'good-answer'));
            assert_contains('required fields', $response['body']);
        });
    });

    test('captcha (#334): the home page link form needs a right answer (' . $field . ')', function () use ($db, $field, $keys): void
    {
        g2mlCaptchaTest_with($db, $keys, function () use ($field): void
        {
            // No web address is sent, so no link is made: a request that passes
            // the CAPTCHA stops at "Please enter a URL".
            $page   = '/index.php?route=home';
            $target = '/api/create/index.php';

            $response = g2mlCaptchaTest_submit($page, $target, array('longURL' => ''), true);
            assert_contains('422', $response['status']);
            assert_contains('Please complete the CAPTCHA', $response['body']);

            $response = g2mlCaptchaTest_submit($page, $target, array('longURL' => '', $field => 'bad-answer'), true);
            assert_contains('403', $response['status']);
            assert_contains('CAPTCHA verification failed', $response['body']);

            touch(g2mlCaptchaTest_file('captcha_down'));
            $response = g2mlCaptchaTest_submit($page, $target, array('longURL' => '', $field => 'good-answer'), true);
            assert_contains('503', $response['status']);
            assert_contains('We could not check the CAPTCHA', $response['body']);
            unlink(g2mlCaptchaTest_file('captcha_down'));

            $response = g2mlCaptchaTest_submit($page, $target, array('longURL' => '', $field => 'good-answer'), true);
            assert_contains('Please enter a URL', $response['body']);
        });
    });
}

test('captcha (#334): a half-filled pair of keys refuses instead of letting everyone through', function () use ($db): void
{
    foreach (array('turnstile_site_key', 'turnstile_secret_key', 'recaptcha_site_key', 'recaptcha_secret_key') as $only)
    {
        g2mlCaptchaTest_with($db, array($only => 'half'), function () use ($only): void
        {
            $field = 'cf-turnstile-response';

            if (strpos($only, 'recaptcha') === 0)
            {
                $field = 'g-recaptcha-response';
            }

            foreach (array('forgot-password', 'register', 'contact') as $route)
            {
                $page     = '/index.php?route=' . $route;
                $response = g2mlCaptchaTest_submit($page, $page, array('email' => 'x@captcha334.test', $field => 'good-answer'));
                assert_contains('We could not check the CAPTCHA', $response['body'], $only . ' ' . $route);
            }

            $response = g2mlCaptchaTest_submit('/index.php?route=home', '/api/create/index.php', array('longURL' => '', $field => 'good-answer'), true);
            assert_contains('503', $response['status'], $only);
            assert_same(array(), g2mlCaptchaTest_asked(), 'the provider cannot be asked without both keys');
        });
    }
});

test('captcha (#334): a secret key the provider rejects is our fault, and is logged as an error', function () use ($db): void
{
    g2mlCaptchaTest_with($db, array('turnstile_site_key' => 'site-t', 'turnstile_secret_key' => 'wrong-secret'), function () use ($db): void
    {
        $sql    = "SELECT COUNT(*) FROM `tblErrorLog` WHERE `errorSeverity` = 'error' AND `errorTitle` = ?";
        $title  = 'CAPTCHA secret key refused by the provider';
        $before = g2mlCaptchaTest_count($db, $sql, $title);

        $response = g2mlCaptchaTest_submit('/index.php?route=home', '/api/create/index.php', array('longURL' => '', 'cf-turnstile-response' => 'good-answer'), true);
        assert_contains('503', $response['status']);
        assert_contains('We could not check the CAPTCHA', $response['body']);
        assert_same($before + 1, g2mlCaptchaTest_count($db, $sql, $title));
    });
});

test('captcha (#334): with no keys the forms work without a CAPTCHA and nothing is asked', function () use ($db): void
{
    g2mlCaptchaTest_with($db, array(), function (): void
    {
        $page     = '/index.php?route=forgot-password';
        $response = g2mlCaptchaTest_submit($page, $page, array('email' => 'nobody@captcha334.test'));
        assert_contains('alert-success', $response['body']);

        $response = g2mlCaptchaTest_submit('/index.php?route=home', '/api/create/index.php', array('longURL' => ''), true);
        assert_contains('Please enter a URL', $response['body']);
        assert_same(array(), g2mlCaptchaTest_asked());
    });
});

test('captcha (#334): if the CAPTCHA file is missing every form refuses', function () use ($db): void
{
    g2mlCaptchaTest_with($db, array('turnstile_site_key' => 'site-t', 'turnstile_secret_key' => 'secret-t'), function (): void
    {
        $file = g2mlDebugTest_site()['web'] . '/_functions/captcha.php';
        assert_true(is_file($file), 'there is no shared CAPTCHA file');
        rename($file, $file . '.away');

        try
        {
            foreach (array('forgot-password', 'register', 'contact') as $route)
            {
                $page     = '/index.php?route=' . $route;
                $response = g2mlCaptchaTest_submit($page, $page, array('email' => 'x@captcha334.test'));
                assert_contains('We could not check the CAPTCHA', $response['body'], $route);
            }

            $page     = '/index.php?route=login';
            $response = g2mlCaptchaTest_submit('/index.php?route=home', '/api/create/index.php', array('longURL' => ''), true);
            assert_contains('503', $response['status']);
        }
        finally
        {
            rename($file . '.away', $file);
        }
    });
});

test('captcha (#334): the security policy names the provider only where the box is shown', function () use ($db, $g2mlCaptchaTurnstile, $g2mlCaptchaRecaptcha): void
{
    $cases = array(
        array($g2mlCaptchaTurnstile, 'challenges.cloudflare.com', 'www.google.com'),
        array($g2mlCaptchaRecaptcha, 'www.google.com/recaptcha/', 'challenges.cloudflare.com'),
    );

    foreach ($cases as $case)
    {
        list($keys, $wanted, $unwanted) = $case;

        g2mlCaptchaTest_with($db, $keys, function () use ($db, $wanted, $unwanted): void
        {
            foreach (array('home', 'register', 'forgot-password', 'contact') as $route)
            {
                $response = g2mlDebugTest_get('main', 'go2my.link', '/index.php?route=' . $route);
                $policies = g2mlCacheHttpTest_values($response, 'Content-Security-Policy');
                assert_same(1, count($policies), $route . ' should be sent one policy');
                assert_contains('frame-src', $policies[0], $route);
                assert_contains($wanted, $policies[0], $route);
                assert_false(strpos($policies[0], $unwanted) !== false, $route . ' allows the other provider');
            }

            foreach (array('about', 'login') as $route)
            {
                $response = g2mlDebugTest_get('main', 'go2my.link', '/index.php?route=' . $route);
                assert_same(array(), g2mlCacheHttpTest_values($response, 'Content-Security-Policy'), $route . ' shows no box');
            }

            try
            {
                $email = g2mlCaptchaTest_user($db);
                g2mlCaptchaTest_failThreeTimes($email);
                $response = g2mlDebugTest_get('main', 'go2my.link', '/index.php?route=login');
                assert_contains('data-sitekey', $response['body'], 'sign-in after failures shows the box');
                assert_contains($wanted, implode(' ', g2mlCacheHttpTest_values($response, 'Content-Security-Policy')));
            }
            finally
            {
                g2mlCaptchaTest_removeUsers($db);
            }
        });
    }

    g2mlCaptchaTest_with($db, array(), function (): void
    {
        $response = g2mlDebugTest_get('main', 'go2my.link', '/index.php?route=register');
        assert_same(array(), g2mlCacheHttpTest_values($response, 'Content-Security-Policy'), 'no keys, no change');
    });
});
