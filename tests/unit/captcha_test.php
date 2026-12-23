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
 * 🧪 Unit tests — the shared CAPTCHA check and its security policy (#334)
 * ============================================================================
 *
 * The provider is a stub put in $GLOBALS['g2ml_captcha_transport']: nothing
 * here makes a network call. Sending real forms is covered by
 * tests/integration/captcha_forms_test.php. How Apache combines the .htaccess
 * policy with PHP's cannot be tested here (no Apache in the test image).
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      v1.0.0 — Launch (#334)
 * ============================================================================
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/web/_functions/security.php';

// The path of the file that holds the CAPTCHA functions.
$g2mlCaptchaFile = dirname(__DIR__, 2) . '/web/_functions/captcha.php';

// Load the CAPTCHA functions if the file exists.
if (file_exists($g2mlCaptchaFile))
{
    require_once $g2mlCaptchaFile;
}

/**
 * Ask g2ml_captchaVerifyAnswer() with a stub that gives one reply.
 *
 * @return array{outcome: string, asked: array<int, array{url: string, body: string}>}
 */
function _g2mlCaptchaUnit_ask(string $provider, string $answer, string $secret, string|false $reply): array
{
    $asked = array();

    // Put in place a stand-in sender that records each request and hands back the given reply.
    $GLOBALS['g2ml_captcha_transport'] = function (string $url, string $body) use (&$asked, $reply): string|false
    {
        $asked[] = array('url' => $url, 'body' => $body);

        return $reply;
    };

    // Run the check, and always remove the stand-in sender afterwards.
    try
    {
        $outcome = g2ml_captchaVerifyAnswer($provider, $answer, $secret);
    }
    finally
    {
        unset($GLOBALS['g2ml_captcha_transport']);
    }

    return array('outcome' => $outcome, 'asked' => $asked);
}

/**
 * One directive's sources from a policy string.
 *
 * @return array<int, string>
 */
function _g2mlCaptchaUnit_sources(string $policy, string $directive): array
{
    foreach (explode(';', $policy) as $part)
    {
        $words = explode(' ', trim($part));

        // Return the sources that follow the directive when this part is for it.
        if ($words[0] === $directive)
        {
            return array_slice($words, 1);
        }
    }

    return array();
}

/**
 * Read one file of the project as text, or fail with a clear message.
 *
 * @param  string $path  Path from the repository root, using "/".
 * @return string
 */
function _g2mlCaptchaUnit_read(string $path): string
{
    $text = file_get_contents(dirname(__DIR__, 2) . '/' . $path);

    // Fail loudly when the file cannot be read.
    if ($text === false)
    {
        throw new RuntimeException('Could not read ' . $path);
    }

    return $text;
}

test('captcha (#334): a provider is used only when both its keys are filled in', function (): void
{
    assert_same('off', g2ml_captchaConfigFrom('', '', '', '')['state']);
    assert_same('off', g2ml_captchaConfigFrom('  ', '', '', '')['state']);
    assert_same('turnstile', g2ml_captchaConfigFrom('a', 'b', '', '')['provider']);
    assert_same('recaptcha', g2ml_captchaConfigFrom('', '', 'c', 'd')['provider']);
    assert_same('turnstile', g2ml_captchaConfigFrom('a', 'b', 'c', 'd')['provider']);
    // A half-filled Turnstile pair does not hide a complete reCAPTCHA pair.
    assert_same('recaptcha', g2ml_captchaConfigFrom('a', '', 'c', 'd')['provider']);

    // A half-filled pair of keys, in any combination, must read as misconfigured.
    foreach (array(array('a', '', '', ''), array('', 'b', '', ''), array('', '', 'c', ''), array('', '', '', 'd'), array('a', '', '', 'd')) as $keys)
    {
        assert_same('misconfigured', g2ml_captchaConfigFrom(...$keys)['state'], implode(',', $keys));
    }
});

// Only a reply of success=true passes, and each provider is asked at its own address.
test('captcha (#334): only a reply of success=true passes', function (): void
{
    $result = _g2mlCaptchaUnit_ask('turnstile', 'answer', 'secret', '{"success":true}');
    assert_same('passed', $result['outcome']);
    assert_same('https://challenges.cloudflare.com/turnstile/v0/siteverify', $result['asked'][0]['url']);
    parse_str($result['asked'][0]['body'], $fields);
    assert_same('answer', $fields['response']);
    assert_same('secret', $fields['secret']);

    // Check what the same call does for the second provider.
    $result = _g2mlCaptchaUnit_ask('recaptcha', 'answer', 'secret', '{"success":true}');
    assert_same('passed', $result['outcome']);
    assert_same('https://www.google.com/recaptcha/api/siteverify', $result['asked'][0]['url']);

    // A reply of success=false must fail.
    assert_same('failed', _g2mlCaptchaUnit_ask('turnstile', 'answer', 'secret', '{"success":false}')['outcome']);
});

// No reply or an unreadable reply must make the check report that it could not be done.
test('captcha (#334): no reply or an unreadable reply refuses', function (): void
{
    foreach (array(false, '', 'not json', '[]', '{}', '{"success":"true"}', '{"success":1}', 'true') as $reply)
    {
        assert_same('unavailable', _g2mlCaptchaUnit_ask('turnstile', 'answer', 'secret', $reply)['outcome'], var_export($reply, true));
    }
});

// No answer, no secret or an unknown provider must never pass and must not ask the provider.
test('captcha (#334): no answer, no secret or an unknown provider never passes and asks nobody', function (): void
{
    $cases = array(
        array('turnstile', '', 'secret', 'missing'),
        array('turnstile', 'answer', '', 'unavailable'),
        array('other', 'answer', 'secret', 'unavailable'),
    );

    // Run each case and check the outcome and that nobody was asked.
    foreach ($cases as $case)
    {
        $result = _g2mlCaptchaUnit_ask($case[0], $case[1], $case[2], '{"success":true}');
        assert_same($case[3], $result['outcome']);
        assert_same(array(), $result['asked']);
    }
});

// A list sent in place of the answer must count as no answer, for both providers.
test('captcha (#334): a list sent as the answer counts as no answer and asks nobody', function (): void
{
    foreach (array('turnstile' => 'cf-turnstile-response', 'recaptcha' => 'g-recaptcha-response') as $provider => $field)
    {
        assert_same('answer', g2ml_captchaAnswerFrom(array($field => 'answer'), $provider));

        // Read the answer from a form that sent a list.
        $answer = g2ml_captchaAnswerFrom(array($field => array('answer')), $provider);
        assert_same('', $answer);

        // Run the check with that empty answer.
        $result = _g2mlCaptchaUnit_ask($provider, $answer, 'secret', '{"success":true}');
        assert_same('missing', $result['outcome']);
        assert_same(array(), $result['asked']);
    }
});

// An answer of 2048 characters passes, and one of 2049 is refused without asking.
test('captcha (#334): an answer over 2048 characters is refused without asking', function (): void
{
    $result = _g2mlCaptchaUnit_ask('turnstile', str_repeat('a', 2048), 'secret', '{"success":true}');
    assert_same('passed', $result['outcome']);

    // The answer one character too long is refused and the provider is not asked.
    $result = _g2mlCaptchaUnit_ask('turnstile', str_repeat('a', 2049), 'secret', '{"success":true}');
    assert_same('failed', $result['outcome']);
    assert_same(array(), $result['asked']);
});

// PHP and the .htaccess file must hold the same everyday policy.
test('captcha (#334): PHP and .htaccess hold the same everyday policy', function (): void
{
    $htaccess = _g2mlCaptchaUnit_read('web/Go2My.Link/public_html/.htaccess');

    // The .htaccess must hold exactly one policy line, and its text must be the PHP policy for no provider.
    assert_same(1, preg_match_all('/^\s*Header [a-z ]*Content-Security-Policy "([^"]*)"(.*)$/m', $htaccess, $lines));
    assert_same(g2ml_captchaContentSecurityPolicy('none'), $lines[1][0]);

    // Anything else sends a second policy beside PHP's, or replaces PHP's.
    assert_contains('Header setifempty Content-Security-Policy', $lines[0][0]);
    assert_same(' "expr=-z %{resp:Content-Security-Policy}"', rtrim($lines[2][0]));
});

// Each provider must add exactly its own addresses and change nothing else.
test('captcha (#334): each provider adds exactly its own addresses and nothing else changes', function (): void
{
    $base  = g2ml_captchaContentSecurityPolicy('none');
    $added = array(
        'turnstile' => array(
            'script-src' => array('https://challenges.cloudflare.com'),
            'frame-src'  => array("'self'", 'https://challenges.cloudflare.com'),
        ),
        'recaptcha' => array(
            'script-src'  => array('https://www.google.com/recaptcha/', 'https://www.gstatic.com/recaptcha/'),
            'frame-src'   => array("'self'", 'https://www.google.com/recaptcha/', 'https://recaptcha.google.com/recaptcha/'),
            'connect-src' => array('https://www.google.com/recaptcha/'),
        ),
    );

    // Build the policy for each provider and compare it with the base policy, one directive at a time.
    foreach ($added as $provider => $directives)
    {
        $policy = g2ml_captchaContentSecurityPolicy($provider);

        // Check every directive of the policy, one at a time.
        foreach (array('default-src', 'script-src', 'style-src', 'font-src', 'img-src', 'connect-src', 'frame-src', 'frame-ancestors', 'base-uri', 'form-action') as $directive)
        {
            $expected = _g2mlCaptchaUnit_sources($base, $directive);

            // Add the provider's own addresses where it has any.
            if (isset($directives[$directive]))
            {
                $expected = array_merge($expected, $directives[$directive]);
            }

            // The real policy must hold exactly the expected sources for this directive.
            assert_same($expected, _g2mlCaptchaUnit_sources($policy, $directive), $provider . ' ' . $directive);
        }

        // Only one more directive may appear than in the base policy.
        assert_same(substr_count($base, ';') + 1, substr_count($policy, ';'), $provider . ' should add only frame-src');
    }
});

// None of the other policy files may name a provider's address.
test('captcha (#334): no other policy on any component names a provider', function (): void
{
    foreach (array(
        'web/Go2My.Link/public_html/.htaccess',
        'web/Go2My.Link/_admin/public_html/.htaccess',
        'web/G2My.Link/public_html/.htaccess',
        'web/Lnks.page/public_html/.htaccess',
        'web/Go2My.Link/public_html/api/docs/.htaccess',
        'web/Go2My.Link/public_html/api/docs/swagger/.htaccess',
    ) as $file)
    {
        foreach (array('challenges.cloudflare.com', 'recaptcha', 'gstatic') as $address)
        {
            assert_false(strpos(_g2mlCaptchaUnit_read($file), 'https://' . $address) !== false, $file . ' names ' . $address);
        }
    }
});

// Every page that shows a box must use the shared check and policy.
test('captcha (#334): every page with a box uses the shared check and policy', function (): void
{
    $web   = dirname(__DIR__, 2) . '/web';
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS));
    $boxes = array();

    // Look at every file under the web folder.
    foreach ($files as $file)
    {
        if ($file->getExtension() !== 'php')
        {
            continue;
        }

        // Remember the file's path under the web folder, and read its text.
        $path = substr($file->getPathname(), strlen($web) + 1);
        $text = (string) file_get_contents($file->getPathname());

        // Apart from the shared file, no file may ask a provider or read the keys itself.
        if ($path !== '_functions/captcha.php')
        {
            assert_false(strpos($text, '/siteverify') !== false, $path . ' asks a provider itself');
            assert_same(0, preg_match('/getSetting\(\s*[\'"]captcha\./', $text), $path . ' reads the keys itself');
        }

        // A file with a box is noted, and must prepare the widget with the policy.
        if (strpos($text, 'class="cf-turnstile') !== false || strpos($text, 'class="g-recaptcha') !== false)
        {
            $boxes[] = $path;
            assert_contains('g2ml_captchaPrepareWidget(', $text, $path . ' shows a box without the policy');
        }
    }

    // Sort the list so the comparison below does not depend on file order.
    sort($boxes);

    // The pages that show a box must be exactly this list.
    assert_same(array(
        'Go2My.Link/public_html/pages/contact/index.php',
        'Go2My.Link/public_html/pages/forgot-password/index.php',
        'Go2My.Link/public_html/pages/home.php',
        'Go2My.Link/public_html/pages/login/index.php',
        'Go2My.Link/public_html/pages/register/index.php',
        'Go2My.Link/public_html/pages/resend-verification/index.php',
        '_functions/test_gate.php',
    ), $boxes, 'a new page with a box needs adding here and to the integration tests');

    // The home page's box is checked by the address its form posts to.
    foreach (array('pages/contact/index.php', 'pages/forgot-password/index.php', 'pages/login/index.php', 'pages/register/index.php', 'pages/resend-verification/index.php', 'api/create/index.php') as $handler)
    {
        assert_contains('g2ml_captchaCheck($_POST)', _g2mlCaptchaUnit_read('web/Go2My.Link/public_html/' . $handler), $handler);
    }

    // page_init.php must load the CAPTCHA file.
    assert_contains("'captcha.php'", _g2mlCaptchaUnit_read('web/_includes/page_init.php'));
});
