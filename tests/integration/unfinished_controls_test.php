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

// Skip the whole file when the test site helpers or the database are not available.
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

    // Make up a session id when the caller gave none.
    if ($sessionID === '')
    {
        $sessionID = 'unfinished293' . bin2hex(random_bytes(8));
    }

    // Fetch the page first, to get a session cookie and the form.
    $first = g2mlDebugTest_get($root, $host, $path, $sessionID);

    // Use the session id the server sent back, when it sent one.
    if (preg_match('/^Set-Cookie: G2ML_SESSION=([A-Za-z0-9,-]+)/mi', $first['headers'], $cookie) === 1)
    {
        $sessionID = $cookie[1];
    }

    // Look for the named form in the page and read its CSRF token.
    $token = '';

    // The token of the form that holds the marker.
    foreach (explode('<form', $first['body']) as $form)
    {
        $form = explode('</form>', $form)[0];

        // Take the token from the form that holds the marker text.
        if (str_contains($form, $marker) && preg_match('/name="_csrf_token" value="([^"]+)"/', $form, $found) === 1)
        {
            $token = $found[1];
        }
    }

    // Stop with a clear message when the form is not on the page.
    if ($token === '')
    {
        throw new RuntimeException('No form "' . $marker . '" on ' . $path . ' (' . $first['status'] . ')');
    }

    // Add the token to the fields to post.
    $fields += array('_csrf_token' => $token);

    // Run the caller's extra step just before posting, when there is one.
    if ($beforePost !== null)
    {
        $beforePost();
    }

    // Describe the form post for the web request.
    $context = stream_context_create(array('http' => array(
        'method'          => 'POST',
        'header'          => "Host: " . $host . "\r\nContent-Type: application/x-www-form-urlencoded\r\n"
            . 'Cookie: ' . g2ml_sessionCookieName(g2ml_environmentForHost($host)) . '=' . $sessionID . "\r\n",
        'content'         => http_build_query($fields),
        'ignore_errors'   => true,
        'follow_location' => 0,
        'timeout'         => 30,
    )));

    // Send the post and read back the status, headers and body.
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

    // Insert a test user, with the chosen confirmed state, under a unique address.
    g2mlCaptchaTest_run(
        $db,
        "INSERT INTO `tblUsers` (`orgHandle`, `username`, `email`, `passwordHash`, `firstName`, `lastName`, `role`, `isActive`, `emailVerified`, `termsAcceptedAt`) "
        . "VALUES ('[default]', ?, ?, 'x', 'Unfinished', 'Tester', 'User', 1, " . $verified . ', NOW())',
        array($marker, $email)
    );

    return $email;
}

/**
 * Read the stored confirmation-link hash for an address.
 */
function g2mlUnfinishedTest_tokenHash(mysqli $db, string $email): string
{
    return (string) g2mlUnfinishedTest_row($db, 'SELECT `emailVerifyToken` FROM `tblUsers` WHERE `email` = ?', array($email))['emailVerifyToken'];
}

/**
 * Delete the test accounts this file made.
 */
function g2mlUnfinishedTest_cleanUp(mysqli $db): void
{
    g2mlCaptchaTest_run($db, "DELETE FROM `tblUsers` WHERE `email` LIKE '%@unfinished293.test'");
    g2mlCaptchaTest_run($db, 'DELETE FROM `tblFormAttempts`');
}

// Test: #293: asking for a new link says the same for every address, and only an unconfirmed account gets a new one
test('#293: asking for a new link says the same for every address, and only an unconfirmed account gets a new one', function () use ($db): void
{
    g2mlCaptchaTest_forgetAttempts($db);

    // Create one waiting account and one confirmed account.
    try
    {
        $waiting   = g2mlUnfinishedTest_user($db, 0);
        $confirmed = g2mlUnfinishedTest_user($db, 1);
        $answers   = array();

        // Ask for a new link for three addresses and record each reply.
        foreach (array('waiting' => $waiting, 'confirmed' => $confirmed, 'nobody' => 'nobody@unfinished293.test') as $name => $email)
        {
            $response = g2mlUnfinishedTest_submit('main', '/index.php?route=resend-verification', 'resend-verification-form', array('email' => $email));

            // Every reply must be a normal page with the same wording.
            assert_contains('200', $response['status'], $name);
            assert_contains('If an account with that address is waiting to be confirmed', $response['body'], $name);

            // What may differ between two visitors: the form tokens.
            $main            = explode('</main>', explode('<main', $response['body'])[1])[0];
            $answers[$name]  = (string) preg_replace('/[a-f0-9]{64}/', '', $main);
        }

        // The three replies must match, and only the waiting account gets a new link.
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

// Test: #293: asking for a new link is limited per connection
test('#293: asking for a new link is limited per connection', function () use ($db): void
{
    g2mlCaptchaTest_forgetAttempts($db);

    // Create an unconfirmed account to ask for.
    try
    {
        $waiting = g2mlUnfinishedTest_user($db, 0);

        // Use up the five allowed requests from this address.
        for ($i = 0; $i < 5; $i++)
        {
            g2mlUnfinishedTest_submit('main', '/index.php?route=resend-verification', 'resend-verification-form', array('email' => 'nobody@unfinished293.test'));
        }

        // Make a sixth request, which must be refused.
        $sixth = g2mlUnfinishedTest_submit('main', '/index.php?route=resend-verification', 'resend-verification-form', array('email' => $waiting));

        // The refused request must say so, change nothing and leave the count at five.
        assert_contains('Too many requests from your network', $sixth['body']);
        assert_same('', g2mlUnfinishedTest_tokenHash($db, $waiting), 'A refused request changes nothing');
        assert_same('5', (string) g2mlUnfinishedTest_row($db, 'SELECT COUNT(*) AS `cnt` FROM `tblFormAttempts` WHERE `formKey` = ?', array('verify_resend'))['cnt']);
    }
    finally
    {
        g2mlUnfinishedTest_cleanUp($db);
    }
});

// Test: #293/#294/#368 review: the confirmation e-mail sent on a test copy links to the live site, and the link confirms the address
test('#293/#294/#368 review: the confirmation e-mail sent on a test copy links to the live site, and the link confirms the address', function () use ($db): void
{
    $web     = g2mlDebugTest_site()['web'];
    $capture = dirname($web) . '/mail293';
    $script  = dirname($web) . '/send293.php';

    // Create an unconfirmed account to send a confirmation e-mail for.
    try
    {
        $waiting = g2mlUnfinishedTest_user($db, 0);

        // Write a small script that sends the e-mail as the test copy of the site.
        file_put_contents($script, "<?php\n"
            . "\$_SERVER['HTTP_HOST'] = 'alpha.go2my.link';\n"
            . "define('G2ML_COMPONENT', 'A');\ndefine('G2ML_COMPONENT_DOMAIN', 'go2my.link');\n"
            . 'define(\'G2ML_ROOT\', ' . var_export($web, true) . ");\n"
            . 'require ' . var_export($web . '/_auth_keys/auth_creds.php', true) . ";\n"
            . 'require ' . var_export($web . '/_includes/page_init.php', true) . ";\n"
            . 'echo "\nRESULT:" . g2ml_resendVerification(' . var_export($waiting, true) . ');' . "\n");

        // Run the script, with the mail program replaced by a file that captures the message.
        $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d ' . escapeshellarg('sendmail_path=/bin/cat >> ' . $capture) . ' ' . escapeshellarg($script) . ' 2>&1');

        // The script must report that the mail was sent.
        assert_contains('RESULT:sent', $output);

        // Read back the captured message and decode its text.
        $mail = quoted_printable_decode((string) file_get_contents($capture));

        // The body may be base64; decode any such block too.
        preg_match_all('~(?:[A-Za-z0-9+/]{60,}\r?\n)+[A-Za-z0-9+/=]*~', (string) file_get_contents($capture), $blocks);

        // Add the decoded text of each encoded part of the message.
        foreach ($blocks[0] as $block)
        {
            $mail .= base64_decode($block);
        }

        // Since the #368 review the link opens the live site: the test site's
        // gate stops anyone not signed in, and the database is shared.
        assert_same(1, preg_match('~https://go2my\.link/verify-email\?token=([a-f0-9]{64})~', $mail, $link), 'No live link in the e-mail');
        assert_false(strpos($mail, 'https://alpha.go2my.link/verify-email') !== false, 'The test-site address is in the e-mail');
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

        // Remove the test accounts.
        g2mlUnfinishedTest_cleanUp($db);
    }
});

// Test: #293: a saved profile answers with a redirect, and reloading the result sends nothing again
test('#293: a saved profile answers with a redirect, and reloading the result sends nothing again', function () use ($db): void
{
    $sessionID = g2mlDebugTest_signIn($db, 'User', 'User');
    $path      = '/index.php?route=profile';
    $fields    = array('form_type' => 'profile_info', 'first_name' => 'Saved', 'last_name' => 'Tester', 'display_name' => '', 'timezone' => 'Africa/Nairobi');

    // Save the profile form.
    $saved = g2mlUnfinishedTest_submit('admin', $path, 'value="profile_info"', $fields, $sessionID);

    // The save must answer with a redirect back to the same page.
    assert_contains('303', $saved['status'], $saved['headers']);
    assert_contains('Location: ' . $path, $saved['headers']);

    // Load the page again, which must show the saved values.
    $shown = g2mlDebugTest_get('admin', 'go2my.link', $path, $saved['session']);
    assert_contains('Profile updated.', $shown['body']);
    assert_contains('value="Africa/Nairobi" selected', $shown['body']);

    // Load it a third time, when the message must be gone.
    $again = g2mlDebugTest_get('admin', 'go2my.link', $path, $saved['session']);
    assert_false(strpos($again['body'], 'Profile updated.') !== false, 'The message is shown once');

    // A failed save stays where it is, with its reason.
    $fields['timezone'] = 'Mars/Olympus';
    $refused            = g2mlUnfinishedTest_submit('admin', $path, 'value="profile_info"', $fields, $saved['session']);

    // The refused save must show the reason.
    assert_contains('200', $refused['status']);
    assert_contains('Choose a time zone from the list.', $refused['body']);
});

// Test: #294: with no organisation, the organisation pages answer 200 with the next step
test('#294: with no organisation, the organisation pages answer 200 with the next step', function () use ($db): void
{
    $sessionID = g2mlDebugTest_signIn($db, 'User', 'User');

    // Check each organisation page for the sign-up link.
    foreach (array('api-keys', 'org/members', 'org/settings', 'org/short-domains') as $route)
    {
        $response = g2mlDebugTest_get('admin', 'go2my.link', '/index.php?route=' . $route, $sessionID);

        // Each page must answer normally and offer the link to create an organisation.
        assert_contains('200', $response['status'], $route);
        assert_contains('href="/org/create"', $response['body'], $route);
    }
});

// Test: #293: editing a link with no category field keeps the category it already had
test('#293: editing a link with no category field keeps the category it already had', function () use ($db): void
{
    $sessionID = g2mlDebugTest_signIn($db, 'User', 'User');
    $userUID   = (string) g2mlUnfinishedTest_row($db, 'SELECT `userUID` FROM `tblUsers` WHERE `email` = ?', array($sessionID . '@debug319.test'))['userUID'];

    // Create a link that has a category.
    g2mlCaptchaTest_run($db, "DELETE FROM `tblShortURLs` WHERE `shortCode` = 'unf293cat'");
    g2mlCaptchaTest_run(
        $db,
        "INSERT INTO `tblShortURLs` (`orgHandle`, `shortCode`, `destinationURL`, `createdByUserUID`, `categoryID`) VALUES ('[default]', 'unf293cat', 'https://example.com/a', ?, 'unf293old')",
        array($userUID)
    );

    // Open the edit page, which has no category field.
    try
    {
        $path = '/index.php?route=links/edit&id=unf293cat';
        $page = g2mlDebugTest_get('admin', 'go2my.link', $path, $sessionID);

        // The page must show no category field.
        assert_false(strpos($page['body'], 'id="category-id"') !== false, 'No categories, so no field');

        // Save an edit that sends no category.
        $saved = g2mlUnfinishedTest_submit('admin', $path, 'edit-link-form', array('destination_url' => 'https://example.com/b', 'title' => 'T', 'active_switch_shown' => '1', 'is_active' => '1'), $sessionID);

        // The save must answer with a redirect.
        assert_contains('303', $saved['status'], $saved['headers']);

        // Read the link back from the database.
        $row = g2mlUnfinishedTest_row($db, 'SELECT `categoryID`, `destinationURL` FROM `tblShortURLs` WHERE `shortCode` = ?', array('unf293cat'));

        // The destination must change and the category must stay.
        assert_same('https://example.com/b', $row['destinationURL']);
        assert_same('unf293old', $row['categoryID']);
    }
    finally
    {
        g2mlCaptchaTest_run($db, "DELETE FROM `tblShortURLs` WHERE `shortCode` = 'unf293cat'");
    }
});
