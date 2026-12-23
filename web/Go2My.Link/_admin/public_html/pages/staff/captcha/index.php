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
 * Go2My.Link — Staff: The Anti-Robot Check (#374, D-103)
 * ============================================================================
 *
 * GlobalAdmin-only page at https://admin.go2my.link/staff/captcha. The host has
 * no command line, so this is where the keys of the "are you human" check
 * (CAPTCHA) are set: for Cloudflare Turnstile or Google reCAPTCHA v2, the site
 * key and the secret key, with a separate control for removing them, and a
 * choice of which of the two is used (D-107).
 *
 * A stored secret key is never printed back: the page only says whether one is
 * set. An empty secret key box keeps the stored one. Every change is written to
 * the activity log, without any key. Works without JavaScript.
 *
 * A copy that is not the live one can only look (as on the other staff pages,
 * D-058). The rules and the saving are in web/_functions/captcha_settings.php.
 *
 * @package    Go2My.Link
 * @subpackage ComponentA_Admin
 * @since      #374
 * ============================================================================
 */

requireAuth('User'); // Signed in (the dashboard's front controller checks this too).

// dirname() six levels up is the web folder: https://www.php.net/manual/en/function.dirname.php
require_once dirname(__DIR__, 6) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'captcha_settings.php'; // The rules and saving.
// g2ml_serverLog(): the server's log, with e-mail addresses masked (#347).
require_once dirname(__DIR__, 6) . DIRECTORY_SEPARATOR . '_functions' . DIRECTORY_SEPARATOR . 'log_redaction.php'; // Loaded here too.

// A signed-in global administrator, asked of the database rather than the role
// copied into the session, so someone demoted since signing in is refused.
$staffUID = g2ml_signedInGlobalAdminUID(); // Their number, or 0 (debug_access.php).

if ($staffUID <= 0) // Anyone else, or the database cannot say.
{
    $refusedUID  = null; // Unknown until read.
    $sessionRole = 'User'; // Assume the lowest role.

    if (isset($_SESSION['user_uid'])) // The session holds a number.
    {
        $refusedUID = $_SESSION['user_uid']; // Their number.
    }

    if (isset($_SESSION['user_role'])) // The session holds a role.
    {
        $sessionRole = $_SESSION['user_role']; // Their role.
    }

    logActivity('auth', 'insufficient_role', 403, [ // Record the refusal.
        'userUID' => $refusedUID, // Who.
        'logData' => ['required' => 'GlobalAdmin', 'actual' => $sessionRole], // What was needed and what the session says.
    ]);

    $pageTitle = g2ml_words('captcha_settings.denied_heading', 'Access Denied'); // The tab title.

    g2ml_renderAccessDenied(g2ml_words('captcha_settings.denied_text', 'You do not have permission to see this page.')); // A 403 inside the dashboard.

    return; // Nothing below runs.
}

header('Cache-Control: no-store, private'); // No browser or proxy keeps a copy.
header('Pragma: no-cache'); // The same for old proxies.

$pageTitle = g2ml_words('captcha_settings.title', 'Anti-robot check'); // The tab title.
$pageDesc  = g2ml_words('captcha_settings.description', 'Staff only: set the keys of the check that stops automated programs using the forms.'); // The page description.

// Only the live copy may change anything.
$isLiveCopy = (g2ml_cleanupAllowed() && g2ml_liveSettingSavesAllowed()); // Both rules must allow it.

$actionError   = ''; // Why nothing was changed.
$errorProvider = ''; // Which provider's form was refused.
$errorField    = ''; // 'site', 'secret' or 'confirm': the box at fault.
$errorChange   = ''; // Which change was refused.
$outcome       = null; // A change that has just worked.

// ============================================================================
// A change asked for
// ============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') // A form was sent.
{
    $csrfToken      = g2ml_postedText('_csrf_token'); // The form's token.
    $postedChange   = g2ml_postedText('change'); // What to do.
    $postedProvider = g2ml_postedText('provider'); // For which provider.

    if (!$isLiveCopy) // A test copy: refused before the token is looked at.
    {
        http_response_code(403); // This copy does not allow changes.
        $actionError = g2ml_words('captcha_settings.error_test_copy', 'Nothing changed. This is not the live copy of the site, so these settings can only be looked at here. Make changes on the live site.'); // Say why.
    }
    elseif (!isset(G2ML_CAPTCHA_SETTINGS_PROVIDERS[$postedProvider]) || !in_array($postedChange, ['save', 'remove_secret', 'remove_both', 'choose'], true)) // Not a known change.
    {
        $actionError = g2ml_words('captcha_settings.error_invalid', 'That change is not known.'); // Say so.
    }
    else // A known change.
    {
        $formName = 'captcha_remove_' . $postedProvider; // The removal form.

        if ($postedChange === 'save') // The save form.
        {
            $formName = 'captcha_save_' . $postedProvider; // Its own token name.
        }
        elseif ($postedChange === 'choose') // The chooser: one form for both providers.
        {
            $formName = 'captcha_choose'; // Its own token name.
        }

        $resultOwner = 'captcha_settings:' . $staffUID; // Whose repeated form this may answer.

        if (!g2ml_validateCSRFToken($csrfToken, $formName)) // Old, used or forged.
        {
            $recalled = g2ml_csrfRecallResult($csrfToken, $formName, $resultOwner); // A second copy of a form that worked (#291).

            if ($recalled !== null) // It did work.
            {
                $outcome = json_decode($recalled, true); // What happened then.
            }

            if (!is_array($outcome)) // Nothing to repeat.
            {
                $outcome     = null; // Nothing was done.
                $actionError = g2ml_words('captcha_settings.error_session', 'Your session has expired. Nothing changed. Please try again.'); // Say so.
            }
        }
        else // A good token.
        {
            $result = g2ml_captchaSettingsApply( // Check and save.
                $postedProvider,
                $postedChange,
                g2ml_postedText('captcha_site_key'), // Never shown again after a refusal: a secret may have been pasted there.
                g2ml_postedText('captcha_secret_key'), // Passed straight on, never kept.
                g2ml_postedText('understood') === '1', // The tick box.
                $staffUID
            );

            if ($result['error'] === '') // Saved.
            {
                $outcome = ['provider' => $postedProvider, 'change' => $postedChange, 'state' => $result['state'], 'inUse' => $result['provider'], 'logged' => $result['logged']]; // No key in it.

                if (!g2ml_csrfRememberResult($csrfToken, $formName, $resultOwner, (string) json_encode($outcome))) // For a double click.
                {
                    g2ml_serverLog('[Go2My.Link] WARNING: could not remember a CAPTCHA settings change for a repeated form (#374).'); // Record it.
                }
            }
            else // Refused.
            {
                $errorProvider = $postedProvider; // Mark its form.
                $errorChange   = $postedChange; // And which of its forms.

                switch ($result['error']) // The words for each reason.
                {
                    case 'site_format': // The public key box.
                        $errorField  = 'site'; // Mark it.
                        $actionError = g2ml_words('captcha_settings.error_site_format', 'Nothing changed. The site key may hold only letters, digits, dots, hyphens and underscores, up to 255 of them.'); // Say what is wrong.
                        break; // Done.
                    case 'secret_format': // The secret key box. The typed text is not repeated.
                        $errorField  = 'secret'; // Mark it.
                        $actionError = g2ml_words('captcha_settings.error_secret_format', 'Nothing changed. The secret key may hold only letters, digits, dots, hyphens and underscores, up to 255 of them. Type it again.'); // Say what is wrong.
                        break; // Done.
                    case 'same': // A secret in the public box.
                        $errorField  = 'site'; // Mark it.
                        $actionError = g2ml_words('captcha_settings.error_same', 'Nothing changed. The site key and a secret key are the same. The site key is shown to every visitor, so a secret key must never be put there. Check which key is which.'); // Say why.
                        break; // Done.
                    case 'not_confirmed': // The tick box.
                        $errorField  = 'confirm'; // Mark it.
                        $actionError = g2ml_words('captcha_settings.error_confirm', 'Nothing changed. This change removes a key, switches the service in use, or would leave the check off or incomplete. Read the warning, tick the box, and send it again. Anything you typed has to be typed again.'); // Say what to do.
                        break; // Done.
                    case 'choose_incomplete': // That provider could not be used.
                        $actionError = g2ml_words('captcha_settings.error_choose_incomplete', 'Nothing changed. {provider} cannot be chosen until both of its keys are saved.', ['provider' => G2ML_CAPTCHA_SETTINGS_PROVIDERS[$postedProvider]['name']]); // Say what to do.
                        break; // Done.
                    case 'no_change': // Already so.
                        $actionError = g2ml_words('captcha_settings.error_no_change', 'Nothing changed: it was already set that way.'); // Say so.
                        break; // Done.
                    case 'invalid': // Not understood.
                        $actionError = g2ml_words('captcha_settings.error_invalid', 'That change is not known.'); // Say so.
                        break; // Done.
                    default: // The database or the encryption failed.
                        $actionError = g2ml_words('captcha_settings.error_save_failed', 'The change could not be saved, and nothing was changed. If this happens again, check that the credentials file sets the encryption secret (ENCRYPTION_SALT).'); // Say so.
                        break; // Done.
                }
            }
        }
    }

    if ($outcome !== null) // It worked: redirect, so that reloading does not send the form again.
    {
        $GLOBALS['_g2ml_after_save'] = ['captcha' => $outcome]; // Shown after the redirect (#293).
    }
}

// A visit that follows a successful change.
if (isset($GLOBALS['_g2ml_saved']['captcha']) && is_array($GLOBALS['_g2ml_saved']['captcha'])) // Kept by the redirect.
{
    $outcome = $GLOBALS['_g2ml_saved']['captcha']; // What happened.
}

// ============================================================================
// How things stand now (read after any change above)
// ============================================================================
$currentKeys = g2ml_captchaSettingsCurrent(); // Holds secrets: only the site keys are printed.
$checkState  = g2ml_captchaSettingsState($currentKeys); // Off, ready or incomplete.

$actionSuccess = ''; // What was changed.
$stateAfter    = ''; // What that means now.

if (is_array($outcome) && isset($outcome['provider'], $outcome['change'], G2ML_CAPTCHA_SETTINGS_PROVIDERS[$outcome['provider']])) // A change to report.
{
    $changedName = ['provider' => G2ML_CAPTCHA_SETTINGS_PROVIDERS[$outcome['provider']]['name']]; // For the words.

    if ($outcome['change'] === 'remove_secret') // Only the secret went.
    {
        $actionSuccess = g2ml_words('captcha_settings.success_secret_removed', 'The secret key for {provider} is removed.', $changedName); // Say so.
    }
    elseif ($outcome['change'] === 'remove_both') // Both went.
    {
        $actionSuccess = g2ml_words('captcha_settings.success_both_removed', 'Both keys for {provider} are removed.', $changedName); // Say so.
    }
    elseif ($outcome['change'] === 'choose') // The choice.
    {
        $actionSuccess = g2ml_words('captcha_settings.success_chosen', '{provider} is now the chosen service. Its keys have not been tested: try the contact form now.', $changedName); // Say so.
    }
    else // Saved.
    {
        $actionSuccess = g2ml_words('captcha_settings.success_saved', 'The keys for {provider} are saved. They have not been tested. If this service is in use, try the contact form now.', $changedName); // Say so.
    }
}

if ($checkState['state'] === 'ready') // A provider has both keys.
{
    $stateAfter = g2ml_words('captcha_settings.state_ready', 'The check is on, using {provider}.', ['provider' => G2ML_CAPTCHA_SETTINGS_PROVIDERS[$checkState['provider']]['name']]); // Which.
    $stateClass = 'alert-info'; // A plain notice.
}
elseif ($checkState['state'] === 'off') // No key at all.
{
    $stateAfter = g2ml_words('captcha_settings.state_off', 'The check is off: no keys are set, so no form asks for it and automated programs are not stopped by it.'); // What that means.
    $stateClass = 'alert-warning'; // A warning.
}
else // A key without its partner.
{
    $stateAfter = g2ml_words('captcha_settings.state_incomplete', 'The keys are incomplete: no provider has both keys. Every form that uses the check is being refused now.'); // What that means.
    $stateClass = 'alert-danger'; // Serious.
}

// The stored choice, and whether each provider has both keys (D-107).
$chosen   = $currentKeys['captcha.provider']; // '' when never set.
$complete = []; // provider => whether both keys are set.

foreach (G2ML_CAPTCHA_SETTINGS_PROVIDERS as $providerKey => $provider) // Each provider.
{
    $complete[$providerKey] = ($currentKeys[$provider['site']] !== '' && $currentKeys[$provider['secret']] !== ''); // Both there.
}

if ($chosen === '') // Never chosen.
{
    $choiceWords = g2ml_words('captcha_settings.choice_none', 'No service has been chosen, so Cloudflare Turnstile comes first.'); // The old rule.
}
elseif (!isset(G2ML_CAPTCHA_SETTINGS_PROVIDERS[$chosen])) // A value typed into the database.
{
    $choiceWords = g2ml_words('captcha_settings.choice_unknown', 'The stored choice is not recognised, so Cloudflare Turnstile comes first. Choose a service to correct it.'); // The old rule.
}
elseif ($complete[$chosen]) // A choice that is in use.
{
    $choiceWords = g2ml_words('captcha_settings.choice_in_use', 'The chosen service is {provider}.', ['provider' => G2ML_CAPTCHA_SETTINGS_PROVIDERS[$chosen]['name']]); // Which.
}
else // Chosen, but a key is missing.
{
    $choiceWords = g2ml_words('captcha_settings.choice_incomplete', '{provider} is chosen, but its two keys are not both set, so it is not in use. It will be used again when both are saved.', ['provider' => G2ML_CAPTCHA_SETTINGS_PROVIDERS[$chosen]['name']]); // Which.
}

// The radio button ticked when the page opens: the service in use (the choice, whenever it works).
$selected = $checkState['provider']; // The one in use, or ''.
?>

<section class="py-4" aria-labelledby="staff-captcha-heading">
    <div class="container">
        <h1 id="staff-captcha-heading" class="h2 mb-2">
            <i class="fas fa-robot me-2" aria-hidden="true"></i><?php echo g2ml_sanitiseOutput($pageTitle); // The title. ?>
        </h1>
        <p class="text-body-secondary mb-2"><?php echo g2ml_sanitiseOutput(g2ml_words('captcha_settings.intro', 'Staff only. This check asks a visitor to show they are a person. It is used on the sign-up, forgotten password, new confirmation link and contact forms, on the home page link form, and on sign-in after repeated failed tries.')); // What the page is. ?></p>
        <p class="text-body-secondary mb-4"><?php echo g2ml_sanitiseOutput(g2ml_words('captcha_settings.order', 'Both services can keep their keys. The chosen service is used while both of its keys are set. Otherwise, or while nothing is chosen, Cloudflare Turnstile is used if both of its keys are set, then Google reCAPTCHA v2. A change that would switch the service in use asks you to tick a box.')); // How the provider is picked. ?></p>

        <?php if ($actionSuccess !== '') { // A change was made. ?>
        <div class="alert alert-success" role="status"><?php echo g2ml_sanitiseOutput($actionSuccess); // Which. ?></div>
        <?php if (isset($outcome['logged']) && $outcome['logged'] !== true) { // Not recorded. ?>
        <div class="alert alert-warning" role="alert"><?php echo g2ml_sanitiseOutput(g2ml_words('captcha_settings.warning_not_logged', 'The change was made, but it could not be written to the activity log. Tell whoever looks after the server.')); // Say so. ?></div>
        <?php } // End of the log warning. ?>
        <?php } // End of success. ?>
        <?php if ($actionError !== '') { // Nothing was changed. ?>
        <div class="alert alert-danger" role="alert" id="captcha-error"><?php echo g2ml_sanitiseOutput($actionError); // Why. ?></div>
        <?php } // End of the error. ?>

        <div class="alert <?php echo $stateClass; // Fixed words. ?>" role="note"><?php echo g2ml_sanitiseOutput($stateAfter); // How things stand. ?></div>

        <?php if (!$isLiveCopy) { // A test copy: say so. ?>
        <div class="alert alert-info" role="note"><?php echo g2ml_sanitiseOutput(g2ml_words('captcha_settings.test_copy_notice', 'This is not the live copy of the site. These settings can be looked at here, but not changed.')); // Why there are no forms. ?></div>
        <?php } else { // The warning that goes with the forms. ?>
        <div class="alert alert-warning" role="note">
            <h2 class="h5"><?php echo g2ml_sanitiseOutput(g2ml_words('captcha_settings.warning_heading', 'Before you change a key')); // The heading. ?></h2>
            <p class="mb-2"><?php echo g2ml_sanitiseOutput(g2ml_words('captcha_settings.warning_wrong_key', 'A wrong key can stop people signing up, sending the contact form, resetting a password, making a link on the home page, and signing in after failed tries. This page cannot test a key: it does not contact the provider.')); // The risk. ?></p>
            <p class="mb-2"><?php echo g2ml_sanitiseOutput(g2ml_words('captcha_settings.warning_try_it', 'Stay signed in here. Straight after saving, open the contact form in a private window and send a message. If it is refused, correct the keys, or remove both keys to switch the check off.')); // How to check. ?></p>
            <p class="mb-0"><?php echo g2ml_sanitiseOutput(g2ml_words('captcha_settings.warning_open_forms', 'When the service in use changes, a form that someone already has open still shows the old service\'s check, so it is refused once. The form then shows the new check, and sending it again works.')); // What a switch does to open forms (#377). ?></p>
        </div>
        <?php } // End of the copy notice or warning. ?>

        <section class="card shadow-sm mb-4" aria-labelledby="captcha-choice-heading">
            <div class="card-body">
                <h2 id="captcha-choice-heading" class="h5"><?php echo g2ml_sanitiseOutput(g2ml_words('captcha_settings.choice_heading', 'Which service to use')); // The heading. ?></h2>
                <p class="<?php if ($isLiveCopy) { echo 'fw-semibold'; } else { echo 'fw-semibold mb-0'; } // No space below when nothing follows. ?>"><?php echo g2ml_sanitiseOutput($choiceWords); // The stored choice. ?></p>
                <?php if ($isLiveCopy) { // The chooser, on the live copy only. ?>
                <form action="/staff/captcha" method="POST">
                    <?php echo g2ml_csrfField('captcha_choose'); // This form's token. ?>
                    <input type="hidden" name="change" value="choose">
                    <fieldset class="mb-3">
                        <legend class="form-label fs-6"><?php echo g2ml_sanitiseOutput(g2ml_words('captcha_settings.choice_legend', 'Service')); // The group's name. ?></legend>
                        <?php foreach (G2ML_CAPTCHA_SETTINGS_PROVIDERS as $providerKey => $provider) { // One button per provider. ?>
                        <?php
                        $radioState = ''; // Neither ticked nor switched off.
                        $radioLabel = $provider['name']; // Its name.

                        if (!$complete[$providerKey]) // A key is missing.
                        {
                            $radioState = ' disabled'; // Cannot be chosen.
                            $radioLabel = g2ml_words('captcha_settings.choice_not_ready', '{provider} (save both of its keys first)', ['provider' => $provider['name']]); // Why.
                        }
                        elseif ($selected === $providerKey) // The one in use.
                        {
                            $radioState = ' checked'; // Ticked.
                        }
                        ?>
                        <div class="form-check">
                            <input type="radio" class="form-check-input" id="captcha-choice-<?php echo $providerKey; // Fixed words. ?>" name="provider" value="<?php echo $providerKey; // Fixed words. ?>" required<?php echo $radioState; // Fixed words. ?>>
                            <label class="form-check-label" for="captcha-choice-<?php echo $providerKey; // Fixed words. ?>"><?php echo g2ml_sanitiseOutput($radioLabel); // The words. ?></label>
                        </div>
                        <?php } // End of the buttons. ?>
                    </fieldset>
                    <div class="form-check mb-3">
                        <input type="checkbox" class="form-check-input" id="captcha-choice-understood" name="understood" value="1"<?php if ($errorField === 'confirm' && $errorChange === 'choose') { echo ' aria-invalid="true" aria-describedby="captcha-error"'; } // Marked when needed. ?>>
                        <label class="form-check-label" for="captcha-choice-understood"><?php echo g2ml_sanitiseOutput(g2ml_words('captcha_settings.confirm_choice', 'Only needed if this switches the service in use: I have checked its keys, and I understand that a wrong key can stop the forms and sign-in.')); // The tick. ?></label>
                    </div>
                    <button type="submit" class="btn btn-primary"<?php if (!in_array(true, $complete, true)) { echo ' disabled'; } // Nothing can be chosen yet. ?>><?php echo g2ml_sanitiseOutput(g2ml_words('captcha_settings.choose', 'Use this service')); // Do it. ?></button>
                </form>
                <?php } // End of the chooser. ?>
            </div>
        </section>

        <?php foreach (G2ML_CAPTCHA_SETTINGS_PROVIDERS as $providerKey => $provider) { // One card per provider. ?>
        <?php
        $siteValue    = $currentKeys[$provider['site']]; // The public key stored; typed text is never put back.
        $secretStatus = g2ml_captchaSettingsSecretStatus($providerKey); // Whether a secret is set; never the secret.
        $isRefused    = ($errorProvider === $providerKey); // This card's form was refused.

        if ($secretStatus === 'none') // Nothing stored.
        {
            $secretWords = g2ml_words('captcha_settings.secret_none', 'No secret key is set.'); // Say so.
        }
        elseif ($secretStatus === 'set') // Stored properly.
        {
            $secretWords = g2ml_words('captcha_settings.secret_set', 'A secret key is set. It is not shown.'); // Say so.
        }
        elseif ($secretStatus === 'unreadable') // Stored some other way.
        {
            $secretWords = g2ml_words('captcha_settings.secret_unreadable', 'A secret key is stored, but not encrypted the way this site writes it. Type the secret key again and save, so that it is stored properly.'); // Say what to do.
        }
        else // The database did not answer.
        {
            $secretWords = g2ml_words('captcha_settings.secret_unknown', 'Whether a secret key is set could not be checked.'); // Say so.
        }

        $siteDescribed   = 'captcha-site-help-' . $providerKey; // What describes the public key box.
        $secretDescribed = 'captcha-secret-state-' . $providerKey . ' captcha-secret-help-' . $providerKey; // And the secret key box.
        $siteInvalid     = ''; // Extra attribute when at fault.
        $secretInvalid   = ''; // The same.
        $saveInvalid     = ''; // The same, for the save form's tick box.
        $removeInvalid   = ''; // And the removal form's.
        $siteClass       = 'form-control font-monospace'; // The box's look.
        $secretClass     = 'form-control font-monospace'; // The same.

        if ($isRefused && $errorField === 'site') // The public key box is at fault.
        {
            $siteDescribed .= ' captcha-error'; // Read the error with it.
            $siteInvalid    = ' aria-invalid="true"'; // Marked for screen readers.
            $siteClass     .= ' is-invalid'; // Marked to the eye.
        }

        if ($isRefused && $errorField === 'secret') // The secret key box is at fault.
        {
            $secretDescribed .= ' captcha-error'; // Read the error with it.
            $secretInvalid    = ' aria-invalid="true"'; // Marked.
            $secretClass     .= ' is-invalid'; // Marked.
        }

        if ($isRefused && $errorField === 'confirm' && $errorChange === 'save') // The save needs its tick.
        {
            $saveInvalid = ' aria-invalid="true" aria-describedby="captcha-error"'; // Marked.
        }

        if ($isRefused && $errorField === 'confirm' && ($errorChange === 'remove_secret' || $errorChange === 'remove_both')) // The removal needs its tick.
        {
            $removeInvalid = ' aria-invalid="true" aria-describedby="captcha-error"'; // Marked.
        }
        ?>
        <section class="card shadow-sm mb-4" aria-labelledby="captcha-<?php echo $providerKey; // Fixed words. ?>-heading">
            <div class="card-body">
                <h2 id="captcha-<?php echo $providerKey; // Fixed words. ?>-heading" class="h5"><?php echo g2ml_sanitiseOutput($provider['name']); // The provider. ?></h2>
                <p id="captcha-secret-state-<?php echo $providerKey; // Fixed words. ?>" class="fw-semibold"><?php echo g2ml_sanitiseOutput($secretWords); // Whether a secret is set. ?></p>

                <?php if (!$isLiveCopy) { // Look only. ?>
                <p class="mb-0 text-break"><?php
                if ($siteValue === '') // No public key.
                {
                    echo g2ml_sanitiseOutput(g2ml_words('captcha_settings.site_none', 'No site key is set.')); // Say so.
                }
                else // The public key.
                {
                    echo g2ml_sanitiseOutput(g2ml_words('captcha_settings.site_current', 'Site key: {key}', ['key' => $siteValue])); // It is public.
                }
                ?></p>
                <?php } else { // The two forms. ?>
                <form action="/staff/captcha" method="POST" class="mb-4" novalidate>
                    <?php echo g2ml_csrfField('captcha_save_' . $providerKey); // This form's token. ?>
                    <input type="hidden" name="change" value="save">
                    <input type="hidden" name="provider" value="<?php echo $providerKey; // Fixed words. ?>">
                    <div class="mb-3">
                        <label for="captcha-site-<?php echo $providerKey; // Fixed words. ?>" class="form-label"><?php echo g2ml_sanitiseOutput(g2ml_words('captcha_settings.label_site', 'Site key for {provider}', ['provider' => $provider['name']])); // The label. ?></label>
                        <input type="text" class="<?php echo $siteClass; // Fixed words. ?>" id="captcha-site-<?php echo $providerKey; // Fixed words. ?>" name="captcha_site_key" value="<?php echo g2ml_sanitiseOutput($siteValue); // Escaped. ?>" maxlength="255" autocomplete="off" autocapitalize="off" spellcheck="false" aria-describedby="<?php echo $siteDescribed; // Fixed words. ?>"<?php echo $siteInvalid; // Fixed words. ?>>
                        <div id="captcha-site-help-<?php echo $providerKey; // Fixed words. ?>" class="form-text"><?php echo g2ml_sanitiseOutput(g2ml_words('captcha_settings.help_site', 'The public key from the provider. Every visitor can see it, so never put the secret key here. The provider must list this website\'s address as allowed for the key.')); // What it is. ?></div>
                    </div>
                    <div class="mb-3">
                        <label for="captcha-secret-<?php echo $providerKey; // Fixed words. ?>" class="form-label"><?php echo g2ml_sanitiseOutput(g2ml_words('captcha_settings.label_secret', 'New secret key for {provider}', ['provider' => $provider['name']])); // The label. ?></label>
                        <?php // No value attribute: a stored or typed secret is never printed. The last three attributes ask the browser, 1Password (data-1p-ignore) and LastPass (data-lpignore) not to offer or save a password here. ?>
                        <input type="password" class="<?php echo $secretClass; // Fixed words. ?>" id="captcha-secret-<?php echo $providerKey; // Fixed words. ?>" name="captcha_secret_key" maxlength="255" autocomplete="off" data-1p-ignore data-lpignore="true" autocapitalize="off" spellcheck="false" aria-describedby="<?php echo $secretDescribed; // Fixed words. ?>"<?php echo $secretInvalid; // Fixed words. ?>>
                        <div id="captcha-secret-help-<?php echo $providerKey; // Fixed words. ?>" class="form-text"><?php echo g2ml_sanitiseOutput(g2ml_words('captcha_settings.help_secret', 'Leave this empty to keep the secret key that is set. What you type is stored encrypted and is never shown again.')); // What an empty box does. ?></div>
                    </div>
                    <div class="form-check mb-3">
                        <input type="checkbox" class="form-check-input" id="captcha-save-understood-<?php echo $providerKey; // Fixed words. ?>" name="understood" value="1"<?php echo $saveInvalid; // Fixed words. ?>>
                        <label class="form-check-label" for="captcha-save-understood-<?php echo $providerKey; // Fixed words. ?>"><?php echo g2ml_sanitiseOutput(g2ml_words('captcha_settings.confirm_save', 'Only needed if this save switches the service in use, or leaves the check off or incomplete: I understand that a wrong or incomplete key can stop the forms and sign-in, and that no keys means no check.')); // The tick. ?></label>
                    </div>
                    <button type="submit" class="btn btn-primary"><?php echo g2ml_sanitiseOutput(g2ml_words('captcha_settings.save', 'Save {provider} keys', ['provider' => $provider['name']])); // Do it. ?></button>
                </form>

                <?php if ($siteValue !== '' || $secretStatus !== 'none') { // There is something to remove. ?>
                <form action="/staff/captcha" method="POST" class="border-top pt-3">
                    <?php echo g2ml_csrfField('captcha_remove_' . $providerKey); // This form's token. ?>
                    <input type="hidden" name="provider" value="<?php echo $providerKey; // Fixed words. ?>">
                    <h3 class="h6"><?php echo g2ml_sanitiseOutput(g2ml_words('captcha_settings.remove_heading', 'Remove keys for {provider}', ['provider' => $provider['name']])); // The heading. ?></h3>
                    <p class="small"><?php echo g2ml_sanitiseOutput(g2ml_words('captcha_settings.remove_help', 'If the other service has both of its keys, the check uses that one after a removal here. If it does not, removing only the secret key leaves the keys incomplete and every form with the check is refused. Removing both keys switches the check off, unless the other service has one key filled in, which refuses every form.')); // What each does. ?></p>
                    <div class="form-check mb-3">
                        <input type="checkbox" class="form-check-input" id="captcha-remove-understood-<?php echo $providerKey; // Fixed words. ?>" name="understood" value="1" required<?php echo $removeInvalid; // Fixed words. ?>>
                        <label class="form-check-label" for="captcha-remove-understood-<?php echo $providerKey; // Fixed words. ?>"><?php echo g2ml_sanitiseOutput(g2ml_words('captcha_settings.confirm_remove', 'I have read this and want to remove {provider} keys.', ['provider' => $provider['name']])); // The tick. ?></label>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <button type="submit" name="change" value="remove_secret" class="btn btn-outline-danger"><?php echo g2ml_sanitiseOutput(g2ml_words('captcha_settings.remove_secret', 'Remove the {provider} secret key', ['provider' => $provider['name']])); // Only the secret. ?></button>
                        <button type="submit" name="change" value="remove_both" class="btn btn-outline-danger"><?php echo g2ml_sanitiseOutput(g2ml_words('captcha_settings.remove_both', 'Remove both {provider} keys', ['provider' => $provider['name']])); // Both. ?></button>
                    </div>
                </form>
                <?php } // End of the removal form. ?>
                <?php } // End of the forms. ?>
            </div>
        </section>
        <?php } // End of the providers. ?>
        <?php unset($currentKeys); // The page file shares its scope with the header and footer: drop the secrets. ?>
    </div>
</section>
