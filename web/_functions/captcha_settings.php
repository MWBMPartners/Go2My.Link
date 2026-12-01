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
 * Go2My.Link — Changing the anti-robot (CAPTCHA) keys (#374, D-103)
 * ============================================================================
 *
 * The host has no command line, so a global administrator changes the CAPTCHA
 * keys on the dashboard page /staff/captcha. This file holds that page's rules
 * and its saving. It does NOT check who is asking: the page does that before
 * calling anything here.
 *
 * How they are used is decided elsewhere (captcha.php): the provider chosen
 * here (the setting captcha.provider, D-107) while both of its keys are filled
 * in; otherwise Turnstile when both of its keys are, then reCAPTCHA. A change
 * that would switch the provider in use must be confirmed.
 *
 * The secret keys are saved encrypted, by setSetting() (settings.php), which
 * is the form getSetting() reads back. A secret key is never returned for
 * showing, never logged and never put in a message. No request is made to
 * either provider, so a wrong key cannot be detected here.
 *
 * Dependencies: captcha.php, settings.php, security.php (g2ml_decrypt),
 *               db_query.php, activity_logger.php (all loaded by page_init.php)
 *
 * @package    Go2My.Link
 * @subpackage Functions
 * @since      #374
 * ============================================================================
 */

// Direct access guard: compare the real resolved paths (#198).
$g2mlGuardScriptPath = ''; // No script path yet.

if (isset($_SERVER['SCRIPT_FILENAME'])) // The server names the script being run.
{
    $g2mlGuardScriptPath = (string) $_SERVER['SCRIPT_FILENAME']; // Its path.
}

// https://www.php.net/manual/en/function.realpath.php
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__)) // This file was asked for itself.
{
    header('Location: https://go2my.link'); // Send the visitor to the site.
    exit; // Run nothing.
}

unset($g2mlGuardScriptPath); // Not needed again.

require_once __DIR__ . DIRECTORY_SEPARATOR . 'log_redaction.php'; // g2ml_serverLog().
require_once __DIR__ . DIRECTORY_SEPARATOR . 'captcha.php'; // g2ml_captchaConfigFrom().

/**
 * The two providers captcha.php knows, in the order it prefers them: each with
 * its name and the two settings that hold its keys.
 */
const G2ML_CAPTCHA_SETTINGS_PROVIDERS = [
    'turnstile' => [ // Cloudflare's check, used first.
        'name'   => 'Cloudflare Turnstile', // A product name: not translated.
        'site'   => 'captcha.turnstile_site_key', // The public key's setting.
        'secret' => 'captcha.turnstile_secret_key', // The secret key's setting.
    ],
    'recaptcha' => [ // Google's check, used when Turnstile is incomplete.
        'name'   => 'Google reCAPTCHA v2', // A product name: not translated.
        'site'   => 'captcha.recaptcha_site_key', // The public key's setting.
        'secret' => 'captcha.recaptcha_secret_key', // The secret key's setting.
    ],
];

/**
 * The four keys and the chosen provider as the site reads them now.
 *
 * @return array<string, string>  setting name => value ('' when not set).
 *                                Holds secrets: never print or log it.
 */
function g2ml_captchaSettingsCurrent(): array
{
    $current = []; // Filled below.

    foreach (G2ML_CAPTCHA_SETTINGS_PROVIDERS as $provider) // Each provider.
    {
        foreach ([$provider['site'], $provider['secret']] as $settingID) // Its two settings.
        {
            $current[$settingID] = trim((string) getSetting($settingID, '')); // Trimmed, as captcha.php does.
        }
    }

    $current['captcha.provider'] = g2ml_captchaChosenProvider(); // The choice (D-107).

    return $current; // All five.
}

/**
 * PURE — what the keys and the choice add up to, by captcha.php's own rule.
 *
 * @param  array<string, string> $keys  setting name => value.
 * @return array{state: string, provider: string}  state is 'off', 'ready' or
 *                                      'misconfigured'; no key is returned.
 */
function g2ml_captchaSettingsState(#[\SensitiveParameter] array $keys): array
{
    $config = g2ml_captchaConfigFrom( // The rule the forms use.
        $keys['captcha.turnstile_site_key'], // Turnstile's public key.
        $keys['captcha.turnstile_secret_key'], // Turnstile's secret key.
        $keys['captcha.recaptcha_site_key'], // reCAPTCHA's public key.
        $keys['captcha.recaptcha_secret_key'], // reCAPTCHA's secret key.
        $keys['captcha.provider'] // The chosen provider.
    );

    return ['state' => $config['state'], 'provider' => $config['provider']]; // Without the keys.
}

/**
 * PURE — whether typed text could be a key: 1 to 255 letters, digits, dots,
 * hyphens and underscores. Both providers' keys are made of these.
 *
 * @param  string $value  The trimmed text.
 * @return bool
 */
function g2ml_captchaSettingsKeyLooksValid(#[\SensitiveParameter] string $value): bool
{
    // \A and \z anchor to the very start and end: https://www.php.net/manual/en/regexp.reference.anchors.php
    return (preg_match('/\A[A-Za-z0-9_.\-]{1,255}\z/', $value) === 1); // The whole text must fit.
}

/**
 * PURE — whether any provider's site key is the same text as any provider's
 * secret key (#377). The site keys are public, so such a pair would publish a
 * secret, whichever of the two was typed last.
 *
 * @param  array<string, string> $keys  setting name => value, as they would be.
 * @return bool
 */
function g2ml_captchaSettingsSiteKeyIsASecret(#[\SensitiveParameter] array $keys): bool
{
    foreach (G2ML_CAPTCHA_SETTINGS_PROVIDERS as $siteProvider) // Each site key.
    {
        $siteKey = $keys[$siteProvider['site']]; // Its value.

        if ($siteKey === '') // Not set.
        {
            continue; // Nothing to compare.
        }

        foreach (G2ML_CAPTCHA_SETTINGS_PROVIDERS as $secretProvider) // Against each secret key.
        {
            if ($siteKey === $keys[$secretProvider['secret']]) // The same text.
            {
                return true; // A secret would be shown.
            }
        }
    }

    // No site key is a secret key.
    return false;
}

/**
 * PURE — work out what one asked-for change would do, without saving anything.
 *
 * @param  array<string, string> $current     The four keys and the choice now.
 * @param  string                $provider    'turnstile' or 'recaptcha'.
 * @param  string                $change      'save', 'remove_secret', 'remove_both' or
 *                                            'choose' (use this provider).
 * @param  string                $siteKey     The site key box (save only).
 * @param  string                $secretKey   The secret key box (save only);
 *                                            empty keeps the stored one.
 * @param  bool                  $understood  Whether the confirmation box was ticked.
 * @return array{error: string, writes: array<string, string>, state: string, provider: string}
 *   error is '' when the change may be saved, otherwise 'invalid',
 *   'site_format', 'secret_format', 'same', 'choose_incomplete', 'no_change'
 *   or 'not_confirmed'.
 *   writes holds the settings to save (and so may hold a secret). state and
 *   provider say how things would stand afterwards.
 */
function g2ml_captchaSettingsPlan(
    #[\SensitiveParameter] array $current,
    string $provider,
    string $change,
    string $siteKey,
    #[\SensitiveParameter] string $secretKey,
    bool $understood
): array {
    $refused = ['error' => 'invalid', 'writes' => [], 'state' => '', 'provider' => '']; // The shape of a refusal.

    if (!isset(G2ML_CAPTCHA_SETTINGS_PROVIDERS[$provider])) // Not a provider the code knows.
    {
        return $refused; // Refused.
    }

    $siteID   = G2ML_CAPTCHA_SETTINGS_PROVIDERS[$provider]['site']; // Its public key's setting.
    $secretID = G2ML_CAPTCHA_SETTINGS_PROVIDERS[$provider]['secret']; // Its secret key's setting.
    $writes   = []; // Nothing to save yet.

    if ($change === 'save') // The two boxes were sent.
    {
        $siteKey   = trim($siteKey); // Spaces copied with a key are dropped.
        $secretKey = trim($secretKey); // The same for the secret.

        if ($siteKey !== '' && !g2ml_captchaSettingsKeyLooksValid($siteKey)) // Not key-shaped.
        {
            $refused['error'] = 'site_format'; // Say which box.

            return $refused; // Refused.
        }

        if ($secretKey !== '' && !g2ml_captchaSettingsKeyLooksValid($secretKey)) // Not key-shaped.
        {
            $refused['error'] = 'secret_format'; // Say which box.

            return $refused; // Refused.
        }

        if ($siteKey !== $current[$siteID]) // The public key differs (empty removes it).
        {
            $writes[$siteID] = $siteKey; // Save it.
        }

        if ($secretKey !== '') // A secret was typed; empty keeps the stored one.
        {
            $writes[$secretID] = $secretKey; // Save it, even if the same, so that it is stored encrypted.
        }
    }
    elseif ($change === 'remove_secret' || $change === 'remove_both') // A clear button.
    {
        if ($current[$secretID] !== '') // There is a secret to remove.
        {
            $writes[$secretID] = ''; // Emptied.
        }

        if ($change === 'remove_both' && $current[$siteID] !== '') // The public key goes too.
        {
            $writes[$siteID] = ''; // Emptied.
        }
    }
    elseif ($change === 'choose') // Use this provider (D-107).
    {
        if ($current[$siteID] === '' || $current[$secretID] === '') // Not both keys.
        {
            $refused['error'] = 'choose_incomplete'; // It could not be used.

            return $refused; // Refused, whatever was ticked.
        }

        if ($current['captcha.provider'] !== $provider) // Not already the choice.
        {
            $writes['captcha.provider'] = $provider; // Save the choice.
        }
    }
    else // Not a known change.
    {
        return $refused; // Refused.
    }

    if ($writes === []) // It is already that way.
    {
        $refused['error'] = 'no_change'; // Say so.

        return $refused; // Nothing to save.
    }

    $after = array_merge($current, $writes); // The settings as they would be.

    // A site key is printed in public pages, so it must never be one of the
    // secret keys: that would publish the secret. Every site key is compared
    // with every secret key, both ways round (#377): before, only this
    // provider's site key was checked, so a new secret key equal to the OTHER
    // provider's site key, which is already public, was let through.
    if (isset($writes[$siteID]) || isset($writes[$secretID])) // A key of this provider changes.
    {
        if (g2ml_captchaSettingsSiteKeyIsASecret($after)) // Some site key is some secret key.
        {
            $refused['error'] = 'same'; // Say so.

            return $refused; // Refused.
        }
    }

    $before = g2ml_captchaSettingsState($current); // How the check stands now.
    $result = g2ml_captchaSettingsState($after); // How it would then stand.

    // Another provider taking over means untested keys decide who can use the
    // forms and sign in.
    $switches = ($before['state'] === 'ready' && $result['state'] === 'ready' && $before['provider'] !== $result['provider']); // A different one.
    $removes  = ($change === 'remove_secret' || $change === 'remove_both'); // A clear button.

    // A removal, a switch of the provider in use, and any change that leaves the
    // check off or incomplete, must be confirmed.
    if (!$understood && ($removes || $switches || $result['state'] !== 'ready')) // Not ticked.
    {
        return ['error' => 'not_confirmed', 'writes' => [], 'state' => $result['state'], 'provider' => $result['provider']]; // Ask for the tick.
    }

    return ['error' => '', 'writes' => $writes, 'state' => $result['state'], 'provider' => $result['provider']]; // May be saved.
}

/**
 * Whether a provider's secret key is set, and stored as this site writes it.
 *
 * @param  string $provider  'turnstile' or 'recaptcha'.
 * @return string  'none' (not set), 'set', 'unreadable' (something is stored
 *                 that does not decrypt, for example a key typed straight into
 *                 the database) or 'unknown' (the database cannot be read).
 */
function g2ml_captchaSettingsSecretStatus(string $provider): string
{
    $settingID = G2ML_CAPTCHA_SETTINGS_PROVIDERS[$provider]['secret']; // Its setting.

    if (trim((string) getSetting($settingID, '')) === '') // The forms see no secret.
    {
        return 'none'; // Not set.
    }

    // https://www.php.net/manual/en/mysqli.quickstart.prepared-statements.php
    $row = dbSelectOne( // The stored form.
        "SELECT `settingValue` FROM `tblSettings` "
        . "WHERE `settingID` = ? AND `settingScope` = 'System' AND `settingScopeRef` IS NULL",
        's',
        [$settingID]
    );

    if ($row === false) // The database did not answer.
    {
        return 'unknown'; // Cannot tell.
    }

    if ($row === null || (string) $row['settingValue'] === '') // The value comes from another row.
    {
        return 'set'; // Set, by the Default row.
    }

    if (g2ml_decrypt((string) $row['settingValue']) === false) // Not our encrypted form.
    {
        return 'unreadable'; // Say so.
    }

    return 'set'; // Stored properly.
}

/**
 * Save one change and record it in the activity log. The caller has already
 * checked that the person is a signed-in global administrator and that this
 * copy may change settings; setSetting() refuses again on a test copy.
 *
 * @param  string $provider    'turnstile' or 'recaptcha'.
 * @param  string $change      'save', 'remove_secret', 'remove_both' or 'choose'.
 * @param  string $siteKey     The site key box.
 * @param  string $secretKey   The secret key box.
 * @param  bool   $understood  The confirmation box.
 * @param  int    $staffUID    The administrator's account number.
 * @return array{error: string, state: string, provider: string, logged: bool}
 *   error is '' on success, a code of g2ml_captchaSettingsPlan(), or
 *   'save_failed'. No key is returned.
 */
function g2ml_captchaSettingsApply(
    string $provider,
    string $change,
    string $siteKey,
    #[\SensitiveParameter] string $secretKey,
    bool $understood,
    int $staffUID
): array {
    $plan = g2ml_captchaSettingsPlan(g2ml_captchaSettingsCurrent(), $provider, $change, $siteKey, $secretKey, $understood); // What it would do.

    if ($plan['error'] !== '') // Refused.
    {
        return ['error' => $plan['error'], 'state' => $plan['state'], 'provider' => $plan['provider'], 'logged' => false]; // Nothing saved.
    }

    $failed = ['error' => 'save_failed', 'state' => '', 'provider' => '', 'logged' => false]; // The answer when saving fails.

    // setSetting() also updates its in-memory copy of each value. Keep that copy
    // as it is now, so that after a failure no unsaved value is shown or used.
    $settingsBefore = $GLOBALS['_g2ml_settings_cache']; // The values as stored.
    $saved          = false; // Not saved yet.

    // Both keys are saved together or not at all: a site key saved without its
    // new secret would refuse every form. The database may report a fault by
    // answering false or by throwing, so both are handled.
    // https://www.php.net/manual/en/mysqli.begin-transaction.php
    try
    {
        if (dbBeginTransaction()) // A transaction was started.
        {
            $saved = true; // So far.

            foreach ($plan['writes'] as $settingID => $value) // Each changed setting.
            {
                $isSecret = str_contains($settingID, 'secret'); // Secret keys are encrypted.

                if (!setSetting($settingID, $value, 'System', null, $isSecret)) // Could not be saved.
                {
                    $saved = false; // Undo everything.
                    break; // Stop.
                }
            }

            if ($saved) // Every write worked.
            {
                $saved = dbCommit(); // Keep them.
            }
        }
    }
    catch (\Throwable $e) // The database threw: https://www.php.net/manual/en/class.throwable.php
    {
        $saved = false; // Nothing is to be kept.
        // Only the kind and number of the fault: its text could quote a value.
        g2ml_serverLog('[Go2My.Link] ERROR: saving the CAPTCHA settings threw ' . get_class($e) . ' (code ' . (int) $e->getCode() . ') (#374).');
    }

    if (!$saved) // Something failed.
    {
        try
        {
            dbRollback(); // Undo; harmless when no transaction was started.
        }
        catch (\Throwable $e) // The connection may be gone; the database then undoes it itself.
        {
            g2ml_serverLog('[Go2My.Link] WARNING: could not undo a failed CAPTCHA settings save: ' . get_class($e) . ' (#374).'); // Record it.
        }

        $GLOBALS['_g2ml_settings_cache'] = $settingsBefore; // Forget the unsaved values.
        g2ml_serverLog('[Go2My.Link] ERROR: the CAPTCHA settings could not be saved (#374).'); // No key in the message.

        return $failed; // Nothing saved.
    }

    $changed = []; // What changed, in words that hold no key.

    foreach ($plan['writes'] as $settingID => $value) // Each saved setting.
    {
        $part = 'site_value'; // The public key.

        if (str_contains($settingID, 'secret')) // The secret one.
        {
            $part = 'secret_value'; // Named without its value.
        }

        $action = 'replaced'; // A new value.

        if ($value === '') // Emptied.
        {
            $action = 'removed'; // Taken away.
        }

        if ($settingID === 'captcha.provider') // The choice, not a key.
        {
            $part   = 'chosen_provider'; // Named for what it is.
            $action = 'set to ' . $value; // A fixed word, never a key.
        }

        $changed[] = $part . ' ' . $action; // For example "secret_value replaced".
    }

    $logged = logActivity('captcha_settings_changed', 'success', 200, [ // The record.
        'userUID' => $staffUID, // Who.
        'logData' => ['provider' => $provider, 'changed' => $changed, 'stateAfter' => $plan['state'], 'providerInUse' => $plan['provider']], // What, with no key.
    ]);

    return ['error' => '', 'state' => $plan['state'], 'provider' => $plan['provider'], 'logged' => $logged]; // Done.
}
