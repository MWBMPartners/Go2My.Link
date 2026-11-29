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
 * 🧪 Integration tests — controls that looked finished but were not (#293, #294)
 * ============================================================================
 *
 * Real requests to a copy of the site served by PHP's built-in web server,
 * using the helpers of debug_access_test.php (which is loaded first, by name
 * order). No e-mail is delivered; one test captures what would be sent.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * ============================================================================
 */

declare(strict_types=1);

if (!isset($db) || !($db instanceof mysqli) || !function_exists('g2mlDebugTest_site'))
{
    return;
}

/**
 * Open a page as one visitor, then post one of its forms.
 *
 * @param  string                $root     'main' or 'admin'
 * @param  string                $path     The page and the form's target
 * @param  string                $marker   Text found in the form, before its token or after
 * @param  array<string, string> $fields      A '_csrf_token' given here is sent
 *                                            instead of the page's own
 * @param  Closure|null          $beforePost  Run between opening and posting
 * @return array{status: string, headers: string, body: string, session: string}
 */
function g2mlUnfinishedTest_submit(string $root, string $path, string $marker, array $fields, string $sessionID = '', ?Closure $beforePost = null): array
{
    $host = 'go2my.link';

    if ($sessionID === '')
    {
        $sessionID = 'unfinished293' . bin2hex(random_bytes(8));
    }

    $first = g2mlDebugTest_get($root, $host, $path, $sessionID);

    if (preg_match('/^Set-Cookie: G2ML_SESSION=([A-Za-z0-9,-]+)/mi', $first['headers'], $cookie) === 1)
    {
        $sessionID = $cookie[1];
    }

    $token = '';

    // The token of the form that holds the marker.
    foreach (explode('<form', $first['body']) as $form)
    {
        $form = explode('</form>', $form)[0];

        if (str_contains($form, $marker) && preg_match('/name="_csrf_token" value="([^"]+)"/', $form, $found) === 1)
        {
            $token = $found[1];
        }
    }

    if ($token === '')
    {
        throw new RuntimeException('No form "' . $marker . '" on ' . $path . ' (' . $first['status'] . ')');
    }

    $fields += array('_csrf_token' => $token);

    if ($beforePost !== null)
    {
        $beforePost();
    }

    $context = stream_context_create(array('http' => array(
        'method'          => 'POST',
        'header'          => "Host: " . $host . "\r\nContent-Type: application/x-www-form-urlencoded\r\n"
            . 'Cookie: ' . g2ml_sessionCookieName(g2ml_environmentForHost($host)) . '=' . $sessionID . "\r\n",
        'content'         => http_build_query($fields),
        'ignore_errors'   => true,
        'follow_location' => 0,
        'timeout'         => 30,
    )));

    $stream = fopen('http://127.0.0.1:' . g2mlDebugTest_site()['ports'][$root] . $path, 'r', false, $context);
    $meta   = stream_get_meta_data($stream);
    $body   = (string) stream_get_contents($stream);
    fclose($stream);

    return array(
        'status'  => (string) $meta['wrapper_data'][0],
        'headers' => implode("\n", $meta['wrapper_data']),
        'body'    => $body,
        'session' => $sessionID,
    );
}

/**
 * @return array<string, mixed>|null
 */
function g2mlUnfinishedTest_row(mysqli $db, string $sql, array $values): ?array
{
    $statement = $db->prepare($sql);
    $statement->bind_param(str_repeat('s', count($values)), ...$values);
    $statement->execute();
    $row = $statement->get_result()->fetch_assoc();
    $statement->close();

    return $row;
}

/**
 * @return string  The new address
 */
function g2mlUnfinishedTest_user(mysqli $db, int $verified): string
{
    $marker = 'unf293' . bin2hex(random_bytes(6));
    $email  = $marker . '@unfinished293.test';

    g2mlCaptchaTest_run(
        $db,
        "INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `firstName`, `lastName`, `role`, `isActive`, `emailVerified`) "
        . "VALUES ('[default]', ?, ?, 'x', 'Unfinished', 'Tester', 'User', 1, " . $verified . ')',
        array($marker, $email)
    );

    return $email;
}

function g2mlUnfinishedTest_tokenHash(mysqli $db, string $email): string
{
    return (string) g2mlUnfinishedTest_row($db, 'SELECT `emailVerifyToken` FROM `tblUsers` WHERE `email` = ?', array($email))['emailVerifyToken'];
}

function g2mlUnfinishedTest_cleanUp(mysqli $db): void
{
    g2mlCaptchaTest_run($db, "DELETE FROM `tblUsers` WHERE `email` LIKE '%@unfinished293.test'");
    g2mlCaptchaTest_run($db, 'DELETE FROM `tblFormAttempts`');
}

test('#293: asking for a new link says the same for every address, and only an unconfirmed account gets a new one', function () use ($db): void
{
    g2mlCaptchaTest_forgetAttempts($db);

    try
    {
        $waiting   = g2mlUnfinishedTest_user($db, 0);
        $confirmed = g2mlUnfinishedTest_user($db, 1);
        $answers   = array();

        foreach (array('waiting' => $waiting, 'confirmed' => $confirmed, 'nobody' => 'nobody@unfinished293.test') as $name => $email)
        {
            $response = g2mlUnfinishedTest_submit('main', '/index.php?route=resend-verification', 'resend-verification-form', array('email' => $email));

            assert_contains('200', $response['status'], $name);
            assert_contains('If an account with that address is waiting to be confirmed', $response['body'], $name);

            // What may differ between two visitors: the form tokens.
            $main            = explode('</main>', explode('<main', $response['body'])[1])[0];
            $answers[$name]  = (string) preg_replace('/[a-f0-9]{64}/', '', $main);
        }

        assert_same($answers['nobody'], $answers['waiting']);
        assert_same($answers['nobody'], $answers['confirmed']);
        assert_same(64, strlen(g2mlUnfinishedTest_tokenHash($db, $waiting)), 'The waiting account has a new link');
        assert_same('', g2mlUnfinishedTest_tokenHash($db, $confirmed), 'A confirmed account is left alone');
    }
    finally
    {
        g2mlUnfinishedTest_cleanUp($db);
    }
});

test('#293: asking for a new link is limited per connection', function () use ($db): void
{
    g2mlCaptchaTest_forgetAttempts($db);

    try
    {
        $waiting = g2mlUnfinishedTest_user($db, 0);

        for ($i = 0; $i < 5; $i++)
        {
            g2mlUnfinishedTest_submit('main', '/index.php?route=resend-verification', 'resend-verification-form', array('email' => 'nobody@unfinished293.test'));
        }

        $sixth = g2mlUnfinishedTest_submit('main', '/index.php?route=resend-verification', 'resend-verification-form', array('email' => $waiting));

        assert_contains('Too many requests from your network', $sixth['body']);
        assert_same('', g2mlUnfinishedTest_tokenHash($db, $waiting), 'A refused request changes nothing');
        assert_same('5', (string) g2mlUnfinishedTest_row($db, 'SELECT COUNT(*) AS `cnt` FROM `tblFormAttempts` WHERE `formKey` = ?', array('verify_resend'))['cnt']);
    }
    finally
    {
        g2mlUnfinishedTest_cleanUp($db);
    }
});

test('#293/#294: the e-mail sent on a test copy carries that copy\'s link, and the link confirms the address', function () use ($db): void
{
    $web     = g2mlDebugTest_site()['web'];
    $capture = dirname($web) . '/mail293';
    $script  = dirname($web) . '/send293.php';

    try
    {
        $waiting = g2mlUnfinishedTest_user($db, 0);

        file_put_contents($script, "<?php\n"
            . "\$_SERVER['HTTP_HOST'] = 'alpha.go2my.link';\n"
            . "define('G2ML_COMPONENT', 'A');\ndefine('G2ML_COMPONENT_DOMAIN', 'go2my.link');\n"
            . 'define(\'G2ML_ROOT\', ' . var_export($web, true) . ");\n"
            . 'require ' . var_export($web . '/_auth_keys/auth_creds.php', true) . ";\n"
            . 'require ' . var_export($web . '/_includes/page_init.php', true) . ";\n"
            . 'echo "\nRESULT:" . g2ml_resendVerification(' . var_export($waiting, true) . ');' . "\n");

        $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d ' . escapeshellarg('sendmail_path=/bin/cat >> ' . $capture) . ' ' . escapeshellarg($script) . ' 2>&1');

        assert_contains('RESULT:sent', $output);

        $mail = quoted_printable_decode((string) file_get_contents($capture));

        // The body may be base64; decode any such block too.
        preg_match_all('~(?:[A-Za-z0-9+/]{60,}\r?\n)+[A-Za-z0-9+/=]*~', (string) file_get_contents($capture), $blocks);

        foreach ($blocks[0] as $block)
        {
            $mail .= base64_decode($block);
        }

        assert_same(1, preg_match('~https://alpha\.go2my\.link/verify-email\?token=([a-f0-9]{64})~', $mail, $link), 'No alpha link in the e-mail');
        assert_false(strpos($mail, 'https://go2my.link/verify-email') !== false, 'The live address is in the e-mail');
        assert_same(hash('sha256', $link[1]), g2mlUnfinishedTest_tokenHash($db, $waiting));
    }
    finally
    {
        foreach (array($capture, $script) as $file)
        {
            if (is_file($file))
            {
                unlink($file);
            }
        }

        g2mlUnfinishedTest_cleanUp($db);
    }
});

test('#293: a saved profile answers with a redirect, and reloading the result sends nothing again', function () use ($db): void
{
    $sessionID = g2mlDebugTest_signIn($db, 'User', 'User');
    $path      = '/index.php?route=profile';
    $fields    = array('form_type' => 'profile_info', 'first_name' => 'Saved', 'last_name' => 'Tester', 'display_name' => '', 'timezone' => 'Africa/Nairobi');

    $saved = g2mlUnfinishedTest_submit('admin', $path, 'value="profile_info"', $fields, $sessionID);

    assert_contains('303', $saved['status'], $saved['headers']);
    assert_contains('Location: ' . $path, $saved['headers']);

    $shown = g2mlDebugTest_get('admin', 'go2my.link', $path, $saved['session']);
    assert_contains('Profile updated.', $shown['body']);
    assert_contains('value="Africa/Nairobi" selected', $shown['body']);

    $again = g2mlDebugTest_get('admin', 'go2my.link', $path, $saved['session']);
    assert_false(strpos($again['body'], 'Profile updated.') !== false, 'The message is shown once');

    // A failed save stays where it is, with its reason.
    $fields['timezone'] = 'Mars/Olympus';
    $refused            = g2mlUnfinishedTest_submit('admin', $path, 'value="profile_info"', $fields, $saved['session']);

    assert_contains('200', $refused['status']);
    assert_contains('Choose a time zone from the list.', $refused['body']);
});

test('#294: with no organisation, the organisation pages answer 200 with the next step', function () use ($db): void
{
    $sessionID = g2mlDebugTest_signIn($db, 'User', 'User');

    foreach (array('api-keys', 'org/members', 'org/settings', 'org/short-domains') as $route)
    {
        $response = g2mlDebugTest_get('admin', 'go2my.link', '/index.php?route=' . $route, $sessionID);

        assert_contains('200', $response['status'], $route);
        assert_contains('href="/org/create"', $response['body'], $route);
    }
});

test('#293: editing a link with no category field keeps the category it already had', function () use ($db): void
{
    $sessionID = g2mlDebugTest_signIn($db, 'User', 'User');
    $userUID   = (string) g2mlUnfinishedTest_row($db, 'SELECT `userUID` FROM `tblUsers` WHERE `email` = ?', array($sessionID . '@debug319.test'))['userUID'];

    g2mlCaptchaTest_run($db, "DELETE FROM `tblShortURLs` WHERE `shortCode` = 'unf293cat'");
    g2mlCaptchaTest_run(
        $db,
        "INSERT INTO `tblShortURLs` (`orgHandle`, `shortCode`, `destinationURL`, `createdByUserUID`, `categoryID`) VALUES ('[default]', 'unf293cat', 'https://example.com/a', ?, 'unf293old')",
        array($userUID)
    );

    try
    {
        $path = '/index.php?route=links/edit&id=unf293cat';
        $page = g2mlDebugTest_get('admin', 'go2my.link', $path, $sessionID);

        assert_false(strpos($page['body'], 'id="category-id"') !== false, 'No categories, so no field');

        $saved = g2mlUnfinishedTest_submit('admin', $path, 'edit-link-form', array('destination_url' => 'https://example.com/b', 'title' => 'T', 'active_switch_shown' => '1', 'is_active' => '1'), $sessionID);

        assert_contains('303', $saved['status'], $saved['headers']);

        $row = g2mlUnfinishedTest_row($db, 'SELECT `categoryID`, `destinationURL` FROM `tblShortURLs` WHERE `shortCode` = ?', array('unf293cat'));

        assert_same('https://example.com/b', $row['destinationURL']);
        assert_same('unf293old', $row['categoryID']);
    }
    finally
    {
        g2mlCaptchaTest_run($db, "DELETE FROM `tblShortURLs` WHERE `shortCode` = 'unf293cat'");
    }
});

test('#293: the profile page keeps the new-link button in a form of its own and says when the address is already confirmed', function () use ($db): void
{
    g2mlCaptchaTest_forgetAttempts($db);

    try
    {
        $sessionID = g2mlDebugTest_signIn($db, 'User', 'User');
        $email     = $sessionID . '@debug319.test';
        $path      = '/index.php?route=profile';
        $page      = g2mlDebugTest_get('admin', 'go2my.link', $path, $sessionID);
        $holding   = 0;

        foreach (explode('<form', $page['body']) as $form)
        {
            $form = explode('</form>', $form)[0];

            if (str_contains($form, 'Send a new link'))
            {
                $holding++;
                assert_contains('value="resend_verification"', $form);
                assert_false(strpos($form, 'value="profile_info"') !== false);
            }
        }

        assert_same(1, $holding);

        $expired = g2mlUnfinishedTest_submit('admin', $path, 'value="resend_verification"', array('form_type' => 'resend_verification', '_csrf_token' => 'wrong'), $sessionID);

        assert_contains('Your session has expired.', $expired['body']);

        // Confirmed elsewhere after this page was opened.
        $stale = g2mlUnfinishedTest_submit('admin', $path, 'value="resend_verification"', array('form_type' => 'resend_verification'), $expired['session'], function () use ($db, $email): void
        {
            g2mlCaptchaTest_run($db, 'UPDATE `tblUsers` SET `emailVerified` = 1 WHERE `email` = ?', array($email));
        });

        assert_contains('Your email address is already confirmed', $stale['body']);
        assert_false(strpos($stale['body'], 'The e-mail was not sent') !== false);
        assert_false(strpos($stale['body'], 'Send a new link') !== false, 'Nothing left to send');
        assert_same('', g2mlUnfinishedTest_tokenHash($db, $email));
    }
    finally
    {
        g2mlCaptchaTest_run($db, 'DELETE FROM `tblFormAttempts`');
    }
});
