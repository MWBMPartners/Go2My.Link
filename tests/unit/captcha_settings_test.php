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
 * Unit tests — the staff page for the anti-robot check keys (#374, D-103)
 * ============================================================================
 *
 * Without a database: the rules for a change (captcha_settings.php), that the
 * typed secret key is never kept for putting back, that the page's source never
 * prints a secret, and that its words are seeded with the English in the code.
 * Saving, access and the page itself are tested against a database in
 * tests/integration/captcha_settings_test.php.
 *
 * @package    Go2My.Link
 * @subpackage Tests
 * @since      #374
 * ============================================================================
 */

declare(strict_types=1); // Strict types.

require_once dirname(__DIR__, 2) . '/web/_functions/captcha_settings.php'; // The rules.
require_once dirname(__DIR__, 2) . '/web/_functions/form_refill.php'; // Which fields are secret.
require_once dirname(__DIR__, 2) . '/web/_functions/activity_logger.php'; // The staff actions.

/**
 * The four keys and the choice, all empty except those given.
 *
 * @param  array<string, string> $set  Short name (ts, tk, rs, rk, choice) => value.
 * @return array<string, string>
 */
function g2mlCaptchaSettingsTest_keys(array $set = []): array
{
    $names = ['ts' => 'captcha.turnstile_site_key', 'tk' => 'captcha.turnstile_secret_key', 'rs' => 'captcha.recaptcha_site_key', 'rk' => 'captcha.recaptcha_secret_key', 'choice' => 'captcha.provider']; // Short names.
    $keys  = []; // Filled below.

    foreach ($names as $short => $name) // Each setting.
    {
        $keys[$name] = ''; // Empty.

        if (isset($set[$short])) // Given.
        {
            $keys[$name] = $set[$short]; // Its value.
        }
    }

    return $keys; // All five.
}

test('#374: saving both keys of a provider needs no tick and writes both', function (): void
{
    $plan = g2ml_captchaSettingsPlan(g2mlCaptchaSettingsTest_keys(), 'turnstile', 'save', '  0x4SITE_a-b.c ', 'SECRET-1', false); // Both typed.
    assert_same('', $plan['error']); // Allowed.
    assert_same(['captcha.turnstile_site_key' => '0x4SITE_a-b.c', 'captcha.turnstile_secret_key' => 'SECRET-1'], $plan['writes']); // Trimmed.
    assert_same('ready', $plan['state']); // On.
    assert_same('turnstile', $plan['provider']); // Turnstile.
});

test('#374: an empty secret box keeps the stored secret', function (): void
{
    $plan = g2ml_captchaSettingsPlan(g2mlCaptchaSettingsTest_keys(['ts' => 'site', 'tk' => 'kept']), 'turnstile', 'save', 'site2', '', false); // Only the site key.
    assert_same(['captcha.turnstile_site_key' => 'site2'], $plan['writes']); // The secret is not written.

    $same = g2ml_captchaSettingsPlan(g2mlCaptchaSettingsTest_keys(['ts' => 'site', 'tk' => 'kept']), 'turnstile', 'save', 'site', '', true); // Nothing new.
    assert_same('no_change', $same['error']); // Said so.
});

test('#374: a save that leaves the check off or incomplete needs the tick', function (): void
{
    $half = g2ml_captchaSettingsPlan(g2mlCaptchaSettingsTest_keys(), 'recaptcha', 'save', 'site', '', false); // One key.
    assert_same('not_confirmed', $half['error']); // Asked.
    assert_same([], $half['writes']); // Nothing to save.
    assert_same('misconfigured', $half['state']); // Why.

    $ticked = g2ml_captchaSettingsPlan(g2mlCaptchaSettingsTest_keys(), 'recaptcha', 'save', 'site', '', true); // Ticked.
    assert_same('', $ticked['error']); // Allowed.

    $off = g2ml_captchaSettingsPlan(g2mlCaptchaSettingsTest_keys(['ts' => 'site']), 'turnstile', 'save', '', '', false); // The last key emptied.
    assert_same('not_confirmed', $off['error']); // Asked.
    assert_same('off', $off['state']); // The check would be off.

    $other = g2ml_captchaSettingsPlan(g2mlCaptchaSettingsTest_keys(['ts' => 'site', 'tk' => 'secret']), 'recaptcha', 'save', 'rsite', '', false); // Half a second pair.
    assert_same('', $other['error']); // Turnstile still works, so no tick.
    assert_same('turnstile', $other['provider']); // Still in use.
});

test('#374: every removal needs the tick, and says how things would stand', function (): void
{
    $keys = g2mlCaptchaSettingsTest_keys(['ts' => 'site', 'tk' => 'secret', 'rs' => 'rsite', 'rk' => 'rsecret']); // Both pairs.

    assert_same('not_confirmed', g2ml_captchaSettingsPlan($keys, 'turnstile', 'remove_both', '', '', false)['error']); // Asked.

    $both = g2ml_captchaSettingsPlan($keys, 'turnstile', 'remove_both', '', '', true); // Ticked.
    assert_same(['captcha.turnstile_secret_key' => '', 'captcha.turnstile_site_key' => ''], $both['writes']); // Both emptied.
    assert_same('recaptcha', $both['provider']); // The other takes over.

    $secret = g2ml_captchaSettingsPlan(g2mlCaptchaSettingsTest_keys(['ts' => 'site', 'tk' => 'secret']), 'turnstile', 'remove_secret', 'ignored', 'ignored', true); // Only the secret.
    assert_same(['captcha.turnstile_secret_key' => ''], $secret['writes']); // The boxes are not saved.
    assert_same('misconfigured', $secret['state']); // Forms would be refused.

    assert_same('no_change', g2ml_captchaSettingsPlan(g2mlCaptchaSettingsTest_keys(), 'turnstile', 'remove_secret', '', '', true)['error']); // Nothing there.
});

test('#374 D-107: the chosen provider is used while complete; otherwise Turnstile comes first', function (): void
{
    foreach (['', 'turnstile', 'Recaptcha', 'RECAPTCHA', 'hcaptcha', '1'] as $choice) // None, Turnstile, or a bad value.
    {
        assert_same('turnstile', g2ml_captchaConfigFrom('a', 'b', 'c', 'd', $choice)['provider'], $choice); // Today's behaviour.
        assert_same('recaptcha', g2ml_captchaConfigFrom('a', '', 'c', 'd', $choice)['provider'], $choice); // Today's fallback.
    }

    $chosen = g2ml_captchaConfigFrom('a', 'b', 'c', 'd', 'recaptcha'); // Chosen.
    assert_same(['ready', 'recaptcha', 'c', 'd'], [$chosen['state'], $chosen['provider'], $chosen['siteKey'], $chosen['secretKey']]); // Its own keys.
    assert_same('turnstile', g2ml_captchaConfigFrom('a', 'b', 'c', '', 'recaptcha')['provider']); // Chosen but incomplete: not refused.
    assert_same('turnstile', g2ml_captchaConfigFrom('a', 'b', '', '', 'recaptcha')['provider']); // Chosen but empty.
    assert_same('misconfigured', g2ml_captchaConfigFrom('', '', 'c', '', 'recaptcha')['state']); // Nothing complete.
    assert_same('off', g2ml_captchaConfigFrom('', '', '', '', 'recaptcha')['state']); // A choice alone switches nothing on.
});

test('#374 D-107: only a provider with both keys can be chosen, and a switch needs the tick', function (): void
{
    $both = g2mlCaptchaSettingsTest_keys(['ts' => 'a', 'tk' => 'b', 'rs' => 'c', 'rk' => 'd']); // Both pairs, nothing chosen.

    $switch = g2ml_captchaSettingsPlan($both, 'recaptcha', 'choose', '', '', false); // Turnstile to reCAPTCHA.
    assert_same('not_confirmed', $switch['error']); // Asked.
    $ticked = g2ml_captchaSettingsPlan($both, 'recaptcha', 'choose', 'ignored', 'ignored', true); // Ticked.
    assert_same(['captcha.provider' => 'recaptcha'], $ticked['writes']); // Only the choice.
    assert_same('recaptcha', $ticked['provider']); // In use.

    $pin = g2ml_captchaSettingsPlan($both, 'turnstile', 'choose', '', '', false); // The one already in use.
    assert_same(['', ['captcha.provider' => 'turnstile']], [$pin['error'], $pin['writes']]); // No tick: nothing switches.

    $again = g2mlCaptchaSettingsTest_keys(['ts' => 'a', 'tk' => 'b', 'choice' => 'turnstile']); // Chosen already.
    assert_same('no_change', g2ml_captchaSettingsPlan($again, 'turnstile', 'choose', '', '', true)['error']); // Said so.

    foreach ([[], ['rs' => 'c'], ['rk' => 'd']] as $partial) // Not both keys.
    {
        $keys = g2mlCaptchaSettingsTest_keys(array_merge(['ts' => 'a', 'tk' => 'b'], $partial)); // With Turnstile working.
        assert_same('choose_incomplete', g2ml_captchaSettingsPlan($keys, 'recaptcha', 'choose', '', '', true)['error']); // Refused even when ticked.
    }
});

test('#374 D-107: removing or completing the chosen provider\'s keys never switches without the tick', function (): void
{
    $chosen = g2mlCaptchaSettingsTest_keys(['ts' => 'a', 'tk' => 'b', 'rs' => 'c', 'rk' => 'd', 'choice' => 'recaptcha']); // reCAPTCHA in use.

    $removed = g2ml_captchaSettingsPlan($chosen, 'recaptcha', 'remove_secret', '', '', true); // Its secret removed.
    assert_same(['ready', 'turnstile'], [$removed['state'], $removed['provider']]); // The other takes over: no form refused.
    assert_false(isset($removed['writes']['captcha.provider'])); // The choice is remembered.
    assert_same('not_confirmed', g2ml_captchaSettingsPlan($chosen, 'recaptcha', 'save', '', '', false)['error']); // Emptying its site key switches: asked.

    $waiting = g2mlCaptchaSettingsTest_keys(['ts' => 'a', 'tk' => 'b', 'rs' => 'c', 'choice' => 'recaptcha']); // Chosen, secret missing.
    assert_same('not_confirmed', g2ml_captchaSettingsPlan($waiting, 'recaptcha', 'save', 'c', 'd', false)['error']); // Completing it switches: asked.

    $unchosen = g2mlCaptchaSettingsTest_keys(['rs' => 'c', 'rk' => 'd']); // reCAPTCHA alone, nothing chosen.
    assert_same('not_confirmed', g2ml_captchaSettingsPlan($unchosen, 'turnstile', 'save', 'a', 'b', false)['error']); // Turnstile would take over.
    $kept = g2mlCaptchaSettingsTest_keys(['rs' => 'c', 'rk' => 'd', 'choice' => 'recaptcha']); // The same, chosen.
    assert_same('', g2ml_captchaSettingsPlan($kept, 'turnstile', 'save', 'a', 'b', false)['error']); // Second keys saved quietly.
    assert_same('recaptcha', g2ml_captchaSettingsPlan($kept, 'turnstile', 'save', 'a', 'b', false)['provider']); // Still in use.
});

test('#374: badly shaped keys, a secret in the public box and unknown changes are refused', function (): void
{
    $none = g2mlCaptchaSettingsTest_keys(); // Nothing stored.

    foreach (['has space', '<script>', 'a"b', "line\nbreak", 'me@example.com', str_repeat('a', 256)] as $bad) // Not keys.
    {
        assert_same('site_format', g2ml_captchaSettingsPlan($none, 'turnstile', 'save', $bad, 'ok', true)['error']); // Site box.
        assert_same('secret_format', g2ml_captchaSettingsPlan($none, 'turnstile', 'save', 'ok', $bad, true)['error']); // Secret box.
    }

    assert_same('', g2ml_captchaSettingsPlan($none, 'turnstile', 'save', str_repeat('a', 255), 'b', true)['error']); // 255 fits.
    assert_same('same', g2ml_captchaSettingsPlan($none, 'turnstile', 'save', 'twin', 'twin', true)['error']); // Same text twice.
    assert_same('same', g2ml_captchaSettingsPlan(g2mlCaptchaSettingsTest_keys(['tk' => 'hidden']), 'turnstile', 'save', 'hidden', '', true)['error']); // The stored secret as site key.
    assert_same('same', g2ml_captchaSettingsPlan(g2mlCaptchaSettingsTest_keys(['rk' => 'hidden']), 'turnstile', 'save', 'hidden', '', true)['error']); // The other provider's.
    assert_same('invalid', g2ml_captchaSettingsPlan($none, 'hcaptcha', 'save', 'a', 'b', true)['error']); // Unknown provider.
    assert_same('invalid', g2ml_captchaSettingsPlan($none, 'turnstile', 'delete_all', '', '', true)['error']); // Unknown change.
});

test('#374: a refusal never carries a key back', function (): void
{
    $plan = g2ml_captchaSettingsPlan(g2mlCaptchaSettingsTest_keys(['ts' => 'STORED-SITE', 'tk' => 'STORED-SECRET']), 'turnstile', 'save', 'TYPED-SECRET', 'TYPED-SECRET', false); // Refused.
    assert_false(str_contains((string) json_encode($plan), 'SECRET'), (string) json_encode($plan)); // No key in the answer.
});

test('#374: the typed secret key is never kept to be put back into the form', function (): void
{
    assert_true(g2ml_formFieldIsSecret('captcha_secret_key')); // The secret box.
    assert_true(g2ml_formFieldIsSecret('captcha_site_key')); // The public box too, in case a secret is pasted there.

    $page = (string) file_get_contents(dirname(__DIR__, 2) . '/web/Go2My.Link/_admin/public_html/pages/staff/captcha/index.php'); // The page.
    assert_contains('name="captcha_secret_key"', $page); // The name checked above is the one used.
    assert_false(str_contains($page, 'g2ml_formTypedBack('), 'The page must not put typing back'); // Nothing is put back.

    preg_match('/<input type="password"[^\n]*name="captcha_secret_key"[^\n]*/', $page, $input); // The secret box's line.
    assert_true(isset($input[0]) && !str_contains($input[0], 'value='), 'The secret box must have no value'); // Never filled.
    assert_same(1, substr_count($page, "g2ml_postedText('captcha_secret_key')"), 'The typed secret is read once, and passed straight on'); // Not kept.
    assert_contains('autocomplete="off" data-1p-ignore data-lpignore="true"', $input[0]); // Password managers are asked to stay out.
    assert_same(1, substr_count($page, "g2ml_postedText('captcha_site_key')"), 'The typed site key is read once, and never put back'); // Passed straight on.
});

/**
 * Run one save in a separate PHP process whose database functions are stand-ins,
 * so that a fault can be thrown where wanted without a database.
 *
 * @param  string $faultAt  'begin', 'commit' or 'rollback_too'.
 * @return array<string, mixed>  What the save answered, and the settings copy afterwards.
 */
function g2mlCaptchaSettingsTest_failedSave(string $faultAt): array
{
    $script = '<?php $fault = ' . var_export($faultAt, true) . ';' // Which step throws.
        . '$GLOBALS["_g2ml_settings_cache"] = ["System" => []]; $GLOBALS["undone"] = false;' // Nothing set.
        . 'function getSetting($id, $default = null) { if (isset($GLOBALS["_g2ml_settings_cache"]["System"][$id])) { return $GLOBALS["_g2ml_settings_cache"]["System"][$id]; } return $default; }' // Reads the copy.
        . 'function setSetting($id, $value) { $GLOBALS["_g2ml_settings_cache"]["System"][$id] = $value; return true; }' // Updates it, as the real one does.
        . 'function dbBeginTransaction() { if ($GLOBALS["fault"] === "begin") { throw new RuntimeException("TYPED-SECRET"); } return true; }' // May throw.
        . 'function dbCommit() { throw new RuntimeException("TYPED-SECRET"); }' // Throws.
        . 'function dbRollback() { $GLOBALS["undone"] = true; if ($GLOBALS["fault"] === "rollback_too") { throw new RuntimeException("gone"); } return true; }' // May throw too.
        . 'require ' . var_export(dirname(__DIR__, 2) . '/web/_functions/captcha_settings.php', true) . ';' // The code under test.
        . '$answer = g2ml_captchaSettingsApply("turnstile", "save", "new-site", "TYPED-SECRET", false, 1);' // Save.
        . 'echo json_encode(["answer" => $answer, "copy" => $GLOBALS["_g2ml_settings_cache"], "undone" => $GLOBALS["undone"]]);'; // Report.
    $file = tempnam(sys_get_temp_dir(), 'g2ml_cap374_'); // A throwaway file.
    file_put_contents($file, $script); // Written.
    $log  = tempnam(sys_get_temp_dir(), 'g2ml_cap374log_'); // Its error log.
    $output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=0 -d log_errors=1 -d error_log=' . escapeshellarg($log) . ' ' . escapeshellarg($file)); // Run it.
    $logged = (string) file_get_contents($log); // What it logged.
    unlink($file); // Removed.
    unlink($log); // Removed.
    $result = json_decode($output, true); // Its report.
    assert_true(is_array($result), 'The save did not finish: ' . $output . $logged); // It did not stop the request.
    assert_false(str_contains($logged, 'TYPED-SECRET'), 'The log quotes a key'); // Nothing quoted.

    return $result; // The report.
}

test('#374: a fault thrown by the database is caught, undone, and leaves no unsaved value', function (): void
{
    foreach (['begin', 'commit', 'rollback_too'] as $faultAt) // Each place.
    {
        $result = g2mlCaptchaSettingsTest_failedSave($faultAt); // Save with the fault.
        assert_same('save_failed', $result['answer']['error'], $faultAt); // The page's own message follows.
        assert_true($result['undone'], $faultAt); // Rolled back.
        assert_same(['System' => []], $result['copy'], $faultAt); // No unsaved value remains.
    }
});

test('#374: the page asks the database who the administrator is, refuses before the token on a test copy, and is in the menu', function (): void
{
    $root = dirname(__DIR__, 2) . '/web/'; // The web folder.
    $page = (string) file_get_contents($root . 'Go2My.Link/_admin/public_html/pages/staff/captcha/index.php'); // The page.

    assert_contains('$staffUID = g2ml_signedInGlobalAdminUID();', $page); // The database check.
    assert_contains('g2ml_liveSettingSavesAllowed()', $page); // The saving rule.
    $copy  = strpos($page, 'if (!$isLiveCopy) // A test copy: refused before the token is looked at.'); // The test copy refusal.
    $token = strpos($page, 'g2ml_validateCSRFToken('); // The token check.
    assert_true($copy !== false && $token !== false && $copy < $token); // In that order.

    $nav = (string) file_get_contents($root . '_includes/nav.php'); // The menu.
    assert_contains("g2ml_currentSiteURL('admin', '/staff/captcha')", $nav); // The link.
    assert_contains("__('nav.staff_captcha')", $nav); // Its words.
    assert_true(in_array('captcha_settings_changed', g2ml_activityStaffActions(), true)); // Always logged.
});

test('#374: every word of the page is in seed 118 (or 124, #377) with the English in the code', function (): void
{
    $root = dirname(__DIR__, 2) . '/web/'; // The web folder.
    $seed = (string) file_get_contents($root . '_sql/seeds/118_captcha_settings_words.sql'); // The seed.
    $seed .= (string) file_get_contents($root . '_sql/seeds/124_followups_sign_out_and_devices_words.sql'); // The sentence added for #377.
    $code = (string) file_get_contents($root . '_functions/captcha_settings.php') . (string) file_get_contents($root . 'Go2My.Link/_admin/public_html/pages/staff/captcha/index.php'); // The code.

    preg_match_all("/g2ml_words\\('(captcha_settings\\.[a-z_]+)', '((?:[^'\\\\]|\\\\.)*)'/", $code, $uses, PREG_SET_ORDER); // Every use.
    assert_true(count($uses) > 30, 'Too few words found: ' . count($uses)); // The search works.
    assert_same(count($uses), substr_count($code, "g2ml_words('"), 'A word was not recognised'); // All of them.

    $keys = ['nav.staff_captcha' => true]; // The menu entry.

    foreach ($uses as $use) // Each use.
    {
        $english = str_replace("\\'", "'", $use[2]); // The text.
        $keys[$use[1]] = true; // Seen.
        assert_contains("('en-GB', '" . $use[1] . "', '" . str_replace("'", "''", $english) . "', 'Staff: anti-robot check', 1)", $seed, $use[1]); // Seeded the same.
    }

    assert_same(count($keys), substr_count($seed, "', 'Staff: anti-robot check', 1)") + 1, 'Seed 118 or 124 holds words of this page no code uses'); // Nothing extra; the menu entry has its own context.
});

test('#374: the new files use no shorthand', function (): void
{
    $root = dirname(__DIR__, 2) . '/web/'; // The web folder.

    foreach (['_functions/captcha_settings.php', 'Go2My.Link/_admin/public_html/pages/staff/captcha/index.php'] as $file) // Both.
    {
        $previous = ''; // The last token that is not space or a comment.

        foreach (token_get_all((string) file_get_contents($root . $file)) as $token) // Each token.
        {
            if (is_array($token)) // A named token.
            {
                assert_false(in_array($token[0], [T_COALESCE, T_COALESCE_EQUAL, T_MATCH, T_ENDIF, T_ENDFOREACH, T_ENDWHILE, T_ENDFOR, T_ENDSWITCH, T_OPEN_TAG_WITH_ECHO], true), $file . ' line ' . $token[2]); // Banned.

                if (!in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) // Real code.
                {
                    $previous = $token[1]; // Remember it.
                }
            }
            else // A single character.
            {
                assert_false($token === '?' && !in_array($previous, ['(', ',', ':'], true), 'A ternary "?" in ' . $file); // No ternary.
                $previous = $token; // Remember it.
            }
        }
    }
});
