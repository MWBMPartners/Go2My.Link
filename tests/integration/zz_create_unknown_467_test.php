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
 * 🧪 Database tests — the website's create forms after a lost connection (#467)
 * ============================================================================
 *
 * When the database connection is lost while a link is being saved, the link
 * may or may not be there. The home page's form (api/create) and the dashboard's
 * create page must not just say "try again". Real requests to the temporary live
 * copy; the lost connection is a database trigger that answers with MySQL's
 * error 2013, only for addresses holding "lost467".
 *
 * Every value is invented. Helper names start g2ml_467_.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #467
 * ============================================================================
 */

declare(strict_types=1); // Exact types only.

// Without a test database there is no site to ask.
if (!isset($db) || !($db instanceof mysqli)) // No database.
{
    return; // Nothing to run.
}

/**
 * Run a step while saving a marked link fails as a lost connection does.
 *
 * @param  mysqli   $db    The test database.
 * @param  callable $body  The step.
 * @return void
 */
function g2ml_467_whileLost(mysqli $db, callable $body): void
{
    $db->query("CREATE TRIGGER `g2ml_lost_467` BEFORE INSERT ON `tblShortURLs` FOR EACH ROW BEGIN IF NEW.`destinationURL` LIKE '%lost467%' THEN SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 2013; END IF; END"); // The fault.

    try // Always mend it.
    {
        $body(); // The step.
    }
    finally // Always.
    {
        $db->query('DROP TRIGGER `g2ml_lost_467`'); // Mended.
        g2mlCaptchaTest_forgetAttempts($db); // The home page's limit is per address.
    }
}

/**
 * How many places the home page's limit has given out and kept.
 *
 * @param  mysqli $db  The test database.
 * @return int
 */
function g2ml_467_places(mysqli $db): int
{
    return (int) $db->query('SELECT COUNT(*) AS `total` FROM `tblFormAttempts`')->fetch_assoc()['total']; // All of them.
}

test('#467: the home page form, signed out, does not just say "try again" after a lost connection', function () use ($db): void
{
    g2ml_467_whileLost($db, function () use ($db): void
    {
        g2mlCaptchaTest_forgetAttempts($db); // Start from none.
        $page    = g2mlSignInIt_request('main', 'go2my.link', '/index.php?route=home'); // The page with the form.
        $session = g2mlSignInIt_cookieValue($page, 'G2ML_SESSION'); // Its session.
        $form    = http_build_query(['_csrf_token' => g2mlSignInIt_token($page['body'], 'id="shorten-form"'), 'longURL' => 'https://example.com/lost467']); // What is sent.
        $reply   = g2mlFailTest_request('main', 'go2my.link', '/api/create/index.php', ['X-Requested-With: XMLHttpRequest', 'Content-Type: application/x-www-form-urlencoded'], $form, $session); // As the page's script sends it.

        assert_same(500, $reply['status'], $reply['body']); // Our fault, not theirs.
        assert_contains('could not confirm', $reply['body']); // Says it may be saved.
        assert_contains('second link', $reply['body']); // And what trying again does.
        assert_false(str_contains($reply['body'], 'list of links'), 'a signed-out visitor has no list to check'); // Not sent looking.
        assert_same(1, g2ml_467_places($db), 'the place under the limit is kept: the link may exist'); // Not given back.
    });
});

test('#467: signed in, the home page form and the dashboard page send the person to their links first', function () use ($db): void
{
    g2ml_467_whileLost($db, function () use ($db): void
    {
        g2mlGateTest_mark(''); // go2my.link is the live copy.
        g2mlCaptchaTest_forgetAttempts($db); // Start from none.
        $person = g2mlSignInIt_user($db, 'User'); // An invented account.
        $token  = g2mlSignInIt_row($db, $person['uid'], []); // A running sign-in.
        $cookie = 'G2ML_SESSION=' . g2mlSignInIt_session($token, $person['uid'], 'User'); // Its session.
        $sid    = substr($cookie, strlen('G2ML_SESSION=')); // The number alone.

        $page  = g2mlSignInIt_request('main', 'go2my.link', '/index.php?route=home', [], $cookie); // The home page.
        $form  = http_build_query(['_csrf_token' => g2mlSignInIt_token($page['body'], 'id="shorten-form"'), 'longURL' => 'https://example.com/lost467-home']); // What is sent.
        $reply = g2mlFailTest_request('main', 'go2my.link', '/api/create/index.php', ['X-Requested-With: XMLHttpRequest', 'Content-Type: application/x-www-form-urlencoded'], $form, $sid); // Sent.
        assert_contains('could not confirm', $reply['body']);
        assert_contains('list of links', $reply['body']);

        $create = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=links/create', [], $cookie); // The dashboard page.
        $done   = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=links/create', ['_csrf_token' => g2mlSignInIt_token($create['body'], 'id="create-link-form"'), 'destination_url' => 'https://example.com/lost467-dash'], $cookie); // Sent.
        assert_same(200, $done['status']);
        assert_contains('could not confirm', $done['body']);
        assert_contains('list of links', $done['body']);
        assert_false(str_contains($done['body'], 'Failed to create the short URL. Please try again.'), 'the old words are gone');
    });
});
