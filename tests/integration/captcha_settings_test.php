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
 * Integration tests — the staff page for the anti-robot check keys (#374)
 * ============================================================================
 *
 * Real requests to the temporary copy of the site made by
 * debug_access_test.php, against the test database: who is refused, the secret
 * stored encrypted and read back, never printed or logged, the confirmations,
 * and a test copy that may only look. The captcha settings are put back as
 * they were after each test. No request is made to a CAPTCHA provider.
 *
 * Uses g2mlGateTest_request(), g2mlGateTest_user(), g2mlGateTest_session(),
 * g2mlGateTest_token() and g2mlGateTest_mark() from test_gate_test.php, which
 * the runner loads before any test runs.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #374
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

if (!isset($db) || !($db instanceof mysqli)) // No database to test against.
{
    return; // Skip the file.
}

require_once dirname(__DIR__, 2) . '/web/_functions/captcha_settings.php'; // The functions under test.

const G2ML_CAPTCHA_PAGE_PATH = '/index.php?route=staff/captcha'; // The staff page.

/**
 * Run with the captcha settings empty and the copy marked as given; afterwards put
 * both back.
 */
function g2mlCaptchaPageTest_run(mysqli $db, string $channel, callable $test): void
{
    $rows = $db->query("SELECT `settingUID`, `settingValue` FROM `tblSettings` WHERE `settingID` IN ('captcha.turnstile_site_key', 'captcha.turnstile_secret_key', 'captcha.recaptcha_site_key', 'captcha.recaptcha_secret_key', 'captcha.provider')")->fetch_all(MYSQLI_ASSOC); // As they were.
    assert_same(5, count($rows)); // Seeded.
    $db->query("UPDATE `tblSettings` SET `settingValue` = '' WHERE `settingID` LIKE 'captcha.%\\_key' OR `settingID` = 'captcha.provider'"); // Start empty.
    g2mlGateTest_mark($channel); // Which copy.

    try
    {
        $test(); // The test.
    }
    finally
    {
        g2mlGateTest_mark(''); // Back to unmarked.
        $statement = $db->prepare('UPDATE `tblSettings` SET `settingValue` = ? WHERE `settingUID` = ?'); // Put back.

        foreach ($rows as $row) // Each setting.
        {
            $statement->bind_param('si', $row['settingValue'], $row['settingUID']); // Its value.
            $statement->execute(); // Written.
        }

        $statement->close(); // Done.
    }
}

/**
 * The stored text of one captcha setting.
 */
function g2mlCaptchaPageTest_stored(mysqli $db, string $name): string
{
    $statement = $db->prepare("SELECT `settingValue` FROM `tblSettings` WHERE `settingID` = ? AND `settingScope` = 'System'"); // The row.
    $statement->bind_param('s', $name); // Which.
    $statement->execute(); // Asked.
    $value = (string) $statement->get_result()->fetch_row()[0]; // Its text.
    $statement->close(); // Done.

    return $value; // As stored.
}

/**
 * Send one of the page's forms: open the page, take that form's token, post,
 * and follow the redirect after a success.
 *
 * @return array{post: array, page: array}  The answer to the POST and the page shown.
 */
function g2mlCaptchaPageTest_send(string $cookie, string $provider, array $fields): array
{
    $marker = 'name="captcha_site_key"'; // The save form.

    if ($fields['change'] === 'choose') // The chooser.
    {
        $marker = 'value="choose"'; // Its hidden field.
    }
    elseif ($fields['change'] !== 'save') // The removal form.
    {
        $marker = 'value="remove_both"'; // Its button.
    }

    $page  = g2mlGateTest_request('admin', 'admin.go2my.link', G2ML_CAPTCHA_PAGE_PATH, [], $cookie); // The page.
    $token = g2mlGateTest_token($page['body'], $marker, 'name="provider" value="' . $provider . '"'); // That form's token.
    assert_true($token !== '', 'no token for the ' . $provider . ' form'); // Found.

    $fields = array_merge(['provider' => $provider, '_csrf_token' => $token], $fields); // The whole form.
    $post   = g2mlGateTest_request('admin', 'admin.go2my.link', G2ML_CAPTCHA_PAGE_PATH, $fields, $cookie); // Sent.
    $shown  = $post; // What the person sees.

    if ($post['status'] === 303) // Saved: follow the redirect.
    {
        $shown = g2mlGateTest_request('admin', 'admin.go2my.link', G2ML_CAPTCHA_PAGE_PATH, [], $cookie); // The result.
    }

    return ['post' => $post, 'page' => $shown]; // Both.
}

test('#374: only a global administrator, according to the database, may use the page', function () use ($db): void
{
    g2mlCaptchaPageTest_run($db, 'live', function () use ($db): void
    {
        $nobody = g2mlGateTest_request('admin', 'admin.go2my.link', G2ML_CAPTCHA_PAGE_PATH); // Not signed in.
        assert_true($nobody['status'] !== 200 && !str_contains($nobody['body'], 'captcha_secret_key'), 'signed out: ' . $nobody['status']); // Turned away.

        foreach ([['User', 'User'], ['Admin', 'Admin'], ['User', 'GlobalAdmin'], ['Admin', 'GlobalAdmin']] as $roles) // The last two: demoted since signing in.
        {
            $person = g2mlGateTest_user($db, $roles[0]); // The database role.
            $cookie = 'G2ML_SESSION=' . g2mlGateTest_session($db, $person['uid'], $roles[1]); // The session role.
            $seen   = g2mlGateTest_request('admin', 'admin.go2my.link', G2ML_CAPTCHA_PAGE_PATH, [], $cookie); // The page.
            assert_same(403, $seen['status'], implode('/', $roles)); // Refused.
            assert_false(str_contains($seen['body'], 'captcha_secret_key'), 'a form was shown to ' . implode('/', $roles)); // No form.

            // Since #368 a changed role gives the session a new number on its first
            // request, so the second request needs a sign-in of its own.
            $cookie = 'G2ML_SESSION=' . g2mlGateTest_session($db, $person['uid'], $roles[1]); // Signed in again.
            $sent = g2mlGateTest_request('admin', 'admin.go2my.link', G2ML_CAPTCHA_PAGE_PATH, ['change' => 'save', 'provider' => 'turnstile', 'captcha_site_key' => 'intruder', 'captcha_secret_key' => 'intruder2', '_csrf_token' => 'x'], $cookie); // Tried anyway.
            assert_same(403, $sent['status'], implode('/', $roles)); // Refused.
            assert_same('', g2mlCaptchaPageTest_stored($db, 'captcha.turnstile_site_key')); // Nothing saved.
        }
    });
});

test('#374: the secret is stored encrypted, read back by the forms\' own code, and never shown or logged', function () use ($db): void
{
    g2mlCaptchaPageTest_run($db, 'live', function () use ($db): void
    {
        $staff  = g2mlGateTest_user($db, 'GlobalAdmin'); // The administrator.
        $cookie = 'G2ML_SESSION=' . g2mlGateTest_session($db, $staff['uid'], 'GlobalAdmin'); // Signed in.
        $secret = 'SECRET374' . bin2hex(random_bytes(12)); // Unmistakable.
        $site   = 'SITE374' . bin2hex(random_bytes(6)); // The public key.
        $before = (int) $db->query("SELECT COUNT(*) FROM `tblActivityLog` WHERE `logAction` = 'captcha_settings_changed'")->fetch_row()[0]; // Records so far.

        $saved = g2mlCaptchaPageTest_send($cookie, 'turnstile', ['change' => 'save', 'captcha_site_key' => $site, 'captcha_secret_key' => $secret]); // Save both.
        assert_same(303, $saved['post']['status']); // Saved, then redirected.
        assert_contains('keys for Cloudflare Turnstile are saved', $saved['page']['body']); // Says so.
        assert_contains('The check is on, using Cloudflare Turnstile', $saved['page']['body']); // And how things stand.
        assert_contains('A secret key is set. It is not shown.', $saved['page']['body']); // Only that it is set.
        assert_contains($site, $saved['page']['body']); // The public key is shown.
        assert_false(str_contains($saved['post']['body'] . $saved['post']['headers'] . $saved['page']['body'] . $saved['page']['headers'], $secret), 'the secret was sent back'); // Never.
        assert_contains('Cache-Control: no-store', $saved['page']['headers']); // Not kept.

        $stored = g2mlCaptchaPageTest_stored($db, 'captcha.turnstile_secret_key'); // As stored.
        assert_true($stored !== '' && !str_contains($stored, $secret), 'stored unencrypted'); // Encrypted.
        assert_same($secret, g2ml_decrypt($stored, str_repeat('a1b2c3d4', 8))); // With the temporary copy's encryption key.
        assert_same($site, g2mlCaptchaPageTest_stored($db, 'captcha.turnstile_site_key')); // The public key is plain.
        assert_same(1, (int) $db->query("SELECT `isSensitive` FROM `tblSettings` WHERE `settingID` = 'captcha.turnstile_secret_key' AND `settingScope` = 'System'")->fetch_row()[0]); // Still marked secret.

        // A later request reads it with the forms' own code. The probe page exists
        // only in the temporary copy, and prints a fingerprint, not the secret.
        $folder = g2mlDebugTest_site()['web'] . '/Go2My.Link/public_html/pages/zzcaptcha374'; // The probe.

        if (!is_dir($folder)) // First time.
        {
            mkdir($folder); // Made.
        }

        file_put_contents($folder . '/index.php', "<?php \$c = g2ml_captchaConfig(); echo 'PROBE374|', \$c['state'], '|', \$c['provider'], '|', \$c['siteKey'], '|', hash('sha256', \$c['secretKey']), '|';\n"); // What the forms see.
        $probe = g2mlGateTest_request('main', 'go2my.link', '/index.php?route=zzcaptcha374'); // A new request.
        assert_contains('PROBE374|ready|turnstile|' . $site . '|' . hash('sha256', $secret) . '|', $probe['body']); // The round trip.

        $log = $db->query("SELECT * FROM `tblActivityLog` WHERE `logAction` = 'captcha_settings_changed' ORDER BY `logUID` DESC")->fetch_all(MYSQLI_ASSOC); // The records.
        assert_same($before + 1, count($log)); // One record.
        assert_same($staff['uid'], (int) $log[0]['userUID']); // Who.
        assert_contains('secret_value replaced', (string) $log[0]['logData']); // What.
        $everything = (string) json_encode($log) . (string) json_encode($db->query('SELECT * FROM `tblErrorLog`')->fetch_all(MYSQLI_ASSOC), JSON_INVALID_UTF8_SUBSTITUTE); // Both logs.
        assert_false(str_contains($everything, $secret) || str_contains($everything, $stored), 'a log holds the secret'); // Neither form of it.

        // An empty box keeps the secret.
        $kept = g2mlCaptchaPageTest_send($cookie, 'turnstile', ['change' => 'save', 'captcha_site_key' => $site . 'b', 'captcha_secret_key' => '']); // Only the site key.
        assert_same(303, $kept['post']['status']); // Saved.
        assert_same($stored, g2mlCaptchaPageTest_stored($db, 'captcha.turnstile_secret_key')); // Untouched.
        assert_same($site . 'b', g2mlCaptchaPageTest_stored($db, 'captcha.turnstile_site_key')); // Changed.

        // Refusals do not repeat what was typed in the secret box.
        $typed = 'TYPED374 ' . bin2hex(random_bytes(8)); // A space: not a key.
        $bad   = g2mlCaptchaPageTest_send($cookie, 'turnstile', ['change' => 'save', 'captcha_site_key' => $site, 'captcha_secret_key' => $typed]); // Refused.
        assert_same(200, $bad['post']['status']); // Shown again.
        assert_contains('The secret key may hold only', $bad['page']['body']); // Why.
        assert_contains('aria-invalid="true"', $bad['page']['body']); // The box is marked.
        assert_false(str_contains($bad['page']['body'], substr($typed, 9)), 'the typed secret came back'); // Not repeated.
        assert_false(str_contains($bad['page']['body'], 'value="' . $site . '"'), 'the typed site key was put back'); // Never refilled.
        assert_contains('value="' . $site . 'b"', $bad['page']['body']); // The stored one is shown.

        $unticked = g2mlCaptchaPageTest_send($cookie, 'recaptcha', ['change' => 'save', 'captcha_site_key' => 'HALFSITE374', 'captcha_secret_key' => '']); // Taken: Turnstile still works.
        assert_same(303, $unticked['post']['status']); // No tick needed.
        $empty = g2mlCaptchaPageTest_send($cookie, 'turnstile', ['change' => 'save', 'captcha_site_key' => 'PASTED374', 'captcha_secret_key' => 'bad key']); // Refused.
        assert_false(str_contains($empty['page']['body'], 'PASTED374'), 'the typed site key was put back'); // Never refilled.

        // The stored secret typed into the public box.
        $same = g2mlCaptchaPageTest_send($cookie, 'turnstile', ['change' => 'save', 'captcha_site_key' => $secret, 'captcha_secret_key' => '']); // Refused.
        assert_contains('The site key and a secret key are the same', $same['page']['body']); // Why.
        assert_false(str_contains($same['page']['body'], $secret), 'the secret came back in the public box'); // Not repeated.
        assert_same($site . 'b', g2mlCaptchaPageTest_stored($db, 'captcha.turnstile_site_key')); // Not saved.

        // A bad token changes nothing.
        $forged = g2mlGateTest_request('admin', 'admin.go2my.link', G2ML_CAPTCHA_PAGE_PATH, ['change' => 'remove_both', 'provider' => 'turnstile', 'understood' => '1', '_csrf_token' => 'forged'], $cookie); // Forged.
        assert_contains('Your session has expired', $forged['body']); // Said.
        assert_same($stored, g2mlCaptchaPageTest_stored($db, 'captcha.turnstile_secret_key')); // Still there.
    });
});

test('#374: a save the database refuses changes nothing and shows no unsaved value', function () use ($db): void
{
    g2mlCaptchaPageTest_run($db, 'live', function () use ($db): void
    {
        $staff  = g2mlGateTest_user($db, 'GlobalAdmin'); // The administrator.
        $cookie = 'G2ML_SESSION=' . g2mlGateTest_session($db, $staff['uid'], 'GlobalAdmin'); // Signed in.
        $count  = "SELECT COUNT(*) FROM `tblActivityLog` WHERE `logAction` = 'captcha_settings_changed'"; // Change records.
        $before = (int) $db->query($count)->fetch_row()[0]; // So far.

        // The site key is written first; this trigger then refuses the secret key.
        // https://dev.mysql.com/doc/refman/8.4/en/signal.html
        $db->query('DROP TRIGGER IF EXISTS `trgCaptchaTest374`'); // From a broken run.
        assert_true($db->query("CREATE TRIGGER `trgCaptchaTest374` BEFORE UPDATE ON `tblSettings` FOR EACH ROW BEGIN IF NEW.`settingID` = 'captcha.turnstile_secret_key' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by test 374'; END IF; END") === true, $db->error); // Made.

        try
        {
            $failed = g2mlCaptchaPageTest_send($cookie, 'turnstile', ['change' => 'save', 'captcha_site_key' => 'UNSAVED374SITE', 'captcha_secret_key' => 'UNSAVED374SECRET']); // Save.
        }
        finally
        {
            $db->query('DROP TRIGGER IF EXISTS `trgCaptchaTest374`'); // Removed.
        }

        assert_same(200, $failed['post']['status']); // The page itself, not an error page.
        assert_contains('could not be saved, and nothing was changed', $failed['page']['body']); // Its own message.
        assert_contains('The check is off', $failed['page']['body']); // The stored state.
        assert_contains('No secret key is set.', $failed['page']['body']); // The stored state.
        assert_false(str_contains($failed['page']['body'], 'UNSAVED374'), 'an unsaved value was shown'); // Neither value.
        assert_same('', g2mlCaptchaPageTest_stored($db, 'captcha.turnstile_site_key')); // The first write was undone.
        assert_same('', g2mlCaptchaPageTest_stored($db, 'captcha.turnstile_secret_key')); // Never written.
        assert_same($before, (int) $db->query($count)->fetch_row()[0]); // No record of a change.
    });
});

test('#374: the recovery statement in the deployment guide switches the check off', function () use ($db): void
{
    g2mlCaptchaPageTest_run($db, 'live', function () use ($db): void
    {
        $guide = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/DEPLOYMENT.md'); // The guide.
        $part  = explode('If a wrong key stops you signing in', $guide); // Its section.
        assert_same(2, count($part)); // There once.
        assert_same(1, preg_match('/```sql\n(.*?)```/s', $part[1], $found)); // The statement.
        $db->query("UPDATE `tblSettings` SET `settingValue` = 'WRONG374' WHERE `settingID` LIKE 'captcha.%\\_key'"); // Four wrong keys.
        $db->query("UPDATE `tblSettings` SET `settingValue` = 'recaptcha' WHERE `settingID` = 'captcha.provider'"); // A choice.
        assert_true($db->query($found[1]) === true, $db->error); // As typed into phpMyAdmin.
        assert_same(5, $db->affected_rows); // All five.
        assert_same(1, preg_match('/```sql\n(.*?)```.*?```sql\n(.*?)```/s', $part[1], $both)); // The second statement.
        assert_true($db->query($both[2]) === true, $db->error); // Switch service.
        assert_same('turnstile', g2mlCaptchaPageTest_stored($db, 'captcha.provider')); // Chosen.
    });
});

test('#374: removing keys needs the tick, and a key typed straight into the database is reported', function () use ($db): void
{
    g2mlCaptchaPageTest_run($db, 'live', function () use ($db): void
    {
        $staff  = g2mlGateTest_user($db, 'GlobalAdmin'); // The administrator.
        $cookie = 'G2ML_SESSION=' . g2mlGateTest_session($db, $staff['uid'], 'GlobalAdmin'); // Signed in.
        $db->query("UPDATE `tblSettings` SET `settingValue` = 'PLAIN374secret' WHERE `settingID` = 'captcha.recaptcha_secret_key'"); // As typed in phpMyAdmin.
        $db->query("UPDATE `tblSettings` SET `settingValue` = 'PLAINSITE374' WHERE `settingID` = 'captcha.recaptcha_site_key'"); // Its partner.

        $page = g2mlGateTest_request('admin', 'admin.go2my.link', G2ML_CAPTCHA_PAGE_PATH, [], $cookie); // The page.
        assert_contains('not encrypted the way this site writes it', $page['body']); // Reported.
        assert_false(str_contains($page['body'], 'PLAIN374secret'), 'a plain secret was printed'); // Not shown.

        $unticked = g2mlCaptchaPageTest_send($cookie, 'recaptcha', ['change' => 'remove_secret']); // No tick.
        assert_contains('tick the box', $unticked['page']['body']); // Asked.
        assert_same('PLAIN374secret', g2mlCaptchaPageTest_stored($db, 'captcha.recaptcha_secret_key')); // Kept.

        $secretOnly = g2mlCaptchaPageTest_send($cookie, 'recaptcha', ['change' => 'remove_secret', 'understood' => '1']); // Ticked.
        assert_contains('secret key for Google reCAPTCHA v2 is removed', $secretOnly['page']['body']); // Said.
        assert_contains('Every form that uses the check is being refused now', $secretOnly['page']['body']); // The warning.
        assert_same('', g2mlCaptchaPageTest_stored($db, 'captcha.recaptcha_secret_key')); // Gone.

        $both = g2mlCaptchaPageTest_send($cookie, 'recaptcha', ['change' => 'remove_both', 'understood' => '1']); // The rest.
        assert_contains('Both keys for Google reCAPTCHA v2 are removed', $both['page']['body']); // Said.
        assert_contains('The check is off', $both['page']['body']); // How things stand.
        assert_same('', g2mlCaptchaPageTest_stored($db, 'captcha.recaptcha_site_key')); // Gone.
    });
});

test('#374 D-107: the chooser saves and logs the service, and the forms follow it', function () use ($db): void
{
    g2mlCaptchaPageTest_run($db, 'live', function () use ($db): void
    {
        $staff  = g2mlGateTest_user($db, 'GlobalAdmin'); // The administrator.
        $cookie = 'G2ML_SESSION=' . g2mlGateTest_session($db, $staff['uid'], 'GlobalAdmin'); // Signed in.
        $folder = g2mlDebugTest_site()['web'] . '/Go2My.Link/public_html/pages/zzcaptcha374'; // A page only in the temporary copy.

        if (!is_dir($folder)) // First time.
        {
            mkdir($folder); // Made.
        }

        file_put_contents($folder . '/index.php', "<?php \$c = g2ml_captchaConfig(); echo 'PROBE374|', \$c['state'], '|', \$c['provider'], '|', \$c['siteKey'], '|', hash('sha256', \$c['secretKey']), '|';\n"); // What the forms see.
        $inUse = function (): string // Ask in a new request.
        {
            preg_match('/PROBE374\|([a-z]*)\|([a-z]*)\|/', g2mlGateTest_request('main', 'go2my.link', '/index.php?route=zzcaptcha374')['body'], $found); // The answer.

            return $found[1] . ' ' . $found[2]; // State and provider.
        };

        assert_same(303, g2mlCaptchaPageTest_send($cookie, 'turnstile', ['change' => 'save', 'captcha_site_key' => 'TSITE', 'captcha_secret_key' => 'TSECRET'])['post']['status']); // First pair.

        // A service without both keys cannot be chosen.
        $early = g2mlCaptchaPageTest_send($cookie, 'recaptcha', ['change' => 'choose', 'understood' => '1']); // Too soon.
        assert_contains('cannot be chosen until both of its keys are saved', $early['page']['body']); // Why.
        assert_same('', g2mlCaptchaPageTest_stored($db, 'captcha.provider')); // Not saved.

        // The second pair would not take over, so it needs no tick.
        assert_same(303, g2mlCaptchaPageTest_send($cookie, 'recaptcha', ['change' => 'save', 'captcha_site_key' => 'RSITE', 'captcha_secret_key' => 'RSECRET'])['post']['status']); // Second pair.
        assert_same('ready turnstile', $inUse()); // Unchanged.

        $unticked = g2mlCaptchaPageTest_send($cookie, 'recaptcha', ['change' => 'choose']); // No tick.
        assert_contains('switches the service in use', $unticked['page']['body']); // Asked.
        assert_same('ready turnstile', $inUse()); // Unchanged.

        $count  = "SELECT COUNT(*) FROM `tblActivityLog` WHERE `logAction` = 'captcha_settings_changed'"; // Change records.
        $before = (int) $db->query($count)->fetch_row()[0]; // So far.
        $chosen = g2mlCaptchaPageTest_send($cookie, 'recaptcha', ['change' => 'choose', 'understood' => '1']); // Ticked.
        assert_same(303, $chosen['post']['status']); // Saved.
        assert_contains('Google reCAPTCHA v2 is now the chosen service', $chosen['page']['body']); // Said.
        assert_contains('The chosen service is Google reCAPTCHA v2.', $chosen['page']['body']); // And shown.
        assert_same('recaptcha', g2mlCaptchaPageTest_stored($db, 'captcha.provider')); // Stored.
        assert_same('ready recaptcha', $inUse()); // The forms follow it.
        assert_same($before + 1, (int) $db->query($count)->fetch_row()[0]); // Logged.
        $log = (string) $db->query("SELECT `logData` FROM `tblActivityLog` WHERE `logAction` = 'captcha_settings_changed' ORDER BY `logUID` DESC LIMIT 1")->fetch_row()[0]; // The record.
        assert_contains('chosen_provider set to recaptcha', $log); // What.

        // Removing the chosen service's keys moves to the other, and says so.
        $removed = g2mlCaptchaPageTest_send($cookie, 'recaptcha', ['change' => 'remove_secret', 'understood' => '1']); // Its secret.
        assert_contains('The check is on, using Cloudflare Turnstile', $removed['page']['body']); // The other one.
        assert_contains('Google reCAPTCHA v2 is chosen, but its two keys are not both set', $removed['page']['body']); // Explained.
        assert_same('ready turnstile', $inUse()); // No form refused.

        // A value typed into the database that means nothing: Turnstile first.
        $db->query("UPDATE `tblSettings` SET `settingValue` = 'something' WHERE `settingID` = 'captcha.provider'"); // Nonsense.
        assert_same('ready turnstile', $inUse()); // As before the choice existed.
        $page = g2mlGateTest_request('admin', 'admin.go2my.link', G2ML_CAPTCHA_PAGE_PATH, [], $cookie); // The page.
        assert_contains('The stored choice is not recognised', $page['body']); // Reported.
    });
});

test('#374: a test copy may only look, and refuses every change', function () use ($db): void
{
    g2mlCaptchaPageTest_run($db, 'alpha', function () use ($db): void
    {
        $staff  = g2mlGateTest_user($db, 'GlobalAdmin'); // The administrator.
        $cookie = 'G2ML_SESSION_ALPHA=' . g2mlGateTest_session($db, $staff['uid'], 'GlobalAdmin'); // The test cookie.
        $db->query("UPDATE `tblSettings` SET `settingValue` = 'LIVESITE374' WHERE `settingID` = 'captcha.turnstile_site_key'"); // Live's key.

        $page = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', G2ML_CAPTCHA_PAGE_PATH, [], $cookie); // The page.
        assert_same(200, $page['status']); // Shown.
        assert_contains('looked at here, but not changed', $page['body']); // Says so.
        assert_contains('Site key: LIVESITE374', $page['body']); // Read only.
        assert_false(str_contains($page['body'], 'name="captcha_secret_key"') || str_contains($page['body'], 'value="remove_both"'), 'a form was shown on a test copy'); // No forms.

        foreach (['save', 'remove_secret', 'remove_both', 'choose'] as $change) // Every change.
        {
            $refused = g2mlGateTest_request('admin', 'alpha.admin.go2my.link', G2ML_CAPTCHA_PAGE_PATH, ['change' => $change, 'provider' => 'turnstile', 'captcha_site_key' => 'OTHER', 'captcha_secret_key' => 'OTHERSECRET', 'understood' => '1', '_csrf_token' => 'x'], $cookie); // Tried.
            assert_same(403, $refused['status'], $change); // Refused.
            assert_false(str_contains($refused['body'], 'OTHERSECRET'), $change); // Not repeated.
        }

        assert_false(str_contains($page['body'], 'value="choose"'), 'the chooser was shown on a test copy'); // No chooser.
        assert_contains('No service has been chosen', $page['body']); // Read only.
        assert_same('', g2mlCaptchaPageTest_stored($db, 'captcha.provider')); // Unchanged.
        assert_same('LIVESITE374', g2mlCaptchaPageTest_stored($db, 'captcha.turnstile_site_key')); // Unchanged.
        assert_same('', g2mlCaptchaPageTest_stored($db, 'captcha.turnstile_secret_key')); // Unchanged.
        assert_same(0, (int) $db->query("SELECT COUNT(*) FROM `tblTestCopyValues` WHERE `rowKey` LIKE '%captcha.%'")->fetch_row()[0]); // No value of its own either.
    });
});
