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
 * 🧪 Integration tests — accepting the Terms at the next sign-in (#365, D-095)
 * ============================================================================
 *
 * Real requests to the temporary copy of the site that
 * tests/integration/debug_access_test.php sets up (PHP's built-in server, one
 * per web root, against the test database), using the request and account
 * helpers of signin_length_test.php (#368), test_gate_test.php (#357) and
 * api_plan_access_test.php (#328). The runner loads every file before running
 * any test, so those helpers are all defined by then.
 *
 * Every way of being signed in is tried with an account that has no
 * acceptance recorded: a password sign-in, a sign-in already running, one
 * rebuilt from the "Keep me signed in" cookie, and the test-site hand-over.
 * Each reaches only the acceptance page and the places that stay open, on
 * every kind of request (pages, forms, the analytics download, the JSON link
 * form). The data download, the download itself and the deletion request work
 * without accepting. API keys pause and resume. Without migration 056's
 * columns nobody is held back. A global administrator made like the
 * installer's one can accept and reach the staff pages.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #365
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

if (!isset($db) || !($db instanceof mysqli)) // No database to test against.
{
    return; // Skip the file.
}

if (!function_exists('g2mlApiPlanTest_user')) // The API helpers, which also load the key functions.
{
    require_once __DIR__ . '/api_plan_access_test.php'; // Load them.
}

if (!function_exists('g2mlDebugTest_site')) // The shared copy of the site.
{
    require_once __DIR__ . '/debug_access_test.php'; // Load its helpers.
}

require_once dirname(__DIR__, 2) . '/web/_functions/terms.php'; // The code under test.

/**
 * Make an account look like one that never accepted the Terms: moved from the
 * old service, made before #355, or made by the installer.
 *
 * @param  mysqli $db       The test database.
 * @param  int    $userUID  The account.
 * @return void
 */
function g2mlTermsIt_pending(mysqli $db, int $userUID): void
{
    $statement = $db->prepare('UPDATE `tblUsers` SET `termsAcceptedAt` = NULL, `termsVersion` = NULL WHERE `userUID` = ?'); // Emptied.
    $statement->bind_param('i', $userUID); // Which account.
    $statement->execute(); // Done.
    $statement->close(); // Finished.
}

/**
 * The account's two acceptance values.
 *
 * @param  mysqli $db       The test database.
 * @param  int    $userUID  The account.
 * @return array{termsAcceptedAt: ?string, termsVersion: ?string}
 */
function g2mlTermsIt_acceptance(mysqli $db, int $userUID): array
{
    $statement = $db->prepare('SELECT `termsAcceptedAt`, `termsVersion` FROM `tblUsers` WHERE `userUID` = ?'); // The two columns.
    $statement->bind_param('i', $userUID); // Which account.
    $statement->execute(); // Run.
    $row = $statement->get_result()->fetch_assoc(); // The row.
    $statement->close(); // Finished.

    return $row; // Both values.
}

/**
 * The Location header of an answer, or ''.
 *
 * @param  array{headers: string} $response  An answer.
 * @return string
 */
function g2mlTermsIt_location(array $response): string
{
    if (preg_match('/^Location: ([^\r\n]*)/mi', $response['headers'], $found) !== 1) // None.
    {
        return ''; // No redirect.
    }

    return trim($found[1]); // Where to.
}

/**
 * Whether an answer sent the person to this site's acceptance page.
 *
 * @param  array{status: int, headers: string} $response  An answer.
 * @return bool
 */
function g2mlTermsIt_sentToAccept(array $response): bool
{
    return ($response['status'] === 303 && str_starts_with(g2mlTermsIt_location($response), '/accept-terms')); // A 303 to the page.
}

/**
 * Sign in with a password on the main site, as a browser does. Returns the
 * signed-in PHP session number.
 *
 * @param  mysqli $db        The test database.
 * @param  string $email     The account's address.
 * @param  string $password  Its password.
 * @return string
 */
function g2mlTermsIt_signIn(mysqli $db, string $email, string $password = 'Signin-368-Password!'): string
{
    g2mlCaptchaTest_forgetAttempts($db); // No CAPTCHA from earlier failed attempts.

    $page  = g2mlSignInIt_request('main', 'go2my.link', '/index.php?route=login'); // The sign-in page.
    $sid   = g2mlSignInIt_cookieValue($page, 'G2ML_SESSION'); // Its session.
    $token = g2mlSignInIt_token($page['body'], 'id="login-form"'); // Its form token.

    $signedIn = g2mlSignInIt_request('main', 'go2my.link', '/index.php?route=login', ['_csrf_token' => $token, 'email' => $email, 'password' => $password], 'G2ML_SESSION=' . $sid); // Signed in.
    assert_same(302, $signedIn['status'], 'The password sign-in failed: ' . $signedIn['body']); // Sent on.
    assert_same('https://admin.go2my.link/', g2mlTermsIt_location($signedIn)); // To the dashboard, as before.

    $newSid = g2mlSignInIt_cookieValue($signedIn, 'G2ML_SESSION'); // The new session number.
    assert_true($newSid !== '', 'No session after signing in'); // There is one.

    return $newSid; // Signed in.
}

/**
 * A running sign-in for an account: a database row and the PHP session that
 * holds it, as one made before this code arrived would be.
 *
 * @param  mysqli $db       The test database.
 * @param  int    $userUID  The account.
 * @param  string $role     Its role.
 * @return string           The Cookie header to send.
 */
function g2mlTermsIt_running(mysqli $db, int $userUID, string $role): string
{
    $token = g2mlSignInIt_row($db, $userUID, ['ticked' => 0]); // An unticked sign-in on the live copy.

    return 'G2ML_SESSION=' . g2mlSignInIt_session($token, $userUID, $role); // Its session.
}

/**
 * The version of the Terms the site will save now: the legal.terms_version
 * setting, or 1.0 when it is not set.
 *
 * @param  mysqli $db  The test database.
 * @return string
 */
function g2mlTermsIt_version(mysqli $db): string
{
    $row = $db->query("SELECT `settingValue` FROM `tblSettings` WHERE `settingID` = 'legal.terms_version' AND `settingScope` = 'System'")->fetch_assoc(); // The setting.

    if (!is_array($row) || trim((string) $row['settingValue']) === '') // Not set.
    {
        return '1.0'; // The code's fallback.
    }

    return trim((string) $row['settingValue']); // As set.
}

test('#365: a password sign-in reaches only the acceptance page; one box is not enough; both save the date and version and carry on', function () use ($db): void
{
    g2mlGateTest_mark(''); // The address decides: go2my.link is the live copy.

    $person = g2mlSignInIt_user($db, 'User'); // An account.
    g2mlTermsIt_pending($db, $person['uid']); // That never accepted.
    $cookie = 'G2ML_SESSION=' . g2mlTermsIt_signIn($db, $person['email']); // Signed in with the password.

    $home = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php', [], $cookie); // The dashboard.
    assert_true(g2mlTermsIt_sentToAccept($home), 'The dashboard opened: ' . $home['status']); // Sent to accept.
    assert_same('/accept-terms', g2mlTermsIt_location($home)); // The home page needs no way back.
    assert_contains('Cache-Control: no-store', $home['headers']); // Never stored.

    $links = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=links', [], $cookie); // A dashboard page.
    assert_true(g2mlTermsIt_sentToAccept($links), 'The links page opened'); // Sent to accept.
    assert_same('/accept-terms?redirect=' . rawurlencode('/index.php?route=links'), g2mlTermsIt_location($links)); // With the way back.

    $page = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=accept-terms&redirect=' . rawurlencode('/index.php?route=links'), [], $cookie); // The acceptance page.
    assert_same(200, $page['status']); // Shown.
    assert_contains('id="terms-accept-form"', $page['body']); // The form.
    assert_contains('name="accept_terms" required>', $page['body']); // The Terms box, not ticked for them.
    assert_contains('name="confirm_age" required>', $page['body']); // The age box, not ticked for them.
    assert_contains('href="https://go2my.link/legal/terms"', $page['body']); // The Terms, on the main site.
    assert_contains('href="https://go2my.link/legal/privacy"', $page['body']); // The Privacy Policy.
    assert_contains('href="/privacy/export"', $page['body']); // The data download stays open.
    assert_contains('href="/privacy/delete"', $page['body']); // So does deletion.
    assert_contains('href="/logout"', $page['body']); // And signing out, on this site's own sign-out page (#372).
    assert_contains('name="redirect" value="/index.php?route=links"', $page['body']); // The way back is kept.
    assert_contains('href="/accept-terms"', $page['body']); // The menu offers the page...
    assert_false(str_contains($page['body'], 'admin.go2my.link/links"'), 'The menu offers closed pages'); // ...and not the closed ones.

    $token = g2mlSignInIt_token($page['body'], 'id="terms-accept-form"'); // The form token.
    $half  = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=accept-terms', ['_csrf_token' => $token, 'accept_terms' => '1', 'redirect' => '/index.php?route=links'], $cookie); // One box only.
    assert_same(200, $half['status']); // Shown again.
    assert_contains('role="alert"', $half['body']); // A message is announced.
    assert_contains('id="terms-confirm-age-error"', $half['body']); // Beside the age box.
    assert_contains('aria-describedby="terms-confirm-age-error"', $half['body']); // And tied to it.
    assert_contains('name="accept_terms" required checked', $half['body']); // The tick is kept.
    assert_same(null, g2mlTermsIt_acceptance($db, $person['uid'])['termsAcceptedAt']); // Nothing saved.

    $done = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=accept-terms', ['_csrf_token' => g2mlSignInIt_token($half['body'], 'id="terms-accept-form"'), 'accept_terms' => '1', 'confirm_age' => '1', 'redirect' => '/index.php?route=links'], $cookie); // Both boxes.
    assert_same(303, $done['status'], $done['body']); // Sent on.
    assert_same('/index.php?route=links', g2mlTermsIt_location($done)); // Back where they were going.

    $saved = g2mlTermsIt_acceptance($db, $person['uid']); // What was saved.
    assert_true($saved['termsAcceptedAt'] !== null, 'No date was saved'); // A date.
    assert_same(g2mlTermsIt_version($db), $saved['termsVersion']); // The current version.

    $record = $db->query("SELECT CAST(`logData` AS CHAR) AS `data` FROM `tblActivityLog` WHERE `logAction` = 'terms' AND `logStatus` = 'accepted' AND `userUID` = " . $person['uid'])->fetch_all(MYSQLI_ASSOC); // The activity record.
    assert_same(1, count($record), 'No activity record of the acceptance'); // One.
    assert_contains('next_sign_in', $record[0]['data']); // Says how.

    $after = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=links', [], $cookie); // The links page now.
    assert_same(200, $after['status'], 'The links page is still closed after accepting'); // Open.
    assert_contains('admin.go2my.link/links"', $after['body']); // The full menu is back.

    $again = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=accept-terms', [], $cookie); // The page again.
    assert_same(303, $again['status']); // Not shown.
    assert_same('/', g2mlTermsIt_location($again)); // Straight to the dashboard.

    $first = $saved['termsAcceptedAt']; // The first date.
    assert_same('already', g2ml_termsRecordAcceptance($person['uid'])); // A second save changes nothing.
    assert_same($first, g2mlTermsIt_acceptance($db, $person['uid'])['termsAcceptedAt']); // The first date stays.
});

test('#365: a sign-in already running is held back on every closed page, form, export and JSON route, but not on the open ones', function () use ($db): void
{
    $person = g2mlSignInIt_user($db, 'User'); // An account.
    g2mlTermsIt_pending($db, $person['uid']); // That never accepted.
    $cookie = g2mlTermsIt_running($db, $person['uid'], 'User'); // Signed in before this code arrived.

    foreach (['', 'links', 'links/create', 'links/edit', 'analytics', 'linkspage', 'linkspage/create', 'org', 'org/members', 'api-keys'] as $route) // Closed dashboard pages.
    {
        $answer = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=' . $route, [], $cookie); // Asked for.
        assert_true(g2mlTermsIt_sentToAccept($answer), 'Dashboard "' . $route . '" was not closed: ' . $answer['status']); // Closed.
    }

    $form = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=links/create', ['destination_url' => 'https://example.com/365', '_csrf_token' => 'x'], $cookie); // A form sent to a closed page.
    assert_true(g2mlTermsIt_sentToAccept($form), 'A form reached a closed page'); // Closed.

    $export = g2mlSignInIt_request('admin', 'admin.go2my.link', '/analytics-export.php?format=csv', [], $cookie); // The analytics download.
    assert_true(g2mlTermsIt_sentToAccept($export), 'The analytics download was not closed'); // Closed.
    assert_false(str_contains($export['headers'], 'Content-Disposition'), 'A file was sent'); // No file.
    assert_same('/accept-terms', g2mlTermsIt_location($export)); // A script is not a page to come back to.

    $tricked = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=privacy&route=links', [], $cookie); // An open page in front, the links page last.
    assert_true(g2mlTermsIt_sentToAccept($tricked), 'Two routes got round the check'); // Closed: PHP keeps the last one.

    $json = g2mlGateTest_request('main', 'go2my.link', '/api/create/index.php', ['url' => 'https://example.com/365'], $cookie, ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']); // The home page's link form, by script.
    assert_same(403, $json['status'], 'The link form was not refused: ' . $json['body']); // Refused.
    $decoded = json_decode($json['body'], true); // The answer.
    assert_same(false, $decoded['success']); // Not done.
    assert_contains('Accept the Terms first', $decoded['error']); // Says what to do.

    foreach (['', 'test-sites', 'invite', 'login', 'register', 'info'] as $route) // Closed main-site pages.
    {
        $answer = g2mlSignInIt_request('main', 'go2my.link', '/index.php?route=' . $route, [], $cookie); // Asked for.
        assert_true(g2mlTermsIt_sentToAccept($answer), 'Main site "' . $route . '" was not closed: ' . $answer['status']); // Closed.
    }

    foreach (['accept-terms', 'privacy', 'privacy/export', 'privacy/delete', 'privacy/consent', 'profile', 'profile/sessions', 'display'] as $route) // Open dashboard pages.
    {
        $answer = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=' . $route, [], $cookie); // Asked for.
        assert_same(200, $answer['status'], 'Dashboard "' . $route . '" is not open'); // Open.
    }

    foreach (['accept-terms', 'legal/terms', 'legal/privacy', 'help', 'contact', 'display', 'about'] as $route) // Open main-site pages.
    {
        $answer = g2mlSignInIt_request('main', 'go2my.link', '/index.php?route=' . $route, [], $cookie); // Asked for.
        assert_same(200, $answer['status'], 'Main site "' . $route . '" is not open'); // Open.
    }

    $emailed = g2mlSignInIt_request('main', 'go2my.link', '/index.php?route=organisation-choice&token=' . str_repeat('ab', 32), [], $cookie); // The e-mailed organisation choice.
    assert_false(g2mlTermsIt_sentToAccept($emailed), 'The e-mailed organisation choice was closed'); // Open.

    $forgot = g2mlSignInIt_request('main', 'go2my.link', '/index.php?route=forgot-password', [], $cookie); // "Forgotten password" while signed in.
    assert_same('https://admin.go2my.link/profile', g2mlTermsIt_location($forgot)); // To the profile, which is open.

    $onMain = g2mlSignInIt_request('main', 'go2my.link', '/index.php?route=accept-terms', [], $cookie); // The page on the main site.
    assert_contains('href="/legal/terms"', $onMain['body']); // The Terms on this same site.
    assert_contains('href="https://admin.go2my.link/privacy/export"', $onMain['body']); // The download on the dashboard.

    $evil = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=accept-terms', ['_csrf_token' => g2mlSignInIt_token(g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=accept-terms', [], $cookie)['body'], 'id="terms-accept-form"'), 'accept_terms' => '1', 'confirm_age' => '1', 'redirect' => '//evil.example/'], $cookie); // Accepted, with a way back to another site.
    assert_same(303, $evil['status']); // Accepted.
    assert_same('/', g2mlTermsIt_location($evil)); // Never to another site.
});

test('#365: without accepting, the data download, the file itself and a deletion request all work, and signing out ends the sign-in', function () use ($db): void
{
    $person = g2mlSignInIt_user($db, 'User'); // An account.
    g2mlTermsIt_pending($db, $person['uid']); // That never accepted.
    $cookie = g2mlTermsIt_running($db, $person['uid'], 'User'); // Signed in.

    try
    {
        $exportPage = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=privacy/export', [], $cookie); // The download page.
        $asked      = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=privacy/export', ['_csrf_token' => g2mlSignInIt_token($exportPage['body'], 'action="/privacy/export"')], $cookie); // Ask for a copy.
        assert_false(g2mlTermsIt_sentToAccept($asked), 'Asking for a copy was refused'); // Allowed.

        $row = $db->query("SELECT `requestUID` FROM `tblDataDeletionRequests` WHERE `requestType` = 'export' AND `userUID` = " . $person['uid'] . " ORDER BY `requestUID` DESC LIMIT 1")->fetch_assoc(); // The copy.
        assert_true(is_array($row), 'No copy was made'); // Made.

        $file = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=privacy/export&download=' . (int) $row['requestUID'], [], $cookie); // The file.
        assert_same(200, $file['status'], 'The file was not sent'); // Sent.
        assert_contains('Content-Disposition: attachment', $file['headers']); // As a download.

        $deletePage = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=privacy/delete', [], $cookie); // The deletion page.
        assert_same(1, preg_match('/name="link_choice"\s+id="[^"]*"\s+value="([^"]+)"/', $deletePage['body'], $choice), 'No link choice on the page'); // The first choice.
        $deleted = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=privacy/delete', ['_csrf_token' => g2mlSignInIt_token($deletePage['body'], 'name="confirm_password"'), 'link_choice' => $choice[1], 'confirm_password' => 'Signin-368-Password!', 'delete_reason' => ''], $cookie); // Ask for deletion.
        assert_false(g2mlTermsIt_sentToAccept($deleted), 'The deletion request was refused'); // Allowed.

        $pending = $db->query("SELECT COUNT(*) AS `n` FROM `tblDataDeletionRequests` WHERE `requestType` = 'deletion' AND `status` = 'pending' AND `userUID` = " . $person['uid'])->fetch_assoc(); // The request.
        assert_same(1, (int) $pending['n'], 'No deletion request was made'); // Made.

        $out = g2mlDebugTest_signOut('main', 'go2my.link', $cookie)['out']; // Sign out, with the button's form (#372).
        assert_same(303, $out['status']); // Done.
        assert_same('/?logged_out=1', g2mlTermsIt_location($out)); // To the home page.

        $gone = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=privacy', [], $cookie); // The old session.
        assert_true(g2mlSignInIt_sentToSignIn($gone), 'Still signed in after signing out'); // Signed out.
    }
    finally
    {
        $db->query('DELETE FROM `tblDataDeletionRequests` WHERE `userUID` = ' . $person['uid']); // The requests.
    }
});

test('#365: a sign-in rebuilt from the "Keep me signed in" cookie is held back too, and keeps its cookie', function () use ($db): void
{
    $person = g2mlSignInIt_user($db, 'User'); // An account.
    g2mlTermsIt_pending($db, $person['uid']); // That never accepted.
    $kept = g2mlSignInIt_row($db, $person['uid']); // A ticked sign-in on the live copy.

    $answer = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=links', [], 'G2ML_SIGNIN=' . $kept); // The cookie alone.
    assert_true(g2mlTermsIt_sentToAccept($answer), 'The cookie got round the check: ' . $answer['status']); // Held back.
    assert_false(g2mlSignInIt_deletes($answer, 'G2ML_SIGNIN'), 'The cookie was deleted'); // Kept: the person is signed in.

    $sid  = g2mlSignInIt_cookieValue($answer, 'G2ML_SESSION'); // The rebuilt session.
    $page = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=accept-terms', [], 'G2ML_SESSION=' . $sid); // The acceptance page.
    assert_same(200, $page['status'], 'The rebuilt sign-in cannot reach the acceptance page'); // Shown.

    $cookieAgain = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=api-keys', [], 'G2ML_SIGNIN=' . $kept); // The cookie alone again, a new browser session.
    assert_true(g2mlTermsIt_sentToAccept($cookieAgain), 'A second rebuild got round the check'); // Held back.
});

test('#365: the test-site hand-over signs the person in, then holds them on the acceptance page of that address', function () use ($db): void
{
    g2mlGateTest_mark(''); // The address decides.

    $from   = ['Origin' => 'https://alpha.go2my.link']; // As a browser posts it from the main test site.
    $person = g2mlGateTest_user($db, 'User'); // An account.
    g2mlGateTest_name($db, $person['uid'], 'alpha'); // Named for alpha.
    $cookie = 'G2ML_SESSION_ALPHA=' . g2mlGateTest_session($db, $person['uid'], 'User'); // Signed in on the main test site.

    $choices  = g2mlGateTest_request('main', 'alpha.go2my.link', '/index.php?route=test-sites', [], $cookie); // The page of addresses, while accepted.
    $made     = g2mlGateTest_request('main', 'alpha.go2my.link', '/index.php?route=test-sites', ['site' => 'admin', '_csrf_token' => g2mlGateTest_token($choices['body'], 'value="admin"')], $cookie); // A hand-over.
    assert_same(1, preg_match('/name="g2ml_test_handover" value="([0-9a-f]{64}\.[0-9a-f]{64})"/', $made['body'], $found), 'No hand-over was made'); // Made.

    g2mlTermsIt_pending($db, $person['uid']); // Now treated as never having accepted.

    $offered = g2mlGateTest_request('main', 'alpha.go2my.link', '/index.php?route=test-sites', [], $cookie); // The page of addresses again.
    assert_true(g2mlTermsIt_sentToAccept($offered), 'The hand-over page stayed open'); // Closed: no new hand-over.

    $used = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', '/index.php', ['g2ml_test_handover' => $found[1]], '', $from); // The earlier hand-over, used.
    assert_same(303, $used['status']); // Signed in there.
    $adminSid = g2mlGateTest_setCookie($used, 'G2ML_SESSION_ALPHA'); // Its session.

    $home = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', '/index.php', [], 'G2ML_SESSION_ALPHA=' . $adminSid); // That address's dashboard.
    assert_true(g2mlTermsIt_sentToAccept($home), 'The hand-over got round the check: ' . $home['status']); // Held back, on that address.

    $page = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', '/index.php?route=accept-terms', [], 'G2ML_SESSION_ALPHA=' . $adminSid); // Its acceptance page.
    assert_same(200, $page['status']); // Shown there.
    assert_contains('href="https://go2my.link/legal/terms"', $page['body']); // The Terms on the live site, which needs no sign-in.
});

test('#365: an API key is paused while its owner has not accepted, says why, writes nothing, and works again after', function () use ($db): void
{
    $ownerUID = g2mlApiPlanTest_user('[default]', 'GlobalAdmin'); // An owner never limited by plan.
    $created  = g2ml_apiGenerateKey($ownerUID, '[default]', 'Terms 365', ['urls:read'], null); // A key.
    assert_true($created['success']); // Made.
    assert_same(200, g2mlApiPlanTest_call($created['plaintextKey'], 'ping')['status']); // It works.

    $before = $db->query('SELECT * FROM `tblAPIKeys` WHERE `apiKeyUID` = ' . (int) $created['apiKeyUID'])->fetch_assoc(); // The stored key.
    g2mlTermsIt_pending($db, $ownerUID); // The owner never accepted.

    $reason = null; // Filled in by the check.
    assert_same(null, g2ml_apiVerifyKey($created['plaintextKey'], $reason)); // Refused.
    assert_same('terms_pending', $reason); // With the reason.

    $wrongReason = 'left over'; // Filled in by the check.
    assert_same(null, g2ml_apiVerifyKey(substr($created['plaintextKey'], 0, -4) . 'zzzz', $wrongReason)); // A wrong secret.
    assert_same(null, $wrongReason); // Learns nothing.

    $answer = g2mlApiPlanTest_call($created['plaintextKey'], 'ping'); // Over the network.
    assert_same(401, $answer['status']); // Refused.
    assert_same(g2ml_apiKeyTermsMessage(), $answer['body']['error']['message']); // Says why.

    $mark = null; // The list's mark for this key.

    foreach (g2ml_apiListKeys('[default]') as $listed) // The organisation's keys.
    {
        if ((int) $listed['apiKeyUID'] === (int) $created['apiKeyUID']) // This one.
        {
            $mark = (int) $listed['ownerTermsPending']; // Its mark.
        }
    }

    assert_same(1, $mark); // Shown as paused.
    assert_same($before, $db->query('SELECT * FROM `tblAPIKeys` WHERE `apiKeyUID` = ' . (int) $created['apiKeyUID'])->fetch_assoc()); // Nothing written to the key.

    $db->query('UPDATE `tblUsers` SET `termsAcceptedAt` = NOW() WHERE `userUID` = ' . $ownerUID); // Accepted.
    assert_same(200, g2mlApiPlanTest_call($created['plaintextKey'], 'ping')['status']); // Works again.
});

test('#365: before migration 056 nobody is held back, no key is paused, and the acceptance page sends people on', function () use ($db): void
{
    $person   = g2mlSignInIt_user($db, 'User'); // An account.
    $cookie   = g2mlTermsIt_running($db, $person['uid'], 'User'); // Signed in.
    $ownerUID = g2mlApiPlanTest_user('[default]', 'GlobalAdmin'); // A key owner.
    $created  = g2ml_apiGenerateKey($ownerUID, '[default]', 'Terms 365 old', ['urls:read'], null); // A key.

    $db->query('ALTER TABLE `tblUsers` DROP COLUMN `termsVersion`, DROP COLUMN `termsAcceptedAt`'); // As a database before the migration.

    try
    {
        assert_same('unknown', g2ml_termsAcceptanceState($person['uid'])); // Cannot tell.

        $home = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=links', [], $cookie); // A closed page, normally.
        assert_same(200, $home['status'], 'Someone was held back without the columns'); // Open.

        $page = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=accept-terms', [], $cookie); // The acceptance page.
        assert_same(303, $page['status']); // Not shown.
        assert_same('/', g2mlTermsIt_location($page)); // On to the dashboard.

        $reason = null; // Filled in by the check.
        assert_true(g2ml_apiVerifyKey($created['plaintextKey'], $reason) !== null, 'A key was paused without the columns'); // Works.
        assert_same(null, $reason); // No reason.
        assert_same('unknown', g2ml_termsRecordAcceptance($person['uid'])); // Nowhere to save it.
    }
    finally
    {
        $db->query("ALTER TABLE `tblUsers` ADD COLUMN `termsAcceptedAt` DATETIME DEFAULT NULL COMMENT 'When the Terms were accepted at sign-up (#355); NULL if never recorded' AFTER `displayPrefs`, ADD COLUMN `termsVersion` VARCHAR(50) DEFAULT NULL COMMENT 'Which version of the Terms was accepted (#355); NULL if never recorded' AFTER `termsAcceptedAt`"); // Put back as the schema has them.
        $db->query('UPDATE `tblUsers` SET `termsAcceptedAt` = NOW() WHERE `userUID` IN (' . $person['uid'] . ', ' . $ownerUID . ')'); // These two accepted again, as their helpers made them.
    }
});

test('#365: a global administrator made like the installer\'s first one can accept and then finish setting up the staff pages', function () use ($db): void
{
    $admin = g2mlSignInIt_user($db, 'GlobalAdmin'); // A global administrator.
    g2mlTermsIt_pending($db, $admin['uid']); // With no acceptance, as the installer makes it.
    $cookie = 'G2ML_SESSION=' . g2mlTermsIt_signIn($db, $admin['email']); // Signed in with the password.

    $staff = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=staff/timed-jobs', [], $cookie); // A staff page.
    assert_true(g2mlTermsIt_sentToAccept($staff), 'A staff page opened before accepting'); // Held back.
    assert_same('/accept-terms?redirect=' . rawurlencode('/index.php?route=staff/timed-jobs'), g2mlTermsIt_location($staff)); // With the way back.

    $page = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=accept-terms&' . substr(g2mlTermsIt_location($staff), strlen('/accept-terms?')), [], $cookie); // The acceptance page, as the clean address /accept-terms opens it on the real server.
    assert_same(200, $page['status'], 'The administrator cannot reach the acceptance page'); // Shown.

    $done = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=accept-terms', ['_csrf_token' => g2mlSignInIt_token($page['body'], 'id="terms-accept-form"'), 'accept_terms' => '1', 'confirm_age' => '1', 'redirect' => '/index.php?route=staff/timed-jobs'], $cookie); // Both boxes.
    assert_same('/index.php?route=staff/timed-jobs', g2mlTermsIt_location($done)); // Back to the staff page.

    $after = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=staff/timed-jobs', [], $cookie); // The staff page now.
    assert_same(200, $after['status'], 'The staff page is still closed after accepting'); // Open.
});

test('#365 review: someone who has not accepted can correct their name on the profile page (D-109), and nothing else opens with it', function () use ($db): void
{
    $person = g2mlSignInIt_user($db, 'User'); // An account.
    g2mlTermsIt_pending($db, $person['uid']); // That never accepted.
    $cookie = g2mlTermsIt_running($db, $person['uid'], 'User'); // Signed in.

    $page = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=profile', [], $cookie); // The profile page.
    assert_same(200, $page['status'], 'The profile page is closed'); // Open.

    $saved = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=profile', ['_csrf_token' => g2mlSignInIt_token($page['body'], 'value="profile_info"'), 'form_type' => 'profile_info', 'first_name' => 'Corrected', 'last_name' => 'Name', 'display_name' => '', 'timezone' => 'Europe/London'], $cookie); // A corrected name.
    assert_false(g2mlTermsIt_sentToAccept($saved), 'Saving the profile was refused'); // Allowed.

    $row = $db->query('SELECT `firstName`, `lastName`, `timezone`, `termsAcceptedAt` FROM `tblUsers` WHERE `userUID` = ' . $person['uid'])->fetch_assoc(); // The account now.
    assert_same('Corrected', $row['firstName']); // Saved.
    assert_same('Name', $row['lastName']); // Saved.
    assert_same('Europe/London', $row['timezone']); // Saved.
    assert_same(null, $row['termsAcceptedAt']); // Still not accepted.

    $devices = g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=profile/sessions', [], $cookie); // Signed-in devices.
    assert_same(200, $devices['status'], 'The devices page is closed'); // Open.

    foreach (['api-keys', 'org/settings', 'links/create'] as $route) // Still closed.
    {
        assert_true(g2mlTermsIt_sentToAccept(g2mlSignInIt_request('admin', 'admin.go2my.link', '/index.php?route=' . $route, [], $cookie)), $route . ' opened with the profile'); // Closed.
    }
});
