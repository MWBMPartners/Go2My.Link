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
 * 🍪 Go2My.Link — Cookie Consent Banner Include
 * ============================================================================
 *
 * Bootstrap fixed-bottom banner with customise modal. Renders if either:
 *   1. compliance.cookie_consent_enabled = true and this browser has no
 *      choice for the current consent version, or
 *   2. the address carries ?cookie_preferences=1 (the "Manage Cookie
 *      Preferences" link), which needs no JavaScript (#345).
 *
 * Where it is printed: header.php includes this file straight after the
 * skip link, so a keyboard or screen-reader user reaches the banner before
 * the navigation. It still APPEARS at the bottom of the screen (fixed-bottom)
 * wherever it sits in the page source. It used to be printed after the
 * footer, which meant tabbing through the whole page to find it (#287).
 *
 * Headings: the banner has NO heading. It is a labelled region, and its
 * title is bold text, not an h2. Being now above the page's own h1, an h2
 * here would have put a level-2 heading before the level-1 one and broken
 * the page outline. The preferences dialog title is an h2: the dialog is
 * hidden until it is opened, and when it is open it is a dialog on top of the
 * page, so a screen reader meets it as its own small outline.
 *
 * Dependencies: cookie_consent.php, settings.php, security.php, i18n.php
 *
 * @package    Go2My.Link
 * @subpackage Includes
 * @author     MWBM Partners Ltd (MWservices)
 * @version    0.7.0
 * @since      Phase 6
 *
 * 📖 References:
 *     - WCAG Dialog: https://www.w3.org/WAI/ARIA/apg/patterns/dialog-modal/
 *     - Bootstrap Modal: https://getbootstrap.com/docs/5.3/components/modal/
 * ============================================================================
 */

// ============================================================================
// 🛡️ Direct Access Guard
// ============================================================================
// Compares the real resolved paths, not just the file names. Comparing names
// wrongly fired when a different file with the same name (for example the
// admin cron.php endpoint loading the shared cron.php library) was the script
// being run, which redirected before the endpoint's jobs could run (#198).
// realpath('') returns the current folder, hence the empty check.
if (isset($_SERVER['SCRIPT_FILENAME'])) // The web server told us which script is running.
{
    $g2mlGuardRawScript = $_SERVER['SCRIPT_FILENAME']; // Use the reported path.
}
else // Not reported.
{
    $g2mlGuardRawScript = ''; // Treat it as empty so the guard does nothing.
}
$g2mlGuardScriptPath = (string) $g2mlGuardRawScript; // Always a string for the path comparison below.
unset($g2mlGuardRawScript); // Keep the global scope clean.
if ($g2mlGuardScriptPath !== '' && realpath($g2mlGuardScriptPath) === realpath(__FILE__))
{
    header('Location: https://go2my.link');
    exit;
}
unset($g2mlGuardScriptPath);

// ============================================================================
// 🔍 Determine Whether to Show Banner
// ============================================================================
$showBanner = false;

// Ask the settings and consent helpers, when they are loaded, whether a banner is needed.
if (function_exists('getSetting') && function_exists('g2ml_hasValidConsent'))
{
    $consentEnabled = getSetting('compliance.cookie_consent_enabled', true);

    // A banner is needed when consent is switched on and no valid consent is held yet.
    if ($consentEnabled && !g2ml_hasValidConsent())
    {
        $showBanner = true;
    }
}

// "Manage Cookie Preferences" asks for the choices again.
$reopened = (isset($_GET['cookie_preferences']) && $_GET['cookie_preferences'] === '1');

// A request to see the choices always shows them.
if ($reopened)
{
    $showBanner = true; // Reopened.
}

if (!$showBanner)
{
    return; // Don't render anything
}

// Get a one-time token for the consent form, or none when the token helper is not
// loaded. A visitor with no session gets no token and no session (#369): the banner
// sends an empty one, and the consent endpoint then accepts the answer only when it
// provably came from our own page (security.php -> g2ml_requestFromOurOwnPage()).
// The banner runs after the page has started to send output, so it must never make a
// token that would start a session too late to be saved.
if (function_exists('g2ml_generateCSRFToken') && session_status() === PHP_SESSION_ACTIVE) {
    $csrfToken = g2ml_generateCSRFToken('cookie_consent');
} else {
    $csrfToken = '';
}

// The answers already given, used to preset the switches in the dialog.
$currentChoice = ['analytics' => null, 'functional' => null, 'marketing' => null];

// Read each answer when the consent functions are loaded.
if (function_exists('g2ml_getConsentStatus'))
{
    foreach (array_keys($currentChoice) as $category) // Each optional category.
    {
        $currentChoice[$category] = g2ml_getConsentStatus($category); // true, false or no answer.
    }
}

// A sentence saying how things stand, shown only when the banner was reopened.
$statusKey  = ''; // Translation key; empty means no sentence.
$statusText = ''; // English used when there are no translations.

// A browser that asks not to be tracked keeps optional cookies off.
if (function_exists('g2ml_shouldTrack') && !g2ml_shouldTrack())
{
    $statusKey  = 'cookie.current_signal'; // The "do not track" sentence.
    // The same sentence in English.
    $statusText = 'Your browser asks not to be tracked, so optional cookies stay off whatever you choose here.';
}
elseif ($reopened && $currentChoice['functional'] === true) // Reopened after accepting.
{
    $statusKey  = 'cookie.current_allowed'; // The "allowed" sentence.
    // The same sentence in English.
    $statusText = 'At the moment, remembering your language and theme is allowed.';
}
elseif ($reopened && $currentChoice['functional'] === false) // Reopened after refusing.
{
    $statusKey  = 'cookie.current_refused_v2'; // The "refused" sentence.
    // The same sentence in English.
    $statusText = 'At the moment, remembering your language and theme in cookies in this browser is refused. A display choice you save while signed in is still kept on your account.';
}

// What a screen reader reads out as the banner's description.
$describedBy = 'cookie-banner-desc';

// The status sentence is part of the description when it is shown.
if ($statusKey !== '')
{
    $describedBy .= ' cookie-banner-status'; // The sentence's id, added second.
}
?>

<?php // 🍪 Cookie Consent Banner ?>
<?php // z-index 1040 is above anything Bootstrap pins with fixed-top or sticky-top (1030 and 1020) but below its modal backdrop (1050) and modal (1055). At 1060 the banner sat on top of the preferences dialog, so it could cover part of it. ?>
<?php // The description includes the status sentence when shown. A reopened banner takes keyboard focus. ?>
<div id="g2ml-cookie-banner"
     class="fixed-bottom bg-body border-top shadow-lg px-2 px-lg-3 py-2 py-lg-3"
     role="region"
     aria-labelledby="cookie-banner-title"
     aria-describedby="<?php echo $describedBy; ?>"
     tabindex="-1"<?php if ($reopened) { echo ' autofocus="autofocus"'; } ?>
     style="z-index:1040;">
    <div class="container">
        <?php // A real form, so the two main choices work even without JavaScript (#291). With JavaScript, cookie-consent.js stops the form and sends the same choice in the background instead. The form sits inside .container, not around it, because style.css styles "#g2ml-cookie-banner > .container". ?>
        <form id="g2ml-cookie-banner-form" method="post" action="/api/consent/">
            <div class="row align-items-center g-2">
                <div class="col-lg-8">
                    <?php // Below the large breakpoint the title and icon are hidden from sight (style.css, section 14) to save a line; the banner is still named by the title for screen readers. ?>
                    <p class="small mb-0">
                        <span class="g2ml-cookie-heading d-lg-block mb-lg-1">
                            <i class="fas fa-cookie-bite" aria-hidden="true"></i>
                            <strong id="cookie-banner-title" class="me-1"><?php if (function_exists('__')) { echo __('cookie.banner_title'); } else { echo 'We Use Cookies'; } ?></strong>
                        </span>
                        <?php // The message is a block of its own, with the link inside it: the accessibility checker cannot work out the contrast of a line of words that wraps across the page content behind the banner. ?>
                        <span id="cookie-banner-desc" class="d-block text-body-secondary"><?php if (function_exists('__')) { echo __('cookie.banner_message'); } else { echo 'We use cookies to improve your experience. Essential cookies are required for the site to function. You can choose which optional cookies to allow.'; } ?>
                            <a href="<?php echo g2ml_mainSiteURL('/legal/cookies'); ?>" class="text-decoration-underline"><?php if (function_exists('__')) { echo __('cookie.learn_more'); } else { echo 'Learn more'; } ?><span class="visually-hidden"> <?php if (function_exists('__')) { echo __('cookie.learn_more_suffix'); } else { echo 'about our cookie policy'; } ?></span></a></span>
                    </p>
                    <?php // How things stand now; the banner's description points at this sentence. ?>
                    <?php if ($statusKey !== '') { ?>
                    <p id="cookie-banner-status" class="small fw-semibold mb-0"><?php if (function_exists('__')) { echo __($statusKey); } else { echo $statusText; } ?></p>
                    <?php } ?>
                </div>
                <div class="col-lg-4">
                    <div class="d-flex flex-wrap gap-2 justify-content-lg-end">
                        <button type="submit" name="consent_choice" value="all" class="btn btn-primary btn-sm flex-fill flex-lg-grow-0" id="g2ml-cookie-accept-all">
                            <?php if (function_exists('__')) { echo __('cookie.accept_all'); } else { echo 'Accept All'; } ?>
                        </button>
                        <?php // "Essential Only" is styled as prominently as "Accept All". ?>
                        <button type="submit" name="consent_choice" value="essential" class="btn btn-primary btn-sm flex-fill flex-lg-grow-0" id="g2ml-cookie-reject">
                            <?php if (function_exists('__')) { echo __('cookie.reject_optional'); } else { echo 'Essential Only'; } ?>
                        </button>
                        <?php // Hidden (with its id for the script) until cookie-consent.js shows it: the dialog it opens needs JavaScript. ?>
                        <button type="button" class="btn btn-outline-secondary btn-sm flex-fill flex-lg-grow-0"
                                id="g2ml-cookie-customise" hidden="hidden"
                                data-bs-toggle="modal" data-bs-target="#g2ml-cookie-modal">
                            <?php if (function_exists('__')) { echo __('cookie.customise'); } else { echo 'Customise'; } ?>
                        </button>
                    </div>
                </div>
            </div>
            <?php // The security token travels with the form under the name the consent endpoint reads (#291). Before #291 this field had no name, so only the script could send it. ?>
            <input type="hidden" id="g2ml-consent-csrf" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8'); ?>">
        </form>
    </div>
</div>

<?php // 🍪 Cookie Preferences Modal ?>
<div class="modal fade" id="g2ml-cookie-modal" tabindex="-1" role="dialog"
     aria-labelledby="cookie-modal-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title h5" id="cookie-modal-title">
                    <i class="fas fa-sliders-h" aria-hidden="true"></i>
                    <?php if (function_exists('__')) { echo __('cookie.preferences_title'); } else { echo 'Cookie Preferences'; } ?>
                </h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal"
                        aria-label="<?php if (function_exists('__')) { echo __('common.close'); } else { echo 'Close'; } ?>"></button>
            </div>
            <div class="modal-body">
                <p class="text-body-secondary small mb-3">
                    <?php if (function_exists('__')) { echo __('cookie.preferences_desc'); } else { echo 'Choose which categories of cookies you want to allow. Essential cookies cannot be disabled as they are required for the site to function.'; } ?>
                </p>

                <?php // Essential (always on) ?>
                <div class="form-check form-switch mb-3 pb-3 border-bottom">
                    <input class="form-check-input" type="checkbox" id="g2ml-consent-essential"
                           checked disabled aria-describedby="essential-desc">
                    <label class="form-check-label fw-semibold" for="g2ml-consent-essential">
                        <?php if (function_exists('__')) { echo __('cookie.essential'); } else { echo 'Essential'; } ?>
                    </label>
                    <small id="essential-desc" class="d-block text-body-secondary">
                        <?php if (function_exists('__')) { echo __('cookie.essential_desc'); } else { echo 'Required for the site to function. Includes session cookies and CSRF protection.'; } ?>
                    </small>
                </div>

                <?php // Analytics ?>
                <div class="form-check form-switch mb-3 pb-3 border-bottom">
                    <?php // The analytics switch starts on only when this browser has accepted it. ?>
                    <input class="form-check-input g2ml-consent-toggle" type="checkbox" id="g2ml-consent-analytics"
                           data-consent-type="analytics" aria-describedby="analytics-desc"
                           <?php if ($currentChoice['analytics'] === true) { echo 'checked="checked"'; } ?>>
                    <label class="form-check-label fw-semibold" for="g2ml-consent-analytics">
                        <?php if (function_exists('__')) { echo __('cookie.analytics'); } else { echo 'Analytics'; } ?>
                    </label>
                    <small id="analytics-desc" class="d-block text-body-secondary">
                        <?php if (function_exists('__')) { echo __('cookie.analytics_desc'); } else { echo 'Help us understand how visitors use the site so we can improve it.'; } ?>
                    </small>
                </div>

                <?php // Functional ?>
                <div class="form-check form-switch mb-3 pb-3 border-bottom">
                    <?php // The functional switch starts on only when this browser has accepted it. ?>
                    <input class="form-check-input g2ml-consent-toggle" type="checkbox" id="g2ml-consent-functional"
                           data-consent-type="functional" aria-describedby="functional-desc"
                           <?php if ($currentChoice['functional'] === true) { echo 'checked="checked"'; } ?>>
                    <label class="form-check-label fw-semibold" for="g2ml-consent-functional">
                        <?php if (function_exists('__')) { echo __('cookie.functional'); } else { echo 'Functional'; } ?>
                    </label>
                    <small id="functional-desc" class="d-block text-body-secondary">
                        <?php if (function_exists('__')) { echo __('cookie.functional_desc'); } else { echo 'Enable enhanced features like theme preferences and language settings.'; } ?>
                    </small>
                </div>

                <?php // Marketing ?>
                <div class="form-check form-switch mb-3">
                    <?php // The marketing switch starts on only when this browser has accepted it. ?>
                    <input class="form-check-input g2ml-consent-toggle" type="checkbox" id="g2ml-consent-marketing"
                           data-consent-type="marketing" aria-describedby="marketing-desc"
                           <?php if ($currentChoice['marketing'] === true) { echo 'checked="checked"'; } ?>>
                    <label class="form-check-label fw-semibold" for="g2ml-consent-marketing">
                        <?php if (function_exists('__')) { echo __('cookie.marketing'); } else { echo 'Marketing'; } ?>
                    </label>
                    <small id="marketing-desc" class="d-block text-body-secondary">
                        <?php if (function_exists('__')) { echo __('cookie.marketing_desc'); } else { echo 'Used to deliver relevant advertising and track campaign effectiveness.'; } ?>
                    </small>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">
                    <?php if (function_exists('__')) { echo __('common.cancel'); } else { echo 'Cancel'; } ?>
                </button>
                <button type="button" class="btn btn-primary" id="g2ml-cookie-save-preferences">
                    <?php if (function_exists('__')) { echo __('cookie.save_preferences'); } else { echo 'Save Preferences'; } ?>
                </button>
            </div>
        </div>
    </div>
</div>
