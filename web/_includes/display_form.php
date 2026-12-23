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
 * 🎨 Go2My.Link — Display Settings Form (#354)
 * ============================================================================
 *
 * The body of the Display settings page, shared by go2my.link and the
 * dashboard. It works without JavaScript: the form posts to /api/display/ on
 * the same site, which saves the choice and sends the person back here.
 *
 * Dependencies: display.php, security.php (form token), session.php (message)
 *
 * @package    Go2My.Link
 * @subpackage Includes
 * @author     MWBM Partners Ltd (MWservices)
 * @since      v1.0.0 — Launch Hardening (#354)
 * ============================================================================
 */

// Only a page may include this file.
if (!function_exists('g2ml_displayChoice'))
{
    header('Location: https://go2my.link'); // Send a direct visitor to the main site.
    exit; // Stop here.
}

// The settings in use now, which the form shows as chosen.
$displayNow = g2ml_displayChoice()['settings'];

// What the save endpoint left behind, shown once.
$displayMessage = '';

// The message is taken from the session.
if (function_exists('g2ml_flashTake'))
{
    $displayMessage = g2ml_flashTake('display'); // '' when there is none.
}

// Each message: the kind of box, the words' key and the English.
$displayMessages = [
    'account'        => ['success', 'display.saved_account', 'Saved to your account.'],
    'cookie'         => ['success', 'display.saved_cookie', 'Saved in this browser for a year.'],
    'session'        => ['success', 'display.saved_session', 'Saved until you close your browser.'],
    'account_failed' => ['danger', 'display.save_failed_account', 'Your choice was not saved to your account. It applies in this browser only. Please try again later.'],
    'account_kept'   => ['danger', 'display.save_failed_kept', 'Your choice was not saved. The choice already saved on your account still applies. Please try again later.'],
    'expired'        => ['danger', 'display.save_expired', 'This page had been open too long, so nothing was saved. Please press Save again.'],
];

// Where a saved choice will be kept, said before saving.
$displayKeptKey  = 'display.kept_session'; // The key of the sentence.
$displayKeptText = 'Your choice is kept until you close your browser. If you accept optional cookies, it is kept for a year.'; // The English.

// A signed-in person's choice goes to the account.
if (isset($_SESSION['user_uid']) && (int) $_SESSION['user_uid'] > 0)
{
    $displayKeptKey  = 'display.kept_account';
    $displayKeptText = 'Your choice is saved to your account and used wherever you are signed in to Go2My.Link.';
}
elseif (g2ml_displayCookiesAllowed())
{
    $displayKeptKey  = 'display.kept_cookie';
    $displayKeptText = 'Your choice is kept in a cookie in this browser for a year.';
}

// The four groups: the field name, the heading and each value's words.
$displayGroups = [
    'scheme' => ['display.scheme', 'Colour scheme', [
        'auto'  => ['display.scheme_auto', 'Same as my device'],
        'light' => ['display.scheme_light', 'Light'],
        'dark'  => ['display.scheme_dark', 'Dark'],
    ]],
    'contrast' => ['display.contrast', 'Contrast', [
        'auto' => ['display.contrast_auto', 'Same as my device'],
        'more' => ['display.contrast_more', 'High contrast'],
    ]],
    'colours' => ['display.colours', 'Colours', [
        'standard' => ['display.colours_standard', 'Standard'],
        'cvd'      => ['display.colours_cvd', 'Colour-blind friendly'],
    ]],
    'motion' => ['display.motion', 'Movement', [
        'auto'   => ['display.motion_auto', 'Same as my device'],
        'reduce' => ['display.motion_reduce', 'Reduce movement'],
    ]],
];

// The contrast and colour controls are shown only while their styles exist.
if (G2ML_DISPLAY_EXTRAS_STYLED !== true)
{
    unset($displayGroups['contrast'], $displayGroups['colours']); // Not offered yet.
}
?>
<section class="py-5" aria-labelledby="display-heading">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-md-8 col-lg-6">
                <h1 id="display-heading" class="h2 mb-3">
                    <i class="fas fa-circle-half-stroke" aria-hidden="true"></i>
                    <?php echo g2ml_sanitiseOutput(g2ml_words('display.heading', 'Display settings')); // The page's heading. ?>
                </h1>
                <p><?php echo g2ml_sanitiseOutput(g2ml_words($displayKeptKey, $displayKeptText)); // Where the choice is kept. ?></p>

                <?php if (isset($displayMessages[$displayMessage])) { // Something happened on the last save. ?>
                <div class="alert alert-<?php echo $displayMessages[$displayMessage][0]; ?>" role="<?php if ($displayMessages[$displayMessage][0] === 'success') { echo 'status'; } else { echo 'alert'; } ?>">
                    <?php echo g2ml_sanitiseOutput(g2ml_words($displayMessages[$displayMessage][1], $displayMessages[$displayMessage][2])); // The message. ?>
                </div>
                <?php } ?>

                <form action="/api/display/" method="post">
                    <?php echo g2ml_csrfField('display_choice'); // The form's security token. ?>

                    <?php foreach ($displayGroups as $displayName => $displayGroup) { // One group per setting. ?>
                    <fieldset class="mb-4">
                        <legend class="h5"><?php echo g2ml_sanitiseOutput(g2ml_words($displayGroup[0], $displayGroup[1])); // The group's name. ?></legend>
                        <?php foreach ($displayGroup[2] as $displayValue => $displayWords) { // One button per value. ?>
                        <div class="form-check">
                            <input class="form-check-input" type="radio"
                                   name="<?php echo $displayName; ?>"
                                   id="display-<?php echo $displayName . '-' . $displayValue; ?>"
                                   value="<?php echo $displayValue; ?>"
                                   <?php if ($displayNow[$displayName] === $displayValue) { echo 'checked="checked"'; } ?>>
                            <label class="form-check-label" for="display-<?php echo $displayName . '-' . $displayValue; ?>">
                                <?php echo g2ml_sanitiseOutput(g2ml_words($displayWords[0], $displayWords[1])); // The value's words. ?>
                            </label>
                        </div>
                        <?php } ?>
                    </fieldset>
                    <?php } ?>

                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-save" aria-hidden="true"></i>
                        <?php echo g2ml_sanitiseOutput(g2ml_words('display.save', 'Save')); // The button's words. ?>
                    </button>
                </form>
            </div>
        </div>
    </div>
</section>
